# Changelog — phlix-plugin-opensubtitles

All notable changes to this plugin are documented here. The format follows
Keep a Changelog; versions follow SemVer. Catalog release entries are built
from git tags, reading `plugin.json` at the tag.

> **Reconstructed history (2026-12-23).** This file was first committed on
> 2026-12-04 (`fda8a18`) — after every version had already shipped — so the
> seven manifest eras below were reconstructed from git history rather than
> written at release time (finding phlix-opensubtitles-005). Era boundaries
> are the `plugin.json` version bumps; dates are those commits' dates and
> SHAs point at the introducing commits on `master`. Only `v0.1.0`, `v0.2.0`
> and `v0.6.0` exist as tags — `0.3.1`, `0.3.2`, `0.4.0` and `0.5.0` shipped
> untagged (finding phlix-opensubtitles-004, open) — and `0.3.0` never
> existed at all: the manifest jumped `0.2.0` → `0.3.1` directly. From here
> on a real release cut adds a new `## [x.y.z]` section atop this history.

> **Finding-ID legend.** `phlix-opensubtitles-NNN`, `phlix-plugin-opensubtitles-NNN`
> and a bare `finding NNN` are citations from earlier audit generations of this
> repo. Their numbering does not map onto the current consolidated register
> (`opensubtitles-NNN`), and the same number can name different findings even
> inside this file — read each citation against the entry its own bullet
> describes, not as a register row.
> `S-opensub-NN` cites a step of the review→code queue, not a finding.

