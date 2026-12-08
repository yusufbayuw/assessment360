<?php

namespace App\Services\Assessment;

use App\Enums\PeriodStatus;
use App\Enums\RecipientType;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Models\AuditEntry;
use App\Models\Employee;
use App\Models\ReviewerAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReviewerCredentials
{
    /**
     * @return list<array{account: ReviewerAccount, password: string}>
     */
    public function issue(User $actor, int $periodId, array $details, string $requestId): array
    {
        Gate::forUser($actor)->authorize('create', ReviewerAccount::class);
        $data = Validator::make([...$details, 'request_id' => $requestId], [
            'request_id' => ['required', 'uuid'],
            'type' => ['required', Rule::enum(RecipientType::class)],
            'quantity' => ['required', 'integer', 'min:1', 'max:100'],
            'employee_id' => ['required_if:type,internal', 'nullable', 'integer', 'exists:employees,id'],
            'recipient_name' => ['required_if:type,external_named', 'nullable', 'string', 'max:200'],
            'expires_at' => ['nullable', 'date_format:Y-m-d H:i:s'],
        ])->validate();
        $type = RecipientType::from($data['type']);
        $this->require($type === RecipientType::UnidentifiedExternal || $data['quantity'] == 1, 'Penerima bernama hanya dapat dibuat satu per permintaan.');

        return DB::transaction(function () use ($actor, $periodId, $data, $type): array {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            $this->ensureIssuable($period);
            if (isset($data['expires_at'])) {
                $expiration = CarbonImmutable::parse($data['expires_at'], 'UTC');
                $this->require($expiration > now() && $expiration > $period->starts_at && $expiration <= $period->ends_at, 'Batas akses harus setelah periode dimulai dan paling lambat pada tenggat periode.');
            }
            $employeeId = null;

            if ($type === RecipientType::Internal) {
                $employeeId = Employee::whereKey($data['employee_id'])->where('active', true)->firstOrFail()->id;
                $this->require(! DB::table('reviewer_recipients')->where('assessment_period_id', $period->id)
                    ->where('employee_id', $employeeId)->exists(), 'Pegawai sudah memiliki akun untuk periode ini.');
            }

            $reserved = DB::table('reviewer_issuances')->insertOrIgnore([
                'id' => $data['request_id'],
                'assessment_period_id' => $period->id,
                'issued_by' => $actor->id,
                'created_at' => now(),
            ]);
            $this->require($reserved === 1, 'Permintaan penerbitan telah diproses. Gunakan atur ulang bila kredensial perlu diterbitkan kembali.');

            // Snapshot once so all accounts in this issuance use the same prefix.
            $prefix = ApplicationSetting::current()->reviewer_username_prefix;
            $entries = [];
            for ($index = 0; $index < $data['quantity']; $index++) {
                $password = $this->password();
                $account = $this->createAccount($period, $password, $data['expires_at'] ?? null, $prefix);
                $account->recipient()->create([
                    'assessment_period_id' => $period->id,
                    'type' => $type,
                    'employee_id' => $employeeId,
                    'recipient_name' => $type === RecipientType::NamedExternal ? $data['recipient_name'] : null,
                ]);
                app(ReviewerLetterSecrets::class)->store($account, $password);
                AuditEntry::record('reviewer.issued', $account, $actor, ['period_id' => $period->id]);
                $entries[] = ['account' => $account, 'password' => $password];
            }

            return $entries;
        }, 3);
    }

    /** Issue distinct internal recipients atomically; existing accounts are never rotated. */
    public function issueInternalMany(User $actor, int $periodId, array $employeeIds, ?string $expiresAt, string $requestId): array
    {
        Gate::forUser($actor)->authorize('create', ReviewerAccount::class);
        $data = Validator::make(['employee_ids' => $employeeIds, 'expires_at' => $expiresAt, 'request_id' => $requestId], [
            'employee_ids' => ['required', 'array', 'min:1', 'max:100'],
            'employee_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'expires_at' => ['nullable', 'date_format:Y-m-d H:i:s'],
            'request_id' => ['required', 'uuid'],
        ])->validate();

        return DB::transaction(function () use ($actor, $periodId, $data): array {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($periodId);
            Gate::forUser($actor)->authorize('create', ReviewerAccount::class);
            $this->ensureIssuable($period);
            if (isset($data['expires_at'])) {
                $expiration = CarbonImmutable::parse($data['expires_at'], 'UTC');
                $this->require($expiration > now() && $expiration > $period->starts_at && $expiration <= $period->ends_at, 'Batas akses harus setelah periode dimulai dan paling lambat pada tenggat periode.');
            }
            $employees = Employee::whereKey($data['employee_ids'])->where('active', true)->orderBy('id')->lockForUpdate()->get(['id']);
            $this->require($employees->count() === count($data['employee_ids']), 'Pilihan pegawai berubah atau tidak aktif. Buat pratinjau ulang.');
            $this->require(! DB::table('reviewer_recipients')->where('assessment_period_id', $period->id)->whereIn('employee_id', $employees->modelKeys())->exists(),
                'Sebagian pegawai sudah memiliki akun. Buat pratinjau ulang; akun lama tidak diubah.');
            $reserved = DB::table('reviewer_issuances')->insertOrIgnore([
                'id' => $data['request_id'], 'assessment_period_id' => $period->id, 'issued_by' => $actor->id, 'created_at' => now(),
            ]);
            $this->require($reserved === 1, 'Permintaan telah diproses. Jangan kirim ulang formulir ini.');
            $prefix = ApplicationSetting::current()->reviewer_username_prefix;
            $entries = [];
            foreach ($employees as $employee) {
                $password = $this->password();
                $account = $this->createAccount($period, $password, $data['expires_at'] ?? null, $prefix);
                $account->recipient()->create([
                    'assessment_period_id' => $period->id, 'type' => RecipientType::Internal, 'employee_id' => $employee->id,
                ]);
                app(ReviewerLetterSecrets::class)->store($account, $password);
                AuditEntry::record('reviewer.issued', $account, $actor, ['period_id' => $period->id, 'source' => 'internal_bulk']);
                $entries[] = ['account' => $account, 'password' => $password];
            }

            return $entries;
        }, 3);
    }

    public function reset(User $actor, ReviewerAccount $account): array
    {
        return DB::transaction(function () use ($actor, $account): array {
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($account->assessment_period_id);
            $account = ReviewerAccount::lockForUpdate()->findOrFail($account->id);
            Gate::forUser($actor)->authorize('update', $account);
            $this->ensureIssuable($period);
            $this->require($account->usable(), 'Akun dicabut atau kedaluwarsa.');
            $password = $this->password();
            $account->forceFill(['password' => $password, 'credential_version' => $account->credential_version + 1])->save();
            app(ReviewerLetterSecrets::class)->store($account, $password);
            AuditEntry::record('reviewer.password_reset', $account, $actor);

            return ['account' => $account, 'password' => $password];
        }, 3);
    }

    public function batchSelection(User $actor, array $ids, string $operation, bool $lock = false): Collection
    {
        Gate::forUser($actor)->authorize('create', ReviewerAccount::class);
        $data = Validator::make(['account_ids' => $ids, 'operation' => $operation], [
            'account_ids' => ['required', 'array', 'min:1', 'max:100'],
            'account_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'operation' => ['required', 'in:reset,print'],
        ])->validate();

        $query = ReviewerAccount::whereKey($data['account_ids'])->orderBy('id')->with('period');
        $accounts = ($lock ? $query->lockForUpdate() : $query)->get();
        $this->require($accounts->count() === count($data['account_ids']), 'Pilihan akun tidak lengkap.');
        $this->require($accounts->pluck('assessment_period_id')->unique()->count() === 1, 'Pilih akun dari satu periode yang sama.');

        foreach ($accounts as $account) {
            Gate::forUser($actor)->authorize($operation === 'reset' ? 'update' : 'print', $account);
            if ($operation === 'reset') {
                $this->ensureIssuable($account->period);
                $this->require($account->usable(), 'Seluruh akun harus aktif dan belum kedaluwarsa.');
            }
        }

        return $accounts;
    }

    /** The caller wraps rotation and document rendering in the same transaction. */
    public function resetMany(User $actor, array $ids, string $requestId): array
    {
        Validator::make(['request_id' => $requestId], ['request_id' => ['required', 'uuid']])->validate();

        return DB::transaction(function () use ($actor, $ids, $requestId): array {
            $accounts = $this->batchSelection($actor, $ids, 'reset');
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($accounts->first()->assessment_period_id);
            $this->ensureIssuable($period);
            $accounts = $this->batchSelection($actor, $ids, 'reset', lock: true);
            $this->require($accounts->first()->assessment_period_id === $period->id, 'Periode akun berubah.');
            $reserved = DB::table('reviewer_issuances')->insertOrIgnore([
                'id' => $requestId,
                'assessment_period_id' => $period->id,
                'issued_by' => $actor->id,
                'created_at' => now(),
            ]);
            $this->require($reserved === 1, 'Permintaan telah diproses. Jangan kirim ulang formulir ini.');

            return $accounts->map(fn (ReviewerAccount $account): array => $this->reset($actor, $account))->all();
        }, 3);
    }

    public const array ACCESS_REASONS = [
        'operational' => 'Kebutuhan operasional',
        'mistake' => 'Koreksi pengaturan / pencabutan',
        'technical' => 'Gangguan teknis',
    ];

    /**
     * Keep existing credentials when changing expiry. A revoked account is
     * restored only with a new password. Never return plaintext to Livewire.
     */
    public function changeAccess(User $actor, array $ids, string $mode, ?CarbonInterface $deadline, string $reason): int
    {
        Validator::make(['mode' => $mode, 'reason' => $reason], [
            'mode' => ['required', 'in:extend,restore'],
            'reason' => ['required', Rule::in(array_keys(self::ACCESS_REASONS))],
        ])->validate();

        return DB::transaction(function () use ($actor, $ids, $mode, $deadline, $reason): int {
            $accounts = $this->batchSelection($actor, $ids, 'print');
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($accounts->first()->assessment_period_id);
            $this->ensureIssuable($period);
            $accounts = $this->batchSelection($actor, $ids, 'print', lock: true);
            $this->require($accounts->first()->assessment_period_id === $period->id, 'Periode akun berubah.');
            $newExpiry = $deadline?->toImmutable()->utc();
            $effective = $newExpiry ?? $period->ends_at;
            $this->require($effective > now() && $effective > $period->starts_at && $effective <= $period->ends_at,
                'Batas akses harus setelah waktu mulai dan saat ini, serta tidak melebihi tenggat periode.');
            foreach ($accounts as $account) {
                Gate::forUser($actor)->authorize('update', $account);
                $this->require(($account->revoked_at !== null) === ($mode === 'restore'),
                    $mode === 'restore' ? 'Pilih hanya akun yang dicabut.' : 'Akun dicabut harus diaktifkan kembali, bukan diperpanjang.');
                $oldExpiry = $account->expires_at?->min($period->ends_at) ?? $period->ends_at;
                $this->require($mode === 'restore' || $effective >= $oldExpiry, 'Batas akses baru tidak boleh lebih awal daripada batas akses sebelumnya.');
            }
            foreach ($accounts as $account) {
                $previous = $account->expires_at?->toIso8601String();
                $account->forceFill(['expires_at' => $newExpiry]);
                if ($mode === 'restore') {
                    $password = $this->password();
                    $account->forceFill(['revoked_at' => null, 'password' => $password, 'credential_version' => $account->credential_version + 1]);
                    $account->save();
                    app(ReviewerLetterSecrets::class)->store($account, $password);
                    unset($password);
                } else {
                    $account->save();
                }
                AuditEntry::record($mode === 'restore' ? 'reviewer.access_restored' : 'reviewer.access_extended', $account, $actor, [
                    'old_expiry' => $previous, 'new_expiry' => $newExpiry?->toIso8601String(),
                    'reason_code' => $reason, 'credential_version' => $account->credential_version,
                ]);
            }

            return $accounts->count();
        }, 3);
    }

    public function revoke(User $actor, ReviewerAccount $account): void
    {
        DB::transaction(function () use ($actor, $account): void {
            AssessmentPeriod::lockForUpdate()->findOrFail($account->assessment_period_id);
            $account = ReviewerAccount::lockForUpdate()->findOrFail($account->id);
            Gate::forUser($actor)->authorize('update', $account);
            app(ReviewerLetterSecrets::class)->forget($account);
            if ($account->revoked_at !== null) {
                return;
            }
            $account->forceFill(['revoked_at' => now(), 'credential_version' => $account->credential_version + 1])->save();
            AuditEntry::record('reviewer.revoked', $account, $actor);
        }, 3);
    }

    private function createAccount(AssessmentPeriod $period, #[\SensitiveParameter] string $password, ?string $expiration, string $prefix): ReviewerAccount
    {
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $username = ReviewerUsername::generate($prefix);
            $account = ReviewerAccount::createOrFirst(['username' => $username], [
                'assessment_period_id' => $period->id, 'password' => $password, 'expires_at' => $expiration,
            ]);
            if ($account->wasRecentlyCreated) {
                return $account;
            }
        }

        throw new \RuntimeException('Nama pengguna unik tidak dapat dibuat.');
    }

    private function ensureIssuable(AssessmentPeriod $period): void
    {
        $this->require(in_array($period->status, [PeriodStatus::Scheduled, PeriodStatus::Open], true) && now() < $period->ends_at, 'Jadwalkan periode aktif terlebih dahulu.');
    }

    private function password(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['issuance' => $message]);
        }
    }
}
