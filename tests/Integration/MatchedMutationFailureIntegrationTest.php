<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Exception\LanguageAlreadyExistsException;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Repository\Pdo\LanguageCoreMatchedMutations;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use PDO;
use PDOException;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Failure provenance, settlement and retirement of the matched updates on the real database (DEC-014): the genuine
 * first failure, the persistence exception as the previous cause, a duplicate code only when verified, and a stopped
 * connection that nothing releases, rolls back or reuses.
 */
final class MatchedMutationFailureIntegrationTest extends MariaDbTestCase
{
    private const LOCK = "CONCAT('maatify_language_core_fallback:', MD5(COALESCE(DATABASE(), '')))";

    /** @return iterable<string, array{int}> */
    public static function modes(): iterable
    {
        yield 'exception' => [PDO::ERRMODE_EXCEPTION];
        yield 'silent' => [PDO::ERRMODE_SILENT];
        yield 'warning' => [PDO::ERRMODE_WARNING];
    }

    #[DataProvider('modes')]
    public function test_a_duplicate_code_is_reported_only_from_the_verified_evidence_and_leaves_the_connection_usable(int $mode): void
    {
        $this->addLanguage('First', 'aa');
        $second = $this->addLanguage('Second', 'bb');
        $pdo = $this->connection($mode);
        $repository = new PdoLanguageRepository($pdo);

        $failure = $this->capture(static fn(): bool => $repository->updateCode($second, 'aa'), LanguageAlreadyExistsException::class);

        $cause = $failure->getPrevious();
        if ($mode === PDO::ERRMODE_EXCEPTION) {
            self::assertInstanceOf(PDOException::class, $cause, 'the genuine first PDOException is the cause');
            self::assertSame(1062, IntegrationDatabase::driverCode($cause));
        } else {
            self::assertInstanceOf(MatchedMutationExecutionException::class, $cause, 'the persistence exception is the cause; no PDOException is invented');
        }
        $settlement = LanguageCoreMatchedMutations::for($pdo)->lastFailureSettlement();
        self::assertSame(MatchedMutationDispositionEnum::IdleConfirmed, $settlement?->disposition);
        self::assertFalse(LanguageCoreMatchedMutations::for($pdo)->isRetired());
        self::assertSame('bb', IntegrationDatabase::scalar($this->pdo, 'SELECT code FROM maa_language_core_languages WHERE id = ' . $second));
        self::assertTrue($repository->updateCode($second, 'cc'), 'the connection is usable after the confirmed rollback');
    }

    #[DataProvider('modes')]
    public function test_a_failed_fallback_write_is_cleaned_up_once_by_the_qualified_cleanup_and_the_connection_is_retired(int $mode): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $pdo = $this->connection($mode);
        $repository = new PdoLanguageRepository($pdo);

        $failure = $this->capture(static fn(): ?bool => $repository->linkFallbackUnlessCycle($id, 5000000), $mode === PDO::ERRMODE_EXCEPTION ? PDOException::class : LanguageStorageException::class);

        if ($mode === PDO::ERRMODE_EXCEPTION) {
            self::assertInstanceOf(PDOException::class, $failure);
            self::assertSame(1452, IntegrationDatabase::driverCode($failure), 'the genuine first PDOException, never a duplicate code');
        } else {
            self::assertInstanceOf(MatchedMutationExecutionException::class, $failure->getPrevious());
        }
        $gate = LanguageCoreMatchedMutations::for($pdo);
        self::assertNotNull($gate->lastFailureSettlement(), 'the receipt reaches the Host');
        self::assertTrue($gate->isRetired(), 'the composite stop retires the connection');
        self::assertSame(1, $this->isFreeLock(), 'the persistence library qualified the cleanup (the update\'s own first failure with a confirmed idle end): the lock was released once');

        $this->capture(static fn(): bool => (new PdoLanguageSettingsRepository($pdo))->updateSortOrder(1, 1), InvalidTransactionConfigurationException::class);
        self::assertSame(0, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings'));
    }

    public function test_the_named_lock_is_released_after_every_normal_result(): void
    {
        $a = $this->addLanguage('A', 'a');
        $b = $this->addLanguage('B', 'b');
        $c = $this->addLanguage('C', 'c');
        $pdo = $this->connection(PDO::ERRMODE_EXCEPTION);
        $repository = new PdoLanguageRepository($pdo);

        self::assertTrue($repository->linkFallbackUnlessCycle($a, $b));
        self::assertSame(1, $this->isFreeLock());
        self::assertTrue($repository->linkFallbackUnlessCycle($b, $c));
        self::assertNull($repository->linkFallbackUnlessCycle($c, $a), 'the cycle is refused');
        self::assertSame(1, $this->isFreeLock());
        self::assertFalse($repository->linkFallbackUnlessCycle(9999999, $a), 'a missing language');
        self::assertSame(1, $this->isFreeLock());
        self::assertNull(IntegrationDatabase::scalar($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $c), 'nothing was written for the cycle');
    }

    public function test_the_fallback_link_inside_the_root_is_pending_until_the_commit_and_undone_by_the_rollback(): void
    {
        $a = $this->addLanguage('A', 'a');
        $b = $this->addLanguage('B', 'b');
        $pdo = $this->connection(PDO::ERRMODE_EXCEPTION);
        $repository = new PdoLanguageRepository($pdo);
        $owner = LanguageCoreMatchedMutations::for($pdo)->owner();

        $owner->newTransaction()->run(function () use ($repository, $a, $b): void {
            self::assertTrue($repository->linkFallbackUnlessCycle($a, $b));
            self::assertNull(IntegrationDatabase::scalar($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $a), 'pending inside the root');
            self::assertSame(1, $this->isFreeLock(), 'the lock is released inside the root as soon as the scope ends');
        });
        self::assertSame($b, IntegrationDatabase::integer($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $a));

        try {
            $owner->newTransaction()->run(function () use ($repository, $a): void {
                if ($repository->clearFallbackLanguage($a)) {
                    throw new \RuntimeException('rollback');
                }
            });
            self::fail('The root rethrows.');
        } catch (\RuntimeException) {
            self::assertSame($b, IntegrationDatabase::integer($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $a), 'the rollback undid the pending write');
        }
    }

    /**
     * @param callable(): mixed $call
     * @param class-string<\Throwable> $expected
     */
    private function capture(callable $call, string $expected): \Throwable
    {
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            $call();
        } catch (\Throwable $failure) {
            self::assertInstanceOf($expected, $failure);

            return $failure;
        } finally {
            restore_error_handler();
        }

        self::fail('Expected ' . $expected);
    }

    private function isFreeLock(): int
    {
        $observer = IntegrationDatabase::another();

        return IntegrationDatabase::integer($observer, 'SELECT IS_FREE_LOCK(' . self::LOCK . ')');
    }

    private function connection(int $mode): PDO
    {
        return new PDO(
            (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_DSN'),
            (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_USER'),
            (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => $mode, Mysql::ATTR_MULTI_STATEMENTS => false],
        );
    }
}
