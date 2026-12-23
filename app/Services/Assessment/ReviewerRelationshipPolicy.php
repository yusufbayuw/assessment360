<?php

namespace App\Services\Assessment;

use App\Enums\RecipientType;
use App\Models\PeriodEmployee;
use App\Models\ReviewerAccount;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Assignment eligibility, independent of scoring and response anonymity. */
final class ReviewerRelationshipPolicy
{
    public const array TYPES = [
        'manual' => 'Manual (bebas memilih penilai non-diri)',
        'direct_supervisor' => 'Atasan langsung (data pegawai)',
        'direct_subordinate' => 'Bawahan langsung (data pegawai)',
        'position_supervisor' => 'Jabatan atasan langsung',
        'position_subordinate' => 'Jabatan bawahan langsung',
        'same_position' => 'Jabatan sama',
        'same_unit' => 'Unit yang sama',
        'external' => 'Penilai eksternal',
    ];

    /** Null preserves existing policies and historical comparison keys. */
    public static function normalize(mixed $policy, int $minimum, bool $self): ?array
    {
        if ($self || $policy === null || $policy === []) {
            return null;
        }
        $data = Validator::make(['relationship_policy' => $policy], [
            'relationship_policy' => ['array:type,cross_unit,allow_exception,target,maximum'],
            'relationship_policy.type' => ['required', Rule::in(array_keys(self::TYPES))],
            'relationship_policy.cross_unit' => ['sometimes', 'nullable', 'boolean'],
            'relationship_policy.allow_exception' => ['sometimes', 'nullable', 'boolean'],
            'relationship_policy.target' => ['nullable', 'integer', "between:$minimum,1000"],
            'relationship_policy.maximum' => ['nullable', 'integer', "between:$minimum,1000"],
        ])->validate()['relationship_policy'];
        $type = $data['type'];
        $target = isset($data['target']) ? (int) $data['target'] : null;
        $maximum = isset($data['maximum']) ? (int) $data['maximum'] : null;
        if ($target !== null && $maximum !== null && $target > $maximum) {
            throw ValidationException::withMessages(['relationship_policy' => 'Target penilai tidak boleh melebihi maksimum.']);
        }
        $crossUnit = in_array($type, ['direct_supervisor', 'direct_subordinate', 'position_supervisor', 'position_subordinate', 'same_position'], true)
            && (bool) ($data['cross_unit'] ?? false);
        $exception = $type !== 'manual' && (bool) ($data['allow_exception'] ?? false);
        if ($type === 'manual' && $target === null && $maximum === null) {
            return null;
        }

        return ['type' => $type, 'cross_unit' => $crossUnit, 'allow_exception' => $exception, 'target' => $target, 'maximum' => $maximum];
    }

    public static function matches(array $policy, ReviewerAccount $account, ?PeriodEmployee $reviewer, PeriodEmployee $participant): bool
    {
        $recipient = $account->recipient;
        $type = $policy['type'];
        if ($type === 'manual') {
            return true;
        }
        if ($type === 'external') {
            return $recipient !== null && in_array($recipient->type, [RecipientType::NamedExternal, RecipientType::UnidentifiedExternal], true);
        }
        $id = $recipient?->employee_id;
        if ($id === null || $id === $participant->employee_id) {
            return false;
        }
        // A direct supervisor can be outside the participant scope if cross-unit is allowed:
        // their identity is already frozen in the assessed employee's snapshot.
        if (! $policy['cross_unit'] && ($reviewer === null || $reviewer->organizational_unit_id !== $participant->organizational_unit_id)) {
            return false;
        }

        return match ($type) {
            'direct_supervisor' => ($participant->identity_snapshot['supervisor_id'] ?? null) === $id,
            'direct_subordinate' => ($reviewer?->identity_snapshot['supervisor_id'] ?? null) === $participant->employee_id,
            'position_supervisor' => $reviewer !== null && ($participant->identity_snapshot['position_parent_id'] ?? null) === $reviewer->position_id,
            'position_subordinate' => $reviewer !== null && ($reviewer->identity_snapshot['position_parent_id'] ?? null) === $participant->position_id,
            'same_position' => $reviewer !== null && $reviewer->position_id === $participant->position_id,
            'same_unit' => $reviewer !== null && $reviewer->organizational_unit_id === $participant->organizational_unit_id,
            default => false,
        };
    }
}
