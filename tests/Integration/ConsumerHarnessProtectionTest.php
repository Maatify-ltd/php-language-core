<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Support\ProcessRunner;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Consumer Verification Harness drops the package tables, so it carries its own guard. These tests run the real
 * harness against the real disposable database and prove two things: an identity that is not provably disposable is
 * refused with the existing data untouched, and the harness fails (not passes) on a hidden dependency and on a missing
 * schema (the negative controls of Testing Standard 3.4).
 */
final class ConsumerHarnessProtectionTest extends TestCase
{
    private PDO $pdo;

    private bool $ownsSchema = false;

    protected function setUp(): void
    {
        $this->pdo = IntegrationDatabase::connect();
        IntegrationDatabase::assertEmpty($this->pdo);
        $this->ownsSchema = true;
        $this->pdo->exec('CREATE TABLE `maa_language_core_languages` (`id` INT PRIMARY KEY)');
        $this->pdo->exec('INSERT INTO `maa_language_core_languages` (`id`) VALUES (7)');
    }

    /** Set when a harness run reported that the end of its workload sessions was NOT confirmed. */
    private bool $unconfirmedEnd = false;

    /**
     * @param list<string> $command
     * @param array<string, string> $environment
     * @return array{status: int, stdout: string, stderr: string}
     */
    private function runChild(array $command, string $cwd, array $environment): array
    {
        $result = ProcessRunner::run($command, $cwd, $environment);
        if (str_contains($result['stderr'], 'end of the workload sessions is NOT confirmed')) {
            $this->unconfirmedEnd = true;
        }

        return $result;
    }

