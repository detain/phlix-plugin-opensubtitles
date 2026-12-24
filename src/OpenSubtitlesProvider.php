<?php

/**
 * OpenSubtitles subtitle provider plugin for Phlix.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\PluginOpenSubtitles;

use DateTimeImmutable;
use DateTimeZone;
use Phlix\Shared\Plugin\ConfigurableInterface;
use Phlix\Shared\Plugin\LifecycleInterface;
use Phlix\Shared\Plugin\Manifest;
use Phlix\Shared\Subtitle\Exception\QuotaExceeded;
use Phlix\Shared\Subtitle\SubtitleCandidate;
use Phlix\Shared\Subtitle\SubtitleFile;
use Phlix\Shared\Subtitle\SubtitleSourceInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;
use Workerman\Connection\AsyncTcpConnection;
use Workerman\Http\Client;
use Workerman\Http\ConnectionPool;
use Workerman\Http\Response;
use Workerman\Psr7\Uri;

/**
 * OpenSubtitles subtitle provider for Phlix.
 *
 * This plugin integrates with the OpenSubtitles REST API v1 to search
 * and download subtitles for movies and TV shows. It supports search
 * by IMDb ID, filename, and file hash (`moviehash`).
 *
 * ## Boot safety (Workerman/Webman resident memory)
 *
 * The host loads plugins into ~14 long-lived Workerman workers. Blocking I/O
 * in {@see onEnable()} at boot stalls that worker's event loop — every other
 * resident task hangs until it returns, and a boot-time network round-trip
 * across all workers can freeze the service, the defect that forced a
 * production revert of exactly this pattern — so this plugin is split into:
 *
 * - {@see onEnable()} — the cheap "wire" step. Adopts the host logger and marks
 *   the provider enabled. It performs **NO network I/O and never logs in.**
 * - {@see ensureConnected()} — the lazy "connect" step. The first authenticated
 *   API call (search/download) logs in to obtain a session token; never at
 *   boot. Afterwards the token lives until its advertised `expires_in`
 *   deadline passes or the server revokes it (an HTTP 401 on a business call
 *   triggers exactly one refresh-and-retry), and a confirmed credential
 *   rejection suppresses further attempts for the enable cycle. Configured
 *   without username/password the provider stays anonymous — the consumer
 *   key alone works search at lower download limits.
 *
 * ## Non-blocking HTTP
 *
 * All HTTP goes through {@see httpRequest()}, which uses the non-blocking
 * `workerman/http-client` with the canonical cooperative-wait pattern (see
 * phlix-server `CLAUDE.md`). Every connection is dialed with an explicit
 * strict TLS verification context ({@see strictTlsContext()}); the vendored
 * client's verification-off defaults are overridden, never inherited. A
 * closure `$transport` seam lets tests exercise the request/response shaping
 * without an event loop or the network.
 *
 * The pattern presumes a COOPERATIVE HOST: the plugin ships to a Phlix server
 * booted with ext-swoole with the sleep hooks (`SWOOLE_HOOK_SLEEP`) and
 * provider calls dispatched inside a coroutine — otherwise the naps never
 * yield, the vendor callbacks cannot be delivered, and every call degrades
 * into the full ~31 s worker stall this deadline bounds. The degradation is
 * now DECLARED and DETECTED instead of being undeclared luck (finding 005):
 * README "Host runtime requirement" carries the host-capability note, and
 * each real wait tallies its naps on the monotonic clock — a wait that runs
 * its whole bound settled-nowhere renders the non-yielding fault once per
 * process via {@see self::reportUnyieldedCooperativeWait()}, with the
 * capability verdict from {@see self::cooperativeWaitCanYield()} naming the
 * cause. `composer.json` deliberately carries no `ext-swoole` platform
 * require: the host owns the runtime choice.
 *
 * ## Download quota
 *
 * OpenSubtitles enforces a per-account daily download quota, so fetches are
 * strictly on-demand — this plugin never bulk-downloads or loops over results.
 * Quota exhaustion surfaces at two distinct boundaries: the raw public API
 * ({@see downloadRaw()}) throws {@see OpenSubtitlesQuotaExceededException},
 * while the shared-contract entry {@see download()} translates it to
 * {@see \Phlix\Shared\Subtitle\Exception\QuotaExceeded} (which extends
 * `RuntimeException`, NOT `OpenSubtitlesException`) carrying the remaining
 * allowance and reset time — pipeline callers catch the shared type. Once an
 * exhausted window has been reported by the API with a concrete future
 * reset, further raw/contract downloads fail fast locally with the same
 * boundary types until that instant — no network re-dial into a window the
 * vendor declared dead.
 *
 * ## Dispatch
 *
 * {@see subscribedEvents()} returns an empty array; subtitle lookups are driven
 * by the host's subtitle pipeline (Wave 3 `SubtitleSourceInterface`) rather
 * than via PSR-14 events.
 *
 * ## Shared subtitle-source contract (Wave 3 F3)
 *
 * This entry class implements {@see SubtitleSourceInterface} (introduced in
 * phlix-shared v0.42.0) directly, so the host's subtitle-source registry
 * detects it on the entry instance (mirroring how metadata plugins carry
 * {@see \Phlix\Shared\Metadata\MetadataSourceInterface}) and can register /
 * deregister it on plugin enable/disable. The contract methods ({@see getName()},
 * {@see getPriority()}, {@see searchByPath()}, {@see searchByHash()},
 * {@see searchByImdbId()}, {@see download()}) are the host-facing façade; they
 * delegate to the low-level `*Raw` wire methods and map the OpenSubtitles v1
 * JSON:API responses into shared {@see SubtitleCandidate} / {@see SubtitleFile}
 * value objects, translating {@see OpenSubtitlesQuotaExceededException} into the
 * shared {@see QuotaExceeded}.
 *
 * @package Phlix\PluginOpenSubtitles
 * @since 0.1.0
 */
final class OpenSubtitlesProvider implements LifecycleInterface, ConfigurableInterface, SubtitleSourceInterface
{
    /**
     * Canonical, stable source name — the identity the host keys this source on
     * and the value carried in every {@see SubtitleCandidate::$provider}. It must
     * match the name used in the host `subtitles.provider_priority` ordering.
     */
    private const SOURCE_NAME = 'opensubtitles';

    /**
     * Default ranking weight when the admin has not configured one. Lower runs
     * first (0 = highest priority), mirroring middleware-style weights.
     */
    private const DEFAULT_PRIORITY = 10;

    /**
     * API host the plugin's consumer credentials belong to. Used to build
     * {@see API_BASE} and to scope credential headers to their origin.
     */
    private const API_HOST = 'api.opensubtitles.com';

    /**
     * OpenSubtitles API base URL. Keeps a trailing slash; request paths are
     * appended without a leading slash so the `/api/v1` prefix is preserved.
     */
    private const API_BASE = 'https://' . self::API_HOST . '/api/v1/';

    /**
     * Apex domains whose hosts the response-supplied step-2 download link is
     * allowed to name. The OpenSubtitles family serves download links from
     * both apexes (`dl.opensubtitles.org`, `www.opensubtitles.com`) and the
     * set is closed — a link naming any other host is refused ({@see
     * isTrustedDownloadLink()}) so a compromised upstream or account cannot
     * turn this resident worker into a proxy for arbitrary HTTPS endpoints.
     *
     * @var list<string>
     */
    private const DOWNLOAD_LINK_TRUST_DOMAINS = ['opensubtitles.com', 'opensubtitles.org'];

    /**
     * Bytes a response-supplied download link may never carry, refused
     * BEFORE any URL is parsed (finding opensubtitles-008). Each one makes the
     * authority boundary ambiguous between one parser and the next, so the
     * trust decision and the socket target could disagree about which host is
     * actually dialed:
     * - `\` — read as a path separator by some URL consumers but kept inside
     *   the host by PHP's parse_url, so `evil.com\.trusted` can look like a
     *   trusted-suffix host to the gate while the client dials the attacker
     *   name (the backslash-authority differential).
     * - `@` — the userinfo separator; `attacker@trusted` hands the parser the
     *   trusted host while the authority still carries attacker-controlled
     *   userinfo (the userinfo-smuggle differential).
     * - whitespace and control bytes — stripped, replaced (PHP's parse_url
     *   folds an invalid host byte to `_`) or kept inconsistently by different
     *   parsers, and a bare CR/LF is a request-line injection.
     * A download link is a plain `https://host/path` with no userinfo and no
     * reason to name any of these, so the whole class is refused up front and
     * never reaches parse_url, the psr7 Uri the client builds, or the socket.
     *
     * @since 0.7.0
     */
    private const DOWNLOAD_LINK_FORBIDDEN_BYTE_PATTERN = '%[\\\\@\s\x00-\x1F\x7F]%';

    /**
     * The `printf`-class charset gate for a download link: the value must be
     * `https://` followed by nothing but RFC 3986 characters that are safe to
     * echo — unreserved, percent, the sub-delimiters and `:@/?#` — with no
     * byte outside that set (finding opensubtitles-008). It is the positive
     * companion to {@see DOWNLOAD_LINK_FORBIDDEN_BYTE_PATTERN}: the forbidden-
     * byte scan removes the ambiguous authority characters, this allowlist
     * additionally refuses any high/C1 byte, a raw `"`, `<`, `>`, backtick or
     * `{`/`}`/`|`, and anything else neither a legal URL character nor
     * printable. The two are complementary and both load-bearing: `@` passes
     * the charset but is denied by the forbidden scan, and a raw 0x80 byte is
     * missed by the forbidden scan but rejected by the charset.
     *
     * The `D` modifier is load-bearing: without it PCRE's `$` matches before a
     * trailing newline, so a link ending in `\n` would slip the charset. The
     * forbidden-byte scan already catches that newline, and `D` keeps this
     * gate self-contained.
     *
     * @since 0.7.0
     */
    private const DOWNLOAD_LINK_CHARSET_PATTERN = '{^https://[\w.~%/:@?#\[\]!$&\'()*+,;=-]+$}D';

    /**
     * Environment variable an operator sets to the path of a PEM CA bundle to
     * use as the trust anchor for this plugin's HTTPS dials. The naming and
     * posture mirror phlix-hub's `PHLIX_FEDERATION_CA_BUNDLE`: the variable
     * SELECTS a trust anchor, it never weakens verification, and a configured
     * bundle that cannot be read fails loud at client build time
     * ({@see self::strictTlsContext()}) rather than silently degrading to the
     * system store.
     */
    private const CA_BUNDLE_ENV = 'PHLIX_OPENSUBTITLES_CA_BUNDLE';

    /**
     * Default language code when not configured.
     */
    private const DEFAULT_LANGUAGE = 'en';

    /**
     * The token class a configured `language` setting must match.
     *
     * The setting is copied into the `languages` query param of every raw
     * search, so it is bounded to the provider's own vocabulary — letters,
     * digits, `_`, `-` and the `,` separator the API documents for a
     * multi-code filter — and to 64 bytes. Anything else (an estate code with
     * a space, control bytes, a megabyte of filler) collapses to
     * {@see DEFAULT_LANGUAGE} at the configuration boundaries; see
     * {@see applyLanguageSetting()} (finding phlix-opensubtitles-020).
     *
     * @since 0.7.0
     */
    private const LANGUAGE_SETTING_PATTERN = '/^[A-Za-z0-9_,\-]{1,64}$/';

    /**
     * Case-folded aliases from estate BCP-47-style codes to the OpenSubtitles
     * language domain. OpenSubtitles filters by its own set (ISO 639-1 plus
     * legacy specials such as `pb` for Brazilian Portuguese); a raw `pt-BR`
     * filter silently matches nothing there. Keys are lowercase because
     * {@see languageFilter()} folds the looked-up code before matching — the
     * alias hits whatever casing the host carries (finding 038).
     *
     * @var array<string, string>
     */
    private const LANGUAGE_ALIASES = ['pt-br' => 'pb'];

    /**
     * Preferred subtitle format when not configured.
     */
    private const DEFAULT_FORMAT = 'srt';

    /**
     * Formats the configured `format` setting may resolve to.
     *
     * The value is POSTed to the vendor as `sub_format` on every metered
     * download (step 1 of {@see downloadRaw()}), where the API applies the
     * requested conversion server-side — so it must be a format the vendor
     * understands, not arbitrary user text. Anything else the setting carries
     * (case and surrounding whitespace are tolerated) is coerced to
     * {@see DEFAULT_FORMAT} at the configuration boundaries; see
     * {@see normalizeFormat()}.
     */
    private const ALLOWED_FORMATS = ['srt', 'ass', 'vtt'];

    /**
     * HTTP request timeout in seconds.
     */
    private const HTTP_TIMEOUT_SEC = 30;

    /**
     * Most distinct target hosts the process-scoped HTTP client map
     * ({@see $httpClients}) retains at once.
     *
     * The step-2 download link is response-supplied, so its host can rotate
     * across CDN subdomains inside the trust domain indefinitely; without a
     * bound every new name would pin one more client (and its pool, timer
     * and keep-alive sockets) for the life of the worker. Eight covers the
     * fixed API origin plus a working set of download hosts with room to
     * spare; past it the least-recently-used idle host is evicted
     * ({@see httpClientFor()}).
     *
     * @since 0.7.0
     */
    private const MAX_HTTP_CLIENT_HOSTS = 8;

    /**
     * Hard cap (bytes) on any single HTTP response body — search/login/link
     * JSON and downloaded subtitle content alike.
     *
     * Realistic subtitle files range from sub-MiB SRT to a few MiB of
     * style-heavy ASS; 10 MiB sits an order of magnitude above legitimate
     * payloads and far below what threatens a resident worker's memory.
     * An over-cap response fails loud as {@see OpenSubtitlesException} —
     * never truncated, never delivered as a partial or empty "success".
     * On the real transport the `progress` guard in {@see httpRequest()}
     * aborts the stream the moment the cap is crossed, so the oversized body
     * is never fully buffered by the plugin (the vendored workerman client
     * itself has no size option; the throw rides its error path and closes
     * the connection).
     *
     * Worst case DURING a legal-but-large transfer the process holds about
     * 2x the cap for that one download: the vendored client buffers the
     * body while the wait state carries the copy the success callback reads
     * out of it (finding 031). Realistic payloads sit an order of magnitude
     * below the cap, so the doubled tail stays bounded and rare.
     */
    private const MAX_RESPONSE_BYTES = 10_485_760;

    /**
     * Byte budget under which the body of a LATE-LANDING response (one that
     * arrives after the cooperative wait abandoned it, {@see
     * feedLatchesAfterAbandonment()}) is materialized and decoded to look for
     * rate/quota declarations (finding 017).
     *
     * An honest API declaration — a 429 with `Retry-After`, or a step-1
     * envelope carrying `remaining`/`reset_time_utc` — is a few KiB at most;
     * 64 KiB sits an order of magnitude above that while staying two orders
     * below {@see MAX_RESPONSE_BYTES}. Past the budget the landing is a
     * payload, not a declaration: its stream is closed unread, so a late
     * 10 MiB subtitle body costs no copy and no decode for a caller who
     * already gave up. The `progress` guard's running byte total is the
     * size signal — the body never has to be read to know it is too big
     * to be a declaration.
     */
    private const LATE_FEED_JSON_BUDGET_BYTES = 65_536;

    /**
     * Maximum JSON nesting depth accepted by every provider decode
     * (finding opensubtitles-009).
     *
     * The honest API envelopes — login token, search page, step-1 link —
     * nest a handful of levels deep; 64 sits an order of magnitude above
     * that. PHP's json_decode default is 512, so a legal-by-size body
     * nested past the real contract (a 10 MiB `[[1,1,...]]` document)
     * expands into hundreds of MB of intermediate arrays inside the
     * resident worker before any caller logic can reject it. With the cap
     * the over-deep document decodes to null at the offending level —
     * never partially built — and rides each endpoint's existing loud
     * "not a valid JSON envelope" refusal. The byte cap measures the
     * wire; this measures what the wire inflates INTO.
     */
    private const MAX_DECODE_DEPTH = 64;

    /**
     * Row budget for one search envelope, enforced BEFORE the filter/sort
     * loop (finding opensubtitles-009).
     *
     * The REST v1 gateway caps a page at 100 rows (`per_page` maximum) and
     * this plugin never follows pagination ({@see searchSubtitles()}), so
     * an envelope carrying more is a broken gateway or an amplification
     * payload: a million tiny rows would otherwise walk the whole
     * filter/sort loop — per-row field gates, the total-order usort, and
     * the materialized copies behind them — on the way to an empty or
     * hostile result. 1000 sits one order of magnitude above the largest
     * honest page. An over-budget envelope fails loud as
     * {@see OpenSubtitlesException} — never truncated to the budget,
     * never delivered as a partial page.
     */
    private const MAX_ROWS = 1000;

    /**
     * Chunk size (bytes) read from the head and tail of a media file for the
     * OpenSubtitles `moviehash` — 64 KiB, per the algorithm specification.
     */
    private const HASH_CHUNK_SIZE = 65536;

    /**
     * Cap on {@see self::$movieHashMemo} entries.
     *
     * The memo exists to absorb repeat hashing of the working set (contract
     * retries, and the per-item hash-miss that makes the fallback flow pay a
     * second filename search), not to cache a whole media library in a
     * resident worker. On overflow the cache is cleared wholesale — coarse
     * but predictable, bounding the footprint to a few tens of KiB instead
     * of letting it grow with every path ever scanned.
     */
    private const MOVIE_HASH_MEMO_MAX = 512;

    /**
     * Contact identity appended to the outgoing User-Agent.
     *
     * OpenSubtitles' API terms require a descriptive User-Agent that carries a
     * contact route for third-party integrations; non-descriptive or
     * contact-less agents are rate-limited and can get the consumer key — and
     * with it every Phlix instance sharing the build — banned. The project
     * repository (issue tracker reachable by the vendor) is the stable
     * contact route; forks and derivatives MUST replace it with their own
     * (see the README "User-Agent & OpenSubtitles ToS" section).
     */
    private const USER_AGENT_CONTACT_URL = 'https://github.com/detain/phlix-plugin-opensubtitles';

    /**
     * Token class for the version segment of the User-Agent (finding
     * phlix-opensubtitles-007).
     *
     * The manifest's `version` is copied verbatim into the UA of every
     * request — API origin and trusted download hosts alike — and the shared
     * {@see Manifest::fromArray()} accepts any string as a version, so a
     * tampered or catalog-supplied manifest could otherwise split the
     * outbound request or inflate every UA with junk. Admit only a
     * semver-shaped token: a leading digit, then up to 31 further bytes of
     * digits, ASCII letters, "." and "-", anchored with /D so a trailing
     * newline can never pass the end anchor. Anything else renders the
     * `'unknown'` sentinel ({@see pluginVersion()}).
     */
    private const UA_VERSION_PATTERN = '/^[0-9][0-9A-Za-z.\-]{0,31}$/D';

    /**
     * Seconds subtracted from a login-advertised `expires_in` when computing
     * the local token deadline, so a token is refreshed slightly BEFORE the
     * server would start rejecting it (clock drift + in-flight requests).
     */
    private const TOKEN_EXPIRY_SAFETY_SEC = 60;

    /**
     * Cap on how many consecutive business calls ONE run of the transient
     * login-backoff ladder may skip before dialling again (finding 030).
     * The first consecutive failure never skips (the very next call must
     * still get its retry — pinned by the suite); the skip window grows by
     * one call per further strike and stops growing here.
     */
    private const LOGIN_BACKOFF_MAX_SKIPS = 8;

    /**
     * Longest wall-clock floor ONE strike of the transient login ladder may
     * arm (finding 040).
     *
     * The ladder above is call-count based, so a library-scan burst burns
     * its skip counter in seconds and re-dials a stalled auth backend once
     * per burst. From the second strike on, each failure additionally arms
     * a monotonic deadline min(2^strikes, this cap) seconds out
     * ({@see $loginBackoffDeadlineNs}), checked in
     * {@see ensureConnected()}, so the next dial is gated by the clock even
     * when no counter is left. 120 s is reached at strike 7: long enough to
     * hold a degraded backend off the wire, short enough that a recovery
     * is noticed within one scan loop.
     */
    private const LOGIN_BACKOFF_MAX_SEC = 120;

    /**
     * Absolute length cap for an upstream-advertised session token
     * ({@see sessionTokenIsWellFormed()}). Real Bearer/JWT tokens fit far
     * below this; the charset rule is the actual containment, the cap a
     * secondary belt against absurd payloads (finding 009).
     */
    private const MAX_SESSION_TOKEN_LEN = 2048;

    /**
     * Absolute length cap for a configured `api_key` setting
     * ({@see apiKeyIsWellFormed()}). Real consumer keys are short opaque
     * tokens far under this; the charset rule is the actual containment and
     * the cap the secondary belt, mirroring the session-token law
     * (finding phlix-opensubtitles-007).
     */
    private const MAX_API_KEY_LEN = 2048;

    /**
     * Hard cap (bytes) on the length of a response-supplied step-2 download
     * link admitted for fetching ({@see downloadRaw()}).
     *
     * A real v1 link is a signed CDN URL of a few hundred bytes, so 2048 sits
     * above any honest shape and far below a payload. The link arrives in the
     * response body with no upstream length bound, so without a gate here a
     * compromised-but-trusted host hands an arbitrarily long byte blob to the
     * request line, to the per-host client-map key derived from it, and to
     * every failure surface that names it (finding 013). An oversized link
     * fails loud at admission — never truncated into a fetchable prefix, never
     * dialed. The cap mirrors {@see MAX_SESSION_TOKEN_LEN}: the same absurd-
     * payload belt on the other response-supplied string this plugin dials.
     *
     * @since 0.7.0
     */
    private const MAX_DOWNLOAD_LINK_BYTES = 2048;

    /**
     * Byte budget for a request URL interpolated into a log line or exception
     * message ({@see requestHost()}, {@see httpRequest()}).
     *
     * Distinct from the admission cap above: a link that PASSES that gate (and
     * any URL reaching these failure arms from another leg) is still only ever
     * NAMED under this budget, so the raw value can never pad a failure
     * surface to its own length however it got there (finding 013).
     *
     * @since 0.7.0
     */
    private const URL_EXCERPT_BYTES = 256;

    /**
     * Longest digit run accepted as an IMDb ID at the request boundary
     * ({@see canonicalImdbId()}).
     *
     * Real IMDb IDs are 7-8 digits and the grammar already pads to a 7-digit
     * floor, so 13 is generous headroom for any future id while staying far
     * below an absurd payload. The regex alone accepts a digit run of ANY
     * length — a megabyte of digits would be left-padded verbatim into the
     * credentialed search URL on every call — and a run that long is not an
     * id in any spelling, so it is refused at the boundary the way
     * {@see intOrNull()} refuses to saturate one: the digits never reach the
     * wire, and they are never truncated into a fetchable prefix (finding 027).
     *
     * @since 0.7.0
     */
    private const MAX_IMDB_ID_DIGITS = 13;

    /**
     * Longest local refusal ONE provider-supplied window may buy: both the
     * 429 `Retry-After` latch ({@see rememberRateWindow()}) and the exhausted
     * quota latch ({@see rememberQuotaWindow()}) are clamped to this horizon.
     *
     * 24h is the API's own download-quota period, so an honest window never
     * needs more. A hostile or broken response advertising a far-future
     * window (a decade-long `Retry-After`, a year-3000 `reset_time_utc`)
     * therefore parks the provider for at most one day, never until restart:
     * once the clamped latch lapses the guards clear it and the next call
     * re-dials for an honest answer — re-latching if the API still refuses.
     */
    private const MAX_LATCH_WINDOW_SEC = 86_400;

    /**
     * Short grace window on a BURNED step-1 unit whose step-2 fetch failed
     * ({@see $spentStep}, finding opensubtitles-018): for this many seconds
     * a retry of the same file id re-GETs the already-paid link instead of
     * re-POSTing step 1 — the second POST would silently bill a second
     * quota unit for one download. Past the grace the link, a temporary
     * URL by the API's own contract, is no longer worth a free re-GET and
     * the next attempt honestly re-dials step 1. Deliberately far below
     * {@see MAX_LATCH_WINDOW_SEC}: this is a retry grace, not a deferral.
     */
    private const SPENT_STEP_RETRY_TTL_SEC = 300;

    /**
     * Nanoseconds per second, the scale factor between the window lengths the
     * API advertises (seconds) and the monotonic instants the latch and wait
     * deadlines are held in ({@see hrtime()}, {@see monotonicNs()}).
     */
    private const NANOSECONDS_PER_SECOND = 1_000_000_000;

    /**
     * Nap length (microseconds) of the cooperative wait loops — the estate's
     * canonical 1 ms yield ({@see awaitLoginInFlight()},
     * {@see httpRequest()}): fine enough that a settled future is observed
     * within a millisecond, coarse enough that idle polling never spins a
     * resident worker.
     */
    private const WAIT_NAP_USEC = 1_000;

    /**
     * The event-loop class name a Workerman worker takes on exactly when it
     * is driven by a Swoole scheduler — the same string fact the estate
     * sibling phlix-plugin-anilist gates on, read through
     * {@see get_class_vars()} so the class symbol never has to exist
     * ({@see self::cooperativeWaitCanYield()}).
     */
    private const WORKERMAN_SWOOLE_EVENT_CLASS = 'Workerman\\Events\\Swoole';

    /**
     * Byte budget for an API-supplied `message` interpolated into a log line
     * or exception message. Generous enough for the real quota notice
     * (~150 bytes: "You have downloaded your allowed 20 subtitles for 24h.
     * Your quota will be renewed in ..."), bounded against a hostile body.
     */
    private const API_MESSAGE_EXCERPT_BYTES = 256;

    /**
     * Byte slack added to an excerpt budget when a raw value is pre-cut
     * before it is scanned ({@see safeMessageExcerpt()}, finding 039). The
     * collapse pass shrinks whitespace/control runs to a single space, so a
     * window of exactly the budget can collapse below it while an honest head
     * would not; this slack lets a mildly shrinking dense head be answered by
     * the bounded pass alone. A head that shrinks below the budget cannot be
     * judged from its window at all and falls back to the full scan.
     */
    private const EXCERPT_SCAN_MARGIN = 16;

    /**
     * Byte budget for a suggested subtitle filename.
     *
     * The provider reports `file_name` with no length bound and the host
     * persists the suggested filename we hand back, so kilobytes of name
     * would be a stored payload, not a filename. 200 bytes sits under the
     * 255-byte NAME_MAX floor of common filesystems with room for the
     * extension to survive the cut (finding 008).
     */
    private const FILENAME_MAX_BYTES = 200;

    /**
     * Byte budget for a search-side label ({@see self::LABEL_MAX_BYTES}).
     *
     * The provider reports candidate names and languages with no length
     * bound, and BOTH search surfaces hand them onward — the raw rows to a
     * host that persists them, the DTO labels to the UI. 512 bytes is the
     * label budget: generous for any real release name, bounded against a
     * kilobyte hostile row (finding opensubtitles-012).
     */
    private const LABEL_MAX_BYTES = 512;

    /**
     * Byte bound for a language label.
     *
     * 35 bytes is the longest well-formed BCP-47 tag; anything longer is
     * payload wearing a language's key, and a truncated code would name a
     * language that exists nowhere (finding opensubtitles-012). Refused,
     * never shortened.
     */
    private const LANGUAGE_MAX_BYTES = 35;

