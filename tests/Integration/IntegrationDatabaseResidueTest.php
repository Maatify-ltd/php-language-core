<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use PDO;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;

/** Exercises the residue and cleanup checks on the guarded disposable database. */
final class IntegrationDatabaseResidueTest extends TestCase
{
    public function testSetupRejectsResidueAndTeardownDoesNotEraseIt(): void
    {
        $pdo = IntegrationDatabase::connect();
        IntegrationDatabase::assertEmpty($pdo);
        $pdo->exec('CREATE TABLE maa_language_core_languages (id INT PRIMARY KEY)');
        $probe = new class ('testSetupRejectsResidueAndTeardownDoesNotEraseIt') extends MariaDbTestCase {
            public function startFixture(): void
            {
                $this->setUp();
            }

            public function finishFixture(): void
            {
                $this->tearDown();
            }
        };
        try {
            try {
                $probe->startFixture();
                self::fail('A dirty database must be rejected before destructive schema installation.');
            } catch (RuntimeException $failure) {
                self::assertStringContainsString('database is not empty', $failure->getMessage());
            }
            $probe->finishFixture();
            $tables = $pdo->query('SHOW TABLES');
            self::assertNotFalse($tables);
            self::assertSame(['maa_language_core_languages'], $tables->fetchAll(PDO::FETCH_COLUMN));
        } finally {
            IntegrationDatabase::dropTable($pdo, 'maa_language_core_languages');
            IntegrationDatabase::assertEmpty($pdo);
        }
        // DROP of a missing table returns zero: zero must be accepted.
        IntegrationDatabase::dropTable($pdo, 'maa_language_core_languages');
    }

    /** @return array<string, array{class-string<MariaDbTestCase>}> */
    public static function derivedFixtures(): array
    {
        return [
            'stored row validation' => [LanguageCoreStoredRowValidationIntegrationTest::class],
            'error modes' => [LanguageCoreErrorModeIntegrationTest::class],
            'ordering error modes' => [LanguageCoreOrderingErrorModeIntegrationTest::class],
            'matched target concurrency' => [LanguageCoreMatchedTargetConcurrencyIntegrationTest::class],
            'matched target locks' => [LanguageCoreMatchedTargetLocksIntegrationTest::class],
            'directory reader' => [LanguageDirectoryReaderIntegrationTest::class],
            'unlimited registry' => [LanguageRegistryHasNoMaximumIntegrationTest::class],
            'search reader' => [LanguageSearchReaderIntegrationTest::class],
            'search page' => [LanguageSearchPageIntegrationTest::class],
        ];
    }

    /** @param class-string<MariaDbTestCase> $class */
    #[DataProvider('derivedFixtures')]
    public function testActualDerivedTeardownPreservesRejectedResidue(string $class): void
    {
        $pdo = IntegrationDatabase::connect();
        IntegrationDatabase::assertEmpty($pdo);
        $schema = file_get_contents(dirname(__DIR__, 2) . '/schema/schema.language_core.sql');
        self::assertNotFalse($schema);
        $fixture = new $class('testActualDerivedTeardownPreservesRejectedResidue');
        try {
            IntegrationDatabase::installSchema($schema);
            $pdo->exec("INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (9301, 'Inherited residue', 'zxv', 1)");
            $pdo->exec("INSERT INTO maa_language_core_language_settings (language_id, direction, icon, sort_order) VALUES (9301, 'rtl', 'flags/inherited.svg', 109)");
            $before = self::snapshot($pdo);
            try {
                (new ReflectionMethod($fixture, 'setUp'))->invoke($fixture);
                self::fail('The real derived setup must reject inherited residue.');
            } catch (RuntimeException $failure) {
                self::assertStringContainsString('database is not empty', $failure->getMessage());
            }
            // PHPUnit also invokes this actual override when setUp throws.
            (new ReflectionMethod($fixture, 'tearDown'))->invoke($fixture);
            self::assertSame($before, self::snapshot($pdo), 'Rejected fixture ownership must preserve tables and every inherited row.');
        } finally {
            IntegrationDatabase::dropTable($pdo, 'maa_language_core_language_settings');
            IntegrationDatabase::dropTable($pdo, 'maa_language_core_languages');
            IntegrationDatabase::assertEmpty($pdo);
        }
    }

    /** @param class-string<MariaDbTestCase> $class */
    #[DataProvider('derivedFixtures')]
    public function testActualDerivedTeardownCleansSchemaBeforeChildConnectionsAreInitialized(string $class): void
    {
        $pdo = IntegrationDatabase::connect();
        IntegrationDatabase::assertEmpty($pdo);
        $fixture = new $class('testActualDerivedTeardownCleansSchemaBeforeChildConnectionsAreInitialized');
        try {
            // Stop setup at the real parent boundary: schema is owned, child properties are not initialized yet.
            (new ReflectionMethod(MariaDbTestCase::class, 'setUp'))->invoke($fixture);
            (new ReflectionMethod($fixture, 'tearDown'))->invoke($fixture);
            self::assertSame([], IntegrationDatabase::rows($pdo, 'SHOW TABLES'));
        } finally {
            IntegrationDatabase::dropTable($pdo, 'maa_language_core_language_settings');
            IntegrationDatabase::dropTable($pdo, 'maa_language_core_languages');
            IntegrationDatabase::assertEmpty($pdo);
        }
    }

    /** @return array<string, list<array<string, mixed>>> */
    private static function snapshot(PDO $pdo): array
    {
        $snapshot = ['tables' => IntegrationDatabase::rows($pdo, 'SHOW TABLES')];
        foreach (['maa_language_core_languages', 'maa_language_core_language_settings'] as $table) {
            $snapshot[$table . ':schema'] = IntegrationDatabase::rows($pdo, 'SHOW CREATE TABLE `' . $table . '`');
            $snapshot[$table . ':rows'] = IntegrationDatabase::rows($pdo, 'SELECT * FROM `' . $table . '` ORDER BY id');
        }

        return $snapshot;
    }

    public function testFailedShowTablesCannotPassEvenInSilentMode(): void
    {
        $pdo = IntegrationDatabase::connect();
        IntegrationDatabase::assertEmpty($pdo);
        $broken = IntegrationDatabase::another(PDO::ERRMODE_SILENT);
        $connection = IntegrationDatabase::integer($broken, 'SELECT CONNECTION_ID()');
        $pdo->exec('KILL ' . $connection);
        try {
            IntegrationDatabase::assertEmpty($broken);
            self::fail('A failed SHOW TABLES cannot prove emptiness.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('SHOW TABLES failed', $failure->getMessage());
            self::assertSame(PDO::ERRMODE_SILENT, $broken->getAttribute(PDO::ATTR_ERRMODE));
        }
        IntegrationDatabase::assertEmpty($pdo);
    }

    public function testFailedCleanupCannotPassEvenInSilentMode(): void
    {
        $pdo = IntegrationDatabase::connect();
        IntegrationDatabase::assertEmpty($pdo);
        // The disposable account cannot DROP objects in information_schema.
        $forbidden = IntegrationDatabase::informationSchema(PDO::ERRMODE_SILENT);
        try {
            IntegrationDatabase::dropTable($forbidden, 'maa_language_core_languages');
            self::fail('A failed DROP must fail cleanup.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('Fixture cleanup failed', $failure->getMessage());
            self::assertSame(PDO::ERRMODE_SILENT, $forbidden->getAttribute(PDO::ATTR_ERRMODE));
        }
        IntegrationDatabase::assertEmpty($pdo);
    }
}
