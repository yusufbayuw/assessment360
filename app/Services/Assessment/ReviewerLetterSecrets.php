<?php

namespace App\Services\Assessment;

use App\Enums\PeriodStatus;
use App\Models\ReviewerAccount;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use JsonException;

/**
 * Separate, application-key encrypted copy for confidential delivery only.
 * No Eloquent accessor, serialization, normal export or public relationship.
 */
final class ReviewerLetterSecrets
{
    public function store(ReviewerAccount $account, #[\SensitiveParameter] string $password): void
    {
        // Called only inside the same transaction that creates/rotates the hash.
        DB::table('reviewer_letter_secrets')->updateOrInsert(
            ['reviewer_account_id' => $account->id],
            ['ciphertext' => Crypt::encryptString(json_encode([
                'account_id' => $account->id,
                'version' => $account->credential_version,
                'hash_binding' => hash('sha256', $account->password),
                'password' => $password,
            ], JSON_THROW_ON_ERROR))],
        );
    }

    public function eligible(ReviewerAccount $account): bool
    {
        return $account->usable()
            && in_array($account->period->status, [PeriodStatus::Scheduled, PeriodStatus::Open], true);
    }

    /** Presence check for the confirmation view; never decrypt in a Livewire render. */
    public function available(User $actor, ReviewerAccount $account): bool
    {
        Gate::forUser($actor)->authorize('print', $account);

        return $this->eligible($account)
            && DB::table('reviewer_letter_secrets')->where('reviewer_account_id', $account->id)->exists();
    }

    /** Call under period and account locks after confirming confidential download. */
    public function recover(User $actor, ReviewerAccount $account): ?string
    {
        Gate::forUser($actor)->authorize('print', $account);
        if (! $this->eligible($account)) {
            return null;
        }

        $ciphertext = DB::table('reviewer_letter_secrets')->where('reviewer_account_id', $account->id)->value('ciphertext');
        if ($ciphertext === null) {
            return null; // Legacy hash-only account, or expired copy already purged.
        }

        try {
            $data = json_decode(Crypt::decryptString($ciphertext), true, 8, JSON_THROW_ON_ERROR);
            if (is_array($data)
                && ($data['account_id'] ?? null) === $account->id
                && ($data['version'] ?? null) === $account->credential_version
                && is_string($data['hash_binding'] ?? null)
                && hash_equals(hash('sha256', $account->password), $data['hash_binding'])
                && is_string($data['password'] ?? null)
                && $data['password'] !== '') {
                return $data['password'];
            }
        } catch (DecryptException|JsonException) {
            // Do not pass ciphertext, password, or original exception to error reporting.
        }

        throw ValidationException::withMessages(['issuance' => 'Salinan kredensial tidak dapat dipulihkan. Atur ulang kata sandi akun tersebut terlebih dahulu.']);
    }

    public function forget(ReviewerAccount $account): void
    {
        DB::table('reviewer_letter_secrets')->where('reviewer_account_id', $account->id)->delete();
    }

    public function purgeExpired(): int
    {
        return DB::table('reviewer_letter_secrets')->whereIn('reviewer_account_id',
            ReviewerAccount::query()->select('id')->where(function ($query): void {
                $query->whereNotNull('revoked_at')->orWhere('expires_at', '<=', now())
                    ->orWhereHas('period', fn ($period) => $period->where('ends_at', '<=', now())
                        ->orWhereIn('status', ['finalized', 'published', 'archived']));
            })
        )->delete();
    }
}
