<?php

declare(strict_types=1);

namespace App\Tests\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** .github/scripts/audit-actions.sh, with a stand-in for `gh`, so nothing is sent to GitHub. */
final class AuditActionsScriptTest extends TestCase
{
    private const string HASH = '0123456789abcdef0123456789abcdef01234567';
    private const string CLEAN = "No security advisories for the pinned GitHub Actions.\n";
    private const string UNCHECKED = "Some pinned GitHub Actions couldn't be checked:\n";

    /**
     * Writes each call down on a line, fails while $FOLDER/failures holds lines, and otherwise
     * runs the script's own --jq on the reply for the address or name asked about.
     */
    private const string GH = <<<'SH'
        #!/usr/bin/env bash
        printf '%s\n' "${*//$'\n'/ }" >> "$FOLDER/calls"
        for word in "$@"; do
            case $word in repos/* | affects=*) asked=${word//\//_} ;; esac
        done
        if [ -s "$FOLDER/failures" ] && [[ $asked == $(head -n 1 "$FOLDER/failures") ]]; then
            sed -i 1d "$FOLDER/failures"
            echo '{"message": "a problem"}'
            exit 1
        fi
        [ -f "$FOLDER/$asked" ] || asked=nothing
        jq -r "${@: -1}" "$FOLDER/$asked"
        SH;

    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/audit-actions-' . bin2hex(random_bytes(6));
        mkdir($this->folder . '/workflows', recursive: true);
        file_put_contents($this->folder . '/gh', self::GH);
        chmod($this->folder . '/gh', 0700);
        $this->reply('nothing', []);
        $this->isAt('actions/checkout', 'v7.0.1');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->folder);
    }

    public function testNoAdvisoriesPasses(): void
    {
        self::assertSame([0, self::CLEAN], $this->audit($this->pin('actions/checkout')));

        $calls = file($this->folder . '/calls', FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(3, $calls);
        self::assertStringStartsWith('api --method GET repos/actions/checkout/commits/refs/tags/v7.0.1 ', $calls[0]);
        $list = 'api --method GET /advisories -f ecosystem=actions -f per_page=100 -f affects=actions/checkout';
        self::assertStringStartsWith($list . ' ', $calls[1]);
        self::assertStringStartsWith($list . '@7.0.1 ', $calls[2]);
    }

    public function testAnAdvisoryIsReportedOnceUnderTheActionsRepository(): void
    {
        $this->isAt('owner/scan', '2.1.0');
        $this->reply('affects=owner/scan@2.1.0', [$this->advisory('a'), $this->advisory('b', withdrawn: true)]);

        self::assertSame(
            [1, "Found 1 security advisory affecting the pinned GitHub Actions:\n"
                . "owner/scan 2.1.0: GHSA-a (high) https://example.com/a\n"],
            $this->audit($this->pin('owner/scan/init', '2.1.0'), $this->pin('owner/scan/upload', '2.1.0')),
        );
    }

    /** With a version, GitHub's list only answers to its own spelling of the name. */
    public function testANameInOtherCapitalsIsLookedUpInTheListsOwnSpelling(): void
    {
        $this->isAt('azure/setup', 'v1.0.0');
        $this->reply('affects=azure/setup', [
            ['vulnerabilities' => [['package' => ['name' => 'Azure/setup']], ['package' => ['name' => 'Azure/other']]]],
        ]);
        $this->reply('affects=Azure/setup@1.0.0', [$this->advisory('a')]);
        $this->reply('affects=Azure/other@1.0.0', [$this->advisory('other')]);

        [$status, $output] = $this->audit($this->pin('azure/setup', 'v1.0.0'));

        self::assertSame(1, $status, $output);
        self::assertStringContainsString("azure/setup v1.0.0: GHSA-a (high)", $output);
        self::assertStringNotContainsString('GHSA-other', $output);
    }

    public function testAHashThatIsNotItsVersionsIsReported(): void
    {
        $this->reply('repos/actions/checkout/commits/refs/tags/v7.0.1', ['sha' => 'another']);

        [$status, $output] = $this->audit($this->pin('actions/checkout'));

        self::assertSame(2, $status, $output);
        self::assertStringContainsString('the hash ' . self::HASH . " isn't v7.0.1, which is another", $output);
    }

    #[DataProvider('questions')]
    public function testAFailedTryIsRetriedAndItsReplyIsNotTakenForAnAnswer(string $question): void
    {
        $this->failing($question, $question);

        self::assertSame([0, self::CLEAN], $this->audit($this->pin('actions/checkout')));
        self::assertCount(5, file($this->folder . '/calls') ?: []);
    }

    #[DataProvider('questions')]
    public function testNoAnswerIsNotAPass(string $question): void
    {
        $this->failing($question, $question, $question);

        [$status, $output] = $this->audit($this->pin('actions/checkout'));

        self::assertSame(2, $status, $output);
        self::assertStringStartsWith(self::UNCHECKED . 'actions/checkout: GitHub', $output);
    }

