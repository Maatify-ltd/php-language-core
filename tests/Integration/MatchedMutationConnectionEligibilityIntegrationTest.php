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

/**
 * Evidence for #1 on persistence 1.2.0: connection shapes the repository accepts today (documented contract: "the
 * connection the Host supplies", the shapes of the package's own examples and Consumer harness included) that the
 * published guarded API refuses before it writes anything. Dependency qualification, not a fix.
 */
final class MatchedMutationConnectionEligibilityIntegrationTest extends MariaDbTestCase
{
    protected function setUp(): void
    {
        if (version_compare((string) InstalledVersions::getVersion('maatify/php-persistence'), '1.2.0', '<')) {
            self::markTestSkipped('Requires maatify/php-persistence 1.2.0 (withGuardedNonStrict); the declared floor is still ^1.1.');
        }

        parent::setUp();
    }

    /** @return iterable<string, array{array<int, mixed>, bool}> connection options and whether the guarded API admits them */
    public static function shapes(): iterable
    {
        yield 'multi-statements disabled (qualified shape)' => [[Mysql::ATTR_MULTI_STATEMENTS => false], true];
        yield 'driver defaults (the shape of the package examples and Consumer harness)' => [[], true];
        yield 'persistent connection' => [[Mysql::ATTR_MULTI_STATEMENTS => false, PDO::ATTR_PERSISTENT => true], false];
        yield 'explicit default statement class' => [[Mysql::ATTR_MULTI_STATEMENTS => false, PDO::ATTR_STATEMENT_CLASS => [\PDOStatement::class]], true];
        yield 'subclassed statement class' => [[Mysql::ATTR_MULTI_STATEMENTS => false, PDO::ATTR_STATEMENT_CLASS => [SubclassedStatement::class]], false];
    }

    /**
     * @param array<int, mixed> $options
     */
    #[DataProvider('shapes')]
    public function test_repository_accepts_every_shape_and_guarded_api_admission_is_recorded(array $options, bool $admitted): void
    {
        $id = $this->addLanguage('Eligibility', 'el');
        $this->addSettings($id);
        $pdo = $this->connection($options);

        self::assertTrue((new PdoLanguageSettingsRepository($pdo))->updateSortOrder($id, 4), 'the repository serves this connection today');

        $attempt = PdoSafeMatchedMutationAttempt::withGuardedNonStrict();
        try {
            self::assertTrue($attempt->runByIdentity($pdo, self::plan(), $id, ['sort_order' => 5]));
            self::assertTrue($admitted, 'the guarded API admitted a shape recorded as refused');
            self::assertSame(5, IntegrationDatabase::integer($pdo, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $id));
        } catch (InvalidTransactionConfigurationException) {
            self::assertFalse($admitted, 'the guarded API refused a shape recorded as admitted');
            self::assertSame(MatchedMutationDispositionEnum::NoAccess, $attempt->settlement()?->disposition);
            self::assertSame(4, IntegrationDatabase::integer($pdo, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $id));
        }
    }

    public function test_idle_session_with_autocommit_disabled_is_refused_by_the_guarded_api(): void
    {
        $id = $this->addLanguage('Eligibility', 'el');
        $this->addSettings($id);
        $pdo = $this->connection([Mysql::ATTR_MULTI_STATEMENTS => false]);
        $pdo->exec('SET SESSION autocommit = 0');

        self::assertTrue((new PdoLanguageSettingsRepository($pdo))->updateSortOrder($id, 4), 'the repository serves this connection today');
        $pdo->exec('ROLLBACK');

        $attempt = PdoSafeMatchedMutationAttempt::withGuardedNonStrict();
        try {
            $attempt->runByIdentity($pdo, self::plan(), $id, ['sort_order' => 5]);
            self::fail('An idle autocommit-off session is refused, never converted to an ownership mode.');
        } catch (InvalidTransactionConfigurationException) {
            self::assertSame(MatchedMutationDispositionEnum::NoAccess, $attempt->settlement()?->disposition);
        }
    }

    /**
     * @param array<int, mixed> $options
     */
    private function connection(array $options): PDO
    {
        return new PDO(
            (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_DSN'),
            (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_USER'),
            (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION] + $options,
        );
    }

    private static function plan(): SafeMatchedIdentityMutationPlan
    {
        return new SafeMatchedIdentityMutationPlan(IntegrationDatabase::databaseName(), 'maa_language_core_language_settings', ['language_id' => MatchedMutationIdentityDomain::integer('0', '4294967295')], ['sort_order']);
    }
}

/** A user statement class: legitimate for PDO, outside the exact class the shared API admits. */
final class SubclassedStatement extends \PDOStatement {}
