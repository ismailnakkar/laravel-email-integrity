<?php

declare(strict_types=1);

namespace EmailIntegrity\Http;

/**
 * @internal Stopgap: symfony/resend-mailer (8.2.1) reads `created_at` only with up to six fraction digits, and Resend
 * also sends nine or none. Goes once Symfony parses any RFC 3339 date.
 */
final class ResendTimestamp
{
    private const RFC_3339 = '/^(?<seconds>\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(?<fraction>\d+))?(?<offset>Z|[+-]\d{2}:\d{2})$/';

    private const MICROSECOND_DIGITS = 6;

    /** The timestamp in Symfony's `Y-m-d\TH:i:s.uP`, or null when it is not RFC 3339. */
    public static function normalise(string $timestamp): ?string
    {
        if (preg_match(self::RFC_3339, $timestamp, $parts) !== 1) {
            return null;
        }

        $fraction = str_pad(substr($parts['fraction'], 0, self::MICROSECOND_DIGITS), self::MICROSECOND_DIGITS, '0');

        return "{$parts['seconds']}.{$fraction}{$parts['offset']}";
    }
}
