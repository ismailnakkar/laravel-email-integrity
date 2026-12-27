<?php

declare(strict_types=1);

namespace EmailIntegrity;

use Closure;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use RuntimeException;

/**
 * An address the mail provider reported as a complaint, a permanent bounce or its own block, or that an SMTP server
 * refused as invalid at send time: never mailed again.
 *
 * @property int $id
 * @property string $email
 * @property SuppressionReason $reason
 */
#[Table('suppressed_addresses')]
#[Fillable(['email', 'reason'])]
class SuppressedAddress extends Model
{
    /**
     * @internal Laravel's check of an address a mail provider takes: `strict` refuses a domain without a dot, and `filter`
     * (PHP's own check) one of bare digits such as `192.0.2.1`.
     */
    public const PROVIDER_FORMAT = 'email:strict,filter';

    /** Printable ASCII, 1 to 254 characters, not ending in a space: see key(). */
    private const STORABLE_KEY_PATTERN = '/^[\x20-\x7E]{0,253}[\x21-\x7E]$/D';

    /**
     * The inbox or the spelling, as the reason keysInbox(). Null for no address, over 254 characters (RFC 5321), outside
     * printable ASCII (a `_ci` collation folds `ｊａｃｋ@`, `jäck@` and KELVIN SIGN onto `jack@`), or ending in a space
     * (MariaDB ignores it when comparing).
     */
    public static function key(string $address, SuppressionReason $reason): ?string
    {
        $key = $reason->keysInbox()
            ? EmailAddress::canonical(EmailAddress::bare($address)) ?? EmailAddress::literal($address)
            : EmailAddress::literal($address);

        return $key !== null && preg_match(self::STORABLE_KEY_PATTERN, $key) === 1 ? $key : null;
    }

    /**
     * The row that stops mail to any of the addresses: a complaint on its inbox, or a bounce on its spelling. Null,
     * with no query, while suppression is off.
     */
    public static function blocking(string ...$addresses): ?self
    {
        if (! config('email-integrity.suppression.enabled')) {
            return null;
        }

        return self::rowsBlocking(...$addresses)->first();
    }

    /** EmailAddress::sendable() and not suppressed; false for a non-string. Unrelated to Laravel's `Mailable`. */
    public static function mailable(mixed $address): bool
    {
        return EmailAddress::sendable($address) && self::blocking($address) === null;
    }

    /**
     * Whether a mail sent to the address can arrive, for a link someone must open: mailable() and not unreachable(), in
     * one table read, as the row unreachable() looks for (`invalid`, keyed by the spelling) is one blocking() finds.
     */
    public static function deliverable(string $address): bool
    {
        return self::mailable($address) && ! self::unreachableByForm($address);
    }

    /**
     * Whether no mail can reach the address: by its form (unreachableByForm()), or, while suppression is on, because an
     * SMTP server refused it as invalid. A bounce or a complaint is not counted: that inbox exists.
     */
    public static function unreachable(string $address): bool
    {
        return self::unreachableByForm($address)
            || (config('email-integrity.suppression.enabled')
                && self::rowsBlocking($address)->where('reason', SuppressionReason::invalid)->exists());
    }

    /**
     * @internal unreachable() without the table: what Rules\AddressRules refuses, so a form never takes an address
     * unreachable() would then report.
     */
    public static function unreachableByForm(string $address): bool
    {
        return ! EmailAddress::sendable($address) || self::malformed($address);
    }

    /**
     * @internal Whether the form a row would hold, key() for `invalid`, fails PROVIDER_FORMAT: ` bob@gmail.com`,
     * `bob@gmail.com.` and `bob@münchen.de` fail as typed but fold onto a working inbox. True with no such form (outside
     * printable ASCII, or over 254 characters).
     */
    public static function malformed(string $address): bool
    {
        $key = self::key($address, SuppressionReason::invalid);

        return $key === null || Validator::make(['email' => $key], ['email' => self::PROVIDER_FORMAT])->fails();
    }

    /**
     * Insert-if-absent, so a redelivered event is a no-op. The first reason sticks, but a complaint takes over the row of
     * a bounce or a refusal, which blocks one spelling and not the inbox. True for a new row.
     */
    public static function suppress(string $address, SuppressionReason $reason): bool
    {
        $key = self::key($address, $reason);

        if ($key === null) {
            return false;
        }

        $row = self::query()->firstOrCreate(['email' => $key], ['reason' => $reason]);

        if (! $row->wasRecentlyCreated) {
            if ($reason->keysInbox() && ! $row->reason->keysInbox()) {
                $row->update(['reason' => $reason]);
            }

            return false;
        }

        Log::info('Mail address suppressed.', ['email' => $key, 'reason' => $reason->value]);

        // An unset env variable in the list is harmless: null is filtered out, and '' has no key.
        $own = array_values(array_filter((array)config('email-integrity.suppression.own_inboxes'), is_string(...)));

        if (in_array($key, self::keys($reason, ...$own), true)) {
            report(new RuntimeException(sprintf(
                'The site inbox %s is now suppressed (%s). Fix its mailbox, then lift it here%s.',
                $key,
                $reason->value,
                $reason->heldByProvider() ? ' and at the mail provider' : '',
            )));
        }

        return true;
    }

