<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Repository\Pdo\LanguageCoreMatchedMutations;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use Maatify\LanguageCore\Tests\Integration\Support\RetainedRootGuard;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use PDO;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Runtime GREEN for #1 on the real database: the eight matched updates through the shared persistence owner, on
 * qualified connections, in every applicable PDO error mode, with and without FOUND_ROWS, in strict and guarded
 * non-strict sessions, in autocommit and inside the Host's root under READ COMMITTED and REPEATABLE READ. The former
 * RED (a competing insert between a zero-row UPDATE and its existence read) is kept as a historical diagnostic.
 */
final class MatchedMutationRuntimeIntegrationTest extends MariaDbTestCase
{
    /** Outside the unsigned INT domain: 2^32 only where PHP_INT_SIZE allows it (never a float literal on 32-bit). */
    private const OUTSIDE = [PHP_INT_MAX, -1, 9999999];

    /** @return iterable<string, array{bool, int, string, string}> */
    public static function connections(): iterable
    {
        foreach ([false, true] as $foundRows) {
            foreach ([PDO::ERRMODE_EXCEPTION, PDO::ERRMODE_SILENT, PDO::ERRMODE_WARNING] as $mode) {
                foreach (['STRICT_ALL_TABLES', ''] as $sqlMode) {
                    foreach (['autocommit', 'READ COMMITTED', 'REPEATABLE READ'] as $context) {
                        yield ((int) $foundRows) . '-' . $mode . '-' . ($sqlMode === '' ? 'non-strict' : 'strict') . '-' . $context => [$foundRows, $mode, $sqlMode, $context];
                    }
                }
            }
        }
    }

    #[DataProvider('connections')]
    public function test_all_eight_matched_updates_report_the_target_and_store_the_values(bool $foundRows, int $mode, string $sqlMode, string $context): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $other = $this->addLanguage('Other', 'ot');
        $this->addSettings($id);
        $pdo = $this->connection($foundRows, $mode, $sqlMode);
        $this->guard->register($pdo);
        $languages = new PdoLanguageRepository($pdo);
        $settings = new PdoLanguageSettingsRepository($pdo);

        $work = function () use ($languages, $settings, $id, $other): void {
            // changed
            self::assertTrue($settings->updateSortOrder($id, 7));
            self::assertTrue($settings->updateDirection($id, TextDirectionEnum::Rtl));
            self::assertTrue($settings->updateIcon($id, 'flag'));
            self::assertTrue($languages->setActive($id, false));
            self::assertTrue($languages->updateName($id, 'Renamed'));
            self::assertTrue($languages->updateCode($id, 'rn'));
            self::assertTrue($languages->linkFallbackUnlessCycle($id, $other));
            // no-op: the same values again are still a match
            self::assertTrue($settings->updateSortOrder($id, 7));
            self::assertTrue($settings->updateIcon($id, 'flag'));
            self::assertTrue($languages->setActive($id, false));
            self::assertTrue($languages->updateName($id, 'Renamed'));
            self::assertTrue($languages->linkFallbackUnlessCycle($id, $other));
            self::assertTrue($languages->clearFallbackLanguage($id));
            self::assertTrue($languages->clearFallbackLanguage($id), 'clearing a cleared link is a no-op match');
            // missing, zero and outside the unsigned INT column: false, nothing written, no UPDATE sent
            $outside = PHP_INT_SIZE >= 8 ? [0, 4294967296, ...self::OUTSIDE] : [0, ...self::OUTSIDE];
            foreach ($outside as $absent) {
                self::assertFalse($settings->updateSortOrder($absent, 1));
                self::assertFalse($settings->updateDirection($absent, TextDirectionEnum::Ltr));
                self::assertFalse($settings->updateIcon($absent, null));
                self::assertFalse($languages->setActive($absent, true));
                self::assertFalse($languages->updateName($absent, 'Nobody'));
                self::assertFalse($languages->updateCode($absent, 'nb'));
                self::assertFalse($languages->clearFallbackLanguage($absent));
            }
            self::assertFalse($languages->linkFallbackUnlessCycle(9999999, $other));
            // a cycle is refused (null) and nothing is written
            self::assertTrue($languages->linkFallbackUnlessCycle($id, $other));
            self::assertNull($languages->linkFallbackUnlessCycle($other, $id));
            self::assertTrue($languages->clearFallbackLanguage($id));
        };

        $observer = $this->pdo;
        if ($context === 'autocommit') {
            $work();
        } else {
            $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL ' . $context);
            $root = LanguageCoreMatchedMutations::for($pdo)->owner()->newTransaction();
            $this->guard->run($root, function () use ($work, $observer, $id): void {
                $work();
                // pending inside the root: another connection does not see it before the root's commit
                self::assertSame(0, IntegrationDatabase::integer($observer, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $id));
            });
            $handback = $root->settlement();
            self::assertSame(TransactionAttemptHostActionEnum::None, $handback?->hostAction, 'the retained root handed the connection back');
            self::assertSame(TransactionAttemptTransactionOutcomeEnum::Committed, $handback->transactionOutcome);
        }

