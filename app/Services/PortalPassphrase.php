<?php

namespace App\Services;

class PortalPassphrase
{
    private const UPPERCASE = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    private const LETTERS = self::UPPERCASE.'abcdefghijklmnopqrstuvwxyz';

    public function generate(): string
    {
        $lines = file(resource_path('portal-passphrase-words.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $words = array_values(array_filter($lines ?: [], fn (string $line) => ! str_starts_with($line, '#')));
        if (count($words) !== 1295) {
            throw new \RuntimeException('The portal passphrase word list is incomplete.');
        }

        $parts = [];
        for ($i = 0; $i < 6; $i++) {
            $parts[] = $words[random_int(0, count($words) - 1)];
        }
        $parts[0] = ucfirst($parts[0]);
        $parts[] = (string) random_int(22, 99);

        return implode('-', $parts);
    }

    public function generateClientPassword(): string
    {
        $password = self::UPPERCASE[random_int(0, strlen(self::UPPERCASE) - 1)];
        for ($i = 0; $i < 9; $i++) {
            $password .= self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)];
        }

        return $password.sprintf('%02d', random_int(0, 99));
    }
}
