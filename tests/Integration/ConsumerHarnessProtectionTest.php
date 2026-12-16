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
    private const SESSIONS_OF_USER = 'SELECT id FROM information_schema.processlist WHERE user = SUBSTRING_INDEX(USER(), \'@\', 1)';

    private PDO $pdo;

    private bool $ownsSchema = false;

    private int $fixtureSession = 0;

    /** @var list<int> the sessions of the integration user that existed before any child ran (kept by their own owners) */
    private array $baselineSessions = [];

    protected function setUp(): void
    {
        $this->pdo = IntegrationDatabase::connect();
        IntegrationDatabase::assertEmpty($this->pdo);
        $this->ownsSchema = true;
        $this->fixtureSession = IntegrationDatabase::integer($this->pdo, 'SELECT CONNECTION_ID()');
        $this->baselineSessions = array_map(IntegrationDatabase::toInt(...), array_column(IntegrationDatabase::rows($this->pdo, self::SESSIONS_OF_USER), 'id'));
        $this->pdo->exec('CREATE TABLE `maa_language_core_languages` (`id` INT PRIMARY KEY)');
        $this->pdo->exec('INSERT INTO `maa_language_core_languages` (`id`) VALUES (7)');
    }

    protected function tearDown(): void
    {
        if (!$this->ownsSchema) {
            return;
        }

        // A log line is not evidence about a child's workload. The destructive cleanup of this fixture needs its own
        // affirmative proof that no session of the integration user that did not exist before the children ran remains (the
        // baseline and this fixture connection excluded by identity, bounded, no coercion of an invalid answer); a child that did not prove its end leaves the instance to
        // the orchestration.
        if (!$this->noOtherSessionRemains()) {
            return;
        }

        $this->dropTables();
        IntegrationDatabase::assertEmpty($this->pdo);
    }

    /**
     * Bounded independent affirmative probe: excludes the baseline sessions, the fixture session, and the probe itself
     * (`CONNECTION_ID()`); returns `true` only when the count is exactly the integer 0 or the string `'0'`, `false` on
     * probe failure or budget exhaustion. The probe connection is established outside try and can throw; no cleanup
     * authority is implied by this method.
     */
    private function noOtherSessionRemains(int $attempts = 100): bool
    {
        $probe = IntegrationDatabase::another();
        for ($attempt = 0; $attempt < $attempts; ++$attempt) {
            try {
                $count = IntegrationDatabase::scalar($probe, 'SELECT COUNT(*) FROM information_schema.processlist WHERE user = SUBSTRING_INDEX(USER(), \'@\', 1) AND id NOT IN (' . implode(', ', [...$this->baselineSessions, $this->fixtureSession]) . ', CONNECTION_ID())');
            } catch (\Throwable) {
                return false;
            }
            if ($count === 0 || $count === '0') {
                return true;
            }
            usleep(50_000);
        }

        return false;
    }

    /** The cleanup decision itself, controlled: a session that appeared after the baseline blocks it, its end permits it. */
    public function testALingeringSessionBlocksTheFixtureCleanupUntilItsEndIsObserved(): void
    {
        $lingering = IntegrationDatabase::another();
        self::assertFalse($this->noOtherSessionRemains(3), 'a live session of the user outside the baseline is not an end');

        unset($lingering);
        self::assertTrue($this->noOtherSessionRemains(), 'once that session is gone the affirmative zero permits the cleanup');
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
        $result = ProcessRunner::run([PHP_BINARY, dirname(__DIR__) . '/Consumer/consumer.php'], dirname(__DIR__, 2), $override + self::environment());

        self::assertSame(2, $result['status'], $result['stderr']);
        self::assertStringContainsString($expectedReason, $result['stderr']);
        self::assertSame(7, IntegrationDatabase::integer($this->pdo, 'SELECT `id` FROM `maa_language_core_languages`'), 'The existing table must be untouched');
    }

    public function testTheScriptRefusesWithoutTheIntegrationEnvironment(): void
    {
        $environment = self::environment();
        unset($environment['LANGUAGE_CORE_INTEGRATION_RUN_TOKEN']);

        $result = ProcessRunner::run(['bash', dirname(__DIR__, 2) . '/scripts/verify-consumer.sh'], dirname(__DIR__, 2), $environment);

        self::assertSame(64, $result['status'], $result['stderr']);
        self::assertStringContainsString('LANGUAGE_CORE_INTEGRATION_RUN_TOKEN is not set', $result['stderr']);
    }

    public function testAPlantedUndeclaredDependencyMakesTheHarnessFail(): void
    {
        $result = ProcessRunner::run(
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
        $result = ProcessRunner::run(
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
        $result = ProcessRunner::run(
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
        $result = ProcessRunner::run(
            ['bash', dirname(__DIR__, 2) . '/scripts/verify-consumer.sh'],
            dirname(__DIR__, 2),
            ['CONSUMER_VERIFY_MUTATION' => $mutation] + self::environment(),
        );

        self::assertSame(1, $result['status'], $result['stderr']);
        self::assertStringContainsString($expectedMessage, $result['stderr']);
    }

    public function testAnUnexpectedThrowAfterAnUpdateFailsClosedAndLeavesNoTablesBehind(): void
    {
        $result = ProcessRunner::run(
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
        $result = ProcessRunner::run(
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
