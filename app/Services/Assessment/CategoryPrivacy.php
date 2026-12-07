<?php

namespace App\Services\Assessment;

/** Interpret only frozen policy data. Never consult mutable category defaults during release. */
final class CategoryPrivacy
{
    public const int DEFAULT_THRESHOLD = 3;

    public static function anonymous(array $category): bool
    {
        return ! $category['is_self'] && ($category['anonymous'] ?? true);
    }

    public static function threshold(array $category): ?int
    {
        if (! self::anonymous($category)) {
            return null;
        }

        // Old snapshots had no privacy fields. Keep their original floor.
        if (! array_key_exists('anonymous', $category)) {
            return self::DEFAULT_THRESHOLD;
        }

        // New frozen policies have one minimum; prior explicit snapshots retain
        // their original independent threshold and effective maximum.
        $threshold = array_key_exists('anonymity_threshold', $category)
            ? $category['anonymity_threshold'] : $category['minimum'];
        if (! is_int($threshold) || $threshold < 1 || $threshold > 1000) {
            throw new \DomainException('Ambang anonimitas beku tidak valid.');
        }

        return $threshold;
    }

    public static function effectiveMinimum(array $category): int
    {
        return $category['is_self'] ? 1 : max((int) $category['minimum'], self::threshold($category) ?? 1);
    }

    /** Interpret historical report metadata without rewriting published snapshots. */
    public static function reportMinimum(array $category): int
    {
        return $category['attributable_self'] ? 1 : max((int) ($category['minimum'] ?? 1), (int) ($category['anonymity_threshold'] ?? 1));
    }

    public static function label(array $category): string
    {
        if ($category['is_self']) {
            return 'Penilaian diri (tidak anonim)';
        }

        return self::anonymous($category)
            ? 'Anonim (identitas disembunyikan)'
            : 'Tidak anonim · skor dapat dikaitkan dengan penilai';
    }
}