    protected function tearDown(): void
    {
        if (!$this->ownsSchema) {
            return;
        }

        // The harness refused its own destructive cleanup because the end of its workload was not confirmed: this fixture
        // must not re-permit it. Skipped, the disposable instance is left to the orchestration.
        if ($this->unconfirmedEnd) {
            return;
        }

        $this->dropTables();
        IntegrationDatabase::assertEmpty($this->pdo);
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function foreignIdentities(): array
    {
        return [
            'wrong run token' => [['LANGUAGE_CORE_INTEGRATION_RUN_TOKEN' => 'fedcba9876543210'], 'run marker database is absent'],
            'malformed run token' => [['LANGUAGE_CORE_INTEGRATION_RUN_TOKEN' => 'nope'], 'missing or malformed'],
            'missing run token' => [['LANGUAGE_CORE_INTEGRATION_RUN_TOKEN' => ''], 'missing or malformed'],
            'other database' => [['LANGUAGE_CORE_INTEGRATION_DB_DSN' => 'mysql:host=127.0.0.1;dbname=consumer_application_test'], 'not language_core_integration'],
            'non-loopback host' => [['LANGUAGE_CORE_INTEGRATION_DB_DSN' => 'mysql:host=db.example.com;dbname=language_core_integration'], 'not loopback'],
            'other user' => [['LANGUAGE_CORE_INTEGRATION_DB_USER' => 'root'], 'not language_core_it'],
        ];
    }

    /** @param array<string, string> $override */
    #[DataProvider('foreignIdentities')]
    public function testTheHarnessRefusesAndLeavesTheDatabaseUntouched(array $override, string $expectedReason): void
    {
        $result = $this->runChild([PHP_BINARY, dirname(__DIR__) . '/Consumer/consumer.php'], dirname(__DIR__, 2), $override + self::environment());

        self::assertSame(2, $result['status'], $result['stderr']);
        self::assertStringContainsString($expectedReason, $result['stderr']);
        self::assertSame(7, IntegrationDatabase::integer($this->pdo, 'SELECT `id` FROM `maa_language_core_languages`'), 'The existing table must be untouched');
    }

    public function testTheScriptRefusesWithoutTheIntegrationEnvironment(): void
    {
        $environment = self::environment();
        unset($environment['LANGUAGE_CORE_INTEGRATION_RUN_TOKEN']);

        $result = $this->runChild(['bash', dirname(__DIR__, 2) . '/scripts/verify-consumer.sh'], dirname(__DIR__, 2), $environment);

        self::assertSame(64, $result['status'], $result['stderr']);
        self::assertStringContainsString('LANGUAGE_CORE_INTEGRATION_RUN_TOKEN is not set', $result['stderr']);
    }

    public function testAPlantedUndeclaredDependencyMakesTheHarnessFail(): void
    {
        $result = $this->runChild(
            ['bash', dirname(__DIR__, 2) . '/scripts/verify-consumer.sh'],
            dirname(__DIR__, 2),
            ['CONSUMER_VERIFY_PLANT_REQUIRE' => 'psr/log'] + self::environment(),
        );

        self::assertSame(1, $result['status'], $result['stderr']);
        self::assertStringContainsString('hidden dependency', $result['stderr']);
        self::assertStringContainsString('psr/log', $result['stderr']);
    }

    public function testAMissingSchemaInTheArtifactMakesTheHarnessFail(): void
    {
        $result = $this->runChild(
            ['bash', dirname(__DIR__, 2) . '/scripts/verify-consumer.sh'],
            dirname(__DIR__, 2),
            ['CONSUMER_VERIFY_DROP_SCHEMA' => '1'] + self::environment(),
        );

        self::assertSame(1, $result['status'], $result['stderr']);
        self::assertStringContainsString('schema.language_core.sql is not shipped', $result['stderr']);
        self::assertSame(7, IntegrationDatabase::integer($this->pdo, 'SELECT `id` FROM `maa_language_core_languages`'), 'The failed run must not have touched the database');
    }

    public function testASchemaWithoutTheUniqueCodeMakesTheConcurrencyScenarioFail(): void
    {
        $result = $this->runChild(
            ['bash', dirname(__DIR__, 2) . '/scripts/verify-consumer.sh'],
            dirname(__DIR__, 2),
            ['CONSUMER_VERIFY_DROP_CODE_UNIQUE' => '1'] + self::environment(),
        );

        self::assertSame(1, $result['status'], $result['stderr']);
        self::assertStringContainsString('the late writer of a same-code race', $result['stderr']);
    }

    /** @return array<string, array{string, string}> */
    public static function mutations(): array
    {
        return [
            'listActive ordered by sort position' => ['list-active-by-sort', 'listActive is ordered by id, not by sort position'],
            'default without the fallback condition' => ['default-without-fallback-filter', 'findDefaultActive is the active language without a fallback'],
        ];
    }

    #[DataProvider('mutations')]
    public function testAPlausibleWrongReaderBehaviourMakesTheHarnessFail(string $mutation, string $expectedMessage): void
    {
        $result = $this->runChild(
            ['bash', dirname(__DIR__, 2) . '/scripts/verify-consumer.sh'],
            dirname(__DIR__, 2),
            ['CONSUMER_VERIFY_MUTATION' => $mutation] + self::environment(),
        );

        self::assertSame(1, $result['status'], $result['stderr']);
        self::assertStringContainsString($expectedMessage, $result['stderr']);
    }

    public function testAnUnexpectedThrowAfterAnUpdateFailsClosedAndLeavesNoTablesBehind(): void
    {
        $result = $this->runChild(
            ['bash', dirname(__DIR__, 2) . '/scripts/verify-consumer.sh'],
            dirname(__DIR__, 2),
            ['CONSUMER_VERIFY_MUTATION' => 'throw-after-update'] + self::environment(),
        );

        self::assertSame(1, $result['status'], $result['stderr']);
        self::assertStringContainsString('injected after the update', $result['stderr']);
        self::assertSame(0, IntegrationDatabase::integer($this->pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'maa\\_language\\_core\\_%'"), 'the workload session was disposed of before the independent cleanup removed the tables');
    }

    /**
     * The retained-root witness (not a Basic update): the injected throw leaves the Professional root, which reports its own
     * receipt; the harness then confirms the end of every workload session BEFORE the independent cleanup. The ordering is
     * read from the harness' own trace. The throw is injected (simulated), the root, the locks and the receipt are native.
     */
    public function testAnUnexpectedThrowInTheRetainedRootReportsItsReceiptAndDisposesBeforeTheCleanup(): void
    {
        $result = $this->runChild(
            ['bash', dirname(__DIR__, 2) . '/scripts/verify-consumer.sh'],
            dirname(__DIR__, 2),
            ['CONSUMER_VERIFY_MUTATION' => 'throw-in-root'] + self::environment(),
        );

        self::assertSame(1, $result['status'], $result['stderr']);
        $stderr = $result['stderr'];
        // A normal callback throw after a pending update: the root's receipt is the confirmed rollback, host action None
        // (the receipt is native; only the throw is injected, and no native unknown-outcome fault is claimed).
        $origin = strpos($stderr, 'the root raised ' . \Maatify\LanguageCore\Exception\LanguageStorageException::class . ' (Language storage operation failed (injected in the retained root).); receipt: None/RolledBack' . PHP_EOL);
        $confirmed = strpos($stderr, 'the end of every workload session is confirmed');
        $removed = strpos($stderr, 'the fixture tables are removed');
        self::assertNotFalse($origin, 'the failure originates in the retained root and its receipt is reported: ' . $stderr);
        self::assertNotFalse($confirmed, $stderr);
        self::assertNotFalse($removed, $stderr);
        self::assertTrue($origin < $confirmed && $confirmed < $removed, 'the root failure, then the confirmed end, then the cleanup: ' . $stderr);
        self::assertSame(0, IntegrationDatabase::integer($this->pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'maa\\_language\\_core\\_%'"));
    }

    private function dropTables(): void
    {
        IntegrationDatabase::dropTable($this->pdo, 'maa_language_core_language_settings');
        IntegrationDatabase::dropTable($this->pdo, 'maa_language_core_languages');
    }

    /** @return array<string, string> */
    private static function environment(): array
    {
        $environment = [];
        foreach ([
            'PATH',
            'HOME',
            'LANGUAGE_CORE_INTEGRATION_DB_DSN',
            'LANGUAGE_CORE_INTEGRATION_DB_USER',
            'LANGUAGE_CORE_INTEGRATION_DB_PASSWORD',
            'LANGUAGE_CORE_INTEGRATION_RUN_TOKEN',
            'LANGUAGE_CORE_CONSUMER_LOCK_DIR',
        ] as $name) {
            $value = getenv($name);
            if ($value !== false) {
                $environment[$name] = $value;
            }
        }

        return $environment;
    }
}
