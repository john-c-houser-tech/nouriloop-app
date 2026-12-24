<?php

declare(strict_types=1);

namespace App\Tests\Config;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** .github/scripts/audit-actions.sh, with a stand-in for `gh`, so nothing is sent to GitHub. */
final class AuditActionsScriptTest extends TestCase
{
    private const string HASH = '0123456789abcdef0123456789abcdef01234567';

    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/audit-actions-' . bin2hex(random_bytes(6));
        mkdir($this->folder . '/workflows', recursive: true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->folder);
    }

    public function testNoAdvisoriesPasses(): void
    {
        $this->workflow('actions/checkout@' . self::HASH . ' # v7.0.1');

        [$status, $output] = $this->audit('exit 0');

        self::assertSame(0, $status, $output);
        self::assertSame("No security advisories for the pinned GitHub Actions.\n", $output);
        self::assertStringContainsString('affects=actions/checkout@7.0.1', $this->calls());
    }

    public function testAnAdvisoryIsReportedOnceUnderTheActionsRepository(): void
    {
        $this->workflow('owner/scan/init@' . self::HASH . '  # 2.1', 'owner/scan/upload@' . self::HASH . ' # v2.1');

        [$status, $output] = $this->audit('echo "GHSA-aaaa-bbbb-cccc (high) https://example.com/a"');

        self::assertSame(1, $status, $output);
        self::assertSame(
            "Found 1 security advisory affecting the pinned GitHub Actions:\n"
            . "owner/scan 2.1: GHSA-aaaa-bbbb-cccc (high) https://example.com/a\n",
            $output,
        );
    }

    public function testAFailedTryIsRetriedAndItsReplyIsNotTakenForAnAdvisory(): void
    {
        $this->workflow('actions/checkout@' . self::HASH . ' # v7.0.1');

        [$status, $output] = $this->audit('[ "$(wc -l < "$CALLS")" -gt 1 ] || { echo "a problem"; exit 1; }');

        self::assertSame(0, $status, $output);
    }

    public function testNoAnswerIsNotAPass(): void
    {
        $this->workflow('actions/checkout@' . self::HASH . ' # v7.0.1');

        [$status, $output] = $this->audit('exit 1');

        self::assertSame(2, $status, $output);
        self::assertStringContainsString("didn't answer for actions/checkout", $output);
    }

    public function testAnActionWhoseVersionIsUnknownIsNotAPass(): void
    {
        $this->workflow('actions/checkout@' . self::HASH . ' # v7.0.1', 'actions/cache@' . self::HASH);

        [$status, $output] = $this->audit('exit 0');

        self::assertSame(2, $status, $output);
        self::assertStringContainsString('actions/cache@' . self::HASH, $output);
    }

    public function testAFolderWithNoActionsIsNotAPass(): void
    {
        self::assertSame(2, $this->audit('exit 0')[0]);
    }

    private function workflow(string ...$uses): void
    {
        $steps = array_map(static fn (string $action): string => "      - uses: $action\n", $uses);
        file_put_contents($this->folder . '/workflows/ci.yml', implode('', $steps));
    }

    /** @return array{int, string} */
    private function audit(string $gh): array
    {
        $script = "#!/usr/bin/env bash\necho \"\$*\" >> \"\$CALLS\"\n$gh\n";
        file_put_contents($this->folder . '/gh', $script);
        chmod($this->folder . '/gh', 0700);

        $process = new Process(
            [dirname(__DIR__, 2) . '/.github/scripts/audit-actions.sh', $this->folder . '/workflows'],
            env: [
                'PATH' => $this->folder . ':' . getenv('PATH'),
                'CALLS' => $this->folder . '/calls',
                'AUDIT_RETRY_SECONDS' => '0',
            ],
        );

        return [$process->run(), $process->getOutput()];
    }

    private function calls(): string
    {
        return (string) file_get_contents($this->folder . '/calls');
    }
}
