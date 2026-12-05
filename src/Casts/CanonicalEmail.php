<?php

declare(strict_types=1);

namespace EmailIntegrity\Casts;

use EmailIntegrity\EmailAddress;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Fills `email_canonical` on assignment: a cast, because `saveQuietly()` skips a `saving` hook.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
final readonly class CanonicalEmail implements CastsAttributes
{
    /** @internal */
    public const COLUMN = 'email_canonical';

    /** @param array<string, mixed> $attributes */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        // No canonical form: the address as typed, as a unique index lets any number of NULLs through.
        return [
            $key         => $value,
            self::COLUMN => EmailAddress::canonical($value) ?? (is_string($value) ? $value : null),
        ];
    }
}
