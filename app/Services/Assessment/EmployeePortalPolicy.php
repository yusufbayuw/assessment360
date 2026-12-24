<?php

namespace App\Services\Assessment;

use App\Enums\ResultStatus;
use App\Models\AggregateResult;
use App\Models\AssessmentPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class EmployeePortalPolicy
{
    public const array MODES = ['none' => 'Hanya lihat hasil', 'optional' => 'Konfirmasi opsional', 'required' => 'Konfirmasi wajib'];

    public const array DEFAULTS = ['enabled' => false, 'confirmation' => 'none', 'allow_response' => false, 'deadline_days' => null];

    public static function normalize(?array $value): ?array
    {
        $data = Validator::make(($value ?? []) + self::DEFAULTS, [
            'enabled' => ['required', 'boolean'],
            'confirmation' => ['required', Rule::in(array_keys(self::MODES))],
            'allow_response' => ['required', 'boolean'],
            'deadline_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ])->validate();

        if (! $data['enabled']) {
            return null;
        }

        return [
            'enabled' => true,
            'confirmation' => $data['confirmation'],
            'allow_response' => $data['confirmation'] !== 'none' && (bool) $data['allow_response'],
            'deadline_days' => $data['confirmation'] !== 'none' && isset($data['deadline_days']) ? (int) $data['deadline_days'] : null,
        ];
    }

    public static function deadline(AssessmentPeriod $period): ?CarbonImmutable
    {
        $days = $period->employee_portal_policy['deadline_days'] ?? null;

        return $days === null ? null : $period->published_at?->addDays($days);
    }

    public static function canConfirm(AggregateResult $result): bool
    {
        $deadline = self::deadline($result->period);

        return $result->period->isReleased() && in_array($result->period->employee_portal_policy['confirmation'] ?? 'none', ['optional', 'required'], true)
            && ($deadline === null || now() < $deadline);
    }

    /** Release only combined scores. Never expose category breakdowns, counts, identities or raw answers. */
    public static function employeeReport(AggregateResult $result): array
    {
        $overall = $result->report['overall'];
        $status = ResultStatus::from($overall['status']);
        // Non-self groups must meet a conservative privacy floor even if an organization's
        // administrator report allows a smaller or attributable group.
        foreach ($result->participant->scoringConfiguration($result->period)['categories'] as $category) {
            if ($category['weight'] > 0 && ! $category['is_self']
                && (! CategoryPrivacy::anonymous($category) || CategoryPrivacy::effectiveMinimum($category) < CategoryPrivacy::DEFAULT_THRESHOLD)) {
                return ['status' => ResultStatus::Suppressed, 'score' => null, 'dimensions' => [], 'band' => null, 'target_met' => null];
            }
        }
        $interpretation = ResultInterpretationPolicy::interpret($result->report, $result->period->result_interpretation_policy);

        return [
            'status' => $status,
            'score' => $status === ResultStatus::Valid ? $overall['score'] : null,
            'dimensions' => $status === ResultStatus::Valid ? array_values($overall['dimensions']) : [],
            'band' => $status === ResultStatus::Valid ? $interpretation['band'] : null,
            'target_met' => $status === ResultStatus::Valid ? $interpretation['target_met'] : null,
        ];
    }
}
