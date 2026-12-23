<?php

namespace App\Services\Assessment;

use App\Models\ApplicationSetting;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class AdministrativeMasterData
{
    public const array GROUPS = [
        'development' => 'Jenis aktivitas pengembangan',
        'period' => 'Alasan perubahan periode',
        'assignment' => 'Alasan koreksi penugasan',
        'access' => 'Alasan perubahan akses penilai',
    ];

    public const array DEFAULTS = [
        'development' => ['training' => 'Rekomendasi Pelatihan', 'follow_up' => 'Aktivitas Tindak Lanjut', 'coaching' => 'Pendampingan'],
        'period' => ['technical' => 'Gangguan teknis', 'operational' => 'Kebutuhan operasional', 'calendar' => 'Perubahan kalender'],
        'assignment' => ['mistake' => 'Kesalahan mapping', 'replacement' => 'Penggantian penilai', 'scope' => 'Perubahan kebutuhan penugasan', 'technical' => 'Gangguan teknis'],
        'access' => ['operational' => 'Kebutuhan operasional', 'mistake' => 'Koreksi pengaturan / pencabutan', 'technical' => 'Gangguan teknis'],
    ];

    public static function rows(?array $stored = null): array
    {
        return $stored ?? array_map(fn (array $options): array => array_map(
            fn (string $code, string $label): array => ['code' => $code, 'label' => $label],
            array_keys($options), array_values($options),
        ), self::DEFAULTS);
    }

    public static function normalize(?array $data): ?array
    {
        if ($data === null) {
            return null;
        }

        $rules = ['administrative_master_data' => ['required', 'array:'.implode(',', array_keys(self::GROUPS))]];
        foreach (self::GROUPS as $group => $label) {
            $key = 'administrative_master_data.'.$group;
            $rules[$key] = ['required', 'array', 'min:1', 'max:50'];
            $rules[$key.'.*'] = ['array:code,label'];
            $rules[$key.'.*.code'] = ['required', 'string', 'max:40', 'regex:/^[a-z][a-z0-9_]*$/D', 'distinct:strict'];
            $rules[$key.'.*.label'] = ['required', 'string', 'max:80'];
        }
        $validated = Validator::make(['administrative_master_data' => $data], $rules)->validate()['administrative_master_data'];
        $normalized = [];
        foreach (self::GROUPS as $group => $label) {
            $seen = [];
            foreach ($validated[$group] as $row) {
                $name = trim($row['label']);
                if ($name === '' || isset($seen[mb_strtolower($name)])) {
                    throw ValidationException::withMessages(['administrative_master_data.'.$group => 'Nama pilihan wajib unik dan tidak kosong.']);
                }
                $seen[mb_strtolower($name)] = true;
                $normalized[$group][] = ['code' => $row['code'], 'label' => $name];
            }
        }

        return $normalized === self::rows() ? null : $normalized;
    }

    public static function options(string $group): array
    {
        return array_column(self::rows(ApplicationSetting::current()->administrative_master_data)[$group], 'label', 'code');
    }

    public static function reasonLabel(string $group, string $code): string
    {
        $label = self::options($group)[$code] ?? null;
        if ($label === null) {
            throw ValidationException::withMessages(['reason' => 'Pilih alasan yang masih tersedia.']);
        }

        return $label;
    }
}
