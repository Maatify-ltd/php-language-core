<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Exception\LanguageAlreadyExistsException;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use Maatify\LanguageCore\Tests\Integration\Support\RetainedRootGuard;
use PDO;
use PDOException;

/**
 * `PdoLanguageRepository` on a real MariaDB (Integration): the stored result of every operation, the unique code with
 * its collation, the self-referencing fallback key and its ON DELETE rule, and the result each update reports.
 */
final class PdoLanguageRepositoryIntegrationTest extends MariaDbTestCase
{
    private PdoLanguageRepository $repository;

    /** The server-side identity of the operation connection, known while it is healthy (never re-read from a failed one). */
    private int $workloadSession = 0;

    private RetainedRootGuard $guard;

    protected function setUp(): void
    {
        // Before the parent setup: a throw after it claimed schema ownership must still find an initialized guard.
        $this->guard = new RetainedRootGuard();
        parent::setUp();
        $this->repository = new PdoLanguageRepository($this->pdo);
        $this->workloadSession = IntegrationDatabase::integer($this->pdo, 'SELECT CONNECTION_ID()');
    }

    protected function tearDown(): void
    {
        // Conservative policy for the workloads of this class, success or failure: every registered session is disposed of
        // and its end affirmatively confirmed before the destructive inherited cleanup (which only ever uses the fixture
        // connection); if that cannot be established the cleanup is skipped and the instance is left to the orchestration.
        $this->guard->requireEndEvidence();
        if ($this->ownsSchema() && !$this->guard->cleanupPermitted()) {
            return;
        }

        parent::tearDown();
    }

    /** A dedicated workload connection (never the fixture connection), accounted for before it is used. */
    private function workload(): PDO
    {
        $pdo = IntegrationDatabase::another();
        $this->guard->register($pdo);

        return $pdo;
    }

