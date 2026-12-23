<?php

/**
 * README Local-Gates Tripwire Test.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\PluginOpenSubtitles\Tests;

use JsonException;
use PHPUnit\Framework\TestCase;

/**
 * opensubtitles-006 (S-oss-006) — the README's "Local gates" block claimed to
 * list "the same commands `.github/workflows/test.yml` runs" while its phpstan
 * line said `vendor/bin/phpstan analyse src --level=9`.
 *
 * That is not what CI runs, and it is not what `composer phpstan` runs. Both
 * invoke bare `vendor/bin/phpstan analyse`, letting `phpstan.neon` pin level 9
 * over `src` AND `tests`. A contributor following the README verbatim passed an
 * `src`-only gate while the suite's own type errors — the entire point of the
 * S-opensub-11 conviction — went unanalysed locally and only failed in CI.
 *
 * ## What this pins
 *
 *  1. The README phpstan line is the bare neon-driven invocation, and its
 *     trailing note names `phpstan.neon`, level 9 and both `src` and `tests`,
 *     so the line can never again shrink the gate below what CI enforces.
 *  2. Every gate line equals its canonical argv: the phpstan and phpcs lines
 *     must match `composer.json`'s `scripts` AND the corresponding `run:` step
 *     in `.github/workflows/test.yml`; the phpunit line must match the
 *     workflow step modulo the `--colors=always` presentation flag. Drift in
 *     any of the three files reddens this suite.
 *  3. The note is truthful: `phpstan.neon` really pins `level: 9` with both
 *     `src` and `tests` in `paths` — a README that describes a config which no
 *     longer exists is the same defect wearing a different hat.
 *
 * Parsing follows the sibling guard ({@see SecurityAuditCheckTest()}): the
 * workflow is read with comments stripped, because its prose names the very
 * commands asserted here, and a detector that matches its own documentation
 * is not a detector.
 *
 * @internal
 */
final class ReadmeGatesTest extends TestCase
{
    private const README = __DIR__ . '/../../README.md';

    private const WORKFLOW = __DIR__ . '/../../.github/workflows/test.yml';

    private const COMPOSER = __DIR__ . '/../../composer.json';

    private const PHPSTAN_CONFIG = __DIR__ . '/../../phpstan.neon';

    /** Step marker — greppable, and real code rather than a strippable comment. */
    private const STEP_ID = 'phlix-plugin-opensubtitles::S-oss-006';

    public function testTheReadmeCarriesTheThreeGateLinesItClaims(): void
    {
        $gates = $this->readmeGateLines();

        self::assertSame(
            ['phpunit', 'phpstan', 'phpcs'],
            array_keys($gates),
            'The Local gates block must declare exactly the three vendor/bin lines, in order — '
            . 'a gate removed from the README is a gate someone stops running locally.',
        );
    }

    public function testThePhpstanGateLineIsTheBareNeonDrivenInvocation(): void
    {
        $gate = $this->readmeGate('phpstan');

        self::assertSame(
            'vendor/bin/phpstan analyse',
            $gate['command'],
            'The README phpstan line must be the bare neon-driven invocation. An inline '
            . '`src --level=9` argv overrides phpstan.neon paths and silently drops tests/ '
            . 'from the local gate — the exact drift (finding opensubtitles-006) this pins shut.',
        );
    }

    public function testThePhpstanGateNoteNamesTheConfigAndItsScope(): void
    {
        $comment = $this->readmeGate('phpstan')['comment'];

        foreach (['phpstan.neon', 'level 9', 'src', 'tests'] as $needle) {
            self::assertStringContainsString(
                $needle,
                $comment,
                'The bare invocation is only safe if the reader knows where the scope lives: '
                . 'the note must name ' . $needle . '.',
            );
        }
    }

    /**
     * @throws JsonException
     */
    public function testThePhpstanGateLineMatchesComposerAndWorkflow(): void
    {
        $readme = $this->readmeGate('phpstan')['command'];

        self::assertSame($this->composerScript('phpstan'), $readme, 'composer.json scripts.phpstan drifted from README.md.');
        self::assertSame($this->workflowRun('vendor/bin/phpstan'), $readme, 'test.yml Run PHPStan drifted from README.md.');
    }

    /**
     * @throws JsonException
     */
    public function testThePhpcsGateLineMatchesComposerAndWorkflow(): void
    {
        $readme = $this->readmeGate('phpcs')['command'];

        self::assertSame($this->composerScript('phpcs'), $readme, 'composer.json scripts.phpcs drifted from README.md.');
        self::assertSame($this->workflowRun('vendor/bin/phpcs'), $readme, 'test.yml Run PHPCS drifted from README.md.');
    }

    /**
     * @throws JsonException
     */
    public function testThePhpunitGateLineMatchesTheWorkflowRun(): void
    {
        $readme = $this->readmeGate('phpunit')['command'];

        // --colors=always is presentation-only and CI-only; it is the single
        // tolerated difference, so it is named rather than fuzzy-matched away.
        self::assertSame(
            $readme . ' --colors=always',
            $this->workflowRun('vendor/bin/phpunit'),
            'test.yml Run PHPUnit must equal the README line plus only --colors=always.',
        );
    }

