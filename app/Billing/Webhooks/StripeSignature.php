<?php

namespace App\Billing\Webhooks;

/**
 * Verifies the Stripe-Signature header: an HMAC-SHA256 of "timestamp.payload" with the
 * endpoint's signing secret, plus a timestamp check so old deliveries can't be replayed.
 */
final class StripeSignature
{
    public static function verify(string $payload, ?string $header, string $secret, int $toleranceSeconds, int $now): void
    {
        if ($secret === '') {
            throw new InvalidSignature('No signing secret.'); // anyone could sign with an empty one
        }
        if (! $header) {
            throw new InvalidSignature('Missing signature header.');
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === []) {
            throw new InvalidSignature('Malformed signature header.');
        }
        if (abs($now - $timestamp) > $toleranceSeconds) {
            throw new InvalidSignature('Signature timestamp is outside the tolerance.');
        }

        $expected = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return;
            }
        }

        throw new InvalidSignature('No matching signature.');
    }

    /** Builds a header the way Stripe does. Used by tests and the local webhook script. */
    public static function sign(string $payload, string $secret, int $timestamp): string
    {
        return "t={$timestamp},v1=".hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);
    }
}
