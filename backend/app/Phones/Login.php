<?php

namespace App\Phones;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The one username and password a tenant types into each of its phones. */
final class Login
{
    // No characters that are easy to confuse when typed on a phone.
    private const LETTERS = 'abcdefghjkmnpqrstuvwxyz23456789';

    public static function fresh(string $tenant): array
    {
        $base = Str::limit(Str::slug($tenant, ''), 12, '') ?: 'phones';
        do {
            $username = $base.random_int(1000, 9999);
        } while (DB::table('tenants')->where('phone_username', $username)->exists());

        return ['phone_username' => $username, 'phone_password' => encrypt(self::password())];
    }

    public static function password(): string
    {
        $pick = fn () => self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)];

        return implode('-', array_map(fn () => implode('', array_map($pick, range(1, 4))), range(1, 3)));
    }

    /** Forgive capitals, spaces and missing dashes. The secret itself is unchanged. */
    public static function tidy(string $typed): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($typed));
    }
}
