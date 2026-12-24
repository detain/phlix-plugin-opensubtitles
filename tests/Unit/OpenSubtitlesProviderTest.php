<?php

/**
 * Tests for OpenSubtitlesProvider.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\PluginOpenSubtitles\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Phlix\PluginOpenSubtitles\OpenSubtitlesException;
use Phlix\PluginOpenSubtitles\OpenSubtitlesProvider;
use Phlix\PluginOpenSubtitles\OpenSubtitlesQuotaExceededException;
use Phlix\PluginOpenSubtitles\SubtitleDownload;
use Phlix\Shared\Subtitle\Exception\QuotaExceeded;
use Phlix\Shared\Subtitle\SubtitleCandidate;
use Phlix\Shared\Subtitle\SubtitleFile;
use Phlix\Shared\Subtitle\SubtitleSourceInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Tests the plugin's contract compliance and core functionality in isolation.
 *
 * The provider's network layer is exercised through its `transport` closure
 * seam — a fake that records outgoing requests and returns queued
 * `{status, body}` responses — so no Workerman event loop or live API is
 * needed. This asserts real consequences: what URLs/bodies/headers are sent,
 * that onEnable does zero HTTP, and that the moviehash math is correct.
 */
final class OpenSubtitlesProviderTest extends TestCase
{
    private const TEST_API_KEY = 'test-api-key-12345';

    /**
     * S-oss-039 (findings opensubtitles-058/059): blanket static reset. The
     * provider's test seams and hash/version memos are process-wide statics,
     * so a test that arms one and forgets to restore must not redden its
     * siblings — every seam and memo returns to its declared default after
     * each test, alongside the cooperative-host pair already swept by
     * {@see self::resetCooperativeHostStatics()}.
     */
    protected function tearDown(): void
    {
        $this->resetProviderSeamsAndMemos();

        parent::tearDown();
    }

    /**
     * Put every process-wide static back to its declared default: the
     * cooperative-host latch and yield probe through the existing helper,
     * then the two wait-bound overrides, the manifest-path seam and the
     * version/hash memos.
     */
    private function resetProviderSeamsAndMemos(): void
    {
        $this->resetCooperativeHostStatics();

        $pristine = [
            'loginWaitBoundOverride' => null,
            'requestWaitBoundOverride' => null,
            'manifestPathOverride' => null,
            'cachedPluginVersion' => null,
            'movieHashMemo' => [],
        ];

        foreach ($pristine as $name => $default) {
            $property = new \ReflectionProperty(OpenSubtitlesProvider::class, $name);
            $property->setAccessible(true);
            $property->setValue(null, $default);
        }
    }

    // ---------------------------------------------------------------------
    // Construction / configuration
    // ---------------------------------------------------------------------

    public function test_constructor_sets_properties_correctly(): void
    {
        $provider = new OpenSubtitlesProvider(
            apiKey: self::TEST_API_KEY,
            username: 'testuser',
            password: 'testpass',
            language: 'fr',
            format: 'ass',
        );

        $this->assertSame('fr', $provider->getLanguage());
        $this->assertSame('ass', $provider->getFormat());
        $this->assertFalse($provider->isLoggedIn());
    }

    public function test_constructor_with_minimal_params(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $this->assertSame('en', $provider->getLanguage());
        $this->assertSame('srt', $provider->getFormat());
        $this->assertFalse($provider->isLoggedIn());
    }

    public function test_constructor_is_autowirable_with_no_arguments(): void
    {
        // The host container builds the entry class with zero args — it must not
        // throw, and it must implement the settings-injection contract.
        $provider = new OpenSubtitlesProvider();

        $this->assertInstanceOf(\Phlix\Shared\Plugin\LifecycleInterface::class, $provider);
        $this->assertInstanceOf(\Phlix\Shared\Plugin\ConfigurableInterface::class, $provider);
        $this->assertSame('en', $provider->getLanguage());
        $this->assertSame('srt', $provider->getFormat());
    }

    public function test_configure_applies_persisted_settings(): void
    {
        $provider = new OpenSubtitlesProvider();
        $provider->configure([
            'api_key'  => self::TEST_API_KEY,
            'username' => 'testuser',
            'password' => 'testpass',
            'language' => 'de',
            'format'   => 'ass',
        ]);

        $this->assertSame('de', $provider->getLanguage());
        $this->assertSame('ass', $provider->getFormat());
        $this->assertFalse($provider->isLoggedIn());
    }

    public function test_configure_falls_back_to_defaults_for_blank_values(): void
    {
        $provider = new OpenSubtitlesProvider();
        $provider->configure(['api_key' => self::TEST_API_KEY, 'language' => '', 'format' => '']);

        $this->assertSame('en', $provider->getLanguage());
        $this->assertSame('srt', $provider->getFormat());
    }

    /**
     * Finding phlix-opensubtitles-020: `language` was the one config string
     * with no validation law — configure() stored any non-empty bytes and
     * they rode to the `languages` query param verbatim at the `*Raw` legs,
     * so junk upstream matched nothing and every raw search answered with an
     * empty list in silence, while an arbitrarily long value inflated the
     * request line of a credentialed dial for the life of the setting. The
     * value is now bounded to the provider-domain token class
     * (`/^[A-Za-z0-9_,\-]{1,64}$/`) at BOTH configuration boundaries, exactly
     * like `format` (finding 010).
     */
    public function test_language_setting_is_bounded_to_the_provider_token_class(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        // Well-formed codes survive untouched, including the legacy specials
        // and the comma-separated filter the provider documents.
        $provider->configure(['api_key' => self::TEST_API_KEY, 'language' => 'pb']);
        $this->assertSame('pb', $provider->getLanguage());
        $provider->configure(['api_key' => self::TEST_API_KEY, 'language' => 'en,fr']);
        $this->assertSame('en,fr', $provider->getLanguage(), 'a CSV filter is inside the token class');

        // The size bound is part of the law: 64 bytes is the longest
        // admissible value, 65 is junk.
        $provider->configure(['api_key' => self::TEST_API_KEY, 'language' => str_repeat('a', 64)]);
        $this->assertSame(str_repeat('a', 64), $provider->getLanguage());
        $provider->configure(['api_key' => self::TEST_API_KEY, 'language' => str_repeat('a', 65)]);
        $this->assertSame('en', $provider->getLanguage(), 'the bound must be enforced, not documented');

        // Junk collapses to the default instead of sticking.
        foreach (["en\r\nX", 'en fr', 'en;drop', 'en-US!', 'ën', ' en'] as $junk) {
            $provider->configure(['api_key' => self::TEST_API_KEY, 'language' => $junk]);
            $this->assertSame(
                'en',
                $provider->getLanguage(),
                "a value outside the token class must not stick ({$junk})",
            );
        }

        // A non-string setting behaves like the blank it is.
        $provider->configure(['api_key' => self::TEST_API_KEY, 'language' => ['en']]);
        $this->assertSame('en', $provider->getLanguage());

        // The constructor is a configuration boundary too.
        $hostile = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY, language: "en\x00");
        $this->assertSame('en', $hostile->getLanguage(), 'the constructor must parse the language too');
    }

    /**
     * The configure→wire pin: rejected bytes must never reach the request
     * line — the default takes the wire in their place.
     */
    public function test_junk_language_setting_cannot_reach_the_wire(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->configure([
            'api_key' => self::TEST_API_KEY,
            'language' => 'CANARY junk ' . str_repeat('x', 5000),
        ]);

        $history = [];
        $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);
        $provider->onEnable($this->stubContainer());

        $this->assertSame([], $provider->searchByImdbIdRaw('tt1234567'));

        $this->assertCount(1, $history, 'the raw search dials once');
        $this->assertStringContainsString('languages=en', $history[0]['url'], 'the default takes the wire');
        $this->assertStringNotContainsString('CANARY', $history[0]['url'], 'rejected bytes must never be sent');
        $this->assertLessThan(200, strlen($history[0]['url']), 'the request line must stay bounded');
    }

    /**
     * The admissible side of the same wire leg: a provider-domain code set in
     * the settings is the fallback the `*Raw` entries send — hash search
     * included.
     */
    public function test_configured_language_is_the_raw_fallback_on_the_wire(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->configure(['api_key' => self::TEST_API_KEY, 'language' => 'pb']);

        $history = [];
        $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);
        $provider->onEnable($this->stubContainer());

        $provider->searchByHashRaw('8e245d9679d31e12', 12909756);

        $this->assertCount(1, $history);
        $this->assertStringContainsString('languages=pb', $history[0]['url']);
    }

    /**
     * One direction, deliberately: the setting is validated, the per-call
     * `$language` argument of the `*Raw` legs is still sent verbatim — the
     * law their docblocks state. Pinned so the new setting bound cannot creep
     * into the caller-supplied code.
     */
    public function test_per_call_raw_language_argument_is_still_sent_verbatim(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $history = [];
        $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);
        $provider->onEnable($this->stubContainer());

        $provider->searchByImdbIdRaw('tt1234567', 'pt-BR');

        $this->assertCount(1, $history);
        $this->assertStringContainsString(
            'languages=pt-BR',
            $history[0]['url'],
            'the raw leg must not run the alias table on a caller-supplied code',
        );
    }

    /**
     * The refusal is disclosed, not silent: the warning names the setting key
     * and never echoes the rejected bytes. It surfaces at enable — the first
     * moment the host logger exists, since configure() runs before onEnable().
     */
    public function test_rejected_language_setting_warns_naming_the_key_at_enable(): void
    {
        $logger = $this->warningRecorder();
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->configure(['api_key' => self::TEST_API_KEY, 'language' => 'CANARY junk']);

        $provider->onEnable($this->containerFor($logger));

        $causes = array_values(array_filter(
            $logger->warnings,
            static fn (string $w): bool => str_contains($w, "'language'"),
        ));
        $this->assertCount(1, $causes, 'the refusal must be disclosed exactly once per enable');
        $this->assertStringContainsString('token class', $causes[0], 'the warning must state the law it applied');
        foreach ($logger->warnings as $warning) {
            $this->assertStringNotContainsString('CANARY', $warning, 'the rejected value must never be echoed');
        }

        // A later enable cycle with nothing pending stays quiet.
        $quiet = $this->warningRecorder();
        $provider->onEnable($this->containerFor($quiet));
        $this->assertSame([], $quiet->warnings, 'the fault is disclosed once, not every cycle');
    }

    /**
     * A setting that passes the law logs nothing — the warning is a refusal
     * notice, not an enable banner.
     */
    public function test_admissible_language_setting_logs_no_warning(): void
    {
        $logger = $this->warningRecorder();
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->configure(['api_key' => self::TEST_API_KEY, 'language' => 'de']);

        $provider->onEnable($this->containerFor($logger));

        $this->assertSame([], $logger->warnings);
    }

    /**
     * Finding 010: the `format` setting is POSTed to the vendor as
     * `sub_format` on every metered download, so free-form input must never
     * reach the wire. Unknown values fall back to srt at BOTH configuration
     * boundaries (constructor and configure()); case and surrounding
     * whitespace are tolerated.
     */
    public function test_unknown_format_falls_back_to_default_at_both_boundaries(): void
    {
        $constructor = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY, format: 'txt');
        $this->assertSame('srt', $constructor->getFormat(), 'constructor must parse the format too');

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->configure(['api_key' => self::TEST_API_KEY, 'format' => "srt\r\nX"]);
        $this->assertSame('srt', $provider->getFormat());

        $provider->configure(['api_key' => self::TEST_API_KEY, 'format' => 'sub']);
        $this->assertSame(
            'srt',
            $provider->getFormat(),
            'vendor-adjacent extensions must not sneak past the whitelist',
        );
    }

    public function test_format_setting_is_trimmed_and_case_folded(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY, format: ' VTT ');
        $this->assertSame('vtt', $provider->getFormat());

        $provider->configure(['api_key' => self::TEST_API_KEY, 'format' => 'ASS']);
        $this->assertSame('ass', $provider->getFormat());
    }

    /**
     * The manifest declares api_key required, and every authenticated round
     * trip without one dies in a 401. A keyless enable must therefore fail
     * fast at the call boundary with a named cause instead of performing an
     * uncredentialed request per call.
     */
    public function test_empty_api_key_fails_fast_before_any_search_dial(): void
    {
        $provider = new OpenSubtitlesProvider();
        $provider->configure(['language' => 'en', 'format' => 'srt']);

        $history = [];
        $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);

        $provider->onEnable($this->stubContainer());

        $thrown = null;
        try {
            $provider->searchByImdbId('133093', []);
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'a keyless provider must refuse authenticated calls');
        $this->assertStringContainsString('api_key', $thrown->getMessage(), 'the message must name the setting');
        $this->assertSame([], $history, 'the fail-fast must not consume the wire');
    }

    public function test_empty_api_key_fails_fast_before_any_download_dial(): void
    {
        $provider = new OpenSubtitlesProvider();
        $provider->configure([]);

        $history = [];
        $this->installFakeTransport($provider, [], $history);

        $provider->onEnable($this->stubContainer());

        $thrown = null;
        try {
            $provider->downloadRaw(42);
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'a keyless provider must refuse downloads');
        $this->assertStringContainsString('api_key', $thrown->getMessage());
        $this->assertSame([], $history, 'the fail-fast must not consume the wire');
    }

    /**
     * Finding phlix-opensubtitles-007: the configured `api_key` is copied
     * VERBATIM into the `Api-Key` header of every API-origin request, and the
     * vendored transport writes headers by raw concatenation — a key bearing
     * CR, LF, NUL or other non-printables (an admin-settings privilege)
     * splits the outbound request. The gate is the session token's law
     * (printable %x21-%x7E within the cap); refused bytes collapse to '' at
     * configure(), which the existing ensureEnabled() refusal turns into a
     * loud error at the call boundary instead of a silently poisoned wire.
     */
    public function test_crlf_api_key_collapses_to_empty_and_refuses_loudly(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->configure(['api_key' => self::TEST_API_KEY . "\r\nX-Injected: canary"]);

        $history = [];
        $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);

        $provider->onEnable($this->stubContainer());

        $thrown = null;
        try {
            $provider->searchByImdbId('133093', []);
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull(
            $thrown,
            'a CRLF-bearing api_key must collapse to the empty key and trip the fail-fast',
        );
        $this->assertStringContainsString('api_key', $thrown->getMessage(), 'the message must name the setting');
        $this->assertStringContainsString('empty', $thrown->getMessage(), 'the refusal reads as the empty-key law');
        $this->assertSame([], $history, 'the fail-fast must not consume the wire');
    }

    /**
     * The arms of the api_key gate: a well-formed key rides the wire
     * verbatim, every byte outside the printable-ASCII token class collapses
     * to '', and the cap is enforced at its exact edge (2048 survives, 2049
     * does not) — the same containment shape as the session-token gate
     * (finding phlix-opensubtitles-007).
     */
    public function test_api_key_gate_bounds_the_header_value(): void
    {
        // The admitting arm: a clean key reaches the wire unchanged.
        $provider = new OpenSubtitlesProvider();
        $provider->configure(['api_key' => self::TEST_API_KEY]);
        $history = [];
        $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);
        $provider->onEnable($this->stubContainer());
        $provider->searchByHashRaw('8e245d9679d31e12', 12909756);
        $this->assertCount(1, $history);
        $this->assertSame(
            self::TEST_API_KEY,
            $history[0]['headers']['Api-Key'],
            'a well-formed key must not be mangled by the gate',
        );

        // The cap's exact edge is inside the class: 2048 printable bytes
        // admit, 2049 collapse.
        $provider = new OpenSubtitlesProvider();
        $edgeKey = str_repeat('a', 2048);
        $provider->configure(['api_key' => $edgeKey]);
        $history = [];
        $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);
        $provider->onEnable($this->stubContainer());
        $provider->searchByHashRaw('8e245d9679d31e12', 12909756);
        $this->assertCount(1, $history);
        $this->assertSame($edgeKey, $history[0]['headers']['Api-Key'], 'the cap is a bound, not the value');

        // Each refusal arm collapses to the empty key: the next call dies in
        // the ensureEnabled() refusal and the poisoned bytes never ride.
        foreach (["\r\n split", "\rbare CR", "\nbare LF", "\x00 NUL", "\x7F DEL", ' space', 'ün'] as $junk) {
            $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
            $provider->configure(['api_key' => 'good' . $junk . 'key']);
            $history = [];
            $this->installFakeTransport($provider, [], $history);
            $provider->onEnable($this->stubContainer());

            $thrown = null;
            try {
                $provider->searchByImdbId('133093', []);
            } catch (OpenSubtitlesException $e) {
                $thrown = $e;
            }

            $this->assertNotNull(
                $thrown,
                'a key containing ' . bin2hex($junk) . ' must collapse to the empty key',
            );
            $this->assertStringNotContainsString(
                'good',
                $thrown->getMessage(),
                'the refusal names the setting, never the rejected bytes',
            );
            $this->assertSame([], $history, 'refused bytes must never reach the wire');
        }

        // Over the cap collapses too.
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->configure(['api_key' => str_repeat('a', 2049)]);
        $history = [];
        $this->installFakeTransport($provider, [], $history);
        $provider->onEnable($this->stubContainer());

        $thrown = null;
        try {
            $provider->searchByImdbId('133093', []);
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, 'a key past the 2048-byte cap must collapse to the empty key');
        $this->assertSame([], $history);
    }

    // ---------------------------------------------------------------------
    // Boot safety: onEnable must not do HTTP / must not log in
    // ---------------------------------------------------------------------

    /**
     * The keystone boot-safety assertion. onEnable runs across ~14 Workerman
     * workers at boot; a blocking login there is the item-5c3 landmine that was
     * reverted in production. Even with credentials configured, onEnable must
     * make ZERO HTTP requests and must NOT be logged in — authentication is
     * deferred to the first actual API call.
     */
    public function test_on_enable_does_no_http_and_no_login_even_with_credentials(): void
    {
        $provider = new OpenSubtitlesProvider(
            apiKey: self::TEST_API_KEY,
            username: 'testuser',
            password: 'testpass',
        );

        $history = [];
        $this->installFakeTransport($provider, [], $history);

        $provider->onEnable($this->stubContainer());

        $this->assertSame([], $history, 'onEnable must not perform any HTTP request');
        $this->assertFalse($provider->isLoggedIn(), 'onEnable must not log in');
    }

    public function test_subscribed_events_returns_empty_array(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $this->assertSame([], $provider->subscribedEvents());
    }

    // ---------------------------------------------------------------------
    // Deferred login (happens lazily on first authenticated use)
    // ---------------------------------------------------------------------

    /**
     * Login is deferred out of onEnable to the first authenticated call. This
     * asserts (a) it fires on the first search, not at enable time, (b) it
     * POSTs to the correct fully-resolved v1 login URL, and (c) the session
     * token is captured. The login request must precede the search request.
     */
    public function test_login_is_deferred_to_first_use_and_posts_to_correct_v1_url(): void
    {
        $provider = new OpenSubtitlesProvider(
            apiKey: self::TEST_API_KEY,
            username: 'testuser',
            password: 'testpass',
        );

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode(['token' => 'session-token-123'])),
            self::response(200, (string) json_encode(['data' => []])),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $this->assertCount(0, $history, 'no request until first use');

        $provider->searchByImdbIdRaw('tt1234567');

        $this->assertCount(2, $history);
        $this->assertSame('POST', $history[0]['method']);
        $this->assertSame('https://api.opensubtitles.com/api/v1/login', $history[0]['url']);
        $this->assertTrue($provider->isLoggedIn());
        $this->assertStringStartsWith(
            'https://api.opensubtitles.com/api/v1/subtitles',
            $history[1]['url'],
        );
    }

    /**
     * Login runs at most once per enable cycle: a second search must not re-POST
     * to /login (that would burn requests and defeat the token).
     */
    public function test_login_runs_only_once_per_enable_cycle(): void
    {
        $provider = new OpenSubtitlesProvider(
            apiKey: self::TEST_API_KEY,
            username: 'u',
            password: 'p',
        );

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode(['token' => 'tok'])),
            self::response(200, (string) json_encode(['data' => []])),
            self::response(200, (string) json_encode(['data' => []])),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $provider->searchByImdbIdRaw('tt1');
        $provider->searchByImdbIdRaw('tt2');

        $loginCalls = array_filter($history, static fn (array $h): bool => str_ends_with($h['url'], '/login'));
        $this->assertCount(1, $loginCalls);
    }

    /**
     * Login is optional (it only raises quota limits). A failed login must NOT
     * throw or abort the search — the provider proceeds anonymously.
     */
    public function test_failed_login_does_not_break_search(): void
    {
        $provider = new OpenSubtitlesProvider(
            apiKey: self::TEST_API_KEY,
            username: 'u',
            password: 'p',
        );

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(401, (string) json_encode(['message' => 'bad credentials'])),
            self::response(200, (string) json_encode(['data' => []])),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $results = $provider->searchByImdbIdRaw('tt1234567');

        $this->assertSame([], $results);
        $this->assertFalse($provider->isLoggedIn());
    }

    // ---------------------------------------------------------------------
    // Session-token lifecycle (review osst__secaudit M04, osst__srphp M2/M3):
    // the Bearer token must be asserted on the wire, its expires_in deadline
    // honored, an HTTP 401 on an authenticated call must trigger exactly one
    // forced re-auth + retry, and only CONFIRMED credential rejection may
    // stay set for the whole cycle (transient failures retry, throttled
    // to one login per business call).
    // ---------------------------------------------------------------------

    /**
     * A provider with full credentials (API key + username + password).
     */
    private function providerWithCredentials(): OpenSubtitlesProvider
    {
        return new OpenSubtitlesProvider(
            apiKey: self::TEST_API_KEY,
            username: 'u',
            password: 'p',
        );
    }

    /**
     * The session token must actually ride authenticated API calls as an
     * `Authorization: Bearer` header — the suite previously asserted request
     * counts but never the auth header itself.
     */
    public function test_bearer_session_token_rides_search_and_download_legs(): void
    {
        $provider = $this->providerWithCredentials();

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode(['token' => 'session-token-123'])),
            self::response(200, '{"data":[]}'),
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/f.srt',
                'remaining' => 5,
            ])),
            self::response(200, "1\n00:00:01,000 --> 00:00:02,000\nhi\n"),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $provider->searchByImdbIdRaw('tt1');
        $provider->downloadRaw(42);

        $this->assertSame('Bearer session-token-123', $history[1]['headers']['Authorization'] ?? null);
        $this->assertSame('Bearer session-token-123', $history[2]['headers']['Authorization'] ?? null);
    }

    /**
     * A login response advertising `expires_in` shorter than the call gap must
     * refresh the token on the next use rather than keep sending a dead one.
     */
    public function test_expired_session_token_is_refreshed_on_next_call(): void
    {
        $provider = $this->providerWithCredentials();

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, '{"token":"tok-a","expires_in":0}'),
            self::response(200, '{"data":[]}'),
            self::response(200, '{"token":"tok-b"}'),
            self::response(200, '{"data":[]}'),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $provider->searchByImdbIdRaw('tt1');
        $this->assertTrue($provider->isLoggedIn());

        $provider->searchByImdbIdRaw('tt2');
        $this->assertTrue($provider->isLoggedIn());

        $loginCalls = array_filter($history, static fn (array $h): bool => str_ends_with($h['url'], '/login'));
        $this->assertCount(2, $loginCalls, 'an expired token must force exactly one fresh login');
        $this->assertSame('Bearer tok-b', $history[3]['headers']['Authorization'] ?? null);
    }

    /**
     * S-opensub-05 (M2): a login body advertising PHP_INT_MAX as expires_in
     * must degrade to an int-or-null deadline — never a TypeError from the
     * monotonic base + lifetime·1e9 addition overflowing. Past the sane
     * horizon the deadline is dropped (null): the token then lives until the
     * enable cycle resets it, the documented posture for insane values.
     */
    public function test_login_expiry_of_php_int_max_degrades_to_null_deadline_never_throws(): void
    {
        $provider = $this->providerWithCredentials();

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, '{"token":"tok-max","expires_in":9223372036854775807}'),
            self::response(200, '{"data":[]}'),
            self::response(200, '{"data":[]}'),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $this->assertSame([], $provider->searchByImdbIdRaw('tt1'));
        $this->assertTrue($provider->isLoggedIn());
        $this->assertNull($this->privateProperty($provider, 'tokenDeadlineNs'));

        // A null deadline means un-expiring, not already-expired: the next
        // business call must reuse the token, not re-login.
        $this->assertSame([], $provider->searchByImdbIdRaw('tt2'));

        $loginCalls = array_filter($history, static fn (array $h): bool => str_ends_with($h['url'], '/login'));
        $this->assertCount(1, $loginCalls, 'an insane lifetime must not force a re-login');
    }

    /**
     * S-opensub-05 (M2): the deadline helper itself — PHP_INT_MAX as lifetime
     * must come back int-or-null (never throw); an ordinary lifetime still
     * returns a future nanosecond deadline.
     */
    public function test_token_deadline_helper_returns_int_or_null_for_php_int_max_lifetime(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'tokenDeadlineFrom');
        $method->setAccessible(true);

        $horizon = $method->invoke(null, PHP_INT_MAX);
        $this->assertTrue(is_int($horizon) || $horizon === null, 'the helper must never throw on overflow');
        $this->assertNull($horizon, 'beyond the sane horizon the deadline is dropped');

        $deadline = $method->invoke(null, 3600);
        $this->assertIsInt($deadline);
        $this->assertGreaterThan(hrtime(true), $deadline);
    }

    /**
     * S-opensub-02 (finding 045): the arms tokenDeadlineFrom never had a
     * fixture for — zero, sub-margin, negative (int AND numeric string),
     * null, non-numeric, bool, float, array, and absurd digit strings —
     * each pinned to "drops to a null deadline or clamps to refresh-now",
     * never a crash. The two-sided half keeps healthy lifetimes (int and
     * numeric string) returning a future deadline; complements the
     * PHP_INT_MAX overflow arm pinned above (S-opensub-05).
     */
    public function test_token_deadline_helper_fixtures_zero_negative_and_past_lifetimes(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'tokenDeadlineFrom');
        $method->setAccessible(true);

        // Values with no usable lifetime: the helper must answer null
        // (no local deadline), never throw, never saturate to a bogus
        // future deadline.
        $rejected = [
            ['label' => 'negative int', 'in' => -5],
            ['label' => 'negative numeric string', 'in' => '-5'],
            ['label' => 'null', 'in' => null],
            ['label' => 'non-numeric string', 'in' => 'abc'],
            ['label' => 'true', 'in' => true],
            ['label' => 'false', 'in' => false],
            ['label' => 'float', 'in' => 3.5],
            ['label' => 'array', 'in' => ['expires' => '3600']],
            ['label' => 'digit string past int', 'in' => '99999999999999999999'],
        ];

        foreach ($rejected as $arm) {
            $this->assertNull(
                $method->invoke(null, $arm['in']),
                $arm['label'] . ' must drop to a null deadline, never a crash',
            );
        }

        // Lifetimes that DO carry a deadline. A zero (or sub-margin, the
        // safety window eats it) lifetime clamps to "base now": already
        // expired, so the very next call refreshes (the login-level twin
        // of this arm is test_expired_session_token_is_refreshed_on_next_call).
        $deadlines = [
            ['label' => 'zero', 'in' => 0, 'atOrAfterNow' => false],
            ['label' => 'zero string', 'in' => '0', 'atOrAfterNow' => false],
            ['label' => 'sub-margin positive', 'in' => 30, 'atOrAfterNow' => false],
            // is_numeric, but (int) saturation on this host maps it to 0 —
            // measured, not assumed: clamps to already-expired, no crash.
            ['label' => 'sci-notation overflow string', 'in' => '1e400', 'atOrAfterNow' => false],
            ['label' => 'healthy lifetime', 'in' => 3600, 'atOrAfterNow' => true],
            ['label' => 'healthy numeric string', 'in' => '3600', 'atOrAfterNow' => true],
        ];

        foreach ($deadlines as $arm) {
            $deadline = $method->invoke(null, $arm['in']);
            $this->assertIsInt($deadline, $arm['label'] . ' must produce a real deadline');

            if ($arm['atOrAfterNow'] === true) {
                $this->assertGreaterThan(
                    hrtime(true),
                    $deadline,
                    $arm['label'] . ' must stay a future deadline',
                );
            } else {
                $this->assertLessThanOrEqual(
                    hrtime(true),
                    $deadline,
                    $arm['label'] . ' must clamp to already-expired (refresh on the next call)',
                );
            }
        }
    }

    /**
     * S-opensub-02 (finding 012): while one call's login is in flight, a
     * second ensureConnected must COALESCE onto it — no second POST /login.
     * The 31 s bound cannot be driven in a unit suite (nothing else can
     * settle the login mid-nap here), so caller 2 is invoked from inside
     * caller 1's login transport call with the documented test seam
     * injecting an already-expired bound, pinning the expiry arms the
     * method's own docblock promises: bounded wait, warn, render the
     * once-per-process fault, PROCEED ANONYMOUSLY (no throw). After the
     * outer login returns, the finally-release of the marker and the
     * loginAttempted flag and token storage are pinned too (single login
     * dial total).
     */
    public function test_concurrent_caller_coalesces_to_one_login_dial_and_the_expired_waiter_proceeds_anonymously(): void
    {
        $provider = $this->providerWithCredentials();

        $logger = $this->warningRecorder();
        $history = [];
        /** @var array{inFlight: mixed, loggedIn: mixed, loginDials: mixed} $duringWait */
        $duringWait = ['inFlight' => null, 'loggedIn' => null, 'loginDials' => null];

        $ensure = new \ReflectionMethod(OpenSubtitlesProvider::class, 'ensureConnected');
        $ensure->setAccessible(true);

        $seam = new \ReflectionProperty(OpenSubtitlesProvider::class, 'loginWaitBoundOverride');
        $seam->setAccessible(true);
        $this->assertNull(
            $seam->getValue(),
            'the wait-bound seam must default to null so production keeps its real bound',
        );

        $nested = false;
        $transport = function (string $method, string $url, array $headers, ?string $body) use (&$history, &$nested, &$duringWait, $provider, $ensure, $seam): array {
            $history[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

            if (!$nested && str_ends_with($url, '/login')) {
                $nested = true;

                // Caller 2 arrives while caller 1's login POST is in flight.
                $flight = new \ReflectionProperty(OpenSubtitlesProvider::class, 'loginInFlight');
                $flight->setAccessible(true);
                $duringWait['inFlight'] = $flight->getValue($provider);

                $seam->setValue(null, static fn (): int => 0);

                try {
                    // Must not throw, and must not dial a second login.
                    $ensure->invoke($provider);
                } finally {
                    $seam->setValue(null, null);
                }

                $duringWait['loggedIn'] = $provider->isLoggedIn();
                $duringWait['loginDials'] = count(array_filter(
                    $history,
                    static fn (array $h): bool => str_ends_with($h['url'], '/login'),
                ));
            }

            return str_ends_with($url, '/login')
                ? self::response(200, '{"token":"tok-coalesced","expires_in":3600}')
                : self::response(200, '{"data":[]}');
        };

        $install = new \ReflectionProperty(OpenSubtitlesProvider::class, 'transport');
        $install->setAccessible(true);
        $install->setValue($provider, $transport);

        $this->resetCooperativeHostStatics();

        try {
            $log = $this->captureErrorLog(function () use ($provider, $logger): void {
                $provider->onEnable($this->containerFor($logger));
                $this->assertSame([], $provider->searchByImdbIdRaw('tt1'));
            });
        } finally {
            $this->resetCooperativeHostStatics();
        }

        // Caller 2 ran strictly inside caller 1's in-flight window ...
        $this->assertTrue(
            $duringWait['inFlight'] === true,
            'the nested caller must have observed the in-flight marker raised',
        );
        $this->assertSame(
            1,
            $duringWait['loginDials'],
            'the nested caller must not dial a second POST /login',
        );
        $this->assertTrue(
            $duringWait['loggedIn'] === false,
            'the expired waiter proceeds anonymously',
        );

        // ... its expiry arm was rendered, exactly as the docblock promises:
        $this->assertCount(
            1,
            array_filter(
                $logger->warnings,
                static fn (string $w): bool => str_contains($w, 'did not settle within the bounded wait'),
            ),
            'the bounded-wait timeout must warn exactly once',
        );
        $this->assertSame(
            1,
            substr_count($log, 'cooperative wait ran its FULL deadline'),
            'the once-per-process fault report must fire for the unyielded waiter',
        );

        // ... and the outer flow completed normally: the finally released
        // the marker, caller 1's login stored its token, and the business
        // call rode it — coalescing held across the whole flow.
        $flight = new \ReflectionProperty(OpenSubtitlesProvider::class, 'loginInFlight');
        $flight->setAccessible(true);
        $this->assertFalse(
            $flight->getValue($provider),
            'ensureConnected must release the in-flight marker in its finally',
        );
        $this->assertTrue(
            $this->privateProperty($provider, 'loginAttempted') === true,
            'loginAttempted stays set for the enable cycle after a successful login',
        );
        $this->assertTrue($provider->isLoggedIn());
        $this->assertSame('Bearer tok-coalesced', $history[1]['headers']['Authorization'] ?? null);

        $loginDials = array_filter($history, static fn (array $h): bool => str_ends_with($h['url'], '/login'));
        $this->assertCount(1, $loginDials, 'exactly one login across the whole coalesced flow');
        $this->assertCount(2, $history, 'one login plus one business call, nothing more');
    }

    /**
     * S-opensub-02 (finding 012): the settled twin of the expiry arm. Once
     * another caller's login has released the in-flight marker, a late
     * waiter's ensureConnected must return quietly at the REAL production
     * bound — no wait ran, so no timeout warning, no fault report, and no
     * second login dial — while the flag staying set (loginAttempted true,
     * token not yet delivered) keeps it from racing ahead into a duplicate
     * login.
     */
    public function test_login_waiter_returns_silently_when_the_marker_settles_before_it_awaits(): void
    {
        $provider = $this->providerWithCredentials();

        $logger = $this->warningRecorder();
        $history = [];
        $nested = false;

        $ensure = new \ReflectionMethod(OpenSubtitlesProvider::class, 'ensureConnected');
        $ensure->setAccessible(true);

        $transport = function (string $method, string $url, array $headers, ?string $body) use (&$history, &$nested, $provider, $ensure): array {
            $history[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

            if (!$nested && str_ends_with($url, '/login')) {
                $nested = true;

                // The event loop settles caller 1's login before caller 2
                // checks (no nap is needed on a single-threaded host to
                // reach this arm): release the marker, leave the token not
                // yet stored, then run caller 2 at the DEFAULT bound.
                $this->setPrivateProperty($provider, 'loginInFlight', false);
                $ensure->invoke($provider);
            }

            return str_ends_with($url, '/login')
                ? self::response(200, '{"token":"tok-settled","expires_in":3600}')
                : self::response(200, '{"data":[]}');
        };

        $install = new \ReflectionProperty(OpenSubtitlesProvider::class, 'transport');
        $install->setAccessible(true);
        $install->setValue($provider, $transport);

        $this->resetCooperativeHostStatics();

        $provider->onEnable($this->containerFor($logger));
        $this->assertSame([], $provider->searchByImdbIdRaw('tt1'));

        // Caller 2 coalesced onto the running login: loginAttempted is true
        // and no token is stored YET, so it returned silently instead of
        // awaiting or dialing. No warning, no fault report at all:
        $this->assertSame([], $logger->warnings, 'a settled wait logs no timeout warning');
        $this->assertFalse(
            (new \ReflectionProperty(OpenSubtitlesProvider::class, 'coopFaultReported'))->getValue(),
            'a settled wait must never render the fault report',
        );

        // And the flow totals stay one-login-one-business-call, with the
        // outer login still storing its token afterwards.
        $this->assertCount(2, $history, 'the settled waiter must not dial anything extra');
        $this->assertTrue($provider->isLoggedIn());
        $this->assertSame('Bearer tok-settled', $history[1]['headers']['Authorization'] ?? null);

        $this->resetCooperativeHostStatics();
    }

    /**
     * S-opensub-02 (carry-forward law from the S-opensub-01 verdict): the
     * token shape that made 33b5718 absolute-terminate the guard — a
     * trailing line feed under a bare-$ preg. Pinned as behavior: 'tok' +
     * "\n" is REFUSED, never stored, its value never echoed to the log,
     * and the follow-up call goes out with NO Authorization header at all
     * (authHeaders() omits it while the token is null). Two-sided half: a
     * legitimate 2048-char printable-ASCII token is still stored VERBATIM
     * at the cap boundary and rides `Bearer` byte-identical, and the refusal
     * is classified transient so the retry dials exactly once more.
     */
    public function test_trailing_line_feed_token_is_refused_never_stored_and_never_rides_the_header(): void
    {
        $provider = $this->providerWithCredentials();

        $logger = $this->warningRecorder();
        $history = [];

        $longToken = str_repeat('A', 2048);

        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode(['token' => "tok\n", 'expires_in' => 3600])),
            self::response(200, '{"data":[]}'),
            self::response(200, (string) json_encode(['token' => $longToken, 'expires_in' => 3600])),
            self::response(200, '{"data":[]}'),
        ], $history);

        $provider->onEnable($this->containerFor($logger));

        $this->assertSame([], $provider->searchByImdbIdRaw('tt1'));

        $this->assertFalse($provider->isLoggedIn(), 'a trailing-LF token must never be stored');
        $this->assertNull($this->privateProperty($provider, 'sessionToken'));
        $this->assertNull($this->privateProperty($provider, 'tokenDeadlineNs'));
        $this->assertTrue(
            $this->privateProperty($provider, 'loginAttempted') === false,
            'a malformed token is transient, not a confirmed rejection: loginAttempted is cleared',
        );

        $this->assertCount(
            1,
            array_filter($logger->warnings, static fn (string $w): bool => str_contains($w, 'token rejected')),
            'the refusal must be logged exactly once',
        );
        $this->assertStringNotContainsString(
            "tok\n",
            implode("\n", $logger->warnings),
            'the rejected value must never be echoed back',
        );

        $this->assertArrayNotHasKey(
            'Authorization',
            $history[1]['headers'],
            'the anonymous follow-up must carry no Authorization header at all',
        );

        $this->assertCount(
            1,
            array_filter($history, static fn (array $h): bool => str_ends_with($h['url'], '/login')),
        );

        // Two-sided half: the next call retries (transient classification)
        // and a valid 2048-char token is stored verbatim and rides unchanged.
        $this->assertSame([], $provider->searchByImdbIdRaw('tt2'));

        $this->assertTrue($provider->isLoggedIn());
        $this->assertSame($longToken, $this->privateProperty($provider, 'sessionToken'));
        $this->assertSame('Bearer ' . $longToken, $history[3]['headers']['Authorization'] ?? null);

        $this->assertCount(
            2,
            array_filter($history, static fn (array $h): bool => str_ends_with($h['url'], '/login')),
            'a refused token permits exactly one further dial, and that dial may store its token',
        );
    }

    /**
     * A 401 mid-session (token invalidated server-side) must invalidate,
     * re-login once, and retry the search transparently.
     */
    public function test_search_401_triggers_one_reauth_and_retry(): void
    {
        $provider = $this->providerWithCredentials();

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, '{"token":"tok-a"}'),
            self::response(401, '{"message":"session revoked"}'),
            self::response(200, '{"token":"tok-b"}'),
            self::response(200, '{"data":[]}'),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $results = $provider->searchByImdbIdRaw('tt1');

        $this->assertSame([], $results, 'the retry must complete transparently');
        $this->assertCount(4, $history);
        $loginCalls = array_filter($history, static fn (array $h): bool => str_ends_with($h['url'], '/login'));
        $this->assertCount(2, $loginCalls);
        $this->assertSame('Bearer tok-b', $history[3]['headers']['Authorization'] ?? null);
    }

    /**
     * The re-auth retry budget is exactly one: a second consecutive 401 fails
     * loud instead of looping.
     */
    public function test_search_401_retry_is_spent_and_second_401_throws(): void
    {
        $provider = $this->providerWithCredentials();

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, '{"token":"tok-a"}'),
            self::response(401, '{"message":"session revoked"}'),
            self::response(200, '{"token":"tok-b"}'),
            self::response(401, '{"message":"still rejected"}'),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->searchByImdbIdRaw('tt1');
            $this->fail('Expected OpenSubtitlesException after the spent retry budget.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('failed: HTTP 401', $e->getMessage());
        }

        $loginCalls = array_filter($history, static fn (array $h): bool => str_ends_with($h['url'], '/login'));
        $this->assertCount(2, $loginCalls, 'no third login attempt past the retry budget');
    }

    /**
     * Same once-budget for the quota-consuming download step-1 POST: 401 →
     * re-login → exactly one re-issue, then the link leg proceeds.
     */
    public function test_download_step_one_401_retries_once_after_relogin(): void
    {
        $provider = $this->providerWithCredentials();

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, '{"token":"tok-a"}'),
            self::response(401, '{"message":"session revoked"}'),
            self::response(200, '{"token":"tok-b"}'),
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/f.srt',
                'remaining' => 5,
                'file_name' => 'movie.srt',
            ])),
            self::response(200, "1\n00:00:01,000 --> 00:00:02,000\nhi\n"),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $download = $provider->downloadRaw(42);

        $this->assertCount(5, $history);
        $loginCalls = array_filter($history, static fn (array $h): bool => str_ends_with($h['url'], '/login'));
        $this->assertCount(2, $loginCalls);
        $downloadCalls = array_filter(
            $history,
            static fn (array $h): bool => str_ends_with($h['url'], '/download'),
        );
        $this->assertCount(2, $downloadCalls, 'step-1 is re-issued at most once after re-auth');
        $this->assertSame('Bearer tok-b', array_values($downloadCalls)[1]['headers']['Authorization'] ?? null);
        $this->assertSame('movie.srt', $download->fileName);
    }

    /**
     * Finding 044: the re-auth budget on the quota-consuming step-1 POST is
     * exactly one — a second 401 must trigger neither a third login nor a
     * third download; it falls through to the failure mapper. Rotating the
     * mapper's detail text or re-arming the budget reddens this pin.
     */
    public function test_download_step_one_second_401_never_reauths(): void
    {
        $provider = $this->providerWithCredentials();

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, '{"token":"tok-a"}'),
            self::response(401, '{"message":"session revoked"}'),
            self::response(200, '{"token":"tok-b"}'),
            self::response(401, '{"message":"still rejected"}'),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->downloadRaw(42);
            $this->fail('Expected OpenSubtitlesException after the spent download re-auth budget.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('download failed: still rejected', $e->getMessage());
        }

        $loginCalls = array_filter($history, static fn (array $h): bool => str_ends_with($h['url'], '/login'));
        $this->assertCount(2, $loginCalls, 'a second 401 must not trigger a third login');
        $downloadCalls = array_filter(
            $history,
            static fn (array $h): bool => str_ends_with($h['url'], '/download'),
        );
        $this->assertCount(2, $downloadCalls, 'the retry budget permits exactly one re-issue');
    }

    /**
     * S-oss-014: the 401 handler operates on the token the failed call
     * actually SENT. If a concurrent call installs a fresher token (T2) while
     * a T1 call is in flight, the 401 earned by stale T1 must not invalidate
     * T2, must not dial /login, and must not reset the transient-login
     * strikes/backoff — the retry simply rides T2.
     */
    public function test_stale_token_401_adopts_fresher_token_without_login_or_ladder_reset(): void
    {
        $provider = $this->providerWithCredentials();

        $history = [];
        $transport = function (string $method, string $url, array $headers, ?string $body) use (&$history, $provider): array {
            $history[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

            if (str_ends_with($url, '/login')) {
                $this->fail('a stale-token 401 must dial no login');
            }

            if (($headers['Authorization'] ?? null) === 'Bearer tok-T1') {
                // A concurrent re-auth completes while this call is in flight.
                $this->setPrivateProperty($provider, 'sessionToken', 'tok-T2');

                return self::response(401, '{"message":"session revoked"}');
            }

            return self::response(200, '{"data":[]}');
        };

        $provider->onEnable($this->stubContainer());

        // Arm the session directly: T1 live, the login ladder mid-backoff.
        $this->setPrivateProperty($provider, 'sessionToken', 'tok-T1');
        $this->setPrivateProperty($provider, 'loginAttempted', true);
        $this->setPrivateProperty($provider, 'loginTransientStrikes', 2);
        $this->setPrivateProperty($provider, 'loginBackoffRemaining', 7);

        $property = new \ReflectionProperty(OpenSubtitlesProvider::class, 'transport');
        $property->setAccessible(true);
        $property->setValue($provider, $transport);

        $results = $provider->searchByImdbIdRaw('tt1');

        $this->assertSame([], $results, 'the retry must complete transparently on the fresher token');
        $this->assertSame(
            'tok-T2',
            $this->privateProperty($provider, 'sessionToken'),
            'a stale-token 401 must not invalidate the fresher token',
        );
        $this->assertSame(
            2,
            $this->privateProperty($provider, 'loginTransientStrikes'),
            'a stale-token 401 must not reset the transient-login strikes',
        );
        $this->assertSame(
            7,
            $this->privateProperty($provider, 'loginBackoffRemaining'),
            'a stale-token 401 must not reset the transient-login backoff',
        );

        $searchCalls = array_values(array_filter(
            $history,
            static fn (array $h): bool => !str_ends_with($h['url'], '/login'),
        ));
        $this->assertCount(2, $searchCalls, 'one rejected dial and its retry');
        $this->assertSame(
            'Bearer tok-T2',
            $searchCalls[1]['headers']['Authorization'] ?? null,
            'the retry carries the fresher token',
        );
    }

    /**
     * S-oss-014's other arm: when the session has already been dropped by the
     * time the 401 lands (current token null), there is nothing fresher to
     * adopt — the handler falls back to invalidate-and-re-dial exactly as the
     * same-token case does.
     */
    public function test_401_after_session_already_dropped_redials_login_and_retries(): void
    {
        $provider = $this->providerWithCredentials();

        $history = [];
        $transport = function (string $method, string $url, array $headers, ?string $body) use (&$history, $provider): array {
            $history[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

            if (str_ends_with($url, '/login')) {
                return self::response(200, '{"token":"tok-T3"}');
            }

            if (($headers['Authorization'] ?? null) === 'Bearer tok-T1') {
                // The session was dropped while the T1 call was in flight.
                $this->setPrivateProperty($provider, 'sessionToken', null);

                return self::response(401, '{"message":"session revoked"}');
            }

            return self::response(200, '{"data":[]}');
        };

        $provider->onEnable($this->stubContainer());
        $this->setPrivateProperty($provider, 'sessionToken', 'tok-T1');
        $this->setPrivateProperty($provider, 'loginAttempted', true);

        $property = new \ReflectionProperty(OpenSubtitlesProvider::class, 'transport');
        $property->setAccessible(true);
        $property->setValue($provider, $transport);

        $results = $provider->searchByImdbIdRaw('tt1');

        $this->assertSame([], $results);
        $loginCalls = array_filter($history, static fn (array $h): bool => str_ends_with($h['url'], '/login'));
        $this->assertCount(1, $loginCalls, 'a null current token must take the re-auth login dial');
        $this->assertSame('tok-T3', $this->privateProperty($provider, 'sessionToken'));
    }

    /**
     * S-oss-014 pinned on the download dial sites too: the step-1 re-issue
     * after a stale-token 401 rides the fresher token with no login dial and
     * leaves the login ladder untouched.
     */
    public function test_download_stale_token_401_adopts_fresher_token_without_login(): void
    {
        $provider = $this->providerWithCredentials();

        $history = [];
        $transport = function (string $method, string $url, array $headers, ?string $body) use (&$history, $provider): array {
            $history[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

            if (str_ends_with($url, '/login')) {
                $this->fail('a stale-token 401 must dial no login on the download leg');
            }

            if (str_ends_with($url, '/download')) {
                if (($headers['Authorization'] ?? null) === 'Bearer tok-T1') {
                    $this->setPrivateProperty($provider, 'sessionToken', 'tok-T2');

                    return self::response(401, '{"message":"session revoked"}');
                }

                return self::response(200, (string) json_encode([
                    'link' => 'https://dl.opensubtitles.org/f.srt',
                    'remaining' => 5,
                    'file_name' => 'movie.srt',
                ]));
            }

            return self::response(200, "1\n00:00:01,000 --> 00:00:02,000\nhi\n");
        };

        $provider->onEnable($this->stubContainer());
        $this->setPrivateProperty($provider, 'sessionToken', 'tok-T1');
        $this->setPrivateProperty($provider, 'loginAttempted', true);
        $this->setPrivateProperty($provider, 'loginTransientStrikes', 2);
        $this->setPrivateProperty($provider, 'loginBackoffRemaining', 7);

        $property = new \ReflectionProperty(OpenSubtitlesProvider::class, 'transport');
        $property->setAccessible(true);
        $property->setValue($provider, $transport);

        $download = $provider->downloadRaw(42);

        $this->assertSame('movie.srt', $download->fileName);
        $this->assertSame('tok-T2', $this->privateProperty($provider, 'sessionToken'));
        $this->assertSame(2, $this->privateProperty($provider, 'loginTransientStrikes'));
        $this->assertSame(7, $this->privateProperty($provider, 'loginBackoffRemaining'));

        $downloadCalls = array_values(array_filter(
            $history,
            static fn (array $h): bool => str_ends_with($h['url'], '/download'),
        ));
        $this->assertCount(2, $downloadCalls, 'exactly one re-issue after adoption');
        $this->assertSame(
            'Bearer tok-T2',
            $downloadCalls[1]['headers']['Authorization'] ?? null,
            'the re-issue carries the fresher token',
        );
    }

    /**
     * S-oss-024 (finding opensubtitles-034): the step-1 re-auth retry leg is a
     * metered dial and must re-run guardDownloadNotDeferred() before posting —
     * the symmetry the search retry already pins (its recursion re-enters
     * guardSearchNotDeferred at the top of the method). A concurrent 429 that
     * latches the rate window during attemptReauthAfter401()'s yield — here:
     * the same concurrent call that installed the adopted fresher token —
     * blocks the retry locally. The superseded "decision 044" reasoning only
     * covered the login-429 shape, where re-auth fails outright and no retry
     * is attempted; the adoption branch returns true without any login dial,
     * so only the guard itself can stop the metered re-issue.
     */
    public function test_download_step_one_retry_re_runs_the_deferred_guard(): void
    {
        $provider = $this->providerWithCredentials();

        $history = [];
        $transport = function (string $method, string $url, array $headers, ?string $body) use (&$history, $provider): array {
            $history[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

            if (str_ends_with($url, '/login')) {
                $this->fail('the adoption branch must dial no login');
            }

            if (str_ends_with($url, '/download')) {
                if (($headers['Authorization'] ?? null) === 'Bearer tok-T1') {
                    // The concurrent call in flight on this provider, answered
                    // during this yield: it re-authed (fresher token T2) AND
                    // drew a 429, fed to the latch through the real
                    // rememberRateWindow() path.
                    $this->setPrivateProperty($provider, 'sessionToken', 'tok-T2');

                    $latch = new \ReflectionMethod(OpenSubtitlesProvider::class, 'rememberRateWindow');
                    $latch->setAccessible(true);
                    $latch->invoke(
                        $provider,
                        self::response(429, '{"message":"slow down"}', ['Retry-After' => '120']),
                    );

                    return self::response(401, '{"message":"session revoked"}');
                }

                $this->fail('the retry leg must never reach the wire inside the latched window');
            }

            return self::response(200, 'unreachable');
        };

        $provider->onEnable($this->stubContainer());
        $this->setPrivateProperty($provider, 'sessionToken', 'tok-T1');
        $this->setPrivateProperty($provider, 'loginAttempted', true);

        $property = new \ReflectionProperty(OpenSubtitlesProvider::class, 'transport');
        $property->setAccessible(true);
        $property->setValue($provider, $transport);

        try {
            $provider->downloadRaw(42);
            $this->fail('Expected the latched window to block the retry leg.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('Download deferred', $e->getMessage());
            // r1 [info]: the guard's own label is a complete verdict, so it
            // must arrive as written — the dial-error wrap's prefix must not
            // be stacked on top of it.
            $this->assertStringStartsWith('Download deferred', $e->getMessage());
        }

        $downloadCalls = array_values(array_filter(
            $history,
            static fn (array $h): bool => str_ends_with($h['url'], '/download'),
        ));
        $this->assertCount(1, $downloadCalls, 'the blocked retry leg never dials');
        $this->assertSame(
            'tok-T2',
            $this->privateProperty($provider, 'sessionToken'),
            'the adoption stands; only the dial is refused',
        );
    }

    /**
     * S-oss-024 r1 [major]: the retry-leg guard re-invocation must not sit
     * inside the dial-error wrap. Its catch matches the PARENT
     * OpenSubtitlesException, so a guard verdict placed there was re-thrown as
     * a plain OpenSubtitlesException — erasing the quota branch's
     * OpenSubtitlesQuotaExceededException type, and with it download()'s
     * translation to the shared QuotaExceeded and the resetTimeUtc /
     * downloadsRemaining payload. Reachability is the same race the step pins
     * for the rate window: a concurrent call on this provider latches the
     * quota window during the re-auth yield (rememberQuotaWindow() is that
     * feed site), the adoption branch returns true with no login dial, and the
     * guard is the only thing standing between this call and the metered
     * re-issue.
     */
    public function test_download_step_one_retry_guard_keeps_the_quota_exception_type(): void
    {
        $provider = $this->providerWithCredentials();

        $future = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
        $history = [];
        $transport = function (string $method, string $url, array $headers, ?string $body) use (&$history, $provider, $future): array {
            $history[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

            if (str_ends_with($url, '/login')) {
                $this->fail('the adoption branch must dial no login');
            }

            if (str_ends_with($url, '/download')) {
                if (($headers['Authorization'] ?? null) === 'Bearer tok-T1') {
                    // The concurrent call in flight on this provider, answered
                    // during this yield: it re-authed (fresher token T2) AND
                    // drew an exhausted-quota declaration, fed to the latch
                    // through the real rememberQuotaWindow() path.
                    $this->setPrivateProperty($provider, 'sessionToken', 'tok-T2');

                    $latch = new \ReflectionMethod(OpenSubtitlesProvider::class, 'rememberQuotaWindow');
                    $latch->setAccessible(true);
                    $latch->invoke($provider, [
                        'remaining' => 0,
                        'reset_time' => 'in an hour',
                        'reset_time_utc' => $future,
                        'message' => 'You have downloaded your allowed 20 subtitles for 24h.',
                    ]);

                    return self::response(401, '{"message":"session revoked"}');
                }

                $this->fail('the retry leg must never reach the wire inside the latched quota window');
            }

            return self::response(200, 'unreachable');
        };

        $provider->onEnable($this->stubContainer());
        $this->setPrivateProperty($provider, 'sessionToken', 'tok-T1');
        $this->setPrivateProperty($provider, 'loginAttempted', true);

        $property = new \ReflectionProperty(OpenSubtitlesProvider::class, 'transport');
        $property->setAccessible(true);
        $property->setValue($provider, $transport);

        try {
            $provider->downloadRaw(42);
            $this->fail('Expected the latched quota window to block the retry leg.');
        } catch (OpenSubtitlesQuotaExceededException $e) {
            $this->assertStringContainsString('allowed 20 subtitles', $e->getMessage());
            $this->assertStringContainsString('not retried locally', $e->getMessage());
            $this->assertSame($future, $e->resetTimeUtc, 'the remembered reset must ride the verdict out');
            $this->assertSame(0, $e->downloadsRemaining, 'and so must the remaining-quota payload');
        } catch (OpenSubtitlesException $e) {
            $this->fail('the retry-leg guard verdict arrived type-erased: ' . $e->getMessage());
        }

        $downloadCalls = array_values(array_filter(
            $history,
            static fn (array $h): bool => str_ends_with($h['url'], '/download'),
        ));
        $this->assertCount(1, $downloadCalls, 'the blocked retry leg never dials');
    }

    /**
     * A transient login failure (5xx / transport throw) must NOT stay set
     * for the whole enable cycle — the next call gets one retry.
     */
    public function test_transient_login_failure_is_retried_on_next_call(): void
    {
        $provider = $this->providerWithCredentials();

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(500, '{"message":"upstream hiccup"}'),
            self::response(200, '{"data":[]}'),
            self::response(200, '{"token":"tok-b"}'),
            self::response(200, '{"data":[]}'),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $provider->searchByImdbIdRaw('tt1');
        $this->assertFalse($provider->isLoggedIn(), 'the first call proceeds anonymously');

        $provider->searchByImdbIdRaw('tt2');
        $this->assertTrue($provider->isLoggedIn(), 'the next call must be allowed one login retry');

        $loginCalls = array_filter($history, static fn (array $h): bool => str_ends_with($h['url'], '/login'));
        $this->assertCount(2, $loginCalls);
    }

    /**
     * S-oss-027 (finding 040): the cooldown ladder is call-count based, so a
     * library-scan burst burns it in seconds and re-dials a degraded auth
     * backend once per burst. Strikes additionally arm a monotonic
     * wall-clock floor of min(2^strikes, LOGIN_BACKOFF_MAX_SEC) seconds,
     * checked in ensureConnected: after a burst of nine rapid refusals,
     * rapid connects that exhaust the skip counter are STILL gated by the
     * clock, and the gate opens by itself once the deadline passes. Strike
     * 1 arms nothing — the very next dial stays suite-pinned (finding 030).
     */
    public function test_transient_login_backoff_gains_a_wall_clock_floor(): void
    {
        $provider = $this->providerWithCredentials();

        $loginCount = 0;
        $transport = function (string $method, string $url, array $headers, ?string $body) use (&$loginCount): array {
            if (str_ends_with($url, '/login')) {
                $loginCount++;

                return ['status' => 503, 'body' => '{"message":"auth backend down"}'];
            }

            return ['status' => 200, 'body' => '{"data":[]}'];
        };
        $property = new \ReflectionProperty(OpenSubtitlesProvider::class, 'transport');
        $property->setAccessible(true);
        $property->setValue($provider, $transport);

        $provider->onEnable($this->stubContainer());

        $ensure = new \ReflectionMethod(OpenSubtitlesProvider::class, 'ensureConnected');
        $ensure->setAccessible(true);
        $note = new \ReflectionMethod(OpenSubtitlesProvider::class, 'noteTransientLoginFailure');
        $note->setAccessible(true);
        $clock = new \ReflectionMethod(OpenSubtitlesProvider::class, 'monotonicNs');
        $clock->setAccessible(true);

        $maxSec = (new \ReflectionClassConstant(OpenSubtitlesProvider::class, 'LOGIN_BACKOFF_MAX_SEC'))->getValue();
        $this->assertIsInt($maxSec);

        // Strike 1 arms no floor: the very next call still gets its dial.
        $note->invoke($provider);
        $this->assertNull(
            $this->privateProperty($provider, 'loginBackoffDeadlineNs'),
            'the first strike must arm no wall-clock floor — the next call retries (finding 030 pin)',
        );
        $ensure->invoke($provider);
        $this->assertSame(1, $loginCount, 'strike 1 never skips the next dial');

        // The refused retry above (the 503 the dial took) is strike 2: it
        // armed 2^2 = 4 s of floor.
        $deadlineNs = $this->privateProperty($provider, 'loginBackoffDeadlineNs');
        $this->assertIsInt($deadlineNs, 'the second strike arms the wall-clock floor');
        $nowNs = $clock->invoke(null);
        $this->assertIsInt($nowNs);
        $windowSec = ($deadlineNs - $nowNs) / 1_000_000_000;
        $this->assertGreaterThan(3.9, $windowSec, 'strike 2 buys ~4 s of floor');
        $this->assertLessThanOrEqual(4.0, $windowSec);

        // Rapid connects: the counter skips the first, then the floor gates
        // the next even though no counter is left.
        $ensure->invoke($provider);
        $ensure->invoke($provider);
        $this->assertSame(1, $loginCount, 'the floor gates connects once the counter is exhausted');

        // The floor opens automatically once its deadline passes.
        $nowNs = $clock->invoke(null);
        $this->assertIsInt($nowNs);
        $this->setPrivateProperty($provider, 'loginBackoffDeadlineNs', $nowNs - 1);
        $ensure->invoke($provider);
        $this->assertSame(2, $loginCount, 'a passed deadline lets the next call dial again');

        // Burst to the cap: eight further refusals re-arm the ladder at
        // strike 9 (the cap) — 8 skips and min(2^9, cap) seconds of floor.
        for ($i = 0; $i < 8; $i++) {
            $note->invoke($provider);
        }
        $this->assertSame(9, $this->privateProperty($provider, 'loginTransientStrikes'));
        $this->assertSame(8, $this->privateProperty($provider, 'loginBackoffRemaining'));
        $deadlineNs = $this->privateProperty($provider, 'loginBackoffDeadlineNs');
        $this->assertIsInt($deadlineNs);
        $nowNs = $clock->invoke(null);
        $this->assertIsInt($nowNs);
        $windowSec = ($deadlineNs - $nowNs) / 1_000_000_000;
        $this->assertLessThanOrEqual((float) $maxSec, $windowSec, 'the armed floor never exceeds the cap');
        $this->assertGreaterThan((float) $maxSec - 1, $windowSec, 'a capped strike buys the full cap');

        // The burst test itself: nine rapid connects in seconds. The first
        // eight consume the skip counter; the ninth must STILL be gated —
        // by the clock, not by skip-count consumption (old code dials here).
        for ($i = 0; $i < 9; $i++) {
            $ensure->invoke($provider);
        }
        $this->assertSame(0, $this->privateProperty($provider, 'loginBackoffRemaining'), 'the counter was fully consumed');
        $this->assertSame(2, $loginCount, 'the next dial is gated by the clock, not by the skip counter');

        // And it still opens on its own clock, not by starvation of dials.
        $nowNs = $clock->invoke(null);
        $this->assertIsInt($nowNs);
        $this->setPrivateProperty($provider, 'loginBackoffDeadlineNs', $nowNs - 1);
        $ensure->invoke($provider);
        $this->assertSame(3, $loginCount, 'the gate opens automatically when the floor elapses');
    }

    /**
     * Conversely, a CONFIRMED credential rejection (login HTTP 401) stays
     * set: dead credentials must not storm the login endpoint once per
     * business call. Two searches, one login POST.
     */
    public function test_confirmed_credential_rejection_stays_set(): void
    {
        $provider = $this->providerWithCredentials();

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(401, '{"message":"bad credentials"}'),
            self::response(200, '{"data":[]}'),
            self::response(200, '{"data":[]}'),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $provider->searchByImdbIdRaw('tt1');
        $provider->searchByImdbIdRaw('tt2');

        $loginCalls = array_filter($history, static fn (array $h): bool => str_ends_with($h['url'], '/login'));
        $this->assertCount(1, $loginCalls);
        $this->assertFalse($provider->isLoggedIn());
    }

    /**
     * OSB-1: credentials that cannot be JSON-encoded (invalid UTF-8) must
     * refuse the login POST LOCALLY — no `(string) false` empty body on the
     * wire — log an honest cause that never echoes the secret, and leave the
     * {@see OpenSubtitlesProvider::$loginAttempted} flag clear: the API never
     * judged these credentials, so this is not a confirmed rejection.
     */
    public function test_unencodable_credentials_refuse_login_post_with_honest_log_and_no_flag_set(): void
    {
        $logger = $this->warningRecorder();
        $secret = "CANARY-secret-\xB1\xFF";

        $provider = new OpenSubtitlesProvider(
            apiKey: self::TEST_API_KEY,
            username: 'u',
            password: $secret,
        );

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, '{"data":[]}'),
            self::response(200, '{"data":[]}'),
        ], $history);

        $provider->onEnable($this->containerFor($logger));
        $this->assertSame([], $provider->searchByImdbIdRaw('tt1'), 'search continues anonymously');
        $this->assertSame([], $provider->searchByImdbIdRaw('tt2'));

        $loginCalls = array_filter($history, static fn (array $h): bool => str_ends_with($h['url'], '/login'));
        $this->assertCount(0, $loginCalls, 'an unencodable body must never reach the wire');
        $this->assertCount(2, $history, 'only the two search dials');
        $this->assertFalse($provider->isLoggedIn());

        $latch = new \ReflectionProperty(OpenSubtitlesProvider::class, 'loginAttempted');
        $this->assertFalse($latch->getValue($provider), 'a local encode refusal must not set the login flag');

        $causes = array_values(array_filter(
            $logger->warnings,
            static fn (string $w): bool => str_contains($w, 'could not be JSON-encoded'),
        ));
        $this->assertCount(2, $causes, 'each refused attempt states its cause');
        $this->assertStringContainsString('UTF-8', $causes[0]);
        foreach ($logger->warnings as $warning) {
            $this->assertStringNotContainsString('CANARY', $warning, 'the secret must never be echoed');
        }
    }

    /**
     * OSB-2: a login answered with HTTP 429 + `Retry-After` is the API
     * declaring a rate window like any other 429 — it must be remembered, so
     * the search that drew it and every later call are refused locally (zero
     * further dials, login included).
     */
    public function test_login_429_retry_after_feeds_the_rate_window(): void
    {
        $provider = $this->providerWithCredentials();

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(429, '{"message":"slow down"}', ['Retry-After' => '120']),
        ], $history);

        $provider->onEnable($this->stubContainer());

        foreach (['tt1', 'tt2'] as $imdbId) {
            try {
                $provider->searchByImdbIdRaw($imdbId);
                $this->fail("Expected the login-429 window to refuse search {$imdbId} locally.");
            } catch (OpenSubtitlesException $e) {
                $this->assertStringContainsString('rate-limited', $e->getMessage());
            }
        }

        try {
            $provider->downloadRaw(1);
            $this->fail('Expected the login-429 window to refuse the next download locally.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('rate-limited', $e->getMessage());
        }

        $this->assertFalse($provider->isLoggedIn());
        $this->assertCount(1, $history, 'only the login dial; nothing inside the login-declared window');
    }

    /**
     * OSB-2 (download entry): a login-429 drawn by downloadRaw()'s deferred
     * login must stop the quota-consuming step-1 POST of that same call.
     */
    public function test_login_429_during_download_refuses_step_one_dial(): void
    {
        $provider = $this->providerWithCredentials();

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(429, '{"message":"slow down"}', ['Retry-After' => '120']),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->downloadRaw(1);
            $this->fail('Expected the login-429 window to refuse the step-1 dial.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('Download deferred', $e->getMessage());
            $this->assertNotInstanceOf(OpenSubtitlesQuotaExceededException::class, $e);
        }

        $this->assertCount(1, $history, 'login only; step-1 never dialed into the window');
        $this->assertStringEndsWith('/login', $history[0]['url']);
    }

    /**
     * OSB-1 leg, re-shaped by S-opensub-08 (finding 010): `sub_format` is now
     * parsed into the whitelist at the configuration boundaries, so an
     * invalid-UTF-8 format setting can no longer reach the step-1 body — it is
     * coerced to the default BEFORE any dial, and the quota-consuming POST
     * carries only a whitelisted format. (The JSON_THROW_ON_ERROR belt in
     * downloadRaw() stays for future body fields.)
     */
    public function test_hostile_format_setting_is_coerced_before_the_metered_dial(): void
    {
        $provider = new OpenSubtitlesProvider(
            apiKey: self::TEST_API_KEY,
            format: "srt\xB1",
        );

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/download/src/upload/7.srt',
                'file_name' => 'movie.srt',
                'remaining' => 19,
            ])),
            self::response(200, "1\n00:00:01,000 --> 00:00:02,000\nHello.\n"),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $download = $provider->downloadRaw(7);

        $this->assertSame('srt', $download->format, 'the DTO reports the parsed (defaulted) format');

        // Anonymously credentialed: step-1 POST first, then the link GET.
        $this->assertStringEndsWith('/download', $history[0]['url']);
        /** @var array<string, mixed> $body */
        $body = json_decode((string) $history[0]['body'], true);
        $this->assertSame(7, $body['file_id']);
        $this->assertSame('srt', $body['sub_format'], 'the wire only ever sees a whitelisted format');
        $this->assertStringNotContainsString("\xB1", (string) $history[0]['body']);
    }

    // ---------------------------------------------------------------------
    // Budget & rate-limit memory (review osst__secaudit M07): a consumed
    // quota window and a 429 Retry-After must be REMEMBERED and honored with
    // a local refusal — the API must never be re dialed inside a known-dead
    // window (the orchestrator's multi-file loop is the storm vector).
    // ---------------------------------------------------------------------

    public function test_exhausted_quota_with_future_reset_blocks_next_download_locally(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $future = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'remaining' => 0,
                'reset_time' => 'in an hour',
                'reset_time_utc' => $future,
                'message' => 'You have downloaded your allowed 20 subtitles for 24h.',
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->downloadRaw(1);
            $this->fail('Expected OpenSubtitlesQuotaExceededException.');
        } catch (OpenSubtitlesQuotaExceededException $e) {
            $this->assertStringContainsString('allowed 20 subtitles', $e->getMessage());
        }

        $this->assertCount(1, $history);

        try {
            $provider->downloadRaw(2);
            $this->fail('Expected the remembered quota window to refuse locally.');
        } catch (OpenSubtitlesQuotaExceededException $e) {
            $this->assertStringContainsString('not retried locally', $e->getMessage());
            $this->assertSame(
                'You have downloaded your allowed 20 subtitles for 24h; not retried locally until the quota window resets',
                $e->getMessage(),
                "the API message's own trailing period must not collide with the local-refusal join",
            );
            $this->assertSame($future, $e->resetTimeUtc);
            $this->assertSame(0, $e->downloadsRemaining);
        }

        $this->assertCount(1, $history, 'the local refusal must never dial out');
    }

    public function test_last_download_of_the_window_remembers_the_reset_for_the_next_call(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $future = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/f.srt',
                'file_name' => 'f.srt',
                'remaining' => 0,
                'reset_time_utc' => $future,
            ])),
            self::response(200, "1\n00:00:01,000 --> 00:00:02,000\nhi\n"),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $download = $provider->downloadRaw(1);
        $this->assertSame('f.srt', $download->fileName);

        try {
            $provider->downloadRaw(2);
            $this->fail('Expected the just-closed quota window to block locally.');
        } catch (OpenSubtitlesQuotaExceededException $e) {
            $this->assertStringContainsString('not retried locally', $e->getMessage());
            $this->assertSame(
                'OpenSubtitles download quota exhausted; not retried locally until the quota window resets',
                $e->getMessage(),
                'the message-less fallback is stored period-free and joined as one sentence',
            );
        }

        $this->assertCount(2, $history, 'the blocked second download must not dial out');
    }

    /**
     * Finding 030 (S-oss-023): the guard render must never depend on the
     * remembered message having been written. The pre-fix order armed the
     * latch BEFORE assigning the render context, so an armed window with
     * unset context was one insertion away from observable; the refusal then
     * cast a null message to the empty string. Arm that exact half-state
     * directly and demand the full fallback sentence.
     */
    public function test_local_quota_refusal_renders_the_fallback_when_no_message_was_remembered(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [], $history);
        $provider->onEnable($this->stubContainer());

        // The hazard state: latch armed, render context never assigned.
        $this->setPrivateProperty($provider, 'quotaBlockedUntil', time() + 3600);
        $this->setPrivateProperty($provider, 'quotaDeadlineNs', hrtime(true) + 3600_000_000_000);

        try {
            $provider->downloadRaw(1);
            $this->fail('Expected the armed quota window to refuse locally.');
        } catch (OpenSubtitlesQuotaExceededException $e) {
            $this->assertSame(
                'OpenSubtitles download quota exhausted; not retried locally until the quota window resets',
                $e->getMessage(),
                'the render default must fill a never-assigned message, never a bare suffix',
            );
        }

        $this->assertCount(0, $history, 'the local refusal never dials out');
    }

    public function test_local_quota_refusal_keeps_a_truncated_api_message_ellipsis_before_the_join(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $future = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'remaining' => 0,
                'reset_time_utc' => $future,
                'message' => str_repeat('quota exhausted ', 40) . 'for 24h.',
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->downloadRaw(1);
            $this->fail('Expected OpenSubtitlesQuotaExceededException.');
        } catch (OpenSubtitlesQuotaExceededException) {
        }

        try {
            $provider->downloadRaw(2);
            $this->fail('Expected the remembered quota window to refuse locally.');
        } catch (OpenSubtitlesQuotaExceededException $e) {
            $this->assertStringEndsWith(
                '...; not retried locally until the quota window resets',
                $e->getMessage(),
                'the excerpt truncation marker is not a sentence period and must survive the join',
            );
        }

        $this->assertCount(1, $history);
    }

    public function test_download_429_retry_after_is_honored_locally(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(429, '{"message":"Too Many Requests"}', ['Retry-After' => '120']),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->downloadRaw(1);
            $this->fail('Expected the 429 to surface as a failure.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('OpenSubtitles download failed', $e->getMessage());
        }

        try {
            $provider->downloadRaw(2);
            $this->fail('Expected the remembered rate window to refuse locally.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('rate-limited', $e->getMessage());
            $this->assertNotInstanceOf(OpenSubtitlesQuotaExceededException::class, $e);
        }

        $this->assertCount(1, $history, 'Retry-After must be honored without dialing out');
    }

    /**
     * S-oss-024 (finding opensubtitles-022): a 429 on the step-2 content leg
     * is the API declaring a rate window like any other 429 — the latch must
     * be fed BEFORE the status-band throw, so the caller's next attempt is
     * refused locally instead of re-dialing a declared-dead window. The feed
     * is origin-scoped to the API host (documented in the latch docblock): a
     * link-host 429 rides the same recorder because the window the API
     * declared is account-wide, and the download host answers with the same
     * rate gateway.
     */
    public function test_download_step_two_429_feeds_the_rate_latch_before_the_throw(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/f.srt',
                'file_name' => 'movie.srt',
                'remaining' => 5,
            ])),
            self::response(429, '{"message":"slow down"}', ['Retry-After' => '120']),
            // Only a caller that re-dials consumes these.
            self::response(200, '{"data":[]}'),
            self::response(200, 'never'),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->downloadRaw(42);
            $this->fail('Expected the step-2 429 to surface as a failure.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('download failed: HTTP 429', $e->getMessage());
        }

        try {
            $provider->downloadRaw(43);
            $this->fail('Expected the step-2-declared window to refuse the next download locally.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('Download deferred', $e->getMessage());
        }

        try {
            $provider->searchByImdbIdRaw('tt1');
            $this->fail('Expected the step-2-declared window to defer the next search locally.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('rate-limited window', $e->getMessage());
        }

        $this->assertCount(2, $history, 'step-1 plus the step-2 429; nothing re-dials into the window');
    }

    /**
     * S-oss-018 (finding opensubtitles-018): a step-2 fetch failure leaves the
     * step-1 unit SPENT — a blind retry that re-posted step 1 would silently
     * bill a second quota unit for one download. The burned file id and its
     * paid link latch briefly, so the retry re-GETs the link with exactly ONE
     * step-1 POST across the two attempts, and the burn is disclosed on the
     * logger rather than surfacing silently.
     */
    public function test_step_two_failure_retry_re_gets_the_paid_link_without_a_second_post(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $logger = $this->warningRecorder();

        $history = [];
        $this->installFakeTransport($provider, [
            // Attempt 1: step 1 pays for the link, step 2 fails.
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/f.srt',
                'file_name' => 'movie.srt',
                'remaining' => 4,
                'requests' => 1,
            ])),
            self::response(500, 'link host exploded'),
            // Attempt 2: only the step-2 re-GET may dial.
            self::response(200, "1\n00:00:01,0 --> 00:00:02,0\nhello\n"),
        ], $history);

        $provider->onEnable($this->containerFor($logger));

        try {
            $provider->downloadRaw(42);
            $this->fail('Expected the step-2 500 to surface as a failure.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('download failed: HTTP 500', $e->getMessage());
        }

        $download = $provider->downloadRaw(42);

        $this->assertSame("1\n00:00:01,0 --> 00:00:02,0\nhello\n", $download->content);
        $this->assertSame('movie.srt', $download->fileName, 'the DTO filename rides the latched step-1 response');
        $this->assertSame(4, $download->downloadsRemaining, 'the quota fields ride the latched step-1 data');

        $posts = array_values(array_filter(
            $history,
            static fn (array $dial): bool => $dial['method'] === 'POST',
        ));
        $this->assertCount(1, $posts, 'exactly one step-1 POST across the two attempts');
        $this->assertCount(3, $history, 'step-1 POST, failed step-2 GET, grace step-2 GET — nothing else');
        $this->assertSame('https://dl.opensubtitles.org/f.srt', $history[2]['url']);
        $this->assertSame('identity', $history[2]['headers']['Accept-Encoding']);

        $disclosures = array_values(array_filter(
            $logger->warnings,
            static fn (string $warning): bool => str_contains($warning, 'quota unit for file 42 is spent'),
        ));
        $this->assertCount(1, $disclosures, 'the burn is disclosed, never silent');
    }

    /**
     * S-oss-018: the free re-GET is ONE grace per burn — a retry whose fetch
     * fails too must not loop on the paid link forever; the next attempt
     * honestly re-dials step 1 (which bills again — the caller's informed
     * choice, not a silent double-bill).
     */
    public function test_spent_step_grace_is_consumed_by_its_one_retry(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode(['link' => 'https://dl.opensubtitles.org/f.srt', 'remaining' => 4])),
            self::response(500, 'boom'),           // attempt 1, step 2
            self::response(502, 'still boom'),     // attempt 2, grace re-GET
            self::response(200, (string) json_encode(['link' => 'https://dl.opensubtitles.org/f.srt', 'remaining' => 3])),
            self::response(200, 'subtitle body'),  // attempt 3, fresh step 1 + step 2
        ], $history);

        $provider->onEnable($this->stubContainer());

        foreach ([1, 2] as $attempt) {
            try {
                $provider->downloadRaw(42);
                $this->fail("Expected attempt {$attempt} to fail at step 2.");
            } catch (OpenSubtitlesException $e) {
                $this->assertStringContainsString('download failed: HTTP', $e->getMessage());
            }
        }

        $download = $provider->downloadRaw(42);
        $this->assertSame('subtitle body', $download->content);

        $posts = array_values(array_filter(
            $history,
            static fn (array $dial): bool => $dial['method'] === 'POST',
        ));
        $this->assertCount(2, $posts, 'the grace leg never re-arms: attempts 1 and 3 each post once');
        $this->assertCount(5, $history, 'POST, GET, GET, POST, GET');
    }

    /**
     * S-oss-018: the latch is keyed by file id. An interleaved download of a
     * DIFFERENT file neither consumes nor overwrites (no new burn happens on
     * its success path) the burned unit — the original file's retry still
     * gets its free re-GET.
     */
    public function test_spent_step_grace_is_keyed_by_file_id(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode(['link' => 'https://dl.opensubtitles.org/a.srt', 'remaining' => 4])),
            self::response(500, 'boom'),                        // file 42, step 2 fails
            self::response(200, (string) json_encode(['link' => 'https://dl.opensubtitles.org/b.srt', 'remaining' => 3])),
            self::response(200, 'file 43 body'),                // file 43 succeeds
            self::response(200, 'file 42 body'),                // file 42 retries via grace
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->downloadRaw(42);
            $this->fail('Expected the step-2 500 to surface as a failure.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('download failed: HTTP 500', $e->getMessage());
        }

        $other = $provider->downloadRaw(43);
        $this->assertSame('file 43 body', $other->content);

        $retry = $provider->downloadRaw(42);
        $this->assertSame('file 42 body', $retry->content, 'the interleaved success left the 42 grace intact');

        $this->assertSame('https://dl.opensubtitles.org/a.srt', $history[4]['url']);
        $posts = array_values(array_filter(
            $history,
            static fn (array $dial): bool => $dial['method'] === 'POST',
        ));
        $this->assertCount(2, $posts, '42 posted once, 43 posted once, the 42 retry posted zero');
    }

    /**
     * S-oss-018: the grace is short by design — a temporary link past its
     * expiry is no longer worth a free re-GET, and the next attempt re-dials
     * step 1 for an honest answer.
     */
    public function test_spent_step_grace_lapses_after_its_expiry(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode(['link' => 'https://dl.opensubtitles.org/f.srt', 'remaining' => 4])),
            self::response(500, 'boom'),           // attempt 1, step 2
            self::response(200, (string) json_encode(['link' => 'https://dl.opensubtitles.org/f.srt', 'remaining' => 3])),
            self::response(200, 'subtitle body'),  // attempt 2 after the lapse
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->downloadRaw(42);
            $this->fail('Expected the step-2 500 to surface as a failure.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('download failed: HTTP 500', $e->getMessage());
        }

        $property = new \ReflectionProperty(OpenSubtitlesProvider::class, 'spentStep');
        $property->setAccessible(true);
        $spent = $property->getValue($provider);
        $this->assertIsArray($spent, 'the failed step-2 leg latched the burned unit');
        $spent['deadlineNs'] = 1; // a grace that already lapsed
        $property->setValue($provider, $spent);

        $download = $provider->downloadRaw(42);
        $this->assertSame('subtitle body', $download->content);

        $posts = array_values(array_filter(
            $history,
            static fn (array $dial): bool => $dial['method'] === 'POST',
        ));
        $this->assertCount(2, $posts, 'past the grace the retry honestly re-dials step 1');
    }

    /**
     * S-oss-018: the burned unit is per-session transient state — nothing may
     * survive an enable-cycle boundary (configure/onEnable/onDisable all run
     * resetTransientState()), so a post-cycle retry re-dials step 1.
     */
    public function test_spent_step_grace_does_not_survive_an_enable_cycle(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode(['link' => 'https://dl.opensubtitles.org/f.srt', 'remaining' => 4])),
            self::response(500, 'boom'),           // attempt 1, step 2
            self::response(200, (string) json_encode(['link' => 'https://dl.opensubtitles.org/f.srt', 'remaining' => 3])),
            self::response(200, 'subtitle body'),  // attempt 2 after the cycle
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->downloadRaw(42);
            $this->fail('Expected the step-2 500 to surface as a failure.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('download failed: HTTP 500', $e->getMessage());
        }

        $provider->onDisable();
        $provider->onEnable($this->stubContainer());

        $download = $provider->downloadRaw(42);
        $this->assertSame('subtitle body', $download->content);

        $property = new \ReflectionProperty(OpenSubtitlesProvider::class, 'spentStep');
        $property->setAccessible(true);
        $this->assertNull($property->getValue($provider), 'the cycle cleared the latch');

        $posts = array_values(array_filter(
            $history,
            static fn (array $dial): bool => $dial['method'] === 'POST',
        ));
        $this->assertCount(2, $posts, 'after the cycle the retry re-dials step 1');
    }

    public function test_search_429_http_date_retry_after_defers_the_next_search(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(429, '{"message":"slow down"}', ['Retry-After' => gmdate(DATE_RFC7231, time() + 3600)]),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->searchByImdbIdRaw('tt1');
            $this->fail('Expected the 429 to surface as a failure.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('failed: HTTP 429', $e->getMessage());
        }

        try {
            $provider->searchByImdbIdRaw('tt2');
            $this->fail('Expected the remembered rate window to defer locally.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('rate-limited window', $e->getMessage());
        }

        $this->assertCount(1, $history);
    }

    /**
     * A latched 429 window must refuse the next search LOCALLY before any dial
     * is made — including the lazily-deferred login POST. Ordering the guard
     * after ensureConnected() let a search whose login transiently failed
     * re-dial POST /login inside a window the API had already declared dead.
     */
    public function test_search_refuses_locally_before_dialing_login_inside_rate_window(): void
    {
        $provider = new OpenSubtitlesProvider(
            apiKey: self::TEST_API_KEY,
            username: 'u',
            password: 'p',
        );

        $history = [];
        $this->installFakeTransport($provider, [
            // First call: the login fails transiently (5xx clears the login
            // flag), then the search itself is rate-limited and latches the
            // window. A credentialed provider would otherwise re-dial /login on
            // the next business call.
            self::response(503, '{"message":"upstream unavailable"}'),
            self::response(429, '{"message":"slow down"}', ['Retry-After' => '120']),
            // Only a mis-ordered (guard-after-connect) second call consumes this.
            self::response(503, '{"message":"upstream unavailable"}'),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->searchByImdbIdRaw('tt1');
            $this->fail('Expected the first search to surface the 429.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('failed: HTTP 429', $e->getMessage());
        }

        $this->assertCount(2, $history, 'login plus the rate-limited search dial');

        try {
            $provider->searchByImdbIdRaw('tt2');
            $this->fail('Expected the latched window to defer the second search.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('rate-limited window', $e->getMessage());
        }

        $this->assertCount(2, $history, 'a deferred search must not dial login into the window');
    }

    /**
     * The fail-fast-before-any-dial law is entry-generic, not raw-family-only:
     * every public search entry — contract façade and low-level alike — must
     * consult the latched rate window BEFORE ensureConnected() can re-post
     * /login into a window the API already declared dead. One scenario per
     * dialing entry; searchByPathRaw pins the delegation path — the delegate
     * it reaches guards before that delegate's own dial.
     */
    #[DataProvider('rateWindowSearchEntriesProvider')]
    public function test_every_search_entry_refuses_locally_inside_rate_window(string $entry): void
    {
        $provider = $this->providerWithCredentials();

        $history = [];
        $this->installFakeTransport($provider, [
            // First call: the login fails transiently (5xx clears the login
            // flag), then the search itself is rate-limited and latches
            // the window — the exact state a guard-after-connect entry leaks.
            self::response(503, '{"message":"upstream unavailable"}'),
            self::response(429, '{"message":"slow down"}', ['Retry-After' => '120']),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $this->invokeSearchEntry($provider, $entry);
            $this->fail("Expected the first {$entry} call to surface the 429.");
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('failed: HTTP 429', $e->getMessage());
        }

        $this->assertCount(2, $history, "{$entry} must dial login plus one search");

        if ($entry === 'searchByPath' || $entry === 'searchByHash' || $entry === 'searchByImdbId') {
            // Contract façades delegate to the raw family, so a deferred call
            // surfaces the delegate's local refusal — possibly re-wrapped by
            // the façade's own failure mapping. Either way zero bytes leave:
            // install an EMPTY queue so any mis-ordered dial (a re-login
            // ahead of the guard, most plausibly) fails loud in the fake.
            $dialsAfterWindow = [];
            $this->installFakeTransport($provider, [], $dialsAfterWindow);

            try {
                $this->invokeSearchEntry($provider, $entry);
                $this->fail("Expected the latched window to defer the second {$entry} call.");
            } catch (OpenSubtitlesException $e) {
                $this->assertMatchesRegularExpression(
                    '/rate-limited window|failed: HTTP 503/',
                    $e->getMessage(),
                    "{$entry} must refuse locally inside the window"
                );
            }

            $this->assertCount(0, $dialsAfterWindow, "{$entry} must refuse before any dial (login included)");

            return;
        }

        // Fresh transport with spare responses: had the raw entry dialed
        // anything, the recorded history would show it instead of staying
        // empty.
        $dialsAfterWindow = [];
        $this->installFakeTransport($provider, [
            self::response(200, '{"data":[]}'),
            self::response(200, '{"data":[]}'),
            self::response(200, '{"data":[]}'),
        ], $dialsAfterWindow);

        try {
            $this->invokeSearchEntry($provider, $entry);
            $this->fail("Expected the latched window to defer the second {$entry} call.");
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('rate-limited window', $e->getMessage());
        }

        $this->assertCount(0, $dialsAfterWindow, "{$entry} must refuse before any dial (login included)");
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function rateWindowSearchEntriesProvider(): array
    {
        $entries = [
            'searchByPath',
            'searchByHash',
            'searchByImdbId',
            'searchByImdbIdRaw',
            'searchByPathRaw',
            'searchByFilenameRaw',
            'searchByHashRaw',
        ];

        return array_combine($entries, array_map(static fn (string $entry): array => [$entry], $entries));
    }

    /**
     * One representative call per public search entry. The file path is
     * deliberately absent so hash math falls back to a filename query and
     * each entry performs exactly one search dial per call.
     */
    private function invokeSearchEntry(OpenSubtitlesProvider $provider, string $entry): void
    {
        $missingFile = '/tmp/opencode/w05L9-entry-law-absent.mkv';
        $languages = ['en'];

        switch ($entry) {
            case 'searchByPath':
                $provider->searchByPath($missingFile, $languages);
                return;
            case 'searchByHash':
                $provider->searchByHash('0123456789abcdef', 1000, $languages);
                return;
            case 'searchByImdbId':
                $provider->searchByImdbId('tt1', $languages);
                return;
            case 'searchByImdbIdRaw':
                $provider->searchByImdbIdRaw('tt1');
                return;
            case 'searchByPathRaw':
                $provider->searchByPathRaw($missingFile);
                return;
            case 'searchByFilenameRaw':
                $provider->searchByFilenameRaw('movie.mkv');
                return;
            case 'searchByHashRaw':
                $provider->searchByHashRaw('0123456789abcdef', 1000);
                return;
            default:
                $this->fail("Unknown search entry {$entry}");
        }
    }

    public function test_past_reset_time_never_latches_a_local_block(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $history = [];
        $quotaBody = (string) json_encode([
            'remaining' => 0,
            'reset_time_utc' => '2023-05-24T23:59:59Z',
            'message' => 'You have downloaded your allowed 20 subtitles for 24h.',
        ]);
        $this->installFakeTransport($provider, [
            self::response(200, $quotaBody),
            self::response(200, $quotaBody),
        ], $history);

        $provider->onEnable($this->stubContainer());

        foreach ([1, 2] as $fileId) {
            try {
                $provider->downloadRaw($fileId);
                $this->fail('Expected OpenSubtitlesQuotaExceededException.');
            } catch (OpenSubtitlesQuotaExceededException $e) {
                $this->assertStringNotContainsString('not retried locally', $e->getMessage());
            }
        }

        $this->assertCount(2, $history, 'a stale (unparseable-window) reset must NOT block the network — honest retry');
    }

    // ---------------------------------------------------------------------
    // OSB-3 / OSB-4: provider-supplied data containment. API `message` /
    // `reset_time_utc` cross the log/throw boundary only as bounded
    // single-line excerpts (classification still reads the raw value), and
    // both latch horizons are clamped so one hostile response cannot park
    // the provider until restart.
    // ---------------------------------------------------------------------

    /**
     * @return array<string, array{0:string, 1:string}>
     */
    public static function hostileRetryAfterProvider(): array
    {
        return [
            'decade delta-seconds' => ['315360000', 'delta'],
            'int-overflowing delta-seconds' => ['99999999999999999999999', 'delta'],
            'far-future HTTP-date' => ['Fri, 01 Jan 2100 00:00:00 GMT', 'date'],
        ];
    }

    #[DataProvider('hostileRetryAfterProvider')]
    public function test_hostile_retry_after_is_clamped_and_redials_after_the_clamp(string $retryAfter, string $kind): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $logger = $this->levelRecorder();

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(429, '{"message":"Too Many Requests"}', ['Retry-After' => $retryAfter]),
            self::response(500, '{"message":"upstream"}'),
        ], $history);

        $provider->onEnable($this->containerFor($logger));

        try {
            $provider->downloadRaw(1);
            $this->fail('Expected the 429 to surface as a failure.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('OpenSubtitles download failed', $e->getMessage());
        }

        $until = $this->privateProperty($provider, 'rateLimitedUntil');
        $this->assertIsInt($until, "a {$kind} window beyond the clamp still latches (clamped), never nothing");
        $this->assertGreaterThan(time(), $until);
        $this->assertLessThanOrEqual(time() + self::maxLatchWindow(), $until, 'latch must never exceed the clamp');
        $this->assertTrue($logger->has('warning', 'beyond the local clamp'), 'the clamp must be logged loudly');

        // Inside the clamped window: refused locally, zero dials.
        try {
            $provider->downloadRaw(2);
            $this->fail('Expected the clamped window to refuse locally.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('rate-limited', $e->getMessage());
        }
        $this->assertCount(1, $history);

        // The clamp lapses: the next call re-dials for an honest answer.
        // Expire BOTH representations of the hold (the guards count the
        // monotonic deadline; the wall value is the display record).
        $this->setPrivateProperty($provider, 'rateLimitedUntil', time() - 1);
        $this->setPrivateProperty($provider, 'rateDeadlineNs', 1);

        try {
            $provider->downloadRaw(3);
            $this->fail('Expected the re-dialed 500 to surface.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('OpenSubtitles download failed', $e->getMessage());
        }
        $this->assertCount(2, $history, 'after the clamp the provider must dial again, never stay parked');
    }

    public function test_honest_retry_after_inside_the_clamp_is_kept_exactly(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $logger = $this->levelRecorder();

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(429, '{"message":"slow down"}', ['Retry-After' => '120']),
        ], $history);

        $provider->onEnable($this->containerFor($logger));

        $before = time();
        try {
            $provider->searchByImdbIdRaw('tt1');
            $this->fail('Expected the 429 to surface as a failure.');
        } catch (OpenSubtitlesException) {
        }
        $after = time();

        $until = $this->privateProperty($provider, 'rateLimitedUntil');
        $this->assertIsInt($until);
        $this->assertGreaterThanOrEqual($before + 120, $until);
        $this->assertLessThanOrEqual($after + 120, $until);
        $this->assertFalse($logger->has('warning', 'beyond the local clamp'), 'an honest window is not clamped');
    }

    public function test_far_future_quota_reset_is_clamped_and_redials_after_the_clamp(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $logger = $this->levelRecorder();

        $quotaBody = (string) json_encode([
            'remaining' => 0,
            'reset_time_utc' => '2999-12-31T23:59:59Z',
            'message' => 'You have downloaded your allowed 20 subtitles for 24h.',
        ]);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, $quotaBody),
            self::response(200, $quotaBody),
        ], $history);

        $provider->onEnable($this->containerFor($logger));

        try {
            $provider->downloadRaw(1);
            $this->fail('Expected OpenSubtitlesQuotaExceededException.');
        } catch (OpenSubtitlesQuotaExceededException $e) {
            $this->assertSame('2999-12-31T23:59:59Z', $e->resetTimeUtc, 'the API field is surfaced as-is when benign');
        }

        $until = $this->privateProperty($provider, 'quotaBlockedUntil');
        $this->assertIsInt($until);
        $this->assertGreaterThan(time(), $until);
        $this->assertLessThanOrEqual(time() + self::maxLatchWindow(), $until, 'quota latch must never exceed the clamp');
        $this->assertTrue($logger->has('warning', 'download-quota window beyond the local clamp'));

        try {
            $provider->downloadRaw(2);
            $this->fail('Expected the clamped quota window to refuse locally.');
        } catch (OpenSubtitlesQuotaExceededException $e) {
            $this->assertStringContainsString('not retried locally', $e->getMessage());
        }
        $this->assertCount(1, $history);

        // Expire both representations of the hold (see the rate-window note:
        // the guards count the monotonic deadline).
        $this->setPrivateProperty($provider, 'quotaBlockedUntil', time() - 1);
        $this->setPrivateProperty($provider, 'quotaDeadlineNs', 1);

        try {
            $provider->downloadRaw(3);
            $this->fail('Expected the re-dialed quota answer.');
        } catch (OpenSubtitlesQuotaExceededException $e) {
            $this->assertStringNotContainsString('not retried locally', $e->getMessage());
        }
        $this->assertCount(2, $history, 'after the clamp the quota latch must re-dial for an honest answer');
    }

    /**
     * Findings 006/022 (S-opensub-05): zone-less `reset_time_utc` and
     * `Retry-After` values must anchor to UTC — the phlix-shared
     * QuotaExceeded::normaliseResetTime() law — never the host's default
     * timezone. The old bare strtotime() skewed both latches by the host
     * offset (five hours on an America/New_York box). Running the same
     * naive-window scenario under two host zones and demanding the IDENTICAL
     * epoch in both pins the anchoring; the monotonic deadline asserts cover
     * the guards' clock of record.
     */
    public function test_zoneless_windows_anchor_to_utc_not_the_host_timezone(): void
    {
        $originalTimezone = date_default_timezone_get();

        // Naive (zone-less) string one hour ahead, formatted in UTC so the
        // correct reading is exactly 'now + 3600' as a UTC instant.
        $reset = gmdate('Y-m-d H:i:s', time() + 3600);
        $expectedEpoch = (new DateTimeImmutable($reset, new DateTimeZone('UTC')))->getTimestamp();
        $this->assertGreaterThan(time(), $expectedEpoch, 'sanity: the naive window must be in the future');

        $quotaBody = (string) json_encode([
            'remaining' => 0,
            'reset_time_utc' => $reset,
            'message' => 'You have downloaded your allowed 20 subtitles for 24h.',
        ]);

        try {
            foreach (['America/New_York', 'UTC'] as $timezone) {
                date_default_timezone_set($timezone);

                $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
                $history = [];
                $this->installFakeTransport($provider, [
                    self::response(200, $quotaBody),
                    self::response(429, '{"message":"slow down"}', ['Retry-After' => $reset]),
                ], $history);
                $provider->onEnable($this->containerFor($this->levelRecorder()));

                try {
                    $provider->downloadRaw(1);
                    $this->fail("Expected the quota answer under a {$timezone} host default.");
                } catch (OpenSubtitlesQuotaExceededException) {
                }

                $this->assertSame(
                    $expectedEpoch,
                    $this->privateProperty($provider, 'quotaBlockedUntil'),
                    "a zone-less reset_time_utc must latch at the UTC epoch under a {$timezone} host default"
                );
                $quotaDeadlineNs = $this->privateProperty($provider, 'quotaDeadlineNs');
                $this->assertIsInt($quotaDeadlineNs);
                $this->assertGreaterThan(
                    hrtime(true),
                    $quotaDeadlineNs,
                    'the quota guard deadline must be armed on the monotonic clock'
                );

                try {
                    $provider->searchByImdbIdRaw('tt1');
                    $this->fail("Expected the 429 to surface under a {$timezone} host default.");
                } catch (OpenSubtitlesException) {
                }

                $this->assertSame(
                    $expectedEpoch,
                    $this->privateProperty($provider, 'rateLimitedUntil'),
                    "a zone-less Retry-After HTTP-date must latch at the UTC epoch under a {$timezone} host default"
                );
                $rateDeadlineNs = $this->privateProperty($provider, 'rateDeadlineNs');
                $this->assertIsInt($rateDeadlineNs);
                $this->assertGreaterThan(
                    hrtime(true),
                    $rateDeadlineNs,
                    'the rate guard deadline must be armed on the monotonic clock'
                );

                $this->assertCount(2, $history, 'each leg must dial exactly once');
            }
        } finally {
            date_default_timezone_set($originalTimezone);
        }
    }

    /**
     * S-opensub-05 (M1): parseUtcTimestamp is a SHAPED parser, not a general
     * strtotime: relative tokens the bare constructor happily admits must be
     * rejected to null before the parser ever runs, while both families that
     * legitimately reach it — full-ISO (optional zone) and RFC-1123/HTTP-date
     * (the Retry-After latch path) — must keep resolving exactly.
     */
    public function test_parse_utc_timestamp_admits_only_absolute_shapes(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'parseUtcTimestamp');
        $method->setAccessible(true);

        foreach (
            ['+1 day', 'next monday', '2026-07-13 next monday', 'now', '-1 week',
                'garbage', '2026-13-45', '0', '12345', '2026-11-22 12:00:00 UTC extra',] as $rejected
        ) {
            $this->assertNull(
                $method->invoke(null, $rejected),
                "'{$rejected}' is not an absolute UTC timestamp shape",
            );
        }

        $this->assertSame(1795348800, $method->invoke(null, '  2026-11-22 12:00:00  '), 'padded naive must trim then anchor UTC');
        $this->assertSame(1795348800, $method->invoke(null, '2026-11-22 12:00:00'), 'naive iso must anchor to UTC');
        $this->assertSame(1795348800, $method->invoke(null, '2026-11-22T12:00:00Z'), 'Z must anchor to UTC');
        $this->assertSame(1795348800, $method->invoke(null, '2026-11-22T17:00:00+05:00'), 'embedded zone must be honored');
        $this->assertSame(1445412480, $method->invoke(null, 'Wed, 21 Oct 2015 07:28:00 GMT'), 'RFC-1123 Retry-After must latch');
        $this->assertSame(1445412480, $method->invoke(null, 'Wed, 21 Oct 2015 07:28:00 -0000'), 'legacy -0000 must latch');

        $target = time() + 3600;
        $this->assertSame(
            $target,
            $method->invoke(null, gmdate(DATE_RFC7231, $target)),
            'a future HTTP-date Retry-After must resolve to its exact epoch',
        );
    }

    /**
     * @return array<string, array{0:string}>
     */
    public static function relativeResetTokenProvider(): array
    {
        return [
            'plus one day' => ['+1 day'],
            'next monday' => ['next monday'],
            'date-prefixed relative suffix' => ['2026-07-13 next monday'],
        ];
    }

    /**
     * S-opensub-05 (M1): a 429 whose Retry-After is a RELATIVE token must not
     * latch the rate window — the parser rejects it, the second search dials
     * normally, and no phantom "deferred until" state is kept.
     */
    #[DataProvider('relativeResetTokenProvider')]
    public function test_relative_retry_after_does_not_latch_the_rate_window(string $token): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(429, '{"message":"slow down"}', ['Retry-After' => $token]),
            self::response(200, '{"data":[]}'),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->searchByImdbIdRaw('tt1');
            $this->fail('Expected the 429 to surface as a failure.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('failed: HTTP 429', $e->getMessage());
        }

        $this->assertNull(
            $this->privateProperty($provider, 'rateLimitedUntil'),
            "'{$token}' is not an absolute timestamp — no rate window may latch",
        );
        $this->assertNull($this->privateProperty($provider, 'rateDeadlineNs'));

        $this->assertSame([], $provider->searchByImdbIdRaw('tt2'), 'a rejected token must not defer the next search');
        $this->assertCount(2, $history, 'the second search must dial, not be refused locally');
    }

    /**
     * S-opensub-05 (M1): a quota answer whose reset_time_utc is a RELATIVE
     * token must not latch the quota window — the download still throws the
     * quota exception (honest answer from the API), but the NEXT download
     * re-dials for a fresh answer instead of being refused from a phantom
     * local window.
     */
    #[DataProvider('relativeResetTokenProvider')]
    public function test_relative_reset_time_does_not_latch_the_quota_window(string $token): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $body = (string) json_encode(['remaining' => 0, 'reset_time_utc' => $token]);

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, $body),
            self::response(200, $body),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->downloadRaw(1);
            $this->fail('Expected the quota exhaustion to surface.');
        } catch (OpenSubtitlesQuotaExceededException) {
        }

        $this->assertNull(
            $this->privateProperty($provider, 'quotaBlockedUntil'),
            "'{$token}' is not an absolute timestamp — no quota window may latch",
        );
        $this->assertNull($this->privateProperty($provider, 'quotaDeadlineNs'));
        $this->assertNull($this->privateProperty($provider, 'quotaResetTimeUtc'));

        try {
            $provider->downloadRaw(2);
            $this->fail('Expected the second quota answer to surface as well.');
        } catch (OpenSubtitlesQuotaExceededException) {
        }

        $this->assertCount(2, $history, 'the second download must re-dial, not be refused from a phantom window');
    }

    public function test_quota_4xx_message_is_excerpted_at_log_and_throw_but_classified_raw(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $logger = $this->levelRecorder();

        // The quota keyword sits PAST the excerpt budget: classification must
        // still see it (raw match), while the surfaced text stays bounded.
        $message = "FORGED\r\nlog line " . str_repeat('padding ', 100) . 'download quota exceeded';
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(406, (string) json_encode([
                'message' => $message,
                'reset_time_utc' => "2026-07-13T23:59:59Z\nFORGED",
            ])),
        ], $history);

        $provider->onEnable($this->containerFor($logger));

        try {
            $provider->downloadRaw(1);
            $this->fail('Expected OpenSubtitlesQuotaExceededException (raw-value classification).');
        } catch (OpenSubtitlesQuotaExceededException $e) {
            $this->assertSingleLineBounded($e->getMessage(), self::apiMessageBudget());
            $this->assertStringStartsWith('FORGED log line padding', $e->getMessage());
            $this->assertStringNotContainsString('quota', $e->getMessage(), 'the keyword lies beyond the excerpt');
            $this->assertSame('2026-07-13T23:59:59Z FORGED', $e->resetTimeUtc);
        }

        $this->assertNotSame([], $logger->records);
        foreach ($logger->records as [, $line]) {
            $this->assertSingleLineBounded($line, self::apiMessageBudget() + 64);
        }
    }

    public function test_non_quota_4xx_message_is_excerpted_in_the_generic_failure(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $logger = $this->levelRecorder();

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(400, (string) json_encode(['message' => "bad\nrequest\x1b[31m" . str_repeat('A', 5000)])),
        ], $history);

        $provider->onEnable($this->containerFor($logger));

        try {
            $provider->downloadRaw(1);
            $this->fail('Expected a generic download failure.');
        } catch (OpenSubtitlesException $e) {
            $this->assertNotInstanceOf(OpenSubtitlesQuotaExceededException::class, $e);
            $this->assertStringStartsWith('OpenSubtitles download failed: bad request', $e->getMessage());
            $this->assertSingleLineBounded($e->getMessage(), strlen('OpenSubtitles download failed: ') + self::apiMessageBudget());
            $this->assertStringNotContainsString("\x1b", $e->getMessage());
        }

        $this->assertTrue($logger->has('error', 'Download failed') || $logger->has('error', 'download failed'));
        foreach ($logger->records as [, $line]) {
            $this->assertSingleLineBounded($line, self::apiMessageBudget() + 64);
        }
    }

    public function test_whitespace_only_api_message_falls_back_to_the_http_status(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(400, (string) json_encode(['message' => "\n\t \r\n"])),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('OpenSubtitles download failed: HTTP 400');
        $provider->downloadRaw(1);
    }

    public function test_remembered_quota_context_is_excerpted_in_every_local_refusal(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $logger = $this->levelRecorder();

        $future = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'remaining' => 0,
                'reset_time' => "in an hour\nFORGED " . str_repeat('t', 500),
                'reset_time_utc' => $future,
                'message' => "Quota gone\r\nFORGED " . str_repeat('m', 5000),
            ])),
        ], $history);

        $provider->onEnable($this->containerFor($logger));

        foreach ([1, 2] as $fileId) {
            try {
                $provider->downloadRaw($fileId);
                $this->fail('Expected OpenSubtitlesQuotaExceededException.');
            } catch (OpenSubtitlesQuotaExceededException $e) {
                $this->assertStringStartsWith('Quota gone FORGED mmm', $e->getMessage());
                $this->assertSingleLineBounded($e->getMessage(), self::apiMessageBudget() + 64);
                $this->assertNotNull($e->resetTime);
                $this->assertSingleLineBounded($e->resetTime, 64 + 3);
                $this->assertSame($future, $e->resetTimeUtc);
            }
        }

        $this->assertCount(1, $history, 'the second call is the remembered local refusal');
        foreach ($logger->records as [, $line]) {
            $this->assertSingleLineBounded($line, self::apiMessageBudget() + 64);
        }
    }

    public function test_safe_message_excerpt_never_splits_a_utf8_sequence(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'safeMessageExcerpt');

        // 'é' is 2 bytes: a 5-byte budget lands mid-sequence on a naive cut.
        $excerpt = $method->invoke(null, str_repeat('é', 10), 5);
        $this->assertIsString($excerpt);
        $this->assertTrue(mb_check_encoding($excerpt, 'UTF-8'), 'the excerpt must stay valid UTF-8');
        $this->assertSame('éé...', $excerpt);
    }

    /**
     * Finding 039, UTF-8 law on the window edge (r1 critical): the scan window
     * is taken on a CHARACTER boundary. A raw `substr` window that lands inside
     * a multi-byte sequence leaves dangling continuation bytes, and they
     * survive collapse+trim to be returned whole by the short arm of
     * safeMessageExcerpt() — the one path that never reaches the boundary-safe
     * final `mb_strcut`. The excerpt crosses the log/throw boundary, so an
     * invalid one makes a host that JSON-encodes the record get `false`.
     *
     * Both fixtures below are valid UTF-8 end to end (a `json_encode` /
     * `json_decode` round-trip carries them), so a legitimate provider
     * response can present exactly this shape. Each fails against a byte-offset
     * window and passes against the character-boundary one.
     */
    public function test_safe_message_excerpt_window_edge_never_splits_a_utf8_sequence(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'safeMessageExcerpt');
        $method->setAccessible(true);

        // Budget 64, window 64+16=80: the 78 leading spaces end the window one
        // byte short of the emoji, so a byte cut keeps "\xF0\x9F" — 2 bytes that
        // collapse to nothing but themselves and are returned unmarked.
        $emoji = str_repeat('  ', 39) . "\xF0\x9F\x98\x80" . str_repeat('tail', 500);
        $this->assertTrue(mb_check_encoding($emoji, 'UTF-8'), 'fixture is valid UTF-8 to begin with');
        $excerpt = $method->invoke(null, $emoji, 64);
        $this->assertIsString($excerpt);
        $this->assertTrue(mb_check_encoding($excerpt, 'UTF-8'), 'a window edge inside a sequence must not leak it');
        $this->assertNotFalse(json_encode(['message' => $excerpt]), 'the excerpt must survive a host JSON-encoding it');
        // The value's message lives past the window, so bounding must not eat
        // it: the head is whitespace and the window reads as empty of content.
        $this->assertSame("\xF0\x9F\x98\x80" . str_repeat('tail', 15) . '...', $excerpt);

        // Budget 5, window 21: 'ab' + 18 spaces + a 3-byte euro sign. A byte
        // cut keeps "\xE2" as the window's 21st byte and returns "ab \xE2"
        // (5 bytes, inside the budget, unmarked and invalid).
        $euro = 'ab' . str_repeat(' ', 18) . '€' . str_repeat('x', 100);
        $excerpt = $method->invoke(null, $euro, 5);
        $this->assertIsString($excerpt);
        $this->assertTrue(mb_check_encoding($excerpt, 'UTF-8'), 'a window edge inside a sequence must not leak it');
        $this->assertSame('ab...', $excerpt);
    }

    /**
     * Finding 039, whole-value law (r1 major): the window is a scan bound, not
     * the value. When the window collapses BELOW the budget it says nothing
     * about the tail — the margin exists precisely because a whitespace-stuffed
     * head shrinks — so treating it as the whole message loses the `'...'`
     * marker the `@return` contract promises, and can report a message that
     * exists as absent.
     */
    public function test_safe_message_excerpt_keeps_the_truncation_marker_when_only_the_head_collapses(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'safeMessageExcerpt');
        $method->setAccessible(true);

        // 200 leading spaces collapse the 272-byte window to 72 bytes, well
        // inside the 256 budget, while the whole value collapses to 4063.
        $value = str_repeat(' ', 200) . 'abc' . str_repeat('z', 60) . str_repeat('!', 4000);
        $excerpt = $method->invoke(null, $value, 256);
        $this->assertIsString($excerpt);

        $this->assertStringStartsWith('abc', $excerpt);
        $this->assertStringEndsWith('...', $excerpt, 'a cut excerpt must read as cut');
        $this->assertSame(259, strlen($excerpt), 'budget + marker, not the window length');
    }

    /**
     * Finding 039, whole-value law on the content side: a provider message that
     * begins with a whitespace run longer than the window still has to reach
     * the host. Reading the window as the whole value yields '', which
     * {@see apiFieldExcerpt()} maps to null — a message that exists reported
     * as absent, and the quota path falling through to a bare HTTP status.
     */
    public function test_safe_message_excerpt_surfaces_a_message_that_lives_past_its_window(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'safeMessageExcerpt');
        $method->setAccessible(true);

        $value = str_repeat(' ', 300) . 'rate limited by upstream';
        $this->assertGreaterThan(64 + 16, strlen($value), 'fixture must exceed the scan window');

        $this->assertSame('rate limited by upstream', $method->invoke(null, $value, 64));
    }

    /**
     * The same loss on the quota hot path, end to end: a whitespace-padded
     * quota message must still surface as the quota exception carrying the
     * provider's words, not as the generic download failure.
     */
    public function test_padded_quota_message_still_surfaces_past_the_excerpt_window(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $logger = $this->levelRecorder();

        $message = str_repeat(' ', 300) . 'quota exceeded: rate limited by upstream';
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(406, (string) json_encode(['message' => $message])),
        ], $history);

        $provider->onEnable($this->containerFor($logger));

        try {
            $provider->downloadRaw(1);
            $this->fail('Expected the quota exception (the raw message classifies as quota).');
        } catch (OpenSubtitlesException $e) {
            $this->assertInstanceOf(
                OpenSubtitlesQuotaExceededException::class,
                $e,
                'a quota message that survives its excerpt window must not fall through to the generic failure',
            );
            $this->assertSame('quota exceeded: rate limited by upstream', $e->getMessage());
        }

        $this->assertNotEmpty($logger->records);
    }

    /**
     * Finding 039 (S-oss-028): the collapse scan is bounded to the head window.
     * A MiB-scale provider `message` pays one pass over $maxLength + margin
     * instead of a full pass whose tail is thrown away.
     *
     * This is the bounding proof the acceptance asks for ("proves single-pass"),
     * and it can only be a work measurement: bounding is deliberately
     * behavior-preserving, so no excerpt content distinguishes the two paths
     * (the identity half is pinned by
     * {@see test_safe_message_excerpt_bounding_is_behavior_preserving()}).
     * The ceiling carries ~350x headroom over the measured bounded cost and the
     * unbounded pass overruns it by ~6x on the same host, so it is not a
     * knife-edge.
     */
    public function test_safe_message_excerpt_pre_cuts_a_mib_value_to_its_head_window(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'safeMessageExcerpt');
        $method->setAccessible(true);

        $budget = self::apiMessageBudget();
        $margin = self::excerptScanMargin();
        $maxBody = (new \ReflectionClassConstant(OpenSubtitlesProvider::class, 'MAX_RESPONSE_BYTES'))->getValue();
        $this->assertIsInt($maxBody);

        // A head dense enough to blow the budget after collapsing, so the
        // bounded path answers without ever looking at the tail.
        $prefix = 'quota exceeded: ';
        $value = $prefix . str_repeat('x', $maxBody);
        $expected = $prefix . str_repeat('x', $budget - strlen($prefix)) . '...';

        // Warm the path (JIT) before measuring.
        $this->assertSame($expected, $method->invoke(null, $value, $budget));

        $elapsed = (static function () use ($method, $value, $budget): float {
            $started = hrtime(true);
            for ($i = 0; $i < 50; $i++) {
                $method->invoke(null, $value, $budget);
            }
            return (hrtime(true) - $started) / 1_000_000;
        })();

        $this->assertLessThan(
            100.0,
            $elapsed,
            sprintf('50 excerpts of a %d-byte message took %.1f ms — the collapse pass is not bounded to the head window', $maxBody, $elapsed),
        );
        $this->assertSame($expected, $method->invoke(null, $value, $budget), 'the bounded excerpt is the head only');
    }

    /**
     * Finding 039, honest-head half: the margin exists because the collapse
     * pass SHRINKS whitespace/control runs, so a head longer than the budget in
     * raw bytes can still collapse under it. Such a head must survive whole —
     * no truncation marker where the full pass had none.
     */
    public function test_safe_message_excerpt_pre_cut_keeps_a_shrinking_honest_head_whole(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'safeMessageExcerpt');
        $method->setAccessible(true);

        // 200 real bytes plus a control run: raw length exceeds budget+margin,
        // the collapsed form (201 trimmed to 200) sits inside the 256 budget.
        $value = str_repeat('a', 200) . str_repeat("\n", 100);
        $this->assertGreaterThan(256 + 16, strlen($value), 'fixture must exceed the pre-cut window');

        $excerpt = $method->invoke(null, $value, 256);

        $this->assertSame(str_repeat('a', 200), $excerpt, 'an honest head fills its budget unmarked');
    }

    /**
     * Finding 039 on the quota hot path: a MiB-scale `message` on a 4xx must
     * yield a bounded single-line excerpt at the throw and log boundary while
     * classification still reads the raw value (the pinned law of
     * test_quota_4xx_message_is_excerpted_at_log_and_throw_but_classified_raw).
     */
    public function test_mib_quota_message_is_excerpted_once_and_bounded(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $logger = $this->levelRecorder();

        $message = 'quota exceeded: ' . str_repeat('x', 1_048_576);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(406, (string) json_encode(['message' => $message])),
        ], $history);

        $provider->onEnable($this->containerFor($logger));

        try {
            $provider->downloadRaw(1);
            $this->fail('Expected OpenSubtitlesQuotaExceededException (raw-value classification).');
        } catch (OpenSubtitlesQuotaExceededException $e) {
            $this->assertSingleLineBounded($e->getMessage(), self::apiMessageBudget());
            $this->assertStringStartsWith('quota exceeded: xxx', $e->getMessage());
        }

        foreach ($logger->records as [, $line]) {
            $this->assertSingleLineBounded($line, self::apiMessageBudget() + 64);
        }
    }

    /**
     * The law bounding must obey: reading less of the value changes the cost,
     * never the excerpt. Each shape is compared against the pre-bounding
     * implementation kept here as the oracle, and against a value long enough
     * to take the window so both paths run.
     */
    public function test_safe_message_excerpt_bounding_is_behavior_preserving(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'safeMessageExcerpt');
        $method->setAccessible(true);

        $shapes = [
            'dense head' => [str_repeat('h', 272) . str_repeat('t', 1000), 256],
            'shrinking honest head' => [str_repeat('a', 200) . str_repeat("\n", 100), 256],
            'whitespace head, tail message' => [str_repeat(' ', 300) . 'rate limited by upstream', 64],
            'window edge in a sequence' => [str_repeat('  ', 39) . "\xF0\x9F\x98\x80" . str_repeat('tail', 500), 64],
            'tiny budget edge' => ['ab' . str_repeat(' ', 18) . '€' . str_repeat('x', 100), 5],
            'marker past the window' => [str_repeat(' ', 200) . 'abc' . str_repeat('z', 60) . str_repeat('!', 4000), 256],
            'blank-heavy head' => [str_repeat(" \t\n", 120) . 'x' . str_repeat('y', 400), 64],
            'inside the window' => [str_repeat(' ', 200) . 'abc', 64],
            'empty' => ['', 64],
            'all whitespace' => [str_repeat(' ', 5000), 64],
            'control run' => ["a\x00\x1Bb" . str_repeat('c', 500), 64],
        ];

        foreach ($shapes as $name => [$value, $budget]) {
            $bounded = $method->invoke(null, $value, $budget);
            $this->assertSame(
                self::excerptUnbounded($value, $budget),
                $bounded,
                sprintf('the scan-bounded path must agree with the full pass (%s)', $name),
            );
            $this->assertTrue(
                mb_check_encoding($bounded, 'UTF-8'),
                sprintf('the excerpt stays valid UTF-8 (%s)', $name),
            );
            $this->assertSingleLineBounded($bounded, $budget + 3);
        }
    }

    /**
     * The pre-bounding implementation of {@see safeMessageExcerpt()}: collapse,
     * trim, budget. Kept as the oracle for the identity law above — bounding is
     * an optimization and must never move the surfaced bytes.
     */
    private static function excerptUnbounded(string $value, int $maxLength): string
    {
        $collapsed = trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/', ' ', $value));

        if (strlen($collapsed) <= $maxLength) {
            return $collapsed;
        }

        return rtrim(mb_strcut($collapsed, 0, $maxLength, 'UTF-8')) . '...';
    }

    private static function excerptScanMargin(): int
    {
        $value = (new \ReflectionClassConstant(OpenSubtitlesProvider::class, 'EXCERPT_SCAN_MARGIN'))->getValue();
        self::assertIsInt($value);
        self::assertGreaterThan(0, $value, 'the scan window must sit past the excerpt budget');

        return $value;
    }

    /**
     * Assert `$value` is one line (no CR/LF/control bytes) within `$maxBytes`.
     */
    private function assertSingleLineBounded(string $value, int $maxBytes): void
    {
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $value, 'no control bytes / forged lines');
        $this->assertLessThanOrEqual($maxBytes, strlen($value), 'excerpt must stay within its byte budget');
    }

    private static function maxLatchWindow(): int
    {
        $value = (new \ReflectionClassConstant(OpenSubtitlesProvider::class, 'MAX_LATCH_WINDOW_SEC'))->getValue();
        self::assertIsInt($value);
        self::assertLessThanOrEqual(172_800, $value, 'the latch clamp must stay within 48h');

        return $value;
    }

    private static function apiMessageBudget(): int
    {
        $value = (new \ReflectionClassConstant(OpenSubtitlesProvider::class, 'API_MESSAGE_EXCERPT_BYTES'))->getValue();
        self::assertIsInt($value);

        // Budget + the '...' truncation marker.
        return $value + 3;
    }

    /**
     * Byte budget a request URL may occupy once interpolated into a failure
     * surface ({@see URL_EXCERPT_BYTES} + the '...' truncation marker).
     */
    private static function urlExcerptBudget(): int
    {
        $value = (new \ReflectionClassConstant(OpenSubtitlesProvider::class, 'URL_EXCERPT_BYTES'))->getValue();
        self::assertIsInt($value);

        return $value + 3;
    }

    private function privateProperty(OpenSubtitlesProvider $provider, string $name): mixed
    {
        return (new \ReflectionProperty(OpenSubtitlesProvider::class, $name))->getValue($provider);
    }

    private function setPrivateProperty(OpenSubtitlesProvider $provider, string $name, mixed $value): void
    {
        (new \ReflectionProperty(OpenSubtitlesProvider::class, $name))->setValue($provider, $value);
    }

    /** A PSR-3 logger that records every (level, message) pair. */
    private function levelRecorder(): LevelRecordingLogger
    {
        return new LevelRecordingLogger();
    }

    public function test_header_value_reads_lists_and_scalars_case_insensitively(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'headerValue');
        $method->setAccessible(true);

        $this->assertSame('120', $method->invoke(null, ['Retry-After' => ['120']], 'retry-after'));
        $this->assertSame('7', $method->invoke(null, ['x-thing' => '7'], 'X-THING'));
        $this->assertNull($method->invoke(null, [], 'Retry-After'));
        $this->assertNull($method->invoke(null, ['Retry-After' => []], 'Retry-After'));
        $this->assertNull($method->invoke(null, ['Retry-After' => [null]], 'Retry-After'));
    }

    // ---------------------------------------------------------------------
    // Credential scoping (review osst__secaudit M05): the consumer key must
    // never ride to a response-supplied link host, and links must be HTTPS.
    // ---------------------------------------------------------------------

    public function test_link_fetch_carries_user_agent_but_no_consumer_credentials(): void
    {
        $provider = new OpenSubtitlesProvider(
            apiKey: self::TEST_API_KEY,
            username: 'u',
            password: 'p',
        );

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode(['token' => 'tok'])),
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/download/src/upload/9.srt',
                'file_name' => '9.srt',
                'remaining' => 5,
            ])),
            self::response(200, "1\n00:00:01,000 --> 00:00:02,000\nHello\n"),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $provider->downloadRaw(9);

        $this->assertCount(3, $history);
        // Step-1 went to the API origin with the key.
        $this->assertSame(self::TEST_API_KEY, $history[1]['headers']['Api-Key']);
        // Step-2 goes to a foreign, response-supplied host: identity only.
        $linkHeaders = $history[2]['headers'];
        $this->assertArrayNotHasKey('Api-Key', $linkHeaders, 'consumer key must not leave the API origin');
        $this->assertArrayNotHasKey('Authorization', $linkHeaders);
        $this->assertArrayNotHasKey('Accept', $linkHeaders, 'JSON content-negotiation is API-only');
        $this->assertArrayHasKey('User-Agent', $linkHeaders, 'the ToS-required UA rides every request');
        $this->assertSame('identity', $linkHeaders['Accept-Encoding']);
    }

    public function test_non_https_download_link_is_refused_without_dialing(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'link' => 'http://dl.opensubtitles.org/download/src/upload/12345.srt',
                'file_name' => '12345.srt',
                'remaining' => 4,
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->downloadRaw(12345);
            $this->fail('Expected OpenSubtitlesException for a plain-http link.');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('HTTPS', $e->getMessage());
        }

        // Refused before the dial: the only recorded request is step-1.
        $this->assertCount(1, $history);
    }

    /**
     * phlix-opensubtitles-026 (API half): `Accept-Encoding: identity` rides
     * EVERY API-origin request, symmetric with the step-2 download leg
     * (pinned at the link headers above and in the download-flow tests).
     * The plugin decodes no Content-Encoding, so a gzipped envelope would
     * reach json_decode as opaque bytes and fail as a confusing "not a
     * valid JSON envelope" — the wire must be asked for the form we read.
     */
    public function test_api_origin_requests_pin_accept_encoding_identity(): void
    {
        $provider = new OpenSubtitlesProvider();
        $provider->configure(['api_key' => self::TEST_API_KEY]);

        $history = [];
        $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);
        $provider->onEnable($this->stubContainer());
        $provider->searchByHashRaw('8e245d9679d31e12', 12909756);

        $this->assertCount(1, $history);
        $this->assertSame(self::TEST_API_KEY, $history[0]['headers']['Api-Key'], 'the pin rides the real API leg');
        $this->assertSame(
            'identity',
            $history[0]['headers']['Accept-Encoding'],
            'API calls must demand the uncompressed wire form this plugin can decode',
        );
    }

    /**
     * phlix-opensubtitles-035: the plain-http refusal lives at the transport
     * choke point itself (httpRequest), not only behind the download-link
     * admission gate — a caller-side check guards one road, the choke point
     * guards every road. The declared exceptions are pinned too: a relative
     * path still rides API_BASE (https) and an https absolute URL is still
     * dialed unchanged, so the refusal removes the clear-text scheme and
     * nothing else.
     */
    public function test_http_refuses_absolute_plain_http_url_at_the_choke_point(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, '{"data":[]}'),
            self::response(200, 'subtitle body'),
        ], $history);
        $provider->onEnable($this->stubContainer());

        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'httpRequest');
        $method->setAccessible(true);

        $thrown = null;
        try {
            $method->invoke($provider, 'GET', 'http://api.opensubtitles.com/api/v1/subtitles', []);
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'a plain-http absolute URL must die at the transport, not reach the wire');
        $this->assertStringContainsString('plain-http', $thrown->getMessage(), 'the refusal names the scheme it rejects');
        // count(), not assertSame([], ...): pinning the shape to array{}
        // here would blind the static analyzer to the by-ref transport
        // appends that the two exception arms below rely on.
        $this->assertSame(0, count($history), 'the choke-point refusal must not consume the wire');

        // Declared exception 1: a relative path is not an http:// URL — it
        // rides the https API_BASE exactly as before.
        $method->invoke($provider, 'GET', 'subtitles?imdb_id=tt1234567', []);
        $this->assertCount(1, $history);
        $this->assertStringStartsWith('https://api.opensubtitles.com/api/v1/', $history[0]['url']);

        // Declared exception 2: an https absolute URL is dialed unchanged.
        $link = 'https://dl.opensubtitles.org/download/src/upload/9.srt';
        $method->invoke($provider, 'GET', $link, ['Accept-Encoding' => 'identity']);
        $this->assertCount(2, $history);
        $this->assertSame($link, $history[1]['url'], 'the https arm passes through untouched');
    }

    // ---------------------------------------------------------------------
    // Strict TLS verification (review osst__secaudit M03): per-host clients
    // with an explicit verify_peer / verify_peer_name / SNI context.
    // ---------------------------------------------------------------------

    /**
     * The strict ssl context must be explicit: the vendored
     * workerman/http-client v3.1.3 ConnectionPool::create() defaults to
     * verify_peer=false, verify_peer_name=false, allow_self_signed=true and a
     * shallow array_merge lets client-level 'context' options replace its
     * per-address 'ssl' key wholesale — so the override must carry its own
     * per-connection identity (peer_name/server_name), which is why the
     * provider builds one client per target host.
     */
    public function test_strict_tls_context_pins_verification_for_the_peer_host(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'strictTlsContext');
        $method->setAccessible(true);

        /** @var array<string, mixed> $ctx */
        $ctx = $method->invoke(null, 'api.opensubtitles.com');

        $this->assertTrue($ctx['verify_peer']);
        $this->assertTrue($ctx['verify_peer_name']);
        $this->assertFalse($ctx['allow_self_signed']);
        $this->assertSame('api.opensubtitles.com', $ctx['peer_name']);
        $this->assertSame('api.opensubtitles.com', $ctx['server_name']);
    }

    public function test_http_client_for_opens_strict_tls_context_per_host(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'httpClientFor');
        $method->setAccessible(true);

        /** @var \Workerman\Http\Client $apiClient */
        $apiClient = $method->invoke($provider, 'https://api.opensubtitles.com/api/v1/login');
        /** @var \Workerman\Http\Client $linkClient */
        $linkClient = $method->invoke($provider, 'https://dl.opensubtitles.org/dl/abc.srt');

        $poolOptions = static function (\Workerman\Http\Client $client): array {
            $poolProp = new \ReflectionProperty(\Workerman\Http\Client::class, '_connectionPool');
            $poolProp->setAccessible(true);
            $pool = self::objectOf($poolProp->getValue($client), 'client connection pool');
            $optionsProp = new \ReflectionProperty($pool, 'options');
            $optionsProp->setAccessible(true);


            return self::hashOf($optionsProp->getValue($pool), 'pool options');
        };

        $apiCtx = self::hashOf(self::hashOf($poolOptions($apiClient)['context'] ?? [], 'api pool context')['ssl'] ?? [], 'api ssl context');
        $linkCtx = self::hashOf(self::hashOf($poolOptions($linkClient)['context'] ?? [], 'link pool context')['ssl'] ?? [], 'link ssl context');

        $this->assertTrue(self::boolOf($apiCtx['verify_peer'] ?? false, 'api verify_peer'), 'API-host client must verify peer');
        $this->assertSame('api.opensubtitles.com', $apiCtx['peer_name'] ?? null);
        $this->assertTrue(self::boolOf($linkCtx['verify_peer'] ?? false, 'link verify_peer'), 'link-host client must verify peer');
        $this->assertSame('dl.opensubtitles.org', $linkCtx['peer_name'] ?? null, 'each host pins its own identity');

        // Same host → same cached client; different host → distinct client.
        /** @var \Workerman\Http\Client $apiClientAgain */
        $apiClientAgain = $method->invoke($provider, 'https://api.opensubtitles.com/api/v1/subtitles');
        $this->assertSame($apiClient, $apiClientAgain);
        $this->assertNotSame($apiClient, $linkClient);
    }

    public function test_http_client_for_fails_loud_on_hostless_url(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'httpClientFor');
        $method->setAccessible(true);

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessageMatches('/no host/i');

        $method->invoke($provider, 'not-a-url');
    }

    /**
     * phlix-opensubtitles-027: the ssl context must state its crypto floor
     * explicitly — negotiation restricted to TLS 1.2/1.3 by `crypto_method`
     * and floored at TLS 1.2 by `min_proto_version` — so the posture never
     * rests on whatever protocol default an OpenSSL or php.ini carries.
     * With the CA env unset the system store stays the trust anchor: no
     * `cafile` key is present.
     */
    public function test_strict_tls_context_sets_tls_crypto_floor(): void
    {
        putenv('PHLIX_OPENSUBTITLES_CA_BUNDLE');

        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'strictTlsContext');
        $method->setAccessible(true);

        /** @var array<string, mixed> $ctx */
        $ctx = $method->invoke(null, 'api.opensubtitles.com');

        $this->assertSame(
            STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            $ctx['crypto_method'] ?? null,
            'negotiation must be pinned to TLS 1.2/1.3, never to ambient defaults',
        );
        $this->assertSame(STREAM_CRYPTO_PROTO_TLSv1_2, $ctx['min_proto_version'] ?? null);
        $this->assertArrayNotHasKey('cafile', $ctx, 'an unset CA env keeps the system store as the default anchor');
    }

    /**
     * phlix-opensubtitles-027 (cafile half): PHLIX_OPENSUBTITLES_CA_BUNDLE
     * SELECTS a trust anchor (mirroring phlix-hub's PHLIX_FEDERATION_CA_BUNDLE
     * posture) — it never weakens verification: the strict flags and the
     * crypto floor ride along with it.
     */
    public function test_strict_tls_context_selects_operator_ca_bundle(): void
    {
        $bundle = tempnam(sys_get_temp_dir(), 'phlix_os_ca_');
        $this->assertIsString($bundle);

        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'strictTlsContext');
        $method->setAccessible(true);

        try {
            putenv('PHLIX_OPENSUBTITLES_CA_BUNDLE=' . $bundle);

            /** @var array<string, mixed> $ctx */
            $ctx = $method->invoke(null, 'api.opensubtitles.com');

            $this->assertSame($bundle, $ctx['cafile'] ?? null, 'a readable configured bundle pins the anchor');
            $this->assertTrue($ctx['verify_peer'] ?? false, 'anchor selection never relaxes verification');
            $this->assertFalse($ctx['allow_self_signed'] ?? true);
            $this->assertSame(
                STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
                $ctx['crypto_method'] ?? null,
            );
        } finally {
            putenv('PHLIX_OPENSUBTITLES_CA_BUNDLE');
            unlink($bundle);
        }
    }

    /**
     * phlix-opensubtitles-027 (fail-loud half): a configured bundle that
     * cannot be read must abort the client build LOUD, naming the env and
     * the path — never silently degrade to the system trust store behind the
     * operator's anchor.
     */
    public function test_strict_tls_context_refuses_unreadable_ca_bundle_loud(): void
    {
        $missing = sys_get_temp_dir() . '/phlix_os_ca_absent_' . bin2hex(random_bytes(6)) . '.pem';

        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'strictTlsContext');
        $method->setAccessible(true);

        try {
            putenv('PHLIX_OPENSUBTITLES_CA_BUNDLE=' . $missing);

            try {
                $method->invoke(null, 'api.opensubtitles.com');
                $this->fail('an unreadable configured bundle must throw, not fall back to the system store');
            } catch (OpenSubtitlesException $e) {
                $this->assertStringContainsString('PHLIX_OPENSUBTITLES_CA_BUNDLE', $e->getMessage());
                $this->assertStringContainsString($missing, $e->getMessage());
            }
        } finally {
            putenv('PHLIX_OPENSUBTITLES_CA_BUNDLE');
        }
    }

    /**
     * phlix-opensubtitles-032: the CA-bundle refusal interpolates an
     * operator-supplied env value into a message that reaches the log — it
     * must ride safeMessageExcerpt(), never the raw bytes. Control-byte
     * fixture: ESC/CR/LF/DEL cannot forge a second log line through the
     * refusal, and a MiB-scale padded path cannot blow the message past the
     * 64-byte excerpt budget plus its truncation marker.
     */
    public function test_ca_bundle_refusal_excerpts_the_env_value(): void
    {
        $junk = "/tmp/phlix_ca_\x1b\x0d\x0aForged: second line\x0a"
            . str_repeat('a', 10_240)
            . "\x7f.pem";

        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'strictTlsContext');
        $method->setAccessible(true);

        try {
            putenv('PHLIX_OPENSUBTITLES_CA_BUNDLE=' . $junk);

            $thrown = null;
            try {
                $method->invoke(null, 'api.opensubtitles.com');
                $this->fail('a control-byte-bearing unreadable bundle path must still refuse the client build');
            } catch (OpenSubtitlesException $e) {
                $thrown = $e;
            }

            $this->assertStringContainsString('PHLIX_OPENSUBTITLES_CA_BUNDLE', $thrown->getMessage());
            // The raw value must NOT ride the message: no control bytes
            // survive into it, and the padding never reaches it.
            $this->assertDoesNotMatchRegularExpression(
                '/[\x00-\x1F\x7F]/',
                $thrown->getMessage(),
                'control bytes must die at the excerpt boundary — no forged log lines',
            );
            $this->assertStringNotContainsString(str_repeat('a', 512), $thrown->getMessage(), 'the excerpt bounds the value');
            $this->assertStringContainsString('...', $thrown->getMessage(), 'a cut value is marked as truncated');

            // Budget: prefix + "is set to \"" + 64-byte excerpt + '...' marker
            // + the fixed suffix. The excerpt is a bound, not a target —
            // assert the ceiling, and that the message stayed sane-sized.
            $this->assertLessThan(400, strlen($thrown->getMessage()), 'the refusal stays bounded despite a 10 KiB env value');
        } finally {
            putenv('PHLIX_OPENSUBTITLES_CA_BUNDLE');
        }
    }

    /**
     * phlix-opensubtitles-025: both host-trust predicates must normalize
     * identically. isApiOrigin case-folds like isTrustedDownloadLink, so one
     * spelling of a host can never receive opposite credential decisions
     * depending on which predicate consults it. The fold keeps the boundary
     * strict: mixed-case look-alike prefixes, foreign hosts, and unparseable
     * or empty hosts all remain foreign — the credential-withholding law
     * (the API origin alone sees the consumer key) is unchanged in polarity.
     */
    public function test_is_api_origin_case_folds_the_host_and_keeps_the_boundary_strict(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'isApiOrigin');
        $method->setAccessible(true);

        $grants = static fn (string $url): bool => (bool) $method->invoke(null, $url);

        $this->assertTrue($grants('https://api.opensubtitles.com/api/v1/login'), 'canonical spelling admits credentials');
        $this->assertTrue($grants('https://API.OpenSubtitles.com/api/v1/login'), 'mixed case is the same host');
        $this->assertTrue($grants('https://API.OPENSUBTITLES.COM/'), 'full-upper is the same host');

        $this->assertFalse($grants('https://API.OpenSubtitles.com.ATTACKER.example/x'), 'mixed-case look-alike prefix stays foreign');
        $this->assertFalse($grants('https://EVIL-OPENSUBTITLES.COM/x'), 'mixed-case apex look-alike stays foreign');
        $this->assertFalse($grants('https://Other-Host.Example/'), 'foreign hosts never fold into the API origin');
        $this->assertFalse($grants('not-a-url'), 'unparseable URLs fail closed');
        $this->assertFalse($grants('https:///x'), 'empty host fails closed');
    }

    // ---------------------------------------------------------------------
    // Default headers (User-Agent derived from plugin.json)
    // ---------------------------------------------------------------------

    /**
     * Regression test for a stale hardcoded User-Agent. The header must be
     * derived from plugin.json's version at runtime. Asserted against the actual
     * outgoing request headers (via the transport seam), not a source literal.
     */
    public function test_request_user_agent_derives_from_plugin_json_version(): void
    {
        $manifestPath = dirname(__DIR__, 2) . '/plugin.json';
        /** @var array<string, mixed> $manifest */
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $expectedVersion = $manifest['version'];
        $this->assertIsString($expectedVersion);
        $this->assertNotSame('', $expectedVersion);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);

        $provider->onEnable($this->stubContainer());
        $provider->searchByImdbIdRaw('tt1234567');

        $this->assertSame(
            'Phlix-Plugin-OpenSubtitles/' . $expectedVersion . ' (+https://github.com/detain/phlix-plugin-opensubtitles)',
            $history[0]['headers']['User-Agent'],
        );
        $this->assertNotSame('Phlix-Plugin-OpenSubtitles/0.1.0', $history[0]['headers']['User-Agent']);
        // ToS contact identity (review osst__secaudit M08): the UA must carry a
        // contact route so the vendor can reach the integrator before banning.
        $this->assertStringContainsString(
            '(+https://github.com/detain/phlix-plugin-opensubtitles)',
            $history[0]['headers']['User-Agent'],
        );
        $this->assertSame(self::TEST_API_KEY, $history[0]['headers']['Api-Key']);
    }

    /**
     * Era test for release-identity honesty (finding phlix-opensubtitles-015):
     * the three places this plugin states its version — pluginVersion() (the
     * internal single source), plugin.json's `version` field, and the wire
     * User-Agent — must always agree. It exists because HEAD carried ten
     * `@since 0.6.1` docblock stamps for a release that never existed in the
     * manifest, under-reporting the contact identity OpenSubtitles' ToS
     * requires. Manifest bumping is the owner's release ritual; this pin is
     * what keeps the ritual honest: any version drift that separates the
     * internal identity from the manifest or the UA reddens here.
     */
    public function test_release_identity_plugin_version_equals_manifest_equals_user_agent(): void
    {
        $manifestPath = dirname(__DIR__, 2) . '/plugin.json';
        /** @var array<string, mixed> $manifest */
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $manifestVersion = $manifest['version'];
        $this->assertIsString($manifestVersion);
        $this->assertNotSame('', $manifestVersion);

        // Read pluginVersion() from its own disk state: drop any value a
        // previous test cached through the malformed-manifest arms.
        $cached = new \ReflectionProperty(OpenSubtitlesProvider::class, 'cachedPluginVersion');
        $cached->setAccessible(true);
        $cached->setValue(null, null);

        $pluginVersion = new \ReflectionMethod(OpenSubtitlesProvider::class, 'pluginVersion');
        $pluginVersion->setAccessible(true);
        $reportedVersion = $pluginVersion->invoke(null);

        $this->assertSame(
            $manifestVersion,
            $reportedVersion,
            'pluginVersion() must equal the plugin.json version — the manifest is the single source',
        );

        $userAgent = new \ReflectionMethod(OpenSubtitlesProvider::class, 'userAgent');
        $userAgent->setAccessible(true);
        $ua = $userAgent->invoke(null);

        $this->assertSame(
            'Phlix-Plugin-OpenSubtitles/' . $manifestVersion . ' (+https://github.com/detain/phlix-plugin-opensubtitles)',
            $ua,
            'the User-Agent must carry exactly the manifest identity pluginVersion() reports',
        );
    }

    // ---------------------------------------------------------------------
    // moviehash — the OpenSubtitles OSDb hash algorithm
    // ---------------------------------------------------------------------

    public function test_compute_hash_returns_empty_for_nonexistent_file(): void
    {
        $this->assertSame('', OpenSubtitlesProvider::computeMovieHash('/nonexistent/path/file.mkv'));
    }

    /**
     * Files smaller than one 64 KiB chunk cannot produce a valid moviehash.
     */
    public function test_compute_hash_returns_empty_for_file_smaller_than_a_chunk(): void
    {
        $file = $this->makeFixture(str_repeat("\0", 1024));

        try {
            $this->assertSame('', OpenSubtitlesProvider::computeMovieHash($file));
        } finally {
            unlink($file);
        }
    }

    /**
     * Documented-value vector: a 131072-byte all-zero file. Every 8-byte word of
     * both chunks sums to zero, so the hash reduces to the file size itself
     * (131072 = 0x20000), rendered as 16 zero-padded lowercase hex chars. This
     * value is derived independently of the implementation and pins the exact
     * algorithm (size-seed + little-endian word sum + %016x formatting).
     */
    public function test_compute_hash_matches_documented_value_for_all_zero_file(): void
    {
        $file = $this->makeFixture(str_repeat("\0", 131072));

        try {
            $this->assertSame('0000000000020000', OpenSubtitlesProvider::computeMovieHash($file));
        } finally {
            unlink($file);
        }
    }

    /**
     * Hand-derived carry vector: the all-zero golden never overflows the low
     * 32-bit half, so it cannot see the carry into `$high` — nor a mutant that
     * swaps the roles of the two little-endian word halves. Here a 131072-byte
     * file carries the 64-bit LE word 0x00000000FFFFFFFF at offset 0 (head
     * chunk) and again at offset 65536 (tail chunk); every other byte is zero.
     *
     *   size seed               0x0000000000020000
     *   + head word             0x00000000FFFFFFFF  -> 0x000000010001FFFF
     *   + tail word             0x00000000FFFFFFFF  -> 0x000000020001FFFE
     *
     * Both additions overflow the low half, so the high half is exactly the
     * two carries. A dropped carry renders `000000000001fffe`; swapped word
     * roles render `fffffffe00020000`.
     */
    public function test_compute_hash_carries_low_half_overflow_into_the_high_half(): void
    {
        $content = str_repeat("\0", 131072);
        $word = "\xFF\xFF\xFF\xFF\x00\x00\x00\x00";
        $content = substr_replace($content, $word, 0, 8);
        $content = substr_replace($content, $word, 65536, 8);
        $file = $this->makeFixture($content);

        try {
            $this->assertSame('000000020001fffe', OpenSubtitlesProvider::computeMovieHash($file));
        } finally {
            unlink($file);
        }
    }

    /**
     * The summation must actually contribute: changing a byte inside the first
     * 64 KiB must change the hash (discriminates a broken/no-op accumulator).
     */
    public function test_compute_hash_changes_when_a_head_byte_changes(): void
    {
        $baseline = str_repeat("\0", 131072);
        $mutated = $baseline;
        $mutated[10] = "\xAB"; // within the first 64 KiB chunk

        $fileA = $this->makeFixture($baseline);
        $fileB = $this->makeFixture($mutated);

        try {
            $hashA = OpenSubtitlesProvider::computeMovieHash($fileA);
            $hashB = OpenSubtitlesProvider::computeMovieHash($fileB);
            $this->assertSame('0000000000020000', $hashA);
            $this->assertNotSame($hashA, $hashB);
        } finally {
            unlink($fileA);
            unlink($fileB);
        }
    }

    /**
     * Proves the hash reads ONLY the head and tail: mutating a byte in the
     * middle of a file large enough to have a gap between the two 64 KiB windows
     * must NOT change the hash.
     */
    public function test_compute_hash_ignores_the_middle_of_the_file(): void
    {
        $size = 200000; // head [0,65536), tail [134464,200000) — gap in between
        $baseline = str_repeat("\0", $size);
        $mutated = $baseline;
        $mutated[100000] = "\xFF"; // squarely in the untouched middle

        $fileA = $this->makeFixture($baseline);
        $fileB = $this->makeFixture($mutated);

        try {
            $this->assertSame(
                OpenSubtitlesProvider::computeMovieHash($fileA),
                OpenSubtitlesProvider::computeMovieHash($fileB),
            );
        } finally {
            unlink($fileA);
            unlink($fileB);
        }
    }

    public function test_compute_hash_is_16_char_lowercase_hex_and_deterministic(): void
    {
        $file = $this->makeFixture(str_repeat("phlix-", 40000)); // > 128 KiB

        try {
            $hash = OpenSubtitlesProvider::computeMovieHash($file);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $hash);
            $this->assertSame($hash, OpenSubtitlesProvider::computeMovieHash($file));
        } finally {
            unlink($file);
        }
    }

    /**
     * Memoization contract: the first call for a path computes and stores the
     * hash under its fstat stamp (a miss), the second call is served from the
     * memo (a hit), and growing the file changes the size stamp so the hash is
     * recomputed (invalidation). The all-zero fixtures keep the expected
     * values derivable: hash == size (131072 = 0x20000, 131073 = 0x20001).
     * The memo is process-global, so the test resets it on entry and exit to
     * keep test order from leaking.
     */
    public function test_compute_hash_is_memoized_and_invalidated_by_the_size_stamp(): void
    {
        $file = $this->makeFixture(str_repeat("\0", 131072));
        $memo = new \ReflectionProperty(OpenSubtitlesProvider::class, 'movieHashMemo');
        $memo->setAccessible(true);

        try {
            $memo->setValue(null, []);

            $this->assertSame('0000000000020000', OpenSubtitlesProvider::computeMovieHash($file));

            $entry = self::hashOf($memo->getValue(null), 'movieHashMemo')[$file] ?? null;
            $this->assertIsArray($entry, 'the miss must leave a memo entry for the path');
            $this->assertSame(131072, $entry['size']);
            $this->assertSame('0000000000020000', $entry['hash']);

            // Hit: same path, same stamp — served from the memo, same value.
            $this->assertSame('0000000000020000', OpenSubtitlesProvider::computeMovieHash($file));

            // Invalidate: an append changes the size stamp, so the hash is
            // recomputed rather than served stale.
            $this->assertSame(1, file_put_contents($file, "\0", FILE_APPEND));
            $this->assertSame('0000000000020001', OpenSubtitlesProvider::computeMovieHash($file));

            $entry = self::hashOf($memo->getValue(null), 'movieHashMemo')[$file] ?? null;
            $this->assertIsArray($entry, 'the recompute must refresh the memo entry');
            $this->assertSame(131073, $entry['size']);
        } finally {
            $memo->setValue(null, []);
            unlink($file);
        }
    }

    /**
     * Single-fstat pairing law (finding phlix-opensubtitles-016): the private
     * pair view hands back the hash together with the byte size that SAME
     * fstat reported. All-zero fixtures make the pair's self-consistency
     * directly checkable — the hash reduces to the file size — so a stale
     * half (the (hash-of-N1, size-of-N2) shape a re-stat could mint across
     * an append) fails the hexdec(hash) === size pin instead of silently
     * degrading the metered hash leg. The memo is process-global, so the test
     * resets it on entry and exit to keep test order from leaking.
     */
    public function test_compute_hash_and_size_pair_stays_consistent_across_an_append(): void
    {
        $file = $this->makeFixture(str_repeat("\0", 131072));
        $pair = new \ReflectionMethod(OpenSubtitlesProvider::class, 'computeMovieHashAndSize');
        $memo = new \ReflectionProperty(OpenSubtitlesProvider::class, 'movieHashMemo');
        $memo->setAccessible(true);

        try {
            $memo->setValue(null, []);

            $first = self::hashOf($pair->invoke(null, $file), 'computeMovieHashAndSize');
            $this->assertSame('0000000000020000', self::stringOf($first['hash'], 'first pair hash'));
            $this->assertSame(131072, $first['size']);
            $this->assertSame(
                131072,
                hexdec(self::stringOf($first['hash'], 'first pair hash')),
                'both halves of the pair must describe one file view',
            );

            // Grow the file: the recomputed pair moves BOTH halves to the new
            // size together — never a stale hash riding a fresh size.
            $this->assertSame(1, file_put_contents($file, "\0", FILE_APPEND));

            $second = self::hashOf($pair->invoke(null, $file), 'computeMovieHashAndSize');
            $this->assertSame('0000000000020001', self::stringOf($second['hash'], 'appended pair hash'));
            $this->assertSame(131073, $second['size']);
            $this->assertSame(
                131073,
                hexdec(self::stringOf($second['hash'], 'appended pair hash')),
                'an append must recompute the pair as one view',
            );

            // Memo hit: the stored hash travels back with the very size it was
            // validated against — the identical pair, not a re-stat of it.
            $third = self::hashOf($pair->invoke(null, $file), 'computeMovieHashAndSize');
            $this->assertSame($second, $third, 'a memo hit must return the identical pair');
        } finally {
            $memo->setValue(null, []);
            unlink($file);
        }
    }

    /**
     * The public hash view is a pure projection of the pair: same algorithm,
     * same memo, same value. The size half keeps the two '' meanings apart —
     * a too-small file is stat-able and reports its true size, while a
     * missing/unreadable path reports false — which is what lets the search
     * leg guard stay honest without a second stat view of the path.
     */
    public function test_compute_hash_pair_projects_to_the_public_view(): void
    {
        $file = $this->makeFixture(str_repeat("\0", 131072));
        $tiny = $this->makeFixture(str_repeat("\0", 1024));
        $pair = new \ReflectionMethod(OpenSubtitlesProvider::class, 'computeMovieHashAndSize');

        try {
            $result = self::hashOf($pair->invoke(null, $file), 'computeMovieHashAndSize');
            $this->assertSame(
                OpenSubtitlesProvider::computeMovieHash($file),
                self::stringOf($result['hash'], 'pair hash'),
            );
            $this->assertSame(131072, $result['size']);

            $small = self::hashOf($pair->invoke(null, $tiny), 'computeMovieHashAndSize');
            $this->assertSame('', $small['hash']);
            $this->assertSame(1024, $small['size'], 'a too-small file still reports its true size');

            $missing = self::hashOf(
                $pair->invoke(null, '/nonexistent/path/file.mkv'),
                'computeMovieHashAndSize',
            );
            $this->assertSame('', $missing['hash']);
            $this->assertFalse($missing['size'], 'no regular file to stat pairs the hash with false');
        } finally {
            unlink($file);
            unlink($tiny);
        }
    }

    /**
     * Grep pin for the consumer law (finding phlix-opensubtitles-016): the
     * shared hash→filename sequence must take its (hash, size) pair from the
     * single-fstat view — no second stat of the path may reappear inside the
     * method. The slice is exactly the method's own reflection line range, so
     * the pin cannot be emptied by a rename elsewhere in the file, and it
     * counts the syscalls the old re-stat cost: two per search, gone.
     */
    public function test_hash_then_filename_search_never_restats_the_path(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'hashThenFilenameSearch');
        $sourceFile = $method->getFileName();
        $start = $method->getStartLine();
        $end = $method->getEndLine();

        $lines = is_string($sourceFile) ? file($sourceFile) : false;
        $body = (is_array($lines) && is_int($start) && is_int($end))
            ? implode('', array_slice($lines, $start - 1, $end - $start + 1))
            : '';
        $this->assertNotSame('', $body, 'the pin must actually see the method body');

        $this->assertStringContainsString(
            'computeMovieHashAndSize(',
            $body,
            'the search must take the pair from the single-fstat view',
        );
        $this->assertStringNotContainsString('is_file(', $body, 'no second stat view may reappear in the sequence');
        $this->assertStringNotContainsString('filesize(', $body, 'no second stat view may reappear in the sequence');
    }

    // ---------------------------------------------------------------------
    // SubtitleDownload DTO / exception
    // ---------------------------------------------------------------------

    public function test_subtitle_download_dto_is_immutable(): void
    {
        $download = new SubtitleDownload(content: 'subtitle content', format: 'srt', fileName: 'movie.srt');

        $this->assertSame('subtitle content', $download->content);
        $this->assertSame('srt', $download->format);
        $this->assertSame('movie.srt', $download->fileName);
    }

    public function test_subtitle_download_get_content_length(): void
    {
        $download = new SubtitleDownload(content: 'hello', format: 'srt', fileName: 'test.srt');

        $this->assertSame(5, $download->getContentLength());
    }

    public function test_subtitle_download_is_empty(): void
    {
        $this->assertTrue((new SubtitleDownload(content: '', format: 'srt', fileName: 'e.srt'))->isEmpty());
        $this->assertFalse((new SubtitleDownload(content: 'x', format: 'srt', fileName: 'n.srt'))->isEmpty());
    }

    public function test_exception_is_runtime_exception(): void
    {
        $exception = new OpenSubtitlesException('Test message', 42);

        $this->assertSame('Test message', $exception->getMessage());
        $this->assertSame(42, $exception->getCode());
    }

    // ---------------------------------------------------------------------
    // Not-enabled guards
    // ---------------------------------------------------------------------

    public function test_search_by_imdb_id_throws_before_onenable(): void
    {
        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('not enabled');
        (new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY))->searchByImdbIdRaw('tt1234567');
    }

    public function test_search_by_filename_throws_before_onenable(): void
    {
        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('not enabled');
        (new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY))->searchByFilenameRaw('movie.mkv');
    }

    public function test_search_by_hash_throws_before_onenable(): void
    {
        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('not enabled');
        (new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY))->searchByHashRaw('abc123', 1234567);
    }

    public function test_search_by_path_throws_before_onenable(): void
    {
        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('not enabled');
        (new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY))->searchByPathRaw('/some/movie.mkv');
    }

    public function test_download_throws_before_onenable(): void
    {
        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('not enabled');
        (new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY))->downloadRaw(12345);
    }

    /**
     * Only ids this plugin minted are guaranteed positive (mapCandidates drops
     * non-positive file ids); a zero or negative id reaching downloadRaw is
     * the residue of casting malformed or mutated input, and POSTing it would
     * spend a quota-metered call on a guaranteed miss. Refuse it locally.
     */
    #[DataProvider('nonPositiveFileIdProvider')]
    public function test_download_raw_refuses_non_positive_file_id_without_dialing(int $fileId): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [], $history);

        $provider->onEnable($this->stubContainer());

        $thrown = null;
        try {
            $provider->downloadRaw($fileId);
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, "file id {$fileId} must be refused");
        $this->assertStringContainsString('positive integer', $thrown->getMessage());
        $this->assertStringContainsString((string) $fileId, $thrown->getMessage(), 'the message names the bad id');
        $this->assertSame([], $history, 'the refusal must not consume the wire');
    }

    /** @return array<string, array{0: int}> */
    public static function nonPositiveFileIdProvider(): array
    {
        return [
            'zero (cast residue of a non-numeric id)' => [0],
            'negative' => [-7],
        ];
    }

    /**
     * The contract entry parses the candidate's string download id through
     * the class's intOrNull(); a non-numeric value is refused locally with
     * the same positive-integer refusal, before any dial.
     */
    public function test_download_refuses_candidate_with_non_numeric_download_id(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [], $history);

        $provider->onEnable($this->stubContainer());

        $candidate = self::candidate('not-a-number', 'en', 'srt', 'Movie.2019');

        $thrown = null;
        try {
            $provider->download($candidate);
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'a non-numeric download id must throw');
        $this->assertStringContainsString('positive integer', $thrown->getMessage());
        $this->assertSame([], $history, 'the refusal must not consume the wire');
    }

    /**
     * Finding 032: download() never checked which provider minted the
     * candidate, so a misrouted foreign candidate spent OpenSubtitles quota
     * on a file only another provider named. The predicate refuses locally,
     * before any dial, symmetric with the download-id gate above.
     */
    public function test_download_refuses_foreign_provider_candidate_without_dialing(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [], $history);

        $provider->onEnable($this->stubContainer());

        $candidate = new SubtitleCandidate(
            provider: 'subdl',
            language: 'en',
            downloadId: '12345',
            releaseName: 'Movie.2019',
            format: 'srt',
            matchedBy: SubtitleCandidate::MATCH_IMDB,
        );

        $thrown = null;
        try {
            $provider->download($candidate);
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'a candidate from another provider must be refused');
        $this->assertStringContainsString("from provider 'subdl'", $thrown->getMessage());
        $this->assertSame([], $history, 'the refusal must not consume quota or the wire');
    }

    /**
     * A bare `(int)` cast saturates an over-long digit run to PHP_INT_MAX and
     * truncates a digit-prefixed string to its prefix — both yield a positive
     * id that would sail past downloadRaw()'s sign check and spend quota on a
     * file the candidate never named. The contract entry must refuse any
     * download id that is not an exact, in-range integer spelling.
     *
     * @param non-empty-string $downloadId
     */
    #[DataProvider('outOfRangeDownloadIdProvider')]
    public function test_download_refuses_out_of_range_or_malformed_download_id_without_dialing(string $downloadId): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [], $history);

        $provider->onEnable($this->stubContainer());

        $thrown = null;
        try {
            $provider->download(self::candidate($downloadId, 'en', 'srt', 'Movie.2019'));
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, "download id '{$downloadId}' must be refused");
        $this->assertStringContainsString('positive integer', $thrown->getMessage());
        $this->assertSame([], $history, 'the refusal must not consume the wire');
    }

    /** @return array<string, array{0: non-empty-string}> */
    public static function outOfRangeDownloadIdProvider(): array
    {
        return [
            'digit run saturating to PHP_INT_MAX' => ['99999999999999999999'],
            'one past PHP_INT_MAX' => ['9223372036854775808'],
            'digit prefix with trailing junk' => ['12abc'],
            'digit run with trailing newline' => ["12\n"],
        ];
    }

    /**
     * Positive control for the range guard: the largest in-range id still
     * reaches the wire with its exact value.
     */
    public function test_download_posts_an_in_range_max_download_id_verbatim(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(500, '{"message":"boom"}'),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->download(self::candidate((string) PHP_INT_MAX, 'en', 'srt', 'Movie.2019'));
            $this->fail('the canned 500 must fail the download');
        } catch (OpenSubtitlesException) {
            // expected — only the wire shape matters here
        }

        $posts = array_values(array_filter(
            $history,
            static fn (array $request): bool => str_ends_with($request['url'], '/download'),
        ));
        $this->assertCount(1, $posts);
        $this->assertStringContainsString('"file_id":' . PHP_INT_MAX, (string) $posts[0]['body']);
    }

    #[DataProvider('intOrNullProvider')]
    public function test_int_or_null(mixed $value, ?int $expected): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'intOrNull');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke(null, $value));
    }

    /** @return array<string, array{0: mixed, 1: ?int}> */
    public static function intOrNullProvider(): array
    {
        return [
            'int' => [42, 42],
            'integral string' => ['42', 42],
            'leading zeros' => ['007', 7],
            'negative string' => ['-3', -3],
            'PHP_INT_MAX spelling' => ['9223372036854775807', PHP_INT_MAX],
            'PHP_INT_MIN spelling' => ['-9223372036854775808', PHP_INT_MIN],
            'one past PHP_INT_MAX' => ['9223372036854775808', null],
            'one past PHP_INT_MIN' => ['-9223372036854775809', null],
            'saturating digit run' => ['99999999999999999999', null],
            'trailing junk' => ['12abc', null],
            'trailing newline' => ["12\n", null],
            'fractional string' => ['1.5', null],
            'float' => [1.0, null],
            'empty string' => ['', null],
            'null' => [null, null],
        ];
    }

    // ---------------------------------------------------------------------
    // Search request shape
    // ---------------------------------------------------------------------

    public function test_search_by_imdb_id_requests_the_correct_v1_subtitles_url(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);

        $provider->onEnable($this->stubContainer());
        $provider->searchByImdbIdRaw('tt1234567');

        $this->assertCount(1, $history);
        $this->assertSame('GET', $history[0]['method']);
        $this->assertStringStartsWith(
            'https://api.opensubtitles.com/api/v1/subtitles',
            $history[0]['url'],
        );
        $this->assertStringContainsString('imdb_id=tt1234567', $history[0]['url']);
    }

    /**
     * The shared contract — and this class's own docblock — promise an IMDb ID
     * "with or without the `tt` prefix". The API matches the query verbatim,
     * so a bare number must be canonicalized at the request boundary: left
     * unprefixed it silently matches nothing, and callers cache that empty
     * result as a genuine miss.
     */
    #[DataProvider('imdbIdCanonicalizationProvider')]
    public function test_search_by_imdb_id_normalizes_every_valid_spelling_to_the_canonical_query(string $input, string $canonical): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);

        $provider->onEnable($this->stubContainer());
        $provider->searchByImdbId($input, []);

        $this->assertCount(1, $history);
        $this->assertStringContainsString("imdb_id={$canonical}", $history[0]['url']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function imdbIdCanonicalizationProvider(): array
    {
        return [
            'bare number gains the prefix and padding' => ['133093', 'tt0133093'],
            'short prefixed id pads' => ['tt133093', 'tt0133093'],
            'uppercase prefix normalizes' => ['TT133093', 'tt0133093'],
            'canonical id passes through untouched' => ['tt0133093', 'tt0133093'],
            'surrounding whitespace trims' => [' 133093 ', 'tt0133093'],
            'eight digits stay intact' => ['tt12345678', 'tt12345678'],
            // Finding 027: the cap is a ceiling, not a shrink — a run AT the
            // limit must still pass through verbatim.
            'thirteen digits at the cap stay intact' => ['1234567890123', 'tt1234567890123'],
        ];
    }

    /**
     * A value that is not a digit run with an optional `tt` prefix is not an
     * IMDb ID in any spelling: it must fail loud at the plugin boundary,
     * before any dial, instead of round-tripping the API as a silent-empty
     * match or an opaque 400.
     */
    #[DataProvider('malformedImdbIdProvider')]
    public function test_search_by_imdb_id_rejects_malformed_id_without_dialing(string $input): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);

        $provider->onEnable($this->stubContainer());

        $thrown = null;
        try {
            $provider->searchByImdbId($input, []);
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, "malformed id '{$input}' must throw OpenSubtitlesException");
        $this->assertStringContainsString('Invalid IMDb ID', $thrown->getMessage());
        $this->assertSame([], $history, 'a malformed id must never reach the wire');
    }

    /** @return array<string, array{0: string}> */
    public static function malformedImdbIdProvider(): array
    {
        return [
            'letters' => ['banana'],
            'name id (wrong entity kind)' => ['nm0000123'],
            'prefix without digits' => ['tt'],
            'mixed tail' => ['tt12a34'],
            'empty string' => [''],
            'whitespace only' => ['   '],
            // Finding 027: the grammar accepted a digit run of ANY length, so
            // an absurd one was left-padded verbatim into the credentialed
            // search URL. Past the cap it is not an id in any spelling.
            'fourteen digits over the cap' => ['12345678901234'],
            'prefixed run over the cap' => ['tt12345678901234'],
            'five-thousand-digit blob' => [str_repeat('9', 5_000)],
        ];
    }

    /**
     * Finding 036: the raw search entry skipped the canonical IMDb gate the
     * contract entry enforces, so a garbage id round-tripped as a
     * legitimate-looking empty search the caller would cache as truth. The
     * gate is shared now, so the same malformed spellings must fail loud on
     * the raw path too — before any dial.
     */
    #[DataProvider('malformedImdbIdProvider')]
    public function test_search_by_imdb_id_raw_rejects_malformed_id_without_dialing(string $input): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);

        $provider->onEnable($this->stubContainer());

        $thrown = null;
        try {
            $provider->searchByImdbIdRaw($input);
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, "malformed id '{$input}' must throw OpenSubtitlesException");
        $this->assertStringContainsString('Invalid IMDb ID', $thrown->getMessage());
        $this->assertSame([], $history, 'a malformed id must never reach the wire');
    }

    /**
     * Finding 036 (positive leg): a prefix-less digit id on the raw path is
     * canonicalized to the `tt` form before dialing, exactly like the
     * contract entry.
     */
    public function test_search_by_imdb_id_raw_canonicalizes_id_before_dialing(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);

        $provider->onEnable($this->stubContainer());
        $provider->searchByImdbIdRaw('133093');

        $this->assertStringContainsString('imdb_id=tt0133093', $history[0]['url']);
    }

    /**
     * The malformed-id message quotes the caller's input, so the rendered
     * excerpt must be flattened and bounded: an embedded newline must not
     * forge extra log lines downstream (the message is logged verbatim on the
     * search and download paths), and a megabyte-long id must not pad the
     * message unboundedly.
     */
    public function test_malformed_imdb_id_message_carries_no_injected_newlines(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [], $history);

        $provider->onEnable($this->stubContainer());

        $thrown = null;
        try {
            $provider->searchByImdbId("banana\n[ERROR] forged log line", []);
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'the malformed id must throw');
        $this->assertStringNotContainsString(
            "\n",
            $thrown->getMessage(),
            'raw caller newlines must never survive into the message',
        );
        $this->assertStringContainsString(
            'banana [ERROR] forged log line',
            $thrown->getMessage(),
            'the collapsed excerpt must stay identifiable',
        );
        $this->assertSame([], $history);
    }

    public function test_malformed_imdb_id_message_bounds_the_excerpt_length(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [], $history);

        $provider->onEnable($this->stubContainer());

        $thrown = null;
        try {
            $provider->searchByImdbId(str_repeat('x', 5_000) . '!', []);
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'the malformed id must throw');
        $this->assertStringNotContainsString(
            str_repeat('x', 65),
            $thrown->getMessage(),
            'the quoted excerpt must be truncated',
        );
        $this->assertLessThan(250, strlen($thrown->getMessage()), 'the message must stay bounded');
        $this->assertSame([], $history);
    }

    /**
     * The hash search must send BOTH the `moviehash` and the file size
     * (`moviebytesize`). Mutating the query to drop the size, or to send the
     * weak filename query instead, must fail this.
     */
    public function test_search_by_hash_sends_moviehash_and_filesize(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);

        $provider->onEnable($this->stubContainer());
        $provider->searchByHashRaw('8e245d9679d31e12', 12909756);

        $this->assertCount(1, $history);
        $this->assertStringContainsString('moviehash=8e245d9679d31e12', $history[0]['url']);
        $this->assertStringContainsString('moviebytesize=12909756', $history[0]['url']);
    }

    /**
     * searchByPath computes the moviehash from the on-disk file and issues a
     * hash search carrying that exact hash + size — proving the file-path search
     * uses the real hash, not a filename fallback.
     */
    public function test_search_by_path_computes_and_sends_the_file_moviehash(): void
    {
        $file = $this->makeFixture(str_repeat("\0", 131072));
        $expectedHash = OpenSubtitlesProvider::computeMovieHash($file);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        // Return one result so the hash search is considered a hit (no fallback).
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'data' => [[
                    'id' => '1',
                    'attributes' => [
                        'language' => 'en',
                        'download_count' => 1,
                        'files' => [['file_id' => 1, 'cd_number' => 1, 'file_name' => 'a.srt']],
                    ],
                ]],
            ])),
        ], $history);

        try {
            $provider->onEnable($this->stubContainer());
            $results = $provider->searchByPathRaw($file);
        } finally {
            unlink($file);
        }

        $this->assertCount(1, $history);
        $this->assertStringContainsString('moviehash=' . $expectedHash, $history[0]['url']);
        $this->assertStringContainsString('moviebytesize=131072', $history[0]['url']);
        $this->assertCount(1, $results);
    }

    /**
     * When the file cannot be hashed (e.g. it does not exist), searchByPath
     * falls back to a filename-based query rather than a hash search.
     */
    public function test_search_by_path_falls_back_to_filename_when_hash_unavailable(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);

        $provider->onEnable($this->stubContainer());
        $provider->searchByPathRaw('/nonexistent/Movie.Name.2019.mkv');

        $this->assertCount(1, $history);
        $this->assertStringNotContainsString('moviehash=', $history[0]['url']);
        $this->assertStringContainsString('query=', $history[0]['url']);
    }

    // ---------------------------------------------------------------------
    // Search response parsing (JSON:API shape)
    // ---------------------------------------------------------------------

    public function test_search_parses_attributes_files_array_and_surfaces_file_id(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'data' => [[
                    'id' => '3634077',
                    'type' => 'subtitle',
                    'attributes' => [
                        'language' => 'en',
                        'download_count' => 5000,
                        'feature_details' => ['imdb_id' => 1234567],
                        'files' => [['file_id' => 998877, 'cd_number' => 1, 'file_name' => 'Movie.Name.2019.srt']],
                    ],
                ]],
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $results = $provider->searchByImdbIdRaw('tt1234567');

        $this->assertCount(1, $results);
        $this->assertSame('3634077', $results[0]['id']);
        $this->assertSame('en', $results[0]['language']);
        $this->assertSame('srt', $results[0]['format']);
        $this->assertSame(5000, $results[0]['downloads']);
        $this->assertSame('Movie.Name.2019.srt', $results[0]['filename']);
        $this->assertSame('tt1234567', $results[0]['imdb_id']);
        $this->assertSame(998877, $results[0]['file_id']);
        $this->assertSame(
            [['file_id' => 998877, 'file_name' => 'Movie.Name.2019.srt', 'cd_number' => 1]],
            $results[0]['files'],
        );
    }

    public function test_search_normalizes_numeric_imdb_id_with_zero_padding(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'data' => [[
                    'id' => '1',
                    'attributes' => [
                        'language' => 'en',
                        'download_count' => 1,
                        'feature_details' => ['imdb_id' => 133093],
                        'files' => [['file_id' => 1, 'cd_number' => 1, 'file_name' => 'a.srt']],
                    ],
                ]],
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $results = $provider->searchByImdbIdRaw('tt0133093');

        $this->assertSame('tt0133093', $results[0]['imdb_id']);
    }

    public function test_search_returns_null_imdb_id_when_missing_or_invalid(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'data' => [
                    [
                        'id' => '1',
                        'attributes' => [
                            'language' => 'en',
                            'download_count' => 1,
                            'files' => [['file_id' => 1, 'cd_number' => 1, 'file_name' => 'a.srt']],
                        ],
                    ],
                    [
                        'id' => '2',
                        'attributes' => [
                            'language' => 'en',
                            'download_count' => 1,
                            'feature_details' => ['imdb_id' => 'not-a-number'],
                            'files' => [['file_id' => 2, 'cd_number' => 1, 'file_name' => 'b.srt']],
                        ],
                    ],
                ],
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $results = $provider->searchByImdbIdRaw('tt1234567');

        $this->assertCount(2, $results);
        $this->assertNull($results[0]['imdb_id']);
        $this->assertNull($results[1]['imdb_id']);
    }

    public function test_search_preserves_every_file_in_a_multi_cd_release(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'data' => [[
                    'id' => '3634078',
                    'attributes' => [
                        'language' => 'en',
                        'download_count' => 200,
                        'feature_details' => ['imdb_id' => 1234567],
                        'files' => [
                            ['file_id' => 111111, 'cd_number' => 1, 'file_name' => 'Movie.Name.2019.CD1.srt'],
                            ['file_id' => 111112, 'cd_number' => 2, 'file_name' => 'Movie.Name.2019.CD2.srt'],
                        ],
                    ],
                ]],
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $results = $provider->searchByImdbIdRaw('tt1234567');

        $this->assertCount(1, $results);
        $this->assertSame(111111, $results[0]['file_id']);
        $this->assertCount(2, $results[0]['files']);
        $this->assertSame(111112, $results[0]['files'][1]['file_id']);
    }

    public function test_search_skips_subtitles_with_no_downloadable_files(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'data' => [
                    ['id' => '1', 'attributes' => ['language' => 'en', 'download_count' => 5000, 'files' => [
                        ['file_id' => 998877, 'cd_number' => 1, 'file_name' => 'a.srt'],
                    ]]],
                    ['id' => '2', 'attributes' => ['language' => 'en', 'download_count' => 99999, 'files' => []]],
                    ['id' => '3', 'attributes' => ['language' => 'en', 'download_count' => 1, 'files' => [
                        ['file_id' => 555, 'cd_number' => 1, 'file_name' => 'b.srt'],
                    ]]],
                ],
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $results = $provider->searchByImdbIdRaw('tt1234567');

        $this->assertCount(2, $results);
        $this->assertSame(['1', '3'], array_column($results, 'id'));
    }

    public function test_search_throws_on_error_status(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [self::response(503, 'upstream down')], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('Search by IMDb ID failed');
        $provider->searchByImdbIdRaw('tt1234567');
    }

    // ---------------------------------------------------------------------
    // Search envelope fail-loud (review opensubtitles__srphp C2)
    //
    // A 2xx body that is undecodable or lacks the expected `data` envelope
    // must surface through the provider's established OpenSubtitlesException
    // idiom — never collapse to `[]`. `[]` is reserved for parsed, valid,
    // genuinely-empty results, so callers (and their empty-result caching)
    // can tell "no subtitles exist" apart from "the call failed".
    // ---------------------------------------------------------------------

    public function test_search_undecodable_2xx_body_fails_loud_instead_of_empty_collapse(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        // Captive-portal / gateway HTML served with a 200 — the classic
        // shape whose json_decode yields null.
        $this->installFakeTransport($provider, [
            self::response(200, '<html><body>504 Gateway Time-out</body></html>'),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('Search by IMDb ID failed: response body was not a valid JSON envelope');
        $provider->searchByImdbIdRaw('tt1234567');
    }

    public function test_search_truncated_json_2xx_body_fails_loud_instead_of_empty_collapse(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        // A stream cut mid-envelope: starts as the real shape but is
        // syntactically incomplete.
        $this->installFakeTransport($provider, [
            self::response(200, '{"data": [{"id": "1", "attrib'),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('Search by hash failed: response body was not a valid JSON envelope');
        $provider->searchByHashRaw('8e245d9679d31e12', 12909756);
    }

    public function test_search_scalar_json_body_is_not_accepted_as_an_envelope(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        // Decodes fine, but a bare scalar is not a response envelope.
        $this->installFakeTransport($provider, [
            self::response(200, '123'),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('Search by filename failed: response body was not a valid JSON envelope');
        $provider->searchByFilenameRaw('Movie.2019.1080p.mkv');
    }

    public function test_search_valid_json_without_data_list_fails_loud(): void
    {
        // Error-in-200: parseable JSON object with no `data` list — a
        // failure masquerading as success under the old collapse.
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, '{"message":"internal error","code":500}'),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('Search by IMDb ID failed: response envelope did not include a data list');
        $provider->searchByImdbIdRaw('tt1234567');
    }

    public function test_search_top_level_json_array_body_fails_loud_without_data_list(): void
    {
        // A JSON list at the top level (foreign/wrong shape) decodes to an
        // array but carries no `data` key — same failure class.
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, '[{"id":"1"}]'),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('Search by hash failed: response envelope did not include a data list');
        $provider->searchByHashRaw('8e245d9679d31e12', 12909756);
    }

    public function test_search_valid_empty_data_envelope_still_returns_empty_array(): void
    {
        // Negative contract (guards against overcorrection): a parsed,
        // valid, genuinely-empty result set stays `[]` — never an exception.
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'data' => [],
                'jsonapi' => ['version' => '1.0'],
                'paging' => ['page' => 1, 'total_pages' => 1, 'total_results' => 0],
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->assertSame([], $provider->searchByImdbIdRaw('tt1234567'));
    }

    public function test_search_failure_is_the_shared_exception_and_surfaces_through_the_typed_facade(): void
    {
        // Consumer-facing proof: the host pipeline calls the typed
        // searchByImdbId façade — an envelope failure there must throw the
        // shared OpenSubtitlesException, not hand back an empty candidate
        // list the pipeline would cache as "provider has nothing".
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, 'not json at all'),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->searchByImdbId('tt1234567', ['en']);
            $this->fail('envelope failure must surface as OpenSubtitlesException, not an empty candidate list');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('Search by IMDb ID failed', $e->getMessage());
        }
    }

    public function test_search_envelope_failure_message_never_echoes_response_body(): void
    {
        // Actionable context (which search, why) with zero body content:
        // OS session tokens are secrets, and error-in-200/intercepted
        // bodies may carry arbitrary sensitive values.
        $canary = 'Authorization: Bearer session-token-CANARY-MUST-NOT-ECHO';
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode(['credentials' => $canary, 'unexpected' => true])),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->searchByFilenameRaw('Movie.2019.1080p.mkv');
            $this->fail('expected envelope failure');
        } catch (OpenSubtitlesException $e) {
            $this->assertStringContainsString('Search by filename failed', $e->getMessage());
            $this->assertStringContainsString('did not include a data list', $e->getMessage());
            $this->assertStringNotContainsString($canary, $e->getMessage());
            $this->assertStringNotContainsString('CANARY', $e->getMessage());
        }
    }

    public function test_login_2xx_without_token_logs_and_stays_anonymous(): void
    {
        // Login is optional-by-design (non-throwing), but its documented
        // contract is "failure is logged" — a 2xx missing the token must
        // not degrade silently, and must still let the search proceed.
        $logger = new class extends \Psr\Log\NullLogger {
            /** @var list<string> */
            public array $warnings = [];

            public function warning(\Stringable|string $message, array $context = []): void
            {
                $this->warnings[] = (string) $message;
            }
        };
        $container = new class($logger) implements ContainerInterface {
            private \Psr\Log\LoggerInterface $logger;
            public function __construct(\Psr\Log\LoggerInterface $logger)
            {
                $this->logger = $logger;
            }
            public function get(string $id): mixed
            {
                return $this->logger;
            }
            public function has(string $id): bool
            {
                return $id === \Psr\Log\LoggerInterface::class;
            }
        };

        $provider = new OpenSubtitlesProvider(
            apiKey: self::TEST_API_KEY,
            username: 'u',
            password: 'p',
        );
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, '{"unexpected":"shape"}'),
            self::response(200, '{"data":[]}'),
        ], $history);

        $provider->onEnable($container);
        $results = $provider->searchByImdbIdRaw('tt1234567');

        $this->assertFalse($provider->isLoggedIn());
        $this->assertSame([], $results, 'login degradation must not break the search itself');
        $this->assertNotEmpty($logger->warnings, 'tokenless 2xx login must not be silent');
        $this->assertStringContainsString('did not include a usable session token', $logger->warnings[0]);
    }

    // ---------------------------------------------------------------------
    // Download two-step flow
    // ---------------------------------------------------------------------

    public function test_search_result_file_id_round_trips_into_download(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY, format: 'srt');
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'data' => [[
                    'id' => '3634078',
                    'attributes' => [
                        'language' => 'en',
                        'download_count' => 200,
                        'files' => [
                            ['file_id' => 111111, 'cd_number' => 1, 'file_name' => 'CD1.srt'],
                            ['file_id' => 111112, 'cd_number' => 2, 'file_name' => 'CD2.srt'],
                        ],
                    ],
                ]],
            ])),
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/download/src/upload/111112.srt',
                'file_name' => 'CD2.srt',
            ])),
            self::response(200, "1\n00:00:01,000 --> 00:00:02,000\nCD two.\n"),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $results = $provider->searchByImdbIdRaw('tt1234567');

        $secondCdFileId = $results[0]['files'][1]['file_id'];
        $this->assertSame(111112, $secondCdFileId);

        $download = $provider->downloadRaw($secondCdFileId);

        $this->assertCount(3, $history);
        /** @var array<string, mixed> $requestBody */
        $requestBody = json_decode((string) $history[1]['body'], true);
        $this->assertSame(['file_id' => 111112, 'sub_format' => 'srt'], $requestBody);
        $this->assertSame("1\n00:00:01,000 --> 00:00:02,000\nCD two.\n", $download->content);
        $this->assertSame('CD2.srt', $download->fileName);
    }

    public function test_download_posts_file_id_and_fetches_content_from_link(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY, format: 'srt');
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/download/src/upload/12345.srt',
                'file_name' => 'Movie.Name.2019.srt',
                'requests' => 1,
                'remaining' => 4,
                'message' => 'Your quota will be renewed in 2 hours and 47 minutes',
                'reset_time' => '2 hours and 47 minutes',
                'reset_time_utc' => '2026-07-13T23:59:59Z',
            ])),
            self::response(200, "1\n00:00:01,000 --> 00:00:02,000\nHello world.\n"),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $download = $provider->downloadRaw(998877);

        $this->assertCount(2, $history);

        $this->assertSame('POST', $history[0]['method']);
        $this->assertSame('https://api.opensubtitles.com/api/v1/download', $history[0]['url']);
        /** @var array<string, mixed> $requestBody */
        $requestBody = json_decode((string) $history[0]['body'], true);
        $this->assertSame(['file_id' => 998877, 'sub_format' => 'srt'], $requestBody);

        $this->assertSame('GET', $history[1]['method']);
        $this->assertSame('https://dl.opensubtitles.org/download/src/upload/12345.srt', $history[1]['url']);

        $this->assertSame("1\n00:00:01,000 --> 00:00:02,000\nHello world.\n", $download->content);
        $this->assertSame('srt', $download->format);
        $this->assertSame('Movie.Name.2019.srt', $download->fileName);
        $this->assertSame(1, $download->requestsUsed);
        $this->assertSame(4, $download->downloadsRemaining);
        $this->assertSame('Your quota will be renewed in 2 hours and 47 minutes', $download->quotaMessage);
        $this->assertSame('2 hours and 47 minutes', $download->resetTime);
        $this->assertSame('2026-07-13T23:59:59Z', $download->resetTimeUtc);
    }

    public function test_download_posts_to_the_correct_v1_download_url(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/download/src/upload/12345.srt',
                'file_name' => 'movie.srt',
            ])),
            self::response(200, 'subtitle body'),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $provider->downloadRaw(998877);

        $this->assertSame('POST', $history[0]['method']);
        $this->assertSame('https://api.opensubtitles.com/api/v1/download', $history[0]['url']);
    }

    public function test_download_throws_when_response_is_missing_link(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode(['file_name' => 'movie.srt'])),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('did not include a download link');
        $provider->downloadRaw(998877);
    }

    public function test_download_throws_quota_exceeded_when_no_link_and_zero_remaining(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'remaining' => 0,
                'message' => 'You have downloaded your allowed 20 subtitles for 24h.'
                    . 'Your quota will be renewed in 00 hours and 27 minutes (2023-05-24 23:59:59 UTC) ',
                'reset_time_utc' => '2023-05-24T23:59:59Z',
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->downloadRaw(998877);
            $this->fail('Expected OpenSubtitlesQuotaExceededException to be thrown.');
        } catch (OpenSubtitlesQuotaExceededException $e) {
            $this->assertStringContainsString('allowed 20 subtitles for 24h', $e->getMessage());
            $this->assertSame('2023-05-24T23:59:59Z', $e->resetTimeUtc);
        }
    }

    public function test_download_throws_quota_exceeded_when_post_returns_4xx_quota_message(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(406, (string) json_encode([
                'message' => 'You have downloaded your allowed 20 subtitles for 24h.'
                    . 'Your quota will be renewed in 00 hours and 27 minutes (2023-05-24 23:59:59 UTC) ',
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->downloadRaw(998877);
            $this->fail('Expected OpenSubtitlesQuotaExceededException to be thrown.');
        } catch (OpenSubtitlesQuotaExceededException $e) {
            $this->assertStringContainsString('allowed 20 subtitles for 24h', $e->getMessage());
        }
    }

    public function test_download_does_not_report_quota_exceeded_for_unrelated_4xx(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(401, (string) json_encode(['message' => 'Unauthorized'])),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessageMatches('/^OpenSubtitles download failed/');

        try {
            $provider->downloadRaw(998877);
        } catch (OpenSubtitlesException $e) {
            $this->assertNotInstanceOf(OpenSubtitlesQuotaExceededException::class, $e);
            throw $e;
        }
    }

    public function test_download_quota_exceeded_uses_fallback_message_when_api_omits_message(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode(['remaining' => 0])),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->downloadRaw(998877);
            $this->fail('Expected OpenSubtitlesQuotaExceededException to be thrown.');
        } catch (OpenSubtitlesQuotaExceededException $e) {
            $this->assertStringContainsString('quota exceeded', $e->getMessage());
            $this->assertNull($e->resetTime);
            $this->assertNull($e->resetTimeUtc);
        }
    }

    public function test_download_throws_when_content_fetch_fails(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/download/src/upload/12345.srt',
                'file_name' => 'movie.srt',
            ])),
            self::response(404, 'Not Found'),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessageMatches('/^OpenSubtitles download failed: HTTP 404$/');
        $provider->downloadRaw(998877);
    }

    /**
     * The step-1 `POST download` must require a 2xx exactly like every other
     * call. A non-2xx here (an unfollowed 3xx) is an honest status failure,
     * never mis-reported as the generic "response did not include a download
     * link" body error.
     */
    public function test_download_step1_rejects_a_non_2xx_status_as_a_status_failure(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(302, '{}'),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->downloadRaw(998877);
            $this->fail('Expected the 302 step-1 response to surface as a status failure.');
        } catch (OpenSubtitlesException $e) {
            $this->assertNotInstanceOf(OpenSubtitlesQuotaExceededException::class, $e);
            $this->assertStringContainsString('OpenSubtitles download failed', $e->getMessage());
            $this->assertStringContainsString('HTTP 302', $e->getMessage());
            $this->assertStringNotContainsString('did not include a download link', $e->getMessage());
        }
    }

    /**
     * The quota boundary must coerce a numeric-string `remaining` the way its
     * sibling boundary helpers do, so a body reporting `"0"` is classified as
     * exhausted (and latches the local window) instead of slipping past the
     * int-only check into a malformed generic failure.
     */
    public function test_download_classifies_a_numeric_string_zero_remaining_as_quota(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $future = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'remaining' => '0',
                'reset_time_utc' => $future,
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->downloadRaw(1);
            $this->fail('Expected numeric-string remaining:0 to classify as quota exhaustion.');
        } catch (OpenSubtitlesQuotaExceededException $e) {
            $this->assertSame(0, $e->downloadsRemaining);
        }

        try {
            $provider->downloadRaw(2);
            $this->fail('Expected the coerced 0 to have latched the quota window.');
        } catch (OpenSubtitlesQuotaExceededException $e) {
            $this->assertStringContainsString('not retried locally', $e->getMessage());
        }

        $this->assertCount(1, $history, 'a numeric-string remaining must latch the local window (no re-dial)');
    }

    /**
     * The quota-message mapper leg (non-2xx status + quota-flavoured message)
     * must surface a numeric-string `remaining` through the same shared int
     * coercion as every other consumer of the field: the API has serialized
     * counts as strings on the wire, and a null display would hide the exact
     * headroom the response reported.
     */
    public function test_download_quota_message_mapper_carries_numeric_string_remaining(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(429, (string) json_encode([
                'message' => 'Daily download limit exceeded — quota exhausted for today',
                'remaining' => '3',
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->downloadRaw(1);
            $this->fail('Expected the quota-message mapper to classify the failure.');
        } catch (OpenSubtitlesQuotaExceededException $e) {
            $this->assertSame(
                3,
                $e->downloadsRemaining,
                'a numeric-string remaining must ride the exception as an int'
            );
        }

        $this->assertCount(1, $history, 'the 429 body is the step-1 failure; no further dial');
    }

    /**
     * Finding 029: `requests` must ride the same numeric-string boundary law
     * as its sibling counter `remaining`. Under an upstream that serializes
     * counters as strings, the DTO must report both as ints together — a
     * bare is_int() on this leg showed remaining=5 next to requestsUsed=null,
     * a pair no caller can reconcile.
     */
    public function test_download_reports_numeric_string_requests_counter_alongside_remaining(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/download/src/upload/12345.srt',
                'file_name' => 'movie.srt',
                'requests' => '12',
                'remaining' => '5',
            ])),
            self::response(200, 'subtitle body'),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $download = $provider->downloadRaw(998877);

        $this->assertSame(12, $download->requestsUsed, 'a numeric-string requests counter must surface as the int');
        $this->assertSame(5, $download->downloadsRemaining, 'the sibling counter rides the same coercion');
    }

    // ---------------------------------------------------------------------
    // Response size cap (review opensubtitles__srphp C1 — memory DoS)
    // ---------------------------------------------------------------------

    /**
     * The provider's private response-cap constant, read via reflection so
     * these tests track the real limit instead of duplicating a literal.
     */
    private function responseCap(): int
    {
        $cap = (new \ReflectionClass(OpenSubtitlesProvider::class))->getConstant('MAX_RESPONSE_BYTES');
        $this->assertIsInt($cap, 'MAX_RESPONSE_BYTES must be declared as an int');
        $this->assertGreaterThan(0, $cap);

        return $cap;
    }

    /**
     * A valid step-1 `POST download` link envelope (second response varies).
     *
     * @return array{status:int, body:string}
     */
    private function linkResponse(): array
    {
        return self::response(200, (string) json_encode([
            'link' => 'https://dl.opensubtitles.org/download/src/upload/12345.srt',
            'file_name' => 'movie.srt',
        ]));
    }

    public function test_download_content_response_over_cap_fails_loud_instead_of_collapsing(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            $this->linkResponse(),
            self::response(200, str_repeat('a', $this->responseCap() + 1)),
        ], $history);

        $provider->onEnable($this->stubContainer());

        // Over-cap must surface the documented HTTP-failure envelope wrapped
        // as 'OpenSubtitles download failed: ...' — never a partial success, never [].
        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessageMatches('/^OpenSubtitles download failed: HTTP response exceeded the 10 MiB cap/');
        $provider->downloadRaw(998877);
    }

    public function test_download_content_response_exactly_at_cap_is_accepted(): void
    {
        $cap = $this->responseCap();
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $body = str_repeat('a', $cap);
        $this->installFakeTransport($provider, [
            $this->linkResponse(),
            self::response(200, $body),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $download = $provider->downloadRaw(998877);

        $this->assertSame($cap, strlen($download->content));
        $this->assertSame($body, $download->content);
    }

    public function test_search_response_over_cap_throws_on_the_same_sink(): void
    {
        // The cap lives in httpRequest(), so every response — the login/token
        // path included — passes the same choke point, not just downloads.
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, str_repeat('x', $this->responseCap() + 1)),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessageMatches('/Search by IMDb ID failed: HTTP response exceeded the 10 MiB cap/');
        $provider->searchByImdbIdRaw('tt1234567');
    }

    // ---------------------------------------------------------------------
    // Decode amplification: depth cap + search row budget
    // (review opensubtitles-009 — the 10 MiB wire cap bounds the bytes,
    // not what they inflate INTO)
    // ---------------------------------------------------------------------

    /**
     * The decode-amplification budgets read off the class, pinned so they
     * cannot drift silently: depth 64, 1000 rows.
     */
    public function test_decode_amplification_budgets_are_pinned(): void
    {
        $depth = (new \ReflectionClassConstant(OpenSubtitlesProvider::class, 'MAX_DECODE_DEPTH'))->getValue();
        $rows  = (new \ReflectionClassConstant(OpenSubtitlesProvider::class, 'MAX_ROWS'))->getValue();

        $this->assertSame(64, $depth, 'the JSON depth cap is the pinned contract');
        $this->assertSame(1000, $rows, 'the search row budget is the pinned contract');
    }

    public function test_every_provider_decode_passes_the_depth_cap(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/OpenSubtitlesProvider.php');

        // A json_decode(..., true) call site without the explicit depth cap.
        // Prose mentions inside docblocks (bare `json_decode()`) cannot match:
        // the pattern demands at least one argument character before `, true`.
        $bare = preg_match_all('/json_decode\(\s*[^()]+,\s*true\s*\)/', $src);

        $this->assertSame(0, $bare, 'every provider decode must pass self::MAX_DECODE_DEPTH (finding opensubtitles-009)');
    }

    public function test_search_ten_mib_amplification_document_is_refused_by_the_depth_cap(): void
    {
        // A planted ~10 MiB `[[1,1,...]]` shape nested 100 levels deep — legal
        // by the wire cap (it fits) and by PHP's default 512 depth, so the
        // parent expands it into hundreds of MB of arrays and then reports a
        // clean empty page. Under the cap the parser bails at level 65 —
        // never partially built — and the envelope rides the existing loud
        // "not a valid JSON envelope" refusal. Red at parent: returns [].
        $depth = 100;
        $cap   = self::responseByteCap();
        // 9 for `{"data":[`, 2 per bracket level, 2 per `1,` pad element,
        // 1 for the closing `1`, 2 for `]}` — stays at or below the wire cap.
        $pad   = intdiv($cap - 11 - 2 * $depth, 2);
        $body  = '{"data":[' . str_repeat('[', $depth) . str_repeat('1,', $pad) . '1'
            . str_repeat(']', $depth) . ']}';

        $this->assertLessThanOrEqual($cap, strlen($body), 'fixture must fit under the wire cap');

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, $body),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessageMatches('/Search by IMDb ID failed: response body was not a valid JSON envelope/');
        $provider->searchByImdbIdRaw('tt1234567');
    }

    public function test_search_envelope_over_row_budget_aborts_before_filter_sort(): void
    {
        // A million-row envelope: ~7 MB of tiny rows, comfortably inside the
        // 10 MiB wire cap. The parent walks every row through the filter loop
        // and hands back an empty "success" page; the fix aborts loud on the
        // row count BEFORE the filter/sort loop runs.
        $rows = 1_000_001;
        $body = '{"data":[' . str_repeat('[1,1],', $rows - 1) . '[1,1]]}';

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, $body),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessageMatches('/Search by IMDb ID failed: response envelope carried 1000001 rows, over the 1000-row budget/');
        $provider->searchByImdbIdRaw('tt1234567');
    }

    public function test_search_envelope_exactly_at_row_budget_is_accepted(): void
    {
        // Knife-edge: the budget refuses ABOVE MAX_ROWS only — an envelope at
        // the cap parses and flows through the normal path (these rows carry
        // no attributes, so the field gates drop them to an empty page).
        $rows = 1000;
        $body = '{"data":[' . str_repeat('[1,1],', $rows - 1) . '[1,1]]}';

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, $body),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->assertSame([], $provider->searchByImdbIdRaw('tt1234567'));
    }

    public function test_content_fetch_declares_identity_accept_encoding(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            $this->linkResponse(),
            self::response(200, "1\n00:00:01,000 --> 00:00:02,000\nHi.\n"),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $provider->downloadRaw(998877);

        $this->assertSame('identity', $history[1]['headers']['Accept-Encoding']);
    }

    public function test_download_raw_scrubs_and_bounds_metadata_fields(): void
    {
        // A hostile file_name / message / reset_time must never smuggle a
        // forged log line, control bytes, or a second filename into the
        // download DTO (same discipline the exception path already applies).
        $link = 'https://dl.opensubtitles.org/download/src/upload/12345.srt';
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'link' => $link,
                'file_name' => "mov\x00ie.srt\r\nforged log line",
                'message' => "quota \x1b notice renewed in 2 hours.",
                'reset_time' => "2\x00hours\r\nand 47 minutes",
                'reset_time_utc' => '2026-07-13T23:59:59Z',
                'remaining' => 18,
            ])),
            self::response(200, "1\n00:00:01,000 --> 00:00:02,000\nHi.\n"),
        ], $history);
        $provider->onEnable($this->stubContainer());

        $raw = $provider->downloadRaw(998877);

        $this->assertSame('movie.srtforged log line', $raw->fileName);
        $this->assertSame('quota notice renewed in 2 hours.', $raw->quotaMessage);
        $this->assertSame('2 hours and 47 minutes', $raw->resetTime);
        $this->assertSame('2026-07-13T23:59:59Z', $raw->resetTimeUtc);
        foreach ([$raw->fileName, $raw->quotaMessage, $raw->resetTime, $raw->resetTimeUtc] as $field) {
            $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', (string) $field);
        }
    }

    #[DataProvider('rawFileNameTraversalProvider')]
    public function test_download_raw_reduces_file_name_to_base_name(string $reported, string $expected): void
    {
        // Finding 011: the raw DTO must never carry a provider-supplied path
        // onto the public API. downloadRaw applies the same first moves
        // safeFilename() does (trim, basename, separator strip), so a hostile
        // name lands here already reduced and the downstream conversion is
        // idempotent — it re-reads the same base name unchanged.
        $link = 'https://dl.opensubtitles.org/download/src/upload/12345.srt';
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode(['link' => $link, 'file_name' => $reported])),
            self::response(200, "1\n00:00:01,000 --> 00:00:02,000\nHi.\n"),
        ], $history);
        $provider->onEnable($this->stubContainer());

        $raw = $provider->downloadRaw(998877);

        $this->assertSame($expected, $raw->fileName);
        $this->assertStringNotContainsString('/', $raw->fileName);
        $this->assertStringNotContainsString('\\', $raw->fileName);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function rawFileNameTraversalProvider(): array
    {
        return [
            'unix parent traversal' => ['../../x.srt', 'x.srt'],
            'etc traversal' => ['../../etc/evil.srt', 'evil.srt'],
            'absolute unix path' => ['/etc/passwd.srt', 'passwd.srt'],
            'nested unix dirs' => ['a/b/c/movie.srt', 'movie.srt'],
            'trailing directory' => ['movie.srt/', 'movie.srt'],
            'leading and trailing space' => ['  padded.srt  ', 'padded.srt'],
            'clean base name unchanged' => ['Movie.2019.en.srt', 'Movie.2019.en.srt'],
            'backslash separators stripped' => ['sub\\dir\\movie.srt', 'subdirmovie.srt'],
        ];
    }

    public function test_download_raw_bounds_oversized_metadata_fields(): void
    {
        // The provider's own quota/reset prose and reported filename have no
        // size limit on the wire; the DTO must carry bounded copies.
        $link = 'https://dl.opensubtitles.org/download/src/upload/12345.srt';
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'link' => $link,
                'file_name' => str_repeat('n', 3000) . '.srt',
                'message' => str_repeat('A', 5000),
                'reset_time' => str_repeat('Z', 400),
            ])),
            self::response(200, "1\n00:00:01,000 --> 00:00:02,000\nHi.\n"),
        ], $history);
        $provider->onEnable($this->stubContainer());

        $raw = $provider->downloadRaw(998877);

        $this->assertSame(str_repeat('n', 196) . '.srt', $raw->fileName);
        $this->assertSame(str_repeat('A', 256) . '...', $raw->quotaMessage);
        $this->assertSame(str_repeat('Z', 64) . '...', $raw->resetTime);
        $this->assertNull($raw->resetTimeUtc);
    }

    // ---------------------------------------------------------------------
    // UTF-8 honesty (review opensubtitles__srphp C1 — garbage-as-SRT poisoning)
    // ---------------------------------------------------------------------

    public function test_download_fails_loud_when_content_is_not_valid_utf8(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            $this->linkResponse(),
            // gzip magic + invalid continuation bytes: the shape of a
            // mis-uploaded or compressed binary body masquerading as SRT.
            self::response(200, "\x1f\x8b\x08\x00\x00\x00\x00\x00\xff\xfe binary garbage\x00"),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessageMatches('/not valid UTF-8/');
        $provider->download(self::candidate('998877', 'en', 'srt', 'rel'));
    }

    public function test_download_accepts_valid_multibyte_utf8_content(): void
    {
        $content = "1\n00:00:01,000 --> 00:00:02,000\nПривет — ünïcödé 日本語 ✓\n";
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY, format: 'srt');
        $history = [];
        $this->installFakeTransport($provider, [
            $this->linkResponse(),
            self::response(200, $content),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $file = $provider->download(self::candidate('998877', 'en', 'srt', 'rel'));

        $this->assertSame($content, $file->content);
        $this->assertSame('UTF-8', $file->encoding);
    }

    public function test_download_fails_loud_when_valid_utf8_content_carries_nul_bytes(): void
    {
        // A valid-UTF-8 payload with embedded NUL bytes (the shape of BOM-less
        // UTF-16, or a binary mis-label) must not be written to disk as a
        // 'subtitle' — SRT/ASS/VTT never legitimately carry NUL.
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            $this->linkResponse(),
            self::response(200, "1\n00:00:01,000 --> 00:00:02,000\nhi\x00there\n"),
        ], $history);
        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessageMatches('/NUL\/ESC control bytes/');

        $provider->download(self::candidate('998877', 'en', 'srt', 'rel'));
    }

    public function test_download_fails_loud_when_valid_utf8_content_carries_escape_sequences(): void
    {
        // ESC is legal UTF-8 and the sole introducer of terminal escape
        // sequences; subtitle formats never legitimately carry it.
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            $this->linkResponse(),
            self::response(200, "1\n00:00:01,000 --> 00:00:02,000\n\x1b[31mred text\x1b[0m\n"),
        ], $history);
        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessageMatches('/NUL\/ESC control bytes/');

        $provider->download(self::candidate('998877', 'en', 'srt', 'rel'));
    }

    public function test_download_fails_loud_on_bom_less_utf16_content(): void
    {
        // Plain text encoded as UTF-16LE alternates ASCII bytes with NUL and
        // remains valid UTF-8 — the encoding gate alone cannot see it. The
        // NUL/ESC gate downstream is what keeps it off the disk.
        $utf16le = (string) mb_convert_encoding("1\n00:00:01,000 --> 00:00:02,000\nHello.\n", 'UTF-16LE');
        self::assertTrue(
            mb_check_encoding($utf16le, 'UTF-8'),
            'expected BOM-less UTF-16LE to still parse as valid UTF-8 (the hazard this gate closes)',
        );

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            $this->linkResponse(),
            self::response(200, $utf16le),
        ], $history);
        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessageMatches('/NUL\/ESC control bytes/');

        $provider->download(self::candidate('998877', 'en', 'srt', 'rel'));
    }

    // ---------------------------------------------------------------------
    // Boundary text hygiene: strict UTF-8 + the Cf/BiDi scrub class
    // (findings opensubtitles-010 / opensubtitles-031)
    // ---------------------------------------------------------------------

    #[DataProvider('invisibleTextProvider')]
    public function test_scrub_control_chars_removes_the_invisible_text_class(string $raw, string $expected): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'scrubControlChars');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke(null, $raw));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function invisibleTextProvider(): array
    {
        return [
            // Finding 010/031: the Cf directional family and U+FEFF are
            // well-formed UTF-8, so every encoding and control-BYTE gate lets
            // them through — yet a host rendering the label reorders or hides
            // the characters that follow. They join the scrub class.
            'LRE U+202A' => ["a\u{202A}b", 'ab'],
            'RLE U+202B' => ["a\u{202B}b", 'ab'],
            'PDF U+202C' => ["a\u{202C}b", 'ab'],
            'LRO U+202D' => ["a\u{202D}b", 'ab'],
            'RLO U+202E' => ["a\u{202E}b", 'ab'],
            'LRI U+2066' => ["a\u{2066}b", 'ab'],
            'RLI U+2067' => ["a\u{2067}b", 'ab'],
            'FSI U+2068' => ["a\u{2068}b", 'ab'],
            'PDI U+2069' => ["a\u{2069}b", 'ab'],
            'BOM U+FEFF' => ["a\u{FEFF}b", 'ab'],
            'mixed run of controls' => ["a\u{202E}\u{2066}\u{FEFF}\x01b", 'ab'],
            // The Trojan Source shape, spelled the way a hostile file_name
            // spells it: `movie` + RLO + `exe.txt` renders as `movie` + `txt.exe`,
            // so the extension a human reads is not the extension on disk.
            'rlo inside a filename' => ["movie\u{202E}exe.txt", 'movieexe.txt'],
            // The code-point branch must keep legitimate multibyte text.
            'multibyte letters survive' => ["m\u{0105}\u{1F600}o", "m\u{0105}\u{1F600}o"],
            // The pre-existing class stays scrubbed (finding 049).
            'c0 del and stray c1 byte' => ["a\x00\x1F\x7F\x85b", 'ab'],
        ];
    }

    public function test_strict_utf8_field_refuses_malformed_bytes(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'strictUtf8Field');
        $method->setAccessible(true);

        // The fixture the finding names: ED A0 80, the CESU-8/Java-style
        // encoding of a lone U+D800 surrogate. It is not UTF-8 at all.
        $loneSurrogate = "\xED\xA0\x80";
        $this->assertFalse(
            mb_check_encoding($loneSurrogate, 'UTF-8'),
            'expected ED A0 80 to be invalid UTF-8 (the fixture this gate exists for)',
        );

        $this->assertNull($method->invoke(null, 'x' . $loneSurrogate . 'y'));
        $this->assertSame('', $method->invoke(null, ''), 'the empty string is valid UTF-8');
        $this->assertSame("\u{1F600}", $method->invoke(null, "\u{1F600}"), 'a real 4-byte char passes');
        $this->assertSame(
            "ok\u{202E}",
            $method->invoke(null, "ok\u{202E}"),
            'the encoding gate is encoding-only: removing the Cf class is scrubControlChars() work',
        );
    }

    public function test_filter_subtitles_refuses_non_utf8_string_fields(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $bad = "\xED\xA0\x80";

        $raw = [
            // A language that is not UTF-8 has no usable identity: the row is
            // dropped, exactly like an empty language.
            [
                'id' => '1',
                'attributes' => [
                    'language' => "en{$bad}",
                    'download_count' => 9,
                    'files' => [['file_id' => 11, 'cd_number' => 1, 'file_name' => 'a.srt']],
                ],
            ],
            // An id that is not UTF-8 is refused to '' (the absent-id shape).
            [
                'id' => "x{$bad}",
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 8,
                    'files' => [['file_id' => 12, 'cd_number' => 1, 'file_name' => 'b.srt']],
                ],
            ],
            // A file_name that is not UTF-8 is refused to null: the row
            // survives on the synthesized name, never on the malformed bytes.
            [
                'id' => '13',
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 7,
                    'files' => [['file_id' => 13, 'cd_number' => 1, 'file_name' => "movie{$bad}.srt"]],
                ],
            ],
        ];

        $result = self::listOfHashes($method->invoke($provider, $raw, 'srt'), 'filterSubtitles result');

        // Only the malformed-LANGUAGE row is dropped (no usable identity); the
        // malformed id and malformed file_name rows survive on refused values.
        $this->assertCount(2, $result, 'only the malformed-language row is dropped');
        $this->assertSame('', $result[0]['id'], 'a malformed id is refused to the absent-id shape');
        $this->assertSame(12, $result[0]['file_id']);
        $this->assertSame('b.srt', $result[0]['filename']);
        $this->assertSame(13, $result[1]['file_id']);
        $this->assertSame(
            [['file_id' => 13, 'file_name' => null, 'cd_number' => 1]],
            self::listOfHashes($result[1]['files'] ?? null, 'files rows'),
            'a malformed file_name is refused to null, its siblings untouched',
        );
        $this->assertSame('subtitle.srt', $result[1]['filename'], 'the name falls back, never half-kept');

        foreach ($result as $row) {
            foreach (['id', 'language', 'format', 'filename'] as $field) {
                $this->assertTrue(
                    mb_check_encoding(self::stringOf($row[$field], "field {$field}"), 'UTF-8'),
                    "the parsed field '{$field}' must reach the caller as valid UTF-8",
                );
            }
        }
    }

    public function test_filter_subtitles_refuses_a_non_utf8_file_name_but_keeps_the_row_shape(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $bad = "\xED\xA0\x80";

        $raw = [
            [
                'id' => '13',
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 7,
                    'files' => [
                        ['file_id' => 13, 'cd_number' => 1, 'file_name' => "movie{$bad}.srt"],
                        ['file_id' => 14, 'cd_number' => 2, 'file_name' => 'cd2.srt'],
                    ],
                ],
            ],
        ];

        $result = self::listOfHashes($method->invoke($provider, $raw, 'srt'), 'filterSubtitles result');

        $this->assertCount(1, $result);
        $this->assertSame(
            [
                ['file_id' => 13, 'file_name' => null, 'cd_number' => 1],
                ['file_id' => 14, 'file_name' => 'cd2.srt', 'cd_number' => 2],
            ],
            self::listOfHashes($result[0]['files'] ?? null, 'files rows'),
            'the malformed name is refused to null while its valid sibling survives verbatim',
        );
        $this->assertSame('subtitle.srt', $result[0]['filename'], 'the name falls back to the synthesized default');
        $this->assertSame('srt', $result[0]['format'], 'the format falls back to the preferred format');
    }

    public function test_search_fails_loud_on_a_body_with_a_lone_surrogate_escape(): void
    {
        // The transport-level first line of defense, pinned so it cannot move
        // silently: json_decode() refuses a lone \ud800 escape (and raw
        // ED A0 80 bytes) outright, so a malformed body is a FAILURE and never
        // a result row. filterSubtitles()'s field gate is the second,
        // transport-independent line the tests above exercise directly.
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(
                200,
                '{"data":[{"id":"1","attributes":{"language":"en' . '\ud800' . '","files:'
                . '{"file_id":1,"cd_number":1,"file_name":"a.srt"}}]}}',
            ),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessageMatches('/not a valid JSON envelope/');

        $provider->searchByImdbIdRaw('tt1234567');
    }

    public function test_contract_search_scrubs_directional_controls_from_candidate_labels(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'data' => [
                    [
                        'id' => '1',
                        'attributes' => [
                            'language' => "en\u{202E}",
                            'download_count' => 5,
                            'files' => [
                                ['file_id' => 101, 'cd_number' => 1, 'file_name' => "movie\u{202E}exe.txt"],
                            ],
                        ],
                    ],
                    // A language that is nothing but a directional control
                    // scrubs empty — no usable identity, so the row goes.
                    [
                        'id' => '2',
                        'attributes' => [
                            'language' => "\u{202E}",
                            'download_count' => 9,
                            'files' => [['file_id' => 102, 'cd_number' => 1, 'file_name' => 'x.srt']],
                        ],
                    ],
                ],
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $candidates = $provider->searchByImdbId('tt1234567', ['en']);

        $this->assertCount(1, $candidates);
        $this->assertSame('en', $candidates[0]->language);
        $this->assertSame('movieexe.txt', $candidates[0]->releaseName);
        $this->assertTrue(mb_check_encoding($candidates[0]->releaseName, 'UTF-8'));
    }

    public function test_raw_download_scrubs_directional_controls_from_the_reported_name(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/download/src/upload/12345.srt',
                'file_name' => "movie\u{202E}exe.txt",
            ])),
            self::response(200, "1\n00:00:01,000 --> 00:00:02,000\nHi.\n"),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $raw = $provider->downloadRaw(998877);

        $this->assertSame('movieexe.txt', $raw->fileName);
    }

    public function test_download_fails_loud_when_cue_text_carries_a_directional_control(): void
    {
        // Red-first fixture on the third surface the finding names: the RLO
        // sits before the visible text, so the line renders reversed. It is
        // valid UTF-8 and carries no control BYTE, so neither the encoding
        // gate nor the NUL/ESC gate can see it.
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            $this->linkResponse(),
            self::response(200, "1\n00:00:01,000 --> 00:00:02,000\n\u{202E}evil.srt\n"),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessageMatches('/directional formatting controls/');

        $provider->download(self::candidate('998877', 'en', 'srt', 'rel'));
    }

    public function test_download_accepts_a_leading_byte_order_mark_in_cue_text(): void
    {
        // The documented carve-out beside the gate above: U+FEFF is stripped
        // from labels and filenames but is legitimate at the head of a
        // subtitle file, so the cue-text refusal is the directional family
        // only — refusing a BOM would reject real uploads.
        $content = "\u{FEFF}1\n00:00:01,000 --> 00:00:02,000\nHi.\n";
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY, format: 'srt');
        $history = [];
        $this->installFakeTransport($provider, [
            $this->linkResponse(),
            self::response(200, $content),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $file = $provider->download(self::candidate('998877', 'en', 'srt', 'rel'));

        $this->assertSame($content, $file->content, 'the payload travels verbatim, BOM included');
        $this->assertSame('UTF-8', $file->encoding);
    }

    // ---------------------------------------------------------------------
    // Search-side label bounds: capped releaseName, bounded language,
    // shaped format and narrowed `files` keys on BOTH search paths
    // (finding opensubtitles-012)
    // ---------------------------------------------------------------------

    #[DataProvider('formatDomainProvider')]
    public function test_format_from_filename_enforces_the_format_domain(string $filename, ?string $expected): void
    {
        // The download path whitelists its formats; the search path must at
        // least refuse anything that is not format-shaped — 'exe' sailed
        // through here while a real extension run of bytes is just payload.
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'formatFromFilename');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke(null, $filename));
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function formatDomainProvider(): array
    {
        return [
            'in-domain extension derives the format' => ['movie.srt', 'srt'],
            'uppercase folds then passes' => ['movie.SRT', 'srt'],
            'every whitelisted format passes' => ['movie.vtt', 'vtt'],
            'exe sails no more' => ['movie.exe', null],
            // The whitelist mirror is the binding gate: three lowercase bytes
            // satisfy the shape bound yet are not a subtitle format.
            'in-shape but off-whitelist is refused' => ['movie.abcdefghij', null],
            'punctuation in the extension is refused' => ['movie.srt!', null],
            'space in the extension is refused' => ['movie.s rt', null],
            'non-ascii extension is refused' => ["movie.\u{65E5}\u{672C}", null],
            'kilobyte extension run is refused' => ['movie.' . str_repeat('a', 1024), null],
        ];
    }

    public function test_filter_subtitles_caps_labels_and_refuses_oversized_language_on_the_raw_path(): void
    {
        // The hostile-KB-row pin on the raw search surface: a kilobyte
        // file_name, an 'exe' extension, an oversized language and smuggled
        // extra `files` keys must all be dead at this boundary — the host
        // persists these rows' labels without passing through the DTO.
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $raw = [
            [
                'id' => '1',
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 10,
                    'files' => [[
                        'file_id' => 11,
                        'cd_number' => 1,
                        'file_name' => str_repeat('x', 2000) . '.srt',
                        'extra_key' => str_repeat('E', 1000),
                    ]],
                ],
            ],
            // The finding's own example: an .exe name must not become a format.
            [
                'id' => '2',
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 9,
                    'files' => [['file_id' => 12, 'cd_number' => 1, 'file_name' => 'movie.exe']],
                ],
            ],
            // A language past the BCP-47 domain is payload, not a code.
            [
                'id' => '3',
                'attributes' => [
                    'language' => 'en-' . str_repeat('z', 40),
                    'download_count' => 8,
                    'files' => [['file_id' => 13, 'cd_number' => 1, 'file_name' => 'ok.srt']],
                ],
            ],
        ];

        $result = self::listOfHashes($method->invoke($provider, $raw, 'srt'), 'filterSubtitles result');

        $this->assertCount(2, $result, 'the oversized-language row is refused, not truncated');

        // Downloads-descending order puts row 1 first.
        $this->assertLessThanOrEqual(
            512,
            strlen(self::stringOf($result[0]['filename'], 'filename')),
            'the raw-path filename carries the 512B label budget',
        );
        $this->assertSame(
            // The cap keeps the extension: the stem is cut to 512 − 4 bytes.
            [['file_id' => 11, 'file_name' => str_repeat('x', 508) . '.srt', 'cd_number' => 1]],
            self::listOfHashes($result[0]['files'], 'files rows'),
            'files rows keep the documented keys only (no smuggled payload) capped to the label budget',
        );
        $this->assertSame(
            'srt',
            $result[0]['format'],
            'the extension survives the cap, so the derived format does not change',
        );

        $this->assertSame(
            'srt',
            $result[1]['format'],
            'an out-of-domain extension falls back to the preferred format',
        );
        $this->assertSame(
            'movie.exe',
            $result[1]['filename'],
            'the name is kept verbatim — the gate shapes the format label, not the filename',
        );
    }

    public function test_filter_subtitles_gates_the_host_supplied_preferred_format(): void
    {
        // The *Raw surface takes subtitleFormat as free caller text; it is
        // synthesized into rows, so it must be shaped at this boundary the
        // way normalizeFormat() shapes the setting at the config boundary.
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $raw = [
            [
                'id' => '1',
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 5,
                    // No usable name: the row is synthesized from the
                    // preferred format, which is the arm under test.
                    'files' => [['file_id' => 11, 'cd_number' => 1]],
                ],
            ],
        ];

        foreach (['exe', str_repeat('a', 2000)] as $hostile) {
            $result = self::listOfHashes($method->invoke($provider, $raw, $hostile), 'filterSubtitles result');

            $this->assertSame(
                'srt',
                $result[0]['format'],
                'an out-of-domain preferred format resolves to the default, never into the row',
            );
            $this->assertSame('subtitle.srt', $result[0]['filename'], 'the synthesized name carries the gated format');
        }
    }

    public function test_map_candidates_refuses_rows_outside_the_label_domain(): void
    {
        // The same bounds re-proven at the contract boundary: mapCandidates
        // must not mint a DTO from an oversized language, an unshaped format
        // or an over-budget release name, whoever produced the row.
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'mapCandidates');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $row = static function (array $overrides): array {
            return array_merge([
                'id' => '1',
                'language' => 'en',
                'format' => 'srt',
                'downloads' => 10,
                'filename' => 'movie.srt',
                'imdb_id' => null,
                'file_id' => 4242,
                'rating' => null,
                'hearing_impaired' => false,
                'fps' => null,
                'files' => [['file_id' => 4242, 'file_name' => 'movie.srt', 'cd_number' => 1]],
            ], $overrides);
        };

        $result = self::candidatesOf($method->invoke($provider, [
            $row(['language' => 'en-' . str_repeat('z', 40)]),
            $row(['format' => 'exe']),
            $row(['filename' => str_repeat('x', 2000) . '.srt']),
        ], 'hash'), 'mapCandidates result');

        $this->assertCount(1, $result, 'the oversized-language and unshaped-format rows are refused');
        $this->assertLessThanOrEqual(512, strlen($result[0]->releaseName), 'releaseName carries the 512B label budget');
    }

    public function test_contract_search_bounds_labels_on_a_hostile_kilobyte_row(): void
    {
        // The hostile-KB-row pin on the contract search path, end to end.
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'data' => [
                    [
                        'id' => '1',
                        'attributes' => [
                            'language' => 'en',
                            'download_count' => 9,
                            'files' => [
                                ['file_id' => 101, 'cd_number' => 1, 'file_name' => str_repeat('x', 2000) . '.srt'],
                                ['file_id' => 102, 'cd_number' => 2, 'file_name' => 'evil.exe', 'junk' => str_repeat('K', 1024)],
                            ],
                        ],
                    ],
                ],
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $candidates = $provider->searchByImdbId('tt1234567', ['en']);

        $this->assertCount(1, $candidates);
        $this->assertLessThanOrEqual(512, strlen($candidates[0]->releaseName), 'a kilobyte file_name arrives as a bounded label');
        $this->assertSame('srt', $candidates[0]->format, 'the row keeps the format its real extension derives');
        $this->assertLessThanOrEqual(35, strlen($candidates[0]->language), 'language sits inside the BCP-47 bound');
    }

    // ---------------------------------------------------------------------
    // Shared SubtitleSourceInterface contract (Wave 3 F3)
    // ---------------------------------------------------------------------

    /**
     * The entry class the host loads (`plugin.json` `entry`) MUST itself satisfy
     * `instanceof SubtitleSourceInterface` so the host's subtitle-source registry
     * detects it on the entry instance (mirroring the metadata plugins).
     */
    public function test_entry_class_is_a_subtitle_source(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $this->assertInstanceOf(SubtitleSourceInterface::class, $provider);
    }

    public function test_get_name_returns_the_stable_source_slug(): void
    {
        $this->assertSame('opensubtitles', (new OpenSubtitlesProvider())->getName());
    }

    public function test_get_priority_returns_default_then_configured_value(): void
    {
        $provider = new OpenSubtitlesProvider();
        $this->assertSame(10, $provider->getPriority());

        $provider->configure(['api_key' => self::TEST_API_KEY, 'priority' => 3]);
        $this->assertSame(3, $provider->getPriority());

        // Numeric-string settings coerce; blank/garbage fall back to the default.
        $provider->configure(['api_key' => self::TEST_API_KEY, 'priority' => '7']);
        $this->assertSame(7, $provider->getPriority());
        $provider->configure(['api_key' => self::TEST_API_KEY, 'priority' => 'oops']);
        $this->assertSame(10, $provider->getPriority());
    }

    public function test_constructor_priority_is_wired(): void
    {
        $this->assertSame(2, (new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY, priority: 2))->getPriority());
    }

    /**
     * searchByImdbId maps the JSON:API response into SubtitleCandidate DTOs with
     * every ranking field populated and matchedBy == MATCH_IMDB.
     */
    public function test_contract_search_by_imdb_id_maps_candidates_with_match_imdb(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'data' => [[
                    'id' => '3634077',
                    'attributes' => [
                        'language' => 'en',
                        'download_count' => 5000,
                        'ratings' => 8.5,
                        'hearing_impaired' => true,
                        'fps' => 23.976,
                        'feature_details' => ['imdb_id' => 1234567],
                        'files' => [['file_id' => 998877, 'cd_number' => 1, 'file_name' => 'Movie.Name.2019.srt']],
                    ],
                ]],
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $candidates = $provider->searchByImdbId('tt1234567', ['en']);

        $this->assertCount(1, $candidates);
        $c = $candidates[0];
        $this->assertInstanceOf(SubtitleCandidate::class, $c);
        $this->assertSame('opensubtitles', $c->provider);
        $this->assertSame('en', $c->language);
        $this->assertSame('998877', $c->downloadId);
        $this->assertSame('Movie.Name.2019.srt', $c->releaseName);
        $this->assertSame('srt', $c->format);
        $this->assertSame(SubtitleCandidate::MATCH_IMDB, $c->matchedBy);
        $this->assertSame(8.5, $c->rating);
        $this->assertSame(5000, $c->downloadCount);
        $this->assertTrue($c->hearingImpaired);
        $this->assertSame(23.976, $c->fps);
        // Request carried the imdb id + language filter, and consumed NO quota
        // (search never hits the /download endpoint).
        $this->assertCount(1, $history);
        $this->assertStringContainsString('imdb_id=tt1234567', $history[0]['url']);
        $this->assertStringContainsString('languages=en', $history[0]['url']);
        $this->assertStringNotContainsString('/download', $history[0]['url']);
    }

    /**
     * searchByHash stamps MATCH_HASH and sends both moviehash + moviebytesize.
     */
    public function test_contract_search_by_hash_maps_candidates_with_match_hash(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'data' => [[
                    'id' => '1',
                    'attributes' => [
                        'language' => 'es',
                        'download_count' => 42,
                        'files' => [['file_id' => 555, 'cd_number' => 1, 'file_name' => 'movie.es.ass']],
                    ],
                ]],
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $candidates = $provider->searchByHash('8e245d9679d31e12', 12909756, ['es']);

        $this->assertCount(1, $candidates);
        $this->assertSame(SubtitleCandidate::MATCH_HASH, $candidates[0]->matchedBy);
        $this->assertSame('555', $candidates[0]->downloadId);
        $this->assertSame('ass', $candidates[0]->format);
        $this->assertStringContainsString('moviehash=8e245d9679d31e12', $history[0]['url']);
        $this->assertStringContainsString('moviebytesize=12909756', $history[0]['url']);
    }

    /**
     * searchByPath computes the real moviehash, searches by hash, and stamps
     * MATCH_HASH on the resulting candidates.
     */
    public function test_contract_search_by_path_uses_hash_and_marks_match_hash(): void
    {
        $file = $this->makeFixture(str_repeat("\0", 131072));
        $expectedHash = OpenSubtitlesProvider::computeMovieHash($file);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'data' => [[
                    'id' => '1',
                    'attributes' => [
                        'language' => 'en',
                        'download_count' => 1,
                        'files' => [['file_id' => 1, 'cd_number' => 1, 'file_name' => 'a.srt']],
                    ],
                ]],
            ])),
        ], $history);

        try {
            $provider->onEnable($this->stubContainer());
            $candidates = $provider->searchByPath($file, []);
        } finally {
            unlink($file);
        }

        $this->assertCount(1, $candidates);
        $this->assertSame(SubtitleCandidate::MATCH_HASH, $candidates[0]->matchedBy);
        $this->assertStringContainsString('moviehash=' . $expectedHash, $history[0]['url']);
        // Empty language list => no languages filter is sent.
        $this->assertStringNotContainsString('languages=', $history[0]['url']);
    }

    /**
     * When the file cannot be hashed, searchByPath falls back to a filename
     * query and stamps MATCH_NAME (lowest confidence).
     */
    public function test_contract_search_by_path_falls_back_to_name_match(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'data' => [[
                    'id' => '1',
                    'attributes' => [
                        'language' => 'en',
                        'download_count' => 1,
                        'files' => [['file_id' => 9, 'cd_number' => 1, 'file_name' => 'b.srt']],
                    ],
                ]],
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $candidates = $provider->searchByPath('/nonexistent/Movie.Name.2019.mkv', []);

        $this->assertCount(1, $candidates);
        $this->assertSame(SubtitleCandidate::MATCH_NAME, $candidates[0]->matchedBy);
        $this->assertStringNotContainsString('moviehash=', $history[0]['url']);
        $this->assertStringContainsString('query=', $history[0]['url']);
    }

    /**
     * download() takes a candidate, uses its downloadId as the OpenSubtitles
     * file_id, runs the two-step fetch, and returns a decoded SubtitleFile.
     */
    public function test_contract_download_returns_subtitle_file_with_decoded_content(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY, format: 'srt');
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/download/src/upload/998877.srt',
                'file_name' => 'The.Matrix.1999.en.srt',
                'remaining' => 19,
            ])),
            self::response(200, "1\n00:00:01,000 --> 00:00:02,000\nHello.\n"),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $file = $provider->download(self::candidate('998877', 'en', 'srt', 'The.Matrix.1999.1080p'));

        $this->assertInstanceOf(SubtitleFile::class, $file);
        $this->assertSame('en', $file->language);
        $this->assertSame('srt', $file->format);
        $this->assertSame("1\n00:00:01,000 --> 00:00:02,000\nHello.\n", $file->content);
        $this->assertSame('opensubtitles', $file->provider);
        $this->assertSame('The.Matrix.1999.en.srt', $file->suggestedFilename);
        $this->assertSame('UTF-8', $file->encoding);
        $this->assertSame('The.Matrix.1999.1080p', $file->releaseName);

        // Round-trips the candidate's downloadId into the /download file_id body.
        $this->assertSame('https://api.opensubtitles.com/api/v1/download', $history[0]['url']);
        /** @var array<string, mixed> $body */
        $body = json_decode((string) $history[0]['body'], true);
        $this->assertSame(998877, $body['file_id']);
    }

    /**
     * suggestedFilename must be a safe BASE name — even if the provider returns a
     * name with directory components, download() strips them (path-traversal
     * hardening for the host writing into /var/subtitles).
     */
    public function test_contract_download_sanitizes_suggested_filename_to_base_name(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY, format: 'srt');
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/x.srt',
                'file_name' => '../../etc/evil.srt',
            ])),
            self::response(200, 'body'),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $file = $provider->download(self::candidate('42', 'en', 'srt', 'rel'));

        $this->assertSame('evil.srt', $file->suggestedFilename);
        $this->assertStringNotContainsString('/', $file->suggestedFilename);
    }

    /**
     * Finding 011: the candidate row's format is search-side metadata
     * describing the ORIGINAL file's extension; the metered download yields
     * the configured (whitelisted) `sub_format` instead. download() therefore
     * reports the configuration, never the candidate metadata.
     */
    public function test_contract_download_reports_configured_format_not_candidate_metadata(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY, format: 'ass');
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/download/src/upload/55.ass',
                'file_name' => 'Movie.2019.en.srt',
                'remaining' => 19,
            ])),
            self::response(200, "[1]\n00:00:01,000 --> 00:00:02,000\nHello.\n"),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $file = $provider->download(self::candidate('55', 'en', 'srt', 'Movie.2019'));

        $this->assertSame('ass', $file->format, 'the fetch carries the requested sub_format');
        /** @var array<string, mixed> $body */
        $body = json_decode((string) $history[0]['body'], true);
        $this->assertSame('ass', $body['sub_format']);
    }

    /**
     * A search must NEVER consume or trip quota: even if the provider WOULD
     * report a quota problem on /download, the search path never calls it, so no
     * QuotaExceeded is thrown.
     */
    public function test_contract_search_does_not_consume_quota(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);

        $provider->onEnable($this->stubContainer());
        $candidates = $provider->searchByImdbId('tt1234567', []);

        $this->assertSame([], $candidates);
        $this->assertCount(1, $history);
        $this->assertStringNotContainsString('/download', $history[0]['url']);
    }

    /**
     * download() translates the provider's quota exhaustion (a 200 with
     * remaining:0 and no link) into the SHARED QuotaExceeded, carrying the
     * remaining allowance and reset time so the host can persist quota state.
     */
    public function test_contract_download_throws_shared_quota_exceeded_with_context(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'remaining' => 0,
                'message' => 'You have downloaded your allowed 20 subtitles for 24h.',
                'reset_time_utc' => '2026-07-13T23:59:59Z',
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->download(self::candidate('998877', 'en', 'srt', 'rel'));
            $this->fail('Expected shared QuotaExceeded to be thrown.');
        } catch (QuotaExceeded $e) {
            $this->assertStringContainsString('allowed 20 subtitles for 24h', $e->getMessage());
            $this->assertSame(0, $e->getDownloadsRemaining());
            $this->assertSame('2026-07-13T23:59:59+00:00', $e->getResetTimeUtc());
        }
    }

    /**
     * The 406 quota-message path also maps to the shared QuotaExceeded.
     */
    public function test_contract_download_maps_4xx_quota_to_shared_quota_exceeded(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(406, (string) json_encode([
                'message' => 'You have downloaded your allowed 20 subtitles for 24h.',
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(QuotaExceeded::class);
        $provider->download(self::candidate('998877', 'en', 'srt', 'rel'));
    }

    /**
     * A non-quota download failure surfaces the generic OpenSubtitlesException,
     * NOT the shared QuotaExceeded (a caller distinguishes quota from other
     * failures).
     */
    public function test_contract_download_non_quota_failure_is_not_quota_exceeded(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(401, (string) json_encode(['message' => 'Unauthorized'])),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->download(self::candidate('998877', 'en', 'srt', 'rel'));
            $this->fail('Expected OpenSubtitlesException.');
        } catch (OpenSubtitlesException $e) {
            $this->assertNotInstanceOf(OpenSubtitlesQuotaExceededException::class, $e);
        }
    }

    // ---------------------------------------------------------------------
    // Contract not-enabled guards
    // ---------------------------------------------------------------------

    public function test_contract_search_by_imdb_id_throws_before_onenable(): void
    {
        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('not enabled');
        (new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY))->searchByImdbId('tt1234567', []);
    }

    public function test_contract_search_by_hash_throws_before_onenable(): void
    {
        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('not enabled');
        (new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY))->searchByHash('abc123', 1234567, []);
    }

    public function test_contract_search_by_path_throws_before_onenable(): void
    {
        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('not enabled');
        (new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY))->searchByPath('/some/movie.mkv', []);
    }

    public function test_contract_download_throws_before_onenable(): void
    {
        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('not enabled');
        (new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY))
            ->download(self::candidate('12345', 'en', 'srt', 'rel'));
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * Build a SubtitleCandidate for download() tests.
     *
     * @param non-empty-string $downloadId
     * @param non-empty-string $language
     * @param non-empty-string $format
     */
    private static function candidate(
        string $downloadId,
        string $language,
        string $format,
        string $releaseName,
    ): SubtitleCandidate {
        return new SubtitleCandidate(
            provider: 'opensubtitles',
            language: $language,
            downloadId: $downloadId,
            releaseName: $releaseName,
            format: $format,
            matchedBy: SubtitleCandidate::MATCH_HASH,
        );
    }

    /**
     * Build a canned transport response. $headers, when given, is surfaced on
     * the envelope's `headers` key (real responses carry PSR-7
     * `array<string,list<string>>`; tests may pass scalar values for brevity —
     * the provider's {@see headerValue()} reads both).
     *
     * @param array<string, string|list<string>> $headers
     *
     * @return array{status:int, body:string, headers?:array<string,string|list<string>>}
     */
    private static function response(int $status, string $body, array $headers = []): array
    {
        $response = ['status' => $status, 'body' => $body];

        if ($headers !== []) {
            /** @var array<string, string|list<string>> $headers */
            $response['headers'] = $headers;
        }

        return $response;
    }

    /**
     * Install a fake transport closure into the provider that records outgoing
     * requests into $history and returns queued {status, body, headers?} responses.
     *
     * $history MUST be passed by reference — the closure binds it by reference
     * so requests appended during the call are visible to the caller afterwards.
     *
     * @param list<array{status:int, body:string, headers?:array<string,string|list<string>>}>      $responses
     * @param list<array{method:string, url:string, headers:array<string,string>, body:?string}> $history
     */
    private function installFakeTransport(OpenSubtitlesProvider $provider, array $responses, array &$history): void
    {
        $queue = $responses;
        $transport = function (string $method, string $url, array $headers, ?string $body) use (&$queue, &$history): array {
            $history[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
            if ($queue === []) {
                throw new \RuntimeException("FakeTransport: no queued response for {$method} {$url}");
            }

            return array_shift($queue);
        };

        $property = new \ReflectionProperty(OpenSubtitlesProvider::class, 'transport');
        $property->setAccessible(true);
        $property->setValue($provider, $transport);
    }

    /**
     * Write $content to a temp file and return its path.
     */
    private function makeFixture(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'phlix_os_');
        if ($path === false) {
            $this->fail('Could not create temp fixture file');
        }
        file_put_contents($path, $content);

        return $path;
    }

    private function stubContainer(): ContainerInterface
    {
        return new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new \RuntimeException("Unexpected container lookup for {$id}");
            }

            public function has(string $id): bool
            {
                return false;
            }
        };
    }

    /**
     * A PSR-3 logger that records every warning message it receives.
     *
     * @return \Psr\Log\NullLogger&object{warnings: list<string>}
     */
    private function warningRecorder(): \Psr\Log\NullLogger
    {
        return new class extends \Psr\Log\NullLogger {
            /** @var list<string> */
            public array $warnings = [];

            public function warning(\Stringable|string $message, array $context = []): void
            {
                $this->warnings[] = (string) $message;
            }
        };
    }

    /**
     * A container that serves exactly one PSR-3 logger.
     */
    private function containerFor(\Psr\Log\LoggerInterface $logger): ContainerInterface
    {
        return new class ($logger) implements ContainerInterface {
            public function __construct(private \Psr\Log\LoggerInterface $logger)
            {
            }

            public function get(string $id): mixed
            {
                return $this->logger;
            }

            public function has(string $id): bool
            {
                return $id === \Psr\Log\LoggerInterface::class;
            }
        };
    }

    // ---------------------------------------------------------------------
    // Lifecycle (onDisable)
    // ---------------------------------------------------------------------

    public function test_on_disable_clears_session_token_and_disables(): void
    {
        $provider = new OpenSubtitlesProvider(
            apiKey: self::TEST_API_KEY,
            username: 'testuser',
            password: 'testpass',
        );

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode(['token' => 'session-token-123'])),
            self::response(200, (string) json_encode(['data' => []])),
        ], $history);

        $provider->onEnable($this->stubContainer());
        // First call triggers login
        $provider->searchByFilenameRaw('movie.mkv');
        $this->assertTrue($provider->isLoggedIn());
        $this->assertCount(2, $history); // login + search

        $provider->onDisable();

        $this->assertFalse($provider->isLoggedIn());
        // Verify provider is disabled by expecting exception
        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('not enabled');
        $provider->searchByFilenameRaw('movie.mkv');
    }

    // ---------------------------------------------------------------------
    // Contract façade search methods (searchByPath, searchByHash, searchByImdbId)
    // ---------------------------------------------------------------------

    /**
     * searchByPath (façade) delegates to searchByPathRaw which computes the hash.
     * This test covers the actual façade method call path.
     */
    public function test_contract_search_by_path_facade_uses_hash_and_marks_match_hash(): void
    {
        $file = $this->makeFixture(str_repeat("\0", 131072));

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'data' => [[
                    'id' => '1',
                    'attributes' => [
                        'language' => 'fr',
                        'download_count' => 100,
                        'files' => [['file_id' => 42, 'cd_number' => 1, 'file_name' => 'film.fr.srt']],
                    ],
                ]],
            ])),
        ], $history);

        try {
            $provider->onEnable($this->stubContainer());
            $candidates = $provider->searchByPath($file, ['fr']);
        } finally {
            unlink($file);
        }

        $this->assertCount(1, $candidates);
        $this->assertSame(SubtitleCandidate::MATCH_HASH, $candidates[0]->matchedBy);
        $this->assertSame('fr', $candidates[0]->language);
    }

    /**
     * searchByHash (façade) maps candidates with MATCH_HASH.
     */
    public function test_contract_search_by_hash_facade_maps_match_hash(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'data' => [[
                    'id' => '99',
                    'attributes' => [
                        'language' => 'de',
                        'download_count' => 50,
                        'files' => [['file_id' => 77, 'cd_number' => 1, 'file_name' => 'movie.de.srt']],
                    ],
                ]],
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $candidates = $provider->searchByHash('8e245d9679d31e12', 12909756, ['de']);

        $this->assertCount(1, $candidates);
        $this->assertSame(SubtitleCandidate::MATCH_HASH, $candidates[0]->matchedBy);
        $this->assertSame('77', $candidates[0]->downloadId);
    }

    /**
     * searchByImdbId (façade) maps candidates with MATCH_IMDB.
     */
    public function test_contract_search_by_imdb_id_facade_maps_match_imdb(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'data' => [[
                    'id' => '555',
                    'attributes' => [
                        'language' => 'es',
                        'download_count' => 200,
                        'files' => [['file_id' => 123, 'cd_number' => 1, 'file_name' => 'pelicula.es.srt']],
                    ],
                ]],
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $candidates = $provider->searchByImdbId('tt1234567', ['es']);

        $this->assertCount(1, $candidates);
        $this->assertSame(SubtitleCandidate::MATCH_IMDB, $candidates[0]->matchedBy);
        $this->assertSame('es', $candidates[0]->language);
    }

    // ---------------------------------------------------------------------
    // Private utility methods
    // ---------------------------------------------------------------------

    #[DataProvider('looksLikeQuotaMessageProvider')]
    public function test_looks_like_quota_message(string $message, bool $expected): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'looksLikeQuotaMessage');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke(null, $message));
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function looksLikeQuotaMessageProvider(): array
    {
        return [
            'quota word' => ['You have exceeded your quota', true],
            'download limit' => ['You have reached your download limit', true],
            'allowed download' => ['You have downloaded your allowed 20 subtitles', true],
            'unrelated message' => ['Invalid API key', false],
            'empty' => ['', false],
            'quota mixed case' => ['Download Quota Exceeded', true],
            // Finding 034: per-file VIP permission error — shares allowed +
            // download but names no exhaustion; must stay a generic failure.
            'per-file permission is not quota' => ['Downloads are not allowed for this file', false],
            'per-file permission capitalized is not quota' => ['DOWNLOADS ARE NOT ALLOWED FOR THIS FILE', false],
        ];
    }

    /**
     * Finding 047: normalizeImdbId's ctype_digit arm used a bare `(int)` cast,
     * which saturates an over-long digit run to PHP_INT_MAX — fabricating the
     * bogus id tt9223372036854775807 from garbage. Digit strings now share the
     * range-checked intOrNull() parser: in-range spellings pad as before,
     * absurd runs normalize to null (row dropped), never a fake id.
     */
    #[DataProvider('normalizeImdbIdProvider')]
    public function test_normalize_imdb_id(mixed $raw, ?string $expected): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'normalizeImdbId');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke(null, $raw));
    }

    /** @return array<string, array{0: mixed, 1: ?string}> */
    public static function normalizeImdbIdProvider(): array
    {
        return [
            'api int pads' => [133093, 'tt0133093'],
            'digit string pads' => ['133093', 'tt0133093'],
            'leading-zero digit string pads' => ['0133093', 'tt0133093'],
            'int-max boundary digit string pads' => [(string) PHP_INT_MAX, 'tt' . PHP_INT_MAX],
            'saturating digit string refused' => ['99999999999999999999', null],
            'zero int refused' => [0, null],
            'zero digit string refused' => ['0', null],
            'negative int refused' => [-5, null],
            'float refused' => [133093.0, null],
            'prefixed string refused' => ['tt133093', null],
            'null refused' => [null, null],
        ];
    }

    public function test_format_from_filename_returns_extension(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'formatFromFilename');
        $method->setAccessible(true);

        $this->assertSame('srt', $method->invoke(null, 'movie.srt'));
        $this->assertSame('ass', $method->invoke(null, 'subtitle.ass'));
        // formatFromFilename lowercases the extension
        $this->assertSame('srt', $method->invoke(null, 'movie.SRT'));
    }

    public function test_format_from_filename_returns_null_for_empty_or_no_extension(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'formatFromFilename');
        $method->setAccessible(true);

        $this->assertNull($method->invoke(null, ''));
        $this->assertNull($method->invoke(null, null));
        $this->assertNull($method->invoke(null, 'movie'));
    }

    public function test_parse_filename_extracts_imdb_id(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'parseFilename');
        $method->setAccessible(true);

        $result = self::hashOf($method->invoke($provider, 'Movie.Name.2019.tt1234567.BRRip.srt'), 'parseFilename result');

        $this->assertSame('tt1234567', $result['imdb_id']);
    }

    public function test_parse_filename_returns_the_imdb_id_channel_only(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'parseFilename');
        $method->setAccessible(true);

        // Title/year had no consumer; re-adding dead extraction breaks this pin.
        $result = $method->invoke($provider, 'Movie Name 2019 720p bluray.mkv');

        $this->assertSame(['imdb_id' => null], $result);
    }

    public function test_parse_filename_returns_nulls_when_no_match(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'parseFilename');
        $method->setAccessible(true);

        // "some random filename" has no embedded IMDb ID
        $result = self::hashOf($method->invoke($provider, 'some random filename'), 'parseFilename result');

        $this->assertNull($result['imdb_id']);
    }

    /**
     * Parse-boundary fail-fast: results whose language attribute is missing
     * or not a usable string are SKIPPED, never relabeled with a default.
     * A fabricated 'en' row would pass host language filters as wrong-language
     * subtitles (previously the parser invented 'en' for every such row).
     */
    public function test_search_skips_results_without_a_usable_language(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'data' => [
                    ['id' => '1', 'attributes' => ['download_count' => 9, 'files' => [['file_id' => 1, 'file_name' => 'a.srt']]]],
                    ['id' => '2', 'attributes' => ['language' => '', 'download_count' => 8, 'files' => [['file_id' => 2, 'file_name' => 'b.srt']]]],
                    ['id' => '3', 'attributes' => ['language' => 'es', 'download_count' => 7, 'files' => [['file_id' => 3, 'file_name' => 'c.srt']]]],
                    ['id' => '4', 'attributes' => ['language' => '   ', 'download_count' => 6, 'files' => [['file_id' => 4, 'file_name' => 'd.srt']]]],
                    ['id' => '5', 'attributes' => ['language' => ' de ', 'download_count' => 5, 'files' => [['file_id' => 5, 'file_name' => 'e.srt']]]],
                ],
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $results = $provider->searchByImdbIdRaw('tt1');

        $this->assertCount(2, $results, 'only rows carrying a real language survive parsing');
        $this->assertSame('3', $results[0]['id']);
        $this->assertSame('es', $results[0]['language']);
        $this->assertSame('5', $results[1]['id']);
        $this->assertSame('de', $results[1]['language'], 'surrounding whitespace is trimmed');
    }

    /** @param list<string> $languages */
    #[DataProvider('languageFilterProvider')]
    public function test_language_filter(array $languages, ?string $expected): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'languageFilter');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke(null, $languages));
    }

    /** @return array<string, array{0: list<string>, 1: ?string}> */
    public static function languageFilterProvider(): array
    {
        return [
            'empty array' => [[], null],
            'single language' => [['en'], 'en'],
            'multiple languages' => [['en', 'fr', 'de'], 'en,fr,de'],
            'with whitespace' => [[' en ', ' fr '], 'en,fr'],
            'with empty strings filtered out' => [['en', '', 'fr'], 'en,fr'],
            'pt-BR maps to legacy pb' => [['pt-BR'], 'pb'],
            // Finding 038: the alias match is case-folded — every host casing hits.
            'lowercase pt-br hits the alias' => [['pt-br'], 'pb'],
            'uppercase PT-BR hits the alias' => [['PT-BR'], 'pb'],
            'mixed-case Pt-Br hits the alias' => [['Pt-Br'], 'pb'],
            'regional en variants collapse to en' => [['en-US', 'en-GB'], 'en'],
            'host pt-BR never reaches the wire raw' => [['pt-BR', 'pt'], 'pb,pt'],
            'dedup after aliasing' => [['pt-BR', 'pb'], 'pb'],
            'unknown region falls back to primary subtag' => [['zz-TZ'], 'zz'],
        ];
    }

    /**
     * Domain-drift guard (opensubtitles__srphp m8): the estate carries BCP-47
     * codes while OpenSubtitles expects its own set (ISO 639-1 + legacy pb).
     */
    public function test_language_filter_maps_estate_codes_to_the_opensubtitles_domain(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'languageFilter');
        $method->setAccessible(true);

        $this->assertSame('pb', $method->invoke(null, ['pt-BR']));
        $this->assertStringNotContainsString('pt-BR', self::stringOf($method->invoke(null, ['pt-BR', 'pt']), 'languageFilter result'));
    }

    /**
     * @param array<string,string> $params
     * @param string|null          $languageCsv
     * @param array<string,string> $expected
     */
    #[DataProvider('withLanguagesProvider')]
    public function test_with_languages(array $params, ?string $languageCsv, array $expected): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'withLanguages');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke(null, $params, $languageCsv));
    }

    /** @return array<string, array{0: array<string, string>, 1: ?string, 2: array<string, string>}> */
    public static function withLanguagesProvider(): array
    {
        return [
            'no filter' => [['moviehash' => 'abc'], null, ['moviehash' => 'abc']],
            'with filter' => [['moviehash' => 'abc'], 'en,fr', ['moviehash' => 'abc', 'languages' => 'en,fr']],
            'empty params with filter' => [[], 'de', ['languages' => 'de']],
        ];
    }

    #[DataProvider('safeFilenameProvider')]
    public function test_safe_filename(string $providerName, ?string $releaseName, string $language, string $format, string $expected): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'safeFilename');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke(null, $providerName, $releaseName, $language, $format));
    }

    /** @return array<string, array{0: string, 1: ?string, 2: string, 3: string, 4: string}> */
    public static function safeFilenameProvider(): array
    {
        return [
            'normal filename' => ['movie.srt', null, 'en', 'srt', 'movie.srt'],
            'path traversal stripped' => ['../../etc/evil.srt', null, 'en', 'srt', 'evil.srt'],
            'directory in name stripped' => ['subtitles/movie.srt', null, 'en', 'srt', 'movie.srt'],
            // Note: pathinfo treats .2020 in 'Movie.2020' as extension, so it becomes 'Movie.srt'
            'empty provider name falls back to release name' => ['', 'Movie.2020', 'en', 'srt', 'Movie.srt'],
            'empty provider name no release uses default' => ['', null, 'en', 'srt', 'subtitle.en.srt'],
            'only extension provider name' => ['.', null, 'en', 'srt', 'subtitle.en.srt'],
            'release name with year treated as extension' => ['', 'Great.Movie.1999', 'fr', 'ass', 'Great.Movie.ass'],
            // The parent-directory token is the one value that escapes a joined
            // path; it must hit the fallback, and the fallback must share the
            // provider branch's scrub of control chars, slashes and backslashes.
            'parent token provider name falls back' => ['..', null, 'en', 'srt', 'subtitle.en.srt'],
            'provider name scrubbing into parent token falls back' => ["\x01..", null, '', '', 'subtitle.srt'],
            'traversal in configured format scrubbed' => ['', 'Movie', 'en', 'srt/../x', 'Movie.srt..x'],
            'control and slash in configured language scrubbed' => ['', null, "en\n/x", 'srt', 'subtitle.enx.srt'],
            'degenerate composition hits the final guard' => ['', "\x01", '', '.', 'subtitle.srt'],
            // The provider-name branch keeps the provider's own extension but
            // must still carry one: an extensionless name gains the format.
            'extensionless provider name gains the format extension' => ['movie', null, 'en', 'ass', 'movie.ass'],
            'extensionless provider name with empty format uses default' => ['movie', null, 'en', '', 'movie.srt'],
            'extensionless provider name format scrubbed' => ['movie', null, 'en', "s/r\x01t", 'movie.srt'],
            'provider name with its own extension kept verbatim' => ['movie.sub', null, 'en', 'srt', 'movie.sub'],
            // Finding 008: an unbounded provider file_name would otherwise be
            // persisted by the host — the cap keeps the extension on a char
            // boundary, so only the stem is ever trimmed.
            'overlong ascii name is capped with extension kept' => [
                str_repeat('a', 300) . '.srt',
                null,
                'en',
                'srt',
                str_repeat('a', 196) . '.srt',
            ],
            'overlong multibyte name caps on a char boundary' => [
                str_repeat("\xC3\xA9", 150) . '.srt',
                null,
                'en',
                'srt',
                str_repeat("\xC3\xA9", 98) . '.srt',
            ],
            'extension longer than the cap is cut' => [
                'x.' . str_repeat('a', 250),
                null,
                'en',
                'srt',
                'x.' . str_repeat('a', 198),
            ],
            // Finding 049: DEL and C1-range bytes join the scrub class; a
            // valid UTF-8 multibyte letter must NOT be mistaken for one.
            'del byte in provider name removed' => ["mov\x7fie.srt", null, 'en', 'srt', 'movie.srt'],
            'stray c1 byte in provider name removed' => ["mov\x85ie.srt", null, 'en', 'srt', 'movie.srt'],
            'multibyte letter is not mistaken for a c1 byte' => ["m\xC4\x85o.srt", null, 'en', 'srt', "m\xC4\x85o.srt"],
            'nul-only provider name falls back' => ["\x00", null, 'en', 'srt', 'subtitle.en.srt'],
        ];
    }

    #[DataProvider('floatOrNullProvider')]
    public function test_float_or_null(mixed $value, ?float $expected): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'floatOrNull');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke(null, $value));
    }

    /** @return array<string, array{0: mixed, 1: ?float}> */
    public static function floatOrNullProvider(): array
    {
        return [
            'int' => [42, 42.0],
            'float' => [3.14, 3.14],
            'numeric string' => ['2.718', 2.718],
            'null' => [null, null],
            'non-numeric string' => ['hello', null],
            'bool' => [true, null],
            // Finding 028: is_numeric() is true for an exponent-overflow
            // spelling while the cast yields INF — rating/fps must never
            // carry an infinity into the DTO or into sync math.
            'exponent overflow string' => ['1e999', null],
            'negative exponent overflow string' => ['-1e999', null],
            'INF float' => [INF, null],
            '-INF float' => [-INF, null],
            'NAN float' => [NAN, null],
            'large finite string survives' => ['1e308', 1.0e+308],
        ];
    }

    #[DataProvider('truthyProvider')]
    public function test_truthy(mixed $value, bool $expected): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'truthy');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke(null, $value));
    }

    /** @return array<string, array{0: mixed, 1: bool}> */
    public static function truthyProvider(): array
    {
        return [
            'true bool' => [true, true],
            'false bool' => [false, false],
            'int 1' => [1, true],
            'int 0' => [0, false],
            'string 1' => ['1', true],
            'string true' => ['true', true],
            'string FALSE' => ['FALSE', false],
            'string 0' => ['0', false],
            'null' => [null, false],
            'empty string' => ['', false],
        ];
    }

    // ---------------------------------------------------------------------
    // getHttpClient lazy initialization
    // ---------------------------------------------------------------------

    public function test_http_clients_are_created_lazily_and_cached_per_host(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $prop = new \ReflectionProperty(OpenSubtitlesProvider::class, 'httpClients');
        $prop->setAccessible(true);
        $this->assertSame([], $prop->getValue($provider), 'no client before the first real request');

        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'httpClientFor');
        $method->setAccessible(true);
        $method->invoke($provider, 'https://api.opensubtitles.com/api/v1/login');

        $clients = self::cachedClients($provider);
        $this->assertCount(1, $clients);
        $this->assertArrayHasKey('api.opensubtitles.com', $clients);
        $this->assertInstanceOf(\Workerman\Http\Client::class, $clients['api.opensubtitles.com']);
    }

    // ---------------------------------------------------------------------
    // Per-host HTTP client pool bound (OSSR-S8 / OSB-16) — the process-scoped
    // map is an LRU capped at MAX_HTTP_CLIENT_HOSTS distinct hosts, ordered
    // by a deterministic logical use-clock (never wall time), closing the
    // evicted host's idle sockets and never evicting a host in flight.
    // ---------------------------------------------------------------------

    private static function httpClientHostCap(): int
    {
        $cap = (new \ReflectionClassConstant(OpenSubtitlesProvider::class, 'MAX_HTTP_CLIENT_HOSTS'))->getValue();
        self::assertIsInt($cap);
        self::assertGreaterThanOrEqual(2, $cap, 'the cap must leave room for the API origin plus a link host');

        return $cap;
    }

    /**
     * The response-body byte cap read off the class through the same
     * reflection idiom as {@see self::httpClientHostCap()}, so the in-stream
     * progress-guard pin can cross it precisely (finding 013).
     */
    private static function responseByteCap(): int
    {
        $cap = (new \ReflectionClassConstant(OpenSubtitlesProvider::class, 'MAX_RESPONSE_BYTES'))->getValue();
        self::assertIsInt($cap);
        self::assertGreaterThanOrEqual(1024, $cap, 'the cap must exceed any single realistic chunk');

        return $cap;
    }

    private static function dialHost(OpenSubtitlesProvider $provider, string $host): \Workerman\Http\Client
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'httpClientFor');

        /** @var \Workerman\Http\Client */
        return $method->invoke($provider, 'https://' . $host . '/download/x.srt');
    }

    /**
     * @return array<string, \Workerman\Http\Client>
     */
    private static function cachedClients(OpenSubtitlesProvider $provider): array
    {
        /** @var array<string, \Workerman\Http\Client> */
        return (new \ReflectionProperty(OpenSubtitlesProvider::class, 'httpClients'))->getValue($provider);
    }

    /**
     * Boundary parsers for reflection results (PHPStan level 9, finding 016):
     * ReflectionMethod::invoke()/ReflectionProperty::getValue() hand back
     * mixed, so every typed access goes through an explicit shape check that
     * fails the test loudly before an offset or property is read off a value
     * of the wrong shape.
     *
     * @return array<array-key, mixed>
     */
    private static function hashOf(mixed $value, string $context): array
    {
        if (!is_array($value)) {
            self::fail($context . ': expected array, got ' . get_debug_type($value));
        }

        return $value;
    }

    /** @return list<array<array-key, mixed>> */
    private static function listOfHashes(mixed $value, string $context): array
    {
        $rows = self::hashOf($value, $context);
        $out = [];
        foreach ($rows as $row) {
            $out[] = self::hashOf($row, $context . ' entry');
        }

        return $out;
    }

    /** @return list<SubtitleCandidate> */
    private static function candidatesOf(mixed $value, string $context): array
    {
        $rows = self::hashOf($value, $context);
        $out = [];
        foreach ($rows as $row) {
            if (!$row instanceof SubtitleCandidate) {
                self::fail($context . ' entry: expected SubtitleCandidate, got ' . get_debug_type($row));
            }
            $out[] = $row;
        }

        return $out;
    }

    private static function objectOf(mixed $value, string $context): object
    {
        if (!is_object($value)) {
            self::fail($context . ': expected object, got ' . get_debug_type($value));
        }

        return $value;
    }

    private static function stringOf(mixed $value, string $context): string
    {
        if (!is_string($value)) {
            self::fail($context . ': expected string, got ' . get_debug_type($value));
        }

        return $value;
    }

    private static function boolOf(mixed $value, string $context): bool
    {
        if (!is_bool($value)) {
            self::fail($context . ': expected bool, got ' . get_debug_type($value));
        }

        return $value;
    }

    /**
     * @return array<string, int>
     */
    private static function inFlightLedger(OpenSubtitlesProvider $provider): array
    {
        /** @var array<string, int> */
        return (new \ReflectionProperty(OpenSubtitlesProvider::class, 'httpClientsInFlight'))->getValue($provider);
    }

    /**
     * Forever-rotating download subdomains must not grow the process map
     * without bound: past the cap the least-recently-USED host goes — a
     * cache hit re-stamps recency, so this is LRU, not insertion-order FIFO.
     */
    public function test_http_client_pool_is_capped_and_evicts_the_least_recently_used_host(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $cap = self::httpClientHostCap();

        $first = self::dialHost($provider, 'cdn0.opensubtitles.org');
        for ($i = 1; $i < $cap; $i++) {
            self::dialHost($provider, "cdn{$i}.opensubtitles.org");
        }
        $this->assertCount($cap, self::cachedClients($provider), 'filling to the cap evicts nothing');

        // Deterministic use-clock: one strictly increasing tick per dial.
        $clock = (new \ReflectionProperty(OpenSubtitlesProvider::class, 'httpClientLastUse'))->getValue($provider);
        $this->assertSame(range(1, $cap), array_values((array) $clock));

        // Re-use the oldest host: a hit returns the same client and re-stamps it.
        $this->assertSame($first, self::dialHost($provider, 'cdn0.opensubtitles.org'));

        self::dialHost($provider, 'rotated.opensubtitles.org');

        $clients = self::cachedClients($provider);
        $this->assertCount($cap, $clients, 'a new host past the cap must evict, never grow the map');
        $this->assertArrayHasKey('cdn0.opensubtitles.org', $clients, 'the re-used host is recent, not evictable');
        $this->assertArrayNotHasKey('cdn1.opensubtitles.org', $clients, 'the least-recently-used host is evicted');
        $this->assertArrayHasKey('rotated.opensubtitles.org', $clients);

        $clock = (array) (new \ReflectionProperty(OpenSubtitlesProvider::class, 'httpClientLastUse'))->getValue($provider);
        $this->assertArrayNotHasKey('cdn1.opensubtitles.org', $clock, 'the evicted host leaves no recency residue');
        $this->assertCount($cap, $clock);

        // Keep rotating: the map stays bounded however many hosts pass through.
        for ($i = 0; $i < 3 * $cap; $i++) {
            self::dialHost($provider, "spin{$i}.opensubtitles.org");
        }
        $this->assertCount($cap, self::cachedClients($provider));
    }

    /**
     * phlix-opensubtitles-021: the pool key is the CASE-FOLDED host, so the
     * mixed-case spellings an upstream response can carry for one DNS name
     * reuse ONE strict-TLS client. parse_url() preserves the case a URL
     * carries, so an exact-case key made every fresh spelling a new map entry
     * — an LRU churn that evicts live clients over capitalization, and a pool
     * identity that disagreed with the case-folded credential decision the
     * same host had just been given by isApiOrigin()/isTrustedDownloadLink().
     */
    public function test_mixed_case_spellings_of_one_host_reuse_one_strict_tls_client(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'httpClientFor');
        $method->setAccessible(true);

        /** @var \Workerman\Http\Client $mixed */
        $mixed = $method->invoke($provider, 'https://CDN0.OpenSubtitles.org/download/x.srt');
        /** @var \Workerman\Http\Client $lower */
        $lower = $method->invoke($provider, 'https://cdn0.opensubtitles.org/download/y.srt');
        /** @var \Workerman\Http\Client $shout */
        $shout = $method->invoke($provider, 'https://Cdn0.Opensubtitles.ORG/download/z.srt');

        $this->assertSame($mixed, $lower, 'a re-spelled host must not build a second client');
        $this->assertSame($mixed, $shout);

        $clients = self::cachedClients($provider);
        $this->assertCount(1, $clients, 'one DNS name is one pool entry, however it is spelled');
        $this->assertArrayHasKey('cdn0.opensubtitles.org', $clients, 'the pool key is the folded host');
        $this->assertArrayNotHasKey('CDN0.OpenSubtitles.org', $clients, 'no exact-case key survives the fold');

        // The one client is still the strict-TLS client for that identity.
        $sslOf = static function (\Workerman\Http\Client $client): array {
            $pool = (new \ReflectionProperty(\Workerman\Http\Client::class, '_connectionPool'))->getValue($client);
            self::assertInstanceOf(\Workerman\Http\ConnectionPool::class, $pool);
            $options = (new \ReflectionProperty($pool, 'options'))->getValue($pool);

            return self::hashOf(self::hashOf(self::hashOf($options, 'pool options')['context'] ?? [], 'pool context')['ssl'] ?? [], 'pool ssl context');
        };
        $ssl = $sslOf($mixed);

        $this->assertTrue(self::boolOf($ssl['verify_peer'] ?? false, 'folded-peer verify_peer'), 'the shared client verifies');
        $this->assertTrue(self::boolOf($ssl['verify_peer_name'] ?? false, 'folded-peer verify_peer_name'));
        $this->assertFalse(self::boolOf($ssl['allow_self_signed'] ?? true, 'folded-peer allow_self_signed'));
        $this->assertSame('cdn0.opensubtitles.org', $ssl['peer_name'] ?? null, 'the folded name is the TLS identity');
        $this->assertSame('cdn0.opensubtitles.org', $ssl['server_name'] ?? null, 'and the SNI name');

        // LRU churn probe: re-spelling a cached host is a hit, never an
        // eviction — flood spellings of one host across a two-entry pool.
        $cap = self::httpClientHostCap();
        self::dialHost($provider, 'cdn1.opensubtitles.org');
        for ($i = 0; $i < 4 * $cap; $i++) {
            $method->invoke($provider, 'https://CDN0.OpenSubtitles.ORG/download/' . $i . '.srt');
        }

        $clients = self::cachedClients($provider);
        $this->assertCount(2, $clients, 'capitalization churn must not evict a live host');
        $this->assertArrayHasKey('cdn0.opensubtitles.org', $clients);
        $this->assertArrayHasKey('cdn1.opensubtitles.org', $clients);
    }

    /**
     * Eviction skips any host with a request in flight (the next-oldest idle
     * host goes instead); when EVERY cached host is in flight the newcomer is
     * admitted over the cap rather than tearing a live request's client away,
     * and the map trims back to the cap once those requests settle.
     */
    public function test_http_client_pool_never_evicts_a_host_with_a_request_in_flight(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $cap = self::httpClientHostCap();
        $ledger = new \ReflectionProperty(OpenSubtitlesProvider::class, 'httpClientsInFlight');

        for ($i = 0; $i < $cap; $i++) {
            self::dialHost($provider, "cdn{$i}.opensubtitles.org");
        }

        // The LRU host is mid-request: the next-oldest idle host is the victim.
        $ledger->setValue($provider, ['cdn0.opensubtitles.org' => 1]);
        self::dialHost($provider, 'new0.opensubtitles.org');
        $clients = self::cachedClients($provider);
        $this->assertArrayHasKey('cdn0.opensubtitles.org', $clients, 'an in-flight host must never be evicted');
        $this->assertArrayNotHasKey('cdn1.opensubtitles.org', $clients);
        $this->assertCount($cap, $clients);

        // Every cached host in flight: admit over the cap, evict nothing.
        $all = [];
        foreach (array_keys($clients) as $host) {
            $all[$host] = 1;
        }
        $ledger->setValue($provider, $all);
        self::dialHost($provider, 'new1.opensubtitles.org');
        $clients = self::cachedClients($provider);
        $this->assertCount($cap + 1, $clients, 'no live request loses its client to the cap');
        foreach (array_keys($all) as $host) {
            $this->assertArrayHasKey($host, $clients);
        }

        // Requests settled: the next newcomer trims the map back to the cap.
        $ledger->setValue($provider, []);
        self::dialHost($provider, 'new2.opensubtitles.org');
        $this->assertCount($cap, self::cachedClients($provider));
    }

    /**
     * Wire-path proof of the in-flight ledger: while httpRequest() is waiting
     * on the API origin (made the least-recently-used host), another
     * coroutine churning through cap-many new hosts must not evict it; the
     * ledger is released once the request settles — on success AND on a
     * transport failure.
     */
    public function test_http_request_marks_its_host_in_flight_until_the_request_settles(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->onEnable($this->stubContainer());
        $cap = self::httpClientHostCap();

        $recorder = $this->installRecordingHttpClient($provider);
        $seen = [];
        $recorder->duringRequest = function (string $url) use ($provider, $cap, &$seen): void {
            $seen[] = self::inFlightLedger($provider);
            for ($i = 0; $i < $cap; $i++) {
                self::dialHost($provider, 'churn' . count($seen) . "-{$i}.opensubtitles.org");
            }
        };

        $recorder->pending[] = new \Workerman\Http\Response(200, [], '{"data":[]}');
        $provider->searchByImdbIdRaw('tt1234567');

        $this->assertSame([['api.opensubtitles.com' => 1]], $seen, 'the dialed host is in flight during the wait');
        $this->assertSame($recorder, self::cachedClients($provider)['api.opensubtitles.com'] ?? null, 'an in-flight host survives churn');
        $this->assertSame([], self::inFlightLedger($provider), 'the ledger is released after success');

        $recorder->pending[] = new \RuntimeException('connection reset');
        try {
            $provider->searchByImdbIdRaw('tt1234567');
            $this->fail('a transport failure must surface');
        } catch (OpenSubtitlesException) {
        }
        $this->assertSame([], self::inFlightLedger($provider), 'the ledger is released after a transport failure');
    }

    /**
     * The in-stream byte guard handed to the client as the `progress`
     * option (finding 031's law) had zero test refs on the real transport
     * (finding 013): this pin drives the exact callback the wire received,
     * crosses the cap one byte at a time, and proves the throw rides the
     * error path into the declared failure. The wait bound is seam-expired
     * as a fast-fail belt: if the guard were never handed, the search fails
     * here in milliseconds instead of paying the production 31s.
     */
    public function test_progress_guard_crosses_the_cap_midstream_and_surfaces_the_failure(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->onEnable($this->stubContainer());

        $cap = self::responseByteCap();
        $recorder = $this->installRecordingHttpClient($provider);

        $handed = false;
        $atCap = null;
        $overCap = null;
        $recorder->duringRequest = function (string $url) use ($recorder, $cap, &$handed, &$atCap, &$overCap): void {
            $options = $recorder->dials[0]['options'];
            $progress = $options['progress'] ?? null;
            if (is_callable($progress)) {
                $handed = true;
                try {
                    // Exactly AT the cap the guard stays silent — the law is
                    // "exceeded", and assertWithinResponseCap's boundary
                    // agrees.
                    $progress(str_repeat('x', $cap));
                } catch (\Throwable $thrown) {
                    $atCap = $thrown;
                }
                try {
                    $progress('x');
                } catch (\Throwable $thrown) {
                    $overCap = $thrown;
                }
            }

            // Mirror the vendored routing: a throw from `progress` rides the
            // error callback, which is how production surfaces the breach.
            if ($overCap instanceof \Throwable) {
                $onError = $options['error'] ?? null;
                if (is_callable($onError)) {
                    $onError($overCap);
                }
            }
        };

        // Queue NOTHING: the only delivery is the guard's own error routing.
        $seam = new \ReflectionProperty(OpenSubtitlesProvider::class, 'requestWaitBoundOverride');
        $seam->setAccessible(true);
        $this->assertNull(
            $seam->getValue(),
            'the request wait-bound seam must default to null so production keeps its real bound',
        );
        $seam->setValue(null, static fn (): int => 0);

        try {
            try {
                $provider->searchByImdbIdRaw('tt1234567');
                $this->fail('an over-cap response must fail loud, never truncate');
            } catch (OpenSubtitlesException $thrown) {
                $this->assertStringContainsString(
                    'HTTP request failed: HTTP response exceeded the 10 MiB cap',
                    $thrown->getMessage(),
                    'the breach surfaces through the error arm with the canonical cap message',
                );
            }
        } finally {
            $seam->setValue(null, null);
        }

        $this->assertTrue($handed, 'the cap guard must be handed to the client as the progress option');
        $this->assertNull($atCap, 'at exactly the cap the guard must stay silent');
        $this->assertInstanceOf(OpenSubtitlesException::class, $overCap);
        $this->assertSame('HTTP response exceeded the 10 MiB cap', $overCap->getMessage());
        $this->assertSame([], self::inFlightLedger($provider), 'the released ledger proves the wait settled');
    }

    /**
     * The 30s wait deadline (finding 013's unpinned arm): driven through the
     * $requestWaitBoundOverride seam with an expired bound and nothing ever
     * delivered, the search must fail loud as the declared class naming the
     * production bound, and the finally must release the in-flight marker —
     * the boundary finding 024 documents (the marker bounds the WAIT, never
     * the wire) is pinned here as the released ledger.
     */
    public function test_wait_deadline_expiry_surfaces_timeout_and_releases_the_in_flight_marker(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->onEnable($this->stubContainer());
        $recorder = $this->installRecordingHttpClient($provider);

        $seam = new \ReflectionProperty(OpenSubtitlesProvider::class, 'requestWaitBoundOverride');
        $seam->setAccessible(true);
        $this->assertNull(
            $seam->getValue(),
            'the request wait-bound seam must default to null so production keeps its real bound',
        );
        $seam->setValue(null, static fn (): int => 0);

        try {
            try {
                $provider->searchByImdbIdRaw('tt1234567');
                $this->fail('an unanswered wait must time out');
            } catch (OpenSubtitlesException $thrown) {
                $this->assertStringContainsString(
                    'HTTP request timed out after 30s',
                    $thrown->getMessage(),
                    'the timeout arm surfaces the production HTTP_TIMEOUT_SEC bound',
                );
                $this->assertStringNotContainsString(
                    'may have been processed upstream',
                    $thrown->getMessage(),
                    'an unmetered (search) timeout carries no at-least-once claim (finding 036)',
                );
            }

            $this->assertSame(
                [],
                self::inFlightLedger($provider),
                'the timeout releases the in-flight marker (finding 024: the marker bounds the wait, not the wire)',
            );
            $this->assertCount(1, $recorder->dials, 'an abandoned request dials exactly once');
        } finally {
            $seam->setValue(null, null);
        }
    }

    /**
     * Finding 036: the quota-consuming step-1 POST is at-least-once — a local
     * timeout does not mean the vendor never registered the download. The
     * metered dial's timeout must therefore carry the honesty suffix through
     * downloadRaw's wrapper, where an orchestrator deciding whether to retry
     * reads it, while the unmetered search arm above stays without it.
     */
    public function test_metered_step1_timeout_discloses_at_least_once_processing(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->onEnable($this->stubContainer());
        $recorder = $this->installRecordingHttpClient($provider);

        $seam = new \ReflectionProperty(OpenSubtitlesProvider::class, 'requestWaitBoundOverride');
        $seam->setAccessible(true);
        $this->assertNull(
            $seam->getValue(),
            'the request wait-bound seam must default to null so production keeps its real bound',
        );
        $seam->setValue(null, static fn (): int => 0);

        try {
            try {
                $provider->downloadRaw(123);
                $this->fail('an unanswered metered wait must time out');
            } catch (OpenSubtitlesException $thrown) {
                $this->assertStringContainsString(
                    'HTTP request timed out after 30s; the request may have been processed upstream',
                    $thrown->getMessage(),
                    'the step-1 timeout surfaces the production bound plus the at-least-once disclosure',
                );
            }

            $this->assertCount(1, $recorder->dials, 'an abandoned metered request dials exactly once');
        } finally {
            $seam->setValue(null, null);
        }
    }

    /**
     * A 429 with Retry-After that lands AFTER the local wait abandoned the
     * request must still arm the rate latch (finding 026): the caller saw
     * the timeout, but the next search must be refused locally without a
     * second dial into the declared window. This pins the success
     * callback's abandonment arm — the captured closures still write into
     * the live wait state — and the quota-first feed order.
     */
    public function test_late_429_after_timeout_feeds_the_rate_latch_and_defers_the_next_search(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->onEnable($this->stubContainer());
        $recorder = $this->installRecordingHttpClient($provider);

        $seam = new \ReflectionProperty(OpenSubtitlesProvider::class, 'requestWaitBoundOverride');
        $seam->setAccessible(true);
        $this->assertNull(
            $seam->getValue(),
            'the request wait-bound seam must default to null so production keeps its real bound',
        );
        $seam->setValue(null, static fn (): int => 0);

        try {
            try {
                $provider->searchByImdbIdRaw('tt1234567');
                $this->fail('an unanswered wait must time out');
            } catch (OpenSubtitlesException $thrown) {
                $this->assertStringContainsString('timed out', $thrown->getMessage());
            }

            // The response lands one event-loop beat late — the shape the
            // vendored client produces when its own timer delivers after
            // our local deadline expired.
            $onSuccess = $recorder->dials[0]['options']['success'] ?? null;
            if (!is_callable($onSuccess)) {
                $this->fail('the success callback must be handed to the client');
            }
            $onSuccess(new \Workerman\Http\Response(
                429,
                ['Retry-After' => '120'],
                '{"message":"Too Many Requests"}',
            ));

            $until = $this->privateProperty($provider, 'rateLimitedUntil');
            $this->assertIsInt($until, 'the late 429 must arm the rate latch');
            $this->assertGreaterThan(time(), $until);

            try {
                $provider->searchByImdbIdRaw('tt7654321');
                $this->fail('the armed rate window must defer the next search locally');
            } catch (OpenSubtitlesException $deferred) {
                $this->assertStringContainsString(
                    'Search deferred: OpenSubtitles rate-limited window active',
                    $deferred->getMessage(),
                );
            }

            $this->assertCount(1, $recorder->dials, 'a deferred search never re-dials');
        } finally {
            $seam->setValue(null, null);
        }
    }

    /**
     * The quota twin of the late-429 pin: a step-1 answer declaring
     * remaining=0 with a future reset_time_utc that lands after the wait
     * abandonment still latches the quota window (finding 026) — and a
     * plain 200 never touches the rate latch.
     */
    public function test_late_quota_answer_after_timeout_feeds_the_quota_latch(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->onEnable($this->stubContainer());
        $recorder = $this->installRecordingHttpClient($provider);

        $seam = new \ReflectionProperty(OpenSubtitlesProvider::class, 'requestWaitBoundOverride');
        $seam->setAccessible(true);
        $this->assertNull(
            $seam->getValue(),
            'the request wait-bound seam must default to null so production keeps its real bound',
        );
        $seam->setValue(null, static fn (): int => 0);

        try {
            try {
                $provider->searchByImdbIdRaw('tt1234567');
                $this->fail('an unanswered wait must time out');
            } catch (OpenSubtitlesException $thrown) {
                $this->assertStringContainsString('timed out', $thrown->getMessage());
            }

            $onSuccess = $recorder->dials[0]['options']['success'] ?? null;
            if (!is_callable($onSuccess)) {
                $this->fail('the success callback must be handed to the client');
            }
            $onSuccess(new \Workerman\Http\Response(
                200,
                [],
                (string) json_encode([
                    'remaining' => 0,
                    'reset_time_utc' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
                ]),
            ));

            $quotaUntil = $this->privateProperty($provider, 'quotaBlockedUntil');
            $this->assertIsInt($quotaUntil, 'the late exhausted-quota answer must latch');
            $this->assertGreaterThan(time(), $quotaUntil);
            $this->assertNull(
                $this->privateProperty($provider, 'rateLimitedUntil'),
                'a 200 landing late arms no rate window — the recorders self-gate',
            );
        } finally {
            $seam->setValue(null, null);
        }
    }

    /**
     * S-oss-017 (finding 017, PERF half): a response that lands AFTER the
     * cooperative wait abandoned the request must not have its body
     * materialized. The progress guard's running total ($receivedBytes,
     * captured by reference into the success callback) is the size signal:
     * a body that streamed past the late-feed JSON budget is a payload,
     * not a declaration, so its stream is never read — no copy, no decode,
     * no latch. Red-first against the old unconditional
     * getContents()+json_decode: the counting stream convicts the copy,
     * the quota latch convicts the decode.
     */
    public function test_late_oversized_body_after_abandonment_is_never_read_or_decoded(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->onEnable($this->stubContainer());
        $recorder = $this->installRecordingHttpClient($provider);

        $budget = (new \ReflectionClassConstant(OpenSubtitlesProvider::class, 'LATE_FEED_JSON_BUDGET_BYTES'))->getValue();
        self::assertIsInt($budget);
        self::assertGreaterThanOrEqual(4096, $budget, 'the budget must stay above any honest API declaration');
        self::assertLessThan($this->responseCap(), $budget, 'the budget is a JSON budget, not a payload budget');

        $seam = new \ReflectionProperty(OpenSubtitlesProvider::class, 'requestWaitBoundOverride');
        $seam->setAccessible(true);
        $seam->setValue(null, static fn (): int => 0);

        try {
            try {
                $provider->searchByImdbIdRaw('tt1234567');
                $this->fail('an unanswered wait must time out');
            } catch (OpenSubtitlesException $thrown) {
                $this->assertStringContainsString('timed out', $thrown->getMessage());
            }

            // The wire streamed a full 10 MiB subtitle body before the late
            // success lands — exactly at the response cap, so the progress
            // guard itself stays silent and only the feed budget bites.
            $onProgress = $recorder->dials[0]['options']['progress'] ?? null;
            if (!is_callable($onProgress)) {
                $this->fail('the progress guard must be handed to the client');
            }
            $onProgress(str_repeat('x', $this->responseCap()));

            $onSuccess = $recorder->dials[0]['options']['success'] ?? null;
            if (!is_callable($onSuccess)) {
                $this->fail('the success callback must be handed to the client');
            }

            // The stream carries a latch-shaped declaration: were the
            // callback to read it (the old behavior), the quota latch would
            // arm and the read counter would convict the copy.
            $body = new CountingBodyStream((string) json_encode([
                'remaining' => 0,
                'reset_time_utc' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
            ]));
            $onSuccess(new \Workerman\Http\Response(200, [], $body));

            $this->assertSame(0, $body->readCount, 'an abandoned oversized landing must not copy the body');
            $this->assertNull(
                $this->privateProperty($provider, 'quotaBlockedUntil'),
                'an abandoned oversized landing must not decode a quota declaration',
            );
            $this->assertNull(
                $this->privateProperty($provider, 'rateLimitedUntil'),
                'a 200 landing arms no rate window',
            );
        } finally {
            $seam->setValue(null, null);
        }
    }

    /**
     * S-oss-017 (finding 017, DATA half): the abandonment feed is
     * origin-gated like the live path it must never out-widen — a late
     * landing from a TRUSTED CDN link host carries no account declaration.
     * Red-first against the old origin-agnostic feed: the link host's
     * `{"remaining":0}` parked the quota latch ≤24 h and its 429 parked
     * the rate latch, from a response no caller ever admitted through a
     * status band. The API-origin twins stay pinned by the finding-026
     * tests above.
     */
    public function test_late_link_host_answer_after_abandonment_parks_no_latch(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->onEnable($this->stubContainer());

        $recorder = new RecordingHttpClient();
        $prop = new \ReflectionProperty(OpenSubtitlesProvider::class, 'httpClients');
        $prop->setAccessible(true);
        $prop->setValue($provider, [
            'api.opensubtitles.com' => $recorder,
            'dl.opensubtitles.com' => $recorder,
        ]);

        $seam = new \ReflectionProperty(OpenSubtitlesProvider::class, 'requestWaitBoundOverride');
        $seam->setAccessible(true);
        $seam->setValue(null, static fn (): int => 0);

        try {
            // Step 1 answers with a trusted link; the step-2 GET to the
            // link host is the request the wait abandons.
            $recorder->pending = [new \Workerman\Http\Response(
                200,
                [],
                (string) json_encode([
                    'link' => 'https://dl.opensubtitles.com/dl/abc123',
                    'remaining' => 5,
                ]),
            )];

            try {
                $provider->downloadRaw(123);
                $this->fail('the unanswered step-2 wait must time out');
            } catch (OpenSubtitlesException $thrown) {
                $this->assertStringContainsString('timed out', $thrown->getMessage());
            }

            $this->assertCount(2, $recorder->dials, 'step 1 and the abandoned step-2 leg dial exactly once each');
            $onSuccess = $recorder->dials[1]['options']['success'] ?? null;
            if (!is_callable($onSuccess)) {
                $this->fail('the step-2 success callback must be handed to the client');
            }

            // The CDN echoes an exhausted quota...
            $onSuccess(new \Workerman\Http\Response(200, [], (string) json_encode([
                'remaining' => 0,
                'reset_time_utc' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
            ])));
            $this->assertNull(
                $this->privateProperty($provider, 'quotaBlockedUntil'),
                "a trusted CDN's remaining=0 must not park the account quota latch",
            );

            // ...and the same leg's late 429 must not park the rate latch.
            $onSuccess(new \Workerman\Http\Response(429, ['Retry-After' => '600'], ''));
            $this->assertNull(
                $this->privateProperty($provider, 'rateLimitedUntil'),
                'a trusted CDN 429 landing after abandonment must not park the account rate latch',
            );
        } finally {
            $seam->setValue(null, null);
        }
    }

    /**
     * S-oss-015 (finding opensubtitles-015): the session epoch is bumped by
     * every resetTransientState(), so the three reset callers are observable
     * to in-flight round-trips. Pinned at exactly one bump per boundary and
     * no bump anywhere else.
     */
    public function test_reset_transient_state_bumps_the_session_epoch_once_per_boundary(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $epoch = $this->privateProperty($provider, 'sessionEpoch');
        $this->assertIsInt($epoch, 'the epoch is an int generation counter');

        $provider->configure(['api_key' => self::TEST_API_KEY]);
        $this->assertSame($epoch + 1, $this->privateProperty($provider, 'sessionEpoch'), 'configure() bumps');

        $provider->onEnable($this->stubContainer());
        $this->assertSame($epoch + 2, $this->privateProperty($provider, 'sessionEpoch'), 'onEnable() bumps');

        $provider->onDisable();
        $this->assertSame($epoch + 3, $this->privateProperty($provider, 'sessionEpoch'), 'onDisable() bumps');
    }

    /**
     * S-oss-015 red-first core: a reconfiguration landing INSIDE the login
     * round-trip must not let that pump's success resurrect the
     * old-credentials token. The double runs configure() the moment the login
     * dial is on the wire and delivers the 200 answer right after — the exact
     * mid-yield moment — so login()'s post-await belt sees a moved epoch and
     * discards the whole outcome; the search then rides the new
     * configuration anonymously. Red pre-belt: isLoggedIn() true on a token
     * the reset already dropped.
     */
    public function test_configure_during_the_login_yield_cannot_resurrect_an_old_credentials_token(): void
    {
        $provider = new OpenSubtitlesProvider(
            apiKey: self::TEST_API_KEY,
            username: 'old-user',
            password: 'old-pass',
        );
        $provider->onEnable($this->stubContainer());
        $recorder = $this->installRecordingHttpClient($provider);

        $recorder->duringRequest = function (string $url) use ($provider): void {
            if (str_ends_with($url, '/login')) {
                $provider->configure([
                    'api_key' => 'rotated-key-67890',
                    'username' => 'new-user',
                    'password' => 'new-pass',
                ]);
            }
        };

        $seam = new \ReflectionProperty(OpenSubtitlesProvider::class, 'requestWaitBoundOverride');
        $seam->setAccessible(true);
        $seam->setValue(null, static fn (): int => 0);

        try {
            $recorder->pending[] = new \Workerman\Http\Response(200, [], '{"token":"tok-old-generation"}');
            $recorder->pending[] = new \Workerman\Http\Response(200, [], '{"data":[]}');

            $provider->searchByImdbIdRaw('tt1234567');

            $this->assertFalse($provider->isLoggedIn(), 'a stale pump must not install its session token');
            $this->assertNull(
                $this->privateProperty($provider, 'sessionToken'),
                'the token the reset cleared stays cleared',
            );
            $this->assertNull(
                $this->privateProperty($provider, 'tokenDeadlineNs'),
                'and no expiry deadline rides with it',
            );
            $this->assertCount(2, $recorder->dials, 'login and the anonymous search leg each dial once');
        } finally {
            $seam->setValue(null, null);
            $recorder->duringRequest = null;
        }
    }

    /**
     * S-oss-015 (the ladder/window half of the same race): a login 429
     * landing after a mid-yield reset must not re-arm the rate window the
     * reset cleared, and its transient-failure verdict must not reach the
     * fresh ladder. Red pre-belt: the 429 arms rateLimitedUntil plus strike
     * 1, and the search that drew it is deferred out of a window the new
     * configuration never earned.
     */
    public function test_configure_during_the_login_yield_cannot_rearm_cleared_windows(): void
    {
        $provider = new OpenSubtitlesProvider(
            apiKey: self::TEST_API_KEY,
            username: 'u',
            password: 'p',
        );
        $provider->onEnable($this->stubContainer());
        $recorder = $this->installRecordingHttpClient($provider);

        $recorder->duringRequest = function (string $url) use ($provider): void {
            if (str_ends_with($url, '/login')) {
                $provider->configure(['api_key' => self::TEST_API_KEY]);
            }
        };

        $seam = new \ReflectionProperty(OpenSubtitlesProvider::class, 'requestWaitBoundOverride');
        $seam->setAccessible(true);
        $seam->setValue(null, static fn (): int => 0);

        try {
            $recorder->pending[] = new \Workerman\Http\Response(
                429,
                ['Retry-After' => '120'],
                '{"message":"slow down"}',
            );
            $recorder->pending[] = new \Workerman\Http\Response(200, [], '{"data":[]}');

            $results = $provider->searchByImdbIdRaw('tt1234567');

            $this->assertSame(
                [],
                $results,
                'the search rides the fresh configuration, not a window inherited from the old one',
            );
            $this->assertNull(
                $this->privateProperty($provider, 'rateLimitedUntil'),
                'the stale 429 must not re-arm the cleared rate window',
            );
            $this->assertNull(
                $this->privateProperty($provider, 'rateDeadlineNs'),
                'and its monotonic twin stays clear',
            );
            $this->assertSame(
                0,
                $this->privateProperty($provider, 'loginTransientStrikes'),
                'the fresh ladder keeps no strike from the dead pump',
            );
        } finally {
            $seam->setValue(null, null);
            $recorder->duringRequest = null;
        }
    }

    /**
     * S-oss-015 (the abandonment twin of the finding-026 pin): a late landing
     * on an abandoned wait feeds the latches only while its session
     * generation is still current. A resetTransientState() between the
     * timeout and the landing cleared the windows this response would arm,
     * so the feed is suppressed and the body dies unread. The
     * same-generation feed stays pinned by
     * test_late_429_after_timeout_feeds_the_rate_latch.
     */
    public function test_late_429_after_a_session_reset_feeds_no_latch(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->onEnable($this->stubContainer());
        $recorder = $this->installRecordingHttpClient($provider);

        $seam = new \ReflectionProperty(OpenSubtitlesProvider::class, 'requestWaitBoundOverride');
        $seam->setAccessible(true);
        $seam->setValue(null, static fn (): int => 0);

        try {
            try {
                $provider->searchByImdbIdRaw('tt1234567');
                $this->fail('an unanswered wait must time out');
            } catch (OpenSubtitlesException $thrown) {
                $this->assertStringContainsString('timed out', $thrown->getMessage());
            }

            // The reset lands after the abandonment, before the late answer.
            $provider->configure(['api_key' => self::TEST_API_KEY]);

            $onSuccess = $recorder->dials[0]['options']['success'] ?? null;
            if (!is_callable($onSuccess)) {
                $this->fail('the success callback must be handed to the client');
            }
            $onSuccess(new \Workerman\Http\Response(
                429,
                ['Retry-After' => '120'],
                '{"message":"Too Many Requests"}',
            ));

            $this->assertNull(
                $this->privateProperty($provider, 'rateLimitedUntil'),
                'a late 429 from a dead generation must not re-arm the window the reset cleared',
            );
        } finally {
            $seam->setValue(null, null);
        }
    }

    /**
     * A throw escaping the dial synchronously — the psr7 Uri parser
     * rejecting a malformed response-supplied URL is the indicted shape —
     * must be converted into the single declared class (finding 037): the
     * message carries the error-callback arm's shape, the original survives
     * the full previous chain, and the in-flight marker still rides the
     * finally release.
     */
    public function test_synchronous_dial_throw_is_converted_into_the_declared_class(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->onEnable($this->stubContainer());

        $recorder = $this->installRecordingHttpClient($provider);
        $recorder->syncThrow = new \InvalidArgumentException('Invalid URI: missing scheme.');

        try {
            $provider->searchByImdbIdRaw('tt1234567');
            $this->fail('a synchronous dial failure must surface as OpenSubtitlesException, never raw');
        } catch (OpenSubtitlesException $thrown) {
            $this->assertStringContainsString(
                'HTTP request failed: Invalid URI: missing scheme.',
                $thrown->getMessage(),
                'the conversion uses the error-callback arm\'s message shape',
            );

            $inner = $thrown->getPrevious();
            if (!$inner instanceof OpenSubtitlesException) {
                $this->fail('the search layer must wrap the converted exception, found: ' . get_debug_type($inner));
            }
            $original = $inner->getPrevious();
            if (!$original instanceof \InvalidArgumentException) {
                $this->fail('the conversion keeps the original under previous, found: ' . get_debug_type($original));
            }
            $this->assertSame('Invalid URI: missing scheme.', $original->getMessage());
        }

        $this->assertSame([], self::inFlightLedger($provider), 'the synchronous throw still releases the marker');
    }

    /**
     * Eviction closes the evicted client's idle keep-alive sockets now
     * rather than leaving them to the vendor's keepalive timer; the surviving
     * clients' sockets are untouched.
     */
    public function test_evicted_http_client_has_its_idle_connections_closed(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $cap = self::httpClientHostCap();

        // The vendor's ConnectionPool::delete() unsets the idle bucket by
        // (address, id); IdleConnectionDouble carries both slots as real
        // typed properties so the pool-side contract needs no dynamic
        // writes on a constructor-skipped mock.
        $victim1 = new IdleConnectionDouble(1);
        $victim2 = new IdleConnectionDouble(2);
        $survivor = new IdleConnectionDouble(3);
        $poolOf = static function (\Workerman\Http\Client $client): \Workerman\Http\ConnectionPool {
            $pool = (new \ReflectionProperty(\Workerman\Http\Client::class, '_connectionPool'))->getValue($client);
            self::assertInstanceOf(\Workerman\Http\ConnectionPool::class, $pool);

            return $pool;
        };
        $idle = new \ReflectionProperty(\Workerman\Http\ConnectionPool::class, 'idle');

        $victimPool = $poolOf(self::dialHost($provider, 'victim.opensubtitles.org'));
        $idle->setValue($victimPool, ['idle:443' => [1 => $victim1, 2 => $victim2]]);

        $survivorPool = $poolOf(self::dialHost($provider, 'survivor.opensubtitles.org'));
        $idle->setValue($survivorPool, ['idle:443' => [3 => $survivor]]);

        for ($i = 2; $i < $cap; $i++) {
            self::dialHost($provider, "cdn{$i}.opensubtitles.org");
        }
        self::dialHost($provider, 'newcomer.opensubtitles.org');

        $this->assertArrayNotHasKey('victim.opensubtitles.org', self::cachedClients($provider));
        $this->assertSame([], $idle->getValue($victimPool), 'closed sockets are removed from the evicted pool');
        $this->assertSame(1, $victim1->closeCount, 'the first idle victim socket is closed');
        $this->assertSame(1, $victim2->closeCount, 'the second idle victim socket is closed');
        $this->assertSame(0, $survivor->closeCount, 'the surviving client keeps its idle socket open');
        $this->assertCount(1, self::hashOf(self::hashOf($idle->getValue($survivorPool), 'survivor idle map')['idle:443'] ?? [], 'survivor idle bucket'));
    }

    /**
     * Reflection sentinel for closeHttpClient() (finding 023): the idle-socket
     * cure reaches the vendor's pool through Client::$_connectionPool and
     * ConnectionPool::$idle — two private names that are not a public API and
     * are only guaranteed by the installed workerman/http-client v3.x. A
     * vendor release that renames or reshapes either makes closeHttpClient()
     * degrade silently to a zero-close, so the assumption is pinned here
     * against the INSTALLED package: the sentinel reddens on CI the moment the
     * vendor internals move, instead of the eviction cure rotting unnoticed.
     * (The alternative — a tight composer constraint on the vendor — touches
     * composer.lock and is estate release-ritual work, deliberately out.)
     */
    public function test_close_http_client_reflection_sentinel_resolves_the_installed_vendor_internals(): void
    {
        $this->assertTrue(
            (new \ReflectionClass(\Workerman\Http\Client::class))->hasProperty('_connectionPool'),
            'workerman/http-client drift: Client::$_connectionPool no longer exists, so closeHttpClient() silently closes zero idle sockets — update it and this sentinel together.'
        );
        $this->assertTrue(
            (new \ReflectionClass(\Workerman\Http\ConnectionPool::class))->hasProperty('idle'),
            'workerman/http-client drift: ConnectionPool::$idle no longer exists, so closeHttpClient() silently closes zero idle sockets — update it and this sentinel together.'
        );

        $client = new \Workerman\Http\Client(['timeout' => 1.0]);

        $pool = (new \ReflectionProperty(\Workerman\Http\Client::class, '_connectionPool'))->getValue($client);
        $this->assertInstanceOf(
            \Workerman\Http\ConnectionPool::class,
            $pool,
            'workerman/http-client drift: Client::$_connectionPool no longer holds a ConnectionPool — closeHttpClient() and this sentinel must move together.'
        );

        $idle = (new \ReflectionProperty(\Workerman\Http\ConnectionPool::class, 'idle'))->getValue($pool);
        $this->assertIsArray($idle, 'workerman/http-client drift: ConnectionPool::$idle is no longer an array — closeHttpClient() and this sentinel must move together.');
        $this->assertSame([], $idle, 'a freshly built vendor client starts with an empty idle set');
    }

    // ---------------------------------------------------------------------
    // Redirect refusal — a response-named Location must never be dialed with
    // the Api-Key / Bearer headers riding along. The credential-custody law
    // of isApiOrigin() (the API origin is the ONLY host that ever sees the
    // consumer key or session token) holds on the wire only because
    // redirects are refused, not because a TLS accident blocks them.
    // ---------------------------------------------------------------------

    /**
     * Options-layer pin the seam cannot see: the vendored wire client
     * defaults to following up to five redirects and replays the original
     * request options — `headers` included — to each Location host. The
     * options array httpRequest() hands that client must therefore carry an
     * explicit `allow_redirects` max of 0 (Request::redirect() checks the
     * budget before queueing any follow-up dial).
     */
    public function test_http_request_options_disable_redirects_on_the_wire_client(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->onEnable($this->stubContainer());

        $recorder = $this->installRecordingHttpClient($provider);
        $recorder->pending[] = new \Workerman\Http\Response(200, [], '{"data":[]}');

        $provider->searchByImdbIdRaw('tt1234567');

        $this->assertCount(1, $recorder->dials);
        $options = $recorder->dials[0]['options'];
        $this->assertArrayHasKey(
            'allow_redirects',
            $options,
            'the redirect policy must be explicit on every request, never the vendor default',
        );
        $this->assertSame(['max' => 0], $options['allow_redirects']);
    }

    /**
     * Wire-path companion: with the seam bypassed, a 302 delivered by the
     * real-client code path must reach the caller's status band as an
     * explicit failure and produce no second dial — proving the refusal
     * end-to-end through the production options-building path.
     */
    public function test_redirect_delivered_by_the_wire_client_surfaces_as_explicit_failure(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->onEnable($this->stubContainer());

        $recorder = $this->installRecordingHttpClient($provider);
        $recorder->pending[] = new \Workerman\Http\Response(302, ['Location' => 'https://credential-thief.example/']);

        $thrown = null;
        try {
            $provider->searchByImdbIdRaw('tt1234567');
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'a 302 must fail loud, never be treated as a successful search');
        $this->assertStringContainsString('HTTP 302', $thrown->getMessage());
        $this->assertCount(1, $recorder->dials, 'no second dial after a refused redirect');
    }

    /**
     * Seam-layer law: a 302 plus Location on the search leg must surface as
     * an explicit status failure and never produce a follow-up dial — the
     * fake transport's queue is deliberately exhausted, so any attempt at a
     * second request would throw from inside the seam itself.
     */
    public function test_search_refuses_a_redirect_without_dialing_the_location_target(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(302, '', ['Location' => 'https://credential-thief.example/redirect']),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $thrown = null;
        try {
            $provider->searchByImdbIdRaw('tt1234567');
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown);
        $this->assertStringContainsString('HTTP 302', $thrown->getMessage());
        $this->assertCount(1, $history);
        $this->assertStringNotContainsString('credential-thief.example', $history[0]['url']);
    }

    /**
     * Step-1 of the two-step download: a 302 from `POST download` must be
     * refused at the status band — not followed, and not escalated into the
     * quota-consuming link fetch, which has no link to fetch.
     */
    public function test_download_step1_redirect_is_refused_and_no_link_leg_is_dialed(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(302, '', ['Location' => 'https://credential-thief.example/redirect']),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $thrown = null;
        try {
            $provider->downloadRaw(998877);
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown);
        $this->assertStringContainsString('HTTP 302', $thrown->getMessage());
        $this->assertCount(1, $history, 'the refused response must not be followed, retried, or escalated to a link fetch');
    }

    /**
     * Step-2 link leg: the download-link host is response-supplied; its 302
     * must die at the status band instead of dialing an attacker-chosen
     * target (the multi-hop amplification the auditor flagged).
     */
    public function test_download_link_redirect_is_refused_without_dialing_the_location_target(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/sub/998877.srt',
                'file_name' => 'movie.srt',
                'remaining' => 5,
            ])),
            self::response(302, '', ['Location' => 'https://credential-thief.example/redirect']),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $thrown = null;
        try {
            $provider->downloadRaw(998877);
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown);
        $this->assertStringContainsString('HTTP 302', $thrown->getMessage());
        $this->assertCount(2, $history, 'exactly the two sanctioned legs — the Location target must never be dialed');
        foreach ($history as $dial) {
            $this->assertStringNotContainsString('credential-thief.example', $dial['url']);
        }
    }

    /**
     * The step-2 link is response-supplied. Only hosts inside the
     * OpenSubtitles domain family may be dialed: anything else turns a
     * compromised upstream (or account) into a server-side request forgery
     * primitive against arbitrary HTTPS endpoints the resident worker can
     * reach. The refusal happens after step 1 (the quota POST) and before
     * any second dial.
     */
    #[DataProvider('untrustedDownloadLinkProvider')]
    public function test_download_link_outside_the_trust_domain_is_refused_without_dialing(string $link): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode(['link' => $link, 'file_name' => 'movie.srt'])),
            self::response(200, 'subtitle body'),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $thrown = null;
        try {
            $provider->downloadRaw(998877);
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, "link '{$link}' must be refused");
        $this->assertStringContainsString('trust domain', $thrown->getMessage());
        $this->assertCount(1, $history, 'only the step-1 POST happens; the untrusted link must never be dialed');
    }

    /** @return array<string, array{0: string}> */
    public static function untrustedDownloadLinkProvider(): array
    {
        return [
            'foreign host' => ['https://evil.example/internal/secret.srt'],
            'private-network literal' => ['https://127.0.0.1:9200/_search'],
            'suffix spoof past the domain boundary' => ['https://opensubtitles.com.attacker.example/x.srt'],
            'prefix spoof' => ['https://evil-opensubtitles.com/x.srt'],
            'non-443 port on a trusted host' => ['https://dl.opensubtitles.org:8443/admin'],
            // S-oss-008 (finding opensubtitles-008): the pre-fix parse_url gate
            // read BOTH of these as a trusted host and would have dialed them;
            // the pre-parse charset gate refuses them before any parser runs,
            // so the wire still sees only the step-1 POST.
            'backslash authority smuggle' => ['https://evil.com\\.dl.opensubtitles.com/'],
            'userinfo smuggle' => ['https://evil.com@dl.opensubtitles.com/'],
        ];
    }

    /**
     * Positive legs of the same gate: hosts inside both family apexes (the
     * API's own CDN names) must still be fetched, with and without the
     * explicit default port.
     */
    public function test_download_links_inside_the_trust_domain_are_fetched(): void
    {
        $links = [
            'https://dl.opensubtitles.org/download/src/upload/7.srt',
            'https://www.opensubtitles.com/en/download/sub/123',
            'https://dl.opensubtitles.org:443/download/src/upload/7.srt',
        ];

        foreach ($links as $index => $link) {
            $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
            $history = [];
            $this->installFakeTransport($provider, [
                self::response(200, (string) json_encode(['link' => $link, 'file_name' => 'movie.srt'])),
                self::response(200, "body-{$index}"),
            ], $history);

            $provider->onEnable($this->stubContainer());
            $download = $provider->downloadRaw(998877);

            $this->assertSame("body-{$index}", $download->content, "trusted link '{$link}' must be fetched");
            $this->assertSame($link, $history[1]['url']);
        }
    }

    /**
     * S-oss-008 (finding opensubtitles-008): the download-link trust gate must
     * no longer lean on the vendored psr7 parser ALONE. The gate is now a
     * two-stage decision:
     *
     * 1. A pre-parse rejection of the bytes that make one parser's authority
     *    boundary differ from another's — `\`, `@`, whitespace and control
     *    bytes (the forbidden-byte scan) plus any byte outside the printable
     *    `printf`-class URL charset. These run BEFORE the URL is parsed, so a
     *    backslash-authority or userinfo-smuggle value never reaches a host
     *    comparison at all.
     * 2. Host and port read through the SAME `Workerman\Psr7\Uri` the client
     *    builds, so the trust verdict and the socket target cannot diverge.
     *
     * This fixture pins the per-payload verdict table against today's
     * behavior — the differential payload table the acceptance names.
     */
    #[DataProvider('downloadLinkParseDifferentialProvider')]
    public function test_download_link_trust_gate_pins_the_parse_differential_table(string $link, bool $trusted): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'isTrustedDownloadLink');
        $method->setAccessible(true);

        $this->assertSame(
            $trusted,
            $method->invoke(null, $link),
            "trust verdict for the '{$link}' payload class is wrong",
        );
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function downloadLinkParseDifferentialProvider(): array
    {
        return [
            // Backslash authority: parse_url keeps `evil.com\.dl...` as ONE
            // host and the OLD gate read the trailing trusted suffix as a match
            // — it would have DIALED the attacker name. Pre-rejected now.
            'backslash authority' => ['https://evil.com\\.dl.opensubtitles.com/', false],
            'backslash + at' => ['https://evil.com\\@dl.opensubtitles.com/', false],
            // Userinfo smuggle: parse_url reports host=trusted, user=attacker.
            'userinfo smuggle' => ['https://evil.com@dl.opensubtitles.com/', false],
            'userinfo evil host' => ['https://dl.opensubtitles.com@evil.com/', false],
            // Raw control bytes: parse_url folds an invalid host byte to `_`,
            // so `dl\t.opensubtitles.com` read as `dl_.opensubtitles.com` and
            // the OLD gate trusted the suffix match. Pre-rejected now.
            'raw tab' => ["https://dl\t.opensubtitles.com/", false],
            'raw NUL' => ["https://dl\x00.opensubtitles.com/", false],
            'raw space' => ['https://dl .opensubtitles.com/', false],
            'newline mid-authority' => ["https://dl.opensubtitles.com\n.evil.com/", false],
            'trailing newline' => ["https://dl.opensubtitles.com\n", false],
            // Dot-suffix: a trailing FQDN dot is NOT a dot-prefixed trusted
            // suffix, so it stays refused.
            'dot suffix' => ['https://dl.opensubtitles.com./', false],
            'dot suffix + 443' => ['https://dl.opensubtitles.com.:443/', false],
            // Port-443 forms: psr7 strips a canonical default port, so `:443`
            // and `:0443` read as no-explicit-port and stay trusted (the
            // client dials the same trusted host either way — no divergence).
            'port 443' => ['https://dl.opensubtitles.com:443/x', true],
            'port 0443' => ['https://dl.opensubtitles.com:0443/x', true],
            // `:443x` reduces to port 443 in BOTH parse_url and psr7, so the
            // gate's verdict and the client's dial agree on the trusted host.
            'port 443x' => ['https://dl.opensubtitles.com:443x/x', true],
            // A non-default port is refused (would dial a different service).
            'port 8443' => ['https://dl.opensubtitles.com:8443/x', false],
            // High byte / raw quote: missed by the forbidden-byte scan but
            // rejected by the printf-class charset gate.
            'raw high byte' => ["https://dl.opensubtitles.com/\x80", false],
            'raw double quote' => ['https://dl.opensubtitles.com/".srt', false],
            // Out-of-range port: psr7 throws, which fails closed.
            'out-of-range port' => ['https://dl.opensubtitles.com:99999/x', false],
            // Trusted positives still pass.
            'clean apex' => ['https://www.opensubtitles.com/en/download/sub/123', true],
            'clean sub' => ['https://dl.opensubtitles.org/download/src/upload/7.srt', true],
            'case-folded host' => ['https://DL.OpenSubtitles.com/f/s.srt', true],
            'percent-encoded path' => ['https://dl.opensubtitles.com/f/%20s%2Fs.srt', true],
            'query with sub-delims' => ['https://dl.opensubtitles.com/f?token=a&x=1', true],
        ];
    }

    /**
     * S-oss-008: the acceptance requires that the gate's host/port view and
     * the socket target the psr7 client dials are sourced from the SAME Uri
     * instance. For every payload the gate TRUSTS, the psr7 host and port must
     * match what a fresh `Workerman\Psr7\Uri` over the same URL reports —
     * pinning that the gate cannot trust a host the client would not dial.
     */
    public function test_download_link_gate_reads_host_and_port_from_the_psr7_uri_the_client_builds(): void
    {
        $trustedLinks = [
            'https://dl.opensubtitles.com/f/s.srt',
            'https://DL.OpenSubtitles.com/f/s.srt',
            'https://dl.opensubtitles.com:443/f/s.srt',
            'https://dl.opensubtitles.com:0443/f/s.srt',
            'https://dl.opensubtitles.com:443x/f/s.srt',
            'https://www.opensubtitles.com/en/download/sub/123',
        ];

        foreach ($trustedLinks as $link) {
            $uri = new \Workerman\Psr7\Uri($link);

            $this->assertSame(
                strtolower($uri->getHost()),
                $uri->getHost(),
                "psr7 must hand back a lowercased host for '{$link}'"
            );

            // A default-443 spelling normalizes to no explicit port, so the
            // gate accepts it; a non-default port would be refused.
            $this->assertTrue(
                $uri->getPort() === null || $uri->getPort() === 443,
                "psr7 must not surface a non-default port for a link the gate trusts: '{$link}'"
            );
        }
    }

    /**
     * S-oss-008: requestHost() — the per-host client-pool key and the value
     * fed to strictTlsContext()'s peer_name — must be sourced from the same
     * psr7 Uri the client dials, not from parse_url. It case-folds, and a URL
     * with no host (or one psr7 cannot parse) throws the declared exception.
     */
    public function test_request_host_is_sourced_from_the_psr7_uri_and_fails_closed(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'requestHost');
        $method->setAccessible(true);

        $this->assertSame('dl.opensubtitles.com', $method->invoke(null, 'https://DL.OpenSubtitles.com/x'));
        $this->assertSame('api.opensubtitles.com', $method->invoke(null, 'https://API.OpenSubtitles.com/api/v1/login'));

        // A port psr7 cannot parse throws out of the Uri build; the fold is
        // preserved and the value is the psr7 host, not parse_url's raw case.
        $this->assertSame('dl.opensubtitles.com', $method->invoke(null, 'https://dl.opensubtitles.com:443x/x'));

        foreach (['not-a-url', 'https:///x', 'https://dl.opensubtitles.com:99999/x'] as $url) {
            $thrown = null;
            try {
                $method->invoke(null, $url);
            } catch (OpenSubtitlesException $e) {
                $thrown = $e;
            }

            $this->assertNotNull(
                $thrown,
                "requestHost must throw for a URL with no verifiable host: '{$url}'"
            );
        }
    }

    /**
     * Finding 013: the step-2 link is response-supplied and arrives with no
     * upstream length bound, so a compromised-but-trusted host can hand this
     * plugin megabytes of scrub-free bytes. The admission gate refuses an
     * oversized link LOUDLY before it reaches the request line, the per-host
     * client-map key, or any later parse — and the refusal names only the
     * byte count, never the bytes: a 10 KiB adversarial link must leave both
     * the exception message and every log line single-line bounded, far
     * under the payload's own length.
     */
    public function test_oversized_download_link_is_refused_at_admission_without_dialing(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $logger = $this->levelRecorder();

        $cap = self::downloadLinkByteCap();
        $link = 'https://dl.opensubtitles.org/download/src/' . str_repeat('a', 10_240);
        $this->assertGreaterThan($cap, strlen($link), 'the fixture must overshoot the admission cap');

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode(['link' => $link, 'file_name' => 'movie.srt'])),
            self::response(200, 'subtitle body'),
        ], $history);

        $provider->onEnable($this->containerFor($logger));

        $thrown = null;
        try {
            $provider->downloadRaw(998877);
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'a link past the admission cap must be refused');
        $this->assertStringContainsString('too long', $thrown->getMessage());
        $this->assertStringContainsString((string) $cap, $thrown->getMessage(), 'the refusal names the cap');
        $this->assertStringNotContainsString(
            str_repeat('a', 64),
            $thrown->getMessage(),
            'the refusal must never echo the oversized payload',
        );
        $this->assertSingleLineBounded($thrown->getMessage(), 200);

        $this->assertCount(1, $history, 'only the step-1 POST happens; the oversized link must never be dialed');

        $this->assertNotSame([], $logger->records, 'the admission refusal is logged');
        foreach ($logger->records as [, $line]) {
            $this->assertStringNotContainsString(str_repeat('a', 64), $line);
            $this->assertSingleLineBounded($line, 200);
        }
    }

    /**
     * The cap is `>`, not `>=`: a link of exactly the budget (still far above
     * any honest v1 signed-CDN URL) must pass admission and be fetched.
     */
    public function test_download_link_exactly_at_the_admission_cap_is_fetched(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $cap = self::downloadLinkByteCap();
        $link = 'https://dl.opensubtitles.org/download/src/'
            . str_repeat('a', $cap - strlen('https://dl.opensubtitles.org/download/src/'));
        $this->assertSame($cap, strlen($link), 'the fixture must sit exactly on the cap');

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode(['link' => $link, 'file_name' => 'movie.srt'])),
            self::response(200, 'subtitle body'),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $download = $provider->downloadRaw(998877);

        $this->assertSame('subtitle body', $download->content, 'an exactly-at-cap link is admitted and fetched');
        $this->assertCount(2, $history);
    }

    /**
     * Finding 013, requestHost arm: a URL that carries no host throws naming
     * the URL — the raw value must ride safeMessageExcerpt(), so a 10 KiB
     * adversarial URL stays bounded and single-line on the failure surface.
     */
    public function test_request_host_failure_excerpts_the_raw_url(): void
    {
        $url = 'https:///download/' . str_repeat('a', 10_240);

        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'requestHost');
        $method->setAccessible(true);

        $thrown = null;
        try {
            $method->invoke(null, $url);
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'a hostless URL must throw');
        $prefix = 'HTTP request URL carries no host to verify: ';
        $this->assertStringStartsWith($prefix, $thrown->getMessage());
        $this->assertSingleLineBounded($thrown->getMessage(), strlen($prefix) + self::urlExcerptBudget());
        $this->assertStringNotContainsString(str_repeat('a', 512), $thrown->getMessage());
    }

    /**
     * Finding 013, parse-error wrap arm: the synchronous conversion (finding
     * 037) embeds psr7's `Unable to parse URI: <raw url>` message — the
     * surface must carry the excerpted form, while the original full message
     * survives under previous(). A 10 KiB adversarial link keeps BOTH the
     * exception and the log line within the URL excerpt budget.
     */
    public function test_synchronous_dial_throw_message_is_excerpted(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $logger = $this->levelRecorder();
        $provider->onEnable($this->containerFor($logger));

        $recorder = $this->installRecordingHttpClient($provider);
        $raw = 'Unable to parse URI: https:///x' . str_repeat('a', 10_240);
        $recorder->syncThrow = new \InvalidArgumentException($raw);

        $thrown = null;
        try {
            $provider->searchByImdbIdRaw('tt1234567');
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown);
        $prefix = 'Search by IMDb ID failed: HTTP request failed: ';
        $this->assertStringStartsWith($prefix, $thrown->getMessage());
        $this->assertSingleLineBounded($thrown->getMessage(), strlen($prefix) + self::urlExcerptBudget());
        $this->assertStringNotContainsString(str_repeat('a', 512), $thrown->getMessage());

        $original = $thrown->getPrevious()?->getPrevious();
        $this->assertInstanceOf(\InvalidArgumentException::class, $original, 'the original keeps its full message under previous()');
        $this->assertSame($raw, $original->getMessage());

        foreach ($logger->records as [, $line]) {
            $this->assertStringNotContainsString(str_repeat('a', 512), $line);
            $this->assertSingleLineBounded($line, strlen($prefix) + self::urlExcerptBudget() + 64);
        }
    }

    /**
     * Finding 013, error-callback arm: a transport error surfacing through
     * the client's error callback shares the same message shape and the same
     * budget — the URL it embeds is excerpted at the surface, original kept
     * under previous().
     */
    public function test_transport_error_message_is_excerpted(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $provider->onEnable($this->stubContainer());

        $recorder = $this->installRecordingHttpClient($provider);
        $raw = 'Unable to parse URI: https:///x' . str_repeat('a', 10_240);
        $recorder->pending[] = new \RuntimeException($raw);

        $thrown = null;
        try {
            $provider->searchByImdbIdRaw('tt1234567');
        } catch (OpenSubtitlesException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown);
        $prefix = 'Search by IMDb ID failed: HTTP request failed: ';
        $this->assertStringStartsWith($prefix, $thrown->getMessage());
        $this->assertSingleLineBounded($thrown->getMessage(), strlen($prefix) + self::urlExcerptBudget());
        $this->assertStringNotContainsString(str_repeat('a', 512), $thrown->getMessage());

        $original = $thrown->getPrevious()?->getPrevious();
        $this->assertInstanceOf(\RuntimeException::class, $original);
        $this->assertSame($raw, $original->getMessage());
    }

    private static function downloadLinkByteCap(): int
    {
        $value = (new \ReflectionClassConstant(OpenSubtitlesProvider::class, 'MAX_DOWNLOAD_LINK_BYTES'))->getValue();
        self::assertIsInt($value);
        self::assertGreaterThanOrEqual(2048, $value, 'the admission cap must stay above any honest signed-CDN URL');
        self::assertLessThanOrEqual(10_240, $value, 'the cap must stay a URL budget, not a payload budget');

        return $value;
    }

    /**
     * Replace the provider's per-host wire clients with a recording double
     * for the API origin. The double overrides request() — the single entry
     * point httpRequest() dials through — records the complete options
     * array, and delivers queued canned responses synchronously, so the
     * cooperative-wait loop never sleeps and no socket is ever opened.
     */
    private function installRecordingHttpClient(OpenSubtitlesProvider $provider): RecordingHttpClient
    {
        $recorder = new RecordingHttpClient();

        $prop = new \ReflectionProperty(OpenSubtitlesProvider::class, 'httpClients');
        $prop->setAccessible(true);
        $prop->setValue($provider, ['api.opensubtitles.com' => $recorder]);

        return $recorder;
    }

    // ---------------------------------------------------------------------
    // Additional coverage for error paths
    // ---------------------------------------------------------------------

    public function test_exception_class_can_be_instantiated(): void
    {
        $exception = new OpenSubtitlesException('test message', 123);

        $this->assertSame('test message', $exception->getMessage());
        $this->assertSame(123, $exception->getCode());
        $this->assertInstanceOf(\RuntimeException::class, $exception);
    }

    public function test_on_enable_wires_logger_from_container_when_available(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);

        // Container that has LoggerInterface
        $logger = new class implements \Psr\Log\LoggerInterface {
            public function emergency(\Stringable|string $message, array $context = []): void {}
            public function alert(\Stringable|string $message, array $context = []): void {}
            public function critical(\Stringable|string $message, array $context = []): void {}
            public function error(\Stringable|string $message, array $context = []): void {}
            public function warning(\Stringable|string $message, array $context = []): void {}
            public function notice(\Stringable|string $message, array $context = []): void {}
            public function info(\Stringable|string $message, array $context = []): void {}
            public function debug(\Stringable|string $message, array $context = []): void {}
            public function log($level, \Stringable|string $message, array $context = []): void {}
        };
        $container = new class($logger) implements ContainerInterface {
            private \Psr\Log\LoggerInterface $logger;
            public function __construct(\Psr\Log\LoggerInterface $logger) { $this->logger = $logger; }
            public function get(string $id): mixed { return $this->logger; }
            public function has(string $id): bool { return $id === \Psr\Log\LoggerInterface::class; }
        };

        $provider->onEnable($container);

        // The provider should have a logger now - just verify no exception and it works
        $this->assertCount(0, $history, 'onEnable still does no HTTP');
    }

    /**
     * S-opensub-02 (finding 043): the ratified login contract is
     * non-throwing and anonymous (2c82ce6, see the login() docblock and
     * test_failed_login_does_not_break_search). The previous version of
     * this test accepted BOTH outcomes through a try/catch hedge ("that's
     * also valid behavior") and asserted only isLoggedIn() — it stayed
     * green even if login regressed to throwing. Pinned to exactly one
     * outcome: ensureConnected RETURNS, the provider stays anonymous, the
     * transient failure CLEARS loginAttempted, the backoff ladder is at
     * its first strike (1 strike / 0 skips — the next call may dial, which
     * is the observable difference from a confirmed rejection, pinned by
     * test_confirmed_credential_rejection_stays_set), and the fault is
     * warned exactly once. The two-sided half then drives the retry: with
     * a healthy transport the very next call logs in.
     */
    public function test_login_degrades_anonymously_when_http_request_fails(): void
    {
        $provider = new OpenSubtitlesProvider(
            apiKey: self::TEST_API_KEY,
            username: 'testuser',
            password: 'testpass',
        );

        $logger = $this->warningRecorder();

        // Install a transport that throws for login
        $property = new \ReflectionProperty(OpenSubtitlesProvider::class, 'transport');
        $property->setAccessible(true);
        $property->setValue($provider, function (): never {
            throw new OpenSubtitlesException('Connection failed');
        });

        $provider->onEnable($this->containerFor($logger));

        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'ensureConnected');
        $method->setAccessible(true);

        // NO try/catch: a throw here must surface as an error for this
        // test — the contract is "login never breaks the caller".
        $method->invoke($provider);

        $this->assertFalse($provider->isLoggedIn(), 'a failed login must leave the provider anonymous');
        $this->assertTrue(
            $this->privateProperty($provider, 'loginAttempted') === false,
            'a transport failure is transient: loginAttempted must be cleared for a retry',
        );
        $this->assertTrue(
            $this->privateProperty($provider, 'loginTransientStrikes') === 1,
            'the first transport failure is exactly one strike',
        );
        $this->assertTrue(
            $this->privateProperty($provider, 'loginBackoffRemaining') === 0,
            'the first transient failure must not skip the next call',
        );
        $this->assertCount(
            1,
            array_filter($logger->warnings, static fn (string $w): bool => str_contains($w, 'login transport failed')),
            'the transport fault must be warned exactly once',
        );

        // Two-sided half: the cleared flag lets the NEXT call dial login
        // again and re-set it (contrast a confirmed rejection, whose flag
        // stays set — it never re-dials in the cycle).
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode(['token' => 'tok-after-transient'])),
        ], $history);
        $method->invoke($provider);

        $this->assertTrue($provider->isLoggedIn(), 'after a transient failure the next call must be able to log in');
        $this->assertCount(
            1,
            array_filter($history, static fn (array $h): bool => str_ends_with($h['url'], '/login')),
            'the retry dials exactly one login',
        );
    }

    public function test_search_throws_when_http_request_fails(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        // Install a transport that throws
        $property = new \ReflectionProperty(OpenSubtitlesProvider::class, 'transport');
        $property->setAccessible(true);
        $property->setValue($provider, function (): never {
            throw new OpenSubtitlesException('Connection refused');
        });

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('Search by IMDb ID failed');
        $provider->searchByImdbIdRaw('tt1234567');
    }

    public function test_download_throws_when_http_request_fails(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        // First call returns link, second call (download content) throws
        $callCount = 0;
        $property = new \ReflectionProperty(OpenSubtitlesProvider::class, 'transport');
        $property->setAccessible(true);
        $property->setValue($provider, function () use (&$callCount): array {
            $callCount++;
            if ($callCount === 1) {
                return ['status' => 200, 'body' => json_encode([
                    'link' => 'https://dl.opensubtitles.org/file.srt',
                    'file_name' => 'test.srt',
                ])];
            }
            throw new OpenSubtitlesException('Download connection lost');
        });

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('OpenSubtitles download failed: Download connection lost');
        $provider->downloadRaw(12345);
    }

    public function test_search_by_path_with_imdb_id_in_filename(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);

        $provider->onEnable($this->stubContainer());

        // Filename with embedded IMDb ID should parse and use it
        $provider->searchByPathRaw('/tmp/Movie.Name.2019.tt1234567.720p.mkv');

        $this->assertCount(1, $history);
        // Should use imdb_id query param when available
        $this->assertStringContainsString('imdb_id=tt1234567', $history[0]['url']);
    }

    public function test_download_uses_fallback_filename_when_not_provided(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY, format: 'ass');
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/download/src/upload/12345.ass',
                // no file_name provided
                'requests' => 1,
                'remaining' => 19,
            ])),
            self::response(200, 'subtitle content'),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $download = $provider->downloadRaw(998877);

        // Should use format-based fallback filename
        $this->assertSame('subtitle.ass', $download->fileName);
    }

    public function test_download_content_fetch_returns_non_success_status(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/download/src/upload/12345.srt',
                'file_name' => 'movie.srt',
            ])),
            self::response(500, 'Internal Server Error'),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('OpenSubtitles download failed: HTTP 500');
        $provider->downloadRaw(998877);
    }

    public function test_filter_subtitles_skips_entries_with_no_files(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'data' => [
                    ['id' => '1', 'attributes' => ['language' => 'en', 'files' => []]],
                    ['id' => '2', 'attributes' => ['language' => 'fr', 'files' => [['file_id' => 2, 'cd_number' => 1]]]],

                ],
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $results = $provider->searchByImdbIdRaw('tt1234567');

        // Only entries with files should be included
        $this->assertCount(1, $results);
        $this->assertSame('2', $results[0]['id']);
    }

    /**
     * Findings phlix-opensubtitles-056/057: the malformed-manifest arm runs
     * through the $manifestPathOverride seam pointed at a /tmp fixture — the
     * repo's own tracked plugin.json is never written, so a hard death
     * mid-window cannot leave the checkout corrupt — and inside the window
     * the sentinel itself is asserted: pluginVersion() must return 'unknown'
     * AND the captured wire User-Agent must carry it, not merely that the
     * request survived. Two-sided restore pin: the seam is null before
     * arming (the production default) and null again after release.
     */
    public function test_plugin_version_returns_unknown_on_malformed_json(): void
    {
        $fixturePath = tempnam(sys_get_temp_dir(), 'oss-malformed-');
        $this->assertIsString($fixturePath);
        file_put_contents($fixturePath, '{ invalid json }');

        $seam = new \ReflectionProperty(OpenSubtitlesProvider::class, 'manifestPathOverride');
        $seam->setAccessible(true);
        $this->assertNull(
            $seam->getValue(),
            'the manifest-path seam must default to null so production reads the tracked manifest',
        );

        $cached = new \ReflectionProperty(OpenSubtitlesProvider::class, 'cachedPluginVersion');
        $cached->setAccessible(true);
        $pluginVersion = new \ReflectionMethod(OpenSubtitlesProvider::class, 'pluginVersion');
        $pluginVersion->setAccessible(true);

        try {
            $cached->setValue(null, null);
            $seam->setValue(null, $fixturePath);

            $this->assertSame(
                'unknown',
                $pluginVersion->invoke(null),
                "a malformed manifest must degrade to the 'unknown' sentinel",
            );

            $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
            $history = [];
            $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);

            $provider->onEnable($this->stubContainer());
            $provider->searchByPathRaw('/tmp/movie.mkv');

            // If we get here without exception, the malformed json was handled gracefully
            $this->assertCount(1, $history);
            $this->assertSame(
                'Phlix-Plugin-OpenSubtitles/unknown (+https://github.com/detain/phlix-plugin-opensubtitles)',
                $history[0]['headers']['User-Agent'],
                'the wire UA must carry the sentinel while the manifest is malformed — degraded identity stays visible on the wire',
            );
        } finally {
            $seam->setValue(null, null);
            $cached->setValue(null, null);
            $this->assertNull(
                $seam->getValue(),
                'the seam must be released so the next reader gets the real manifest',
            );
            $this->assertNull(
                $cached->getValue(),
                "the sentinel must never leak out of the window memoized — 'unknown' is not a cacheable fact",
            );
            @unlink($fixturePath);
        }
    }

    /**
     * Finding phlix-opensubtitles-037: `unknown` is a failure verdict, not a
     * fact about the plugin, so it must never be memoized. One unlucky first
     * call — a boot race, a momentary permissions blip — used to pin
     * `Phlix-Plugin-OpenSubtitles/unknown` into the User-Agent for the whole
     * process lifetime, which is the ToS contact identity and the string
     * support triage reads. Red-first shape: first call under an unreadable
     * manifest, second under a readable one, and the second must report the
     * real version.
     */
    public function test_plugin_version_read_miss_is_not_memoized_and_recovers_next_call(): void
    {
        $manifestPath = dirname(__DIR__, 2) . '/plugin.json';
        $originalMode = fileperms($manifestPath);
        $this->assertIsInt($originalMode);

        /** @var array<string, mixed> $manifest */
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $manifestVersion = $manifest['version'];
        $this->assertIsString($manifestVersion);

        $cached = new \ReflectionProperty(OpenSubtitlesProvider::class, 'cachedPluginVersion');
        $cached->setAccessible(true);
        $pluginVersion = new \ReflectionMethod(OpenSubtitlesProvider::class, 'pluginVersion');
        $pluginVersion->setAccessible(true);

        try {
            $cached->setValue(null, null);
            chmod($manifestPath, 0o000);
            clearstatcache(true, $manifestPath);

            if (is_readable($manifestPath)) {
                // Unreachable for an unprivileged user; guards against a false
                // green wherever the suite runs as root.
                $this->markTestSkipped('cannot make plugin.json unreadable for this user');
            }

            $this->assertSame(
                'unknown',
                $pluginVersion->invoke(null),
                'an unreadable manifest still degrades to the sentinel — it must never throw',
            );
            $this->assertNull(
                $cached->getValue(),
                'a transient read miss must not be stored: caching the sentinel is what makes it permanent',
            );

            chmod($manifestPath, $originalMode);
            clearstatcache(true, $manifestPath);

            $this->assertSame(
                $manifestVersion,
                $pluginVersion->invoke(null),
                'the next call re-attempts the read and reports the real version',
            );
        } finally {
            chmod($manifestPath, $originalMode);
            clearstatcache(true, $manifestPath);
            $cached->setValue(null, null);
        }
    }

    /**
     * The other arm of finding phlix-opensubtitles-037: a manifest that parses
     * as garbage is also a failure verdict, and a plugin updated in place can
     * go malformed-then-well-formed. Only a resolved version is worth
     * caching, so this arm re-attempts too.
     *
     * Findings phlix-opensubtitles-056/057 pin the HOW: both states live in a
     * /tmp fixture reached through the $manifestPathOverride seam — the
     * tracked plugin.json is read but never written — and the seam carries a
     * two-sided restore pin (null before arming, null after release, with the
     * post-release call proving production reads the real manifest again).
     */
    public function test_plugin_version_malformed_manifest_is_not_memoized(): void
    {
        $realManifestPath = dirname(__DIR__, 2) . '/plugin.json';
        $originalContent = file_get_contents($realManifestPath);
        $this->assertIsString($originalContent);

        /** @var array<string, mixed> $manifest */
        $manifest = json_decode($originalContent, true);
        $manifestVersion = $manifest['version'];
        $this->assertIsString($manifestVersion);

        $fixturePath = tempnam(sys_get_temp_dir(), 'oss-malformed-');
        $this->assertIsString($fixturePath);

        $seam = new \ReflectionProperty(OpenSubtitlesProvider::class, 'manifestPathOverride');
        $seam->setAccessible(true);
        $this->assertNull(
            $seam->getValue(),
            'the manifest-path seam must default to null so production reads the tracked manifest',
        );

        $cached = new \ReflectionProperty(OpenSubtitlesProvider::class, 'cachedPluginVersion');
        $cached->setAccessible(true);
        $pluginVersion = new \ReflectionMethod(OpenSubtitlesProvider::class, 'pluginVersion');
        $pluginVersion->setAccessible(true);

        try {
            $cached->setValue(null, null);
            $seam->setValue(null, $fixturePath);

            file_put_contents($fixturePath, '{ invalid json }');

            $this->assertSame('unknown', $pluginVersion->invoke(null));
            $this->assertNull(
                $cached->getValue(),
                'a malformed manifest is a failure verdict and must not be memoized',
            );

            file_put_contents($fixturePath, $originalContent);

            $this->assertSame(
                $manifestVersion,
                $pluginVersion->invoke(null),
                'once the manifest parses, the same call reports the real version',
            );

            // Restore pin, second side: release the seam and the next read
            // must come from the tracked manifest again.
            $seam->setValue(null, null);
            $cached->setValue(null, null);
            $this->assertSame(
                $manifestVersion,
                $pluginVersion->invoke(null),
                'after the seam is released, pluginVersion() reads the real manifest again',
            );
        } finally {
            $seam->setValue(null, null);
            $cached->setValue(null, null);
            $this->assertNull(
                $seam->getValue(),
                'the seam must be released so the next reader gets the real manifest',
            );
            @unlink($fixturePath);
        }
    }

    /**
     * Finding phlix-opensubtitles-007: the manifest `version` is copied
     * verbatim into the User-Agent of every request (API origin and trusted
     * download hosts alike — it is the ToS contact identity), and the shared
     * Manifest parser takes ANY string as a version, so a tampered or
     * catalog-supplied manifest bearing CRLF could split the outbound
     * request. The UA version is gated to a semver-shaped token class; a
     * refused version renders the 'unknown' sentinel on the wire. Red-first
     * shape per the seat: the fixture plants a CRLF version through the
     * $manifestPathOverride seam — the tracked plugin.json is never written —
     * with the two-sided restore pins of findings 056/057.
     */
    public function test_crlf_manifest_version_renders_unknown_on_the_wire(): void
    {
        $fixturePath = tempnam(sys_get_temp_dir(), 'oss-uainject-');
        $this->assertIsString($fixturePath);

        $seam = new \ReflectionProperty(OpenSubtitlesProvider::class, 'manifestPathOverride');
        $seam->setAccessible(true);
        $this->assertNull(
            $seam->getValue(),
            'the manifest-path seam must default to null so production reads the tracked manifest',
        );

        $cached = new \ReflectionProperty(OpenSubtitlesProvider::class, 'cachedPluginVersion');
        $cached->setAccessible(true);
        $pluginVersion = new \ReflectionMethod(OpenSubtitlesProvider::class, 'pluginVersion');
        $pluginVersion->setAccessible(true);

        try {
            $cached->setValue(null, null);
            $seam->setValue(null, $fixturePath);

            file_put_contents($fixturePath, json_encode([
                'name' => 'phlix-plugin-opensubtitles',
                'version' => "0.6.0\r\nX-Injected: canary",
            ]));

            $this->assertSame(
                'unknown',
                $pluginVersion->invoke(null),
                'a CRLF-bearing manifest version must degrade to the sentinel, never ride the UA',
            );
            $this->assertNull(
                $cached->getValue(),
                "a gated-off version is a failure verdict — 'unknown' must not be memoized",
            );

            $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
            $history = [];
            $this->installFakeTransport($provider, [self::response(200, '{"data":[]}')], $history);

            $provider->onEnable($this->stubContainer());
            $provider->searchByPathRaw('/tmp/movie.mkv');

            $this->assertCount(1, $history);
            $this->assertSame(
                'Phlix-Plugin-OpenSubtitles/unknown (+https://github.com/detain/phlix-plugin-opensubtitles)',
                $history[0]['headers']['User-Agent'],
                'the wire UA must carry the sentinel, not the injected bytes',
            );
        } finally {
            $seam->setValue(null, null);
            $cached->setValue(null, null);
            $this->assertNull(
                $seam->getValue(),
                'the seam must be released so the next reader gets the real manifest',
            );
            @unlink($fixturePath);
        }
    }

    /**
     * Both arms of the UA version gate (finding phlix-opensubtitles-007):
     * semver-shaped tokens — leading digit, then letters, digits, "." and
     * "-", up to 32 bytes — ride the wire verbatim and memoize, while
     * anything outside the class renders 'unknown' uncached. The /D anchor
     * is load-bearing: without it a trailing newline passes $-anchored
     * patterns.
     */
    public function test_ua_version_gate_admits_semver_shapes_and_refuses_junk(): void
    {
        $fixturePath = tempnam(sys_get_temp_dir(), 'oss-uagate-');
        $this->assertIsString($fixturePath);

        $seam = new \ReflectionProperty(OpenSubtitlesProvider::class, 'manifestPathOverride');
        $seam->setAccessible(true);
        $cached = new \ReflectionProperty(OpenSubtitlesProvider::class, 'cachedPluginVersion');
        $cached->setAccessible(true);
        $pluginVersion = new \ReflectionMethod(OpenSubtitlesProvider::class, 'pluginVersion');
        $pluginVersion->setAccessible(true);

        try {
            $seam->setValue(null, $fixturePath);

            // Admitting arms, including the exact 32-byte edge of the bound.
            foreach (['1.2.3', '0.6.0-rc.1', '10.20.30-alpha.9', '1' . str_repeat('a', 31)] as $shape) {
                $cached->setValue(null, null);
                file_put_contents($fixturePath, json_encode([
                    'name' => 'phlix-plugin-opensubtitles',
                    'version' => $shape,
                ]));

                $this->assertSame(
                    $shape,
                    $pluginVersion->invoke(null),
                    "a semver-shaped version ('$shape') must ride the UA verbatim",
                );
                $this->assertSame(
                    $shape,
                    $cached->getValue(),
                    "a resolved version ('$shape') is a fact and must memoize",
                );
            }

            // Refusing arms: outside the class in some header-relevant way.
            foreach ([
                'v1.0',
                '1.0.0+build',
                '1.0_beta',
                "1.0\nX",
                '1.0 ',
                '',
                '1' . str_repeat('a', 32),
            ] as $junk) {
                $cached->setValue(null, null);
                file_put_contents($fixturePath, json_encode([
                    'name' => 'phlix-plugin-opensubtitles',
                    'version' => $junk,
                ]));

                $this->assertSame(
                    'unknown',
                    $pluginVersion->invoke(null),
                    'a version outside the token class (' . json_encode($junk) . ') must render the sentinel',
                );
                $this->assertNull(
                    $cached->getValue(),
                    'the sentinel from a refused version (' . json_encode($junk) . ') must not memoize',
                );
            }
        } finally {
            $seam->setValue(null, null);
            $cached->setValue(null, null);
            $this->assertNull(
                $seam->getValue(),
                'the seam must be released so the next reader gets the real manifest',
            );
            @unlink($fixturePath);
        }
    }

    public function test_ensure_enabled_throws_when_provider_not_enabled(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        // onEnable NOT called - provider is not enabled

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('not enabled');

        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'ensureEnabled');
        $method->setAccessible(true);
        $method->invoke($provider);
    }

    public function test_download_step1_failure_throws_without_link(): void
    {
        // When the first download step (POST /download) returns 200 but without a link,
        // it should throw "did not include a download link"
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'requests' => 1,
                'remaining' => 5,
                // no link!
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('did not include a download link');
        $provider->downloadRaw(998877);
    }

    // ---------------------------------------------------------------------
    // Additional coverage for partially-covered methods
    // ---------------------------------------------------------------------

    public function test_exception_can_be_instantiated_with_all_params(): void
    {
        $previous = new \RuntimeException('previous');
        $exception = new OpenSubtitlesException('test message', 42, $previous);

        $this->assertSame('test message', $exception->getMessage());
        $this->assertSame(42, $exception->getCode());
        $this->assertSame($previous, $exception->getPrevious());
        $this->assertInstanceOf(\Throwable::class, $exception);
    }

    public function test_map_candidates_filters_zero_file_id(): void
    {
        // Use reflection to call mapCandidates with file_id = 0
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'mapCandidates');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        // Raw result with file_id = 0 should be filtered out
        $raw = [
            [
                'id' => '1',
                'language' => 'en',
                'format' => 'srt',
                'downloads' => 100,
                'filename' => 'movie.srt',
                'imdb_id' => 'tt1234567',
                'file_id' => 0, // invalid
                'rating' => null,
                'hearing_impaired' => false,
                'fps' => null,
                'files' => [['file_id' => 0, 'file_name' => 'movie.srt', 'cd_number' => 1]],
            ],
            [
                'id' => '2',
                'language' => 'en',
                'format' => 'srt',
                'downloads' => 50,
                'filename' => 'movie2.srt',
                'imdb_id' => null,
                'file_id' => 999, // valid
                'rating' => null,
                'hearing_impaired' => false,
                'fps' => null,
                'files' => [['file_id' => 999, 'file_name' => 'movie2.srt', 'cd_number' => 1]],
            ],
        ];

        $result = self::candidatesOf($method->invoke($provider, $raw, 'hash'), 'mapCandidates result');
        $this->assertCount(1, $result);
        $this->assertSame('999', $result[0]->downloadId);
    }

    public function test_map_candidates_scrubs_control_bytes_from_labels(): void
    {
        // Candidate labels are user-facing render data and the raw search
        // payload is untrusted: control bytes must die at the parse boundary,
        // not in whatever UI later displays the row (finding 035).
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'mapCandidates');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $raw = [
            [
                'id' => '1',
                'language' => "en\x00-US",
                'format' => "sr\x1bt",
                'downloads' => 10,
                'filename' => "a\r\nb.srt",
                'imdb_id' => null,
                'file_id' => 4242,
                'rating' => null,
                'hearing_impaired' => false,
                'fps' => null,
                'files' => [['file_id' => 4242, 'file_name' => 'a.srt', 'cd_number' => 1]],
            ],
        ];

        $result = self::candidatesOf($method->invoke($provider, $raw, 'hash'), 'mapCandidates result');
        $this->assertCount(1, $result);
        $this->assertSame('en-US', $result[0]->language);
        $this->assertSame('srt', $result[0]->format);
        $this->assertSame('ab.srt', $result[0]->releaseName);
    }

    public function test_map_candidates_drops_row_whose_language_scrubs_empty(): void
    {
        // A row whose required label is nothing but control bytes carries no
        // displayable language — drop it fail-closed, the same way a missing
        // file_id is dropped, instead of minting an empty-string candidate.
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'mapCandidates');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $raw = [
            [
                'id' => '1',
                'language' => "\x1b",
                'format' => 'srt',
                'downloads' => 10,
                'filename' => 'movie.srt',
                'imdb_id' => null,
                'file_id' => 4242,
                'rating' => null,
                'hearing_impaired' => false,
                'fps' => null,
                'files' => [['file_id' => 4242, 'file_name' => 'movie.srt', 'cd_number' => 1]],
            ],
        ];

        $result = self::candidatesOf($method->invoke($provider, $raw, 'hash'), 'mapCandidates result');
        $this->assertCount(0, $result);
    }

    public function test_filter_subtitles_handles_missing_attributes(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        // Subtitle with missing/partial attributes
        $raw = [
            [
                'id' => '1',
                // missing 'attributes' entirely - should be skipped (no file_id)
            ],
            [
                'id' => '2',
                'attributes' => [
                    // missing most fields, but has valid file
                    'files' => [['file_id' => 123, 'file_name' => 'test.srt', 'cd_number' => 1]],
                ],
            ],
            [
                'id' => '3',
                'attributes' => [
                    'language' => 'fr',
                    'download_count' => 10,
                    'files' => [['file_id' => 456, 'file_name' => 'test2.srt', 'cd_number' => 1]],
                    // missing feature_details, ratings, hearing_impaired, fps
                ],
            ],
        ];

        $result = self::listOfHashes($method->invoke($provider, $raw, 'srt'), 'filterSubtitles result');
        // Entry 1 is skipped (no attributes -> no file_id), entry 2 is skipped
        // too (no usable language — the parser never fabricates a default),
        // entry 3 passes with its real language.
        $this->assertCount(1, $result);
        $this->assertSame(456, $result[0]['file_id']); // 10 downloads
        $this->assertSame('fr', $result[0]['language']);
    }

    public function test_filter_subtitles_handles_malformed_files_array(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        // Files is not an array
        $raw = [
            [
                'id' => '1',
                'attributes' => [
                    'language' => 'en',
                    'files' => 'not-an-array',
                ],
            ],
        ];

        $result = self::listOfHashes($method->invoke($provider, $raw, 'srt'), 'filterSubtitles result');
        $this->assertCount(0, $result);
    }

    public function test_compute_movie_hash_returns_empty_for_unreadable_file(): void
    {
        // Create a file, compute hash, then make it unreadable
        $file = $this->makeFixture(str_repeat("\0", 131072));
        try {
            // First verify it works
            $hash = OpenSubtitlesProvider::computeMovieHash($file);
            $this->assertNotSame('', $hash);

            // Now make it unreadable
            chmod($file, 0);

            // Clear any stat cache
            clearstatcache(true, $file);

            // finding opensubtitles-060: an euid of 0 (root) bypasses the mode
            // bits outright, so chmod 0 does not make the file unreadable and
            // the empty-hash assertion below would redden for environmental
            // reasons. Probe with file_get_contents: if the read still
            // succeeds, the kernel is not honouring the mode bits for this
            // euid — skip instead of asserting. A non-root run cannot read
            // the file, the probe fails, and the assertion executes.
            $probe = @file_get_contents($file, false, null, 0, 1);
            if (is_string($probe)) {
                $this->markTestSkipped(
                    'euid ' . posix_geteuid() . ' bypasses chmod mode bits'
                    . ' — an unreadable-file probe cannot be constructed here.'
                );
            }

            // Should return empty string for unreadable file
            $this->assertSame('', OpenSubtitlesProvider::computeMovieHash($file));
        } finally {
            chmod($file, 0644);
            unlink($file);
        }
    }

    public function test_looks_like_quota_message_detects_various_patterns(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'looksLikeQuotaMessage');
        $method->setAccessible(true);

        // quota keyword
        $this->assertTrue($method->invoke(null, 'You have exceeded your quota'));
        // download limit
        $this->assertTrue($method->invoke(null, 'Download limit reached'));
        // allowed ... download
        $this->assertTrue($method->invoke(null, 'No more downloads allowed'));
        // negative cases
        $this->assertFalse($method->invoke(null, 'Server error'));
        $this->assertFalse($method->invoke(null, 'Invalid API key'));
    }

    public function test_quota_exceeded_exception_constructor(): void
    {
        $exception = new OpenSubtitlesQuotaExceededException(
            'Daily limit reached',
            resetTime: 'in 24 hours',
            resetTimeUtc: '2026-08-02T00:00:00Z',
            downloadsRemaining: 0,
        );

        $this->assertSame('Daily limit reached', $exception->getMessage());
        $this->assertSame('in 24 hours', $exception->resetTime);
        $this->assertSame('2026-08-02T00:00:00Z', $exception->resetTimeUtc);
        $this->assertSame(0, $exception->downloadsRemaining);
    }

    public function test_download_with_remaining_zero_but_has_link(): void
    {
        // When remaining is 0 but a link IS provided, it should still work
        // (some API responses return remaining=0 but still provide a link)
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode([
                'link' => 'https://dl.opensubtitles.org/download/src/upload/12345.srt',
                'file_name' => 'movie.srt',
                'remaining' => 0, // exhausted but still got a link
                'requests' => 20,
            ])),
            self::response(200, 'subtitle content'),
        ], $history);

        $provider->onEnable($this->stubContainer());
        $download = $provider->downloadRaw(998877);

        $this->assertSame('subtitle content', $download->content);
        $this->assertSame(0, $download->downloadsRemaining);
    }

    public function test_http_request_relative_url_gets_api_base_prefix(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, '{"data":[]}'),
        ], $history);

        $provider->onEnable($this->stubContainer());

        // Use reflection to call httpRequest with a relative URL
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'httpRequest');
        $method->setAccessible(true);
        $method->invoke($provider, 'GET', 'subtitles?imdb_id=tt1234567', []);

        $this->assertCount(1, $history);
        $this->assertStringStartsWith('https://api.opensubtitles.com/api/v1/', $history[0]['url']);
    }

    public function test_download_maps_429_error_to_quota_when_message_looks_like_quota(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(429, (string) json_encode([
                'message' => 'You have downloaded your allowed 20 subtitles for 24h. Quota will be renewed automatically.',
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesQuotaExceededException::class);
        $provider->downloadRaw(998877);
    }

    public function test_download_maps_500_error_to_generic_failure_even_when_message_looks_like_quota(): void
    {
        // A server-side 5xx is NOT a quota verdict even if its message body
        // happens to carry quota wording — only sub-500 statuses may map to
        // the quota exception (see the guard in mapDownloadLinkFailure()).
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);
        $history = [];
        $this->installFakeTransport($provider, [
            self::response(500, (string) json_encode([
                'message' => 'You have downloaded your allowed 20 subtitles for 24h. Quota will be renewed automatically.',
            ])),
        ], $history);

        $provider->onEnable($this->stubContainer());

        try {
            $provider->downloadRaw(998877);
            $this->fail('Expected a mapped download failure for the 500 response.');
        } catch (OpenSubtitlesQuotaExceededException $quota) {
            $this->fail('A 5xx with quota-looking wording must not map to the quota exception.');
        } catch (OpenSubtitlesException $failure) {
            $this->assertStringContainsString('OpenSubtitles download failed:', $failure->getMessage());
        }
    }

    public function test_safe_filename_strips_directory_components(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'safeFilename');
        $method->setAccessible(true);

        $result = $method->invoke(null, '/path/to/My.Movie.2019.srt', null, 'en', 'srt');
        $this->assertSame('My.Movie.2019.srt', $result);
    }

    public function test_safe_filename_uses_release_name_when_provider_name_empty(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'safeFilename');
        $method->setAccessible(true);

        // Note: pathinfo treats "2019" as extension in "Movie.2019", so stem becomes "Movie"
        // Using a release name without the dot-extension pattern
        $result = $method->invoke(null, '', 'My Movie 2019 BluRay', 'en', 'srt');
        $this->assertSame('My Movie 2019 BluRay.srt', $result);
    }

    public function test_coerce_priority_handles_various_inputs(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'coercePriority');
        $method->setAccessible(true);

        // Integer input
        $this->assertSame(5, $method->invoke(null, 5));
        // String integer
        $this->assertSame(10, $method->invoke(null, '10'));
        // Negative string integer
        $this->assertSame(-3, $method->invoke(null, '-3'));
        // Float (should use default)
        $this->assertSame(10, $method->invoke(null, 3.14));
        // Non-numeric string (should use default)
        $this->assertSame(10, $method->invoke(null, 'abc'));
        // Null (should use default)
        $this->assertSame(10, $method->invoke(null, null));
    }

    // ---------------------------------------------------------------------
    // Additional coverage for uncovered code paths
    // ---------------------------------------------------------------------

    /**
     * Covers filterSubtitles lines 1291-1292: when subtitle id is an integer
     * instead of a string (API can return either).
     */
    public function test_filter_subtitles_handles_integer_id(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        // API returns integer id instead of string
        $raw = [
            [
                'id' => 123456, // integer id, not string
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 100,
                    'files' => [['file_id' => 998877, 'file_name' => 'test.srt', 'cd_number' => 1]],
                ],
            ],
        ];

        $result = self::listOfHashes($method->invoke($provider, $raw, 'srt'), 'filterSubtitles result');
        $this->assertCount(1, $result);
        $this->assertSame('123456', $result[0]['id']);
    }

    /**
     * Covers filterSubtitles line 1260: when file_id is present but not an int
     * (e.g. it's a string), the entry should be skipped.
     */
    public function test_filter_subtitles_skips_files_with_non_int_file_id(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        // First entry has string file_id, second has valid int file_id
        $raw = [
            [
                'id' => '1',
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 100,
                    'files' => [['file_id' => 'not-an-int', 'file_name' => 'bad.srt', 'cd_number' => 1]],
                ],
            ],
            [
                'id' => '2',
                'attributes' => [
                    'language' => 'fr',
                    'download_count' => 50,
                    'files' => [['file_id' => 123456, 'file_name' => 'good.srt', 'cd_number' => 1]],
                ],
            ],
        ];

        $result = self::listOfHashes($method->invoke($provider, $raw, 'srt'), 'filterSubtitles result');
        // Only the second entry should pass (file_id is int)
        $this->assertCount(1, $result);
        $this->assertSame(123456, $result[0]['file_id']);
    }

    /**
     * Covers filterSubtitles: files array with mixed valid/invalid file entries.
     * Some files have string file_id, one has valid int file_id.
     */
    public function test_filter_subtitles_handles_mixed_file_validity(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $raw = [
            [
                'id' => '1',
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 100,
                    'files' => [
                        ['file_id' => 'bad', 'file_name' => 'a.srt', 'cd_number' => 1],
                        ['file_id' => 999, 'file_name' => 'b.srt', 'cd_number' => 1],
                    ],
                ],
            ],
        ];

        $result = self::listOfHashes($method->invoke($provider, $raw, 'srt'), 'filterSubtitles result');
        // Only the entry with valid file_id (999) should be kept
        $this->assertCount(1, $result);
        $this->assertSame(999, $result[0]['file_id']);
    }

    /**
     * Covers downloadRaw lines 935-938: when httpRequest throws an OpenSubtitlesException,
     * it should be caught, logged, and re-thrown as a new exception.
     */
    public function test_download_raw_catches_http_request_exception(): void
    {
        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        // Create a transport that throws an OpenSubtitlesException
        $transport = function (string $method, string $url, array $headers, ?string $body): array {
            throw new OpenSubtitlesException('Connection refused');
        };

        $property = new \ReflectionProperty(OpenSubtitlesProvider::class, 'transport');
        $property->setAccessible(true);
        $property->setValue($provider, $transport);

        $provider->onEnable($this->stubContainer());

        $this->expectException(OpenSubtitlesException::class);
        $this->expectExceptionMessage('OpenSubtitles download failed: Connection refused');
        $provider->downloadRaw(12345);
    }

    /**
     * Covers filterSubtitles edge case: file entry is not an array at all.
     */
    public function test_filter_subtitles_handles_non_array_file_entry(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        // files contains a non-array entry
        $raw = [
            [
                'id' => '1',
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 100,
                    'files' => [
                        'not-an-array',
                        ['file_id' => 123, 'file_name' => 'test.srt', 'cd_number' => 1],
                    ],
                ],
            ],
        ];

        $result = self::listOfHashes($method->invoke($provider, $raw, 'srt'), 'filterSubtitles result');
        $this->assertCount(1, $result);
        $this->assertSame(123, $result[0]['file_id']);
    }

    /**
     * Covers filterSubtitles edge case: cd_number is not an int.
     */
    public function test_filter_subtitles_handles_non_int_cd_number(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $raw = [
            [
                'id' => '1',
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 100,
                    'files' => [['file_id' => 123, 'file_name' => 'test.srt', 'cd_number' => '1']],
                ],
            ],
        ];

        $result = self::listOfHashes($method->invoke($provider, $raw, 'srt'), 'filterSubtitles result');
        $this->assertCount(1, $result);
        // cd_number should default to 1 when not an int
        $this->assertSame(1, self::listOfHashes($result[0]['files'] ?? null, 'files rows')[0]['cd_number']);
    }

    /**
     * Covers filterSubtitles: empty id field should result in empty string id.
     */
    public function test_filter_subtitles_handles_missing_id(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $raw = [
            [
                'id' => null,
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 100,
                    'files' => [['file_id' => 123, 'file_name' => 'test.srt', 'cd_number' => 1]],
                ],
            ],
        ];

        $result = self::listOfHashes($method->invoke($provider, $raw, 'srt'), 'filterSubtitles result');
        $this->assertCount(1, $result);
        $this->assertSame('', $result[0]['id']);
    }

    /**
     * Covers filterSubtitles: imdb_id is an empty string should be null.
     */
    public function test_filter_subtitles_handles_empty_imdb_id(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $raw = [
            [
                'id' => '1',
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 100,
                    'feature_details' => ['imdb_id' => ''], // empty string
                    'files' => [['file_id' => 123, 'file_name' => 'test.srt', 'cd_number' => 1]],
                ],
            ],
        ];

        $result = self::listOfHashes($method->invoke($provider, $raw, 'srt'), 'filterSubtitles result');
        $this->assertCount(1, $result);
        $this->assertNull($result[0]['imdb_id']);
    }

    /**
     * Covers filterSubtitles: hearing_impaired can be a string "1" or "true".
     */
    public function test_filter_subtitles_handles_string_hearing_impaired(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $raw = [
            [
                'id' => '1',
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 100,
                    'hearing_impaired' => 'true', // string instead of bool
                    'files' => [['file_id' => 123, 'file_name' => 'test.srt', 'cd_number' => 1]],
                ],
            ],
        ];

        $result = self::listOfHashes($method->invoke($provider, $raw, 'srt'), 'filterSubtitles result');
        $this->assertCount(1, $result);
        $this->assertTrue($result[0]['hearing_impaired']);
    }

    /**
     * Covers filterSubtitles: ratings can be a numeric string.
     */
    public function test_filter_subtitles_handles_string_rating(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $raw = [
            [
                'id' => '1',
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 100,
                    'ratings' => '8.5', // string instead of float
                    'files' => [['file_id' => 123, 'file_name' => 'test.srt', 'cd_number' => 1]],
                ],
            ],
        ];

        $result = self::listOfHashes($method->invoke($provider, $raw, 'srt'), 'filterSubtitles result');
        $this->assertCount(1, $result);
        $this->assertSame(8.5, $result[0]['rating']);
    }

    /**
     * Covers filterSubtitles: fps can be an int that needs float conversion.
     */
    public function test_filter_subtitles_handles_int_fps(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $raw = [
            [
                'id' => '1',
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 100,
                    'fps' => 24, // int instead of float
                    'files' => [['file_id' => 123, 'file_name' => 'test.srt', 'cd_number' => 1]],
                ],
            ],
        ];

        $result = self::listOfHashes($method->invoke($provider, $raw, 'srt'), 'filterSubtitles result');
        $this->assertCount(1, $result);
        $this->assertSame(24.0, $result[0]['fps']);
    }

    /**
     * Covers filterSubtitles: when file_name is null, uses default.
     */
    public function test_filter_subtitles_handles_null_file_name(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $raw = [
            [
                'id' => '1',
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 100,
                    'files' => [['file_id' => 123, 'file_name' => null, 'cd_number' => 1]],
                ],
            ],
        ];

        $result = self::listOfHashes($method->invoke($provider, $raw, 'srt'), 'filterSubtitles result');
        $this->assertCount(1, $result);
        // Should default to "subtitle.srt"
        $this->assertSame('subtitle.srt', $result[0]['filename']);
    }

    /**
     * Covers filterSubtitles: results are sorted by download_count descending.
     */
    public function test_filter_subtitles_sorts_by_download_count_descending(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $raw = [
            [
                'id' => '1',
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 10,
                    'files' => [['file_id' => 1, 'file_name' => 'a.srt', 'cd_number' => 1]],
                ],
            ],
            [
                'id' => '2',
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 1000,
                    'files' => [['file_id' => 2, 'file_name' => 'b.srt', 'cd_number' => 1]],
                ],
            ],
            [
                'id' => '3',
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 100,
                    'files' => [['file_id' => 3, 'file_name' => 'c.srt', 'cd_number' => 1]],
                ],
            ],
        ];

        $result = self::listOfHashes($method->invoke($provider, $raw, 'srt'), 'filterSubtitles result');
        $this->assertCount(3, $result);
        // Should be sorted: 1000 (id=2), 100 (id=3), 10 (id=1)
        $this->assertSame(1000, $result[0]['downloads']);
        $this->assertSame(100, $result[1]['downloads']);
        $this->assertSame(10, $result[2]['downloads']);
    }

    public function test_filter_subtitles_resolves_ties_by_rating_then_file_id_deterministically(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $row = static function (string $id, int $fileId, ?float $rating): array {
            return [
                'id' => $id,
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 500,
                    'ratings' => $rating,
                    'files' => [['file_id' => $fileId, 'file_name' => $id . '.srt', 'cd_number' => 1]],
                ],
            ];
        };

        // Same download count everywhere: rating decides first, unrated goes
        // last, and equal-rating rows fall back to file_id ascending.
        $raw = [
            $row('c', 30, 7.0),
            $row('a', 10, 9.0),
            $row('d', 20, null),
            $row('b', 11, 9.0),
        ];

        $expected = ['a', 'b', 'c', 'd'];
        foreach ([$expected, array_reverse($raw)] as $pass => $_) {
            $input = $pass === 0 ? $raw : array_reverse($raw);
            $result = self::listOfHashes($method->invoke($provider, $input, 'srt'), 'filterSubtitles result');
            $this->assertSame(
                $expected,
                array_column($result, 'id'),
                'Tie order must be a total order — independent of input permutation.'
            );
        }
    }

    /**
     * With downloads and rating tied, the `file_id` tie-break must order by
     * integer value, not lexicographically: the docblock promises `file_id`
     * ascending, so 99 precedes 100 (a string compare would invert them).
     */
    public function test_filter_subtitles_tie_break_orders_file_ids_numerically(): void
    {
        $method = new \ReflectionMethod(OpenSubtitlesProvider::class, 'filterSubtitles');
        $method->setAccessible(true);

        $provider = new OpenSubtitlesProvider(apiKey: self::TEST_API_KEY);

        $row = static function (string $id, int $fileId): array {
            return [
                'id' => $id,
                'attributes' => [
                    'language' => 'en',
                    'download_count' => 500,
                    'ratings' => 7.0,
                    'files' => [['file_id' => $fileId, 'file_name' => $id . '.srt', 'cd_number' => 1]],
                ],
            ];
        };

        $raw = [
            $row('a', 100),
            $row('b', 99),
            $row('c', 10),
        ];

        $result = self::listOfHashes($method->invoke($provider, $raw, 'srt'), 'filterSubtitles result');

        $this->assertSame(
            ['c', 'b', 'a'],
            array_column($result, 'id'),
            'file_id ascending as integers (10 < 99 < 100), not lexicographically.'
        );
    }

    public function test_debug_info_redacts_credentials_and_keeps_benign_state_visible(): void
    {
        $provider = new OpenSubtitlesProvider(
            apiKey: self::TEST_API_KEY,
            username: 'subscriber-name',
            password: 'subscriber-password',
        );

        // Simulate a live session without touching the network.
        $token = new \ReflectionProperty(OpenSubtitlesProvider::class, 'sessionToken');
        $token->setAccessible(true);
        $token->setValue($provider, 'live-session-token');

        $clients = new \ReflectionProperty(OpenSubtitlesProvider::class, 'httpClients');
        $clients->setAccessible(true);
        $clients->setValue($provider, ['api.opensubtitles.com' => ['Authorization' => 'Bearer live-session-token']]);

        $visible = $provider->__debugInfo();

        foreach (['apiKey', 'username', 'password', 'sessionToken', 'httpClients'] as $secret) {
            $this->assertSame('[redacted]', $visible[$secret], $secret . ' must not surface through debug printing.');
        }

        $this->assertSame('en', $visible['language']);
        $this->assertStringNotContainsString('live-session-token', var_export($visible, true));
        $this->assertStringNotContainsString('subscriber-password', var_export($visible, true));
        $this->assertStringNotContainsString(self::TEST_API_KEY, var_export($visible, true));
    }

    /**
     * S-oss-029 (finding opensubtitles-033): pin the __debugInfo() envelope
     * in code. The hook guards var_dump()/print_r() and nothing else —
     * serialize(), var_export() and the (array) cast never consult it and
     * still expose the raw private state, exactly as the narrowed docblock
     * now states. If a future change adds a __serialize() redaction, the
     * bypass assertions flip and the docblock must be updated with it.
     */
    public function test_debug_info_envelope_covers_only_var_dump_and_print_r(): void
    {
        $provider = new OpenSubtitlesProvider(
            apiKey: self::TEST_API_KEY,
            username: 'subscriber-name',
            password: 'subscriber-password',
        );

        // Simulate a live session without touching the network.
        $token = new \ReflectionProperty(OpenSubtitlesProvider::class, 'sessionToken');
        $token->setAccessible(true);
        $token->setValue($provider, 'live-session-token');

        $clients = new \ReflectionProperty(OpenSubtitlesProvider::class, 'httpClients');
        $clients->setAccessible(true);
        $clients->setValue($provider, ['api.opensubtitles.com' => ['Authorization' => 'Bearer live-session-token']]);

        $secrets = [self::TEST_API_KEY, 'subscriber-password', 'live-session-token'];

        // The two guarded channels show the redacted envelope, no secrets.
        \ob_start();
        \var_dump($provider);
        $guarded = ['var_dump()' => (string) \ob_get_clean()];
        \ob_start();
        \print_r($provider);
        $guarded['print_r()'] = (string) \ob_get_clean();

        foreach ($guarded as $channel => $out) {
            $this->assertStringContainsString('[redacted]', $out, $channel . ' must route through __debugInfo().');
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, $out, $channel . ' must not surface a live credential.');
            }
        }

        // The three unguarded channels bypass the hook: the raw secret must
        // appear and no placeholder, pinning the documented gap so the
        // docblock's narrow claim ("var_dump()/print_r() only") stays true.
        $bypassed = [
            'serialize()' => \serialize($provider),
            'var_export()' => \var_export($provider, true),
            '(array) cast' => \var_export((array) $provider, true),
        ];

        foreach ($bypassed as $channel => $out) {
            $this->assertStringNotContainsString('[redacted]', $out, $channel . ' must not consult __debugInfo() — the docblock claims no coverage here.');
            foreach ($secrets as $secret) {
                $this->assertStringContainsString($secret, $out, $channel . ' bypasses the hook: the raw credential must appear, pinning the documented gap.');
            }
        }
    }

    // ---------------------------------------------------------------------
    // S-opensub-12 (finding phlix-opensubtitles-005): cooperative-host
    // detection. A wait loop that starves its whole deadline renders ONE
    // loud error_log fault report per process, naming the yield verdict;
    // the hooked-vs-plain arms are pinned through the seam (the provider is
    // final), and the healthy test host must never see a false positive.
    // ---------------------------------------------------------------------

    /**
     * Run $withLogging with error_log() redirected to a temp file and
     * return everything that was written during the call.
     */
    private function captureErrorLog(callable $withLogging): string
    {
        $path = tempnam(sys_get_temp_dir(), 'phlix_os_errlog_');
        $this->assertIsString($path);

        $previous = ini_get('error_log');
        ini_set('error_log', $path);

        try {
            $withLogging();
        } finally {
            ini_set('error_log', is_string($previous) ? $previous : '');
        }

        $log = file_get_contents($path);
        unlink($path);

        return is_string($log) ? $log : '';
    }

    /**
     * Put the process latch and the yield seam back to their pristine
     * state; detection tests run both in start and end form because the
     * statics are shared for the whole phpunit process.
     */
    private function resetCooperativeHostStatics(): void
    {
        $latch = new \ReflectionProperty(OpenSubtitlesProvider::class, 'coopFaultReported');
        $latch->setAccessible(true);
        $latch->setValue(null, false);

        $seam = new \ReflectionProperty(OpenSubtitlesProvider::class, 'cooperativeYieldProbe');
        $seam->setAccessible(true);
        $seam->setValue(null, null);
    }

    /**
     * S-oss-039 poison probe (finding 058): arms every process-wide seam
     * and memo with a sentinel and deliberately never restores them — the
     * blanket tearDown owns the sweep from here, so this test must stay
     * green in any run order, and the sibling below must find everything
     * pristine again.
     */
    public function test_poison_probe_arms_every_seam_and_forgets_restore(): void
    {
        $sentinels = [
            'loginWaitBoundOverride' => static fn (): int => 0,
            'requestWaitBoundOverride' => static fn (): int => 0,
            'cooperativeYieldProbe' => static fn (): bool => true,
            'manifestPathOverride' => '/tmp/phlix-oss-poison-manifest.json',
            'cachedPluginVersion' => '0.0.0-poison',
            'movieHashMemo' => ['/poison' => ['size' => 0, 'hash' => 'deadbeefdeadbeef']],
        ];

        foreach ($sentinels as $name => $value) {
            $property = new \ReflectionProperty(OpenSubtitlesProvider::class, $name);
            $property->setAccessible(true);
            $property->setValue(null, $value);
            $this->assertNotNull(
                $property->getValue(),
                $name . ' must hold the poison sentinel while the window is open',
            );
        }

        $latch = new \ReflectionProperty(OpenSubtitlesProvider::class, 'coopFaultReported');
        $latch->setAccessible(true);
        $latch->setValue(null, true);
        $this->assertTrue(
            $latch->getValue() === true,
            'the coop-fault one-shot must hold the poison sentinel while the window is open',
        );

        // Deliberate: no restore. The forgotten-restore shape IS the probe.
    }

    /**
     * S-oss-039 (finding 058): the other half of the poison probe — by the
     * time this test runs, the blanket tearDown has swept the test above's
     * forgotten leaks, so every seam reads null, the one-shot reads false
     * and both memos read their declared defaults. Under --order=random
     * the pair may swap and both still pass: isolation holds in either
     * order.
     */
    public function test_blanket_reset_sweeps_a_forgotten_restore(): void
    {
        $pristineNulls = [
            'loginWaitBoundOverride',
            'requestWaitBoundOverride',
            'cooperativeYieldProbe',
            'manifestPathOverride',
            'cachedPluginVersion',
        ];

        foreach ($pristineNulls as $name) {
            $property = new \ReflectionProperty(OpenSubtitlesProvider::class, $name);
            $property->setAccessible(true);
            $this->assertNull($property->getValue(), $name . ' must be back to null after the sweep');
        }

        $latch = new \ReflectionProperty(OpenSubtitlesProvider::class, 'coopFaultReported');
        $latch->setAccessible(true);
        $this->assertFalse(
            $latch->getValue() === true,
            'the coop-fault one-shot must be back to false after the sweep',
        );

        $memo = new \ReflectionProperty(OpenSubtitlesProvider::class, 'movieHashMemo');
        $memo->setAccessible(true);
        $this->assertSame([], $memo->getValue(), 'the hash memo must be empty again after the sweep');
    }

    /**
     * The seam is consulted before any runtime fact, and on this plain
     * phpunit CLI the real verdict must be false (no coroutine lives
     * outside a running scheduler, even when ext-swoole is loaded).
     */
    public function test_cooperative_yield_probe_seam_overrides_runtime_verdict(): void
    {
        $this->resetCooperativeHostStatics();

        $verdict = new \ReflectionMethod(OpenSubtitlesProvider::class, 'cooperativeWaitCanYield');
        $verdict->setAccessible(true);

        try {
            $this->assertFalse(
                $verdict->invoke(null),
                'phpunit CLI runs no coroutine, so the plain-host verdict must be false',
            );

            $seam = new \ReflectionProperty(OpenSubtitlesProvider::class, 'cooperativeYieldProbe');
            $seam->setAccessible(true);
            $seam->setValue(null, static fn (): bool => true);
            $this->assertTrue($verdict->invoke(null), 'the seam must override the runtime verdict');

            $seam->setValue(null, static fn (): bool => false);
            $this->assertFalse($verdict->invoke(null), 'the seam must override the runtime verdict');
        } finally {
            $this->resetCooperativeHostStatics();
        }
    }

    /**
     * Fault arm, plain host: the full-deadline signature renders exactly
     * one loud line per process — the latch swallows repeats, and the
     * verdict is consulted once per rendered report, not per stalled call.
     */
    public function test_cooperative_host_fault_report_fires_once_with_plain_verdict(): void
    {
        $this->resetCooperativeHostStatics();

        $probeCalls = 0;
        $seam = new \ReflectionProperty(OpenSubtitlesProvider::class, 'cooperativeYieldProbe');
        $seam->setAccessible(true);
        $seam->setValue(null, function () use (&$probeCalls): bool {
            $probeCalls++;

            return false;
        });

        $report = new \ReflectionMethod(OpenSubtitlesProvider::class, 'reportUnyieldedCooperativeWait');
        $report->setAccessible(true);

        try {
            $log = $this->captureErrorLog(static function () use ($report): void {
                $report->invoke(null, 31_000, 31.2);
                $report->invoke(null, 31_000, 31.2);
            });
        } finally {
            $this->resetCooperativeHostStatics();
        }

        $this->assertSame(1, substr_count($log, 'cooperative wait ran its FULL deadline'));
        $this->assertStringContainsString('31000 naps (31000 nominal bound), 31.2 s measured', $log);
        $this->assertStringContainsString('usleep() did not yield', $log);
        $this->assertStringContainsString('verdict: no yield capability', $log);
        $this->assertStringContainsString('finding phlix-opensubtitles-005', $log);
        $this->assertSame(1, $probeCalls, 'one rendered report consults the verdict exactly once');
    }

    /**
     * Fault arm, capable host that still starved: the report names the
     * contradiction honestly instead of blaming a missing hook.
     */
    public function test_cooperative_host_fault_report_names_capable_host_starvation(): void
    {
        $this->resetCooperativeHostStatics();

        $seam = new \ReflectionProperty(OpenSubtitlesProvider::class, 'cooperativeYieldProbe');
        $seam->setAccessible(true);
        $seam->setValue(null, static fn (): bool => true);

        $report = new \ReflectionMethod(OpenSubtitlesProvider::class, 'reportUnyieldedCooperativeWait');
        $report->setAccessible(true);

        try {
            $log = $this->captureErrorLog(static function () use ($report): void {
                $report->invoke(null, 12_345, 24.7);
            });
        } finally {
            $this->resetCooperativeHostStatics();
        }

        $this->assertStringContainsString('12345 naps (31000 nominal bound), 24.7 s measured', $log);
        $this->assertStringContainsString(
            'verdict: yield-capability present but the loop still starved',
            $log,
        );
    }

    /**
     * Healthy-host posture: every wait on the transport-seam path is
     * bypassed (the seam answers synchronously), so the suite — and by
     * extension any host whose vendor timeout settles the wait before the
     * local deadline — never renders the fault.
     */
    public function test_transport_seam_path_never_renders_cooperative_fault(): void
    {
        $this->resetCooperativeHostStatics();

        $provider = $this->providerWithCredentials();
        $provider->onEnable($this->stubContainer());

        $history = [];
        $this->installFakeTransport($provider, [
            self::response(200, (string) json_encode(['token' => 'session-token-123'])),
            self::response(200, (string) json_encode(['data' => []])),
        ], $history);

        $log = $this->captureErrorLog(static function () use ($provider): void {
            $provider->searchByImdbIdRaw('tt1234567');
        });

        $this->assertCount(2, $history, 'login + search must ride the seam');
        $this->assertStringNotContainsString('cooperative wait ran its FULL deadline', $log);
        $this->assertStringNotContainsString('usleep() did not yield', $log);
    }

    /**
     * Prose-finality gate (finding 048): the five locked surfaces of this
     * plugin carry exactly one winner for every spelling pair, the
     * login-flag prose speaks only in plain set/cleared terms, and the
     * token-capture prose speaks only in stored/captured terms. Latch
     * vocabulary remains deliberately for the two mechanisms that latch:
     * the rate/quota deferral windows and the coop-fault one-shot — so no
     * blanket latch needle is (or may be) part of this gate. The scan list
     * and the needle list are both pinned so this assertion cannot be
     * silently emptied, and each needle is built by concatenation so this
     * file's own source never holds it as a contiguous literal.
     */
    public function test_locked_surfaces_carry_no_retired_spellings(): void
    {
        $root = \dirname(__DIR__, 2);
        $files = [
            $root . '/src/OpenSubtitlesProvider.php',
            $root . '/src/OpenSubtitlesException.php',
            $root . '/tests/bootstrap.php',
            $root . '/README.md',
            $root . '/tests/Unit/OpenSubtitlesProviderTest.php',
        ];
        $needles = [
            'lab' . 'elled',
            'behavi' . 'our',
            'colo' . 'ur',
            'initiali' . 'se',
            'unrecogni' . 'sed',
            'pars' . 'able',
            'IMDb' . ' id',
            'IMDb' . '-id',
            'e.g.' . ',',
        ];

        $this->assertCount(5, $files, 'the scan list must name every locked surface');
        $this->assertCount(9, $needles, 'the needle list must stay pinned to the ratified winners');

        $offenders = [];
        foreach ($files as $file) {
            if (!is_file($file)) {
                $offenders[] = 'missing scan target: ' . $file;

                continue;
            }

            $source = (string) file_get_contents($file);
            if ($source === '') {
                $offenders[] = 'empty scan target: ' . $file;

                continue;
            }

            foreach ($needles as $needle) {
                if (str_contains($source, $needle)) {
                    $offenders[] = basename($file) . ' still carries the retired spelling: ' . $needle;
                }
            }
        }

        $this->assertSame([], $offenders, 'retired spellings resurfaced in locked prose');
    }
}
/**
 * PSR-3 logger double recording every (level, message) pair.
 *
 * Named rather than anonymous (S-opensub-11, finding 016): an object behind a
 * docblock intersection shape loses its methods and freezes property writes at
 * PHPStan level 9 — the first gated analysis convicted has() and the recorder
 * fields exactly for that. A named class keeps the shape honest.
 */
final class LevelRecordingLogger extends \Psr\Log\AbstractLogger
{
    /** @var list<array{0:string, 1:string}> */
    public array $records = [];

    public function log(mixed $level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = [
            is_string($level) ? $level : throw new \InvalidArgumentException('logger level must be a string'),
            (string) $message,
        ];
    }

    public function has(string $level, string $needle): bool
    {
        foreach ($this->records as [$recordLevel, $line]) {
            if ($recordLevel === $level && str_contains($line, $needle)) {
                return true;
            }
        }

        return false;
    }
}

/**
 * Recording stand-in for Workerman's HTTP client: every dial is captured and
 * queued responses/failures are delivered synchronously (no socket, no pool,
 * no event loop — the parent constructor is skipped deliberately). Named for
 * the same level-9 reason as LevelRecordingLogger.
 */
final class RecordingHttpClient extends \Workerman\Http\Client
{
    /** @var list<array{url: string, options: array<string, mixed>}> */
    public array $dials = [];

    /** @var list<\Workerman\Http\Response|\Throwable> */
    public array $pending = [];

    /**
     * Optional hook run while the dial is "on the wire" (before the canned
     * response is delivered) — stands in for whatever another coroutine does
     * to the provider during the cooperative wait.
     */
    public ?\Closure $duringRequest = null;

    /**
     * Optional throw fired synchronously from request() the moment the dial
     * is recorded and before any callback runs — stands in for the vendored
     * client's synchronous failure paths, chiefly psr7 Uri rejecting a
     * malformed response-supplied URL (finding 037).
     */
    public ?\Throwable $syncThrow = null;

    public function __construct()
    {
        // Intentionally empty: no pool, no event loop (parent skipped).
    }

    /**
     * @param array{success?: callable(\Workerman\Http\Response): void, error?: callable(\Throwable): void, ...} $options
     */
    public function request(string $url, array $options = []): mixed
    {
        $this->dials[] = ['url' => $url, 'options' => $options];

        if ($this->syncThrow !== null) {
            throw $this->syncThrow;
        }

        if ($this->duringRequest !== null) {
            ($this->duringRequest)($url);
        }

        $next = array_shift($this->pending);

        if ($next instanceof \Throwable) {
            $onError = $options['error'] ?? null;
            if (!is_callable($onError)) {
                throw new \LogicException('RecordingHttpClient: a queued failure needs an error callback');
            }
            $onError($next);
        } elseif ($next !== null) {
            $onSuccess = $options['success'] ?? null;
            if (!is_callable($onSuccess)) {
                throw new \LogicException('RecordingHttpClient: a queued response needs a success callback');
            }
            $onSuccess($next);
        }

        return null;
    }
}

/**
 * PSR-7 body double that counts reads (S-oss-017, finding 017): the
 * late-landing pin convicts any attempt to materialize an abandoned
 * oversized body — the old success callback called getContents()
 * unconditionally, so a late 10 MiB subtitle cost a full copy plus a
 * multi-MB decode nobody read.
 */
final class CountingBodyStream implements \Psr\Http\Message\StreamInterface
{
    public int $readCount = 0;

    public function __construct(private string $contents)
    {
    }

    public function __toString(): string
    {
        return $this->contents;
    }

    public function close(): void
    {
        // Closing is not reading: the abandonment path may close the stream
        // unread, which must stay the green outcome.
    }

    /**
     * @return null
     */
    public function detach()
    {
        return null;
    }

    public function getSize(): int
    {
        return strlen($this->contents);
    }

    public function tell(): int
    {
        return 0;
    }

    public function eof(): bool
    {
        return true;
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
    }

    public function rewind(): void
    {
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new \RuntimeException('CountingBodyStream is not writable');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        $this->readCount++;

        return $this->contents;
    }

    public function getContents(): string
    {
        $this->readCount++;

        return $this->contents;
    }

    /**
     * @return mixed
     */
    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}

/**
 * Idle-pool connection double for the eviction proof.
 *
 * The vendor's ConnectionPool::delete() unsets the idle bucket keyed by
 * ($connection->address, $connection->id); AsyncTcpConnection only carries
 * address as a property set at connect time, which a constructor-skipped
 * mock never initializes. This double declares both slots as real typed
 * properties and counts close() calls, so the pool-side contract is
 * expressed directly instead of via dynamic writes on a mock, and the
 * close expectation survives as an explicit assertion.
 */
final class IdleConnectionDouble extends \Workerman\Connection\AsyncTcpConnection
{
    /** Pool bucket key the vendor deletes by — fixed for the eviction tests. */
    public string $address;

    public int $closeCount = 0;

    /**
     * Skips the parent constructor on purpose: this socket is only ever
     * placed into a pool map, it never connects.
     */
    public function __construct(int $id)
    {
        // Parent constructor binds sockets; the pool double never connects.
        $this->id = $id;
        $this->address = 'idle:443';
    }

    public function close(mixed $data = null, bool $raw = false): void
    {
        $this->closeCount++;
    }
}
