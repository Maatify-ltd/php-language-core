<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Repository\Pdo\LanguageCoreMatchedMutations;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use PDO;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;

/**
 * Matched-target proof under a `REPEATABLE READ` snapshot, with two real connections. Connection A opens a
 * transaction and reads the language, so its snapshot holds the row; connection B then deletes the row and commits.
 * An update on A changes no row either way, and the package must tell the missing row (B deleted it) from an existing
 * unchanged one by reading the latest committed state, not A's snapshot.
 */
final class LanguageCoreMatchedTargetConcurrencyIntegrationTest extends MariaDbTestCase
{
    private const LANGUAGE_ID = 9201;
    private const CODE = 'zxs';
    private const NAME = 'ZX Snapshot';

    private PDO $connectionA;
    private PDO $connectionB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connectionB = $this->pdo;
        $this->connectionA = IntegrationDatabase::another();
        $this->connectionA->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        try {
            // MariaDB 11.8 raises error 1020 instead of reading a changed row; the stale-read case needs it off.
            $this->connectionA->exec('SET SESSION innodb_snapshot_isolation = OFF');
        } catch (\PDOException) {
            // Not a MariaDB with that variable: nothing to switch off.
        }

        $this->removeFixture();
        $this->connectionB->prepare('INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (?, ?, ?, 1)')->execute([self::LANGUAGE_ID, self::NAME, self::CODE]);
        $this->connectionB->prepare("INSERT INTO maa_language_core_language_settings (language_id, direction) VALUES (?, 'ltr')")->execute([self::LANGUAGE_ID]);
    }

    protected function tearDown(): void
    {
        if (!$this->ownsSchema()) {
            return;
        }

        if (isset($this->connectionA) && $this->connectionA->inTransaction()) {
            $this->connectionA->rollBack();
        }
        if (isset($this->connectionB)) {
            $this->removeFixture();
        }

        parent::tearDown();
    }

    public function test_a_language_deleted_by_another_transaction_is_reported_missing_not_matched(): void
    {
        $this->inRoot(function (): void {
            $this->snapshotRead('SELECT name FROM maa_language_core_languages WHERE id = ' . self::LANGUAGE_ID);
            $this->deleteLanguageOnOtherConnection();

            self::assertFalse((new PdoLanguageRepository($this->connectionA))->updateName(self::LANGUAGE_ID, self::NAME));
        });
    }

    public function test_a_settings_row_deleted_by_another_transaction_is_reported_missing_not_matched(): void
    {
        $this->inRoot(function (): void {
            $this->snapshotRead('SELECT direction FROM maa_language_core_language_settings WHERE language_id = ' . self::LANGUAGE_ID);
            $this->connectionB->exec('DELETE FROM maa_language_core_language_settings WHERE language_id = ' . self::LANGUAGE_ID);

            self::assertFalse((new PdoLanguageSettingsRepository($this->connectionA))->updateIcon(self::LANGUAGE_ID, null));
        });
    }

    public function test_an_existing_unchanged_language_is_still_a_match_inside_the_snapshot_transaction(): void
    {
        $this->inRoot(function (): void {
            $this->snapshotRead('SELECT name FROM maa_language_core_languages WHERE id = ' . self::LANGUAGE_ID);

            self::assertTrue((new PdoLanguageRepository($this->connectionA))->updateName(self::LANGUAGE_ID, self::NAME));
            self::assertTrue((new PdoLanguageSettingsRepository($this->connectionA))->updateIcon(self::LANGUAGE_ID, null));
        });
    }

    /** The Host's root: the transaction is opened by the shared owner (a raw caller transaction is refused). */
    private function inRoot(callable $work): void
    {
        LanguageCoreMatchedMutations::for($this->connectionA)->owner()->newTransaction()->run($work);
    }

    private function snapshotRead(string $sql): void
    {
        $statement = $this->connectionA->query($sql);
        self::assertNotFalse($statement);
        self::assertNotFalse($statement->fetch(), 'connection A must see the row so that its snapshot holds it');
    }

    private function deleteLanguageOnOtherConnection(): void
    {
        $this->connectionB->exec('DELETE FROM maa_language_core_language_settings WHERE language_id = ' . self::LANGUAGE_ID);
        $this->connectionB->exec('DELETE FROM maa_language_core_languages WHERE id = ' . self::LANGUAGE_ID);
    }

    private function removeFixture(): void
    {
        $this->connectionB->exec('DELETE FROM maa_language_core_language_settings WHERE language_id = ' . self::LANGUAGE_ID);
        $this->connectionB->exec("DELETE FROM maa_language_core_languages WHERE id = " . self::LANGUAGE_ID . " OR code = '" . self::CODE . "'");
    }
}
