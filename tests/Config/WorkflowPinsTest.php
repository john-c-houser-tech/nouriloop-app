<?php

declare(strict_types=1);

namespace App\Tests\Config;

use PHPUnit\Framework\TestCase;

/**
 * Every GitHub Action is pinned to a full commit hash, with its version in a comment that
 * Dependabot keeps current. A tag can be moved to other code by whoever controls it.
 */
final class WorkflowPinsTest extends TestCase
{
    public function testEveryActionIsPinnedToACommitHashWithItsVersion(): void
    {
        $files = glob(dirname(__DIR__, 2) . '/.github/workflows/*.{yml,yaml}', GLOB_BRACE) ?: [];
        self::assertNotEmpty($files);

        $checked = 0;
        foreach ($files as $file) {
            foreach (file($file) ?: [] as $number => $line) {
                if (preg_match('/^\s*(?:-\s*)?uses:\s*(?!\.\/)(.+)$/', rtrim($line), $match) !== 1) {
                    continue;
                }
                self::assertMatchesRegularExpression(
                    '/^[\w.\/-]+@[0-9a-f]{40} # v?\d+\.\d+\.\d+$/',
                    $match[1],
                    sprintf('%s:%d', basename($file), $number + 1),
                );
                $checked++;
            }
        }
        self::assertGreaterThan(0, $checked);
    }
}
