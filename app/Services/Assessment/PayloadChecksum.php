<?php

namespace App\Services\Assessment;

class PayloadChecksum
{
    public static function of(array $payload): string
    {
        return hash('sha256', json_encode(self::canonical($payload), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    private static function canonical(array $payload): array
    {
        if (! array_is_list($payload)) {
            ksort($payload);
        }

        return array_map(fn (mixed $value): mixed => is_array($value) ? self::canonical($value) : $value, $payload);
    }
}
