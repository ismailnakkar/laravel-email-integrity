<?php

declare(strict_types=1);

namespace EmailIntegrity\Tests;

use EmailIntegrity\SuppressedAddress;
use EmailIntegrity\SuppressionReason;
use EmailIntegrity\Tests\Fixtures\SingleRecipientParser;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Symfony\Component\RemoteEvent\Exception\ParseException;

/** Signed as Resend signs (Svix), with the `Name <address>` sender and recipients Resend sends. */
class SuppressionWebhookTest extends TestCase
{
    private const KEY = 'a-32-byte-shared-key-for-signing';

    protected function defineEnvironment($app): void
    {
        $app['config']->set('mail.default', 'array');
        $app['config']->set('mail.from.address', 'hello@example.com');
        $app['config']->set('email-integrity.suppression.enabled', true);
        $app['config']->set('email-integrity.suppression.webhook.secret', 'whsec_' . base64_encode(self::KEY));
    }

    public function test_a_complaint_blocks_every_spelling_of_the_inbox(): void
    {
        $this->deliver($this->event('email.complained', ['Jane <Jane.Doe+News@gmail.com>']))->assertNoContent();

        $this->assertSame(SuppressionReason::complained, SuppressedAddress::blocking('janedoe@googlemail.com')?->reason);
        $this->assertNotNull(SuppressedAddress::blocking('j.anedoe+other@gmail.com'));
    }

    public function test_a_permanent_bounce_blocks_only_its_literal_address(): void
    {
        $this->deliver($this->event('email.bounced', ['Member+Shop@Corp.Example'], ['bounce' => ['type' => 'Permanent', 'subType' => 'General']]))
            ->assertNoContent();

        $this->assertSame(SuppressionReason::bounced, SuppressedAddress::blocking('member+shop@corp.example')?->reason);
        $this->assertNull(SuppressedAddress::blocking('member@corp.example'));
        $this->assertNull(SuppressedAddress::blocking('member+other@corp.example'));
    }

    public function test_a_strangers_tagged_bounce_leaves_the_member_mailable(): void
    {
        $this->deliver($this->event('email.bounced', ['member+x@corp.example'], ['bounce' => ['type' => 'Permanent']]))
            ->assertNoContent();

        Mail::raw('Your reset link', fn ($message) => $message->to('member@corp.example'));

        $this->assertSame(1, $this->app->make('mailer')->getSymfonyTransport()->messages()->count());
    }

    public function test_a_lookalike_spelling_never_blocks_the_ascii_address(): void
    {
        $this->deliver($this->event('email.bounced', ['ｊａｃｋ@example.com', "jac\u{212A}@example.com", 'jäck@example.com'], ['bounce' => ['type' => 'Permanent']]))
            ->assertNoContent();

        $this->assertSame(0, SuppressedAddress::query()->count());
        Mail::raw('Your reset link', fn ($message) => $message->to('jack@example.com'));
        $this->assertSame(1, $this->app->make('mailer')->getSymfonyTransport()->messages()->count());
    }

    public function test_a_suppressed_event_blocks_the_address(): void
    {
        $this->deliver($this->event('email.suppressed', ['listed@example.com'], ['suppressed' => ['message' => 'On the account suppression list']]))
            ->assertNoContent();

        $this->assertSame(SuppressionReason::bounced, SuppressedAddress::blocking('listed@example.com')?->reason);
    }

