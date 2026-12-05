<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Scripts;

use Maatify\LanguageCore\Tests\Support\ProcessRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Proves shell failure propagation before consumer execution; real Composer/DB evidence remains in the harness. */
final class ConsumerPlatformGateTest extends TestCase
{
    private string $work;

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . '/language-core-platform-' . bin2hex(random_bytes(6));
        mkdir($this->work);
        mkdir($this->work . '/artifact-input');
        file_put_contents($this->work . '/artifact-input/composer.json', '{"name":"maatify/php-language-core"}');
    }

    protected function tearDown(): void
    {
        unlink($this->work . '/artifact-input/composer.json');
        rmdir($this->work . '/artifact-input');
        array_map(unlink(...), glob($this->work . '/*') ?: []);
        rmdir($this->work);
    }

    /** @return array<string, array{int}> */
    public static function platformOutcomes(): array
    {
        return ['success' => [0], 'failed actual-platform check' => [37]];
    }

    #[DataProvider('platformOutcomes')]
    public function testInstalledConsumerPlatformIsCheckedBeforeItsWorkflow(int $platformStatus): void
    {
        $composer = strtr(<<<'SH'
#!/usr/bin/env bash
set -eu
printf '%s|%s\n' "$PWD" "$*" >> __CALLS__
if [ "$1" = "check-platform-reqs" ]; then
    exit __STATUS__
fi
exit 0
SH, ['__CALLS__' => escapeshellarg($this->work . '/calls'), '__STATUS__' => (string) $platformStatus]);
        file_put_contents($this->work . '/composer', $composer);
        chmod($this->work . '/composer', 0755);
        file_put_contents($this->work . '/php', "#!/usr/bin/env bash\nprintf 'executed\\n' >> " . escapeshellarg($this->work . '/php.called') . "\n");
        chmod($this->work . '/php', 0755);
        $environment = [
            'PATH' => $this->work . ':' . (string) getenv('PATH'),
            'CONSUMER_VERIFY_PACKAGE_ROOT' => $this->work . '/artifact-input',
            'LANGUAGE_CORE_INTEGRATION_DB_DSN' => 'fixture-not-connected',
            'LANGUAGE_CORE_INTEGRATION_DB_USER' => 'fixture-not-connected',
            'LANGUAGE_CORE_INTEGRATION_DB_PASSWORD' => 'fixture-not-connected',
            'LANGUAGE_CORE_INTEGRATION_RUN_TOKEN' => 'fixture-not-connected',
        ];

        $result = ProcessRunner::run(['bash', dirname(__DIR__, 3) . '/scripts/verify-consumer.sh'], null, $environment);

        self::assertSame($platformStatus, $result['status'], $result['stdout'] . $result['stderr']);
        $calls = (string) file_get_contents($this->work . '/calls');
        self::assertStringContainsString('|install --no-dev', $calls);
        self::assertMatchesRegularExpression('#/consumer\|check-platform-reqs --no-dev$#m', $calls);
        if ($platformStatus === 0) {
            self::assertSame(2, substr_count($calls, '|check-platform-reqs --no-dev'));
            self::assertSame("executed\nexecuted\n", file_get_contents($this->work . '/php.called'));
        } else {
            self::assertFileDoesNotExist($this->work . '/php.called', 'A successful install cannot mask platform failure.');
        }
    }
}
