<?php

namespace App\Support\Webhooks;

/**
 * HMAC-SHA256 over "{timestamp}.{body}". Receivers recompute it with their
 * secret and reject requests whose timestamp is too old, which stops replays.
 */
class Signature
{
    public static function make(string $secret, int $timestamp, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    public static function verify(string $secret, int $timestamp, string $body, string $signature, int $toleranceSeconds = 300): bool
    {
        if (abs(time() - $timestamp) > $toleranceSeconds) {
            return false;
        }

        return hash_equals(self::make($secret, $timestamp, $body), $signature);
    }
}