    public function test_every_recipient_on_the_event_is_blocked(): void
    {
        $this->deliver($this->event('email.complained', ['one@example.com', 'Two@Example.com']))->assertNoContent();

        $this->assertNotNull(SuppressedAddress::blocking('one@example.com'));
        $this->assertNotNull(SuppressedAddress::blocking('two@example.com'));
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function harmlessEvents(): array
    {
        return [
            'a temporary bounce'          => ['email.bounced', ['bounce' => ['type' => 'Transient', 'subType' => 'MailboxFull']]],
            'a bounce with no type'       => ['email.bounced', []],
            'a quota failure'             => ['email.failed', ['failed' => ['reason' => 'reached_daily_quota']]],
            'a delivery'                  => ['email.delivered', []],
            'an open'                     => ['email.opened', []],
            'a type that is not a string' => ['email.bounced', ['bounce' => ['type' => ['Permanent']]]],
        ];
    }

    /** @param array<string, mixed> $data */
    #[DataProvider('harmlessEvents')]
    public function test_an_event_that_blocks_nothing_writes_nothing(string $type, array $data): void
    {
        $this->deliver($this->event($type, ['someone@example.com'], $data))->assertNoContent();

        $this->assertSame(0, SuppressedAddress::query()->count());
    }

    public function test_an_unsupported_signed_type_is_answered(): void
    {
        Log::spy();

        $this->deliver($this->event('email.scheduled', ['someone@example.com']))->assertNoContent();

        $this->assertSame(0, SuppressedAddress::query()->count());
        Log::shouldHaveReceived('warning')->with('Mail provider event the parser does not model ignored.', ['reason' => 'Unsupported event "email.scheduled".']);
    }

    public function test_an_unreadable_event_of_a_type_that_blocks_is_refused_and_reported(): void
    {
        Exceptions::fake();

        $this->deliver(['created_at' => '2026-10-03 09:15:42'] + $this->event('email.bounced', ['someone@example.com'], ['bounce' => ['type' => 'Permanent']]))
            ->assertStatus(406);

        $this->assertSame(0, SuppressedAddress::query()->count());
        Exceptions::assertReported(ParseException::class);
    }

    /** @return array<string, array{string}> */
    public static function resendTimestamps(): array
    {
        return [
            'nine fraction digits'  => ['2026-10-03T09:15:42.126418937Z'],
            'three fraction digits' => ['2026-10-03T09:15:42.126Z'],
            'no fraction'           => ['2026-10-03T09:15:42+00:00'],
        ];
    }

    #[DataProvider('resendTimestamps')]
    public function test_a_resend_timestamp_with_any_fraction_reaches_a_suppression(string $createdAt): void
    {
        Exceptions::fake();

        $this->deliver(['created_at' => $createdAt] + $this->event('email.complained', ['someone@example.com']))->assertNoContent();

        $this->assertSame(SuppressionReason::complained, SuppressedAddress::blocking('someone@example.com')?->reason);
        Exceptions::assertNothingReported();
    }

    public function test_a_forgery_with_a_long_fraction_is_refused_before_parsing(): void
    {
        Exceptions::fake();
        Log::spy();

        $this->deliver(['created_at' => '2026-10-03T09:15:42.126418937Z'] + $this->event('email.complained', ['victim@example.com']), 'the-wrong-key-entirely-for-svix!')
            ->assertStatus(406);

        $this->assertSame(0, SuppressedAddress::query()->count());
        Exceptions::assertNothingReported();
        Log::shouldHaveReceived('warning')->with('Mail provider webhook refused.', ['status' => 406, 'reason' => 'No signatures found matching the expected signature.']);
    }

    /** @return array<string, array{string, int, bool}> */
    public static function forgeries(): array
    {
        return [
            'a wrong key'       => ['the-wrong-key-entirely-for-svix!', 0, true],
            'a stale timestamp' => [self::KEY, 301, true],
            'no signature'      => [self::KEY, 0, false],
        ];
    }

    #[DataProvider('forgeries')]
    public function test_a_forgery_is_refused_with_the_parsers_status(string $key, int $age, bool $signed): void
    {
        Log::spy();

        $this->deliver($this->event('email.complained', ['victim@example.com']), $key, $age, $signed)->assertStatus(406);

        $this->assertSame(0, SuppressedAddress::query()->count());
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Mail provider webhook refused.'
            && $context['status'] === 406);
    }

