<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration\Support;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Base class of the tests that run against the real MariaDB service provisioned by `scripts/with-integration-db.sh`.
 *
 * The connection comes from Integration-scoped variables only (`LANGUAGE_CORE_INTEGRATION_DB_*`); a missing variable
 * fails the test, there is no silent skip. The connection is refused unless it is proven to be the disposable instance
 * of the current run (see `DisposableDatabaseGuard`). The package schema (`schema/schema.language_core.sql`, the only
 * schema source of these tests) is applied only after a non-destructive empty-database check before every test. Owned tables are
 * dropped afterwards with checked results, followed by another empty-database check; residue is never erased by setup.
 */
abstract class MariaDbTestCase extends TestCase
{
    private const TABLES = ['maa_language_core_language_settings', 'maa_language_core_languages'];

    protected PDO $pdo;

    private bool $ownsSchema = false;

    protected function setUp(): void
    {
        $this->pdo = IntegrationDatabase::connect();
        IntegrationDatabase::assertEmpty($this->pdo);
        $this->ownsSchema = true;
        IntegrationDatabase::installSchema(self::schemaSql());
    }

    protected function tearDown(): void
    {
        if (!$this->ownsSchema()) {
            return;
        }

        $this->dropTables();
        IntegrationDatabase::assertEmpty($this->pdo);
    }

    /** Whether this fixture passed the empty check and began schema installation; check before any child cleanup. */
    final protected function ownsSchema(): bool
    {
        return $this->ownsSchema;
    }

    /** Inserts a language row directly (not through the package) and returns its id. */
    protected function addLanguage(string $name, string $code, bool $active = true, ?int $fallbackLanguageId = null): int
    {
        $statement = $this->pdo->prepare('INSERT INTO maa_language_core_languages (name, code, is_active, fallback_language_id) VALUES (?, ?, ?, ?)');
        $statement->execute([$name, $code, $active ? 1 : 0, $fallbackLanguageId]);

        return (int) $this->pdo->lastInsertId();
    }

    /** Inserts a settings row directly (not through the package). */
    protected function addSettings(int $languageId, string $direction = 'ltr', ?string $icon = null, int $sortOrder = 0): void
    {
        $statement = $this->pdo->prepare('INSERT INTO maa_language_core_language_settings (language_id, direction, icon, sort_order) VALUES (?, ?, ?, ?)');
        $statement->execute([$languageId, $direction, $icon, $sortOrder]);
    }

    /**
     * The sort positions by language id, ordered by position then id.
     *
     * @return array<int, int>
     */
    protected function sortPositions(): array
    {
        $positions = [];
        foreach (IntegrationDatabase::rows($this->pdo, 'SELECT language_id, sort_order FROM maa_language_core_language_settings ORDER BY sort_order ASC, language_id ASC') as $row) {
            $positions[IntegrationDatabase::toInt($row['language_id'])] = IntegrationDatabase::toInt($row['sort_order']);
        }

        return $positions;
    }

    protected static function schemaSql(): string
    {
        $sql = file_get_contents(dirname(__DIR__, 3) . '/schema/schema.language_core.sql');
        if ($sql === false) {
            throw new RuntimeException('Cannot read schema/schema.language_core.sql');
        }

        return $sql;
    }

    private function dropTables(): void
    {
        foreach (self::TABLES as $table) {
            IntegrationDatabase::dropTable($this->pdo, $table);
        }
    }
}
