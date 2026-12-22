<?php

namespace App\Services;

class PortalPassphrase
{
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
}
