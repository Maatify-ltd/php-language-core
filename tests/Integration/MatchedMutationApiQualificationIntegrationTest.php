<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Composer\InstalledVersions;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain;
use PDO;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;

/** Dependency qualification for #1, not evidence that the repository race is fixed. */
final class MatchedMutationApiQualificationIntegrationTest extends MariaDbTestCase
{
    /** @return iterable<string, array{bool, string, int}> */
    public static function connections(): iterable
    {
        foreach ([false, true] as $foundRows) {
            foreach (['autocommit', 'READ COMMITTED', 'REPEATABLE READ'] as $ownership) {
                foreach ([PDO::ERRMODE_EXCEPTION, PDO::ERRMODE_SILENT, PDO::ERRMODE_WARNING] as $mode) {
                    yield (int) $foundRows . '-' . $ownership . '-' . $mode => [$foundRows, $ownership, $mode];
                }
            }
        }
    }

    #[DataProvider('connections')]
    public function test_qualified_api_preserves_results_and_host_ownership(bool $foundRows, string $ownership, int $mode): void
    {
        $id = $this->addLanguage('Qualified', 'qx');
        $sentinel = $this->addLanguage('Sentinel', 'qy');
        $this->addSettings($id);
        $this->addSettings($sentinel);
        $pdo = $this->connection($foundRows, $mode);
        $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
        $host = $ownership !== 'autocommit';
        try {
            if ($host) {
                $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL ' . $ownership);
                $pdo->beginTransaction();
                $pdo->exec('UPDATE maa_language_core_language_settings SET sort_order = 91 WHERE language_id = ' . $sentinel);
            }
            foreach ([[$id, true], [$id, true], [9999999, false], [0, false]] as [$target, $expected]) {
                $attempt = new PdoSafeMatchedMutationAttempt();
                self::assertSame($expected, $attempt->runByIdentity($pdo, self::plan(), $target, ['sort_order' => 7]));
                self::assertSame($host ? MatchedMutationDispositionEnum::HostActiveConfirmed : MatchedMutationDispositionEnum::IdleConfirmed, $attempt->settlement()?->disposition);
                self::assertSame($host, $pdo->inTransaction());
            }
            self::assertSame(7, IntegrationDatabase::integer($pdo, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $id));
            if ($host) {
                self::assertSame(91, IntegrationDatabase::integer($pdo, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $sentinel));
                self::assertSame(0, IntegrationDatabase::integer($this->pdo, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $id));
                $pdo->rollBack();
                self::assertSame(0, IntegrationDatabase::integer($this->pdo, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $sentinel));
            }
        } finally {
            // Drop the local alias on an unexpected failure; never send blind outer cleanup.
            unset($pdo);
        }
    }

    public function test_non_strict_repository_contract_is_not_eligible_for_direct_replacement(): void
    {
        $id = $this->addLanguage('Compatibility', 'qz');
        $this->addSettings($id);
        $pdo = $this->connection(false, PDO::ERRMODE_EXCEPTION);
        $pdo->exec("SET SESSION sql_mode = ''");
        self::assertTrue((new PdoLanguageSettingsRepository($pdo))->updateSortOrder($id, -1));
        $attempt = new PdoSafeMatchedMutationAttempt();
        try {
            $attempt->runByIdentity($pdo, self::plan(), $id, ['sort_order' => 7]);
            self::fail('The published API must not be assumed eligible in a non-strict session.');
        } catch (InvalidTransactionConfigurationException) {
            self::assertSame(MatchedMutationDispositionEnum::NoAccess, $attempt->settlement()?->disposition);
        }
        self::assertSame(-1, IntegrationDatabase::integer($pdo, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $id));
        self::assertFalse($pdo->inTransaction());
    }

    /**
     * Positive control on the published 1.2.0 guarded factory: the same valid raw update the historical control shows
     * refused by the strict-only attempt is accepted in a non-strict session. This proves valid updates with zero counted
     * diagnostics only; it is not strict equivalence and says nothing about other diagnostics.
     */
    public function test_guarded_non_strict_factory_accepts_the_valid_update_the_strict_only_attempt_refuses(): void
    {
        $factoryName = 'withGuardedNonStrict';
        if (version_compare((string) InstalledVersions::getVersion('maatify/php-persistence'), '1.2.0', '<')) {
            // The declared floor is ^1.1: there the factory must be absent, so this control is not applicable (no skip).
            self::assertFalse((new \ReflectionClass(PdoSafeMatchedMutationAttempt::class))->hasMethod($factoryName));

            return;
        }

        $id = $this->addLanguage('Guarded', 'qg');
        $this->addSettings($id);
        $pdo = $this->connection(false, PDO::ERRMODE_EXCEPTION);
        $pdo->exec("SET SESSION sql_mode = ''");

        // The factory is resolved by name: it does not exist at the ^1.1 floor, which static analysis must still accept.
        $attempt = (new \ReflectionClass(PdoSafeMatchedMutationAttempt::class))->getMethod($factoryName)->invoke(null);
        self::assertInstanceOf(PdoSafeMatchedMutationAttempt::class, $attempt);

        self::assertTrue($attempt->runByIdentity($pdo, self::plan(), $id, ['sort_order' => -1]));
        self::assertSame(MatchedMutationDispositionEnum::IdleConfirmed, $attempt->settlement()?->disposition);
        self::assertSame(-1, IntegrationDatabase::integer($this->pdo, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $id));
        self::assertFalse($pdo->inTransaction());
    }

    private function connection(bool $foundRows, int $mode): PDO
    {
        return new PDO((string) getenv('LANGUAGE_CORE_INTEGRATION_DB_DSN'), (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_USER'), (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => $mode,
            Mysql::ATTR_FOUND_ROWS => $foundRows,
            Mysql::ATTR_MULTI_STATEMENTS => false,
        ]);
    }

    private static function plan(): SafeMatchedIdentityMutationPlan
    {
        return new SafeMatchedIdentityMutationPlan(IntegrationDatabase::databaseName(), 'maa_language_core_language_settings', ['language_id' => MatchedMutationIdentityDomain::integer('0', '4294967295')], ['sort_order']);
    }
}