    /**
     * The outer shape bound of a format label: a short lowercase
     * alphanumeric tag.
     *
     * The search side mirrors the download whitelist
     * ({@see ALLOWED_FORMATS}) — {@see self::formatDomain()} checks this
     * shape first, then membership. The shape alone would still admit
     * `exe` (three lowercase bytes); it is the documented outer bound,
     * the whitelist is the gate (finding opensubtitles-012).
     */
    private const FORMAT_DOMAIN_PATTERN = '#^[a-z0-9]{1,10}$#';

    /**
     * The invisible-text scrub class, in CODE POINTS.
     *
     * The C0 controls, DEL and the C1 controls are the bytes a label must
     * never carry (finding 049). The Cf directional formatting controls join
     * them here (finding 010): U+202A-U+202E (LRE/RLE/PDF/LRO/RLO),
     * U+2066-U+2069 (the isolates) and U+FEFF (BOM / zero-width no-break
     * space). That family is the hazard the encoding gates cannot see — it is
     * perfectly well-formed UTF-8, so it survives every validity check and
     * every byte-class scan — yet a host rendering the label reorders or hides
     * the characters that follow it. A name the vendor reports as `movie` +
     * U+202E + `exe.txt` displays as `movie` + `txt.exe`: the Trojan Source
     * shape, in a filename the host then joins into a storage path. No
     * subtitle label legitimately names a directional control, so they are
     * removed rather than escaped.
     *
     * Applied only to input already known to be valid UTF-8
     * ({@see scrubControlChars()}); the byte-wise fallback for foreign-encoded
     * input deliberately does not carry this class, because in a non-UTF-8
     * payload the individual bytes of these sequences are legitimate.
     */
    private const INVISIBLE_TEXT_PATTERN =
        '#[\x{00}-\x{1F}\x{7F}\x{80}-\x{9F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]+#u';

    /**
     * The directional subset of {@see self::INVISIBLE_TEXT_PATTERN}, for
     * payloads where the full class is NOT a valid refusal test.
     *
     * Downloaded cue text legitimately carries C0 whitespace (newlines, tabs)
     * and may legitimately open with a U+FEFF byte order mark, so only the
     * embedding/override/isolate controls are grounds to refuse a subtitle
     * body ({@see download()}). Labels and filenames get the wider class.
     */
    private const DIRECTIONAL_CONTROL_PATTERN = '#[\x{202A}-\x{202E}\x{2066}-\x{2069}]#u';

    /**
     * Joined onto the remembered (period-free) quota message when a download
     * is refused locally inside an exhausted quota window, e.g. "You have
     * downloaded your allowed 20 subtitles for 24h; not retried locally until
     * the quota window resets".
     */
    private const QUOTA_LOCAL_REFUSAL_SUFFIX = '; not retried locally until the quota window resets';

    /**
     * The quota notice a local refusal leads with when the API supplied none.
     *
     * It is both the fallback {@see rememberQuotaWindow()} stores and the
     * default the guard renders with, so a refusal never depends on the
     * remembered message having been written by the time the block is armed
     * (finding 030).
     */
    private const QUOTA_MESSAGE_FALLBACK = 'OpenSubtitles download quota exhausted';

    /**
     * Appended to the timeout of a metered dial (finding 036).
     *
     * The local wait gave up, not the wire: the POST may still have reached
     * the vendor and been registered, so a quota-consuming request that
     * timed out is at-least-once and its caller must know that before it
     * decides to retry.
     */
    private const METERED_TIMEOUT_SUFFIX = '; the request may have been processed upstream';

    /**
     * OpenSubtitles API key (consumer token).
     */
    private string $apiKey;

    /**
     * OpenSubtitles username for logged-in requests.
     */
    private ?string $username;

    /**
     * OpenSubtitles password for logged-in requests.
     */
    private ?string $password;

    /**
     * Default subtitle language for the raw searches.
     *
     * @var non-empty-string Always inside {@see LANGUAGE_SETTING_PATTERN}:
     *      every assignment runs through {@see applyLanguageSetting()} at the
     *      configuration boundaries (finding phlix-opensubtitles-020).
     */
    private string $language;

    /**
     * Set when a non-empty `language` setting was refused at a configuration
     * boundary, so the fallback is disclosed instead of silent. configure()
     * runs before the host logger is adopted in {@see onEnable()}, which is
     * where the notice surfaces — exactly once per fault.
     */
    private bool $languageFaultPending = false;

    /**
     * Preferred subtitle format.
     *
     * @var non-empty-string Always a whitelisted format: every assignment runs
     *      through {@see normalizeFormat()} at the configuration boundaries.
     */
    private string $format;

    /**
     * Ranking priority of this source relative to its peers (lower runs first).
     */
    private int $priority;

    /**
     * Shared non-blocking HTTP clients, created lazily on first real request,
     * keyed by target host. One client per host because the vendored
     * workerman/http-client pool merges client-level ssl options wholesale —
     * a per-host context is the only way to pin strict verification plus the
     * right `peer_name`/SNI identity for every host this plugin dials
     * (see {@see httpClientFor()}).
     *
     * Bounded: an LRU map of at most {@see MAX_HTTP_CLIENT_HOSTS} hosts,
     * ordered by {@see $httpClientLastUse}; a host with a request in flight
     * ({@see $httpClientsInFlight}) is never evicted.
     *
     * @var array<string,Client>
     */
    private array $httpClients = [];

    /**
     * Recency stamp per cached host: the value of {@see $httpClientClock} at
     * that host's latest {@see httpClientFor()} call. The smallest stamp
     * among idle hosts is the eviction victim.
     *
     * @var array<string,int>
     */
    private array $httpClientLastUse = [];

    /**
     * Logical use-clock behind {@see $httpClientLastUse}: incremented once
     * per {@see httpClientFor()} call. A counter rather than wall time, so
     * recency is a strict total order (no same-tick ties) and immune to
     * clock steps.
     */
    private int $httpClientClock = 0;

    /**
     * Requests currently awaiting a response, per target host. Maintained by
     * {@see httpRequest()} around the dial and the cooperative wait (released
     * in a `finally`), so a host another coroutine is still waiting on is
     * never chosen for eviction. Hosts with no request in flight are absent.
     *
     * @var array<string,int>
     */
    private array $httpClientsInFlight = [];

    /**
     * Test seam replacing the network call. Signature:
     * `fn(string $method, string $url, array<string,string> $headers, ?string $body)`
     * returning
     * `array{status:int, body:string, headers?:array<string,string|list<string>>}`.
     * Left null in production so the real non-blocking Workerman client is used.
     *
     * @var (\Closure(
     *     string,
     *     string,
     *     array<string, string>,
     *     ?string
     * ): array{status: int, body: string, headers?: array<string, string|list<string>>})|null
     * @internal Tests only.
     */
    private ?\Closure $transport;

    /**
     * Session epoch: bumped by every {@see resetTransientState()} — the
     * configure()/onEnable()/onDisable() boundaries that clear per-session
     * state (finding opensubtitles-015).
     *
     * A round-trip crosses a yield while it pumps, and a reconfiguration can
     * land inside that yield. Writers that touch provider state AFTER a
     * round-trip ({@see login()}) or whose callbacks can land after the wait
     * abandoned them ({@see httpRequest()}) capture this counter at entry and
     * discard their write-back or latch feed once it has moved: a pump
     * started under old credentials must never resurrect an old-credentials
     * token or re-arm a window the reset just cleared. The guard shape
     * mirrors the {@see $waiterAbandoned} belt it rides beside.
     */
    private int $sessionEpoch = 0;

    /**
     * Session token obtained via login.
     */
    private ?string $sessionToken = null;

    /**
     * Whether a `/login` POST has already been attempted this enable cycle:
     * `true` means "do not re-POST /login". Prevents a failed/absent login
     * from re-hitting the network on every call. Outcome-classified: a
     * transient failure clears the flag so the next call retries; only a
     * confirmed credential rejection leaves it set for the rest of the cycle.
     */
    private bool $loginAttempted = false;

    /**
     * Monotonic instant (nanoseconds, {@see monotonicNs()}) after which
     * {@see $sessionToken} must be treated as dead (derived from the login
     * response's `expires_in` minus the safety margin), or null when the
     * response advertised no usable deadline.
     *
     * Held on the monotonic clock rather than as a Unix timestamp so an NTP
     * step or wall-clock adjustment can never advance or rewind the expiry
     * under the resident worker (finding 022).
     */
    private ?int $tokenDeadlineNs = null;

    /**
     * True while a login round-trip is being pumped, so concurrent callers
     * wait for its outcome instead of firing a parallel second login.
     */
    private bool $loginInFlight = false;

    /**
     * Consecutive transient login failures driving the cooldown ladder in
     * {@see noteTransientLoginFailure()} (finding 030). Cleared on login
     * success, forced re-auth, session invalidation and enable-cycle resets.
     */
    private int $loginTransientStrikes = 0;

    /**
     * Remaining business calls that skip the login dial while the transient
     * backoff is cooling down (finding 030); counted down inside
     * {@see ensureConnected()} without setting the login flag, so recovery
     * is automatic.
     */
    private int $loginBackoffRemaining = 0;

    /**
     * Monotonic instant (nanoseconds, {@see monotonicNs()}) before which the
     * transient login cooldown holds regardless of how many connect
     * attempts have already consumed {@see $loginBackoffRemaining}
     * (finding 040). Armed by {@see noteTransientLoginFailure()} from the
     * second strike at min(2^strikes, {@see LOGIN_BACKOFF_MAX_SEC}) seconds
     * — strike 1 arms nothing, because the very next dial is the
     * suite-pinned retry (finding 030). Cleared on login success, forced
     * re-auth and enable-cycle resets, and by the first connect that finds
     * it elapsed.
     */
    private ?int $loginBackoffDeadlineNs = null;

    /**
     * Unix timestamp until which step-1 download POSTs are REFUSED LOCALLY
     * (no network) because the API reported `remaining: 0` with a concrete
     * future `reset_time_utc` — the orchestrator's multi-file loop must not
     * storm an already-exhausted quota window. Clamped to
     * {@see MAX_LATCH_WINDOW_SEC} from the latching response.
     *
     * The wall hold is the human-facing record (logs, exception text);
     * {@see $quotaDeadlineNs} is the matching monotonic instant the guards
     * count against. Written and cleared in lockstep.
     */
    private ?int $quotaBlockedUntil = null;

    /**
     * Monotonic instant (nanoseconds, {@see monotonicNs()}) of the same hold
     * carried by {@see $quotaBlockedUntil} — guards decide on this, so an NTP
     * step across the window boundary cannot open the latch early or keep it
     * shut past its advertised horizon (finding 022).
     */
    private ?int $quotaDeadlineNs = null;

    /**
     * Unix timestamp until which business calls are refused locally (zero
     * network, the deferred login included) because an HTTP 429 carried a
     * parseable, future `Retry-After` ({@see rememberRateWindow()}), clamped
     * to {@see MAX_LATCH_WINDOW_SEC}.
     *
     * Fed by a 429 on any API dial: the search GET, the step-1 download POST
     * and the login POST. Checked at call entry by
     * {@see guardSearchNotDeferred()} and {@see guardDownloadNotDeferred()},
     * which clear it once the window has passed; dropped by
     * {@see resetTransientState()}. Both guards re-check after the deferred
     * login, so a login 429 also refuses its own call's business dial: the
     * API has declared the client rate-limited, and that dial would only
     * deepen the hole.
     *
     * The wall hold labels the window ({@see $rateDeadlineNs} is the matching
     * monotonic instant the guards count against); both are written and
     * cleared in lockstep.
     */
    private ?int $rateLimitedUntil = null;

    /**
     * Monotonic instant (nanoseconds, {@see monotonicNs()}) of the same hold
     * carried by {@see $rateLimitedUntil} (finding 022).
     */
    private ?int $rateDeadlineNs = null;

    /**
     * Quota-window context remembered for the local refusal so the surfaced
     * exception keeps the API's own fields ({@see OpenSubtitlesQuotaExceededException}),
     * stored as bounded single-line excerpts ({@see apiFieldExcerpt()}).
     */
    private ?string $quotaMessage = null;

    private ?string $quotaResetTime = null;

    private ?string $quotaResetTimeUtc = null;

    /**
     * A step-1 download unit that was SPENT but never delivered: the burned
     * file id, its paid link, the step-1 response data, the prepared DTO
     * filename and a monotonic deadline {@see SPENT_STEP_RETRY_TTL_SEC}
     * after arming (finding opensubtitles-018).
     *
     * When the step-2 fetch of a freshly paid link fails (a transport error
     * or a non-2xx answer), the quota unit is already consumed — re-posting
     * step 1 would silently bill a second unit for one download. The retry
     * instead re-GETs this link for free. Consumed on the first matching
     * retry (one grace per burn, so a second failure honestly re-dials),
     * ignored for a different file id, dropped once expired, and cleared by
     * {@see resetTransientState()} like every other per-session hold. One
     * slot: a newer burn replaces an older unconsumed one.
     *
     * @var array{fileId: int, link: string, data: array<string, mixed>, fileName: string, deadlineNs: int}|null
     */
    private ?array $spentStep = null;

    /**
     * Logger instance.
     */
    private LoggerInterface $logger;

    /**
     * Whether the provider has been enabled (wired).
     */
    private bool $enabled = false;

    /**
     * Memoized result of {@see self::pluginVersion()} — set only once a
     * version has actually resolved; the `'unknown'` sentinel never lands
     * here (finding phlix-opensubtitles-037).
     */
    private static ?string $cachedPluginVersion = null;

    /**
     * Test seam replacing the manifest path read by
     * {@see self::pluginVersion()}: a string path is read instead of the
     * tracked `plugin.json`; null — the production default — keeps the real
     * read. The malformed-manifest pins inject a /tmp fixture through this
     * seam so no test ever writes to the repo's own tracked manifest
     * (findings phlix-opensubtitles-056/057). Same shape as
     * {@see $cooperativeYieldProbe}: deliberately left untyped — the only
     * writer is reflection, invisible to static analysis — and consumed
     * through the is_string narrowing in {@see self::pluginVersion()}.
     */
    private static mixed $manifestPathOverride = null;

    /**
     * Per-path memo of computed moviehashes, validated against the fstat
     * stamp of the open handle on every call (see
     * {@see self::computeMovieHashAndSize()}). Bounded by
     * {@see self::MOVIE_HASH_MEMO_MAX}; only non-empty hashes are stored.
     *
     * @var array<string, array{size: int, mtime: int, change_time: int, hash: string}>
     */
    private static array $movieHashMemo = [];

    /**
     * @param string      $apiKey    OpenSubtitles API key.
     * @param string|null $username  OpenSubtitles username (optional).
     * @param string|null $password  OpenSubtitles password (optional).
     * @param string      $language  Default language code; only a value inside
     *        {@see LANGUAGE_SETTING_PATTERN} survives parsing — anything else
     *        becomes {@see DEFAULT_LANGUAGE} (see {@see applyLanguageSetting()}).
     * @param string      $format    Preferred subtitle format; only
     *        {@see ALLOWED_FORMATS} survive parsing — anything else becomes
     *        {@see DEFAULT_FORMAT} (see {@see normalizeFormat()}).
     * @param int         $priority  Ranking weight; lower runs first (0 = highest).
     * @param (\Closure(string, string, array<string,string>, ?string): array{status:int, body:string})|null $transport
     *        Test seam replacing the network call; null in production.
     */
    public function __construct(
        string $apiKey = '',
        ?string $username = null,
        ?string $password = null,
        string $language = self::DEFAULT_LANGUAGE,
        string $format = self::DEFAULT_FORMAT,
        int $priority = self::DEFAULT_PRIORITY,
        ?\Closure $transport = null,
    ) {
        // The constructor MUST stay autowirable — the host loader builds the
        // entry class through its PSR-11 container with no arguments. Real
        // settings arrive via configure() before onEnable(). Nothing here does
        // I/O, so construction at boot is cheap and safe.
        $this->apiKey = $apiKey;
        $this->username = $username;
        $this->password = $password;
        $this->applyLanguageSetting($language);
        $this->format = self::normalizeFormat($format);
        $this->priority = $priority;
        $this->transport = $transport;
        $this->logger = new NullLogger();
    }

    /**
     * Receive the plugin's persisted settings from the host.
     *
     * Called once by the loader between construction and {@see onEnable()}.
     * Does NOT perform any network I/O (no login) — configuration only.
     *
     * @param array<string, mixed> $settings Persisted settings (manifest keys:
     *        `api_key`, `username`, `password`, `language`, `format`, `priority`).
     *
     * @return void
     *
     * @since 0.2.0
     */
    public function configure(array $settings): void
    {
        $apiKey = $settings['api_key'] ?? null;
        // The key rides the `Api-Key` header verbatim and the transport
        // validates nothing when writing headers, so bytes outside the
        // printable-ASCII token class collapse to '' here — the existing
        // ensureEnabled() refusal then fires loudly at the call boundary
        // instead of a CRLF splitting the request (finding 007).
        $this->apiKey = is_string($apiKey) && self::apiKeyIsWellFormed($apiKey) ? $apiKey : '';

        $this->username = self::nonEmptyString($settings['username'] ?? null);
        $this->password = self::nonEmptyString($settings['password'] ?? null);

        // Absent, blank or non-string means "use the default" and is not a
        // fault; a non-empty string outside the token class is, and gets the
        // default plus a one-shot warning at the next enable.
        $language = $settings['language'] ?? null;
        $this->applyLanguageSetting(is_string($language) ? $language : '');

        $format = $settings['format'] ?? null;
        $this->format = self::normalizeFormat(is_string($format) ? $format : '');

        $this->priority = self::coercePriority($settings['priority'] ?? null);

        // Credentials may have changed — drop the session and any remembered
        // quota/rate windows, and allow a fresh deferred login on next use.
        $this->resetTransientState();
    }

    /**
     * Adopt a raw `language` setting at a configuration boundary.
     *
     * Both boundaries that can carry the setting — the constructor and
     * {@see configure()} — run through here, so the property can never hold
     * bytes outside {@see LANGUAGE_SETTING_PATTERN} and a junk value can
     * neither silently empty every raw search nor inflate the request line of
     * a credentialed dial. A refused non-empty value flags the one-shot
     * warning rendered from {@see onEnable()}; the rejected bytes themselves
     * are never echoed.
     *
     * @param string $raw Raw setting value ('' means absent/blank).
     *
     * @return void
     */
    private function applyLanguageSetting(string $raw): void
    {
        if (preg_match(self::LANGUAGE_SETTING_PATTERN, $raw) === 1) {
            $this->language = $raw;
            $this->languageFaultPending = false;

            return;
        }

        $this->language = self::DEFAULT_LANGUAGE;
        $this->languageFaultPending = $raw !== '';
    }

    /**
     * Parse a free-form `format` setting into the provider's format domain.
     *
     * The setting reaches the vendor as `sub_format` on every metered download
     * POST, so it is parsed at BOTH configuration boundaries (constructor and
     * {@see configure()}) and can never carry arbitrary text into a request.
     * Surrounding whitespace and casing are tolerated; any value outside
     * {@see ALLOWED_FORMATS} — including the empty string — resolves to
     * {@see DEFAULT_FORMAT}. The `format` property is therefore a constant-time
     * invariant: always a whitelisted, non-empty format.
     *
     * @return non-empty-string One of {@see ALLOWED_FORMATS}.
     */
    private static function normalizeFormat(string $format): string
    {
        $candidate = strtolower(trim($format));

        // Explicit membership walk (not in_array()) so the analysis proves the
        // returned value is one of the literal whitelisted strings.
        foreach (self::ALLOWED_FORMATS as $allowed) {
            if ($candidate === $allowed) {
                return $allowed;
            }
        }

        return self::DEFAULT_FORMAT;
    }

    /**
     * Clear all per-session runtime state: the auth lifecycle (token, login flag,
     * expiry, in-flight) and the remembered budget windows. Called from
     * {@see configure()}, {@see onEnable()} and {@see onDisable()} so nothing
     * survives a reconfiguration or an enable cycle boundary. The bump of
     * {@see $sessionEpoch} is the invalidation half: it turns every
     * round-trip still pumping under the OLD generation into a stale one,
     * whose late callbacks suppress their write-backs instead of resurrecting
     * what was just cleared (finding opensubtitles-015).
     *
     * @return void
     */
    private function resetTransientState(): void
    {
        // Generation stamp: every in-flight round-trip that captured the
        // previous value now knows its session is gone and discards its
        // write-backs and latch feeds (finding opensubtitles-015). Bumped
        // BEFORE the clears so a callback fired during them cannot slip
        // between the check and the state it raced.
        $this->sessionEpoch++;

        $this->sessionToken = null;
        $this->loginAttempted = false;
        $this->tokenDeadlineNs = null;
        $this->loginInFlight = false;
        $this->loginTransientStrikes = 0;
        $this->loginBackoffRemaining = 0;
        $this->loginBackoffDeadlineNs = null;
        $this->quotaBlockedUntil = null;
        $this->quotaDeadlineNs = null;
        $this->rateLimitedUntil = null;
        $this->rateDeadlineNs = null;
        $this->quotaMessage = null;
        $this->quotaResetTime = null;
        $this->quotaResetTimeUtc = null;
        $this->spentStep = null;
    }

    /**
     * This plugin's own version, read from its `plugin.json` manifest.
     *
     * Only a *resolved* version memoizes (finding phlix-opensubtitles-037):
     * `'unknown'` is a failure verdict, not a fact about the plugin, so it is
     * returned uncached and the next call re-attempts the read. One transient
     * `is_readable()`/`file_get_contents()` miss — a boot race, a momentary
     * permissions blip — must not pin `Phlix-Plugin-OpenSubtitles/unknown`
     * into the User-Agent for the process lifetime; that string is the ToS
     * contact identity. Never throws — it runs from inside header construction
     * on every request.
     *
     * @return string The manifest's `version` field when it is inside
     *         {@see UA_VERSION_PATTERN}, or `'unknown'` if the file is
     *         missing, unreadable, malformed, or the version carries bytes
     *         outside the UA token class, on this call.
     *
     * @since 0.3.2
     */
    private static function pluginVersion(): string
    {
        if (self::$cachedPluginVersion !== null) {
            return self::$cachedPluginVersion;
        }

        $override = self::$manifestPathOverride;
        $manifestPath = is_string($override)
            ? $override
            : dirname(__DIR__) . '/plugin.json';
        $version = 'unknown';

        if (is_readable($manifestPath)) {
            $contents = file_get_contents($manifestPath);

            if ($contents !== false) {
                try {
                    $manifest = Manifest::fromJson($contents);

                    // The version rides the User-Agent of every request, so
                    // it must be inside the semver-shaped token class; a
                    // manifest bearing junk (CRLF included) degrades to the
                    // sentinel instead of splitting the wire
                    // (finding phlix-opensubtitles-007).
                    if (preg_match(self::UA_VERSION_PATTERN, $manifest->version) === 1) {
                        $version = $manifest->version;
                    }
                } catch (RuntimeException) {
                    // Malformed manifest — fall through to the 'unknown' sentinel.
                }
            }
        }

        // Cache success only; a sentinel return re-attempts on the next call.
        if ($version !== 'unknown') {
            self::$cachedPluginVersion = $version;
        }

        return $version;
    }