> **Errata (2026-12-23).** The first `[Unreleased]` bullet calls the 30 s
> value a "wait-timeout"; that is imprecise. The canonical clock pair is a
> 30 s request timeout (`HTTP_TIMEOUT_SEC`, the client's own timeout) / a
> 31 s cooperative-wait bound (timeout + 1 s slack). The bullet is kept
> verbatim per the verbatim-history law; this addendum is the correction.

## [Unreleased]

- Wire-transport arms pinned on the real transport: the 30s wait-timeout and the in-stream response byte-cap are now exercised by unit tests, driven through a new `requestWaitBoundOverride` seam that bounds the cooperative wait without burning the production 31-second deadline in the suite (phlix-opensubtitles-013)
- A synchronous throw escaping the dial (the psr7 `Uri` shape on a malformed response-supplied URL) is now converted into the declared `OpenSubtitlesException` with the original preserved as `previous`; and a 429 Retry-After or quota payload that lands after the local wait abandoned the request still feeds the rate/quota latches instead of being silently dropped (phlix-opensubtitles-037, phlix-opensubtitles-026)
- Law prose corrected: the in-flight marker bounds the dial and the cooperative wait, not the socket's wire life — a wait-timeout releases the marker while the abandoned request is reaped by the pool's own timeout timer; and the response cap docs now state the worst-case mid-transfer body memory is about 2x the cap (phlix-opensubtitles-024, phlix-opensubtitles-031)
- Hardened the subtitle content gate: payloads that are technically valid UTF-8 yet carry NUL or ESC control bytes (the shape of BOM-less UTF-16 or terminal-escape smuggling) are now refused loudly instead of being written to disk as "subtitles" (S-opensub-04 / finding 004).
- Bounded and sanitized the raw-download metadata: the reported `file_name` is control-scrubbed and capped at 200 bytes on a character boundary; `message`, `reset_time` and `reset_time_utc` now share the exception path's single-line excerpt discipline, so forged log lines or unbounded strings can no longer ride the download DTO (finding 007, 008).
- Suggested filenames from `download()` are length-capped and the scrub now also removes DEL (0x7F) and C1 control bytes (0x80-0x9F), closing the gap where stray C1 bytes survived the old 0x1F-only regex (findings 008, 049).
- Search-candidate labels (language, format, release filename) are control-scrubbed at the parse boundary; a row whose language or format reduces to nothing under scrubbing is dropped fail-closed instead of minting an empty-label candidate (finding 035).
- Release-identity honesty: the 10 `@since 0.6.1` docblock stamps in `src/OpenSubtitlesProvider.php` were corrected to the released `0.6.0` line — `0.6.1` is a phantom release that exists nowhere in the manifest or tag set; an era test now pins `pluginVersion()` == `plugin.json` version == the wire `User-Agent`, so the ToS-required contact identity can never drift from the manifest again (phlix-opensubtitles-015)
- `phlix_min_server_version` stays at `1.2.0` PENDING the owner's server-release cut: the host subtitle subsystem (phlix-server 22176368) is contained in no released server tag (v1.0.0 through v1.2.3 all predate it), so the honest floor is a version that does not yet exist; it must be raised in lockstep with the first server release that carries the subsystem (phlix-opensubtitles-002)
- PHPStan is now a real gate: a committed `phpstan.neon` analyses `src` **and** `tests` at level 9 with zero errors, and both the composer `phpstan` script and the CI `Run PHPStan` step run that config instead of the narrower `analyse src --level=9` probe — no baseline files, no ignore-widening (phlix-plugin-opensubtitles-016)
- The unit suite was typed to pass it: reflection/vendor-boundary values now flow through typed parse helpers (`hashOf`/`listOfHashes`/`objectOf`/`candidatesOf`/`stringOf`/`boolOf`), data providers carry precise keyed docblocks, and the logger, HTTP-client, and idle-connection doubles became named file-level classes so `has()`/`duringRequest`/`address` are real declared members instead of erased shape intersections; the eviction proof gained explicit close-count assertions
- Cooperative-host detection: the plugin now REQUIRES a Swoole-hooked runtime (ext-swoole + `SWOOLE_HOOK_SLEEP`, provider calls inside a coroutine) and says so in a new README "Host runtime requirement" section; on a non-hooked host every wait loop's stall is no longer silent — when a cooperative wait runs its full ~31 s deadline and the awaited response never settled, one loud `error_log` fault report is rendered per process naming the yield verdict and the finding (`phlix-opensubtitles-005`). `composer.json` deliberately stays without an `ext-swoole` platform require: the host owns the runtime, and the requirement is declared in docs and enforced by the detection. No behavior change on healthy hosts; the transport seam bypasses the waits entirely, so the suite never renders the fault

## [0.6.0] — 2026-07-22 (bump `cd9df31`; tagged 2026-10-30, `v0.6.0` @ `bc31bd5`)

Reconstructed from git history. The version was set in `cd9df31` on
2026-07-22 and the tag was cut later, on 2026-10-30, at `bc31bd5` under the
owner's tag-wave authorization — so this era spans the settings-tier bump
plus everything merged up to the cut.

### Added

- Per-field `tier` classifications on every `plugin.json` setting (standard /
  advanced) so the host settings UI can group them (`cd9df31`).
- Security-review hardening wave (2026-10-29/30, reviews
  `opensubtitles__srphp` and `osst__secaudit`): response byte-cap and honest
  encoding contract on downloads (`2a7f61f`); envelope/decode failures
  surfaced instead of collapsing to empty results (`7f613c8`); explicit
  strict TLS context per host, closing the vendored pool's verify-nothing
  default (`4b87861`); ToS-required contact identity in the `User-Agent`
  (`17d7cfc`); credentials pinned to the API origin and download links
  required to be HTTPS (`ad5f458`); session-token lifecycle with expiry, a
  once-budget 401 re-auth and outcome-classified latching (`074d899`);
  remembered quota windows and `Retry-After`, refusing to storm
  declared-dead windows locally (`dd392f5`); debug-secret redaction and a
  total order for subtitle results (`bc31bd5`).
- CI: coverage upload to Codacy (`6700a14`); cross-repo checksum-update
  dispatch workflow (`579ade3`, `702893f`, `961c444`, `89ca6c8`, `231716d`);
  the S440 audit-gate guard test (`e7abe26`).
- Test-coverage push from 85% to 88% and beyond (`de332a2`, `b398408`,
  `a6aab13`, `56df297`, `64c85f3`).

### Changed

- README rewritten to match the plugin's actual lifecycle and configuration
  surface (`541a843`), plus docs-truth passes on the quota-exception
  boundary (`a3be5e2`), the login flow and the User-Agent ToS law
  (`139004f`), the Development section CI enforces (`3537edd`) and the
  first-page-only pagination law (`b5408f6`).
- Dependencies: `php_codesniffer` 4.0.4 for CVE-2026-67434 (`d62d88c`),
  require-dev now audit-gated too (`9fb61f3`), general security updates
  (`6e297f8`); CI pinned to `ubuntu-26.04` ahead of the runner rollover
  (`97f9c66`).

### Fixed

- Dead title/year/hash extraction dropped from `parseFilename` (`2d1f86b`);
  language handling completed: full configure keys, language-less rows
  skipped, BCP-47 codes mapped (`8152142`).
- `composer.lock` no longer gitignored while tracked (`e84150f`); the Tests
  PSR-4 autoload map pointed at the directory that actually holds them
  (`f123d50`); the bootstrap docblock tells the truth about the
  `LifecycleInterface` stub source (`0551859`); over-120-char lines from the
  M-04/M-07 wave wrapped (`143d7ff`); a true-500 download failure mapping
  pinned that the 429 stand-in never tested (`c18c4fa`).

## [0.5.0] — 2026-07-22 (bump `cc07855`; untagged)

Reconstructed from git history; no `v0.5.0` tag exists (finding
phlix-opensubtitles-004).

### Added

- The shared `SubtitleSourceInterface` implemented over the OpenSubtitles
  client (Wave 3 F3): the provider became a first-class host subtitle
  source, with quota-exceeded surfacing folded in
  (`cc07855`, `0.5.0` bump).

## [0.4.0] — 2026-07-21 (bump `feddb08`; untagged)

Reconstructed from git history; no `v0.4.0` tag exists (finding
phlix-opensubtitles-004).

### Added

- Boot-safe non-blocking HTTP client and real moviehash-based search: the
  provider no longer blocks the server boot path, and searches run against
  computed movie hashes (`feddb08`, `0.4.0` bump).

### Changed

- The `User-Agent` version is derived from `plugin.json` instead of a stale
  hardcoded string (`fd959b7`).

### Fixed

- `phlix-shared` requirement raised to `^0.21.0` for the shared contracts
  the new client relies on (`3241a81`).

## [0.3.2] — 2026-07-13 (bump `dcf697f`; untagged)

Reconstructed from git history; no `v0.3.2` tag exists (finding
phlix-opensubtitles-004).

### Added

- Download-quota exhaustion is surfaced clearly: a new
  `OpenSubtitlesQuotaExceededException` names the condition instead of a
  generic transport failure, with tests pinning the mapping (`dcf697f`,
  `0.3.2` bump).

## [0.3.1] — 2026-07-13 (bump `8d9b946`; untagged)

Reconstructed from git history; no `v0.3.1` tag exists (finding
phlix-opensubtitles-004). `0.3.0` never existed: the manifest jumped
`0.2.0` → `0.3.1` directly.

### Fixed

- Corrections against the real OpenSubtitles v1 API, replacing the first
  guesses made from docs: the login endpoint (was 404ing on
  `/v2/uselogin`, `0c097e7`); `download()` now performs the true 2-step
  flow — POST for the link, GET for the content (`5cc4023`);
  `filterSubtitles()` parses `attributes.files[]` and surfaces `file_id`
  (`57b0ff1`); `imdb_id` is a JSON number, not a string (`d92c37d`);
  dependency lock refreshed (`52dfe49`).

## [0.2.0] — 2026-07-10 (bump `c5d9f74`; tagged `v0.2.0` @ `c5d9f74`)

Reconstructed from git history.

### Added

- `ConfigurableInterface` support and an autowirable constructor so the
  host can enable the plugin without manual wiring (`c5d9f74`, #3).

### Fixed

- PHPStan level 9 compliance for `OpenSubtitlesProvider` (`e7e6fe4`, #1);
  PSR-12 indentation (`7276215`); license copyright corrected to Joe Huss
  (`de6b87d`, #2); `phlix-shared` constraint moved to `^0.17.0`
  (`00954b9`). Tests relocated under `tests/Unit/` (`18333be`).

## [0.1.0] — 2026-07-09 (initial commit `7559a02`; tagged `v0.1.0`)

Reconstructed from git history.

### Added

- Initial release: subtitle search and download via the OpenSubtitles API
  (P9-S6) — `OpenSubtitlesProvider` with login/search/download flows, the
  `SubtitleDownload` DTO, `OpenSubtitlesException`, `plugin.json` manifest,
  README, PHPUnit suite and CI workflow (`7559a02`).
