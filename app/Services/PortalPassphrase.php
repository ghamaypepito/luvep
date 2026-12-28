<?php

namespace App\Services;

class PortalPassphrase
{
    private const UPPERCASE = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    private const LETTERS = self::UPPERCASE.'abcdefghijklmnopqrstuvwxyz';

    public function generate(): string
    {
        $password = self::UPPERCASE[random_int(0, strlen(self::UPPERCASE) - 1)];
        for ($i = 0; $i < 9; $i++) {
            $password .= self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)];
        }

        return $password.sprintf('%02d', random_int(0, 99));
    }
}