    public function test_create_returns_the_new_id_and_the_row_reads_back_with_database_timestamps(): void
    {
        $id = $this->repository->create('English', 'en', true, null);

        $language = $this->repository->getById($id);
        self::assertNotNull($language);
        self::assertSame([$id, 'English', 'en', true, null, null], [$language->id, $language->name, $language->code, $language->isActive, $language->fallbackLanguageId, $language->updatedAt]);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $language->createdAt);
        self::assertNull($language->icon, 'the identity read joins no settings');
        self::assertNull($language->direction);
        self::assertSame($id + 1, $this->repository->create('French', 'fr', false, $id));
    }

    public function test_create_stores_an_inactive_language_and_a_fallback_link(): void
    {
        $base = $this->repository->create('Arabic', 'ar', true, null);
        $id = $this->repository->create('Arabic (EG)', 'ar-EG', false, $base);

        $language = $this->repository->getById($id);
        self::assertNotNull($language);
        self::assertFalse($language->isActive);
        self::assertSame($base, $language->fallbackLanguageId);
    }

    public function test_a_taken_code_is_a_duplicate_in_any_case_and_inserts_nothing(): void
    {
        $this->repository->create('English', 'en', true, null);

        foreach (['en', 'EN', 'En'] as $code) {
            try {
                $this->repository->create('Other', $code, true, null);
                self::fail('Expected LanguageAlreadyExistsException for ' . $code);
            } catch (LanguageAlreadyExistsException) {
                self::assertSame(1, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'));
            }
        }
    }

    public function test_a_fallback_to_a_missing_language_is_the_connections_foreign_key_error_not_a_duplicate(): void
    {
        try {
            $this->repository->create('Orphan', 'or', true, 999);
            self::fail('Expected a foreign key PDOException.');
        } catch (PDOException $e) {
            self::assertSame(1452, IntegrationDatabase::driverCode($e));
            self::assertSame(0, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'));
        }
    }

    public function test_get_by_code_follows_the_column_collation_and_returns_the_stored_code(): void
    {
        $this->repository->create('English', 'en-GB', true, null);

        self::assertSame('en-GB', $this->repository->getByCode('EN-gb')?->code);
        self::assertNull($this->repository->getByCode('en'));
        self::assertNull($this->repository->getByCode(''));
    }

    public function test_get_by_id_finds_nothing_for_an_unknown_or_impossible_id(): void
    {
        $this->repository->create('English', 'en', true, null);

        self::assertNull($this->repository->getById(999));
        self::assertNull($this->repository->getById(0));
        self::assertNull($this->repository->getById(-1));
    }

    public function test_get_by_id_for_update_reads_the_row_and_holds_its_lock_inside_a_transaction(): void
    {
        $id = $this->repository->create('English', 'en', true, null);
        $other = IntegrationDatabase::another();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $this->pdo->beginTransaction();
        try {
            self::assertSame($id, $this->repository->getByIdForUpdate($id)?->id);
            self::assertNull($this->repository->getByIdForUpdate(999));

            try {
                $other->exec("UPDATE maa_language_core_languages SET name = 'Blocked' WHERE id = " . $id);
                self::fail('The row must be locked by the transaction.');
            } catch (PDOException $e) {
                self::assertSame(1205, IntegrationDatabase::driverCode($e), 'lock wait timeout');
            }
        } finally {
            $this->pdo->rollBack();
        }

        self::assertSame('English', $this->repository->getById($id)?->name);
    }

    public function test_get_by_code_for_update_reads_the_same_row_as_get_by_code_and_holds_its_lock_inside_the_callers_transaction(): void
    {
        $id = $this->repository->create('English', 'en-GB', true, null);
        $other = IntegrationDatabase::another();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $this->pdo->beginTransaction();
        try {
            $locked = $this->repository->getByCodeForUpdate('EN-gb');
            self::assertNotNull($locked);
            self::assertEquals($this->repository->getByCode('en-GB'), $locked, 'same identity row and mapping as getByCode');
            self::assertSame('en-GB', $locked->code, 'the stored spelling');
            self::assertNull($this->repository->getByCodeForUpdate('en'));
            self::assertNull($this->repository->getByCodeForUpdate(''));
            self::assertTrue($this->pdo->inTransaction(), 'the caller still owns its transaction');

            try {
                $other->exec("UPDATE maa_language_core_languages SET name = 'Blocked' WHERE id = " . $id);
                self::fail('The row must be locked by the caller\'s transaction.');
            } catch (PDOException $e) {
                self::assertSame(1205, IntegrationDatabase::driverCode($e), 'lock wait timeout');
            }
        } finally {
            $this->pdo->rollBack();
        }

        $other->exec("UPDATE maa_language_core_languages SET name = 'Free' WHERE id = " . $id);
        self::assertSame('Free', $this->repository->getById($id)?->name, 'the lock ended with the caller\'s rollback');
    }

    public function test_list_all_returns_every_language_by_id_and_an_empty_collection_when_there_is_none(): void
    {
        self::assertTrue($this->repository->listAll()->isEmpty());

        $first = $this->repository->create('B', 'b', true, null);
        $second = $this->repository->create('A', 'a', false, null);

        self::assertSame([$first, $second], array_map(static fn($l): int => $l->id, $this->repository->listAll()->items));
    }

    public function test_updates_change_one_column_each_and_report_that_the_target_matched(): void
    {
        $base = $this->repository->create('Arabic', 'ar', true, null);
        $id = $this->repository->create('Old', 'old', true, null);

        self::assertTrue($this->repository->setActive($id, false));
        self::assertTrue($this->repository->linkFallbackUnlessCycle($id, $base));
        self::assertTrue($this->repository->updateName($id, 'New'));
        self::assertTrue($this->repository->updateCode($id, 'new'));

        $language = $this->repository->getById($id);
        self::assertNotNull($language);
        self::assertSame(['New', 'new', false, $base], [$language->name, $language->code, $language->isActive, $language->fallbackLanguageId]);
        self::assertNotNull($language->updatedAt, 'the database stamps the first update');

        self::assertTrue($this->repository->clearFallbackLanguage($id));
        self::assertNull($this->repository->getById($id)?->fallbackLanguageId);
    }

    public function test_an_update_that_changes_nothing_still_reports_a_match_and_a_missing_id_reports_none(): void
    {
        $id = $this->repository->create('English', 'en', true, null);

        self::assertTrue($this->repository->setActive($id, true), 'same value: the row matched');
        self::assertTrue($this->repository->updateName($id, 'English'));
        self::assertTrue($this->repository->clearFallbackLanguage($id), 'already clear');
        self::assertNull($this->repository->getById($id)?->updatedAt, 'nothing changed, so the database did not stamp an update');

        self::assertFalse($this->repository->setActive(999, false));
        self::assertFalse($this->repository->linkFallbackUnlessCycle(999, 1));
        self::assertFallbackLockIsFree('a missing target still releases the lock');
        self::assertNotNull($this->repository->getById($id), 'the same connection can still work after the missing target');
        self::assertFalse($this->repository->clearFallbackLanguage(999));
        self::assertFalse($this->repository->updateName(999, 'X'));
        self::assertFalse($this->repository->updateCode(999, 'x'));
    }

    public function test_changing_a_code_to_one_another_language_owns_is_a_duplicate_and_changes_nothing(): void
    {
        $this->repository->create('English', 'en', true, null);
        $other = $this->repository->create('French', 'fr', true, null);

        try {
            $this->repository->updateCode($other, 'EN');
            self::fail('Expected LanguageAlreadyExistsException.');
        } catch (LanguageAlreadyExistsException) {
            self::assertSame('fr', $this->repository->getById($other)?->code);
        }
    }

    public function test_pointing_a_fallback_at_a_missing_language_is_the_foreign_key_error(): void
    {
        $id = $this->repository->create('English', 'en', true, null);
        // The failing operation runs on its own accounted workload connection: the fixture connection used by the inherited
        // cleanup is never exposed to it, whatever happens in this test.
        $failing = $this->workload();
        $failedSession = IntegrationDatabase::integer($failing, 'SELECT CONNECTION_ID()');

        try {
            (new PdoLanguageRepository($failing))->linkFallbackUnlessCycle($id, 999);
            self::fail('Expected a foreign key PDOException.');
        } catch (PDOException $e) {
            self::assertSame(1452, IntegrationDatabase::driverCode($e));
        }
        // Nothing is sent on the failed connection. An independent observer proves, with the session identity known
        // beforehand, that the session is still open and that the named lock is free.
        $this->assertFallbackLockIsFreeFromIndependentConnection($failedSession, 'a failed write still released the named lock while its connection was open');

        $base = $this->repository->create('Base', 'base', true, null);
        $fresh = new PdoLanguageRepository($this->workload());
        self::assertTrue($fresh->linkFallbackUnlessCycle($id, $base), 'a fresh connection performs the next write; the uncertain one is not reused');
        self::assertSame($base, $this->repository->getById($id)?->fallbackLanguageId);
    }

    public function test_the_only_public_way_to_change_the_link_of_an_existing_language_refuses_a_cycle_and_the_unguarded_setter_is_gone(): void
    {
        self::assertFalse(method_exists(\Maatify\LanguageCore\Repository\LanguageRepositoryInterface::class, 'setFallbackLanguage'));
        self::assertFalse((new \ReflectionClass($this->repository))->hasMethod('setFallbackLanguage'), 'no way to change the link of an existing row without the cycle check, public or not');

        $a = $this->repository->create('A', 'aa', true, null);
        $b = $this->repository->create('B', 'bb', true, null);

        self::assertTrue($this->repository->linkFallbackUnlessCycle($a, $b));
        self::assertNull($this->repository->linkFallbackUnlessCycle($b, $a), 'a to b to a is refused');
        self::assertNull($this->repository->linkFallbackUnlessCycle($a, $a), 'a language is not its own fallback');
        self::assertNull($this->repository->getById($b)?->fallbackLanguageId, 'nothing was written');
        $this->assertFallbackLockIsFree('a refused cycle still releases the lock');
        $third = $this->repository->create('Third', 'third', true, null);
        self::assertTrue($this->repository->linkFallbackUnlessCycle($b, $third), 'the same connection can still work after the refusal');
        self::assertSame($third, $this->repository->getById($b)?->fallbackLanguageId);
    }

    public function test_a_preexisting_lock_on_the_same_connection_survives_the_change_and_is_not_claimed_as_free(): void
    {
        $base = $this->repository->create('Base', 'base', true, null);
        $id = $this->repository->create('Child', 'child', true, null);
        $name = "CONCAT('maatify_language_core_fallback:', MD5(COALESCE(DATABASE(), '')))";
        // The lock holder is an accounted workload connection: if an assertion fails, its session is disposed of and its end
        // confirmed before any destructive cleanup (no blind release in a finally).
        $holder = $this->workload();
        $repository = new PdoLanguageRepository($holder);
        self::assertSame(1, IntegrationDatabase::integer($holder, 'SELECT GET_LOCK(' . $name . ', 0)'));

        self::assertTrue($repository->linkFallbackUnlessCycle($id, $base));
        self::assertSame($base, $this->repository->getById($id)?->fallbackLanguageId);

        $other = IntegrationDatabase::another();
        self::assertSame(0, IntegrationDatabase::integer($other, 'SELECT IS_FREE_LOCK(' . $name . ')'), 'the caller still owns its earlier acquisition');
        self::assertSame(1, IntegrationDatabase::integer($holder, 'SELECT RELEASE_LOCK(' . $name . ')'), 'only the acquisition of the call was released');
        self::assertSame(1, IntegrationDatabase::integer($other, 'SELECT IS_FREE_LOCK(' . $name . ')'));
    }

    public function test_deleting_a_language_clears_the_fallback_of_the_languages_that_pointed_at_it(): void
    {
        $base = $this->repository->create('Arabic', 'ar', true, null);
        $regional = $this->repository->create('Arabic (EG)', 'ar-EG', true, $base);

        $this->pdo->exec('DELETE FROM maa_language_core_languages WHERE id = ' . $base);

        $remaining = $this->repository->getById($regional);
        self::assertNotNull($remaining, 'ON DELETE SET NULL keeps the child');
        self::assertNull($remaining->fallbackLanguageId);
    }

    private function assertFallbackLockIsFree(string $message): void
    {
        $this->assertFallbackLockIsFreeFromIndependentConnection($this->workloadSession, $message);
    }

    /**
     * Observe the named lock from a second connection while the connection used by the operation is still alive, so
     * `IS_FREE_LOCK` cannot pass merely because that connection was closed. The observer is then discarded.
     */
    private function assertFallbackLockIsFreeFromIndependentConnection(int $workSession, string $message): void
    {
        $name = "CONCAT('maatify_language_core_fallback:', MD5(COALESCE(DATABASE(), '')))";
        $observer = IntegrationDatabase::another();
        try {
            self::assertSame(1, IntegrationDatabase::integer($observer, 'SELECT COUNT(*) FROM information_schema.processlist WHERE id = ' . $workSession), 'the operation session is still open during the observation (read by the observer, nothing is sent on the operation connection)');
            self::assertSame(1, IntegrationDatabase::integer($observer, 'SELECT IS_FREE_LOCK(' . $name . ')'), $message);
        } finally {
            unset($observer);
        }
    }
}
