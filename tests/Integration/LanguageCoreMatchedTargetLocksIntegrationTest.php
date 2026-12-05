<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use PDO;
use PDOException;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;

/**
 * What the matched-target proof locks, with two real connections. For an id that does not exist, an update inside a
 * `REPEATABLE READ` transaction locks the gap around that id (with or without the locking read that follows it), which
 * blocks a concurrent insert into the gap until the transaction ends; for an existing row the update locks only that
 * row. The Package Reference documents this, so the behaviour is asserted here rather than assumed.
 */
final class LanguageCoreMatchedTargetLocksIntegrationTest extends MariaDbTestCase
{
    private const EXISTING_ID = 9701;
    private const MISSING_ID = 9709000;
    private const INSERTED_ID = 9709001;
    private const OTHER_EXISTING_ID = 9702;

    private PDO $setup;
    private PDO $transactional;
    private PDO $competitor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setup = $this->pdo;
        $this->removeFixture();
        $this->setup->exec('INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (' . self::EXISTING_ID . ", 'ZX Lock A', 'zxl', 1), (" . self::OTHER_EXISTING_ID . ", 'ZX Lock B', 'zxm', 1)");
        $this->transactional = $this->connection();
        $this->transactional->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->competitor = $this->connection();
        $this->competitor->exec('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function tearDown(): void
    {
        if (!$this->ownsSchema()) {
            return;
        }

        if (isset($this->transactional) && $this->transactional->inTransaction()) {
            $this->transactional->rollBack();
        }
        if (isset($this->setup)) {
            $this->removeFixture();
        }

        parent::tearDown();
    }

    public function test_a_missing_target_locks_the_gap_and_blocks_a_concurrent_insert_until_the_transaction_ends(): void
    {
        $this->transactional->beginTransaction();

        self::assertFalse((new PdoLanguageRepository($this->transactional))->updateName(self::MISSING_ID, 'Nobody'));
        self::assertSame(1205, $this->insertOnCompetitor(), 'the concurrent insert into the gap must wait (lock wait timeout)');

        $this->transactional->rollBack();

        self::assertNull($this->insertOnCompetitor(), 'once the transaction has ended the insert goes through');
    }

    public function test_an_existing_unchanged_target_locks_only_its_row_not_the_gap(): void
    {
        $this->transactional->beginTransaction();

        self::assertTrue((new PdoLanguageRepository($this->transactional))->updateName(self::EXISTING_ID, 'ZX Lock A'));
        self::assertNull($this->insertOnCompetitor(), 'a new row far from the locked one is not blocked');
        self::assertSame(1205, $this->updateOnCompetitor(self::EXISTING_ID), 'the matched row itself stays locked');
        self::assertNull($this->updateOnCompetitor(self::OTHER_EXISTING_ID), 'a different existing row is not locked');
    }

    /** @return int|null the driver error code, or null when the statement succeeded */
    private function insertOnCompetitor(): ?int
    {
        try {
            $this->competitor->exec('INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (' . self::INSERTED_ID . ", 'ZX Lock C', 'zxn', 1)");
            $this->competitor->exec('DELETE FROM maa_language_core_languages WHERE id = ' . self::INSERTED_ID);

            return null;
        } catch (PDOException $e) {
            return IntegrationDatabase::driverCode($e);
        }
    }

    private function updateOnCompetitor(int $id): ?int
    {
        try {
            $this->competitor->exec("UPDATE maa_language_core_languages SET name = 'Changed' WHERE id = " . $id);

            return null;
        } catch (PDOException $e) {
            return IntegrationDatabase::driverCode($e);
        }
    }

    private function connection(): PDO
    {
        return IntegrationDatabase::another();
    }

    private function removeFixture(): void
    {
        $this->setup->exec('DELETE FROM maa_language_core_languages WHERE id IN (' . self::EXISTING_ID . ', ' . self::OTHER_EXISTING_ID . ', ' . self::INSERTED_ID . ") OR code IN ('zxl', 'zxm', 'zxn')");
    }
}
