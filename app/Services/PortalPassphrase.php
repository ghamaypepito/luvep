<?php

namespace App\Services;

class PortalPassphrase
{
    private const SUFFIX_CHARACTERS = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    public function generate(): string
    {
        $lines = file(resource_path('portal-passphrase-words.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $words = array_values(array_filter($lines ?: [], fn (string $line) => ! str_starts_with($line, '#')));
        if (count($words) !== 1295) {
            throw new \RuntimeException('The portal passphrase word list is incomplete.');
        }

        $parts = [];
        for ($i = 0; $i < 4; $i++) {
            $parts[] = $words[random_int(0, count($words) - 1)];
        }
        $parts[0] = ucfirst($parts[0]);
        // A compact random suffix preserves the search space while shortening the password.
        $suffix = '';
        for ($i = 0; $i < 6; $i++) {
            $suffix .= self::SUFFIX_CHARACTERS[random_int(0, strlen(self::SUFFIX_CHARACTERS) - 1)];
        }
        $parts[] = $suffix;

        return implode('-', $parts);
    }
}
