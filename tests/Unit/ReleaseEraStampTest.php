<?php

/**
 * Release-Era `@since` Tripwire Test.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\PluginOpenSubtitles\Tests;

use PHPUnit\Framework\TestCase;

/**
 * opensubtitles-003 (S-oss-003) — the docblock stamps lied about which release
 * carried which member.
 *
 * Eighteen `@since 0.6.0` stamps sat on members that first appear AFTER the
 * `v0.6.0` tag was cut (`isTrustedDownloadLink` @ `4df6110`, `canonicalImdbId`
 * @ `fc02975`, `intOrNull` @ `87b7084`, and the rest of the post-tag hardening
 * wave), and two more named `0.3.0` — a manifest version that never existed at
 * all, because `plugin.json` jumped `0.2.0` → `0.3.1` directly. The sibling
 * era test
 * {@see \Phlix\PluginOpenSubtitles\Tests\OpenSubtitlesProviderTest::test_release_identity_plugin_version_equals_manifest_equals_user_agent()}
 * pins the three places the plugin states its CURRENT version and cannot see a
 * stamp that misreports the PAST: it compares `pluginVersion()`, the manifest
 * and the wire User-Agent, none of which is a `@since` line. A stamp that
 * credits a release with code it never shipped is a documentation defect with
 * a support cost — someone reading `@since 0.6.0` will look for the behaviour
 * in a tarball that does not contain it.
 *
 * ## What this pins
 *
 *  1. Every `@since <x.y.z>` in `src/` names a version that exists in the
 *     release-era set: `git tag` ∪ the `plugin.json` version history, mirrored
 *     by the `## [x.y.z]` sections of CHANGELOG.md so the set survives a
 *     shallow CI checkout where history is not fetched.
 *  2. At most one era in that set of stamps may lie OUTSIDE the shipped set,
 *     and it must be {@see self::PENDING_CUT} — the release the S-oss-002 cut
 *     ritual will create. Post-tag work rides a declared forward era instead
 *     of borrowing a released one; a second unknown era, or an unknown era
 *     older than the manifest, reddens here.
 *  3. The detector is not vacuous: a planted `@since` naming a fake era is
 *     reported by the same code path the real scan uses, so a parser that
 *     silently stopped matching could not pass test 1.
 *
 * @internal
 */
final class ReleaseEraStampTest extends TestCase
{
    private const SRC_DIR = __DIR__ . '/../../src';

    private const MANIFEST = __DIR__ . '/../../plugin.json';

    private const CHANGELOG = __DIR__ . '/../../CHANGELOG.md';

    /** Step marker — greppable, and real code rather than a strippable comment. */
    private const STEP_ID = 'phlix-plugin-opensubtitles::S-oss-003';

    /**
     * The release the S-oss-002 cut ritual will assign to the work merged after
     * `v0.6.0`, and therefore the era the post-tag members are stamped with.
     *
     * This is the ONE stamp value allowed outside the shipped-era set. When the
     * cut lands, `0.7.0` enters the set for real (tag + manifest history +
     * CHANGELOG section) and this constant becomes redundant; if the owner cuts
     * a different version instead, the "pending cut is ahead of the manifest"
     * and "only the pending cut rides outside" pins redden and name the stamps
     * to re-file — which is the whole point of declaring it in one place.
     */
    private const PENDING_CUT = '0.7.0';

    /**
     * Versions to plant as fake eras when proving the detector bites. `0.3.0`
     * is the phantom this step actually found (the manifest skipped it); the
     * others stand in for a future bump nobody cut. Any of them that ever
     * becomes a real era is simply dropped from the probe list — the guard
     * below insists at least one stays fake, so the probe can never decay into
     * a no-op.
     */
    private const FAKE_ERAS = ['0.3.0', '0.6.1', '0.9.9'];

    public function testEverySinceStampNamesARealReleaseEra(): void
    {
        // The declared pending cut rides along here; the pin that it is the
        // ONLY stamp allowed to do so is
        // testThePendingCutIsTheOnlyStampOutsideTheShippedEraSet().
        $allowed   = array_merge(self::shippedEras(), [self::PENDING_CUT]);
        self::assertNotEmpty($allowed, 'The release-era set came back empty — the tripwire cannot pass vacuously.');

        $violations = self::unknownEraStamps($allowed);

        self::assertSame(
            [],
            $violations,
            "These `@since` stamps name a release that never existed:\n  - "
            . implode("\n  - ", $violations)
            . "\nAn era is real when it appears in `git tag`, in the plugin.json version history, "
            . 'or as a CHANGELOG `## [x.y.z]` section.',
        );
    }