    public function testThePhpstanNeonHonoursWhatTheReadmeNoteClaims(): void
    {
        $neon = (string) file_get_contents(self::PHPSTAN_CONFIG);

        self::assertMatchesRegularExpression(
            '/^[ \t]*level:[ \t]*9[ \t]*$/m',
            $neon,
            'The README note claims level 9; phpstan.neon no longer pins it.',
        );
        self::assertMatchesRegularExpression(
            '/^[ \t]*paths:[ \t]*$/m',
            $neon,
            'The README note claims config-driven paths; phpstan.neon has no paths: list.',
        );
        self::assertMatchesRegularExpression(
            '/^[ \t]*-[ \t]*src[ \t]*$/m',
            $neon,
            'The README note claims src is analysed; phpstan.neon paths no longer include it.',
        );
        self::assertMatchesRegularExpression(
            '/^[ \t]*-[ \t]*tests[ \t]*$/m',
            $neon,
            'The README note claims tests are analysed; phpstan.neon paths no longer include them — '
            . 'dropping tests/ from the neon paths re-opens finding opensubtitles-006 from the other side.',
        );
    }

    public function testTheStepMarkerIsStable(): void
    {
        self::assertSame('phlix-plugin-opensubtitles::S-oss-006', self::STEP_ID);
    }

    // -----------------------------------------------------------------------
    // Helpers.
    // -----------------------------------------------------------------------

    /**
     * The README "Local gates" block as `binary => {command, comment}`.
     *
     * @return array<string, array{command: string, comment: string}>
     */
    private function readmeGateLines(): array
    {
        $lines      = explode("\n", (string) file_get_contents(self::README));
        $gates      = [];
        $seenHeader = false;

        foreach ($lines as $line) {
            if (!$seenHeader) {
                if (preg_match('/^Local gates/', $line) === 1) {
                    $seenHeader = true;
                }

                continue;
            }

            if (preg_match('/^ {4}(vendor\/bin\/.*)$/', $line, $m) === 1) {
                $hash    = strpos($m[1], '#');
                $command = rtrim($hash === false ? $m[1] : substr($m[1], 0, (int) $hash));
                $comment = $hash === false ? '' : ltrim(substr($m[1], (int) $hash + 1));

                if (preg_match('/^vendor\/bin\/([a-z]+)/', $command, $b) === 1) {
                    $gates[$b[1]] = [
                        'command' => $command,
                        'comment' => $comment,
                    ];
                }

                continue;
            }

            if ($gates !== []) {
                break;
            }
        }

        self::assertTrue($seenHeader, 'README.md must declare a "Local gates" block.');
        self::assertNotSame([], $gates, 'The Local gates block matched no vendor/bin lines — the parser is stale.');

        return $gates;
    }

    /**
     * @return array{command: string, comment: string}
     */
    private function readmeGate(string $binary): array
    {
        $gates = $this->readmeGateLines();

        self::assertArrayHasKey(
            $binary,
            $gates,
            sprintf('README.md must carry a `vendor/bin/%s` line in its Local gates block.', $binary),
        );

        return $gates[$binary];
    }

    /**
     * @throws JsonException
     */
    private function composerScript(string $name): string
    {
        /** @var array{scripts?: array<string, string>} $composer */
        $composer = json_decode((string) file_get_contents(self::COMPOSER), true, 512, JSON_THROW_ON_ERROR);
        $value    = $composer['scripts'][$name] ?? null;

        self::assertTrue(
            is_string($value),
            sprintf('composer.json must declare a "%s" script — the README gate line is pinned to it.', $name),
        );

        return $value;
    }

    /**
     * The single workflow `run:` command starting with $prefix, comments stripped.
     *
     * The workflow carries comments naming these very commands, so matching raw
     * file text would prove nothing; the comment stripper's non-vacuity is
     * asserted by the count below (a stripped-away command fails just as hard).
     */
    private function workflowRun(string $prefix): string
    {
        $yaml    = $this->workflowWithoutComments();
        $matches = [];
        preg_match_all('/^\s*run:[ \t]*(.*?)[ \t]*$/m', $yaml, $matches);

        $lines = array_values(array_filter(
            $matches[1],
            static fn (string $run): bool => str_starts_with(trim($run), $prefix),
        ));

        self::assertCount(
            1,
            $lines,
            sprintf('test.yml must run `%s` exactly once, so this law binds one identifiable step.', $prefix),
        );

        return trim($lines[0]);
    }

    /**
     * The workflow with every YAML comment removed (sibling idiom from
     * {@see SecurityAuditCheckTest()}).
     */
    private function workflowWithoutComments(): string
    {
        $lines = explode("\n", (string) file_get_contents(self::WORKFLOW));
        $kept  = [];

        foreach ($lines as $line) {
            $stripped = preg_replace('/(?:^|\s)#.*$/', '', $line);
            $kept[]   = is_string($stripped) ? $stripped : $line;
        }

        return implode("\n", $kept);
    }
}
