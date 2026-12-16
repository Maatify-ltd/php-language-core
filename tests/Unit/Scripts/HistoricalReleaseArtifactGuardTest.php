<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Scripts;

use Maatify\LanguageCore\Tests\Support\ProcessRunner;
use PHPUnit\Framework\TestCase;

/**
 * scripts/verify-historical-release-artifact.sh (CI Workflow Standard §2.5.4): every reference guard runs before the
 * verifier of the pinned checkout. Test-owned Git fixtures only: no live tag, no network, no real verifier.
 */
final class HistoricalReleaseArtifactGuardTest extends TestCase
{
    private const REF = 'refs/tags/v1.0.0-rc.1';
    private const TARGET = '1.0.0-rc.1';

    private string $root;
    private string $source;
    private string $checkout;
    private string $marker;
    private string $sha;
    private string $laterSha;
    private string $env;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/language-core-hist-' . bin2hex(random_bytes(4));
        $this->source = $this->root . '/source';
        $this->checkout = $this->root . '/historical';
        $this->marker = $this->root . '/verifier-invoked';
        mkdir($this->root . '/shims', 0777, true);
        mkdir($this->source, 0777, true);
        // Any Composer dispatch is a defect: the wrapper must run the tagged CLI directly.
        file_put_contents($this->root . '/shims/composer', "#!/bin/sh\necho \"composer \$@\" >> " . escapeshellarg($this->root . '/composer-dispatched') . "\nexit 0\n");
        chmod($this->root . '/shims/composer', 0755);
        $this->env = $this->root . '/shims:' . (string) getenv('PATH');

        $this->git($this->source, ['init', '-q', '-b', 'main']);
        $this->git($this->source, ['config', 'user.email', 'fixture@example.invalid']);
        $this->git($this->source, ['config', 'user.name', 'Fixture']);
        mkdir($this->source . '/scripts');
        file_put_contents(
            $this->source . '/scripts/verify-release-artifact.php',
            "<?php\nfile_put_contents(" . var_export($this->marker, true) . ", 'tagged-cli cwd=' . getcwd() . ' args=' . implode(' ', array_slice(\$argv, 1)) . \"\\n\", FILE_APPEND);\n",
        );
        file_put_contents($this->source . '/tool.sh', "#!/bin/sh\n");
        chmod($this->source . '/tool.sh', 0755);
        file_put_contents($this->source . '/README.md', "qualified\n");
        $this->git($this->source, ['add', '-A']);
        $this->git($this->source, ['commit', '-q', '-m', 'qualified']);
        $this->sha = $this->git($this->source, ['rev-parse', 'HEAD']);
        $this->git($this->source, ['tag', 'v1.0.0-rc.1']);
        $this->git($this->source, ['commit', '-q', '--allow-empty', '-m', 'later, same tree']);
        $this->laterSha = $this->git($this->source, ['rev-parse', 'HEAD']);

