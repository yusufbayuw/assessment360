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
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class MasterSpreadsheet
{
    public const array TYPES = [
        'units' => 'Unit Organisasi',
        'positions' => 'Jabatan',
        'employees' => 'Pegawai',
        'categories' => 'Kategori Penilai',
    ];

    private const array MAPPINGS = [
        'units' => [OrganizationalUnit::class, 'code', ['code' => 'kode', 'name' => 'nama', 'type' => 'jenis', 'parent_id' => 'kode_induk', 'active' => 'aktif']],
        'positions' => [Position::class, 'code', ['code' => 'kode', 'name' => 'nama', 'category' => 'kategori', 'level' => 'tingkat', 'active' => 'aktif']],
        'employees' => [Employee::class, 'employee_number', [
            'employee_number' => 'nomor_pegawai', 'full_name' => 'nama_lengkap', 'organizational_unit_id' => 'kode_unit',
            'position_id' => 'kode_jabatan', 'supervisor_id' => 'nomor_atasan', 'employment_status' => 'status_kepegawaian', 'active' => 'aktif',
        ]],
        'categories' => [ReviewerCategory::class, 'code', ['code' => 'kode', 'name' => 'nama', 'is_self' => 'penilaian_diri', 'active' => 'aktif']],
    ];

    public function model(string $type): string
    {
        return $this->config($type)[0];
    }

    public function headers(string $type): array
    {
        return array_values($this->config($type)[2]);
    }

    public function preview(User $actor, string $type, array $rows): array
    {
        Gate::forUser($actor)->authorize('create', $this->model($type));

        return $this->plan($type, $rows);
    }

    public function apply(User $actor, string $type, array $rows): int
    {
        $model = $this->model($type);
        Gate::forUser($actor)->authorize('create', $model);
        [, $key] = $this->config($type);

        return DB::transaction(function () use ($actor, $type, $rows, $model, $key): int {
            $records = $model::orderBy('id')->lockForUpdate()->get()->keyBy($key);
            $plan = $this->plan($type, $rows);
            $relationship = match ($type) {
                'employees' => 'supervisor_id',
                'units' => 'parent_id',
                default => null,
            };
            foreach ($plan as $entry) {
                $attributes = $entry['attributes'];
                if ($relationship !== null) {
                    $attributes[$relationship] = null;
                }
                $code = $attributes[$key];
                $existing = $records->get($code);
                if ($existing === null) {
                    $records[$code] = $model::create($attributes);
                } else {
                    Gate::forUser($actor)->authorize('update', $existing);
                    $existing->fill($attributes)->save();
                }
            }
            if ($relationship !== null) {
                foreach ($plan as $entry) {
                    if ($entry['parent'] !== null) {
                        $records[$entry['attributes'][$key]]->update([$relationship => $records[$entry['parent']]->id]);
                    }
                }
            }

            return count($plan);
        }, 3);
    }

    public function records(User $actor, string $type): iterable
    {
        [$model, $key, $columns] = $this->config($type);
        Gate::forUser($actor)->authorize('viewAny', $model);
        $relations = match ($type) {
            'employees' => ['organizationalUnit', 'position', 'supervisor'],
            'units' => ['parent'],
            default => [],
        };

        foreach ($model::query()->with($relations)->lazyById(500) as $record) {
            yield array_map(function (string $field) use ($record) {
                return match ($field) {
                    'organizational_unit_id' => $record->organizationalUnit->code,
                    'position_id' => $record->position->code,
                    'supervisor_id' => $record->supervisor?->employee_number,
                    'parent_id' => $record->parent?->code,
                    'active', 'is_self' => $record->getAttribute($field) ? 'Ya' : 'Tidak',
                    default => $record->getAttribute($field),
                };
            }, array_keys($columns));
        }
    }

    private function plan(string $type, array $rows): array
    {
        [$model, $key, $columns] = $this->config($type);
        $existing = $model::pluck('id', $key);
        $known = array_fill_keys([...$existing->keys()->all(), ...array_column($rows, $columns[$key])], true);
        $units = $type === 'employees' ? OrganizationalUnit::pluck('id', 'code') : collect();
        $positions = $type === 'employees' ? Position::pluck('id', 'code') : collect();
        $plan = [];
        $seen = [];
        foreach ($rows as $row) {
            $number = $row['row'];
            $attributes = [];
            $parent = null;
            foreach ($columns as $field => $header) {
                $value = $row[$header];
                switch ($field) {
                    case 'organizational_unit_id':
                    case 'position_id':
                        $value = ($field === 'organizational_unit_id' ? $units : $positions)->get($value);
                        $this->require($value !== null, $number, "Referensi {$header} tidak ditemukan.");
                        break;
                    case 'supervisor_id':
                    case 'parent_id':
                        $parent = $value === '' ? null : $value;
                        $this->require($parent === null || isset($known[$parent]), $number, "Referensi {$header} tidak ditemukan.");

                        continue 2;
                    case 'active':
                    case 'is_self':
                        $value = $this->boolean($value, $number, $header);
                        break;
                    default:
                        $rules = match ($field) {
                            'level' => ['required', 'integer', 'between:0,65535'],
                            'code', 'employee_number' => ['required', 'string', 'max:50'],
                            'type', 'employment_status' => ['required', 'string', 'max:80'],
                            'category' => ['required', 'string', 'max:100'],
                            default => ['required', 'string', 'max:255'],
                        };
                        $this->require(Validator::make([$header => $value], [$header => $rules])->passes(), $number, "Nilai {$header} tidak valid.");
                }
                $attributes[$field] = $value;
            }
            $code = $attributes[$key];
            $normalizedCode = mb_strtolower($code);
            $this->require(! isset($seen[$normalizedCode]), $number, 'Kode duplikat di dalam berkas.');
            $this->require($parent === null || $parent !== $code, $number, 'Hierarki tidak boleh merujuk pada dirinya sendiri.');
            $seen[$normalizedCode] = true;
            $plan[] = [
                'row' => $number, 'key' => $code, 'label' => $attributes['name'] ?? $attributes['full_name'],
                'operation' => $existing->has($code) ? 'Perbarui' : 'Buat',
                'attributes' => $attributes, 'parent' => $parent,
            ];
        }

        if (in_array($type, ['units', 'employees'], true)) {
            $this->checkHierarchy($type, $plan);
        }

        return $plan;
    }

    private function checkHierarchy(string $type, array $plan): void
    {
        [$model, $key] = $this->config($type);
        $foreignKey = $type === 'units' ? 'parent_id' : 'supervisor_id';
        $records = $model::get(['id', $key, $foreignKey])->keyBy('id');
        $parents = [];
        foreach ($records as $record) {
            /** @var MasterRecord $record */
            $parents[$record->getAttribute($key)] = $records->get($record->getAttribute($foreignKey))?->getAttribute($key);
        }
        foreach ($plan as $entry) {
            $parents[$entry['key']] = $entry['parent'];
        }
        foreach ($plan as $entry) {
            $cursor = $entry['key'];
            $seen = [];
            while ($cursor !== null) {
                $this->require(! isset($seen[$cursor]), $entry['row'], 'Hierarki tidak boleh membentuk siklus.');
                $seen[$cursor] = true;
                $cursor = $parents[$cursor] ?? null;
            }
        }
    }

    private function boolean(string $value, int $number, string $header): bool
    {
        return match (strtolower($value)) {
            '1', 'ya', 'true' => true,
            '0', 'tidak', 'false' => false,
            default => throw ValidationException::withMessages(['file' => "Baris {$number}: gunakan Ya atau Tidak untuk {$header}."]),
        };
    }

    private function config(string $type): array
    {
        return self::MAPPINGS[$type] ?? abort(404);
    }

    private function require(bool $condition, int $line, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['file' => "Baris {$line}: {$message}"]);
        }
    }
}