    /** @return array<string, array{?string}> */
    public static function weakSecrets(): array
    {
        return [
            'missing'              => [null],
            'empty'                => [''],
            'the prefix alone'     => ['whsec_'],
            'a non-base64 tail'    => ['whsec_!!!'],
            'unprefixed junk'      => ['x'],
            'a key under 16 bytes' => ['whsec_' . base64_encode('fifteen-bytes!!')],
        ];
    }

    #[DataProvider('weakSecrets')]
    public function test_a_weak_secret_refuses_everything(?string $secret): void
    {
        Log::spy();
        config(['email-integrity.suppression.webhook.secret' => $secret]);

        $this->deliver($this->event('email.complained', ['victim@example.com']), key: base64_decode(Str::chopStart((string)$secret, 'whsec_')))
            ->assertUnauthorized();

        $this->assertSame(0, SuppressedAddress::query()->count());
        Log::shouldHaveReceived('warning')->with('Mail provider webhook refused: the signing secret is missing or too short.', []);
    }

    public function test_a_repeated_refusal_is_logged_once_every_five_minutes(): void
    {
        Log::spy();
        $forged = fn (): TestResponse => $this->deliver($this->event('email.complained', ['victim@example.com']), 'the-wrong-key-entirely-for-svix!');
        $warned = fn (string $reason) => Log::shouldHaveReceived('warning')->with('Mail provider webhook refused.', ['status' => 406, 'reason' => $reason]);

        $forged()->assertStatus(406);
        $forged()->assertStatus(406);
        $warned('No signatures found matching the expected signature.')->once();

        $this->deliver($this->event('email.complained', ['victim@example.com']), age: 301)->assertStatus(406);
        $warned('Timestamp is outside the allowed time window.')->once();

        $this->travel(301)->seconds();
        $forged()->assertStatus(406);
        $warned('No signatures found matching the expected signature.')->twice();
    }

    public function test_a_weak_secret_is_logged_once_every_five_minutes(): void
    {
        Log::spy();
        config(['email-integrity.suppression.webhook.secret' => null]);
        $refused = fn (): TestResponse => $this->deliver($this->event('email.complained', ['victim@example.com']))->assertUnauthorized();
        $warned = fn () => Log::shouldHaveReceived('warning')->with('Mail provider webhook refused: the signing secret is missing or too short.', []);

        $refused();
        $refused();
        $warned()->once();

        $this->travel(301)->seconds();
        $refused();
        $warned()->twice();
    }

    public function test_a_cache_that_keeps_nothing_logs_every_refusal(): void
    {
        Log::spy();
        config(['cache.default' => 'null']);
        $forged = fn (): TestResponse => $this->deliver($this->event('email.complained', ['victim@example.com']), 'the-wrong-key-entirely-for-svix!');

        $forged()->assertStatus(406);
        $forged()->assertStatus(406);
        Log::shouldHaveReceived('warning')->with('Mail provider webhook refused.', ['status' => 406, 'reason' => 'No signatures found matching the expected signature.'])->twice();
    }

    public function test_a_whsec_secret_is_decoded_strictly_for_any_parser(): void
    {
        config([
            'email-integrity.suppression.webhook.parser' => SingleRecipientParser::class,
            'email-integrity.suppression.webhook.secret' => 'whsec_' . str_repeat('!', 16),
        ]);

        $this->call('POST', '/email-integrity/webhook', server: ['CONTENT_TYPE' => 'application/json'], content: '{"recipient": "victim@example.com"}')
            ->assertUnauthorized();
    }

    /** @return array<string, array{string}> */
    public static function foreignSenders(): array
    {
        return [
            'another domain on the same account' => ['Other <hello@example.org>'],
            'a lookalike domain'                 => ['Example <hello@evil-example.com>'],
        ];
    }

    #[DataProvider('foreignSenders')]
    public function test_an_event_for_another_sending_domain_is_ignored(string $from): void
    {
        Log::spy();

        $this->deliver($this->event('email.complained', ['someone@example.com'], ['from' => $from]))->assertNoContent();

        $this->assertSame(0, SuppressedAddress::query()->count());
        Log::shouldHaveReceived('info')->with('Mail provider event for another sending domain ignored.', ['event' => 'spam', 'from' => $from]);
    }

