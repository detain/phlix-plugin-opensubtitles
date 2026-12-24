# phlix-plugin-opensubtitles

[![tests](https://github.com/detain/phlix-plugin-opensubtitles/actions/workflows/test.yml/badge.svg)](https://github.com/detain/phlix-plugin-opensubtitles/actions/workflows/test.yml)

> OpenSubtitles **subtitle-provider** plugin for [Phlix](https://github.com/detain/phlix-server)
> — search and download subtitles for movies and TV shows via the OpenSubtitles REST API.

## What it does

This plugin integrates [OpenSubtitles](https://www.opensubtitles.com/) into the Phlix subtitle pipeline. It allows searching for subtitles by:

- **IMDb ID** — find subtitles for a specific movie/TV show
- **Filename** — search subtitles by a media filename (its name stem is the search keyword; an embedded `tt…` IMDb ID is used as an IMDb ID lookup)
- **File hash** — match subtitles using the OpenSubtitles `moviehash` algorithm

## Install

The plugin is unsigned by design (`signature: null`); its supply-chain
trust comes from the curated catalog pin described below. Install via
the Phlix admin UI:

1. Log in to your Phlix server as an admin user (`users.is_admin = 1`).
2. Browse to `/admin/plugins`.
3. Choose an install path:

   - **Curated catalog (recommended).** The server's plugin catalog
     (`detain/phlix-plugins`) carries a verified release entry for this
     plugin with a pinned artifact `sha256`. Installing from the
     catalog on the Plugins page satisfies the host's default-deny
     supply-chain gate with no operator overrides.
   - **Install from URL.** Paste an **archive** URL into the **Install
     from URL** form (backed by `POST /api/v1/admin/plugins/install`,
     which classifies a remote source by its file extension — so the
     URL must name an archive, e.g. the GitHub archive-tag form):

     ```
     https://github.com/detain/phlix-plugin-opensubtitles/archive/refs/tags/v0.6.0.tar.gz
     ```

     GitHub answers that URL shape with the single vetted
     `codeload.github.com` redirect hop the installer follows. The hop
     landed on `detain/phlix-server`'s master branch on 2026-11-05
     (`45922861`) and, as of 2026-12-23, no release tag of that repo
     carries it — on an older released build a URL install is refused
     with a redirect error until the host is updated (in a
     `detain/phlix-server` checkout,
     `git describe --contains 45922861` names the first tag built at or
     after the cure; as of that same date it errors — no release
     contained the commit yet). This is a dated snapshot, not a
     permanent property: re-run the probe against the server repo
     rather than trusting this sentence.

4. **Enable the plugin.** Installing only persists the plugin row; it
   lands **disabled**. Flip its toggle on the Plugins page (or send
   `POST /api/v1/admin/plugins/{name}/enable`). Until it is enabled the
   provider is never wired into the subtitle registry and every call
   throws `OpenSubtitles provider is not enabled` (see Known errors).
5. Configure your OpenSubtitles **API key** in the plugin settings — the
   credential your OpenSubtitles.com consumer (API application) issues;
   on the wire it rides API-origin requests verbatim as the `Api-Key`
   HTTP header.

### Install failure modes

Two install-side refusals are properties of the host installer, not
actions to perform:

- A raw `plugin.json` URL does **not** work with this plugin, by host
  design: the installer treats a `.json` URL as a *stub manifest* that
  must carry a top-level `source` field pointing at the real archive,
  and this plugin's manifest has none — such installs fail with
  `Stub plugin.json must contain a "source" field pointing at a tarball
  or zip.`
- Default-deny supply-chain gate: a remote source that is not pinned in
  the curated catalog is refused with
  `Refusing to install unverified plugin source …: the catalog entry
  has no pinned artifact sha256 …` The operator escape is
  `PHLIX_PLUGINS_ALLOW_UNVERIFIED=1` in the server environment; it logs
  a warning and is meant as a temporary override — catalog-pinned
  installs and local `file://` sources never need it.

## Host runtime requirement

Subtitle lookups run inside the Phlix server's async request path. The
provider waits on its HTTP round-trips with short cooperative naps
(`usleep` at 1 ms intervals) that rely on the server's runtime yielding
them to the event loop — that is, on **PHP with ext-swoole, the sleep hook
enabled (`SWOOLE_HOOK_SLEEP`), and provider calls dispatched inside a
coroutine**, which is how the Phlix server boots its plugin workers (see
the server's curated Swoole hook set).

On a host without that runtime the naps never yield, the vendored
`workerman/http-client` callbacks can never be delivered, and **every
provider call stalls its full 31-second cooperative-wait bound and then
times out** — the plugin cannot degrade gracefully on a non-hooked
runtime. The plugin
detects the stall instead of hiding it: when a wait loop runs its entire
deadline without the awaited response settling, it writes one loud
`error_log` fault report per process naming the finding
(`phlix-opensubtitles-005`) and the runtime verdict. A healthy host never
sees the line: there the client's own request timeout fires the error
callback well before the local deadline, so every wait ends settled.

The clock pair is a **30 s request timeout / 31 s cooperative-wait bound
(timeout + 1 s slack)**: `HTTP_TIMEOUT_SEC` is the client's own request
timeout, and the plugin's cooperative wait arms one second longer, at
`HTTP_TIMEOUT_SEC + 1`. The 31 s figure is a **per-dial** bound, not a
per-call one. One
business call can stack several sequential arms, each bounded at
31 s: a cold authenticated download composes at
most 5 arms — one login arm (the `POST /login` dial, or a bounded wait
for an in-flight one, never both), the step-1 `POST /download`, a
token-refresh login, the 401 retry, and the step-2 link fetch — for a
worst-case end-to-end latency of roughly **155 s** (5 × 31 s); a cold
search composes at most 4 arms — the same login arm, the search `GET`,
a token-refresh login and its 401 retry — for a worst case of roughly
**124 s** (4 × 31 s). On a hooked runtime every arm
yields normally, so these are budget ceilings an orchestrator should
plan around, not stalls. On a non-hooked runtime one more wait sits
*outside* the advertised bound: the vendor resolves DNS synchronously
inside `stream_socket_client` before the plugin's cooperative wait
arms, so a hung resolver can stall the worker past the 31-second
cooperative-wait bound.

`composer.json` deliberately does **not** declare `ext-swoole`: the host
owns the runtime choice, and a platform requirement would move the
estate's security-audit corpus floor. The requirement is declared here and
enforced by the detection/report above; installing this plugin on a
non-hooked PHP runtime is unsupported by design.

## Configuration

Configure these in the Phlix admin **Plugins → Configure** dialog.

Settings are read when the plugin is enabled; the running worker keeps the
values it started with, so changes require disabling and re-enabling the
plugin (or restart) to reach the running worker.

| Setting      | Required | Secret | Default | Description                                      |
|--------------|----------|--------|---------|--------------------------------------------------|
| `api_key`    | **Yes**  | yes    | —       | API key for your OpenSubtitles.com consumer (API application). |
| `username`   | No       | —      | —       | OpenSubtitles.com username. Raises download limits (VIP limits for VIP accounts). |
| `password`   | No       | yes    | —       | OpenSubtitles.com password. Only used with the username. |
| `language`   | No       | —      | `en`    | Default language for the low-level `*Raw` searches when the caller omits one — sent verbatim, so provider-domain codes are expected (`en`, `pb`). The contract searches filter by the host-passed per-request language list (which normalizes estate BCP-47 codes: `pt-BR` maps to the provider's legacy `pb`, other region subtags are stripped, e.g. `en-US` → `en`) and ignore this setting. |
| `format`     | No       | —      | `srt`   | Requested download format: `srt`, `ass`, or `vtt` (anything else falls back to `srt`). Sent to the API as `sub_format` on each metered download, where the provider applies any conversion server-side; it never filters searches. |
| `priority`   | No       | —      | `10`    | Fallback ranking weight for subtitle sources the server's ordered `subtitles.provider_priority` list does not name — lower runs first (0 = highest priority). The list is consulted first and its shipped default already leads with `opensubtitles`; while this plugin is the only subtitle source in the estate the integer has no observable effect. The list lives in the server's `config/subtitles.php` (read live, DB-overridable; it has no curated-schema key yet, so it is not exposed in the admin UI). |

### Where to get your API key

Create a **consumer** (API application) on OpenSubtitles.com and copy its API key:
[opensubtitles.com/en/consumers](https://www.opensubtitles.com/en/consumers). Providing your
account `username`/`password` as well is optional but raises your download quota.

### Where your settings rest

`secret: true` masks `api_key` and `password` in the admin UI and the
logs — it is not at-rest encryption. The host persists plugin settings
as plaintext JSON in its `plugin_settings` table, so read access to the
server database — or its backups — recovers the stored values. Treat the
database as secret material and rotate the OpenSubtitles API key if
it is ever exposed.

## How it works

The plugin implements the `Phlix\Shared\Plugin\LifecycleInterface`, `Phlix\Shared\Plugin\ConfigurableInterface`, and `Phlix\Shared\Subtitle\SubtitleSourceInterface` contracts and connects to the OpenSubtitles REST API v1:

1. **Login — lazy and conditional** — nothing authenticates at install, enable,
   or boot. On the first search/download with `username`/`password` configured,
   the plugin obtains a session token (`POST /login`) and sends it as
   `Authorization: Bearer <token>` on API-origin requests. The token is
   refreshed when it reaches its advertised expiry or the server revokes it (a
   mid-session HTTP 401 costs exactly one refresh-and-retry, never a loop); a
   confirmed credential rejection suppresses further attempts for the enable
   cycle. Transient login failures (transport errors, HTTP 429/5xx, or a
   token-less 2xx response) instead arm a bounded cooldown ladder: the Nth
   consecutive failure skips the next
   N−1 connect attempts — at most 8 skips — and from the second strike on
   each failure also arms a monotonic wall-clock floor of
   min(2^strikes, 120) s, so a library-scan burst cannot burn the skip
   counter in seconds and re-dial a stalled auth backend. A transient
   success clears the ladder. Without username/password the plugin runs
   anonymously on the
   `api_key` alone — lower download limits, full search. The REST v1 API has
   **no user-agent registration endpoint**; see "User agent & OpenSubtitles
   ToS" below for what actually satisfies the terms.
2. **Search** — queries subtitles by IMDb ID, filename, or `moviehash`. Each
   query returns the API **first page only** — result counts reflect that page,
   and the reported `meta.total_pages` is deliberately not followed; narrow the
   query instead of paging. The contract search methods map estate BCP-47 codes
   (`en-US`, `pt-BR`) into the OpenSubtitles language domain; the low-level
   `*Raw` methods send the caller's language **verbatim**, so they expect
   provider-domain codes (`en`, `pb`) and will silently match nothing if handed
   an unmapped estate code. The configured `language` setting is consulted
   only as the `*Raw` fallback when the caller passes none — the contract
   searches filter solely by the host-passed per-request language list and
   ignore that setting. The configured `format` does **not** filter searches;
   it is the requested download output format (see step 3).
3. **Download — two steps** — `POST /download` with the file id consumes ONE
   quota unit and returns a temporary HTTPS link plus quota accounting; the
   plugin then fetches that link with a plain, **credential-free HTTPS GET**
   (the API key and session token never leave the API origin, and
   non-HTTPS links are refused). The step-1 body carries the configured
   `format` as `sub_format` — always one of `srt`, `ass`, or `vtt` (unknown
   settings fall back to `srt`) — so the provider performs any conversion
   server-side. Because step 1 meters the quota per call, a
   file's link is requested at most once per intentional download: callers
   must not loop `download()` speculatively, and the quota exception below
   means "stop for this window". The same law covers **step-2 failures**: if the fetch of
   a freshly paid link fails (transport error or non-2xx answer), the unit is
   already spent, so the plugin latches the burned file id with its paid link
   for a short grace (5 minutes) — an immediate retry of the same file
   re-GETs that link without a second step-1 POST. A second failed fetch, a
   different file id, or the grace lapsing falls back to a fresh step-1 POST,
   which bills again; retries inside a latched 429/quota window stay refused
   locally. Speculative looping therefore never silently double-bills.

When the account's download quota is exhausted, the shared-contract entry
point `download()` throws `Phlix\Shared\Subtitle\Exception\QuotaExceeded` —
carrying the remaining allowance and the reset time — so callers can stop
retrying or fall back to another provider. `QuotaExceeded` extends
`RuntimeException`, NOT `OpenSubtitlesException`; catching the plugin's own
exception base around `download()` would miss it. The low-level `downloadRaw()`
signals the same condition as `OpenSubtitlesQuotaExceededException` (a subclass
of `OpenSubtitlesException`) — the type `download()` translates from. Once the
API reports an exhausted window (`remaining: 0` with a future
`reset_time_utc`), further downloads are refused locally with those same
two exception types — `QuotaExceeded` from `download()`,
`OpenSubtitlesQuotaExceededException` from `downloadRaw()` — until that
reset; the plugin never re-dials a window the vendor declared dead.

## Runtime guards

Beyond the API semantics above, the provider enforces local safety
guards on every call:

- **Download-link trust gate.** The step-2 link returned by
  `POST /download` is fetched only when its host is `opensubtitles.com`
  or `opensubtitles.org` (exact or subdomain) over HTTPS on the default
  port (443); anything else — unparseable URLs included — is refused
  fail-closed, and that fetch never carries the `Api-Key` or session
  token.
- **Response size cap.** Download bodies are capped at 10 MiB
  (`MAX_RESPONSE_BYTES`): the transfer is aborted mid-stream once the
  cap is exceeded, and a malformed oversized envelope is caught by the
  same check.
- **Deferral latches.** An HTTP 429 (`Retry-After`, delta-seconds or
  HTTP-date) and an exhausted-quota window each latch locally for the
  advertised duration, clamped to 24 hours (`MAX_LATCH_WINDOW_SEC`);
  quota reset times are parsed as UTC. Inside a latched window searches
  and downloads fail fast without touching the network, and a passed
  window clears itself on the next call.
- **Strict TLS.** Every connection verifies the peer certificate and its
  hostname on TLS 1.2 or higher; self-signed certificates are rejected
  and the provider never degrades to an insecure transport. The optional
  `PHLIX_OPENSUBTITLES_CA_BUNDLE` environment variable selects the trust
  anchor; a missing or unreadable bundle fails loudly rather than
  silently disabling verification.
- **Direct-dial egress.** The plugin wires no `proxy` option into its
  HTTP clients and consults no `*_PROXY` environment variable, so every
  call — API origin and download-link hosts alike — dials its target
  directly. Hosts behind a mandatory egress proxy therefore stall into
  the connect timeout rather than being routed; the CA-bundle variable
  above covers TLS trust only, never routing. A
  `PHLIX_OPENSUBTITLES_PROXY` env wiring was considered and rejected:
  direct-dial is the declared, only supported posture.

## Known errors

The most common operator-visible refusals raised by this plugin, and
what they mean (the literal message each exception carries):

- ``OpenSubtitles provider is not enabled`` — the plugin is installed
  but still disabled: installing only persists the plugin row (Install
  step 4). Enable it before the subtitle pipeline can use it.
- ``OpenSubtitles provider is not configured: the required `api_key`
  setting is empty; refusing an uncredentialed request`` — raised by
  every business call while `api_key` is empty. The manifest's
  `required: true` flag is advisory metadata the host does not enforce
  at save time; the provider enforces the requirement itself at each
  call boundary, so no uncredentialed request ever reaches the vendor.
  Set a consumer API key (Configuration).
- ``HTTP response exceeded the 10 MiB cap`` — a download-link transfer
  grew past `MAX_RESPONSE_BYTES` and was aborted (Runtime guards); the
  oversized response is never buffered.
- **Download-link gate refusals** — the step-1 link is admitted only if
  it fits the 2048-byte cap, is an `https://` URL, and names an
  OpenSubtitles-domain host (Runtime guards); anything else is refused
  before any fetch:
  ``OpenSubtitles download link is too long to fetch: it exceeds the 2048-byte admission cap; refusing the fetch``,
  ``OpenSubtitles download link is not an HTTPS URL; refusing an in-the-clear fetch``,
  ``OpenSubtitles download link names a host outside the OpenSubtitles trust domain; refusing the fetch``.
- **Content-gate refusals** — a fetched subtitle body must be renderable
  text: ``Downloaded subtitle content is not valid UTF-8``,
  ``Downloaded subtitle content carries NUL/ESC control bytes``,
  ``Downloaded subtitle content carries directional formatting controls``.
- **Timeout** — ``HTTP request timed out after 30s``: the local
  cooperative wait gave up at its 31 s bound (30 s request timeout +
  1 s slack; the message names the 30 s constant). On a metered dial
  (step-1 `POST /download`)
  the message gains the suffix ``; the request may have been processed
  upstream`` — the vendor may still have registered the download and
  spent the quota unit, so treat a retry of that shape as at-least-once.
- **HTTP-status family** — a non-2xx answer surfaces shaped per call
  site: ``Search by <context> failed: HTTP <status>`` (searches),
  ``OpenSubtitles download failed: HTTP <status>`` (either download
  step), or ``HTTP request failed: <transport error excerpt>``
  (wire-level errors). `<context>` names the search key type and
  `<status>` the HTTP code, so these families vary per call.

Install-side refusals — `Stub plugin.json must contain a "source" field
pointing at a tarball or zip.` and `Refusing to install unverified
plugin source …` — come from the host installer, not this plugin; see
Install failure modes.

## User agent & OpenSubtitles ToS

Every request this plugin makes — API origin and download-link hosts alike —
carries the descriptive, contact-bearing `User-Agent` that OpenSubtitles'
terms require:

```text
Phlix-Plugin-OpenSubtitles/<plugin version> (+https://github.com/detain/phlix-plugin-opensubtitles)
```

The version comes from `plugin.json`; the contact route is the
`USER_AGENT_CONTACT_URL` constant in the provider. The REST v1 API performs
no user-agent registration handshake — the header itself IS the disclosure,
and it is the vendor's path back to the maintainer. Non-descriptive or
contact-less agents get the API key rate-limited or banned, and a ban
lands on every Phlix instance sharing the build. **Forks and derivatives MUST
replace the product name and `USER_AGENT_CONTACT_URL` with their own identity
and contact route before publishing.**

API references: [REST API docs](https://www.opensubtitles.com/en/doc/apis) ·
[consumer (API application) portal](https://www.opensubtitles.com/en/consumers).

## Development

Setup (PHP >= 8.3). `composer.lock` is committed on purpose — CI audits
exactly those pinned versions (the S246 security-audit gate reads the
tracked lock), so install from it rather than re-resolving:

    composer install

Local gates (the same commands `.github/workflows/test.yml` runs):

    vendor/bin/phpunit                           # hermetic unit suite (fake transport, no network)
    vendor/bin/phpstan analyse                   # or: composer phpstan — phpstan.neon pins level 9 over src AND tests
    vendor/bin/phpcs src --standard=PSR12        # or: composer phpcs

There is deliberately no `composer test` script; run `vendor/bin/phpunit`
directly. PSR-12 is gated on `src/` only: `tests/` follows the repo's
snake_case test-method convention, which the raw PSR-12 sniff reports on
(a pre-existing backlog) — keep new test code consistent with its
neighbors rather than re-casing it.

## License

MIT — see [`LICENSE`](LICENSE).
