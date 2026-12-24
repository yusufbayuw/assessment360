<?php

namespace App\Models;

use App\Services\Assessment\AdministrativeMasterData;
use App\Services\Assessment\RetentionReview;
use App\Services\Assessment\ReviewerUsername;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class ApplicationSetting extends Model
{
    public $incrementing = false;

    protected $guarded = [];

    public const array MODULES = [
        'master' => 'Master Data',
        'configuration' => 'Persiapan Penilaian',
        'reviewers' => 'Akun Penilai dan Surat',
        'assignments' => 'Mapping Penilai',
        'reviewer_portal' => 'Portal Penilai',
        'monitoring' => 'Monitoring Pengisian',
        'results' => 'Hasil dan Laporan',
        'development' => 'Tindak Lanjut',
    ];

    protected $attributes = [
        'id' => 1,
        'organization_name' => '',
        'application_name' => 'Assessment360',
        'timezone' => 'Asia/Jakarta',
        'locale' => 'id',
        'primary_color' => '#087E75',
        'document_prefix' => 'A360',
        'letter_show_assessed_employees' => false,
        'reviewer_username_prefix' => ReviewerUsername::DEFAULT_PREFIX,
        'draft_retention_days' => 30,
        'export_retention_hours' => 24,
    ];

    protected function casts(): array
    {
        return ['enabled_modules' => 'array', 'administrative_master_data' => 'array', 'retention_review_policy' => 'array', 'letter_show_assessed_employees' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $setting): void {
            if ($setting->isDirty('retention_review_policy')) {
                $setting->retention_review_policy = RetentionReview::normalize($setting->retention_review_policy);
            }
            if ($setting->isDirty('administrative_master_data')) {
                $setting->administrative_master_data = AdministrativeMasterData::normalize($setting->administrative_master_data);
            }
        });
    }

    public static function current(): self
    {
        return (Schema::hasTable('application_settings') ? self::find(1) : null) ?? new self;
    }

    public static function enabled(string $module): bool
    {
        $enabled = self::current()->enabled_modules;

        return array_key_exists($module, self::MODULES) && ($enabled === null || in_array($module, $enabled, true));
    }
}
