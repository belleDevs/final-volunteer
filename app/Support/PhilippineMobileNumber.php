<?php

namespace App\Support;

class PhilippineMobileNumber
{
    public static function toInternational(?string $number): ?string
    {
        $number = trim((string) $number);
        $number = preg_replace('/[\s().-]/', '', $number);

        if (!is_string($number)) {
            return null;
        }

        if (preg_match('/^09\d{9}$/', $number) === 1) {
            return '63'.substr($number, 1);
        }

        if (preg_match('/^\+?639\d{9}$/', $number) === 1) {
            return ltrim($number, '+');
        }

        return null;
    }
}
