<?php

/**
 * Test bootstrap for the plugin PHPUnit suite.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

/*
 * The provider implements the phlix-shared contracts (LifecycleInterface,
 * ConfigurableInterface, Manifest, SubtitleSourceInterface, SubtitleCandidate,
 * SubtitleFile, QuotaExceeded); every one of them is autoloaded from the pinned
 * `detain/phlix-shared` dependency by vendor/autoload.php below. A former
 * no-vendor fallback defined a single hand-written stub for just
 * LifecycleInterface behind an interface_exists() branch — the provider class
 * fataled the instant it loaded on the other six, so the stub never rescued
 * anything and is retired. The whole test toolchain (phpunit/phpstan/phpcs)
 * already lives under vendor/, so a tree without phlix-shared cannot run this
 * suite regardless. The interface_exists() check below is NOT that retired
 * branch — it is its loud successor: a missing dependency fails here, by
 * name, stating the fix, rather than being papered over by a stub.
 */

require __DIR__ . '/../vendor/autoload.php';

if (!interface_exists(\Phlix\Shared\Plugin\LifecycleInterface::class)) {
    throw new RuntimeException(
        'phlix-shared is not installed; run `composer install` before the test suite.',
    );
}
