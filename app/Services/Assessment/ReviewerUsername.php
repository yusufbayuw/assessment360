<?php

namespace App\Services\Assessment;

use InvalidArgumentException;

final class ReviewerUsername
{
    public const string DEFAULT_PREFIX = 'RV';

    public const int MAX_PREFIX_LENGTH = 7;

    public const int MAX_LENGTH = 16;

    public const string PREFIX_PATTERN = '/\A[A-Z0-9]{1,7}\z/iD';

    public const string LOGIN_PATTERN = '/\A[A-Z0-9]{1,7}-[A-HJ-NP-Z2-9]{8}\z/iD';

    private const string ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function validPrefix(mixed $prefix): bool
    {
        return is_string($prefix) && preg_match(self::PREFIX_PATTERN, $prefix) === 1;
    }

    public static function normalizePrefix(string $prefix): string
    {
        if (! self::validPrefix($prefix)) {
            throw new InvalidArgumentException('Awalan nama pengguna penilai tidak valid.');
        }

        return strtoupper($prefix);
    }

    public static function generate(string $prefix): string
    {
        $username = self::normalizePrefix($prefix).'-';
        foreach (str_split(random_bytes(8)) as $byte) {
            $username .= self::ALPHABET[ord($byte) & 31];
        }

        return $username;
    }
}