    public function testThePendingCutIsTheOnlyStampOutsideTheShippedEraSet(): void
    {
        $shipped = self::shippedEras();

        $unknown = [];
        foreach (self::allStamps() as $where => $version) {
            if (!in_array($version, $shipped, true)) {
                $unknown[$version] = $where;
            }
        }

        self::assertLessThanOrEqual(
            1,
            count($unknown),
            "More than one un-shipped era is stamped in src/ — the forward stamp is reserved for "
            . self::PENDING_CUT . ' alone. Found: '
            . implode(', ', array_map(
                static fn (string $era, string $where): string => $era . ' (at ' . $where . ')',
                array_keys($unknown),
                array_values($unknown),
            )),
        );

        if ($unknown === []) {
            // The cut has landed and absorbed its own stamps: nothing to pin.
            $this->addToAssertionCount(1);

            return;
        }

        self::assertSame(
            [self::PENDING_CUT],
            array_keys($unknown),
            sprintf(
                'The only un-shipped era in src/ must be the declared pending cut %s; %s is stamped '
                . 'instead. A stamp may not reach backwards into a version that never shipped.',
                self::PENDING_CUT,
                (string) array_key_first($unknown),
            ),
        );
    }

    public function testAPlantedFakeEraStampReddensTheTripwire(): void
    {
        $shipped = self::shippedEras();

        $probes = array_values(array_filter(
            self::FAKE_ERAS,
            static fn (string $era): bool => !in_array($era, $shipped, true),
        ));

        self::assertNotEmpty(
            $probes,
            'Every planted fake era has since become a real release era — add fresh fake-era probes to '
            . self::class . '::FAKE_ERAS so this non-vacuity guard keeps testing something.',
        );

        foreach ($probes as $era) {
            $stamped = "<?php\n\n/**\n * @since " . $era . "\n */\nfinal class Probe\n{\n}\n";

            self::assertSame(
                [$era],
                array_values(self::stampsIn($stamped)),
                sprintf('The stamp parser did not see the planted `@since %s` probe.', $era),
            );
            self::assertNotEmpty(
                self::unknownEraStamps($shipped, ['probe' => $stamped]),
                sprintf('A planted `@since %s` probe was accepted as a real era.', $era),
            );
        }
    }

    public function testThePendingCutIsAheadOfTheShippedLine(): void
    {
        $shipped = self::shippedEras();

        if (in_array(self::PENDING_CUT, $shipped, true)) {
            // The cut landed: 0.7.0 is a released era now, and the ordering
            // question below is moot.
            $this->addToAssertionCount(1);

            return;
        }

        $manifestVersion = self::manifestVersion();

        self::assertGreaterThan(
            0,
            version_compare(self::PENDING_CUT, $manifestVersion),
            sprintf(
                'The pending cut %s must be newer than the shipped manifest version %s — a forward '
                . 'stamp may not name a version the plugin already passed through.',
                self::PENDING_CUT,
                $manifestVersion,
            ),
        );
    }

    public function testTheChangelogEraSectionsMatchTheGitEraSet(): void
    {
        $fromGit = self::gitEraSet();

        if ($fromGit === null) {
            $this->markTestSkipped('git history is unavailable (shallow checkout or no git); '
                . 'the CHANGELOG mirror alone is carrying the era set.');
        }

        $fromChangelog = self::changelogEras();

        self::assertSame(
            $fromChangelog,
            $fromGit,
            "The CHANGELOG's `## [x.y.z]` sections and `git tag` ∪ the plugin.json version history "
            . 'disagree about which eras shipped. This test is the reason the CHANGELOG mirror can be '
            . "trusted as the era set in a checkout without history: they must say the same thing.\n"
            . '  git:       ' . (implode(', ', $fromGit) ?: '(empty)') . "\n"
            . '  CHANGELOG: ' . (implode(', ', $fromChangelog) ?: '(empty)'),
        );
    }

    public function testTheStepMarkerIsStable(): void
    {
        self::assertSame('phlix-plugin-opensubtitles::S-oss-003', self::STEP_ID);
    }

    // -----------------------------------------------------------------------
    // Helpers.
    // -----------------------------------------------------------------------

    /**
     * The set of release eras this plugin has actually shipped.
     *
     * `git tag` ∪ the `plugin.json` version history is the law's own wording;
     * the CHANGELOG `## [x.y.z]` sections are unioned in because CI checks out
     * with the default shallow depth, where neither tags nor history are
     * present, and {@see self::testTheChangelogEraSectionsMatchTheGitEraSet()}
     * pins the mirror against the git-derived set whenever git is usable.
     *
     * @return list<string>
     */
    private static function shippedEras(): array
    {
        $eras  = self::changelogEras();
        $fromGit = self::gitEraSet();

        if ($fromGit !== null) {
            $eras = array_merge($eras, $fromGit);
        }

        $eras[] = self::manifestVersion();

        $eras = array_values(array_unique($eras));
        usort($eras, static fn (string $a, string $b): int => version_compare($a, $b));

        return $eras;
    }

