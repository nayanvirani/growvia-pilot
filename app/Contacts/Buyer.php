<?php

namespace App\Contacts;

/** Recognises the same person in orders and in the customer list without writing the address on the order. */
class Buyer
{
    public static function key(int $tenant, ?string $email): ?string
    {
        $email = mb_strtolower(trim((string) $email));

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? substr(hash_hmac('sha256', "{$tenant}|{$email}", (string) config('app.key')), 0, 40) : null;
    }
}