        $this->git($this->root, ['clone', '-q', '--no-checkout', $this->source, 'historical']);
        $this->git($this->checkout, ['checkout', '-q', '--detach', $this->sha]);
    }

    protected function tearDown(): void
    {
        ProcessRunner::run(['rm', '-rf', $this->root], null, ['PATH' => (string) getenv('PATH')]);
    }

    public function testTheMatchingCheckoutReachesTheVerifierOfThePinnedCheckoutWithTheRecordedShaAndTarget(): void
    {
        $result = $this->guard();

        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertSame(
            'tagged-cli cwd=' . realpath($this->checkout) . ' args=--target=1.0.0-rc.1 --sha=' . $this->sha . ' --evidence-dir=' . $this->root . '/evidence',
            trim((string) file_get_contents($this->marker)),
            'the pinned CLI of the guarded checkout runs in that checkout with the recorded arguments',
        );
        self::assertFileDoesNotExist($this->root . '/composer-dispatched');
    }

    public function testAnAlternateComposerManifestOutsideTheCheckoutDispatchesNoAlternateScript(): void
    {
        $alternate = $this->root . '/alternate';
        mkdir($alternate);
        file_put_contents($alternate . '/alt.php', "<?php\nfile_put_contents(" . var_export($this->root . '/alternate-dispatched', true) . ", 'x');\n");
        file_put_contents($alternate . '/composer.json', json_encode([
            'name' => 'fixture/alternate',
            'scripts' => ['verify:release-artifact' => '@php ' . $alternate . '/alt.php'],
        ], JSON_UNESCAPED_SLASHES));

        $result = $this->guard(extraEnv: ['COMPOSER' => $alternate . '/composer.json']);

        self::assertSame(0, $result['status'], $result['stderr']);
        self::assertFileDoesNotExist($this->root . '/alternate-dispatched', 'no alternate script is dispatched');
        self::assertFileDoesNotExist($this->root . '/composer-dispatched');
        self::assertStringStartsWith('tagged-cli cwd=' . realpath($this->checkout), trim((string) file_get_contents($this->marker)));
    }

    public function testAWrongReferenceSpellingRefusesBeforeTheVerifier(): void
    {
        foreach (['refs/tags/v1.0.0-rc.2', 'refs/heads/main', 'v1.0.0-rc.1', 'refs/tags/v1.0.0-rc.1x'] as $ref) {
            $this->assertRefused($this->guard(ref: $ref), 'the reference is not the exact release tag');
        }
    }

    public function testAMissingTagRefusesBeforeTheVerifier(): void
    {
        $this->git($this->checkout, ['tag', '-d', 'v1.0.0-rc.1']);

        $this->assertRefused($this->guard(), 'the release tag is missing or does not resolve');
    }

    public function testATagThatResolvesToAnotherCommitRefusesBeforeTheVerifier(): void
    {
        $this->git($this->checkout, ['tag', '-f', 'v1.0.0-rc.1', $this->laterSha]);

        $this->assertRefused($this->guard(), 'the release tag is missing or does not resolve');
    }

    public function testAWrongRecordedShaRefusesBeforeTheVerifier(): void
    {
        $this->assertRefused($this->guard(sha: $this->laterSha), 'the release tag is missing or does not resolve');
        $this->assertRefused($this->guard(sha: str_repeat('a', 40)), 'the release tag is missing or does not resolve');
        $this->assertRefused($this->guard(sha: 'v1.0.0-rc.1'), 'the recorded SHA is not a full commit SHA');
    }

    public function testALiveIntegrationCheckoutSubstitutedForTheHistoricalOneRefusesBeforeTheVerifier(): void
    {
        $this->git($this->checkout, ['checkout', '-q', '--detach', $this->laterSha]);

        $this->assertRefused($this->guard(), 'the checked-out commit is not the recorded SHA');
    }

    public function testAMissingCheckoutRefusesBeforeTheVerifier(): void
    {
        $this->assertRefused($this->guard(checkout: $this->root . '/absent'), 'the historical checkout is missing');
    }

    public function testAChangedOrExtraFileRefusesBeforeTheVerifier(): void
    {
        file_put_contents($this->checkout . '/scripts/verify-release-artifact.php', "<?php // altered\n");
        $this->assertRefused($this->guard(), 'the checkout has changes or extra files');
        $this->git($this->checkout, ['checkout', '-q', '--', '.']);

        file_put_contents($this->checkout . '/extra.txt', "x\n");
        $this->assertRefused($this->guard(), 'the checkout has changes or extra files');
    }

    public function testAnAlteredVerifierHiddenByIndexFlagsStillRefusesBeforeTheVerifier(): void
    {
        foreach (['--assume-unchanged', '--skip-worktree'] as $flag) {
            $this->git($this->checkout, ['checkout', '-q', '--', '.']);
            $this->git($this->checkout, ['update-index', $flag, 'scripts/verify-release-artifact.php']);
            file_put_contents($this->checkout . '/scripts/verify-release-artifact.php', "<?php // altered\n");
            self::assertSame('', $this->git($this->checkout, ['status', '--porcelain']), 'the fixture hides the change from Git status');

            $this->assertRefused($this->guard(), 'a qualified file differs from its blob');
            $this->git($this->checkout, ['update-index', $flag === '--skip-worktree' ? '--no-skip-worktree' : '--no-assume-unchanged', 'scripts/verify-release-artifact.php']);
        }
    }

    public function testAChangedExecutableModeHiddenByTheFileModeSettingRefusesBeforeTheVerifier(): void
    {
        $this->git($this->checkout, ['config', 'core.fileMode', 'false']);
        chmod($this->checkout . '/tool.sh', 0644);
        chmod($this->checkout . '/README.md', 0755);
        self::assertSame('', $this->git($this->checkout, ['status', '--porcelain']));

        $this->assertRefused($this->guard(), 'the executable bit');
    }

    public function testRemovingTheTagGuardIsDetected(): void
    {
        $this->git($this->checkout, ['tag', '-f', 'v1.0.0-rc.1', $this->laterSha]);
        $this->git($this->checkout, ['checkout', '-q', '--detach', $this->sha]);

        $this->assertRefused($this->guard(), 'the release tag is missing or does not resolve');
        $mutated = $this->guard(script: $this->mutatedScript('the release tag is missing or does not resolve'));
        self::assertSame(0, $mutated['status'], 'without its guard the wrong tag reaches the verifier: the control detects the removal');
        self::assertFileExists($this->marker);
    }

    public function testRemovingTheHeadGuardIsDetected(): void
    {
        $this->git($this->checkout, ['checkout', '-q', '--detach', $this->laterSha]);

        $this->assertRefused($this->guard(), 'the checked-out commit is not the recorded SHA');
        $mutated = $this->guard(script: $this->mutatedScript('the checked-out commit is not the recorded SHA'));
        self::assertSame(0, $mutated['status'], 'without its guard the substituted checkout reaches the verifier: the control detects the removal');
        self::assertFileExists($this->marker);
    }

    private function mutatedScript(string $guardMessage): string
    {
        $lines = explode("\n", (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/verify-historical-release-artifact.sh'));
        $kept = array_values(array_filter($lines, static fn(string $line): bool => !str_contains($line, $guardMessage)));
        self::assertCount(count($lines) - 1, $kept, 'exactly one guard line is removed');
        $path = $this->root . '/mutated.sh';
        file_put_contents($path, implode("\n", $kept));

        return $path;
    }

    /** @param array{status: int, stdout: string, stderr: string} $result */
    private function assertRefused(array $result, string $reason): void
    {
        self::assertNotSame(0, $result['status']);
        self::assertStringContainsString($reason, $result['stderr']);
        self::assertFileDoesNotExist($this->marker, 'the verifier is not invoked');
        self::assertFileDoesNotExist($this->root . '/composer-dispatched');
    }

    /**
     * @param array<string, string> $extraEnv
     * @return array{status: int, stdout: string, stderr: string}
     */
    private function guard(?string $checkout = null, string $ref = self::REF, ?string $sha = null, ?string $script = null, array $extraEnv = []): array
    {
        return ProcessRunner::run(
            ['bash', $script ?? dirname(__DIR__, 3) . '/scripts/verify-historical-release-artifact.sh', $checkout ?? $this->checkout, $ref, $sha ?? $this->sha, self::TARGET, $this->root . '/evidence'],
            null,
            ['PATH' => $this->env, 'HOME' => $this->root] + $extraEnv,
        );
    }

    /** @param list<string> $arguments */
    private function git(string $directory, array $arguments): string
    {
        $result = ProcessRunner::run(['git', '-C', $directory, ...$arguments], null, ['PATH' => (string) getenv('PATH'), 'HOME' => $this->root]);
        self::assertSame(0, $result['status'], 'git ' . implode(' ', $arguments) . ': ' . $result['stderr']);

        return trim($result['stdout']);
    }
}