    public function test_a_subdomain_of_the_sending_domain_counts_as_ours(): void
    {
        $this->deliver($this->event('email.complained', ['someone@example.com'], ['from' => 'Example <notify@mail.example.com>']))
            ->assertNoContent();

        $this->assertNotNull(SuppressedAddress::blocking('someone@example.com'));
    }

    public function test_an_empty_subject_survives_the_input_middleware(): void
    {
        $this->deliver($this->event('email.complained', ['someone@example.com'], ['subject' => '']))->assertNoContent();

        $this->assertNotNull(SuppressedAddress::blocking('someone@example.com'));
    }

    public function test_another_parser_with_no_sender_names_its_one_recipient(): void
    {
        config([
            'email-integrity.suppression.webhook.parser' => SingleRecipientParser::class,
            'email-integrity.suppression.webhook.secret' => 'plain-shared-secret-of-32-chars!',
        ]);

        $this->call('POST', '/email-integrity/webhook', server: [
            'CONTENT_TYPE'  => 'application/json',
            'HTTP_X_SECRET' => 'plain-shared-secret-of-32-chars!',
        ], content: '{"recipient": "Jane <Jane.Doe@gmail.com>"}')->assertNoContent();

        $this->assertSame(SuppressionReason::complained, SuppressedAddress::blocking('janedoe@gmail.com')?->reason);
    }

    public function test_an_unset_sender_address_is_refused_so_the_provider_retries(): void
    {
        config(['mail.from.address' => null]);

        $this->withoutExceptionHandling();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('mail.from.address');

        $this->deliver($this->event('email.complained', ['someone@example.com']));
    }

    public function test_the_webhook_refuses_to_run_while_suppression_is_off(): void
    {
        config(['email-integrity.suppression.enabled' => false]);

        $this->withoutExceptionHandling();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('email-integrity.suppression.enabled');

        $this->deliver($this->event('email.complained', ['someone@example.com']));
    }

    /** @return array<string, array{string}> */
    public static function unusableParsers(): array
    {
        return [
            'a class that is not installed' => ['Vendor\\Missing\\RequestParser'],
            'a class that is not a parser'  => [stdClass::class],
        ];
    }

    #[DataProvider('unusableParsers')]
    public function test_an_unusable_parser_names_the_install(string $parser): void
    {
        config(['email-integrity.suppression.webhook.parser' => $parser]);

        $this->withoutExceptionHandling();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('composer require');

        $this->deliver($this->event('email.complained', ['someone@example.com']));
    }

    /**
     * @param  list<string>  $to
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function event(string $type, array $to, array $data = []): array
    {
        return [
            'type'       => $type,
            'created_at' => '2026-10-03T09:15:42.126Z',
            'data'       => [
                'created_at' => '2026-10-03T09:15:41.894719+00:00',
                'email_id'   => '56761188-7520-42d8-8898-ff6fc54ce618',
                'from'       => 'Example <hello@example.com>',
                'to'         => $to,
                'subject'    => 'Confirm your email address',
                ...$data,
            ],
        ];
    }

    /** @param array<string, mixed> $payload */
    private function deliver(array $payload, string $key = self::KEY, int $age = 0, bool $signed = true): TestResponse
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $id = 'msg_2abc';
        $timestamp = time() - $age;
        $signature = base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $key, true));

        return $this->call('POST', '/email-integrity/webhook', server: ['CONTENT_TYPE' => 'application/json'] + ($signed ? [
            'HTTP_SVIX_ID'        => $id,
            'HTTP_SVIX_TIMESTAMP' => (string)$timestamp,
            // Space-separated entries: a secret rotation puts two in flight.
            'HTTP_SVIX_SIGNATURE' => 'v1,b2xkZXIta2V5LXNpZ25hdHVyZQ== v1,' . $signature,
        ] : []), content: $body);
    }
}
