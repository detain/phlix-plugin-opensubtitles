# phlix-plugin-opensubtitles

[![tests](https://github.com/detain/phlix-plugin-opensubtitles/actions/workflows/test.yml/badge.svg)](https://github.com/detain/phlix-plugin-opensubtitles/actions/workflows/test.yml)

> OpenSubtitles **subtitle-provider** plugin for [Phlix](https://github.com/detain/phlix-server)
> — search and download subtitles for movies and TV shows via the OpenSubtitles REST API.

## What it does

This plugin integrates [OpenSubtitles](https://www.opensubtitles.com/) into the Phlix subtitle pipeline. It allows searching for subtitles by:

- **IMDb ID** — find subtitles for a specific movie/TV show
- **Filename** — search subtitles by a media filename (its name stem is the search keyword; an embedded `tt…` IMDb id is used as an IMDb ID lookup)
- **File hash** — match subtitles using the OpenSubtitles `moviehash` algorithm

## Install

The plugin is unsigned by design. Install via the Phlix admin UI:

1. Log in to your Phlix server as an admin user (`users.is_admin = 1`).
2. Browse to `/admin/plugins`.
3. Paste this URL into the **Install from URL** form and submit:

   ```
   https://raw.githubusercontent.com/detain/phlix-plugin-opensubtitles/master/plugin.json
   ```

4. Configure your OpenSubtitles API key in the plugin settings.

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
provider call stalls its full ~31-second deadline and then times out** —
the plugin cannot degrade gracefully on a non-hooked runtime. The plugin
detects the stall instead of hiding it: when a wait loop runs its entire
deadline without the awaited response settling, it writes one loud
`error_log` fault report per process naming the finding
(`phlix-opensubtitles-005`) and the runtime verdict. A healthy host never
sees the line: there the client's own request timeout fires the error
callback well before the local deadline, so every wait ends settled.

`composer.json` deliberately does **not** declare `ext-swoole`: the host
owns the runtime choice, and a platform requirement would move the
estate's security-audit corpus floor. The requirement is declared here and
enforced by the detection/report above; installing this plugin on a
non-hooked PHP runtime is unsupported by design.

## Configuration

Configure these in the Phlix admin **Plugins → Configure** dialog.

| Setting      | Required | Secret | Default | Description                                      |
|--------------|----------|--------|---------|--------------------------------------------------|
| `api_key`    | **Yes**  | yes    | —       | API key for your OpenSubtitles.com consumer (API application). |
| `username`   | No       | —      | —       | OpenSubtitles.com username. Raises download limits (VIP limits for VIP accounts). |
| `password`   | No       | yes    | —       | OpenSubtitles.com password. Only used with the username. |
| `language`   | No       | —      | `en`    | Default language for the low-level `*Raw` searches when the caller omits one — sent verbatim, so provider-domain codes are expected (`en`, `pb`). The contract searches filter by the host-passed per-request language list (which normalizes estate BCP-47 codes: `pt-BR` maps to the provider's legacy `pb`, other region subtags are stripped, e.g. `en-US` → `en`) and ignore this setting. |
| `format`     | No       | —      | `srt`   | Requested download format: `srt`, `ass`, or `vtt` (anything else falls back to `srt`). Sent to the API as `sub_format` on each metered download, where the provider applies any conversion server-side; it never filters searches. |
| `priority`   | No       | —      | `10`    | Ranking weight for this subtitle source relative to others. Lower runs first (0 = highest priority); admins can override the effective order via the server subtitle-provider priority list. |

### Where to get your API key

Create a **consumer** (API application) on OpenSubtitles.com and copy its API key:
[opensubtitles.com/en/consumers](https://www.opensubtitles.com/en/consumers). Providing your
account `username`/`password` as well is optional but raises your download quota.

## How it works

The plugin implements the `Phlix\Shared\Plugin\LifecycleInterface`, `Phlix\Shared\Plugin\ConfigurableInterface`, and `Phlix\Shared\Subtitle\SubtitleSourceInterface` contracts and connects to the OpenSubtitles REST API v1:

1. **Login — lazy and conditional** — nothing authenticates at install, enable,
   or boot. On the first search/download with `username`/`password` configured,
   the plugin obtains a session token (`POST /login`) and sends it as
   `Authorization: Bearer <token>` on API-origin requests. The token is
   refreshed when it reaches its advertised expiry or the server revokes it (a
   mid-session HTTP 401 costs exactly one refresh-and-retry, never a loop); a
   confirmed credential rejection suppresses further attempts for the enable
   cycle. Without username/password the plugin runs anonymously on the
   `api_key` alone — lower download limits, full search. The REST v1 API has
   **no user-agent registration endpoint**; see “User-Agent & OpenSubtitles
   ToS” below for what actually satisfies the terms.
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
   (the consumer key and session token never leave the API origin, and
   non-HTTPS links are refused). The step-1 body carries the configured
   `format` as `sub_format` — always one of `srt`, `ass`, or `vtt` (unknown
   settings fall back to `srt`) — so the provider performs any conversion
   server-side. Because step 1 meters the quota per call, a
   file's link is requested at most once per intentional download — never loop
   `download()` speculatively, and treat the quota exception below as "stop
   for this window".

When the account's download quota is exhausted, the shared-contract entry
point `download()` throws `Phlix\Shared\Subtitle\Exception\QuotaExceeded` —
carrying the remaining allowance and the reset time — so callers can stop
retrying or fall back to another provider. `QuotaExceeded` extends
`RuntimeException`, NOT `OpenSubtitlesException`; catching the plugin's own
exception base around `download()` would miss it. The low-level `downloadRaw()`
signals the same condition as `OpenSubtitlesQuotaExceededException` (a subclass
of `OpenSubtitlesException`) — the type `download()` translates from. Once the
API reports an exhausted window (`remaining: 0` with a future
`reset_time_utc`), further downloads are refused locally with the same
boundary types until that reset — the plugin never re-dials a window the
vendor declared dead.

## User-Agent & OpenSubtitles ToS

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
contact-less agents get the consumer key rate-limited or banned, and a ban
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
    vendor/bin/phpstan analyse src --level=9     # or: composer phpstan
    vendor/bin/phpcs src --standard=PSR12        # or: composer phpcs

There is deliberately no `composer test` script; run `vendor/bin/phpunit`
directly. PSR-12 is gated on `src/` only: `tests/` follows the repo's
snake_case test-method convention, which the raw PSR-12 sniff reports on
(a pre-existing backlog) — keep new test code consistent with its
neighbors rather than re-casing it.

## License

MIT — see [`LICENSE`](LICENSE).
