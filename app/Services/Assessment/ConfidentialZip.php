<?php

namespace App\Services\Assessment;

final class ConfidentialZip
{
    /** ZIP32 with application-generated part names, no temporary files or external resources. */
    public static function encode(#[\SensitiveParameter] array $files): string
    {
        $body = '';
        $directory = '';
        foreach ($files as $name => $content) {
            $compressed = gzdeflate($content, 6);
            if ($compressed === false) {
                throw new \RuntimeException('Berkas tidak dapat dibuat.');
            }
            $crc = crc32($content);
            $size = strlen($content);
            $packed = strlen($compressed);
            $length = strlen($name);
            $offset = strlen($body);
            $body .= pack('VvvvvvVVVvv', 0x04034B50, 20, 0, 8, 0, 33, $crc, $packed, $size, $length, 0).$name.$compressed;
            $directory .= pack('VvvvvvvVVVvvvvvVV', 0x02014B50, 20, 20, 0, 8, 0, 33, $crc, $packed, $size, $length, 0, 0, 0, 0, 0, $offset).$name;
        }

        return $body.$directory.pack('VvvvvVVv', 0x06054B50, 0, 0, count($files), count($files), strlen($directory), strlen($body), 0);
    }
}