    /**
     * Coerce a raw settings value to a non-empty string, or null.
     */
    private static function nonEmptyString(mixed $value): ?string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }

        return null;
    }

    /**
     * Loader hook called once when the plugin is enabled — the cheap "wire" step.
     *
     * Adopts the host logger and marks the provider enabled. It performs NO
     * network I/O and does NOT log in: at boot this runs across every worker,
     * and blocking there would stall each worker's event loop for every other
     * resident task (the boot-safety law in the class header). Authentication
     * is deferred to the first actual use via {@see ensureConnected()}.
     *
     * @param ContainerInterface $container Host PSR-11 container.
     *
     * @return void
     *
     * @since 0.1.0
     */
    public function onEnable(ContainerInterface $container): void
    {
        if ($container->has(LoggerInterface::class)) {
            /** @var LoggerInterface */
            $logger = $container->get(LoggerInterface::class);
            $this->logger = $logger;
        }

        if ($this->languageFaultPending) {
            // The host logger only exists from here — configure() ran on a
            // NullLogger — so the refusal surfaces now, naming the setting key
            // and never the rejected value (finding phlix-opensubtitles-020).
            $this->languageFaultPending = false;
            $this->logger->warning(
                "OpenSubtitles: the configured 'language' setting is outside the provider-domain"
                . ' token class (letters, digits, "_", "-" and ",", at most 64 bytes); using the'
                . " default '" . self::DEFAULT_LANGUAGE . "' until it is corrected"
            );
        }

        $this->enabled = true;
        $this->resetTransientState();
    }

    /**
     * Loader hook called once when the plugin is disabled.
     *
     * Cleans up the session token and every other piece of per-session
     * transient state (login flag, token expiry, quota/rate-limit windows) via
     * {@see resetTransientState()}.
     *
     * The per-host HTTP client pool ({@see $httpClients}) is deliberately NOT
     * torn down here: it is process-scoped, living as long as this plugin
     * instance (i.e. the worker process), so a disable/enable cycle reuses the
     * already-built strict-TLS clients instead of rebuilding them. The pool
     * holds no credentials or session state — only connection plumbing — and
     * which hosts it retains is governed solely by {@see httpClientFor()}: a
     * least-recently-used map capped at {@see MAX_HTTP_CLIENT_HOSTS} distinct
     * hosts, so "process-scoped" bounds the pool's lifetime, never its size.
     * An individual host's client lives until it is evicted (its idle
     * sockets closed) or the worker exits; a host with a request in flight
     * is never evicted.
     *
     * @return void
     *
     * @since 0.1.0
     */
    public function onDisable(): void
    {
        $this->resetTransientState();
        $this->enabled = false;
    }

    /**
     * Returns the PSR-14 listener subscriptions this plugin wants.
     *
     * This plugin is invoked directly by the host's subtitle pipeline rather
     * than via the event dispatcher, so it returns an empty array.
     *
     * @return array<class-string, string|callable> Always empty.
     *
     * @since 0.1.0
     */
    public function subscribedEvents(): array
    {
        return [];
    }

    /**
     * Lazily authenticate with OpenSubtitles on first authenticated use.
     *
     * The deferred login runs at most once at a time (guarded by
     * {@see $loginInFlight}) and the login flag is outcome-classified: a
     * confirmed credential rejection (4xx except 429) leaves it set for the
     * rest of the enable cycle, while transient failures (transport errors,
     * 429, 5xx) clear it so the next call retries — throttled to one login
     * attempt per business call. A session token whose advertised `expires_in` deadline
     * has passed is invalidated and refreshed on next use; callers arriving
     * while a login round-trip is still pumping wait for its outcome instead
     * of firing a parallel second login.
     *
     * Login is OPTIONAL — it merely raises download limits — so a failure is
     * logged and the provider continues anonymously rather than throwing and
     * breaking search/download. This is the deferred "connect" half of the
     * boot-safety split; it is never invoked from {@see onEnable()}.
     *
     * A run of transient login failures arms a short cooldown ladder
     * ({@see $loginBackoffRemaining}) so a degraded auth backend is not
     * re-posted once per business call (finding 030), and from the second
     * strike a monotonic wall-clock floor ({@see $loginBackoffDeadlineNs})
     * so a burst cannot out-run the ladder (finding 040); configuration-level
     * refusals (half-set credentials, no credentials) never enter it.
     *
     * @return void
     *
     * @since 0.4.0
     */
    private function ensureConnected(): void
    {
        if ($this->loginInFlight) {
            $this->awaitLoginInFlight();

            return;
        }

        if ($this->loginAttempted) {
            if ($this->sessionToken === null || !$this->sessionTokenIsExpired()) {
                return;
            }

            // Token carried by the server as dead — refresh it.
            $this->invalidateSession();
        }

        if ($this->loginBackoffRemaining > 0) {
            // Transient-failure cooldown: skip this dial, leave the login flag cleared
            // so the ladder counts down to an automatic retry (finding 030).
            $this->loginBackoffRemaining--;

            return;
        }

        if ($this->loginBackoffDeadlineNs !== null) {
            // The ladder's wall-clock floor (finding 040): a burst that exhausted
            // the skip counter above still cannot re-dial before the monotonic
            // deadline — the clock, not call consumption, opens the gate.
            if (self::monotonicNs() < $this->loginBackoffDeadlineNs) {
                return;
            }

            $this->loginBackoffDeadlineNs = null;
        }

        $this->loginAttempted = true;

        if (($this->username === null) !== ($this->password === null)) {
            // Half-set credentials used to be silently anonymous forever.
            // Disclose the misconfiguration once per enable cycle (the flag
            // set above keeps this from repeating) — finding 033.
            $this->logger->warning(
                'OpenSubtitles is configured with only one of username/password;'
                . ' login cannot proceed, continuing anonymously until both are set'
            );
        }

        if ($this->username === null || $this->password === null) {
            return;
        }

        $this->loginInFlight = true;

        try {
            $this->login();
        } finally {
            $this->loginInFlight = false;
        }
    }

    /**
     * Bounded cooperative wait while another call's login is pumping (the
     * event loop only settles the pending login while we yield).
     *
     * Mirrors the wait idiom in {@see httpRequest()}. On timeout the caller
     * proceeds without a token — login is optional by contract, and looping
     * forever is never an option in a resident worker.
     *
     * The bound is real time: the loop takes one deadline on the monotonic
     * clock ({@see monotonicNs()}) and naps {@see WAIT_NAP_USEC} per yield, so
     * scheduler latency stretches the naps, never the total wait.
     *
     * Its non-cooperative twin is the same stall this finding is about: on a
     * plain runtime nothing can clear the in-flight flag while we nap, so the
     * wait runs to its (bounded) deadline and the once-per-process
     * {@see self::reportUnyieldedCooperativeWait()} renders the fault — the
     * caller still proceeds without a session token, which is the documented
     * optional-login contract, now visibly degraded.
     *
     * @return void
     */
    private function awaitLoginInFlight(): void
    {
        $startedNs = self::monotonicNs();

        // Production keeps the (HTTP_TIMEOUT_SEC + 1)-second cap; the seam
        // ({@see $loginWaitBoundOverride}) lets waiter pins drive the expiry
        // arms without paying 31 wall seconds.
        $boundOverride = self::$loginWaitBoundOverride;
        $boundSeconds = $boundOverride instanceof \Closure
            ? (int) $boundOverride()
            : self::HTTP_TIMEOUT_SEC + 1;

        $deadlineNs = $startedNs + $boundSeconds * self::NANOSECONDS_PER_SECOND;

        // Measured, not assumed (finding 005): count the naps this wait
        // actually takes. A plain runtime gets exactly MAX_YIELD_NAPS and
        // observes zero progress; that is the stall made visible in the
        // fault line below.
        $naps = 0;

        while ($this->loginInFlight && self::monotonicNs() < $deadlineNs) {
            usleep(self::WAIT_NAP_USEC);
            $naps++;
        }

        if ($this->loginInFlight) {
            $this->logger->warning(
                'OpenSubtitles login did not settle within the bounded wait; proceeding without a session token',
            );
            self::reportUnyieldedCooperativeWait(
                $naps,
                (self::monotonicNs() - $startedNs) / self::NANOSECONDS_PER_SECOND,
            );
        }
    }

    /**
     * Whether the captured session token is past its local expiry deadline.
     */
    private function sessionTokenIsExpired(): bool
    {
        $deadlineNs = $this->tokenDeadlineNs;

        return $deadlineNs !== null && self::monotonicNs() >= $deadlineNs;
    }

    /**
     * Drop the session so the next {@see ensureConnected()} re-authenticates.
     *
     * @return void
     */
    private function invalidateSession(): void
    {
        $this->sessionToken = null;
        $this->tokenDeadlineNs = null;
        $this->loginAttempted = false;
        // A forced refresh must not queue behind a transient-login cooldown.
        $this->loginTransientStrikes = 0;
        $this->loginBackoffRemaining = 0;
        $this->loginBackoffDeadlineNs = null;
    }

    /**
     * Forced re-auth after the API rejected our session token (HTTP 401 on a
     * business call). Only meaningful when a token WAS sent — anonymous 401s
     * (missing key etc.) have nothing to refresh.
     *
     * Operates on the token the failed call actually dialed with
     * ({@see $sentToken}, captured at dial time by every caller), not on
     * whatever {@see $sessionToken} happens to hold when the 401 lands
     * (finding phlix-opensubtitles-014). A concurrent re-auth may have
     * replaced the token while this call was in flight; invalidating on the
     * strength of a 401 earned by the OLD token would drop the NEW one and
     * reset the transient-login strikes/backoff the ladder relies on. So:
     * invalidate and re-dial only while the current token still equals the
     * sent one (or is already null); a fresher token is adopted as-is.
     *
     * @param ?string $sentToken The token that rode the rejected call, or
     *                           null when the call went out anonymously.
     *
     * @return bool Whether a session token is now available for the retry.
     */
    private function attemptReauthAfter401(?string $sentToken): bool
    {
        if ($sentToken === null) {
            return false;
        }

        $currentToken = $this->sessionToken;

        if ($currentToken !== null && $currentToken !== $sentToken) {
            // A fresher token was installed while this call was in flight —
            // the 401 was earned by a token nobody sends anymore. Adopt the
            // current one: no invalidation, no login dial, no ladder reset.
            $this->logger->info(
                'OpenSubtitles 401 carried a stale session token;'
                . ' adopting the fresher token without re-auth'
            );

            return true;
        }

        $this->logger->info('OpenSubtitles rejected the session token (HTTP 401); attempting one re-authentication');
        $this->invalidateSession();
        $this->ensureConnected();

        return $this->sessionToken !== null;
    }

    /**
     * Monotonic expiry deadline for a freshly obtained token: `expires_in`
     * seconds minus the {@see TOKEN_EXPIRY_SAFETY_SEC} margin, armed on the
     * {@see monotonicNs()} clock so an NTP step cannot move the deadline.
     * A missing, non-numeric, negative, or already-insane value yields null
     * (no local deadline — the token simply lives until the enable cycle
     * resets it), and a remaining lifetime at or below the margin yields
     * "now" so the very next call refreshes.
     */
    private static function tokenDeadlineFrom(mixed $expiresIn): ?int
    {
        $seconds = is_int($expiresIn) ? $expiresIn : null;

        if ($seconds === null && is_string($expiresIn) && is_numeric($expiresIn)) {
            $seconds = (int) $expiresIn;
        }

        if ($seconds === null || $seconds < 0) {
            return null;
        }

        $lifetime = max($seconds - self::TOKEN_EXPIRY_SAFETY_SEC, 0);
        $base = self::monotonicNs();
        // Scale only what fits: adding the nanosecond lifetime onto the
        // monotonic base would overflow the int for absurd values, so past
        // the representable horizon the deadline is dropped (null — "no
        // local deadline") rather than saturating at a ceiling that would
        // mis-expire long before the advertised date.
        if ($lifetime > intdiv(PHP_INT_MAX - $base, self::NANOSECONDS_PER_SECOND)) {
            return null;
        }

        return $base + $lifetime * self::NANOSECONDS_PER_SECOND;
    }

    /**
     * Authenticate with OpenSubtitles and obtain a session token.
     *
     * Non-throwing: login is optional, so a transport or credential failure is
     * logged and the provider stays anonymous. The {@see $loginAttempted}
     * flag is outcome-classified here: `true` means "do not re-POST /login";
     * transient failures (transport, 429, 5xx, token-less 2xx) clear it for
     * a retry on the next call, while a confirmed 4xx credential rejection
     * leaves it set.
     *
     * Credentials that cannot be JSON-encoded (invalid UTF-8) are refused
     * locally: no POST is made, the cause is logged without echoing either
     * value, and the flag is cleared — the API never judged them, so this is
     * not a confirmed rejection (and the refusal costs no network). A 429's
     * `Retry-After` is remembered via {@see rememberRateWindow()} exactly as
     * on a business call, so the caller's own business dial and every later
     * call are refused locally until the window passes.
     *
     * @return void
     *
     * @since 0.1.0
     */
    private function login(): void
    {
        // Generation stamp captured at entry: the round-trip below yields,
        // and configure()/onEnable()/onDisable() can land inside that yield.
        // Every write-back after the await is gated on the epoch still being
        // current, so a pump started under old credentials can neither
        // install its token nor re-arm a window the reset just cleared
        // (finding opensubtitles-015).
        $epoch = $this->sessionEpoch;

        try {
            $body = json_encode([
                'username' => $this->username,
                'password' => $this->password,
            ], JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            // Never `(string) false` an empty body onto the wire. The
            // JsonException message names the encoding fault only, never the
            // offending value, so it is safe to log.
            $this->loginAttempted = false;
            $this->logger->warning(
                'OpenSubtitles login skipped: the configured credentials could not be JSON-encoded ('
                    . $e->getMessage() . '); username and password must be valid UTF-8. Continuing anonymously',
            );

            return;
        }

        try {
            $response = $this->httpRequest('POST', 'login', ['Content-Type' => 'application/json'], $body);
        } catch (OpenSubtitlesException $e) {
            if ($this->sessionEpoch !== $epoch) {
                // The failure verdict belongs to a session that no longer
                // exists: its strikes and login flag must not reach the
                // freshly-reset ladder (finding opensubtitles-015).
                $this->logger->debug(
                    'OpenSubtitles login round-trip failed after a session reset; its outcome is discarded',
                );

                return;
            }

            $this->loginAttempted = false;
            $this->noteTransientLoginFailure();
            $this->logger->warning('OpenSubtitles login transport failed: ' . $e->getMessage());

            return;
        }

        if ($this->sessionEpoch !== $epoch) {
            // The answer rode old credentials (or old windows) into a session
            // that was reset while it pumped. Discard the whole outcome: no
            // token, no deadline, no ladder reset, no rate latch.
            $this->logger->debug(
                'OpenSubtitles login response landed after a session reset; it is discarded',
            );

            return;
        }

        $status = $response['status'];

        if ($status < 200 || $status >= 300) {
            if ($status === 429 || $status >= 500) {
                $this->loginAttempted = false;
                $this->noteTransientLoginFailure();
            }

            // A login 429 is the API declaring a rate window like any other:
            // honor it locally so the next call does not re-dial into it.
            $this->rememberRateWindow($response);

            $this->logger->warning('OpenSubtitles login failed with HTTP ' . $status);

            return;
        }

        $data = json_decode($response['body'], true, self::MAX_DECODE_DEPTH);
        $token = null;
        if (is_array($data) && isset($data['token']) && is_string($data['token'])) {
            $token = $data['token'];
        }

        if ($token !== null && self::sessionTokenIsWellFormed($token)) {
            $this->sessionToken = $token;
            $this->tokenDeadlineNs = self::tokenDeadlineFrom($data['expires_in'] ?? null);
            $this->loginTransientStrikes = 0;
            $this->loginBackoffRemaining = 0;
            $this->loginBackoffDeadlineNs = null;
            $this->logger->info('OpenSubtitles login successful');

            return;
        }

        $this->loginAttempted = false;
        $this->noteTransientLoginFailure();
        if ($token !== null) {
            // 2xx carried a token string that must never reach a header.
            // Never echo the value — it is attacker-controlled upstream data.
            $this->logger->warning(
                'OpenSubtitles login response token rejected: outside the'
                . ' printable-ASCII credential charset or beyond the length cap'
            );

            return;
        }

        // The class contract is "a failure is logged and the provider stays
        // anonymous" — a 2xx without a usable token was previously silent.
        // Keep it non-throwing (login is optional by design) but loud.
        $this->logger->warning('OpenSubtitles login response did not include a usable session token');
    }

    /**
     * A session token is copied VERBATIM into the `Authorization` header of
     * every later call, and the HTTP stack trims only leading/trailing
     * spaces — an upstream (or MITM) advertising a token containing CR, LF,
     * NUL, DEL or other non-printables could inject headers toward
     * api.opensubtitles.com (finding 009). Accept only printable ASCII
     * (%x21-%x7E: no space, no control character, no DEL) within the cap.
     */
    private static function sessionTokenIsWellFormed(string $token): bool
    {
        return strlen($token) <= self::MAX_SESSION_TOKEN_LEN
            && preg_match('/^[\x21-\x7E]+$/D', $token) === 1;
    }

    /**
     * The configured `api_key` is copied VERBATIM into the `Api-Key` header
     * of every API-origin request ({@see defaultHeaders()}), and the vendored
     * transport writes headers by raw concatenation — a key bearing CR, LF,
     * NUL, DEL or other non-printables (an admin-settings privilege) could
     * inject headers toward api.opensubtitles.com and the trusted download
     * hosts. This is the session-token law ({@see
     * sessionTokenIsWellFormed()}) applied to its sibling header input:
     * printable ASCII (%x21-%x7E: no space, no control character, no DEL)
     * within the cap (finding phlix-opensubtitles-007).
     */
    private static function apiKeyIsWellFormed(string $apiKey): bool
    {
        return strlen($apiKey) <= self::MAX_API_KEY_LEN
            && preg_match('/^[\x21-\x7E]+$/D', $apiKey) === 1;
    }

    /**
     * Record one transient login failure and arm the cooldown (finding 030).
     * Strike 1 skips nothing (the next call must retry — suite-pinned), the
     * Nth strike skips the next N-1 connect attempts, capped at
     * {@see LOGIN_BACKOFF_MAX_SKIPS}. From strike 2 the ladder additionally
     * arms a monotonic wall-clock floor of min(2^strikes,
     * {@see LOGIN_BACKOFF_MAX_SEC}) seconds (finding 040), so a burst that
     * burns the skip counter in seconds cannot re-dial a stalled backend
     * faster than the clock allows. Confirmed rejections (4xx) and local
     * configuration refusals never strike: they leave the login flag set or
     * stay silent by their own laws.
     */
    private function noteTransientLoginFailure(): void
    {
        if ($this->loginTransientStrikes < self::LOGIN_BACKOFF_MAX_SKIPS + 1) {
            $this->loginTransientStrikes++;
        }

        $this->loginBackoffRemaining = $this->loginTransientStrikes - 1;

        if ($this->loginTransientStrikes >= 2) {
            // Strikes are capped at LOGIN_BACKOFF_MAX_SKIPS + 1, so the shift
            // below can never overflow; the min() is the ladder's horizon.
            $floorSeconds = min(1 << $this->loginTransientStrikes, self::LOGIN_BACKOFF_MAX_SEC);
            $this->loginBackoffDeadlineNs = self::monotonicNs()
                + $floorSeconds * self::NANOSECONDS_PER_SECOND;
        }
    }

    // ---------------------------------------------------------------------
    // Shared SubtitleSourceInterface façade (Wave 3 F3)
    // ---------------------------------------------------------------------

    /**
     * The canonical, stable source name of this subtitle source.
     *
     * @return non-empty-string Always {@see SOURCE_NAME} (`opensubtitles`).
     *
     * @since 0.5.0
     */
    public function getName(): string
    {
        return self::SOURCE_NAME;
    }

    /**
     * The default ranking priority of this source (lower runs first).
     *
     * @return int Configured priority, or {@see DEFAULT_PRIORITY}.
     *
     * @since 0.5.0
     */
    public function getPriority(): int
    {
        return $this->priority;
    }

    /**
     * Contract search by local media file path — computes the OSDb moviehash and
     * searches by hash+size (MATCH_HASH), falling back to a filename heuristic
     * (MATCH_NAME) when the file cannot be hashed or the hash matched nothing.
     *
     * Does NOT consume download quota.
     *
     * @param string       $path      Absolute path to the local media file.
     * @param list<string> $languages ISO 639 / BCP-47-style codes to filter
     *                                (mapped to the OpenSubtitles language
     *                                domain; empty = no filter).
     *
     * @return list<SubtitleCandidate> Candidates, best-match first (API first
     *                                  page only — see the searchSubtitles()
     *                                  pagination law).
     *
     * @throws OpenSubtitlesException When the search transport/HTTP fails.
     *
     * @since 0.5.0
     */
    public function searchByPath(string $path, array $languages): array
    {
        $this->ensureEnabled();

        // Fail-fast on a latched rate window BEFORE any dial (login included),
        // mirroring downloadRaw(): a deferred search must never re-post /login
        // into a window the API already declared dead.
        $this->guardSearchNotDeferred();

        $this->ensureConnected();

        $languageCsv = self::languageFilter($languages);

        [$raw, $viaHash] = self::hashThenFilenameSearch(
            $path,
            function (string $hash, int $size) use ($languageCsv): array {
                return $this->searchSubtitles(
                    self::withLanguages(['moviehash' => $hash, 'moviebytesize' => (string) $size], $languageCsv),
                    $this->format,
                    'hash',
                );
            },
            function (string $basename) use ($languageCsv): array {
                return $this->searchSubtitles(
                    $this->filenameQueryParams($basename, $languageCsv),
                    $this->format,
                    'filename',
                );
            },
        );

        return $this->mapCandidates($raw, $viaHash ? SubtitleCandidate::MATCH_HASH : SubtitleCandidate::MATCH_NAME);
    }

    /**
     * The shared hash→filename fallback sequence behind both path-search
     * entries ({@see searchByPath()} and {@see searchByPathRaw()}): compute
     * the OSDb moviehash once — with the byte size from that SAME fstat, per
     * {@see self::computeMovieHashAndSize()} — query by hash+size when the
     * file is hashable, and fall back to the filename heuristic when the hash
     * is unusable or matched nothing. The two entries differ only in language
     * handling (mapped CSV vs. documented verbatim pass-through) and return
     * shape — that difference lives in the injected callables; the sequence
     * itself is expressed exactly once here.
     *
     * @param callable(string, int): list<array{
     *     id: string, language: non-empty-string, format: non-empty-string, downloads: int,
     *     filename: string, imdb_id: ?string, file_id: int, rating: ?float,
     *     hearing_impaired: bool, fps: ?float,
     *     files: list<array{file_id: int, file_name: ?string, cd_number: int}>
     * }> $byHash     invoked with (hash, size) for a hashable file
     * @param callable(string): list<array{
     *     id: string, language: non-empty-string, format: non-empty-string, downloads: int,
     *     filename: string, imdb_id: ?string, file_id: int, rating: ?float,
     *     hearing_impaired: bool, fps: ?float,
     *     files: list<array{file_id: int, file_name: ?string, cd_number: int}>
     * }> $byFilename invoked with the path's basename as the fallback leg
     *
     * @return array{0: list<array{
     *     id: string, language: non-empty-string, format: non-empty-string, downloads: int,
     *     filename: string, imdb_id: ?string, file_id: int, rating: ?float,
     *     hearing_impaired: bool, fps: ?float,
     *     files: list<array{file_id: int, file_name: ?string, cd_number: int}>
     * }>, 1: bool} the results plus whether the hash leg produced them
     *
     * @since 0.7.0
     */
    private static function hashThenFilenameSearch(string $path, callable $byHash, callable $byFilename): array
    {
        // One fstat view: the size below is the byte count the hash was
        // computed from. A second stat view of the path would be a separate
        // syscall pair that an append can slip between, minting a
        // (hash-of-N1, size-of-N2) combination that can never match upstream
        // (finding phlix-opensubtitles-016).
        $pair = self::computeMovieHashAndSize($path);
        $hash = $pair['hash'];
        $size = $pair['size'];

        if ($hash !== '' && $size !== false && $size > 0) {
            $results = $byHash($hash, $size);

            if ($results !== []) {
                return [$results, true];
            }
        }

        // Fallback: no usable hash, or the hash matched nothing.
        return [$byFilename(basename($path)), false];
    }

    /**
     * Contract hash search by an OSDb movie hash + byte size (MATCH_HASH).
     *
     * Does NOT consume download quota.
     *
     * @param string       $movieHash OSDb movie hash (16 hex chars).
     * @param int          $byteSize  Exact byte size the hash was computed from.
     * @param list<string> $languages ISO 639 / BCP-47-style codes to filter
     *                                (mapped to the OpenSubtitles language
     *                                domain; empty = no filter).
     *
     * @return list<SubtitleCandidate> Candidates, best-match first (API first
     *                                  page only — see the searchSubtitles()
     *                                  pagination law).
     *
     * @throws OpenSubtitlesException When the search transport/HTTP fails.
     *
     * @since 0.5.0
     */
    public function searchByHash(string $movieHash, int $byteSize, array $languages): array
    {
        $this->ensureEnabled();

        // Fail-fast on a latched rate window BEFORE any dial (login included),
        // mirroring downloadRaw(): a deferred search must never re-post /login
        // into a window the API already declared dead.
        $this->guardSearchNotDeferred();

        $this->ensureConnected();

        $raw = $this->searchSubtitles(
            self::withLanguages(
                ['moviehash' => $movieHash, 'moviebytesize' => (string) $byteSize],
                self::languageFilter($languages),
            ),
            $this->format,
            'hash',
        );

        return $this->mapCandidates($raw, SubtitleCandidate::MATCH_HASH);
    }

    /**
     * Contract search by IMDb ID (MATCH_IMDB). Does NOT consume download quota.
     *
     * @param string       $imdbId    IMDb ID, with or without the `tt` prefix
     *                                (case-insensitive, zero-padding to at
     *                                least 7 digits is normalized for the
     *                                query; malformed ids throw instead of
     *                                silently matching nothing).
     * @param list<string> $languages ISO 639 / BCP-47-style codes to filter
     *                                (mapped to the OpenSubtitles language
     *                                domain; empty = no filter).
     *
     * @return list<SubtitleCandidate> Candidates, best-match first (API first
     *                                  page only — see the searchSubtitles()
     *                                  pagination law).
     *
     * @throws OpenSubtitlesException When the IMDb ID is malformed, or the
     *                                search transport/HTTP fails.
     *
     * @since 0.5.0
     */
    public function searchByImdbId(string $imdbId, array $languages): array
    {
        $this->ensureEnabled();

        // The API matches the query verbatim, so the documented "with or
        // without the tt prefix" acceptance is honored HERE, at the request
        // boundary: canonicalize before anything dials, and refuse a value
        // that is not an IMDb ID in any spelling rather than let it return
        // as a legitimate-looking empty search.
        $imdbId = self::canonicalImdbId($imdbId);

        // Fail-fast on a latched rate window BEFORE any dial (login included),
        // mirroring downloadRaw(): a deferred search must never re-post /login
        // into a window the API already declared dead.
        $this->guardSearchNotDeferred();

        $this->ensureConnected();

        $raw = $this->searchSubtitles(
            self::withLanguages(['imdb_id' => $imdbId], self::languageFilter($languages)),
            $this->format,
            'IMDb ID',
        );

        return $this->mapCandidates($raw, SubtitleCandidate::MATCH_IMDB);
    }

    /**
     * Contract on-demand download of ONE chosen candidate's subtitle file.
     *
     * Uses {@see SubtitleCandidate::$downloadId} (the OpenSubtitles `file_id`) to
     * run the two-step download and returns a shared {@see SubtitleFile}. THIS is
     * the quota-consuming step: provider quota exhaustion is surfaced as the
     * shared {@see QuotaExceeded}, carrying the remaining allowance and reset
     * time when OpenSubtitles reports them. The returned file's `encoding`
     * claim is verified: bytes that are not valid UTF-8 fail loud rather than
     * being labeled as such.
     *
     * @param SubtitleCandidate $candidate The chosen candidate to download.
     *
     * @return SubtitleFile The downloaded subtitle, ready to persist and attach.
     *
     * @throws QuotaExceeded           When the download quota is exhausted.
     * @throws OpenSubtitlesException  When the download otherwise fails.
     *
     * @since 0.5.0
     */
    public function download(SubtitleCandidate $candidate): SubtitleFile
    {
        $this->ensureEnabled();

        // Routing law (finding 032): a candidate this provider never issued is
        // malformed caller state — downloading it would spend OpenSubtitles
        // quota on a file only some other provider named. Refuse locally,
        // before any dial, symmetric with the id gate below and with
        // ensureEnabled()'s configuration refusals.
        if ($candidate->provider !== self::SOURCE_NAME) {
            throw new OpenSubtitlesException(
                'OpenSubtitles download rejected: candidate is from provider \''
                    . self::safeMessageExcerpt($candidate->provider) . '\', not \'' . self::SOURCE_NAME . '\'',
            );
        }

        // The candidate's download id is a string; a bare `(int)` cast would
        // saturate an over-long digit run to PHP_INT_MAX and truncate a
        // digit-prefixed string to its prefix — positive ids that pass
        // downloadRaw()'s sign check and spend quota on a file the candidate
        // never named. Only an exact, in-range integer spelling proceeds; the
        // sign check stays single-sourced in downloadRaw().
        $fileId = self::intOrNull($candidate->downloadId);
        if ($fileId === null) {
            throw new OpenSubtitlesException(
                'OpenSubtitles download rejected: file id must be a positive integer, got \''
                    . self::safeMessageExcerpt($candidate->downloadId) . '\'',
            );
        }

        try {
            $raw = $this->downloadRaw($fileId);
        } catch (OpenSubtitlesQuotaExceededException $e) {
            throw new QuotaExceeded(
                $e->getMessage(),
                downloadsRemaining: $e->downloadsRemaining,
                resetTimeUtc: $e->resetTimeUtc,
                previous: $e,
            );
        }

        // The raw download reports the whitelisted `sub_format` this plugin
        // requested; the vendor applies any conversion server-side. The
        // candidate's format is search-side metadata describing the ORIGINAL
        // file's extension — it says nothing about what the metered fetch
        // yields — so it is deliberately never consulted at download time.
        $format = $raw->format;
        $language = $candidate->language;
        $releaseName = $candidate->releaseName !== '' ? $candidate->releaseName : null;

        // SubtitleFile carries an `encoding` claim the host trusts, so only a
        // validated UTF-8 byte sequence may be labeled as such. Binary or
        // foreign-encoded payloads (mis-uploads, a compressed body that
        // slipped past the `identity` request) fail loud here rather than
        // persist downstream as "UTF-8" subtitle garbage.
        if (!mb_check_encoding($raw->content, 'UTF-8')) {
            $this->logger->error('OpenSubtitles download failed: content is not valid UTF-8');

            throw new OpenSubtitlesException('Downloaded subtitle content is not valid UTF-8');
        }

        // UTF-8 validity alone does not mean the payload is renderable text:
        // BOM-less UTF-16 (whose ASCII half alternates NUL bytes) and ESC
        // sequences both sail through `mb_check_encoding()`, yet no SRT/ASS/VTT
        // file legitimately carries them. Reject both so the 'UTF-8' label the
        // host trusts also means "subtitle-shaped" (finding 004). Finding 041:
        // one strpbrk pass takes either byte over the (up to 10 MiB) body
        // instead of a separate str_contains scan per byte.
        if (strpbrk($raw->content, "\0\x1B") !== false) {
            $this->logger->error('OpenSubtitles download failed: content carries NUL/ESC control bytes');

            throw new OpenSubtitlesException('Downloaded subtitle content carries NUL/ESC control bytes');
        }

        // Third shape gate (finding 010): the Cf directional controls are
        // well-formed UTF-8 and carry no control BYTE, so both gates above let
        // them through, yet burned-in subtitle text is rendered by humans and
        // no SRT/ASS/VTT file legitimately embeds an embedding/override/isolate
        // control — ASS spells direction with its own override tags. A payload
        // carrying one is a Trojan Source shape written into the file a host
        // then displays and stores, so it is refused rather than scrubbed: cue
        // text is the vendor's words, and silently deleting code points from it
        // would rewrite what the subtitle says. (U+FEFF is deliberately NOT
        // refused here — a leading byte order mark is legitimate in a subtitle
        // file; labels and filenames get it removed by the wider class in
        // scrubControlChars().)
        if (preg_match(self::DIRECTIONAL_CONTROL_PATTERN, $raw->content) === 1) {
            $this->logger->error('OpenSubtitles download failed: content carries directional formatting controls');

            throw new OpenSubtitlesException(
                'Downloaded subtitle content carries directional formatting controls',
            );
        }

        return new SubtitleFile(
            language: $language,
            format: $format,
            content: $raw->content,
            provider: self::SOURCE_NAME,
            suggestedFilename: self::safeFilename($raw->fileName, $releaseName, $language, $format),
            encoding: 'UTF-8',
            releaseName: $releaseName,
            hearingImpaired: $candidate->hearingImpaired,
        );
    }

    // ---------------------------------------------------------------------
    // Low-level wire API (`*Raw`) — returns provider-shaped arrays / DTOs
    // ---------------------------------------------------------------------

    /**
     * Low-level search for subtitles matching the given IMDb ID.
     *
     * @param string $imdbId         IMDb ID — digits with an optional `tt`
     *                               prefix, either casing; canonicalized at
     *                               the request boundary exactly like the
     *                               contract entry (an id in no valid spelling
     *                               fails loud before any dial).
     * @param string $language       OpenSubtitles-domain language code, sent to
     *                               the API VERBATIM. Unlike the contract search
     *                               entries, this low-level `*Raw` call does not
     *                               run the estate BCP-47 to provider alias
     *                               mapping (see {@see languageFilter()} and
     *                               {@see LANGUAGE_ALIASES}), so a caller passing
     *                               an estate code such as `pt-BR` here gets the
     *                               same silent-empty match the alias table
     *                               exists to prevent. Pass '' to fall back to
     *                               the configured `language` setting: that
     *                               setting is consulted ONLY as a default at
     *                               these `*Raw` entries — the contract
     *                               searches filter by the host-passed
     *                               per-request language list and ignore it.
     *                               The setting itself is bounded to the
     *                               provider-domain token class at
     *                               configuration (finding 020); a
     *                               caller-supplied code is not — verbatim
     *                               remains the law of this leg.
     * @param string $subtitleFormat Preferred format — shapes the result rows'
     *                               `format` metadata default only (when a file
     *                               name carries no extension); it is never sent
     *                               as a search filter. Pass '' to fall back to
     *                               the configured `format` setting, which is
     *                               always a whitelisted srt/ass/vtt value.
     *
     * @return list<array{
     *     id: string,
     *     language: non-empty-string,
     *     format: non-empty-string,
     *     downloads: int,
     *     filename: string,
     *     imdb_id: ?string,
     *     file_id: int,
     *     rating: ?float,
     *     hearing_impaired: bool,
     *     fps: ?float,
     *     files: list<array{file_id: int, file_name: ?string, cd_number: int}>
     * }>
     *
     * Results carry the API first page only (see the searchSubtitles() pagination law).
     *
     * @throws OpenSubtitlesException When the IMDb ID is malformed, or the
     *                                search transport/HTTP fails.
     *
     * @since 0.1.0
     */
    public function searchByImdbIdRaw(string $imdbId, string $language = '', string $subtitleFormat = ''): array
    {
        $language = $language ?: $this->language;
        $subtitleFormat = $subtitleFormat ?: $this->format;

        $this->ensureEnabled();

        // Same request-boundary gate the contract entry enforces (finding
        // 036, mirrors searchByImdbId()): an id that is not an IMDb ID in any
        // spelling fails loud BEFORE any dial instead of round-tripping the
        // API as a silent-empty search the caller would cache as truth; a
        // prefix-less digit id canonicalizes to the `tt` form the API matches.
        $imdbId = self::canonicalImdbId($imdbId);

        // Fail-fast on a latched rate window BEFORE any dial (login included),
        // mirroring downloadRaw(): a deferred search must never re-post /login
        // into a window the API already declared dead.
        $this->guardSearchNotDeferred();

        $this->ensureConnected();

        return $this->searchSubtitles([
            'imdb_id' => $imdbId,
            'languages' => $language,
        ], $subtitleFormat, 'IMDb ID');
    }

    /**
     * Low-level search for subtitles for a media file on disk.
     *
     * Computes the OpenSubtitles `moviehash` from the file (see
     * {@see computeMovieHash()}) and searches by hash + filesize, which yields
     * the most accurate matches. If the hash cannot be computed or the hash
     * search returns nothing, it falls back to a filename-based search.
     *
     * This is a single on-demand call chain — it never loops or bulk-fetches,
     * respecting the OpenSubtitles download quota.
     *
     * @param string $filePath       Absolute path to the media file.
     * @param string $language       OpenSubtitles-domain language code, sent to
     *                               the API VERBATIM. Unlike the contract search
     *                               entries, this low-level `*Raw` call does not
     *                               run the estate BCP-47 to provider alias
     *                               mapping (see {@see languageFilter()} and
     *                               {@see LANGUAGE_ALIASES}), so a caller passing
     *                               an estate code such as `pt-BR` here gets the
     *                               same silent-empty match the alias table
     *                               exists to prevent. Pass '' to fall back to
     *                               the configured `language` setting: that
     *                               setting is consulted ONLY as a default at
     *                               these `*Raw` entries — the contract
     *                               searches filter by the host-passed
     *                               per-request language list and ignore it.
     *                               The setting itself is bounded to the
     *                               provider-domain token class at
     *                               configuration (finding 020); a
     *                               caller-supplied code is not — verbatim
     *                               remains the law of this leg.
     * @param string $subtitleFormat Preferred format — shapes the result rows'
     *                               `format` metadata default only (when a file
     *                               name carries no extension); it is never sent
     *                               as a search filter. Pass '' to fall back to
     *                               the configured `format` setting, which is
     *                               always a whitelisted srt/ass/vtt value.
     *
     * @return list<array{
     *     id: string,
     *     language: non-empty-string,
     *     format: non-empty-string,
     *     downloads: int,
     *     filename: string,
     *     imdb_id: ?string,
     *     file_id: int,
     *     rating: ?float,
     *     hearing_impaired: bool,
     *     fps: ?float,
     *     files: list<array{file_id: int, file_name: ?string, cd_number: int}>
     * }>
     *
     * Results carry the API first page only (see the searchSubtitles() pagination law).
     *
     * @throws OpenSubtitlesException When the search fails.
     *
     * @since 0.4.0
     */
    public function searchByPathRaw(string $filePath, string $language = '', string $subtitleFormat = ''): array
    {
        $this->ensureEnabled();

        [$results] = self::hashThenFilenameSearch(
            $filePath,
            function (string $hash, int $size) use ($language, $subtitleFormat): array {
                return $this->searchByHashRaw($hash, $size, $language, $subtitleFormat);
            },
            function (string $basename) use ($language, $subtitleFormat): array {
                return $this->searchByFilenameRaw($basename, $language, $subtitleFormat);
            },
        );

        return $results;
    }

    /**
     * Low-level search for subtitles matching the given filename (fallback path).
     *
     * @param string $filename       Media filename.
     * @param string $language       OpenSubtitles-domain language code, sent to
     *                               the API VERBATIM. Unlike the contract search
     *                               entries, this low-level `*Raw` call does not
     *                               run the estate BCP-47 to provider alias
     *                               mapping (see {@see languageFilter()} and
     *                               {@see LANGUAGE_ALIASES}), so a caller passing
     *                               an estate code such as `pt-BR` here gets the
     *                               same silent-empty match the alias table
     *                               exists to prevent. Pass '' to fall back to
     *                               the configured `language` setting: that
     *                               setting is consulted ONLY as a default at
     *                               these `*Raw` entries — the contract
     *                               searches filter by the host-passed
     *                               per-request language list and ignore it.
     *                               The setting itself is bounded to the
     *                               provider-domain token class at
     *                               configuration (finding 020); a
     *                               caller-supplied code is not — verbatim
     *                               remains the law of this leg.
     * @param string $subtitleFormat Preferred format — shapes the result rows'
     *                               `format` metadata default only (when a file
     *                               name carries no extension); it is never sent
     *                               as a search filter. Pass '' to fall back to
     *                               the configured `format` setting, which is
     *                               always a whitelisted srt/ass/vtt value.
     *
     * @return list<array{
     *     id: string,
     *     language: non-empty-string,
     *     format: non-empty-string,
     *     downloads: int,
     *     filename: string,
     *     imdb_id: ?string,
     *     file_id: int,
     *     rating: ?float,
     *     hearing_impaired: bool,
     *     fps: ?float,
     *     files: list<array{file_id: int, file_name: ?string, cd_number: int}>
     * }>
     *
     * Results carry the API first page only (see the searchSubtitles() pagination law).
     *
     * @throws OpenSubtitlesException When the search fails.
     *
     * @since 0.1.0
     */
    public function searchByFilenameRaw(string $filename, string $language = '', string $subtitleFormat = ''): array
    {
        $language = $language ?: $this->language;
        $subtitleFormat = $subtitleFormat ?: $this->format;

        $this->ensureEnabled();

        // Fail-fast on a latched rate window BEFORE any dial (login included),
        // mirroring downloadRaw(): a deferred search must never re-post /login
        // into a window the API already declared dead.
        $this->guardSearchNotDeferred();

        $this->ensureConnected();

        return $this->searchSubtitles(
            $this->filenameQueryParams($filename, $language),
            $subtitleFormat,
            'filename',
        );
    }

    /**
     * Build the `/subtitles` query params for a filename-based search.
     *
     * A bare filename query is the weakest signal, but useful when we have
     * neither an IMDb ID nor an on-disk file to hash. When a `tt…` id is present
     * in the filename it is added for a stronger match.
     *
     * @param string      $filename    Media filename.
     * @param string|null $languageCsv Comma-separated language filter, or null for none.
     *
     * @return array<string, string>
     *
     * @since 0.5.0
     */
    private function filenameQueryParams(string $filename, ?string $languageCsv): array
    {
        $mediaInfo = $this->parseFilename($filename);

        $queryParams = self::withLanguages([], $languageCsv);

        if ($mediaInfo['imdb_id'] !== null) {
            $queryParams['imdb_id'] = $mediaInfo['imdb_id'];
        }

        $queryParams['query'] = pathinfo($filename, PATHINFO_FILENAME);

        return $queryParams;
    }

    /**
     * Search for subtitles matching the given `moviehash`.
     *
     * Sends both the hash (`moviehash`) and the file size (`moviebytesize`).
     * The v1 REST API primarily keys on `moviehash`; the byte size is included
     * for disambiguation and legacy-parameter compatibility.
     *
     * @param string $hash           OpenSubtitles `moviehash` (see {@see computeMovieHash()}).
     * @param int    $size           File size in bytes.
     * @param string $language       OpenSubtitles-domain language code, sent to
     *                               the API VERBATIM. Unlike the contract search
     *                               entries, this low-level `*Raw` call does not
     *                               run the estate BCP-47 to provider alias
     *                               mapping (see {@see languageFilter()} and
     *                               {@see LANGUAGE_ALIASES}), so a caller passing
     *                               an estate code such as `pt-BR` here gets the
     *                               same silent-empty match the alias table
     *                               exists to prevent. Pass '' to fall back to
     *                               the configured `language` setting: that
     *                               setting is consulted ONLY as a default at
     *                               these `*Raw` entries — the contract
     *                               searches filter by the host-passed
     *                               per-request language list and ignore it.
     *                               The setting itself is bounded to the
     *                               provider-domain token class at
     *                               configuration (finding 020); a
     *                               caller-supplied code is not — verbatim
     *                               remains the law of this leg.
     * @param string $subtitleFormat Preferred format — shapes the result rows'
     *                               `format` metadata default only (when a file
     *                               name carries no extension); it is never sent
     *                               as a search filter. Pass '' to fall back to
     *                               the configured `format` setting, which is
     *                               always a whitelisted srt/ass/vtt value.
     *
     * @return list<array{
     *     id: string,
     *     language: non-empty-string,
     *     format: non-empty-string,
     *     downloads: int,
     *     filename: string,
     *     imdb_id: ?string,
     *     file_id: int,
     *     rating: ?float,
     *     hearing_impaired: bool,
     *     fps: ?float,
     *     files: list<array{file_id: int, file_name: ?string, cd_number: int}>
     * }>
     *
     * Results carry the API first page only (see the searchSubtitles() pagination law).
     *
     * @throws OpenSubtitlesException When the search fails.
     *
     * @since 0.1.0
     */
    public function searchByHashRaw(string $hash, int $size, string $language = '', string $subtitleFormat = ''): array
    {
        $language = $language ?: $this->language;
        $subtitleFormat = $subtitleFormat ?: $this->format;

        $this->ensureEnabled();

        // Fail-fast on a latched rate window BEFORE any dial (login included),
        // mirroring downloadRaw(): a deferred search must never re-post /login
        // into a window the API already declared dead.
        $this->guardSearchNotDeferred();

        $this->ensureConnected();

        return $this->searchSubtitles([
            'moviehash' => $hash,
            'moviebytesize' => (string) $size,
            'languages' => $language,
        ], $subtitleFormat, 'hash');
    }

    /**
     * Execute a `/subtitles` GET search with the given query parameters and
     * filter the JSON:API results.
     *
     * @param array<string, string> $queryParams     Query parameters.
     * @param non-empty-string        $subtitleFormat  Preferred format
     *        (metadata default in filterSubtitles(), never a wire filter).
     * @param string                $context         Human label for error logs.
     * @param bool                  $allowAuthRetry  Internal: whether an HTTP
     *        401 may consume the single forced re-auth + retry budget (false
     *        on the retry leg itself, so the budget can never loop).
     *
     * @return list<array{
     *     id: string,
     *     language: non-empty-string,
     *     format: non-empty-string,
     *     downloads: int,
     *     filename: string,
     *     imdb_id: ?string,
     *     file_id: int,
     *     rating: ?float,
     *     hearing_impaired: bool,
     *     fps: ?float,
     *     files: list<array{file_id: int, file_name: ?string, cd_number: int}>
     * }>
     *
     * Pagination law: this issues exactly ONE API request and returns its
     * first page. The REST v1 envelope reports `meta.total_pages`, but pages
     * are deliberately never followed: walking pagination would multiply the
     * API calls per search against a rate-limited gateway, while the
     * language/format filters already narrow the set and every caller ranks
     * within the returned page. A caller that needs deeper results must
     * re-query with a narrower filter, not expect exhaustion of the catalog.
     *
     * @throws OpenSubtitlesException When the search fails — including a 2xx
     *         response whose body is not valid JSON or lacks the expected
     *         `data` envelope (never collapsed to an empty result).
     */
    private function searchSubtitles(
        array $queryParams,
        string $subtitleFormat,
        string $context,
        bool $allowAuthRetry = true,
    ): array {
        $this->guardSearchNotDeferred();

        $url = self::API_BASE . 'subtitles?' . http_build_query($queryParams);

        // Capture the token THIS dial sends (finding phlix-opensubtitles-014):
        // the 401 handler below judges the token that actually rode the
        // request, never whatever happens to be current when the 401 lands.
        $sentToken = $this->sessionToken;

        try {
            $response = $this->httpRequest('GET', $url, $this->authHeaders($sentToken));
        } catch (OpenSubtitlesException $e) {
            $this->logger->error("OpenSubtitles search by {$context} failed: " . $e->getMessage());

            throw new OpenSubtitlesException("Search by {$context} failed: " . $e->getMessage(), 0, $e);
        }

        if ($response['status'] < 200 || $response['status'] >= 300) {
            // A 401 on a request that carried a session token means the token
            // died server-side: refresh once and retry the search. The retry
            // leg runs with the budget spent, so this can never loop.
            if ($allowAuthRetry && $response['status'] === 401 && $this->attemptReauthAfter401($sentToken)) {
                return $this->searchSubtitles($queryParams, $subtitleFormat, $context, false);
            }

            // A 429's Retry-After is a server-imposed pause; honor it locally
            // for subsequent calls (no dials inside the window).
            $this->rememberRateWindow($response);

            $this->logger->error("OpenSubtitles search by {$context} failed: HTTP " . $response['status']);

            throw new OpenSubtitlesException("Search by {$context} failed: HTTP " . $response['status']);
        }

        $data = json_decode($response['body'], true, self::MAX_DECODE_DEPTH);

        // Fail-vs-empty separation: `[]` is
        // reserved for a parsed, valid, genuinely-empty `data` envelope. A 2xx
        // body that is not decodable JSON, or decodes without the expected
        // `data` list (gateway HTML page, truncated stream, error-in-200), is a
        // FAILURE and must surface as one — callers (and their empty-result
        // caching) must never see a broken call reported as "no subtitles".
        // Response content is deliberately NOT interpolated into the message.
        if (!is_array($data)) {
            $reason = 'response body was not a valid JSON envelope';

            $this->logger->error("OpenSubtitles search by {$context} failed: {$reason}");

            throw new OpenSubtitlesException("Search by {$context} failed: {$reason}");
        }

        if (!is_array($data['data'] ?? null)) {
            $reason = 'response envelope did not include a data list';

            $this->logger->error("OpenSubtitles search by {$context} failed: {$reason}");

            throw new OpenSubtitlesException("Search by {$context} failed: {$reason}");
        }

        // Decode-amplification bound (finding opensubtitles-009): the REST v1
        // gateway caps a page at 100 rows and this call never follows
        // pagination, so an envelope over MAX_ROWS is a broken gateway or an
        // amplification payload — a million tiny rows would otherwise walk the
        // entire filter/sort loop below (per-row gates, the total-order usort,
        // every materialized copy behind them) on the way to an empty or
        // hostile page. Abort loud BEFORE the loop; never truncate to the
        // budget, never deliver a partial page.
        $rowCount = count($data['data']);
        if ($rowCount > self::MAX_ROWS) {
            $reason = 'response envelope carried ' . $rowCount . ' rows, over the '
                . self::MAX_ROWS . '-row budget';

            $this->logger->error("OpenSubtitles search by {$context} failed: {$reason}");

            throw new OpenSubtitlesException("Search by {$context} failed: {$reason}");
        }

        /** @var list<array<string, mixed>> $subtitles */
        $subtitles = array_values($data['data']);

        return $this->filterSubtitles($subtitles, $subtitleFormat);
    }

    /**
     * Download a single subtitle file — strictly on demand (quota-metered).
     *
     * The real OpenSubtitles v1 REST API is a two-step flow:
     *
     * 1. `POST download` with a `file_id` JSON body returns a JSON envelope
     *    containing a temporary `link` URL plus download-quota accounting. This
     *    call itself counts against the account's download quota, so it must
     *    never be retried speculatively or looped. The ONE sanctioned re-issue
     *    is after an HTTP 401 session-token rejection — a rejected request
     *    consumed no quota, so refreshing the token and re-posting once is
     *    state recovery, not speculation ({@see attemptReauthAfter401()}).
     * 2. The actual subtitle bytes are fetched with a plain `GET` against that
     *    `link` (a different host, not `API_BASE`). The link must be HTTPS and
     *    must name a host inside the OpenSubtitles trust domain ({@see
     *    isTrustedDownloadLink()} — the scheme gate alone would leave the
     *    host itself attacker-influenceable), and it is fetched WITHOUT the
     *    consumer credentials — the API origin is the only host that ever
     *    sees the `Api-Key` or the session token.
     *
     * A step-2 fetch failure (transport error or non-2xx answer) leaves the
     * step-1 unit already spent: the burned file id and its paid link latch
     * briefly ({@see $spentStep}, finding opensubtitles-018), so an immediate
     * retry of the SAME file re-GETs the link without re-posting step 1 —
     * never a second billing for one download.
     *
     * Quota exhaustion is surfaced distinctly as
     * {@see OpenSubtitlesQuotaExceededException} — either from a 4xx `message`
     * body ({@see mapDownloadLinkFailure()}) or from a 200 response reporting
     * `remaining: 0` with no `link`.
     *
     * @param int $fileId OpenSubtitles file ID (`attributes.files[].file_id`);
     *        must be strictly positive — zero and negatives are cast residue of
     *        malformed input and are refused locally, never POSTed.
     *
     * @return SubtitleDownload
     *
     * @throws OpenSubtitlesQuotaExceededException When the download quota is exhausted.
     * @throws OpenSubtitlesException When the download otherwise fails, including
     *         a non-positive `$fileId`, an untrusted link host, a non-HTTPS
     *         link, or a link over {@see MAX_DOWNLOAD_LINK_BYTES}.
     *
     * @since 0.1.0
     */
    public function downloadRaw(int $fileId): SubtitleDownload
    {
        // Local fail-fast, cheaper than any state check: only ids this plugin
        // minted are positive (mapCandidates drops non-positive file ids), so
        // a zero or negative id is malformed input — and step 1 is a
        // quota-consuming call that must never be spent on a guaranteed miss.
        if ($fileId <= 0) {
            throw new OpenSubtitlesException(
                'OpenSubtitles download rejected: file id must be a positive integer, got ' . $fileId,
            );
        }

        $this->ensureEnabled();

        // Local fail-fast BEFORE any dial (login included): storming a window
        // the API already declared dead only deepens the hole.
        $this->guardDownloadNotDeferred();

        // Finding opensubtitles-018: a failed step-2 fetch leaves the step-1
        // unit spent. Within the short grace, a retry of the SAME file id
        // re-GETs the already-paid link — zero step-1 POSTs, zero login (the
        // link fetch is credential-free) — instead of silently re-billing.
        // takeSpentStep() consumes the latch, so this leg is the grace's one
        // use: a second failure surfaces and the next attempt honestly
        // re-dials step 1.
        $spent = $this->takeSpentStep($fileId);
        if ($spent !== null) {
            return $this->fetchStep2Content($fileId, $spent['link'], $spent['data'], $spent['fileName'], false);
        }

        // The format property is a parse-boundary invariant (whitelisted,
        // non-empty — see normalizeFormat()), so sub_format is always sent;
        // the vendor performs the requested conversion server-side.
        $body = ['file_id' => $fileId, 'sub_format' => $this->format];

        // Encode BEFORE any dial (login included): a body that cannot be sent
        // must never become a `(string) false` empty POST to the
        // quota-consuming endpoint. The JsonException message names the
        // encoding fault only, never the offending value.
        try {
            $payload = json_encode($body, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->logger->error(
                'OpenSubtitles download failed: request body could not be JSON-encoded: ' . $e->getMessage(),
            );

            throw new OpenSubtitlesException(
                'OpenSubtitles download failed: request body could not be JSON-encoded (' . $e->getMessage() . ')',
                0,
                $e,
            );
        }

        $this->ensureConnected();

        // Re-check after the deferred login: a login answered with a 429
        // `Retry-After` has just declared a rate window, and the
        // quota-consuming step-1 POST must not dial into it.
        $this->guardDownloadNotDeferred();

        $contentType = ['Content-Type' => 'application/json'];

        // The token this dial sends (finding phlix-opensubtitles-014) — the
        // 401 handler judges these bytes, not whatever is current at 401 time.
        $sentToken = $this->sessionToken;

        $reauthRetry = false;

        try {
            $linkResponse = $this->httpRequest(
                'POST',
                self::API_BASE . 'download',
                array_merge($contentType, $this->authHeaders($sentToken)),
                $payload,
                metered: true,
            );

            // A 401 here means our session token died server-side. The
            // rejected request consumed no quota (auth failed before the
            // download was registered), so refreshing the token and re-issuing
            // step-1 once is a bounded, non-speculative retry — the budget is
            // this single re-issue; a second 401 falls through to the failure
            // mapper below.
            $reauthRetry = $linkResponse['status'] === 401 && $this->attemptReauthAfter401($sentToken);
        } catch (OpenSubtitlesException $e) {
            throw $this->downloadDialFailure($e);
        }

        if ($reauthRetry) {
            // S-oss-024 (finding opensubtitles-034): re-run the deferred
            // guard before the metered re-issue. The superseded decision
            // 044 argued the guard-free leg was safe because a 429 during
            // the re-auth login fails re-auth outright (login() is
            // non-throwing, the latch arms, sessionToken stays null and
            // the re-issue is skipped) — but that reasoning never covered
            // the stale-token adoption branch, which returns true with no
            // login dial at all. A window latched during this call's
            // yields (a concurrent re-auth that both installed a fresher
            // token and drew a 429) therefore reached the wire. Search-side
            // symmetry: the search retry recurses into searchSubtitles(),
            // which re-runs guardSearchNotDeferred() at the top.
            //
            // The guard runs OUTSIDE the dial-error wrap above (r1 major):
            // that catch matches the PARENT OpenSubtitlesException, so a
            // guard verdict placed inside it was re-thrown as a plain
            // exception — erasing the quota branch's
            // OpenSubtitlesQuotaExceededException type, and with it
            // download()'s translation to the shared QuotaExceeded and the
            // resetTimeUtc / downloadsRemaining payload (the guard's own
            // docblock promises the opposite), and stacking the wrap's
            // prefix on the rate branch's own complete label (r1 info).
            // Here the refusal propagates with its own type and message,
            // exactly like the two entry guards and the search-side guard.
            $this->guardDownloadNotDeferred();

            // Re-capture at dial time (finding phlix-opensubtitles-014):
            // this leg sends whatever the re-auth adopted or installed.
            $retryToken = $this->sessionToken;

            try {
                $linkResponse = $this->httpRequest(
                    'POST',
                    self::API_BASE . 'download',
                    array_merge($contentType, $this->authHeaders($retryToken)),
                    $payload,
                    metered: true,
                );
            } catch (OpenSubtitlesException $e) {
                throw $this->downloadDialFailure($e);
            }
        }

        $decoded = json_decode($linkResponse['body'], true, self::MAX_DECODE_DEPTH);
        /** @var array<string, mixed> $data */
        $data = is_array($decoded) ? $decoded : [];

        // Remember the window BEFORE surfacing the failure, so the caller's
        // next attempt (the orchestrator may be looping files) is refused
        // locally instead of re-dialing a declared-dead quota/rate window.
        $this->rememberQuotaWindow($data);
        $this->rememberRateWindow($linkResponse);

        // Require a 2xx exactly like every other call: an unfollowed 3xx or a
        // 1xx is an honest status failure, never allowed to fall through to the
        // body parsing below (where it would be mis-reported as "no link").
        if ($linkResponse['status'] < 200 || $linkResponse['status'] >= 300) {
            throw $this->mapDownloadLinkFailure($linkResponse['status'], $data);
        }

        $remaining = self::intOrNull($data['remaining'] ?? null);
        $link = is_string($data['link'] ?? null) && $data['link'] !== '' ? $data['link'] : null;

        if ($link === null) {
            if ($remaining === 0) {
                throw self::quotaExceededException($data);
            }

            throw new OpenSubtitlesException(
                'OpenSubtitles download response did not include a download link',
            );
        }

        // The DTO fields below share the exception path's single-line
        // discipline (finding 007): control bytes scrubbed, size bounded,
        // absent-or-nothing reads as the fallback. Finding 011 adds the base
        // name reduction here too: the reported name is the same first moves
        // safeFilename() applies (trim, basename, then the separator strip),
        // so a provider-supplied path never reaches the public API as a path
        // and the downstream conversion stays idempotent — it re-reads an
        // already-base name unchanged. The raw pass-through must never
        // smuggle forged log lines, traversal components or unbounded names
        // onto the DTO.
        $fileName = "subtitle.{$this->format}";
        if (is_string($data['file_name'] ?? null)) {
            $base = str_replace(['/', '\\'], '', basename(trim($data['file_name'])));
            $reported = self::capFilenameBytes(self::scrubControlChars($base));
            // Strict-UTF-8 boundary (finding 010), applied AFTER the scrub
            // because the byte-wise fallback branch of scrubControlChars() only
            // removes control bytes and can leave a foreign-encoded payload's
            // invalid sequences standing. A reported name that is not
            // well-formed UTF-8 is refused to the synthesized default — never
            // half-kept — so the public DTO field is always renderable.
            if ($reported !== '' && self::strictUtf8Field($reported) !== null) {
                $fileName = $reported;
            }
        }

        // The link is a raw, response-supplied URL to a foreign host. Refuse
        // to fetch it in the clear, refuse hosts outside the OpenSubtitles
        // trust domain (a response-supplied target must never become a
        // general egress primitive), and never send consumer credentials
        // cross-origin ({@see foreignOriginHeaders()}).
        //
        // The length gate runs FIRST (finding 013): the link is admitted
        // with no upstream length bound, so an oversized value is a payload,
        // not a URL — it must never reach the request line, the per-host
        // client-map key, or any later parse of it. The refusal names only
        // the byte count, never the bytes themselves.
        if (strlen($link) > self::MAX_DOWNLOAD_LINK_BYTES) {
            $this->logger->error(
                'OpenSubtitles download link rejected: exceeds the ' . self::MAX_DOWNLOAD_LINK_BYTES
                . '-byte admission cap (' . strlen($link) . ' bytes)',
            );

            throw new OpenSubtitlesException(
                'OpenSubtitles download link is too long to fetch: it exceeds the '
                . self::MAX_DOWNLOAD_LINK_BYTES . '-byte admission cap; refusing the fetch',
            );
        }

        if (!str_starts_with($link, 'https://')) {
            $this->logger->error('OpenSubtitles download link rejected: not an HTTPS URL');

            throw new OpenSubtitlesException(
                'OpenSubtitles download link is not an HTTPS URL; refusing an in-the-clear fetch',
            );
        }

        if (!self::isTrustedDownloadLink($link)) {
            $this->logger->error('OpenSubtitles download link rejected: host outside the OpenSubtitles trust domain');

            throw new OpenSubtitlesException(
                'OpenSubtitles download link names a host outside the OpenSubtitles trust domain; refusing the fetch',
            );
        }

        return $this->fetchStep2Content($fileId, $link, $data, $fileName);
    }

    /**
     * Fetch the step-2 content of an admitted download link and build the DTO.
     *
     * Shared by the fresh path (the link of the step-1 response just parsed)
     * and the grace retry ({@see $spentStep}). On a fresh path a failure
     * latches the burned unit for one free re-GET; on the grace leg
     * ($armGrace false) it does not — one free re-GET per burn, never an
     * endless link-only loop that refreshes its own expiry (finding
     * opensubtitles-018).
     *
     * @param int                  $fileId    The download's file id.
     * @param string               $link      The admitted (gated) step-2 link.
     * @param array<string, mixed> $data      Decoded step-1 response body.
     * @param string               $fileName  Prepared DTO filename.
     * @param bool                 $armGrace  Whether a failure may latch the
     *                                        burned unit (false on the grace
     *                                        leg itself).
     *
     * @return SubtitleDownload
     *
     * @throws OpenSubtitlesException When the content fetch fails.
     */
    private function fetchStep2Content(
        int $fileId,
        string $link,
        array $data,
        string $fileName,
        bool $armGrace = true,
    ): SubtitleDownload {
        try {
            // Make the wire contract explicit: this plugin does not decode
            // Content-Encoding, and download() only asserts UTF-8 for bytes
            // it validates as text — so ask the link host for neither
            // compression nor (by failing validation) mislabeled payloads.
            $contentResponse = $this->httpRequest('GET', $link, ['Accept-Encoding' => 'identity']);
        } catch (OpenSubtitlesException $e) {
            if ($armGrace) {
                $this->rememberSpentStep($fileId, $link, $data, $fileName);
            }

            $this->logger->error('OpenSubtitles download failed: ' . $e->getMessage());

            throw new OpenSubtitlesException('OpenSubtitles download failed: ' . $e->getMessage(), 0, $e);
        }

        // S-oss-024 (finding opensubtitles-022): remember the window BEFORE
        // surfacing the failure, exactly like step 1 — a step-2 429 is the
        // API declaring a rate window, and the caller's next attempt must be
        // refused locally instead of re-dialing into it.
        $this->rememberRateWindow($contentResponse);

        if ($contentResponse['status'] < 200 || $contentResponse['status'] >= 300) {
            if ($armGrace) {
                $this->rememberSpentStep($fileId, $link, $data, $fileName);
            }

            $this->logger->error('OpenSubtitles download failed: HTTP ' . $contentResponse['status']);

            throw new OpenSubtitlesException('OpenSubtitles download failed: HTTP ' . $contentResponse['status']);
        }

        return new SubtitleDownload(
            content: $contentResponse['body'],
            format: $this->format,
            fileName: $fileName,
            // Finding 029: the sibling quota counter (`remaining`) rides the
            // numeric-string boundary law through intOrNull(); a bare is_int()
            // here reports `requests: "12"` as null while the DTO shows
            // remaining=12, so the pair cannot be reconciled by the caller.
            requestsUsed: self::intOrNull($data['requests'] ?? null),
            downloadsRemaining: self::intOrNull($data['remaining'] ?? null),
            quotaMessage: self::apiFieldExcerpt($data['message'] ?? null, self::API_MESSAGE_EXCERPT_BYTES),
            resetTime: self::apiFieldExcerpt($data['reset_time'] ?? null),
            resetTimeUtc: self::apiFieldExcerpt($data['reset_time_utc'] ?? null),
        );
    }

    /**
     * Latch a burned-but-undelivered step-1 unit so the caller's next attempt
     * of the same file re-GETs the paid link instead of re-posting step 1
     * (finding opensubtitles-018). The refusal is disclosed, not silent: the
     * warning names the spent unit and the free re-GET window.
     *
     * @param int                  $fileId   The burned file id (>0 by entry gate).
     * @param string               $link     The admitted step-2 link.
     * @param array<string, mixed> $data     Decoded step-1 response body.
     * @param string               $fileName Prepared DTO filename.
     *
     * @return void
     */
    private function rememberSpentStep(int $fileId, string $link, array $data, string $fileName): void
    {
        $this->spentStep = [
            'fileId' => $fileId,
            'link' => $link,
            'data' => $data,
            'fileName' => $fileName,
            'deadlineNs' => self::monotonicNs()
                + self::SPENT_STEP_RETRY_TTL_SEC * self::NANOSECONDS_PER_SECOND,
        ];

        $this->logger->warning(
            'OpenSubtitles download failed after step 1 was metered: the quota unit for file '
                . $fileId . ' is spent; a retry within ' . self::SPENT_STEP_RETRY_TTL_SEC
                . 's re-fetches the paid link without a second POST',
        );
    }

    /**
     * Take the latched burned unit for a retry of $fileId, if one is held and
     * fresh. Consumes the latch (one grace per burn); an expired hold is
     * dropped, and a hold for a DIFFERENT file id is left alone — its unit
     * may still be rescued by that file's own retry.
     *
     * @return array{fileId: int, link: string, data: array<string, mixed>, fileName: string, deadlineNs: int}|null
     */
    private function takeSpentStep(int $fileId): ?array
    {
        $spent = $this->spentStep;

        if ($spent === null) {
            return null;
        }

        if (self::monotonicNs() >= $spent['deadlineNs']) {
            $this->spentStep = null;

            return null;
        }

        if ($spent['fileId'] !== $fileId) {
            return null;
        }

        $this->spentStep = null;

        return $spent;
    }

    /**
     * Wrap a step-1 dial failure (the POST threw rather than answering) into
     * the download-failure exception the raw API's contract promises, logging
     * the cause first.
     *
     * Returns rather than throws so the caller decides: the dial-error arms
     * wrap it, while a local guard verdict must propagate untouched with its
     * own type (r1 major) and therefore never rides this path.
     *
     * @param OpenSubtitlesException $e The dial failure to wrap.
     *
     * @return OpenSubtitlesException Ready to be thrown by the caller.
     */
    private function downloadDialFailure(OpenSubtitlesException $e): OpenSubtitlesException
    {
        $this->logger->error('OpenSubtitles download failed: ' . $e->getMessage());

        return new OpenSubtitlesException('OpenSubtitles download failed: ' . $e->getMessage(), 0, $e);
    }

    /**
     * Translate a non-2xx failure from the step-1 `POST download` call into
     * either a quota-specific exception or the generic download-failure exception.
     *
     * @param int                  $statusCode The HTTP status of the step-1 response.
     * @param array<string, mixed> $data       Decoded step-1 response body.
     *
     * @return OpenSubtitlesException Ready to be thrown by the caller.
     *
     * @since 0.3.2
     */
    private function mapDownloadLinkFailure(int $statusCode, array $data): OpenSubtitlesException
    {
        // Classify on the RAW message (the heuristic must see what the API
        // said), but only a bounded single-line excerpt ever crosses the
        // log/throw boundary.
        $message = is_string($data['message'] ?? null) ? $data['message'] : null;
        $excerpt = self::apiFieldExcerpt($message, self::API_MESSAGE_EXCERPT_BYTES);

        if ($statusCode < 500 && $message !== null && $excerpt !== null && self::looksLikeQuotaMessage($message)) {
            $this->logger->warning('OpenSubtitles download quota exceeded: ' . $excerpt);

            return new OpenSubtitlesQuotaExceededException(
                $excerpt,
                resetTime: self::apiFieldExcerpt($data['reset_time'] ?? null),
                resetTimeUtc: self::apiFieldExcerpt($data['reset_time_utc'] ?? null),
                downloadsRemaining: self::intOrNull($data['remaining'] ?? null),
            );
        }

        $detail = $excerpt ?? ('HTTP ' . $statusCode);
        $this->logger->error('OpenSubtitles download failed: ' . $detail);

        return new OpenSubtitlesException('OpenSubtitles download failed: ' . $detail);
    }

    /**
     * Build a quota-exceeded exception from a step-1 `POST download` response
     * body that reported `remaining: 0` with no `link`.
     *
     * @param array<string, mixed> $data Decoded step-1 response body.
     *
     * @return OpenSubtitlesQuotaExceededException
     *
     * @since 0.3.2
     */
    private static function quotaExceededException(array $data): OpenSubtitlesQuotaExceededException
    {
        $message = self::apiFieldExcerpt($data['message'] ?? null, self::API_MESSAGE_EXCERPT_BYTES)
            ?? 'OpenSubtitles download quota exceeded: no downloads remaining';

        return new OpenSubtitlesQuotaExceededException(
            $message,
            resetTime: self::apiFieldExcerpt($data['reset_time'] ?? null),
            resetTimeUtc: self::apiFieldExcerpt($data['reset_time_utc'] ?? null),
            downloadsRemaining: self::intOrNull($data['remaining'] ?? null),
        );
    }

    /**
     * Bounded single-line excerpt of a provider-supplied string field, for
     * any value that crosses a log or throw boundary (exception message or
     * exception context field). Non-strings and values that collapse to
     * nothing read as null, so callers keep their "field absent" fallback.
     *
     * @param mixed $value     Raw decoded field value.
     * @param int   $maxLength Byte budget, see {@see safeMessageExcerpt()}.
     *
     * @return non-empty-string|null
     */
    private static function apiFieldExcerpt(mixed $value, int $maxLength = 64): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $excerpt = self::safeMessageExcerpt($value, $maxLength);

        return $excerpt !== '' ? $excerpt : null;
    }

    /**
     * Drop a message's trailing sentence period(s) so a clause can be joined
     * onto it without a "24h.; ..." collision. The `'...'` truncation marker
     * of {@see safeMessageExcerpt()} is not a sentence period and is kept, so
     * a cut excerpt still reads as cut. A message that is nothing but periods
     * reads as null, so callers keep their "field absent" fallback.
     *
     * @param non-empty-string|null $message Bounded excerpt, or null when absent.
     *
     * @return non-empty-string|null
     */
    private static function withoutTrailingPeriod(?string $message): ?string
    {
        if ($message === null || str_ends_with($message, '...')) {
            return $message;
        }

        $trimmed = rtrim($message, '. ');

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * Heuristically decide whether an API error message describes download
     * quota exhaustion.
     *
     * @param string $message API-provided error message text.
     *
     * @return bool True if the message looks like a quota-exceeded notice.
     *
     * @since 0.3.2
     */
    private static function looksLikeQuotaMessage(string $message): bool
    {
        // The allowed+download phrasing is a budget-exhaustion idiom ("you
        // have downloaded your allowed N subtitles"), not a permission one.
        // A per-file "not allowed for this file" error (e.g. a VIP-gated
        // file, finding 034) shares both words but names no exhaustion —
        // labeled quota it would poison the caller's quota state with a
        // false window. The per-file phrasing excludes that arm.
        return stripos($message, 'quota') !== false
            || stripos($message, 'download limit') !== false
            || (stripos($message, 'allowed') !== false
                && stripos($message, 'download') !== false
                && stripos($message, 'for this file') === false);
    }

    /**
     * Perform a non-blocking HTTP request via `workerman/http-client`.
     *
     * Uses the canonical cooperative-wait pattern documented in phlix-server
     * `CLAUDE.md`: the request callbacks flip a shared `done` flag and the loop
     * yields (`usleep`) to the event loop until the response arrives or the
     * timeout elapses — a real-time bound measured on the monotonic clock in
     * {@see WAIT_NAP_USEC} millisecond naps. A closure `$transport` seam
     * short-circuits this for tests, and {@see $requestWaitBoundOverride}
     * bounds the real wait's deadline so the timeout arm stays pinnable
     * inside a unit suite (finding 013).
     *
     * Returns the status code and body for EVERY HTTP response (including 4xx /
     * 5xx) rather than throwing on error status — callers inspect the status.
     * Only genuine transport failures (connection/timeout) and over-cap
     * response bodies throw; see {@see MAX_RESPONSE_BYTES}. A throw that
     * escapes the dial itself synchronously — psr7 rejecting a malformed
     * response-supplied URL, e.g. — is converted into the same declared
     * class with the same message shape, never left to escape it
     * (finding 037).
     *
     * Redirects are refused outright: the options pin `allow_redirects.max`
     * to 0, so the vendored client hands any 3xx straight back here instead
     * of following it, and the caller's own status band rejects it as an
     * explicit HTTP failure. This is what makes the credential-custody law
     * ({@see isApiOrigin()}) true on the wire — a followed redirect would
     * replay these very options, headers with the Api-Key and session token
     * included, to whatever host the response's Location names.
     *
     * @param string                $method  HTTP method.
     * @param string                $url     Absolute URL (or a path relative to API_BASE).
     * @param array<string, string> $headers Request headers.
     * @param string|null           $body    Raw request body (JSON), or null.
     * @param bool                  $metered Whether this dial spends download
     *                                       quota upstream. On a local
     *                                       timeout the message gains the
     *                                       at-least-once disclosure (finding
     *                                       036): the wait gave up, not the
     *                                       wire, so the vendor may still
     *                                       have registered the download.
     *
     * @return array{status:int, body:string, headers?:array<string,string|list<string>>}
     *         `headers` is the response-header map (always present on the real
     *         transport; a seam may omit it when the scenario needs none).
     *
     * @throws OpenSubtitlesException On transport/network failure or an over-cap response.
     */
    private function httpRequest(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        bool $metered = false,
    ): array {
        // Session generation this dial belongs to, captured at entry: the
        // callbacks below fire from the event loop after yields, and a
        // resetTransientState() (configure/onEnable/onDisable) landing
        // meanwhile makes every later landing stale — neither a state
        // write-back nor a latch feed may survive it (finding
        // opensubtitles-015). The belt is the same shape as the
        // $waiterAbandoned flag below: the callback consults the captured
        // value against the live counter at landing time.
        $epoch = $this->sessionEpoch;

        // Wire-posture choke point (finding opensubtitles-035): a plain-http
        // absolute URL is refused HERE, not only behind the download-link
        // admission gate in downloadRaw() — no request this provider builds
        // may travel in the clear, whatever path constructed it. The declared
        // exceptions: relative paths still ride API_BASE (https), and https
        // absolutes are still dialed unchanged.
        if (str_starts_with($url, 'http://')) {
            throw new OpenSubtitlesException(
                'OpenSubtitles transport refuses a plain-http URL; no in-the-clear request is dialed',
            );
        }

        if (!str_starts_with($url, 'https://')) {
            $url = self::API_BASE . ltrim($url, '/');
        }

        $headers = array_merge(
            self::isApiOrigin($url) ? $this->defaultHeaders() : $this->foreignOriginHeaders(),
            $headers,
        );

        if ($this->transport !== null) {
            return self::assertWithinResponseCap(($this->transport)($method, $url, $headers, $body));
        }

        // The request's origin, decided once here from the final URL: the
        // abandonment feed in the success callback below is origin-gated
        // exactly like the live feed sites it stands behind (finding 017),
        // and a late callback must never re-derive what the dial already
        // knew. The seam path above never reaches a late landing.
        $isApiOriginRequest = self::isApiOrigin($url);

        $state = ['status' => 0, 'body' => '', 'headers' => [], 'error' => null, 'done' => false];

        // Set the moment the cooperative wait gives up below; captured by
        // reference into the success callback so a response that lands AFTER
        // the abandonment still feeds its declarations to the latches
        // instead of writing into a state nobody reads (finding 026).
        /** @var bool $waiterAbandoned */
        $waiterAbandoned = false;

        // Running total of streamed response bytes (the client emits each
        // body chunk through `progress` before writing it to its buffer).
        $receivedBytes = 0;

        $options = [
            'method' => $method,
            'headers' => $headers,
            // Never follow a redirect: the vendor default (max 5) would
            // re-issue these options — headers with the Api-Key and session
            // token included — to the Location host, defeating the
            // credential scoping below with an attacker-chosen (or merely
            // misconfigured) hop. At max 0 the client hands the 3xx straight
            // to the success callback and each caller's status band refuses
            // it. Pinned by the redirect-refusal tests.
            'allow_redirects' => ['max' => 0],
            // Abort mid-flight once the cap is crossed: throwing here rides
            // the client's error path, which closes the connection and
            // records $state['error'] — an over-cap body is never delivered.
            'progress' => function (string $chunk) use (&$receivedBytes): void {
                $receivedBytes += strlen($chunk);
                if ($receivedBytes > self::MAX_RESPONSE_BYTES) {
                    throw new OpenSubtitlesException(self::responseCapExceededMessage());
                }
            },
            'success' => function (Response $response) use (
                &$state,
                &$waiterAbandoned,
                &$receivedBytes,
                $isApiOriginRequest,
                $epoch,
            ): void {
                $state['status'] = $response->getStatusCode();
                // PSR-7 shape: array<string, list<string>>. The 429 Retry-After
                // and future header consumers read it through headerValue().
                $state['headers'] = $response->getHeaders();

                if ($waiterAbandoned) {
                    if ($this->sessionEpoch !== $epoch) {
                        // The session this dial belonged to was reset
                        // (reconfigured or cycled) while the late landing
                        // pumped: its declarations describe windows
                        // resetTransientState() has already cleared, and
                        // feeding them here would re-arm what the caller-side
                        // belts just discarded. The landing dies unread
                        // (finding opensubtitles-015).
                        $response->getBody()->close();

                        return;
                    }

                    // The caller already saw the local timeout and nobody
                    // reads this $state any more, so materializing the body
                    // would cost a copy — and the feed below a decode — that
                    // no business logic can ever observe (finding 017). The
                    // declarations worth salvaging ride the status line and
                    // the headers; a body adds only the API's JSON quota
                    // envelope, and only when it is small enough to BE one:
                    // past LATE_FEED_JSON_BUDGET_BYTES (measured on the
                    // progress guard's running total, captured by reference)
                    // the landing is a payload, not a declaration, and its
                    // stream is closed unread. The origin gate mirrors the
                    // live feeders — a foreign link host's answer never
                    // arms the account latches from this path.
                    $lateBody = '';
                    if ($isApiOriginRequest && $receivedBytes <= self::LATE_FEED_JSON_BUDGET_BYTES) {
                        $lateBody = (string) $response->getBody()->getContents();
                        if (!str_starts_with($lateBody, '{')) {
                            // Not a JSON object: nothing in it can declare a
                            // window, and the feed never decodes it.
                            $lateBody = '';
                        }
                    } else {
                        $response->getBody()->close();
                    }

                    /** @var array<string, list<string>> $lateHeaders */
                    $lateHeaders = $state['headers'];
                    $this->feedLatchesAfterAbandonment([
                        'status' => $state['status'],
                        'body' => $lateBody,
                        'headers' => $lateHeaders,
                    ], $isApiOriginRequest);

                    return;
                }

                $state['body'] = $response->getBody()->getContents();
                $state['done'] = true;
            },
            'error' => function (Throwable $error) use (&$state): void {
                $state['error'] = $error;
                $state['done'] = true;
            },
        ];

        if ($body !== null) {
            $options['data'] = $body;
        }

        $client = $this->httpClientFor($url);
        $host = self::requestHost($url);

        // Mark the host in flight for the dial and the whole cooperative
        // wait: other coroutines may churn the client map meanwhile, and the
        // LRU bound must never evict (and close) the client this request is
        // riding. Nothing between httpClientFor() and this line yields. The
        // marker bounds the WAIT, not the wire (finding 024): the finally
        // below releases it when the local deadline expires even though the
        // abandoned request may still hold a socket until the pool's own
        // timeout timer reaps it ({@see closeHttpClient()}); a landing on
        // that late socket still feeds the latches (finding 026), so the
        // law pinned here is "never evict a host whose wait is unsettled",
        // not "never evict a host with a socket open".
        $this->httpClientsInFlight[$host] = ($this->httpClientsInFlight[$host] ?? 0) + 1;

        try {
            try {
                $client->request($url, $options);
            } catch (OpenSubtitlesException $syncThrow) {
                // Already the declared failure shape — keep its identity
                // (a caller-double may surface the progress guard's cap
                // throw synchronously).
                throw $syncThrow;
            } catch (Throwable $syncThrow) {
                // A throw escaping the dial synchronously — psr7 Uri
                // rejecting a malformed response-supplied URL, e.g. — must
                // not breach the single declared class (finding 037):
                // convert it with the message shape of the error-callback
                // arm below, keeping the original in the chain. The message
                // is excerpted (finding 013): psr7 embeds the raw URL in it,
                // and a response-supplied URL must never pad the failure
                // surface to its own length.
                throw new OpenSubtitlesException(
                    'HTTP request failed: '
                    . self::safeMessageExcerpt($syncThrow->getMessage(), self::URL_EXCERPT_BYTES),
                    0,
                    $syncThrow,
                );
            }

            // Cooperative wait — yields to the event loop (Swoole coroutine hooks
            // make usleep yield), allowing other tasks to proceed meanwhile.
            // One real-time deadline on the monotonic clock: scheduler latency
            // stretches the naps, never the total bound (finding 022). The
            // (HTTP_TIMEOUT_SEC + 1)-second bound runs through the seam so
            // the timeout arm stays pinnable without paying 31 wall seconds
            // (finding 013, {@see $requestWaitBoundOverride}).
            $boundOverride = self::$requestWaitBoundOverride;
            $boundSeconds = $boundOverride instanceof \Closure
                ? (int) $boundOverride()
                : self::HTTP_TIMEOUT_SEC + 1;

            $deadlineNs = self::monotonicNs() + $boundSeconds * self::NANOSECONDS_PER_SECOND;
            // Measured, not assumed (finding 005): the loop owns its own
            // nap tally and its own start stamp, so the fault report states
            // what THIS wait did — never inferred from a shared counter.
            $waitStartedNs = self::monotonicNs();
            $naps = 0;
            while (!$state['done'] && self::monotonicNs() < $deadlineNs) {
                usleep(self::WAIT_NAP_USEC);
                $naps++;
            }
            if (!$state['done']) {
                self::reportUnyieldedCooperativeWait(
                    $naps,
                    (self::monotonicNs() - $waitStartedNs) / self::NANOSECONDS_PER_SECOND,
                );
            }
        } finally {
            // In flight: the marker armed above is always present here, and
            // this finally is its only release.
            $remaining = $this->httpClientsInFlight[$host] - 1;
            if ($remaining > 0) {
                $this->httpClientsInFlight[$host] = $remaining;
            } else {
                unset($this->httpClientsInFlight[$host]);
            }
        }

        if ($state['error'] instanceof Throwable) {
            // Excerpted like the synchronous arm above (finding 013): a
            // transport error may carry the request URL in its message.
            throw new OpenSubtitlesException(
                'HTTP request failed: '
                . self::safeMessageExcerpt($state['error']->getMessage(), self::URL_EXCERPT_BYTES),
                0,
                $state['error'],
            );
        }

        if (!$state['done']) {
            // Arm the abandonment latch BEFORE throwing: the caller sees the
            // timeout, but a callback that lands on this $state later must
            // know the wait is over and route its declarations to the
            // latches instead of writing into a state nobody reads
            // (finding 026).
            $waiterAbandoned = true;

            // A metered dial's timeout is at-least-once quota (finding 036):
            // the local wait gave up, the wire may not have — the vendor can
            // still register this POST and spend the unit. Say so, so an
            // orchestrator retrying this shape counts the spent unit.
            throw new OpenSubtitlesException(
                'HTTP request timed out after ' . self::HTTP_TIMEOUT_SEC . 's'
                    . ($metered ? self::METERED_TIMEOUT_SUFFIX : ''),
            );
        }

        // Authoritative single choke point: covers the real transport result
        // exactly as it covers the seam above. $state['headers'] is provably
        // either the PSR-7 getHeaders() map (string header names) or the
        // initial empty array.
        /** @var array<string, list<string>> $responseHeaders */
        $responseHeaders = $state['headers'];

        return self::assertWithinResponseCap([
            'status' => $state['status'],
            'body' => $state['body'],
            'headers' => $responseHeaders,
        ]);
    }

    /**
     * Feed the rate/quota latches from a response that landed AFTER the
     * cooperative wait in {@see httpRequest()} abandoned the request
     * (finding 026, on the release boundary documented by finding 024): the
     * caller already saw the timeout, so the payload never reaches business
     * logic — but a 429 Retry-After or an exhausted-quota declaration
     * arriving here is real upstream information, and dropping it silently
     * invites the next call to re-dial straight into the declared window.
     *
     * Origin-gated (finding 017): only a landing from the API origin may
     * arm the account latches. The abandonment path admits a response
     * through no status band and no caller, so a foreign (download-link)
     * host's body is never a source of account declarations here — one
     * hostile or misconfigured CDN edge could otherwise park both latches
     * for their full clamp horizon. The LIVE step-2 leg stays as S-oss-024
     * landed it (its 429 feeds the rate latch deliberately, documented at
     * {@see rememberRateWindow()}); this gate narrows only the late feed,
     * which must never out-widen the live path it stands behind.
     *
     * The body arrives pre-screened by the success callback — empty unless
     * the landing was an API-origin dial whose streamed size fit
     * {@see LATE_FEED_JSON_BUDGET_BYTES} and began with `{` — so the decode
     * here runs over declaration-sized JSON only. Both recorders self-gate
     * (only a 429 with a parseable Retry-After, or a remaining=0 body with
     * a future reset_time_utc, arms anything) and are idempotent, so
     * re-feeding is harmless. The order mirrors the live feeders: quota
     * first, then the rate window.
     *
     * @param array{status:int, body:string, headers:array<string, list<string>>} $response
     *
     * @return void
     */
    private function feedLatchesAfterAbandonment(array $response, bool $isApiOrigin): void
    {
        if (!$isApiOrigin) {
            $this->logger->debug(
                'OpenSubtitles response landed after the local wait abandoned a foreign-origin'
                    . ' request; its declarations are not fed to the account latches',
                ['status' => $response['status']],
            );

            return;
        }

        $data = [];
        if ($response['body'] !== '') {
            $decoded = json_decode($response['body'], true, self::MAX_DECODE_DEPTH);
            /** @var array<string, mixed> $data */
            $data = is_array($decoded) ? $decoded : [];
        }

        $this->rememberQuotaWindow($data);
        $this->rememberRateWindow($response);

        $this->logger->debug(
            'OpenSubtitles response landed after the local wait abandoned the request;'
                . ' its rate/quota declarations were fed to the latches',
            ['status' => $response['status']],
        );
    }

    /**
     * The canonical over-cap failure message.
     *
     * @return string
     *
     * @since 0.6.0
     */
    private static function responseCapExceededMessage(): string
    {
        // MAX_RESPONSE_BYTES is an exact multiple of 1 MiB; >>20 is the
        // locale-proof integer path (float-to-string would risk a decimal
        // comma under non-en locales). The constant stays the source of truth.
        return 'HTTP response exceeded the ' . (self::MAX_RESPONSE_BYTES >> 20) . ' MiB cap';
    }

    /**
     * Guard a response envelope against {@see MAX_RESPONSE_BYTES}.
     *
     * Early-exit on the healthy path; an over-cap body never reaches a caller
     * as a return value (fail loud, never partial or empty "success").
     *
     * @param array{status:int, body:string, headers?:array<string,string|list<string>>} $response
     *
     * @return array{status:int, body:string, headers?:array<string,string|list<string>>} The unchanged response.
     *
     * @throws OpenSubtitlesException When the body exceeds the cap.
     *
     * @since 0.6.0
     */
    private static function assertWithinResponseCap(array $response): array
    {
        if (strlen($response['body']) <= self::MAX_RESPONSE_BYTES) {
            return $response;
        }

        throw new OpenSubtitlesException(self::responseCapExceededMessage());
    }

    /**
     * True when `$url`'s host is the OpenSubtitles API origin — the only host
     * allowed to see the consumer `Api-Key` and the session token
     * ({@see defaultHeaders()}). Download links point at a different,
     * response-supplied host; they get identity ({@see foreignOriginHeaders()})
     * but never credentials — closing the credential-exfiltration-by-response
     * vector where a single malformed or malicious link value would otherwise
     * ship the long-lived consumer key cross-origin.
     *
     * The claim covers the sent request; it survives 3xx responses only
     * because redirects are refused outright at the transport
     * (`allow_redirects` max 0 in {@see httpRequest()}) — a followed hop
     * would replay these headers to whatever host the response names.
     *
     * The host is case-folded before comparison — DNS names are
     * case-insensitive, and ALL THREE host-reading sites (this predicate,
     * {@see isTrustedDownloadLink()} and {@see requestHost()}, which keys the
     * per-host strict-TLS client pool) normalize identically, so one spelling
     * of a host can never receive a credential decision that depends on
     * which predicate consults it. (Exact-case comparison here was fail-safe
     * only while this predicate was withhold-only; symmetric normalization
     * keeps it safe if it ever gates a grant, and it keeps the pool's client
     * identity in step with the decision taken for the same host.)
     */
    private static function isApiOrigin(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false;
        }

        return strtolower($host) === self::API_HOST;
    }

    /**
     * True when `$url` names a host inside the OpenSubtitles download-link
     * trust domain ({@see DOWNLOAD_LINK_TRUST_DOMAINS}) on the canonical HTTPS
     * port. The boundary match accepts a host only when it equals a trusted
     * domain or carries it as a dot-prefixed suffix, which refuses
     * look-alike hosts such as `opensubtitles.com.attacker.example`
     * and `evil-opensubtitles.com`; an explicit port other than 443 would
     * dial the trusted name's TLS origin on an attacker-chosen service port,
     * so only the default port (or none) is accepted.
     *
     * The link is response-supplied, so its bytes are attacker-influenceable
     * and the danger is not the well-formed host but a value that the trust
     * gate and the HTTP client PARSE DIFFERENTLY (finding opensubtitles-008).
     * Two measures close that gap:
     *
     * 1. The forbidden-byte scan ({@see DOWNLOAD_LINK_FORBIDDEN_BYTE_PATTERN})
     *    and the `printf`-class charset gate
     *    ({@see DOWNLOAD_LINK_CHARSET_PATTERN}) run FIRST, before any URL is
     *    parsed. A link carrying `\`, `@`, whitespace or a control byte — or
     *    any byte outside the printable URL class — is refused outright, so
     *    the characters that make one parser's authority boundary differ from
     *    another's never reach a comparison at all.
     * 2. Host and port are then read through a `Workerman\Psr7\Uri` — the
     *    same class {@see \Workerman\Http\Request} wraps around the URL and
     *    whose `getHost()`/`getPort()` its `connect()` dials. Leaning on
     *    PHP's `parse_url()` here let the trust decision and the socket target
     *    diverge on exactly the malformed inputs this gate exists to police;
     *    sourcing both from psr7 means a link the gate trusts is dialled at
     *    the host and port psr7 normalizes it to. psr7 lowercases the host and
     *    strips a default `443`, so `:443` and `:0443` read as the canonical
     *    no-explicit-port case (accepted) while `:8443` survives as a
     *    non-default port (refused). A URL psr7 cannot parse throws here just
     *    as it would when the client builds its request, and fails closed.
     *
     * Unparseable and empty hosts fail closed. A trusted name whose DNS
     * answer points at a private address remains an upstream/DNS posture
     * question outside this plugin: a check-then-dial resolution probe would
     * re-resolve differently than the client's own dial anyway (DNS
     * rebinding), so the honest boundary here is the name itself.
     *
     * @since 0.7.0
     */
    private static function isTrustedDownloadLink(string $url): bool
    {
        // Pre-reject the parse-differential classes BEFORE any URL is parsed.
        // The forbidden-byte scan and the charset allowlist are complementary:
        // `@` is a legal URL character (passes the charset) but is a userinfo
        // smuggle (denied by the scan), while a raw high byte slips the scan
        // but is rejected by the charset. Either refusal returns false without
        // ever handing the value to a parser.
        if (preg_match(self::DOWNLOAD_LINK_FORBIDDEN_BYTE_PATTERN, $url) === 1) {
            return false;
        }

        if (preg_match(self::DOWNLOAD_LINK_CHARSET_PATTERN, $url) !== 1) {
            return false;
        }

        // Compare host and port through the psr7 Uri the client will build, so
        // the gate's view and the dial's view cannot diverge. An unparseable
        // URL throws exactly as it would at request-build time; fail closed.
        try {
            $uri = new Uri($url);
        } catch (Throwable) {
            return false;
        }

        $host = $uri->getHost();
        if ($host === '') {
            return false;
        }

        $port = $uri->getPort();
        if ($port !== null && $port !== 443) {
            return false;
        }

        // psr7's filterHost() already lowercases the host, so the case-fold
        // identity the pool and isApiOrigin() rely on is preserved here.
        foreach (self::DOWNLOAD_LINK_TRUST_DOMAINS as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The descriptive, contact-bearing User-Agent required by OpenSubtitles'
     * ToS. It is identification, not a credential, so it rides EVERY request,
     * API origin and foreign hosts alike (see {@see USER_AGENT_CONTACT_URL}).
     */
    private static function userAgent(): string
    {
        return 'Phlix-Plugin-OpenSubtitles/' . self::pluginVersion()
            . ' (+' . self::USER_AGENT_CONTACT_URL . ')';
    }

    /**
     * Headers sent on requests to the API origin ({@see isApiOrigin()}).
     *
     * @return array<string, string>
     */
    private function defaultHeaders(): array
    {
        return [
            'Api-Key' => $this->apiKey,
            'User-Agent' => self::userAgent(),
            'Accept' => 'application/json',
            // Finding opensubtitles-026: this plugin decodes no
            // Content-Encoding anywhere — the step-2 download leg already
            // pins `identity` at its call site, and an API envelope that
            // arrived gzipped would reach json_decode as opaque bytes and
            // fail as a confusing "not a valid JSON envelope". Ask for the
            // wire form we can read, symmetrically on both legs.
            'Accept-Encoding' => 'identity',
        ];
    }

    /**
     * Headers sent to any host OTHER than the API origin (the step-2
     * download-link fetch). Deliberately credential-free: the consumer key
     * and session token belong to {@see API_HOST} alone.
     *
     * @return array<string, string>
     */
    private function foreignOriginHeaders(): array
    {
        return [
            'User-Agent' => self::userAgent(),
        ];
    }

    /**
     * Read one response header case-insensitively. Real transports deliver
     * PSR-7 `list<string>` values; seams may carry a plain string. Anything
     * else (missing, empty list, non-scalar) reads as null — no window.
     *
     * @param array<array-key, mixed> $headers
     */
    private static function headerValue(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (!is_string($key) || strcasecmp($key, $name) !== 0) {
                continue;
            }

            if (is_array($value)) {
                $value = reset($value);
            }

            if (is_string($value) || is_numeric($value)) {
                return (string) $value;
            }

            return null;
        }

        return null;
    }

    /**
     * Remember a server-imposed HTTP 429 `Retry-After` window (delta-seconds
     * or HTTP-date) so subsequent calls refuse locally until it passes. A
     * missing or unparseable header latches nothing — honest: without a
     * promised window the next call goes to the network as it always has.
     * A window beyond {@see MAX_LATCH_WINDOW_SEC} is clamped to it
     * ({@see clampLatchHorizon()}), so one hostile 429 cannot park the
     * provider until restart.
     *
     * Origin-scoping (S-oss-024): the direct feed sites are API-origin dials
     * (`login`, search, step-1 `download`) except the step-2 content leg,
     * which dials the response-supplied link host; the sixth feeder,
     * {@see feedLatchesAfterAbandonment()}, is API-origin-gated (finding
     * 017): a late landing from the link host arms nothing, because the
     * abandonment path admits a response through no status band and a
     * foreign edge's body is never the API's account declaration. A
     * link-host 429 on the LIVE step-2 leg feeds the same latch
     * deliberately — the rate gateway fronts both hosts and the window it
     * declares is account-wide — and the latch itself carries no origin: it
     * only holds back future dials, so remembering a foreign-host window
     * can never leak a credential to the host that declared it.
     *
     * @param array{status:int, body:string, headers?:array<string,string|list<string>>} $response
     *
     * @return void
     */
    private function rememberRateWindow(array $response): void
    {
        if ($response['status'] !== 429) {
            return;
        }

        $retryAfter = self::headerValue($response['headers'] ?? [], 'Retry-After');
        if ($retryAfter === null) {
            return;
        }

        $now = time();

        if (ctype_digit($retryAfter)) {
            // (int) saturates an oversized digit run at PHP_INT_MAX; never add
            // that to $now (int overflow promotes to float) — anything past
            // the cap is simply "beyond the clamp".
            $delta = (int) $retryAfter;
            $until = $delta > self::MAX_LATCH_WINDOW_SEC ? PHP_INT_MAX : $now + $delta;
        } else {
            // An HTTP-date WITHOUT an explicit zone is a UTC value (finding
            // 006): bare strtotime() anchored it to the host timezone and
            // skewed the latch by the host offset.
            $until = self::parseUtcTimestamp($retryAfter);
        }

        if ($until === null || $until <= $now) {
            return;
        }

        $until = $this->clampLatchHorizon($until, $now, 'rate-limit', $retryAfter);

        $this->latchRateWindow($until, $now);
        $this->logger->warning(
            'OpenSubtitles rate-limited (HTTP 429); requests deferred locally until ' . gmdate('c', $until),
        );
    }

    /**
     * Clamp a provider-advertised latch horizon to {@see MAX_LATCH_WINDOW_SEC}
     * from now. Beyond the clamp the advertised window is not trustworthy:
     * the latch holds only to the clamp, after which the guards clear it and
     * the next call re-dials for the API's honest answer. A clamp is logged
     * loudly, naming the advertised value (excerpted) and the effective one.
     *
     * @param int    $until      Advertised horizon (Unix timestamp, > $now).
     * @param int    $now        The caller's reference "now".
     * @param string $window     Window kind for the log line.
     * @param string $advertised Raw advertised value (excerpted before logging).
     *
     * @return int The effective horizon.
     */
    private function clampLatchHorizon(int $until, int $now, string $window, string $advertised): int
    {
        $cap = $now + self::MAX_LATCH_WINDOW_SEC;

        if ($until <= $cap) {
            return $until;
        }

        $this->logger->warning(
            'OpenSubtitles advertised a ' . $window . " window beyond the local clamp ('"
                . self::safeMessageExcerpt($advertised) . "'); refusing locally only until "
                . gmdate('c', $cap) . ', then re-dialing for an honest answer',
        );

        return $cap;
    }

    /**
     * Read the monotonic clock as nanoseconds, coerced to int: `hrtime(true)`
     * is typed int|false even in its single-value form, and every deadline
     * arithmetic in this class needs a plain int (false would silence the
     * latches and timeout loops with a TypeError deep inside them).
     */
    private static function monotonicNs(): int
    {
        $nanoseconds = hrtime(true);

        return is_int($nanoseconds)
            ? $nanoseconds
            : (int) (microtime(true) * self::NANOSECONDS_PER_SECOND);
    }

    /**
     * Nominal yield count of one full cooperative wait bound:
     * (HTTP_TIMEOUT_SEC + 1) seconds / {@see WAIT_NAP_USEC} microseconds.
     * A wait that ran its whole deadline tallies exactly this many naps
     * when nothing ever yielded the worker to the event loop
     * ({@see self::reportUnyieldedCooperativeWait()}).
     */
    private const MAX_YIELD_NAPS = 31_000;

    /**
     * Process latch for the one-shot non-yielding fault report
     * ({@see reportUnyieldedCooperativeWait()}); set before the write, so a
     * plain host's log carries one loud line, not one per stalled call.
     *
     * Tests reset it through reflection to observe the un-latched arm.
     */
    private static bool $coopFaultReported = false;

    /**
     * Test seam overriding the yield verdict of
     * {@see self::cooperativeWaitCanYield()}; null runs the real check. The
     * provider is final, so the hooked-vs-plain detection arms are pinned by
     * injecting the verdict through this seam, not by subclassing: tests
     * install a boolean-returning closure here via reflection. Deliberately
     * left untyped — the only writer is reflection, invisible to static
     * analysis — and consumed through an instanceof narrowing below.
     */
    private static mixed $cooperativeYieldProbe = null;

    /**
     * Test seam bounding the wait in {@see self::awaitLoginInFlight()}: a
     * closure returning the bound in whole seconds; null keeps the
     * production (HTTP_TIMEOUT_SEC + 1)-second cap (finding 012). The real
     * 31-second bound cannot be driven inside a unit suite — no other
     * coroutine exists to settle the login mid-nap — so the coalescing-
     * waiter pins inject an expired bound through this seam and assert the
     * documented expiry arms. Same shape as
     * {@see $cooperativeYieldProbe}: deliberately left untyped — the only
     * writer is reflection, invisible to static analysis — and consumed
     * through the instanceof narrowing at the deadline computation.
     */
    private static mixed $loginWaitBoundOverride = null;

    /**
     * Test seam bounding the cooperative wait in {@see self::httpRequest()}:
     * a closure returning the bound in whole seconds; null keeps the
     * production (HTTP_TIMEOUT_SEC + 1)-second cap. The real 31-second bound
     * cannot be driven inside a unit suite, so the timeout arm and the
     * post-abandonment latch feed (findings 013, 026) are pinned by
     * injecting an expired bound through this seam. Same shape as
     * {@see $loginWaitBoundOverride}: deliberately left untyped — the only
     * writer is reflection, invisible to static analysis — and consumed
     * through the instanceof narrowing at the deadline computation.
     */
    private static mixed $requestWaitBoundOverride = null;

    /**
     * Loud once-per-process fault report when a cooperative wait completed
     * its entire deadline without the awaited state ever settling
     * (finding 005): the smoking-gun signature of a host whose
     * {@see WAIT_NAP_USEC} naps do not yield to the event loop — no Swoole
     * coroutine context, or the extension/sleep hook absent — so the
     * vendored http-client callbacks could never be delivered while we
     * blocked.
     *
     * The wall-time evidence is measured, not inferred: the wait loops
     * tally their own naps ({@see MAX_YIELD_NAPS} nominal for a full bound)
     * and report the REAL span each loop read off the monotonic clock
     * ({@see monotonicNs()}) at its own start and end.
     *
     * This method never throws and never changes control flow: it renders
     * the stall visible exactly where it happened, once. The capability
     * verdict ({@see cooperativeWaitCanYield()}) is the same evidence the
     * README "Host runtime requirement" section declares; the estate
     * sibling phlix-plugin-anilist fails its waits fast on that verdict,
     * while this plugin's ratified posture is to keep the vendor-timeout
     * delivery contract intact and fail LOUD — on a healthy host the
     * report is unreachable, because a hooked runtime's own request timeout
     * fires the error callback before the local deadline and the wait ends
     * settled.
     *
     * @param int   $naps           Naps this wait loop actually took
     * @param float $elapsedSeconds Real seconds this wait loop measured
     *
     * @return void
     */
    private static function reportUnyieldedCooperativeWait(int $naps, float $elapsedSeconds): void
    {
        if (self::$coopFaultReported === true) {
            return;
        }
        self::$coopFaultReported = true;

        error_log(sprintf(
            'opensubtitles: cooperative wait ran its FULL deadline — %s naps (%s nominal bound), '
            . '%.1f s measured — and the awaited response never settled — usleep() did not yield to the '
            . 'event loop on this host, so the workerman/http-client callbacks cannot be delivered. '
            . 'This is the non-hooked runtime the README declares unsupported: run the plugin only on a '
            . 'Phlix server booted with ext-swoole, the sleep hook enabled, and provider calls '
            . 'dispatched inside a coroutine (verdict: %s; finding phlix-opensubtitles-005).',
            (string) $naps,
            (string) self::MAX_YIELD_NAPS,
            $elapsedSeconds,
            self::cooperativeWaitCanYield()
                ? 'yield-capability present but the loop still starved'
                : 'no yield capability',
        ));
    }

    /**
     * Whether the current runtime can yield a {@see WAIT_NAP_USEC} nap to the
     * event loop at all: a coroutine is running on an active Swoole-family
     * scheduler.
     *
     * Every check is against a loaded-runtime fact — never a bare class
     * symbol — because ext-swoole is deliberately not a composer
     * requirement (the host owns the runtime choice; a platform require
     * would move the security-audit corpus floor):
     *
     * - the phpunit CLI and any plain-fpm runtime: no coroutine id
     *   (null/false from the namespaced function), so false;
     * - a Workerman host running the Swoole event driver
     *   ({@see self::WORKERMAN_SWOOLE_EVENT_CLASS}, the same class-name
     *   inspection the sibling phlix-plugin-anilist gates on): true when a
     *   coroutine id is live, whatever the extension reports;
     * - a live coroutine id outside a Workerman driver still proves an
     *   active Swoole-family scheduler; with no coroutine id at all,
     *   nothing can yield our naps and the verdict is false.
     *
     * The verdict cannot be derived from a single nap's wall time — a
     * hooked and an unhooked 1 ms nap each take about 1 ms — which is why
     * the fault report fires on the observable signature (a whole
     * starved deadline) and this method only names the cause in it.
     */
    private static function cooperativeWaitCanYield(): bool
    {
        $probe = self::$cooperativeYieldProbe;
        if ($probe instanceof \Closure) {
            return $probe() === true;
        }

        $coroutineId = null;
        if (class_exists('Swoole\\Coroutine')) {
            $uid = \call_user_func('Swoole\\Coroutine::getUid');
            $coroutineId = is_int($uid) ? $uid : null;
        }
        $inCoroutine = $coroutineId !== null && $coroutineId > 0;

        if (class_exists('Workerman\\Worker')) {
            /** @var array<string, mixed> $workerVars */
            $workerVars = (array) get_class_vars('Workerman\\Worker');
            $eventLoopClass = $workerVars['eventLoopClass'] ?? null;
            if (is_string($eventLoopClass) && $eventLoopClass === self::WORKERMAN_SWOOLE_EVENT_CLASS) {
                return $inCoroutine;
            }
        }

        if ($inCoroutine) {
            return true;
        }

        // No live coroutine id and no Workerman/Swoole event-driver fact:
        // on this runtime the naps below cannot be handed to any event
        // loop, so a wait that starves is a stall, not scheduler jitter.
        return false;
    }

    /**
     * Parse a provider-supplied timestamp as a UTC-anchored epoch.
     *
     * Mirrors the phlix-shared `QuotaExceeded::normaliseResetTime()` law: the
     * shape gate runs BEFORE the parser, so relative tokens the bare
     * constructor happily admits (`+1 day`, `next monday`) are rejected to
     * null instead of silently latching a window around the host clock. Only
     * two families are admitted — full-ISO dates with optional time and
     * optional zone (`2026-11-22`, `2026-11-22T12:00:00Z`,
     * `2026-11-22 17:00:00+05:00`) and RFC-1123/HTTP-dates (`Wed, 21 Oct 2015
     * 07:28:00 GMT`, the Retry-After wire form, which must keep latching).
     * Surrounding whitespace is trimmed; naive (zone-less) values anchor to
     * UTC, never to the host default timezone, while a value carrying its own
     * zone (`Z`, `+05:30`, `GMT`) keeps its embedded zone. Anything else —
     * rejected shape, thrown exception, or a parsed-with-warning string —
     * yields null: no window latches, rather than a stray epoch.
     * (finding 006, S-opensub-05 M1)
     */
    private static function parseUtcTimestamp(string $value): ?int
    {
        $value = trim($value);

        $isoShape = '/^\d{4}-\d{2}-\d{2}'
            . '(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/i';
        $httpDateShape = '/^[A-Za-z]{3}, \d{2} [A-Za-z]{3} \d{4} \d{2}:\d{2}:\d{2} (?:GMT|UTC|[+-]\d{4})$/';

        if (!preg_match($isoShape, $value) && !preg_match($httpDateShape, $value)) {
            return null;
        }

        try {
            $parsed = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }

        // PHP >= 8.2 returns false when the parse was completely clean; a
        // non-false result means warnings/errors accompanied the value.
        $errors = DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }

        return $parsed->getTimestamp();
    }

    /**
     * Arm the rate-limit hold: wall horizon (labels logs/refusals) and the
     * matching monotonic deadline (what the guards count) are written
     * together, so a wall-clock step between latching and guarding can
     * neither open the window early nor keep it shut past its horizon.
     * $until-$now is bounded by {@see clampLatchHorizon()} before this runs,
     * so the nanosecond scaling cannot overflow.
     */
    private function latchRateWindow(int $until, int $now): void
    {
        $this->rateLimitedUntil = $until;
        $this->rateDeadlineNs = self::monotonicNs() + ($until - $now) * self::NANOSECONDS_PER_SECOND;
    }

    /**
     * Arm the quota hold; same lockstep contract as
     * {@see latchRateWindow()}.
     */
    private function latchQuotaWindow(int $until, int $now): void
    {
        $this->quotaBlockedUntil = $until;
        $this->quotaDeadlineNs = self::monotonicNs() + ($until - $now) * self::NANOSECONDS_PER_SECOND;
    }

    /**
     * Disarm the rate-limit hold (both representations).
     *
     * @return void
     */
    private function clearRateWindow(): void
    {
        $this->rateLimitedUntil = null;
        $this->rateDeadlineNs = null;
    }

    /**
     * Disarm the quota hold (both representations).
     *
     * @return void
     */
    private function clearQuotaWindow(): void
    {
        $this->quotaBlockedUntil = null;
        $this->quotaDeadlineNs = null;
    }

    /**
     * Remember an exhausted download window (`remaining: 0` with a concrete
     * future `reset_time_utc`) so the caller's file loop cannot storm the
     * quota-consuming step-1 POST inside a window the API already declared
     * dead. A missing, unparseable, or past reset advertises no trustworthy
     * window: nothing latches, the next call re-dials and takes its honest
     * answer from the API. A reset beyond {@see MAX_LATCH_WINDOW_SEC} is
     * clamped to it ({@see clampLatchHorizon()}). The remembered context is
     * stored as bounded excerpts: it is replayed into every local refusal's
     * log line and exception. The message is stored period-free so the local
     * refusal can join {@see QUOTA_LOCAL_REFUSAL_SUFFIX} onto it as one
     * sentence.
     *
     * @param array<string, mixed> $data Decoded step-1 response body.
     *
     * @return void
     */
    private function rememberQuotaWindow(array $data): void
    {
        $remaining = self::intOrNull($data['remaining'] ?? null);
        if ($remaining !== 0) {
            return;
        }

        $resetUtc = $data['reset_time_utc'] ?? null;
        if (!is_string($resetUtc) || $resetUtc === '') {
            return;
        }

        $now = time();
        // `reset_time_utc` is a UTC value even when zone-less (finding 006):
        // bare strtotime() anchored it to the host timezone and skewed the
        // latch by the host offset.
        $until = self::parseUtcTimestamp($resetUtc);
        if ($until === null || $until <= $now) {
            return;
        }

        $blockedUntil = $this->clampLatchHorizon($until, $now, 'download-quota', $resetUtc);
        // Context BEFORE the latch (finding 030): the block is armed only
        // once every field the guard renders is assigned, so no interleaving
        // can ever observe a latched window with unset refusal context.
        $this->quotaResetTimeUtc = self::apiFieldExcerpt($resetUtc);
        $this->quotaResetTime = self::apiFieldExcerpt($data['reset_time'] ?? null);
        $this->quotaMessage = self::withoutTrailingPeriod(
            self::apiFieldExcerpt($data['message'] ?? null, self::API_MESSAGE_EXCERPT_BYTES),
        ) ?? self::QUOTA_MESSAGE_FALLBACK;
        $this->latchQuotaWindow($blockedUntil, $now);

        $this->logger->warning(
            'OpenSubtitles download quota exhausted until ' . gmdate('c', $blockedUntil)
                . " (API reset_time_utc '" . (string) $this->quotaResetTimeUtc
                . "'); further downloads refused locally until then",
        );
    }

    /**
     * Fail-fast guard for searches: refuse locally (zero network) inside a
     * remembered 429 window; a passed window clears itself.
     *
     * How the host consumes this throw (finding opensubtitles-055): the
     * phlix-server orchestrator `SubtitleFetchService::search()` skips a
     * source only on RECORDED QUOTA EXHAUSTION, never on a rate window — so
     * the exception lands on its generic `Throwable` arm, is logged as a
     * per-item warning ("subtitle search failed for source — skipping") and
     * the search falls through to the next provider. That is the correct
     * fail-loud, but the latch itself stays a plugin-local fact: the host
     * hears noise, not a deferral shape. A named deferral exception the host
     * could skip on is server-side work, carried as a phlix-server report
     * row (findings Outside/INTEG-2 family) — no code here.
     *
     * @throws OpenSubtitlesException While the rate window is active.
     */
    private function guardSearchNotDeferred(): void
    {
        $until = $this->rateLimitedUntil;
        $deadlineNs = $this->rateDeadlineNs;

        if ($until === null || $deadlineNs === null) {
            return;
        }

        if (self::monotonicNs() < $deadlineNs) {
            throw new OpenSubtitlesException(
                'Search deferred: OpenSubtitles rate-limited window active until '
                    . gmdate('c', $until),
            );
        }

        $this->clearRateWindow();
    }

    /**
     * Fail-fast guard for downloads: refuse locally (zero network) inside a
     * remembered 429 window, and surface the API's own quota context as the
     * familiar {@see OpenSubtitlesQuotaExceededException} inside a remembered
     * exhausted window (download() translates it to the shared QuotaExceeded
     * exactly as it translates a network-surfaced one).
     *
     * How the host consumes each arm (finding opensubtitles-055): the quota
     * arm is the only deferral with a structured host shape — the phlix-server
     * orchestrator `SubtitleFetchService::download()` catches the shared
     * QuotaExceeded, records the provider as exhausted (so later searches
     * skip it) and reports the exhaustion. The rate arm is not: its
     * OpenSubtitlesException lands on the orchestrator's generic `Throwable`
     * arm as a per-item download failure with an error log, and searches
     * inside the window surface as per-item warnings — correct fail-loud,
     * but the rate latch stays a plugin-local fact. A named deferral
     * exception the host could key on is server-side work, carried as a
     * phlix-server report row (findings Outside/INTEG-2 family) — no code
     * here.
     *
     * @throws OpenSubtitlesException While a rate window is active.
     * @throws OpenSubtitlesQuotaExceededException While the quota window is exhausted.
     */
    private function guardDownloadNotDeferred(): void
    {
        $rateUntil = $this->rateLimitedUntil;
        $rateDeadlineNs = $this->rateDeadlineNs;

        if ($rateUntil !== null && $rateDeadlineNs !== null) {
            if (self::monotonicNs() < $rateDeadlineNs) {
                throw new OpenSubtitlesException(
                    'Download deferred: OpenSubtitles rate-limited window active until '
                        . gmdate('c', $rateUntil),
                );
            }

            $this->clearRateWindow();
        }

        $quotaUntil = $this->quotaBlockedUntil;
        $quotaDeadlineNs = $this->quotaDeadlineNs;

        if ($quotaUntil === null || $quotaDeadlineNs === null) {
            return;
        }

        if (self::monotonicNs() < $quotaDeadlineNs) {
            $this->logger->warning(
                'OpenSubtitles download refused locally: quota exhausted until '
                    . gmdate('c', $quotaUntil),
            );

            throw new OpenSubtitlesQuotaExceededException(
                ($this->quotaMessage ?? self::QUOTA_MESSAGE_FALLBACK) . self::QUOTA_LOCAL_REFUSAL_SUFFIX,
                resetTime: $this->quotaResetTime,
                resetTimeUtc: $this->quotaResetTimeUtc,
                downloadsRemaining: 0,
            );
        }

        $this->clearQuotaWindow();
    }

    /**
     * Bearer-authorization header for one session token.
     *
     * The argument is the token read off {@see $sessionToken} at the moment
     * the call is composed, so the header and the value the 401 handler later
     * judges are the same bytes — never a token installed after the dial
     * (finding phlix-opensubtitles-014). The header is omitted while the
     * token is null.
     *
     * @param ?string $token The token to send, or null for an anonymous call.
     *
     * @return array<string, string>
     */
    private function authHeaders(?string $token): array
    {
        return $token !== null
            ? ['Authorization' => 'Bearer ' . $token]
            : [];
    }

    /**
     * The explicit strict TLS verification context for one peer host.
     *
     * The vendored `workerman/http-client` v3.1.4 `ConnectionPool::create()`
     * defaults to `verify_peer => false`, `verify_peer_name => false`,
     * `allow_self_signed => true` — verification is OFF unless configured —
     * on the exact socket stack that carries the account password
     * (`POST login`) and the consumer Api-Key on every request. This estate
     * already learned that lesson the hard way on the same connection layer
     * (phlix-hub `519c0c0`), so the hardening ships as configuration and is
     * never left to library charity.
     *
     * The pool merges client-level `context` options over its own base with a
     * SHALLOW `array_merge`, replacing the whole `ssl` key — including the
     * per-address `peer_name` the pool had just derived. The context must
     * therefore carry its own identity, which is why clients are built per
     * target host ({@see httpClientFor()}) instead of sharing one.
     *
     * Crypto floor: `crypto_method` restricts negotiation to TLS 1.2/1.3 and
     * `min_proto_version` states the floor the way the stream layer has
     * enforced it since PHP 7.2 — the security posture never rests on
     * whatever protocol floor an OpenSSL or php.ini default happens to carry.
     *
     * Trust anchor: by default the context carries NO `cafile`, so the
     * wrapper falls back to the openssl.cafile / openssl.capath php.ini
     * entries and the system store. An operator behind a private CA sets
     * {@see CA_BUNDLE_ENV} to a PEM bundle — that SELECTS a trust anchor, it
     * never weakens verification, and a configured-but-unreadable bundle
     * fails loud here (at client build, before any credential leaves the
     * process) rather than silently degrading to a different trust root.
     *
     * @return array{verify_peer:bool,verify_peer_name:bool,allow_self_signed:bool,peer_name:string,server_name:string,crypto_method:int,min_proto_version:int,cafile?:string}
     *
     * @throws OpenSubtitlesException When {@see CA_BUNDLE_ENV} names a bundle that cannot be read.
     */
    private static function strictTlsContext(string $peerHost): array
    {
        $ssl = [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            // Certificate name verification target ...
            'peer_name' => $peerHost,
            // ... and the SNI identity sent in the ClientHello.
            'server_name' => $peerHost,
            // TLS 1.2 or TLS 1.3 only; never anything older.
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            'min_proto_version' => STREAM_CRYPTO_PROTO_TLSv1_2,
        ];

        $caBundle = getenv(self::CA_BUNDLE_ENV);
        if (is_string($caBundle) && $caBundle !== '') {
            if (!is_file($caBundle) || !is_readable($caBundle)) {
                // Fail loud, never degrade: falling back to the system store
                // behind an operator-named anchor would either fail confusingly
                // later or, worse, succeed against a different trust root.
                // Finding opensubtitles-032: the env value is
                // operator-supplied bytes about to be interpolated into a
                // failure surface that reaches the log — it rides
                // safeMessageExcerpt() so control bytes can never forge a
                // second line and a megabyte-long path cannot pad the
                // message past its budget.
                throw new OpenSubtitlesException(
                    self::CA_BUNDLE_ENV . ' is set to "' . self::safeMessageExcerpt($caBundle)
                    . '" but no readable file exists there — refusing to build an HTTP client'
                    . ' rather than falling back to the system trust store.',
                );
            }

            $ssl['cafile'] = $caBundle;
        }

        return $ssl;
    }

    /**
     * The target host of `$url` — the key of the per-host client map.
     *
     * The host is read through a `Workerman\Psr7\Uri` (finding
     * opensubtitles-008) — the same class {@see \Workerman\Http\Request} wraps
     * around the URL and whose `getHost()` its `connect()` dials — so the map
     * key, the strict-TLS `peer_name` and the socket target are ONE normalized
     * host rather than three parsers that could disagree. psr7 lowercases the
     * host, which completes the normalization law the trust predicates already
     * obey ({@see isApiOrigin()} and {@see isTrustedDownloadLink()}): DNS names
     * are case-insensitive, so `Api.OpenSubtitles.com` and
     * `api.opensubtitles.com` are ONE host and must be served by ONE strict-TLS
     * client. An exact-case key would turn every fresh spelling of one name
     * into a new map entry — an LRU churn that evicts live clients over a
     * spelling, and a pool identity that disagrees with the credential
     * decision taken for the same host a line earlier. The fold is
     * identity-preserving for TLS: certificate name comparison is
     * case-insensitive for DNS names and SNI hostnames are conventionally
     * lowercase, so `peer_name`/`server_name` carry the same name, folded.
     *
     * @throws OpenSubtitlesException When the URL carries no host to verify,
     *     or when psr7 cannot parse it at all — the same failure the client
     *     would hit building its request, surfaced here through the declared
     *     class. The raw URL is named only through {@see safeMessageExcerpt()}
     *     (finding 013): a response-supplied URL must never pad a failure
     *     surface to its own length or forge log lines through it.
     *
     * @since 0.7.0
     */
    private static function requestHost(string $url): string
    {
        try {
            $host = (new Uri($url))->getHost();
        } catch (Throwable) {
            throw new OpenSubtitlesException(
                'HTTP request URL carries no host to verify: '
                . self::safeMessageExcerpt($url, self::URL_EXCERPT_BYTES),
            );
        }

        if ($host === '') {
            throw new OpenSubtitlesException(
                'HTTP request URL carries no host to verify: '
                . self::safeMessageExcerpt($url, self::URL_EXCERPT_BYTES),
            );
        }

        // psr7's filterHost() already lowercases; the value is returned as the
        // client itself will dial it.
        return $host;
    }

    /**
     * The shared non-blocking HTTP client for the target host of `$url`,
     * created lazily with strict TLS verification ({@see strictTlsContext()}).
     *
     * The map key is the case-folded host ({@see requestHost()}), so every
     * spelling of one DNS name shares ONE client — the same normalization
     * both trust predicates apply, and the reason an upstream-supplied
     * link cannot churn the pool by re-capitalizing a host it already knows.
     *
     * Every call stamps the host on the logical use-clock. Admitting a NEW
     * host while {@see MAX_HTTP_CLIENT_HOSTS} are cached first evicts the
     * least-recently-used host that has no request in flight
     * ({@see evictLeastRecentlyUsedHttpClient()}). When every cached host is
     * in flight the newcomer is admitted over the cap rather than tearing a
     * live request's client away; the next admission after those requests
     * settle trims the map back to the cap.
     *
     * @throws OpenSubtitlesException When the URL carries no host to verify,
     *     or when {@see CA_BUNDLE_ENV} names a CA bundle that cannot be read.
     */
    private function httpClientFor(string $url): Client
    {
        $host = self::requestHost($url);

        if (!isset($this->httpClients[$host])) {
            while (count($this->httpClients) >= self::MAX_HTTP_CLIENT_HOSTS) {
                if (!$this->evictLeastRecentlyUsedHttpClient()) {
                    break;
                }
            }

            $this->httpClients[$host] = new Client([
                'timeout' => self::HTTP_TIMEOUT_SEC,
                'context' => ['ssl' => self::strictTlsContext($host)],
            ]);
        }

        $this->httpClientLastUse[$host] = ++$this->httpClientClock;

        return $this->httpClients[$host];
    }

    /**
     * Evict the least-recently-used cached host that has no request in
     * flight, closing its client's idle sockets ({@see closeHttpClient()}).
     *
     * "In flight" here means an unsettled cooperative WAIT, not an open
     * socket: the marker armed in {@see httpRequest()} is released when the
     * local deadline expires, so a request abandoned on timeout becomes
     * evictable even while its socket may still live on the wire until the
     * pool's own timeout timer reaps it (finding 024). That is deliberate —
     * the abandoned landing feeds the latches defensively
     * ({@see feedLatchesAfterAbandonment()}), so reclaiming a client nobody
     * is waiting on any more is never a correctness hazard.
     *
     * @return bool False when every cached host is in flight (nothing evicted).
     *
     * @since 0.7.0
     */
    private function evictLeastRecentlyUsedHttpClient(): bool
    {
        $victim = null;
        $oldest = PHP_INT_MAX;
        foreach (array_keys($this->httpClients) as $host) {
            if (($this->httpClientsInFlight[$host] ?? 0) > 0) {
                continue;
            }

            $lastUse = $this->httpClientLastUse[$host] ?? 0;
            if ($lastUse < $oldest) {
                $oldest = $lastUse;
                $victim = $host;
            }
        }

        if ($victim === null) {
            return false;
        }

        $client = $this->httpClients[$victim];
        unset($this->httpClients[$victim], $this->httpClientLastUse[$victim]);
        self::closeHttpClient($client);

        $this->logger->debug('OpenSubtitles HTTP client pool evicted its least-recently-used host', [
            'host' => $victim,
            'cap' => self::MAX_HTTP_CLIENT_HOSTS,
        ]);

        return true;
    }

    /**
     * Close an evicted client's idle keep-alive sockets now.
     *
     * The vendored `workerman/http-client` v3.1.4 `Client` exposes no close
     * API, so this reaches its pool's idle set the same way the pool's own
     * keepalive reaper does (`delete()` then `close()`; recycled idle
     * sockets carry no callbacks, so closing them fires nothing). Only idle
     * sockets are touched: an evicted host has no request in flight by
     * construction, and a socket a timed-out request abandoned is reaped by
     * the pool's own timeout timer, after which that timer deletes itself
     * and the client is garbage. Should a future vendor version reshape
     * these internals, this degrades to exactly that self-reaping, never to
     * an error — and that degradation is watched: the vendor property names
     * this walks through are pinned by a reflection sentinel in
     * {@see \Phlix\PluginOpenSubtitles\Tests\OpenSubtitlesProviderTest::test_close_http_client_reflection_sentinel_resolves_the_installed_vendor_internals()},
     * so a release that renames or reshapes them must redden on CI before
     * this can go silently inert.
     *
     * Note on the resident classpath: the sentinel runs against this repo's
     * vendor copy, but at runtime the server's own autoloader is registered
     * first and already carries `workerman/http-client`, so the class that
     * actually executes is the server's vendor copy — a version split
     * between the two locks is invisible to this repo's CI.
     *
     * @return int Number of idle sockets closed.
     *
     * @since 0.7.0
     */
    private static function closeHttpClient(Client $client): int
    {
        try {
            $pool = (new \ReflectionProperty(Client::class, '_connectionPool'))->getValue($client);
            if (!$pool instanceof ConnectionPool) {
                return 0;
            }

            $idle = (new \ReflectionProperty(ConnectionPool::class, 'idle'))->getValue($pool);
        } catch (\ReflectionException) {
            return 0;
        }

        if (!is_array($idle)) {
            return 0;
        }

        $closed = 0;
        foreach ($idle as $connections) {
            if (!is_array($connections)) {
                continue;
            }

            foreach ($connections as $connection) {
                if (!$connection instanceof AsyncTcpConnection) {
                    continue;
                }

                $pool->delete($connection);
                $connection->close();
                $closed++;
            }
        }

        return $closed;
    }

    /**
     * Extract the channels a filename search can actually use.
     *
     * Only the embedded IMDb ID is consumed downstream — the search query
     * itself is the bare pathinfo filename ({@see filenameQueryParams()}) and
     * the moviehash channel is populated from release metadata, never from a
     * filename guess. The former title/year extraction was therefore dead
     * output (and its trim charlist `'.[\\s'` was a literal set, not a regex
     * class — it stripped '.', '[', '\' and 's'); it is removed rather than
     * repaired, so the parse boundary carries only what has a consumer.
     *
     * @param string $filename The media filename to parse.
     *
     * @return array{imdb_id: ?string}
     *
     * @since 0.1.0
     */
    private function parseFilename(string $filename): array
    {
        if (preg_match('/(tt\d{7,8})/i', $filename, $matches)) {
            return ['imdb_id' => strtolower($matches[1])];
        }

        return ['imdb_id' => null];
    }

    /**
     * Filter subtitles to prefer the requested format.
     *
     * The real OpenSubtitles v1 `/subtitles` search response is JSON:API shaped:
     * `id` is a STRING, file info is under `attributes.files` (an ARRAY, each
     * with `file_id`/`file_name`/`cd_number`), and `imdb_id` is nested under
     * `attributes.feature_details.imdb_id` as a JSON NUMBER — see
     * {@see normalizeImdbId()}. There is no per-file `format` attribute; the
     * only signal is the extension in `file_name` (see {@see formatFromFilename()}).
     *
     * Each result keeps every file in a `files` sub-array plus a top-level
     * `file_id` alias for the first file. Entries with no downloadable file are
     * dropped (there would be no `file_id` to pass to {@see download()}).
     *
     * @param array<array<string, mixed>> $subtitles       Raw subtitles from API.
     * @param non-empty-string            $preferredFormat Fallback format when the
     *        file name has no extension to derive one from.
     *
     * @return list<array{
     *     id: string,
     *     language: non-empty-string,
     *     format: non-empty-string,
     *     downloads: int,
     *     filename: string,
     *     imdb_id: ?string,
     *     file_id: int,
     *     rating: ?float,
     *     hearing_impaired: bool,
     *     fps: ?float,
     *     files: list<array{file_id: int, file_name: ?string, cd_number: int}>
     * }>
     *
     * @since 0.1.0
     */
    private function filterSubtitles(array $subtitles, string $preferredFormat): array
    {
        $results = [];

        foreach ($subtitles as $subtitle) {
            /** @var array<string, mixed> */
            $attributes = is_array($subtitle['attributes'] ?? null) ? $subtitle['attributes'] : [];

            /** @var list<mixed> */
            $rawFiles = is_array($attributes['files'] ?? null) ? array_values($attributes['files']) : [];

            $files = [];
            foreach ($rawFiles as $rawFile) {
                if (!is_array($rawFile) || !is_int($rawFile['file_id'] ?? null)) {
                    continue;
                }

                // Strict-UTF-8 boundary (finding 010): a `file_name` whose bytes
                // are not well-formed UTF-8 is refused to null — the same
                // absent-name shape the non-string branch already produces — so
                // no filename reaches a label, a path suggestion or the format
                // derivation carrying bytes that cannot be rendered.
                //
                // Label budget (finding 012): a name that survives the encoding
                // gate is still capped — the vendor reports it unbounded and
                // these per-file rows travel to the host verbatim. The cut
                // keeps the extension, so the format derivation below reads the
                // same suffix a real name carries. The row itself is narrowed
                // to the three documented keys: no upstream extra key rides on.
                $validName = is_string($rawFile['file_name'] ?? null)
                    ? self::strictUtf8Field($rawFile['file_name'])
                    : null;
                $files[] = [
                    'file_id' => $rawFile['file_id'],
                    'file_name' => $validName === null
                        ? null
                        : self::capFilenameBytes($validName, self::LABEL_MAX_BYTES),
                    'cd_number' => is_int($rawFile['cd_number'] ?? null) ? $rawFile['cd_number'] : 1,
                ];
            }

            if ($files === []) {
                // No file_id to download with — this result would be a dead end.
                continue;
            }

            /** @var array<string, mixed> */
            $featureDetails = is_array($attributes['feature_details'] ?? null) ? $attributes['feature_details'] : [];

            $primaryFile = $files[0];
            // The raw *Raws take subtitleFormat as free caller text, so the
            // fallback arm is gated here too: an out-of-domain preferred
            // format resolves to the default rather than being synthesized
            // into the row's name and format label (finding 012).
            $preferred = self::formatDomain($preferredFormat) ?? self::DEFAULT_FORMAT;
            // Both inherit the `file_name` gates above: the name is either a
            // strict-UTF-8, label-budget-capped string or the synthesized
            // fallback, and the format is derived from the validated string
            // or the gated preferred format.
            $filename = $primaryFile['file_name'] ?? "subtitle.{$preferred}";
            $format = self::formatFromFilename($primaryFile['file_name']) ?? $preferred;
            $languageRaw = $attributes['language'] ?? null;
            // Gate and store the SAME trimmed value: an untrimmed ' en ' would
            // pass an emptiness check yet reach host language filters as a
            // code that never equals 'en'.
            $languageCode = is_string($languageRaw) ? trim($languageRaw) : '';
            // Bound, not truncate (finding 012): past LANGUAGE_MAX_BYTES the
            // value is payload wearing a language's key — a chopped code
            // would name a language that exists nowhere — so the row is
            // refused exactly like an empty or malformed one.
            if (
                $languageCode === ''
                || strlen($languageCode) > self::LANGUAGE_MAX_BYTES
                || self::strictUtf8Field($languageCode) === null
            ) {
                // Parse-boundary fail-fast: a result without a usable language
                // is skipped, never relabeled a default — a fabricated 'en'
                // would pass host language filters with wrong-language text,
                // and a non-UTF-8 code (finding 010) would reach them as bytes
                // no host can render. Both are refused, not repaired.
                continue;
            }

            $downloadCount = is_int($attributes['download_count'] ?? null) ? $attributes['download_count'] : 0;
            $imdbId = self::normalizeImdbId($featureDetails['imdb_id'] ?? null);
            $rating = self::floatOrNull($attributes['ratings'] ?? null);
            $hearingImpaired = self::truthy($attributes['hearing_impaired'] ?? null);
            $fps = self::floatOrNull($attributes['fps'] ?? null);

            $idRaw = $subtitle['id'] ?? null;
            $subtitleId = match (true) {
                is_string($idRaw) && $idRaw !== '' => $idRaw,
                is_int($idRaw) => (string) $idRaw,
                default => '',
            };
            // Strict-UTF-8 boundary (finding 010): a malformed id is refused to
            // '' — the value an absent id already yields — so the identifier a
            // host may log or key on is always renderable.
            $subtitleId = self::strictUtf8Field($subtitleId) ?? '';

            $results[] = [
                'id' => $subtitleId,
                'language' => $languageCode,
                'format' => $format,
                'downloads' => $downloadCount,
                'filename' => $filename,
                'imdb_id' => $imdbId,
                'file_id' => $primaryFile['file_id'],
                'rating' => $rating,
                'hearing_impaired' => $hearingImpaired,
                'fps' => $fps,
                'files' => $files,
            ];
        }

        // Total order: download count descending, then rating descending
        // (unrated last), then file_id ascending as INTEGERS — so rows the first
        // two keys cannot separate keep one deterministic sequence regardless of
        // input ordering. (PHP 8+ sorts are already stable, but an explicit
        // integer final key makes this a true total order instead of an
        // incidental one; a string cast here would tempt a future reader toward
        // a lexicographic compare.)
        usort($results, static function (array $a, array $b): int {
            $byDownloads = $b['downloads'] <=> $a['downloads'];
            if ($byDownloads !== 0) {
                return $byDownloads;
            }

            $byRating = ($b['rating'] ?? -1.0) <=> ($a['rating'] ?? -1.0);
            if ($byRating !== 0) {
                return $byRating;
            }

            return (int) $a['file_id'] <=> (int) $b['file_id'];
        });

        return $results;
    }

    /**
     * Derive a lowercase subtitle format from a file's extension.
     *
     * The extension must be in the format-label domain
     * ({@see self::formatDomain()}): the download path whitelists its
     * formats, and the search path mirrors that — an `exe` no longer sails
     * through as a format label (finding 012).
     *
     * @param string|null $filename Subtitle file name (e.g. "Movie.srt"), or null.
     *
     * @return non-empty-string|null Lowercase extension without the leading dot, or null.
     *
     * @since 0.3.1
     */
    private static function formatFromFilename(?string $filename): ?string
    {
        if ($filename === null || $filename === '') {
            return null;
        }

        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return $extension === '' ? null : self::formatDomain($extension);
    }

    /**
     * Normalize a raw `feature_details.imdb_id` value to this codebase's
     * `tt`-prefixed IMDb ID string convention.
     *
     * The real API returns `imdb_id` as a JSON NUMBER (e.g. `133093` for
     * `tt0133093`); it is re-padded to at least 7 digits and `tt`-prefixed.
     * Digit strings pass through the range-checked {@see intOrNull()} parser
     * like every other id leg (finding 047): a bare `(int)` cast saturated an
     * over-long digit run to PHP_INT_MAX and would fabricate a bogus `tt` id
     * from garbage; out-of-range digit runs normalize to null instead.
     *
     * @param mixed $rawImdbId Raw `feature_details.imdb_id` value from the API.
     *
     * @return string|null `tt`-prefixed IMDb ID (e.g. "tt1234567"), or null.
     *
     * @since 0.3.1
     */
    private static function normalizeImdbId(mixed $rawImdbId): ?string
    {
        $number = match (true) {
            is_int($rawImdbId) => $rawImdbId,
            is_string($rawImdbId) && ctype_digit($rawImdbId) => self::intOrNull($rawImdbId),
            default => null,
        };

        if ($number === null || $number <= 0) {
            return null;
        }

        return self::padImdbIdDigits((string) $number);
    }

    /**
     * The single IMDb ID padding rule — digits in, `tt` + at least 7 digits
     * out — shared by the request boundary ({@see canonicalImdbId()}) and
     * the response parser ({@see normalizeImdbId()}).
     */
    private static function padImdbIdDigits(string $digits): string
    {
        return 'tt' . str_pad($digits, 7, '0', STR_PAD_LEFT);
    }

    /**
     * Canonicalize a caller-supplied IMDb ID to the API query form: a digit
     * run with an optional `tt` prefix (either case), zero-padded to at
     * least 7 digits. Request-boundary twin of {@see normalizeImdbId()} —
     * that one soft-parses the API's own values (null on non-numeric),
     * while this one guards what the plugin sends: an id outside the
     * grammar fails loud instead of round-tripping as a silent-empty
     * search whose empty result callers would cache as truth.
     *
     * @throws OpenSubtitlesException When `$imdbId` is not digits with an
     *                                optional `tt` prefix, or a digit run
     *                                longer than {@see MAX_IMDB_ID_DIGITS}.
     *
     * @since 0.7.0
     */
    private static function canonicalImdbId(string $imdbId): string
    {
        $trimmed = trim($imdbId);

        // Finding 027: the grammar alone accepts a digit run of ANY length, so
        // a megabyte of digits would be padded verbatim into the credentialed
        // search URL. A run beyond the cap is not an id in any spelling and
        // falls through to the loud refusal below — the digits never reach the
        // wire, and they are never truncated into a fetchable prefix.
        if (
            preg_match('/^(?:tt)?([0-9]+)$/i', $trimmed, $matches) === 1
            && strlen($matches[1]) <= self::MAX_IMDB_ID_DIGITS
        ) {
            return self::padImdbIdDigits($matches[1]);
        }

        throw new OpenSubtitlesException(
            "Invalid IMDb ID '" . self::safeMessageExcerpt($imdbId) . "': expected digits with an optional "
            . "'tt' prefix (e.g. '133093' or 'tt0133093')",
        );
    }

    /**
     * Bound and flatten caller- or provider-supplied text before interpolating
     * it into a log line or exception message. The provider's failures are
     * logged verbatim and hosts render them further, so a crafted value (a
     * caller's IMDb ID, an API `message` / `reset_time_utc`) must not forge
     * extra log lines through embedded newlines (or any control/whitespace
     * run) and must not pad the message to unbounded length.
     *
     * @param string $value     Raw caller- or provider-supplied text.
     * @param int    $maxLength Byte budget for the excerpt.
     *
     * @return string Single-line bounded excerpt (`'...'`-marked when
     *         truncated; an all-whitespace input legitimately yields '').
     *         The scan-bounded path is byte-identical to the unbounded one
     *         for every input: bounding changes how much of the value is
     *         read, never what is surfaced.
     *
     * @since 0.7.0
     */
    private static function safeMessageExcerpt(string $value, int $maxLength = 64): string
    {
        // Finding 039: scan bounding. The collapse pass below is a pass over
        // the value it is handed, but the excerpt keeps only the head — a
        // MiB-scale `message` (capped only by MAX_RESPONSE_BYTES) must not pay
        // a full UTF-8 regex pass to have all but its first $maxLength bytes
        // thrown away. The window is therefore taken with mb_strcut, NOT with
        // substr: a cut on a raw byte offset splits the multi-byte sequence it
        // lands inside, and the dangling continuation bytes survive
        // collapse+trim to be returned whole by the short arm below — an
        // invalid-UTF-8 excerpt crossing the log/throw boundary, where a host
        // that JSON-encodes the record gets `false` (the estate UTF-8 law of
        // S-oss-010, and the promise the cut at the end of this method makes).
        // mb_strcut reads no byte past the window and never splits a sequence,
        // so the window is a character-aligned prefix of the value.
        $windowBytes = $maxLength + self::EXCERPT_SCAN_MARGIN;
        $scan = strlen($value) > $windowBytes
            ? (string) mb_strcut($value, 0, $windowBytes, 'UTF-8')
            : $value;

        $collapsed = self::collapseToSingleLine($scan);

        // The collapsed window is a prefix of the collapsed whole, so once the
        // window passes the budget nothing past it can change the first
        // $maxLength bytes: one bounded pass, and the arm below marks the
        // excerpt as truncated because the value really was cut. Below the
        // budget the prefix property decides nothing — a whitespace-stuffed
        // head collapses under the window and says nothing about whether the
        // message lives past it, and taking that window as the whole value
        // loses the truncation marker and can report a message that exists as
        // absent. The bounded answer is therefore dropped and the value is
        // scanned as before bounding: the unbounded pass is paid for only by
        // the values that need their tail.
        if ($scan !== $value && strlen($collapsed) <= $maxLength) {
            $collapsed = self::collapseToSingleLine($value);
        }

        if (strlen($collapsed) <= $maxLength) {
            return $collapsed;
        }

        // mb_strcut keeps the byte budget but never splits a UTF-8 sequence,
        // so a cut through provider-supplied multibyte text stays valid.
        return rtrim(mb_strcut($collapsed, 0, $maxLength, 'UTF-8')) . '...';
    }

    /**
     * Flatten every whitespace and control run of a raw value to a single
     * space and trim the ends — the shape {@see safeMessageExcerpt()} budgets
     * and the shape every log line on this path must take.
     *
     * The class is byte-oriented (no `/u` modifier) and matches only
     * \x00-\x1F, space and \x7F, all below the UTF-8 lead and continuation
     * range, so collapsing can never split or rewrite a multi-byte sequence.
     */
    private static function collapseToSingleLine(string $value): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/', ' ', $value));
    }

    /**
     * Compute the OpenSubtitles `moviehash` for a media file.
     *
     * This is the standard OpenSubtitles hash (a.k.a. OSDb hash): a 64-bit
     * value formed by summing, modulo 2^64, the file size with every 8-byte
     * little-endian word of the first 64 KiB and the last 64 KiB of the file.
     * It is rendered as a 16-character, zero-padded, lowercase hex string.
     *
     * It is NOT a cryptographic digest — it deliberately ignores the middle of
     * the file so that two identical media files hash identically without
     * reading gigabytes. Reference & test vectors: the OpenSubtitles trac
     * wiki page (since taken offline) as pinned on the Internet Archive at
     * https://web.archive.org/web/20241209/https://trac.opensubtitles.org/projects/opensubtitles/wiki/HashSourceCodes
     * (e.g. breakdance.avi, size 12909756 → `8e245d9679d31e12`).
     *
     * 64-bit unsigned arithmetic is done with split 32-bit halves so it is exact
     * on any platform and never promotes to float on overflow.
     *
     * A caller that also needs the byte size MUST take the pair from
     * {@see self::computeMovieHashAndSize()} instead of stat-ing the path a
     * second time: two stat views of one path disagree the moment anything
     * appends, and a (hash-of-N1, size-of-N2) pair can never match upstream
     * (finding phlix-opensubtitles-016).
     *
     * @param string $filePath Absolute path to the media file.
     *
     * @return string 16-char lowercase hex `moviehash`, or '' when the file is
     *         missing, unreadable, or smaller than one 64 KiB chunk.
     *
     * @since 0.4.0
     */
    public static function computeMovieHash(string $filePath): string
    {
        return self::computeMovieHashAndSize($filePath)['hash'];
    }

    /**
     * Compute the OpenSubtitles `moviehash` for a media file together with the
     * byte size that hash was computed from — the one-`fstat()` view the hash
     * search consumes (finding phlix-opensubtitles-016).
     *
     * The algorithm itself is documented at {@see self::computeMovieHash()}.
     *
     * Single-stat law: the file's size and timestamps come from `fstat()` on
     * the same handle that is read, so the validation stamp, the size seed, the
     * seek offset and the size handed back to the caller cannot disagree
     * through a check-then-read race, and `fopen()` failing (missing,
     * unreadable, permission revoked since a previous call) is the readability
     * law — no separate `is_file()`/`is_readable()`/`filesize()` stat trio to
     * collapse. Successful results are memoized per path, keyed against that
     * fstat stamp: a repeat call for an unchanged file costs an open/stat/close
     * with no data read, and the memoized hash travels back with the very size
     * it was validated against. Replacements and appends change at least one
     * stamp element and recompute both halves; the accepted residual is an
     * in-place content rewrite that lands in the same clock second on the
     * same size and preserves timestamps (second-granularity stat), which the
     * memo cannot see — the same window every stat-keyed file cache has.
     *
     * Hosted on Swoole the file layer stays unhooked (SWOOLE_HOOK_FILE off,
     * see the phlix-server deployment), so the first read of a slow-mount
     * (NFS/FUSE) file still blocks the worker's event loop. The memoization
     * above bounds repeat exposure per path; the risk is documented-accepted.
     *
     * @param string $filePath Absolute path to the media file.
     *
     * @return array{hash: string, size: int|false} the `moviehash` ('' when the
     *         file is missing, unreadable, or smaller than one 64 KiB chunk)
     *         paired with the byte size that SAME `fstat()` reported — false
     *         only when there was no regular file to stat at all.
     *
     * @since 0.7.0
     */
    private static function computeMovieHashAndSize(string $filePath): array
    {
        // Suppress fopen's warning: a missing or unreadable path is a normal
        // '' outcome here, and the readability check lives in this call.
        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            return ['hash' => '', 'size' => false];
        }

        $stat = fstat($handle);
        // The stat structure is fixed-shape: mode/size/mtime/ctime are always
        // present ints when fstat succeeds; only the regular-file test can
        // reject (directories, fifos, devices, or a failed stat).
        if ($stat === false || (($stat['mode'] & 0170000) !== 0100000)) {
            fclose($handle);

            return ['hash' => '', 'size' => false];
        }

        $size = $stat['size'];
        $mtime = $stat['mtime'];
        // 'ctime' is the inode CHANGE time on POSIX (metadata writes count);
        // it is the stamp that notices a same-name replacement even when the
        // mover preserved the payload's mtime.
        $changeTime = $stat['ctime'];

        $memoHit = self::$movieHashMemo[$filePath] ?? null;
        if (
            $memoHit !== null
            && $memoHit['size'] === $size
            && $memoHit['mtime'] === $mtime
            && $memoHit['change_time'] === $changeTime
        ) {
            fclose($handle);

            // The stamp matched, so the memoized hash was computed from this
            // exact size: both halves of the pair are one file's two views.
            return ['hash' => $memoHit['hash'], 'size' => $size];
        }

        if ($size < self::HASH_CHUNK_SIZE) {
            fclose($handle);

            return ['hash' => '', 'size' => $size];
        }

        // Seed the accumulator with the file size, split into 32-bit halves.
        $low = $size & 0xFFFFFFFF;
        $high = ($size >> 32) & 0xFFFFFFFF;

        $firstChunk = fread($handle, self::HASH_CHUNK_SIZE);
        fseek($handle, max(0, $size - self::HASH_CHUNK_SIZE), SEEK_SET);
        $lastChunk = fread($handle, self::HASH_CHUNK_SIZE);
        fclose($handle);

        if (
            $firstChunk === false || $lastChunk === false
            || strlen($firstChunk) < self::HASH_CHUNK_SIZE
            || strlen($lastChunk) < self::HASH_CHUNK_SIZE
        ) {
            return ['hash' => '', 'size' => $size];
        }

        foreach ([$firstChunk, $lastChunk] as $chunk) {
            /** @var array<int, int> $words 1-indexed unsigned 32-bit little-endian words. */
            $words = unpack('V*', $chunk);
            $count = count($words);

            for ($i = 1; $i + 1 <= $count; $i += 2) {
                $low += $words[$i];
                $high += $words[$i + 1] + ($low >> 32);
                $low &= 0xFFFFFFFF;
                $high &= 0xFFFFFFFF;
            }
        }

        $hash = sprintf('%08x%08x', $high, $low);

        if (count(self::$movieHashMemo) >= self::MOVIE_HASH_MEMO_MAX) {
            self::$movieHashMemo = [];
        }

        self::$movieHashMemo[$filePath] = [
            'size' => $size,
            'mtime' => $mtime,
            'change_time' => $changeTime,
            'hash' => $hash,
        ];

        return ['hash' => $hash, 'size' => $size];
    }

    /**
     * Map low-level `*Raw` search results into shared {@see SubtitleCandidate}
     * value objects, stamping how each was matched.
     *
     * @param list<array{
     *     id: string, language: non-empty-string, format: non-empty-string, downloads: int,
     *     filename: string, imdb_id: ?string, file_id: int, rating: ?float,
     *     hearing_impaired: bool, fps: ?float,
     *     files: list<array{file_id: int, file_name: ?string, cd_number: int}>
     * }> $raw
     * @param SubtitleCandidate::MATCH_* $matchedBy How the candidates were matched.
     *
     * @return list<SubtitleCandidate>
     *
     * @since 0.5.0
     */
    private function mapCandidates(array $raw, string $matchedBy): array
    {
        $candidates = [];

        foreach ($raw as $row) {
            if ($row['file_id'] <= 0) {
                // No usable download token — a candidate we could never fetch.
                continue;
            }

            $downloadId = (string) $row['file_id'];

            // Search metadata is API-supplied verbatim (finding 035): scrub
            // the control bytes at the parse boundary before they reach a
            // candidate label. Required fields fail closed — a language or
            // format that is nothing but unrenderable bytes carries no usable
            // identity, so the row is dropped the same way a zero file_id is.
            // The Cf directional controls scrub to nothing here too (finding
            // 010), and every string field arrives strict-UTF-8: the encoding
            // gate lives once, at the boundary in filterSubtitles(), which is
            // the only producer of these rows.
            //
            // The label domain is re-proven HERE, not assumed from upstream
            // (finding 012): an oversized language, an unshaped format or an
            // over-budget release name drops or caps the row even when a
            // future caller feeds mapCandidates() from a second source.
            $language = self::scrubRequiredField($row['language']);
            $format = self::formatDomain(self::scrubControlChars($row['format']));
            if (
                $language === null
                || $format === null
                || strlen($language) > self::LANGUAGE_MAX_BYTES
            ) {
                continue;
            }

            $candidates[] = new SubtitleCandidate(
                provider: self::SOURCE_NAME,
                language: $language,
                downloadId: $downloadId,
                releaseName: self::capFilenameBytes(
                    self::scrubControlChars($row['filename']),
                    self::LABEL_MAX_BYTES,
                ),
                format: $format,
                matchedBy: $matchedBy,
                rating: $row['rating'],
                downloadCount: $row['downloads'],
                hearingImpaired: $row['hearing_impaired'],
                fps: $row['fps'],
            );
        }

        return $candidates;
    }

    /**
     * Reduce a language list to the OpenSubtitles comma-separated `languages`
     * filter value, or null when no filter should be applied (empty list).
     *
     * Host-side codes (estate BCP-47-style, e.g. `en-US`, `pt-BR`) are mapped
     * into the OpenSubtitles language domain before they are sent: a
     * case-folded {@see LANGUAGE_ALIASES} hit wins (so `pt-BR` in any casing
     * becomes the legacy `pb`), otherwise a region subtag is stripped
     * (`en-US` queries `en`). Plain codes pass through untouched. The filter
     * the host asked for is thus honored in the provider's own vocabulary
     * instead of silently matching nothing.
     *
     * @param list<string> $languages ISO 639 / BCP-47-style codes.
     *
     * @return string|null
     *
     * @since 0.5.0
     */
    private static function languageFilter(array $languages): ?string
    {
        $clean = [];
        foreach ($languages as $language) {
            $language = trim($language);
            if ($language === '') {
                continue;
            }

            $normalized = self::LANGUAGE_ALIASES[strtolower($language)] ?? $language;
            if ($normalized === $language && preg_match('/^[a-zA-Z]{2,3}-/', $language) === 1) {
                $normalized = substr($language, 0, (int) strpos($language, '-'));
            }

            $clean[$normalized] = true;
        }

        return $clean === [] ? null : implode(',', array_keys($clean));
    }

    /**
     * Attach the `languages` query param when a non-null filter is present.
     *
     * @param array<string, string> $params      Base query params.
     * @param string|null           $languageCsv Comma-separated filter, or null.
     *
     * @return array<string, string>
     *
     * @since 0.5.0
     */
    private static function withLanguages(array $params, ?string $languageCsv): array
    {
        if ($languageCsv !== null) {
            $params['languages'] = $languageCsv;
        }

        return $params;
    }

    /**
     * Derive a safe base filename (no directory component, no control chars,
     * never a degenerate `.`/`..` token) for a downloaded subtitle, ensuring
     * it carries a file extension. Both source branches — the
     * provider-reported name and the composed release/format/language
     * fallback — pass through one scrub and the one degenerate-name guard.
     *
     * A provider-reported name that already carries an extension (as
     * `pathinfo()` reads one) is kept verbatim — it is not rewritten to
     * `$format`; an extensionless provider name gains `.$format` (or the
     * default format when `$format` is empty). The fallback branch always
     * ends in `.$format`.
     *
     * @param string      $providerName Provider-reported file name (may be empty).
     * @param string|null $releaseName  Candidate release name fallback.
     * @param string      $language     Subtitle language code.
     * @param string      $format       Subtitle format extension (no dot).
     *
     * @return non-empty-string
     *
     * @since 0.5.0
     */
    private static function safeFilename(
        string $providerName,
        ?string $releaseName,
        string $language,
        string $format,
    ): string {
        // Base name only — strip any directory components, then run the one
        // scrubber (C0, DEL and C1 controls alike, finding 049) so both the
        // provider branch and the fallback branch share identical removal law.
        $base = self::scrubControlChars(str_replace(['/', '\\'], '', basename(trim($providerName))));

        // The parent-directory token joins out of a storage path; with the
        // scrub applied first it can also be the residue of a hostile name, so
        // both degenerate tokens share one predicate with the fallback branch.
        if (self::isDegenerateFilename($base)) {
            $stem = pathinfo((string) $releaseName, PATHINFO_FILENAME);
            if ($stem === '') {
                $stem = 'subtitle' . ($language !== '' ? '.' . $language : '');
            }
            $base = $stem . '.' . ($format !== '' ? $format : self::DEFAULT_FORMAT);

            // The fallback interpolates configured format/language and
            // API-reported values — none validated upstream — so it gets the
            // same single scrub the provider branch received.
            $base = self::scrubControlChars(str_replace(['/', '\\'], '', $base));
        } elseif (pathinfo($base, PATHINFO_EXTENSION) === '') {
            // An extensionless provider name still gets a format extension;
            // the appended format is unvalidated, so it is scrubbed too.
            $base .= '.' . ($format !== '' ? $format : self::DEFAULT_FORMAT);
            $base = self::scrubControlChars(str_replace(['/', '\\'], '', $base));
        }

        // Bound the accepted name — the provider can report a file_name of
        // any size and the host persists what we suggest (finding 008).
        $base = self::capFilenameBytes($base);

        // A composition that scrubs down to a degenerate token still must not
        // escape the directory the host joins it into.
        return self::isDegenerateFilename($base) ? 'subtitle.' . self::DEFAULT_FORMAT : $base;
    }

    /**
     * Whether `$name` is a non-name: empty, the current-directory token, or
     * the parent-directory token.
     *
     * @phpstan-assert-if-false non-empty-string $name
     *
     * @since 0.7.0
     */
    private static function isDegenerateFilename(string $name): bool
    {
        return $name === '' || $name === '.' || $name === '..';
    }

    /**
     * Strip the un-renderable code points from a provider-supplied label: the
     * C0 controls (including NUL), DEL, the C1 controls (the family a naive
     * 0x00-0x1F class silently lets through — a stray 0x85 NEL and DEL both
     * survive such a scrub, finding 049), and the Cf directional formatting
     * controls plus U+FEFF (finding 010: U+202A-U+202E, U+2066-U+2069, U+FEFF —
     * the Trojan Source family, which is well-formed UTF-8 and so survives
     * every encoding gate while reordering or hiding what follows it in any
     * host that renders the label). See {@see self::INVISIBLE_TEXT_PATTERN}.
     *
     * A payload that is valid UTF-8 is scrubbed in CODE-POINT space (the /u
     * modifier), so a legitimate multi-byte letter (U+0105 'ą', whose bytes
     * would collide with a raw 0x85 byte-scan) is preserved and only the true
     * control code points are removed. A payload that is not valid
     * UTF-8 falls back to a byte-wise scan — the raw 0x80-0x9F bytes are the
     * very garbage the finding names, and there is no character claim to
     * honor in foreign-encoded input. The directional Cf class is code-point
     * space only: in a non-UTF-8 payload the bytes that make up such a
     * sequence (0xE2, 0x80, 0xAE...) are legitimate characters of whatever
     * foreign encoding, so the byte fallback scrubs controls alone.
     *
     * @param string $value Raw provider/config string (any encoding).
     *
     * @return string The same string with every control code point removed.
     */
    private static function scrubControlChars(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (mb_check_encoding($value, 'UTF-8')) {
            return (string) preg_replace(self::INVISIBLE_TEXT_PATTERN, '', $value);
        }

        return (string) preg_replace('#[\x00-\x1F\x7F\x80-\x9F]+#', '', $value);
    }

    /**
     * Scrub a required (non-empty) provider label field, failing closed to
     * null when nothing renderable survives the control sweep so the caller
     * can drop the whole row rather than emit a blank language/format.
     *
     * @param string $value Raw field, declared non-empty upstream but only by
     *        construction — a value that is all control bytes scrubs empty.
     *
     * @return non-empty-string|null A renderable non-empty string, or null.
     */
    private static function scrubRequiredField(string $value): ?string
    {
        $scrubbed = self::scrubControlChars($value);

        return $scrubbed !== '' ? $scrubbed : null;
    }

    /**
     * Enforce strict UTF-8 on one parsed string field, failing closed to null
     * when the bytes are not well-formed UTF-8 (finding 010).
     *
     * The law: every string this plugin takes from a provider response and
     * hands onward — a candidate `id`, `language`, `filename`, a per-file
     * `file_name` — must pass `mb_check_encoding($value, 'UTF-8')` at the
     * parse boundary, so no consumer downstream has to re-derive that
     * guarantee from the transport layer.
     *
     * REJECT, not transcode (the choice the acceptance leaves open, settled
     * here): `mb_convert_encoding()` would rewrite the offending bytes into
     * U+FFFD replacement characters and hand the host a label that presents as
     * clean while naming nothing real — a silently wrong subtitle language or
     * a filename whose visible text no longer matches what the vendor
     * reported. A rejected field instead falls closed the way every other
     * unusable field at this boundary already does: the row is dropped, or the
     * name is synthesized from the format. Nothing partial is persisted.
     *
     * This is deliberately a redundant check on today's path — `json_decode()`
     * already refuses a body carrying malformed UTF-8 (and a lone surrogate
     * escape), which `searchSubtitles()` surfaces as a failure rather than an
     * empty result. Redundancy is the point: the guarantee must live at the
     * field boundary we own, not in an undocumented strictness of the JSON
     * layer that a future flag (`JSON_INVALID_UTF8_IGNORE`,
     * `JSON_INVALID_UTF8_SUBSTITUTE`) or a second ingest path could quietly
     * switch off.
     *
     * @param string $value Raw parsed string field.
     *
     * @return string|null The value unchanged when it is valid UTF-8, else null.
     */
    private static function strictUtf8Field(string $value): ?string
    {
        return mb_check_encoding($value, 'UTF-8') ? $value : null;
    }

    /**
     * Bound a filename to {@see self::FILENAME_MAX_BYTES} without ever
     * splitting a UTF-8 sequence (finding 008). The extension is kept intact
     * when the budget allows it; only the stem is trimmed to make room, so a
     * kilobyte `file_name` still ends in its real extension rather than a
     * mid-word cut.
     *
     * @param string $name A filename already control-scrubbed (never empty of
     *        substance — the caller's degenerate guard runs after this).
     * @param int    $budget Byte ceiling; defaults to the filename budget and
     *        takes the wider label budget on the search side (finding
     *        opensubtitles-012).
     *
     * @return string The name, capped at $budget on a char boundary.
     */
    private static function capFilenameBytes(string $name, int $budget = self::FILENAME_MAX_BYTES): string
    {
        if (strlen($name) <= $budget) {
            return $name;
        }

        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $suffix = $extension === '' ? '' : '.' . $extension;

        // The extension itself already blows the budget: a bare cut wins.
        if (strlen($suffix) >= $budget) {
            return (string) mb_strcut($name, 0, $budget, 'UTF-8');
        }

        $stem = (string) mb_strcut($name, 0, $budget - strlen($suffix), 'UTF-8');

        return $stem === '' ? substr($name, 0, $budget) : $stem . $suffix;
    }

    /**
     * Gate a format LABEL to the search-side domain.
     *
     * The acceptance names two clauses: the shape bound
     * {@see self::FORMAT_DOMAIN_PATTERN} and the mirror of the download
     * whitelist ({@see ALLOWED_FORMATS}). The shape alone would still admit
     * `exe` — three lowercase bytes — so the binding gate is the whitelist,
     * with the shape checked first as the documented outer bound. Anything
     * else resolves to null: dropped, or fallen back by the caller
     * (finding opensubtitles-012).
     *
     * @param string $candidate Label to gate (extension or preferred format).
     *
     * @return non-empty-string|null The whitelisted format, or null.
     */
    private static function formatDomain(string $candidate): ?string
    {
        $label = strtolower(trim($candidate));

        if (preg_match(self::FORMAT_DOMAIN_PATTERN, $label) !== 1) {
            return null;
        }

        // Explicit membership walk, the way normalizeFormat() proves it.
        foreach (self::ALLOWED_FORMATS as $allowed) {
            if ($label === $allowed) {
                return $allowed;
            }
        }

        return null;
    }

    /**
     * Coerce a raw `priority` setting value to an int, or the default.
     *
     * @param mixed $value Raw setting value.
     *
     * @return int
     *
     * @since 0.5.0
     */
    private static function coercePriority(mixed $value): int
    {
        return match (true) {
            is_int($value) => $value,
            is_string($value) && $value !== '' && preg_match('/^-?\d+$/', $value) === 1 => (int) $value,
            default => self::DEFAULT_PRIORITY,
        };
    }

    /**
     * Coerce a raw API value to a float, or null when absent/non-numeric.
     *
     * @param mixed $value Raw value.
     *
     * @return float|null
     *
     * @since 0.5.0
     */
    private static function floatOrNull(mixed $value): ?float
    {
        $number = match (true) {
            is_int($value) || is_float($value) => (float) $value,
            is_string($value) && is_numeric($value) => (float) $value,
            default => null,
        };

        // Finding 028: is_numeric('1e999') is true while the cast yields INF,
        // and rating/fps ride this coercion into the DTO and into sync math —
        // an infinity there is a poison value, not a measurement. An
        // exponent-overflow spelling reads as no value, the way every other
        // unusable spelling does.
        if ($number === null || !is_finite($number)) {
            return null;
        }

        return $number;
    }

    /**
     * Coerce a raw API value to an int, or null when absent/non-integral.
     *
     * The real OpenSubtitles body carries the quota counters as JSON numbers,
     * but the shared boundary-helper law (see {@see floatOrNull()} and
     * {@see normalizeImdbId()}) is that a numeric string is a valid spelling of
     * the same value — a body reporting `"0"` remaining means the same zero as
     * `0`. Accepting only a PHP `int` would skip both the quota classification
     * and the local window latch for the numeric-string spelling.
     *
     * Integers and integral strings (optional leading sign) coerce; a float, a
     * fractional string, or anything else reads as null (no value). The
     * string must be an exact spelling (no trailing newline) of a value inside
     * the platform int range: an over-long digit run is refused rather than
     * saturated to PHP_INT_MAX/PHP_INT_MIN the way a bare `(int)` cast would.
     *
     * @param mixed $value Raw value.
     *
     * @return int|null
     *
     * @since 0.7.0
     */
    private static function intOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (!is_string($value) || preg_match('/^-?\d+$/D', $value) !== 1 || !is_numeric($value)) {
            return null;
        }

        // Numeric-string arithmetic promotes an out-of-range digit run to
        // float instead of saturating it, so is_int() is the range check.
        $number = $value + 0;

        return is_int($number) ? $number : null;
    }

    /**
     * Coerce a raw API value to a bool (accepts the API's 1/0 and "1"/"0").
     *
     * @param mixed $value Raw value.
     *
     * @return bool
     *
     * @since 0.5.0
     */
    private static function truthy(mixed $value): bool
    {
        return match (true) {
            is_bool($value) => $value,
            is_int($value) => $value === 1,
            is_string($value) => $value === '1' || strtolower($value) === 'true',
            default => false,
        };
    }

    /**
     * Ensure the provider is enabled before making API calls.
     *
     * @return void
     *
     * @throws OpenSubtitlesException When the provider is not enabled.
     *
     * @since 0.1.0
     */
    private function ensureEnabled(): void
    {
        if (!$this->enabled) {
            throw new OpenSubtitlesException('OpenSubtitles provider is not enabled');
        }

        // The manifest declares api_key required and every request without it
        // dies in a 401. Fail once, loudly, at the call boundary instead of
        // paying an uncredentialed round trip per call.
        if ($this->apiKey === '') {
            throw new OpenSubtitlesException(
                'OpenSubtitles provider is not configured: the required `api_key` setting is empty;'
                . ' refusing an uncredentialed request',
            );
        }
    }

    /**
     * Check if the provider has an active session token.
     *
     * @return bool True if logged in, false otherwise.
     *
     * @since 0.1.0
     */
    public function isLoggedIn(): bool
    {
        return $this->sessionToken !== null;
    }

    /**
     * Get the configured language.
     *
     * @return string Language code.
     *
     * @since 0.1.0
     */
    public function getLanguage(): string
    {
        return $this->language;
    }

    /**
     * Get the configured format.
     *
     * @return non-empty-string The whitelisted format (srt, ass, or vtt) — the
     *         setting is parsed at the configuration boundaries, so hostile or
     *         unknown values can never be observed here.
     *
     * @since 0.1.0
     */
    public function getFormat(): string
    {
        return $this->format;
    }

    /**
     * Redact credentials from var_dump()/print_r() output only.
     *
     * PHP consults this hook when an object is debug-printed — var_dump()
     * and print_r(), including the provider instances carried in
     * debug_backtrace()/exception arguments once something prints them
     * through one of those two. There the consumer key, username,
     * password, session token and the cached per-host HTTP clients (their
     * option arrays carry the auth headers) collapse to a placeholder;
     * non-sensitive configuration stays visible. That is the whole guard:
     * it stops a stray var_dump/print_r of the provider leaking live
     * credentials into logs.
     *
     * The envelope is stated narrowly on purpose. serialize(),
     * var_export() and an (array) cast never consult this hook and expose
     * the real private state (verified on PHP 8.3), and no magic method
     * can close the (array) cast — so credentials must never be handed to
     * those channels, and this class makes no blanket-redaction claim.
     *
     * @return array<string, mixed>
     *
     * @since 0.6.0
     */
    public function __debugInfo(): array
    {
        $visible = get_object_vars($this);
        foreach (['apiKey', 'username', 'password', 'sessionToken', 'httpClients'] as $secret) {
            $visible[$secret] = '[redacted]';
        }

        return $visible;
    }
}
