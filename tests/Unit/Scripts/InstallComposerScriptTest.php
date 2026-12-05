<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Scripts;

use Maatify\LanguageCore\Tests\Support\ProcessRunner;
use PHPUnit\Framework\TestCase;

/**
 * `scripts/install-composer.sh` installs a Composer only when the download matches the pinned checksum, with a
 * stand-in `curl` so no network is used.
 */
final class InstallComposerScriptTest extends TestCase
{
    private string $work;

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . '/language-core-install-composer-' . bin2hex(random_bytes(4));
        mkdir($this->work . '/shims', 0777, true);
    }

    protected function tearDown(): void
    {
        ProcessRunner::run(['rm', '-rf', $this->work], null, ['PATH' => (string) getenv('PATH')]);
    }

    public function testADownloadWithAnotherChecksumIsRefusedAndNothingIsInstalled(): void
    {
        $this->shimCurl('echo "this is not the pinned composer.phar" > "$out"');

        $result = $this->install($this->work . '/bin');

        self::assertSame(1, $result['status']);
        self::assertStringContainsString('Checksum mismatch for composer.phar', $result['stderr']);
        self::assertFileDoesNotExist($this->work . '/bin/composer');
        self::assertFileDoesNotExist($this->work . '/bin/composer.phar.download', 'the download is removed');
    }

    public function testADownloadThatFailsIsAFailure(): void
    {
        $this->shimCurl('exit 22');

        $result = $this->install($this->work . '/bin');

        self::assertNotSame(0, $result['status']);
        self::assertFileDoesNotExist($this->work . '/bin/composer');
    }

    public function testTheTargetDirectoryIsRequired(): void
    {
        $result = ProcessRunner::run(['bash', dirname(__DIR__, 3) . '/scripts/install-composer.sh'], null, ['PATH' => (string) getenv('PATH')]);

        self::assertSame(64, $result['status']);
        self::assertStringContainsString('usage:', $result['stderr']);
    }

    public function testTheScriptPinsAVersionAndAFullLengthChecksum(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/install-composer.sh');

        self::assertMatchesRegularExpression('/^version="2\.\d+\.\d+"$/m', $script);
        self::assertMatchesRegularExpression('/^sha256="[0-9a-f]{64}"$/m', $script);
    }

    public function testTheDownloadsHaveATimeoutAndRetriesSoAStalledNetworkFailsInsteadOfHanging(): void
    {
        foreach (['install-composer.sh', 'lint-workflows.sh'] as $name) {
            $script = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/' . $name);

            self::assertStringContainsString('curl -fsSL --connect-timeout 20 --max-time 300 --retry 3', $script, $name);
        }
    }

    private function shimCurl(string $body): void
    {
        file_put_contents(
            $this->work . '/shims/curl',
            "#!/usr/bin/env bash\nout=\"\"\nwhile [ \$# -gt 0 ]; do if [ \"\$1\" = \"-o\" ]; then out=\"\$2\"; fi; shift; done\n" . $body . "\n",
        );
        chmod($this->work . '/shims/curl', 0755);
    }

    /** @return array{status: int, stdout: string, stderr: string} */
    private function install(string $target): array
    {
        return ProcessRunner::run(
            ['bash', dirname(__DIR__, 3) . '/scripts/install-composer.sh', $target],
            null,
            ['PATH' => $this->work . '/shims:' . (string) getenv('PATH')],
        );
    }
}
