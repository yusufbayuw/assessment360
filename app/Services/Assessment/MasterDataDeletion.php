<?php

namespace App\Services\Assessment;

use App\Models\Employee;
use App\Models\MasterRecord;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\ReviewerCategory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class MasterDataDeletion
{
    public function blockers(MasterRecord $record, bool $lock = false): array
    {
        $id = (int) $record->getKey();
        $references = match (true) {
            $record instanceof Employee => [
                ['employees', 'supervisor_id', 'Relasi atasan lama'],
                ['period_employees', 'employee_id', 'Peserta periode'],
                ['employee_portal_accounts', 'employee_id', 'Akun portal pegawai'],
                ['reviewer_recipients', 'employee_id', 'Referensi penerima akun penilai (rahasia)'],
                ['participant_plans', 'employee_id', 'Konfigurasi khusus peserta'],
                ['development_plans', 'responsible_employee_id', 'Penanggung jawab pengembangan'],
            ],
            $record instanceof OrganizationalUnit => [
                ['organizational_units', 'parent_id', 'Subunit'],
                ['employees', 'organizational_unit_id', 'Pegawai'],
                ['period_employees', 'organizational_unit_id', 'Peserta periode'],
                ['users', 'scope_unit_id', 'Cakupan pengguna administrasi'],
            ],
            $record instanceof Position => [
                ['positions', 'parent_id', 'Jabatan bawahan'],
                ['employees', 'position_id', 'Pegawai'],
                ['period_employees', 'position_id', 'Peserta periode'],
                ['period_instrument_rules', 'position_id', 'Aturan instrumen'],
            ],
            $record instanceof ReviewerCategory => [
                ['period_instrument_rules', 'reviewer_category_id', 'Aturan instrumen'],
                ['assessment_assignments', 'reviewer_category_id', 'Penugasan'],
                ['assessment_responses', 'reviewer_category_id', 'Respons penilaian'],
            ],
            default => throw new \DomainException('Jenis master data tidak didukung.'),
        };

        $blockers = [];
        foreach ($references as [$table, $column, $label]) {
            $query = DB::table($table)->where($column, $id);
            $count = $lock ? $query->lockForUpdate()->get([$column])->count() : $query->count();
            if ($count > 0) {
                $blockers[$label] = $count;
            }
        }

        $jsonReferences = match (true) {
            $record instanceof Employee => [
                ['assessment_periods', 'scope_employee_ids', 'Cakupan pegawai periode', fn (array $data): bool => in_array($id, array_map('intval', $data), true)],
                ['period_employees', 'identity_snapshot', 'Referensi atasan historis', fn (array $data): bool => (int) ($data['supervisor_id'] ?? 0) === $id],
            ],
            $record instanceof OrganizationalUnit => [
                ['assessment_periods', 'scope_unit_ids', 'Cakupan unit periode', fn (array $data): bool => in_array($id, array_map('intval', $data), true)],
                ['period_employees', 'identity_snapshot', 'Referensi unit induk historis', fn (array $data): bool => (int) ($data['unit_parent_id'] ?? 0) === $id],
            ],
            $record instanceof Position => [
                ['period_employees', 'identity_snapshot', 'Referensi jabatan induk historis', fn (array $data): bool => (int) ($data['position_parent_id'] ?? 0) === $id],
            ],
            $record instanceof ReviewerCategory => [
                ['scoring_policies', 'categories', 'Template pembobotan', fn (array $data): bool => $this->containsCategory($data, $id)],
                ['participant_plans', 'configuration', 'Konfigurasi khusus peserta', fn (array $data): bool => $this->containsCategory($data['categories'] ?? [], $id)],
                ['assessment_periods', 'frozen_scoring_policy', 'Kebijakan periode historis', fn (array $data): bool => array_key_exists($id, $data['categories'] ?? [])],
                ['period_employees', 'frozen_configuration', 'Konfigurasi peserta historis', fn (array $data): bool => array_key_exists($id, $data['categories'] ?? [])],
            ],
        };
        foreach ($jsonReferences as [$table, $column, $label, $matches]) {
            $query = DB::table($table)->select(['id', $column])->whereNotNull($column);
            if ($lock) {
                $query->lockForUpdate();
            }
            $count = 0;
            foreach ($query->lazyById(500) as $row) {
                $data = json_decode($row->{$column}, true, flags: JSON_THROW_ON_ERROR);
                if (is_array($data) && $matches($data)) {
                    $count++;
                }
            }
            if ($count > 0) {
                $blockers[$label] = $count;
            }
        }

        return $blockers;
    }

    public function assertDeletable(MasterRecord $record, bool $lock = false): void
    {
        if ($record->active) {
            throw ValidationException::withMessages(['delete' => 'Nonaktifkan data sebelum penghapusan permanen.']);
        }
        $blockers = $this->blockers($record, $lock);
        if ($blockers !== []) {
            throw ValidationException::withMessages(['delete' => 'Data masih digunakan: '.$this->description($blockers)]);
        }
    }

    public function delete(User $actor, MasterRecord $record): void
    {
        DB::transaction(function () use ($actor, $record): void {
            $fresh = $record->newQuery()->lockForUpdate()->findOrFail($record->getKey());
            Gate::forUser($actor)->authorize('delete', $fresh);
            $this->assertDeletable($fresh, true);
            $fresh->deleteAs($actor);
        }, 3);
    }

    public function description(array $blockers): string
    {
        return implode('; ', array_map(fn (string $label, int $count): string => "{$label}: {$count}", array_keys($blockers), array_values($blockers)));
    }

    private function containsCategory(array $categories, int $id): bool
    {
        foreach ($categories as $category) {
            if ((int) ($category['reviewer_category_id'] ?? 0) === $id) {
                return true;
            }
        }

        return false;
    }
}
