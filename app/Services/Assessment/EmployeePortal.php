<?php

namespace App\Services\Assessment;

use App\Enums\PeriodStatus;
use App\Models\AggregateResult;
use App\Models\ApplicationSetting;
use App\Models\AssessmentPeriod;
use App\Models\AuditEntry;
use App\Models\Employee;
use App\Models\EmployeePortalAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class EmployeePortal
{
    public static function results(): Builder
    {
        return AggregateResult::query()->whereHas('period', fn (Builder $period) => $period->whereIn('status', [PeriodStatus::Published->value, PeriodStatus::Archived->value])->whereNotNull('employee_portal_policy')->whereNotNull('published_at'));
    }

    public static function ownResults(int $employeeId): Builder
    {
        return self::results()->whereHas('participant', fn (Builder $people) => $people->where('employee_id', $employeeId));
    }

    public static function available(): bool
    {
        // Retain the pre-install/legacy reviewer landing page without querying absent tables.
        return ApplicationSetting::enabled('results') && Schema::hasTable('aggregate_results')
            && Schema::hasColumn('assessment_periods', 'employee_portal_policy') && self::results()->exists();
    }

    public static function canManage(?User $actor): bool
    {
        return ApplicationSetting::enabled('results') && ($actor?->hasPermission('employee_portal.manage') ?? false);
    }

    public static function validatePassword(string $password): void
    {
        Validator::make(['password' => $password], ['password' => ['required', 'string', 'min:12', 'max:72', function ($attribute, $value, $fail): void {
            if (strlen($value) > 72) {
                $fail('Kata sandi maksimal 72 byte.');
            }
        }]])->validate();
    }

    public function reset(User $actor, int $resultId, string $password): void
    {
        abort_unless(self::canManage($actor), 403);
        self::validatePassword($password);
        DB::transaction(function () use ($actor, $resultId, $password): void {
            $result = self::results()->with('participant')->findOrFail($resultId);
            $employee = Employee::lockForUpdate()->findOrFail($result->participant->employee_id);
            abort_unless($employee->active, 422);
            $account = EmployeePortalAccount::where('employee_id', $employee->id)->lockForUpdate()->first()
                ?? new EmployeePortalAccount(['employee_id' => $employee->id]);
            $account->fill(['password' => Hash::make($password), 'active' => true, 'must_change_password' => true, 'credential_version' => $account->credential_version + 1])->save();
            AuditEntry::record('employee_portal.credential_reset', $account, $actor, ['employee_id' => $employee->id]);
        }, 3);
    }

    public function revoke(User $actor, int $resultId): void
    {
        abort_unless(self::canManage($actor), 403);
        DB::transaction(function () use ($actor, $resultId): void {
            $result = self::results()->with('participant')->findOrFail($resultId);
            Employee::lockForUpdate()->findOrFail($result->participant->employee_id);
            $account = EmployeePortalAccount::where('employee_id', $result->participant->employee_id)->lockForUpdate()->firstOrFail();
            $account->update(['active' => false, 'credential_version' => $account->credential_version + 1]);
            AuditEntry::record('employee_portal.credential_revoked', $account, $actor, ['employee_id' => $account->employee_id]);
        }, 3);
    }

    public function acknowledge(EmployeePortalAccount $sessionAccount, int $resultId, array $data): void
    {
        abort_unless(ApplicationSetting::enabled('results'), 404);
        DB::transaction(function () use ($sessionAccount, $resultId, $data): void {
            $employee = Employee::lockForUpdate()->findOrFail($sessionAccount->employee_id);
            $account = EmployeePortalAccount::lockForUpdate()->findOrFail($sessionAccount->id);
            abort_unless($employee->active && $account->active && ! $account->must_change_password && $account->credential_version === $sessionAccount->credential_version, 403);
            $result = self::ownResults($employee->id)->with('period')->lockForUpdate()->findOrFail($resultId);
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($result->assessment_period_id);
            abort_unless($period->isReleased(), 403);
            $result->setRelation('period', $period);
            if ($result->acknowledgement()->exists()) {
                return;
            }
            abort_unless(EmployeePortalPolicy::canConfirm($result), 403);
            $data = Validator::make($data, ['confirmed' => ['accepted'], 'response' => ['nullable', 'string', 'max:2000'], 'clarification_requested' => ['sometimes', 'boolean']])->validate();
            $response = trim($data['response'] ?? '');
            $clarification = (bool) ($data['clarification_requested'] ?? false);
            if (($response !== '' || $clarification) && ! $result->period->employee_portal_policy['allow_response']) {
                abort(403);
            }
            if ($clarification && $response === '') {
                throw ValidationException::withMessages(['response' => 'Tuliskan hal yang perlu diklarifikasi.']);
            }
            $ack = $result->acknowledgement()->create(['confirmed_at' => now(), 'response' => $response === '' ? null : $response, 'clarification_requested' => $clarification]);
            AuditEntry::record('employee_portal.acknowledged', $ack, null, ['employee_id' => $employee->id, 'result_id' => $result->id, 'clarification_requested' => $clarification]);
        }, 3);
    }

    public function resolve(User $actor, int $resultId, string $resolution): void
    {
        abort_unless(self::canManage($actor), 403);
        $resolution = trim($resolution);
        Validator::make(['resolution' => $resolution], ['resolution' => ['required', 'string', 'max:2000']])->validate();
        DB::transaction(function () use ($actor, $resultId, $resolution): void {
            $result = self::results()->lockForUpdate()->findOrFail($resultId);
            abort_unless(AssessmentPeriod::lockForUpdate()->findOrFail($result->assessment_period_id)->isReleased(), 403);
            $ack = $result->acknowledgement()->lockForUpdate()->firstOrFail();
            abort_unless($ack->clarification_requested && $ack->resolved_at === null, 409);
            $ack->update(['resolution' => $resolution, 'resolved_by' => $actor->id, 'resolved_at' => now()]);
            AuditEntry::record('employee_portal.clarification_resolved', $ack, $actor, ['result_id' => $result->id]);
        }, 3);
    }

    public static function canCloseAdministratively(AggregateResult $result): bool
    {
        if (! $result->period->isReleased()
            || ($result->period->employee_portal_policy['confirmation'] ?? 'none') !== 'required'
            || $result->acknowledgement !== null || $result->administrativeFollowup !== null) {
            return false;
        }
        $employee = $result->participant->employee;
        $deadline = EmployeePortalPolicy::deadline($result->period);

        return ($deadline !== null && $deadline <= now())
            || ! $employee->active
            || ($employee->portalAccount !== null && ! $employee->portalAccount->active);
    }

    public function closeAdministratively(User $actor, int $resultId, string $reason): void
    {
        abort_unless(self::canManage($actor), 403);
        $reason = trim($reason);
        Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:500']])->validate();
        DB::transaction(function () use ($actor, $resultId, $reason): void {
            $candidate = self::results()->with('participant')->findOrFail($resultId);
            $employee = Employee::lockForUpdate()->findOrFail($candidate->participant->employee_id);
            $account = EmployeePortalAccount::where('employee_id', $employee->id)->lockForUpdate()->first();
            $result = self::results()->with('participant')->lockForUpdate()->findOrFail($resultId);
            $period = AssessmentPeriod::lockForUpdate()->findOrFail($result->assessment_period_id);
            $employee->setRelation('portalAccount', $account);
            $result->participant->setRelation('employee', $employee);
            $result->setRelation('period', $period);
            if (! self::canCloseAdministratively($result)) {
                throw ValidationException::withMessages(['reason' => 'Konfirmasi tidak memenuhi syarat penyelesaian administratif atau telah diproses.']);
            }
            $followup = $result->administrativeFollowup()->create(['recorded_by' => $actor->id, 'reason' => $reason]);
            AuditEntry::record('employee_portal.administratively_closed', $followup, $actor, ['result_id' => $result->id]);
        }, 3);
    }

    /** Deadline uses the same frozen policy and boundary as the employee receipt. */
    public static function overdueRequired(Builder $query): Builder
    {
        $periodIds = AssessmentPeriod::released()->where('employee_portal_policy->confirmation', 'required')
            ->get(['id', 'published_at', 'employee_portal_policy'])
            ->filter(fn (AssessmentPeriod $period): bool => ($deadline = EmployeePortalPolicy::deadline($period)) !== null && $deadline <= now())
            ->pluck('id');

        return $query->whereIn('assessment_period_id', $periodIds)->whereDoesntHave('acknowledgement')->whereDoesntHave('administrativeFollowup');
    }

    public static function status(AggregateResult $result): string
    {
        if (! $result->period->isReleased()) {
            return $result->period->result_validity->label();
        }
        if ($result->acknowledgement) {
            return $result->acknowledgement->statusLabel();
        }
        if (($result->period->employee_portal_policy['confirmation'] ?? 'none') === 'none') {
            return 'Hanya lihat hasil';
        }

        return EmployeePortalPolicy::canConfirm($result) ? 'Belum dikonfirmasi' : 'Tenggat terlewati';
    }
}