    /**
     * `git tag` ∪ every version `plugin.json` ever carried, or null when the
     * history cannot be read (no git, or a shallow checkout that never fetched
     * the bump commits).
     *
     * @return list<string>|null
     */
    private static function gitEraSet(): ?array
    {
        $tagOutput = self::git(['tag']);

        if ($tagOutput === null) {
            return null;
        }

        $eras = [];

        foreach (explode("\n", $tagOutput) as $tag) {
            $tag = trim($tag);
            if (preg_match('/^v?([0-9]+\.[0-9]+\.[0-9]+)$/', $tag, $m) === 1) {
                $eras[] = $m[1];
            }
        }

        $history = self::git(['log', '--format=%H', '--', 'plugin.json']);

        if ($history === null) {
            return null;
        }

        $commits = array_filter(explode("\n", trim($history)));

        // A depth-1 checkout lists exactly the commit that last touched the
        // manifest. Anything that shallow cannot answer a question about
        // history, so the caller falls back to the CHANGELOG mirror.
        if (count($commits) < 2) {
            return null;
        }

        foreach ($commits as $commit) {
            $shown = self::git(['show', $commit . ':plugin.json']);

            if ($shown === null || preg_match('/"version"[ \t]*:[ \t]*"([0-9]+\.[0-9]+\.[0-9]+)"/', $shown, $m) !== 1) {
                continue;
            }

            $eras[] = $m[1];
        }

        $eras = array_values(array_unique($eras));
        usort($eras, static fn (string $a, string $b): int => version_compare($a, $b));

        return $eras;
    }

    /**
     * The versions CHANGELOG.md documents as shipped releases, oldest first.
     *
     * @return list<string>
     */
    private static function changelogEras(): array
    {
        $contents = file_get_contents(self::CHANGELOG);
        self::assertIsString($contents, 'CHANGELOG.md must be readable — it mirrors the release-era set.');

        $matches = [];
        preg_match_all('/^## \[([0-9]+\.[0-9]+\.[0-9]+)\]/m', $contents, $matches);

        $eras = array_values(array_unique($matches[1]));
        usort($eras, static fn (string $a, string $b): int => version_compare($a, $b));

        self::assertNotEmpty($eras, 'CHANGELOG.md declares no `## [x.y.z]` release sections — the era mirror is stale.');

        return $eras;
    }

    private static function manifestVersion(): string
    {
        $contents = file_get_contents(self::MANIFEST);
        self::assertIsString($contents, 'plugin.json must be readable.');

        /** @var array<string, mixed> $manifest */
        $manifest = json_decode($contents, true);
        $version  = $manifest['version'] ?? null;

        self::assertTrue(is_string($version) && $version !== '', 'plugin.json must carry a non-empty version string.');

        return (string) $version;
    }

    /**
     * Every `@since <x.y.z>` stamp in `src/`, keyed `file:line`.
     *
     * @return array<string, string>
     */
    private static function allStamps(): array
    {
        return self::unknownEraStamps([]);
    }

    /**
     * The stamps in $sources whose era is not in $allowed, keyed `file:line`.
     *
     * Passing an empty $allowed turns this into a plain census of every stamp;
     * omitting $sources scans `src/`.
     *
     * @param list<string>              $allowed
     * @param array<string, string>|null $sources filename => contents
     *
     * @return array<string, string> version keyed by `file:line`
     */
    private static function unknownEraStamps(array $allowed, ?array $sources = null): array
    {
        if ($sources === null) {
            $files = glob(self::SRC_DIR . '/*.php');

            self::assertIsArray($files, 'src/ must be listable.');
            self::assertNotEmpty($files, 'src/ contains no PHP files — the stamp scan would prove nothing.');

            $sources = [];
            foreach ($files as $srcFile) {
                $contents = file_get_contents($srcFile);
                self::assertIsString($contents, 'Unreadable source file: ' . $srcFile);
                $sources[basename($srcFile)] = $contents;
            }
        }

        $violations = [];

        foreach ($sources as $name => $contents) {
            foreach (self::stampsIn($contents) as $line => $version) {
                if (!in_array($version, $allowed, true)) {
                    $violations[$name . ':' . $line] = $version;
                }
            }
        }

        return $violations;
    }

    /**
     * Every `@since <x.y.z>` in $contents as `line => version`.
     *
     * A stamp may carry trailing prose (`@since 0.3.1 Added the quota-...`),
     * so the version is matched as a token rather than to end of line.
     *
     * @return array<int, string>
     */
    private static function stampsIn(string $contents): array
    {
        $stamps  = [];
        $matches = [];
        preg_match_all('/@since[ \t]+([0-9]+\.[0-9]+\.[0-9]+)(?![0-9.])/', $contents, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[1] as $hit) {
            $version = (string) $hit[0];
            $offset  = (int) $hit[1];

            $stamps[substr_count($contents, "\n", 0, $offset) + 1] = $version;
        }

        return $stamps;
    }

    /**
     * Run git in the plugin root, or null when it cannot run.
     *
     * @param list<string> $args
     */
    private static function git(array $args): ?string
    {
        $command = array_merge(['git', '-C', dirname(__DIR__, 2)], $args);

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $pipes       = [];
        $process     = proc_open($command, $descriptors, $pipes);

        if (!is_resource($process)) {
            return null;
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        if ($exit !== 0 || !is_string($stdout)) {
            return null;
        }

        return $stdout;
    }
}