        self::assertSame(7, IntegrationDatabase::integer($observer, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $id));
        self::assertSame('rtl', IntegrationDatabase::scalar($observer, 'SELECT direction FROM maa_language_core_language_settings WHERE language_id = ' . $id));
        self::assertSame('flag', IntegrationDatabase::scalar($observer, 'SELECT icon FROM maa_language_core_language_settings WHERE language_id = ' . $id));
        self::assertSame('Renamed', IntegrationDatabase::scalar($observer, 'SELECT name FROM maa_language_core_languages WHERE id = ' . $id));
        self::assertSame('rn', IntegrationDatabase::scalar($observer, 'SELECT code FROM maa_language_core_languages WHERE id = ' . $id));
        self::assertSame(0, IntegrationDatabase::integer($observer, 'SELECT is_active FROM maa_language_core_languages WHERE id = ' . $id));
        self::assertNull(IntegrationDatabase::scalar($observer, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $id));
        self::assertSame(0, IntegrationDatabase::integer($observer, 'SELECT COUNT(*) FROM maa_language_core_languages WHERE name = \'Nobody\''));
        self::assertFalse($pdo->inTransaction());
    }

    #[DataProvider('modes')]
    public function test_a_root_rollback_discards_pending_matched_updates_and_keeps_the_exact_first_failure(int $mode): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $this->addSettings($id, sortOrder: 3);
        $pdo = $this->connection(false, $mode, 'STRICT_ALL_TABLES');
        $this->guard->register($pdo);
        $settings = new PdoLanguageSettingsRepository($pdo);
        $failure = new \RuntimeException('business rule');

        $root = LanguageCoreMatchedMutations::for($pdo)->owner()->newTransaction();
        try {
            $this->guard->run($root, static function () use ($settings, $id, $failure): void {
                self::assertTrue($settings->updateSortOrder($id, 9), 'the matched update is performed before the failure');

                throw $failure;
            });
        } catch (\RuntimeException $caught) {
            self::assertSame($failure, $caught, 'the exact first failure escapes');
        }

        // The root's own receipt, not the absence of an exception, says the connection is handed back.
        $receipt = $root->failureOf($failure);
        self::assertSame(TransactionAttemptHostActionEnum::None, $receipt?->hostAction);
        self::assertSame(TransactionAttemptTransactionOutcomeEnum::RolledBack, $receipt->transactionOutcome);
        self::assertSame(3, IntegrationDatabase::integer($this->pdo, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $id));
        self::assertFalse($pdo->inTransaction());
        self::assertTrue($settings->updateSortOrder($id, 4), 'the connection is usable after a confirmed rollback');
    }

    /** @return iterable<string, array{int}> */
    public static function modes(): iterable
    {
        yield 'exception' => [PDO::ERRMODE_EXCEPTION];
        yield 'silent' => [PDO::ERRMODE_SILENT];
        yield 'warning' => [PDO::ERRMODE_WARNING];
    }

    public function test_a_raw_transaction_of_the_caller_is_refused_before_any_write_and_stays_the_callers(): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $this->addSettings($id, sortOrder: 3);
        $pdo = $this->connection(false, PDO::ERRMODE_EXCEPTION, 'STRICT_ALL_TABLES');
        $settings = new PdoLanguageSettingsRepository($pdo);

        $pdo->beginTransaction();
        $sent = $this->statementCount($pdo);
        try {
            $settings->updateSortOrder($id, 9);
            self::fail('A matched update must not join or take over a raw caller transaction.');
        } catch (InvalidTransactionConfigurationException) {
            self::assertTrue($pdo->inTransaction(), 'the transaction is untouched and still the caller\'s');
            self::assertLessThanOrEqual($sent + 3, $this->statementCount($pdo), 'on a cold connection nothing but the persistence library\'s own admission probes (two statements) plus this counter read reached the server: no discovery, lookup or write of this package');
        }
        $pdo->rollBack();

        self::assertSame(3, IntegrationDatabase::integer($this->pdo, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $id));
    }

    /** The server's count of received statements; reading it adds exactly one. */
    /** The statements sent by ONE session (its own counter, not the server-wide one that other sessions can move). */
    private function statementCount(PDO $session): int
    {
        $statement = $session->query("SHOW SESSION STATUS LIKE 'Questions'");
        self::assertNotFalse($statement);
        $row = $statement->fetch(PDO::FETCH_NUM);
        self::assertIsArray($row);

        return is_scalar($row[1]) ? (int) $row[1] : 0;
    }

    private RetainedRootGuard $guard;

    protected function setUp(): void
    {
        // Before the parent setup: a throw after it claimed schema ownership must still find an initialized guard.
        $this->guard = new RetainedRootGuard();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        // The retained roots' authentic receipts decide: after an unconfirmed handback the workload sessions are ended and
        // confirmed gone before the destructive cleanup, else it is skipped (left to the disposable-instance orchestration).
        if ($this->ownsSchema() && !$this->guard->cleanupPermitted()) {
            return;
        }

        parent::tearDown();
    }

    private function connection(bool $foundRows, int $mode, string $sqlMode): PDO
    {
        $pdo = new PDO(
            (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_DSN'),
            (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_USER'),
            (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => $mode, Mysql::ATTR_FOUND_ROWS => $foundRows, Mysql::ATTR_MULTI_STATEMENTS => false],
        );
        $pdo->exec('SET SESSION sql_mode = ' . $pdo->quote($sqlMode));

        return $pdo;
    }
}