    /** @return iterable<string, array{string}> */
    public static function questions(): iterable
    {
        yield 'the commit' => ['repos_actions_checkout_commits_refs_tags_v7.0.1'];
        yield 'the name' => ['affects=actions_checkout'];
        yield 'the version' => ['affects=actions_checkout@7.0.1'];
    }

    public function testAnAdvisoryIsStillReportedWhenAnotherLookupFails(): void
    {
        $this->reply('affects=actions/checkout@7.0.1', [$this->advisory('a')]);
        $this->isAt('owner/later', 'v1.0.0');
        $this->failing(...array_fill(0, 3, 'affects=owner_later'));

        [$status, $output] = $this->audit($this->pin('actions/checkout'), $this->pin('owner/later', 'v1.0.0'));

        self::assertSame(1, $status, $output);
        self::assertStringContainsString('GHSA-a', $output);
        self::assertStringContainsString("owner/later: GitHub's advisory list didn't answer", $output);
    }

    #[DataProvider('unreadable')]
    public function testAnActionThatCannotBeReadIsNotAPass(string $line): void
    {
        [$status, $output] = $this->audit($this->pin('actions/checkout'), $line);

        self::assertSame(2, $status, $output);
        self::assertStringContainsString(trim($line), $output);
    }

    /** @return iterable<string, array{string}> */
    public static function unreadable(): iterable
    {
        yield 'a tag' => ['- uses: a/b@v6'];
        yield 'no version' => ['- uses: a/b@' . self::HASH];
        yield 'part of a version' => ['- uses: a/b@' . self::HASH . ' # v6'];
        yield 'a short hash' => ['- uses: a/b@0123456 # v6.1.0'];
        yield 'a good pin in the comment' => ['- uses: a/b@main # uses: a/c@' . self::HASH . ' # v1.0.0'];
        yield 'on one line' => ['- { name: x, uses: a/b@v6 }'];
        yield 'a quoted key' => ['- "uses": a/b@v6'];
        yield 'a space before the colon' => ['- uses : a/b@v6'];
        yield 'on the next line' => ['- uses:'];
        yield 'a stray byte' => ["- uses: a/b@main # caf\xE9"];
        yield 'in this repository' => ['- uses: ./.github/actions/x'];
    }

    public function testEveryWorkflowAndStepIsReadButCommentsAreNot(): void
    {
        $this->isAt('owner/named', 'v1.0.0');
        file_put_contents($this->folder . '/workflows/other.yaml', $this->pin('owner/named', 'v1.0.0', '  '));

        self::assertSame(0, $this->audit($this->pin('actions/checkout'), '# uses: a/b@v6')[0]);
        $calls = (string) file_get_contents($this->folder . '/calls');
        self::assertStringContainsString('affects=owner/named@1.0.0', $calls);
    }

    /** YAML ends a comment at a lone carriage return too. */
    public function testAnActionAfterACarriageReturnIsRead(): void
    {
        [$status, $output] = $this->audit($this->pin('actions/checkout') . "\r", "# note\r- uses: a/b@v6");

        self::assertSame(2, $status, $output);
        self::assertSame(self::UNCHECKED . "no commit hash with its full version in: - uses: a/b@v6\n", $output);
    }

    public function testAFolderWithNoActionsIsNotAPass(): void
    {
        self::assertSame(2, $this->audit()[0]);
    }

    private function pin(string $action, string $version = 'v7.0.1', string $dash = '- '): string
    {
        return "{$dash}uses: $action@" . self::HASH . " # $version";
    }

    private function isAt(string $repository, string $tag): void
    {
        $this->reply("repos/$repository/commits/refs/tags/$tag", ['sha' => self::HASH]);
    }

    /** @param array<mixed> $reply */
    private function reply(string $asked, array $reply): void
    {
        file_put_contents($this->folder . '/' . str_replace('/', '_', $asked), json_encode($reply));
    }

    private function failing(string ...$asked): void
    {
        file_put_contents($this->folder . '/failures', implode("\n", $asked) . "\n");
    }

    /** @return array<string, mixed> */
    private function advisory(string $id, bool $withdrawn = false): array
    {
        return [
            'ghsa_id' => "GHSA-$id",
            'severity' => 'high',
            'html_url' => "https://example.com/$id",
            'withdrawn_at' => $withdrawn ? '2026-01-01T00:00:00Z' : null,
            'vulnerabilities' => [],
        ];
    }

    /** @return array{int, string} */
    private function audit(string ...$lines): array
    {
        $steps = array_map(static fn (string $line): string => "      $line\n", $lines);
        file_put_contents($this->folder . '/workflows/ci.yml', implode('', $steps));

        $process = new Process(
            [dirname(__DIR__, 2) . '/.github/scripts/audit-actions.sh', $this->folder . '/workflows'],
            env: [
                'PATH' => $this->folder . ':' . getenv('PATH'),
                'FOLDER' => $this->folder,
                'AUDIT_RETRY_SECONDS' => '0',
                'LC_ALL' => 'C.UTF-8',
            ],
        );

        return [$process->run(), $process->getOutput()];
    }
}