    /**
     * Deletes the rows blocking() would find for the address, saying whether the mail provider may still hold it
     * (ReleasedAddress::$heldByProvider), from the rows read before they go. Reads and deletes while suppression is off
     * too.
     */
    public static function release(string $address): ReleasedAddress
    {
        $rows = self::rowsBlocking($address)->get();

        // Nothing lifted says nothing of the provider's own list: it may hold the address still.
        if ($rows->isEmpty()) {
            return new ReleasedAddress(rows: 0, heldByProvider: true);
        }

        return new ReleasedAddress(
            rows: self::query()->whereKey($rows->modelKeys())->delete(),
            heldByProvider: $rows->contains(fn (self $row): bool => $row->reason->heldByProvider()),
        );
    }

    /**
     * Subquery for whereExists()/whereNotExists(): a row stops mail to the address in $emailColumn, keyed as key() keys
     * it: a bounce or an invalid on the spelling, a complaint on the inbox in $canonicalColumn (EmailAddress::canonical()
     * of the address, as laravel-email-integrity's cast writes it; the spelling where that is null, or with no column).
     * Both table-qualified. Nothing matches while suppression is off, as blocking() blocks nothing. SQL can't punycode
     * a domain, so an address with a non-ASCII domain never matches; the send guard still stops its mail.
     *
     * @return Closure(QueryBuilder): void
     */
    public static function matching(string $emailColumn, ?string $canonicalColumn = null): Closure
    {
        foreach (array_filter([$emailColumn, $canonicalColumn]) as $column) {
            if (! str_contains($column, '.')) {
                throw new InvalidArgumentException("SuppressedAddress::matching() needs a table-qualified column, such as 'users.email', not '{$column}'.");
            }
        }

        $byInbox = array_values(array_filter(SuppressionReason::cases(), static fn (SuppressionReason $reason): bool => $reason->keysInbox()));
        $bySpelling = array_values(array_filter(SuppressionReason::cases(), static fn (SuppressionReason $reason): bool => ! $reason->keysInbox()));
        $enabled = (bool)config('email-integrity.suppression.enabled');
        $table = (new self)->getTable();

        return static function (QueryBuilder $query) use ($emailColumn, $canonicalColumn, $byInbox, $bySpelling, $enabled, $table): void {
            // Aliased so an outer `suppressed_addresses.email` still means the outer row.
            $query->from("{$table} as matched_addresses");

            if (! $enabled) {
                $query->whereRaw('1 = 0');

                return;
            }
            $grammar = $query->getGrammar();
            // Every key is lowercased ASCII, so lower() is the same fold on every database, whatever the column's collation.
            $spelling = 'lower(' . $grammar->wrap($emailColumn) . ')';
            $inbox = $canonicalColumn === null ? $spelling : 'coalesce(' . $grammar->wrap($canonicalColumn) . ', ' . $spelling . ')';
            $key = $grammar->wrap('matched_addresses.email');

            $query->where(static fn (QueryBuilder $row) => $row
                ->where(static fn (QueryBuilder $bounce) => $bounce->whereIn('matched_addresses.reason', $bySpelling)
                    // @phpstan-ignore argument.type (not literal only for the column names, wrapped by the grammar)
                    ->whereRaw("{$key} = {$spelling}"))
                ->orWhere(static fn (QueryBuilder $complaint) => $complaint->whereIn('matched_addresses.reason', $byInbox)
                    // @phpstan-ignore argument.type (as above)
                    ->whereRaw("{$key} = {$inbox}")));
        };
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['reason' => SuppressionReason::class];
    }

    /**
     * The rows that stop mail to any of the addresses, each by the key of its own reason: a bounce of `jane@` says
     * nothing of `jane+work@`.
     *
     * @return Builder<self>
     */
    private static function rowsBlocking(string ...$addresses): Builder
    {
        return self::query()->where(static function (Builder $query) use ($addresses): void {
            foreach (SuppressionReason::cases() as $reason) {
                $query->orWhere(static fn (Builder $row) => $row
                    ->where('reason', $reason)
                    ->whereIn('email', self::keys($reason, ...$addresses)));
            }
        });
    }

    /** @return list<string> */
    private static function keys(SuppressionReason $reason, string ...$addresses): array
    {
        $keys = array_map(static fn (string $address): ?string => self::key($address, $reason), $addresses);

        return array_values(array_unique(array_filter($keys)));
    }
}
