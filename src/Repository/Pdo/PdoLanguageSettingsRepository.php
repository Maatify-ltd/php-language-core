<?php

/**
 * @copyright   ©2026 Maatify.dev
 * @author      Mohamed Abdulalim (megyptm) <mohamed@maatify.dev>
 * @since       2026-02-04 01:20
 * @see         https://www.maatify.dev Maatify.dev
 * @note        Distributed in the hope that it will be useful - WITHOUT WARRANTY.
 */

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository\Pdo;

use Maatify\LanguageCore\Repository\LanguageSettingsRepositoryInterface;
use Maatify\LanguageCore\DTO\LanguageSettingsDTO;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\PhpPersistence\Ordering\Config\ScopedOrderingConfig;
use Maatify\PhpPersistence\Ordering\Repository\ScopedOrderingManager;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Repository\LanguageColumnLimits;
use PDO;

/**
 * PDO implementation of `LanguageSettingsRepositoryInterface` on table `maa_language_core_language_settings`. Raw
 * reads and upsert check close and own no transaction; the empty-code fast path runs after the fence; upsert returns
 * `true` including on a no-op. The sort-order move uses `ScopedOrderingManager` with a caller-transaction savepoint
 * for the mutation window; an initial locking-read miss precedes the savepoint. Next sort order: plain unlocked
 * `MAX+1` or `1` on an empty table; a next position outside signed INT capacity raises `LanguageStorageException`
 * with no previous; shared PHP integer exhaustion raises `OrderingExecutionException` first.
 */
final readonly class PdoLanguageSettingsRepository implements LanguageSettingsRepositoryInterface
{
    private ScopedOrderingManager $ordering;

    /**
     * @param PDO $pdo the Host's connection, used as given. Settings upsert and reads use it directly; the Ordering move joins an ordinary caller-owned transaction with a savepoint, or opens its own when none is open. Ordering is outside the retained matched root; all paths retain the retirement fence. The sort-order operations run in every PDO error mode (see the Package Reference, Failure Handling).
     * @param ScopedOrderingManager|null $ordering the `maatify/php-persistence` ordering engine; `null` builds the default one (a seam for tests)
     */
    public function __construct(
        private PDO $pdo,
        ?ScopedOrderingManager $ordering = null,
    ) {
        $this->ordering = $ordering ?? new ScopedOrderingManager();
    }

    /** Settings row by `language_id`; `null` when no settings row exists. */
    public function getByLanguageId(int $languageId): ?LanguageSettingsDTO
    {
        LanguageCoreMatchedMutations::fence($this->pdo);

        return $this->settingsRow(
            'SELECT language_id, direction, icon, sort_order
                FROM maa_language_core_language_settings
                WHERE language_id = :language_id
                LIMIT 1',
            ['language_id' => $languageId],
        );
    }

    /** Empty code is an input fast path returning `null` without a query. Settings via `INNER JOIN`; `null` when no match. */
    public function getByLanguageCode(string $code): ?LanguageSettingsDTO
    {
        LanguageCoreMatchedMutations::fence($this->pdo);
        if ($code === '') {
            return null;
        }

        return $this->settingsRow(
            'SELECT s.language_id, s.direction, s.icon, s.sort_order
                FROM maa_language_core_language_settings s
                INNER JOIN maa_language_core_languages l
                    ON l.id = s.language_id
                WHERE l.code = :code
                LIMIT 1',
            ['code' => $code],
        );
    }

    /**
     * `INSERT … ON DUPLICATE KEY UPDATE direction, icon` — `sort_order` is not changed on an update; `initialSortOrder`
     * applies only on INSERT (`null` uses column DEFAULT). `icon` is stored as-is. Always `true` on success; throws on failure.
     */
    public function upsert(
        int $languageId,
        TextDirectionEnum $direction,
        ?string $icon,
        ?int $initialSortOrder = null,
    ): bool {
        LanguageColumnLimits::icon($icon);
        LanguageColumnLimits::unsignedIdentity('language_id', $languageId);

        if ($initialSortOrder !== null) {
            LanguageColumnLimits::sortOrder($initialSortOrder);
        }

        LanguageCoreMatchedMutations::fence($this->pdo);
        $sql = 'INSERT INTO maa_language_core_language_settings (language_id, direction, icon, sort_order)
                VALUES (:language_id, :direction, :icon, ' . ($initialSortOrder === null ? 'DEFAULT' : ':initial_sort_order') . ')
                ON DUPLICATE KEY UPDATE
                    direction = :update_direction,
                    icon = :update_icon';

        $statement = PdoStatements::prepare($this->pdo, $sql);
        PdoStatements::execute($statement, [
            'language_id' => $languageId,
            'direction' => $direction->value,
            'icon' => $icon,
            'update_direction' => $direction->value,
            'update_icon' => $icon,
        ] + ($initialSortOrder === null ? [] : ['initial_sort_order' => $initialSortOrder]));
        PdoStatements::closeCursor($statement, 'upsert cursor');

        return true;
    }

    /**
     * Delegates to `ScopedOrderingManager::moveWithinScope`: no scope column, global sort order. An initial
     * locking-read miss before the savepoint returns `false` (no settings row); the ordering engine joins a
     * caller-owned transaction with a savepoint for the mutation window when one is open, or opens its own. `true` on
     * a completed move and on a no-op (already at the target position).
     */
    public function moveSortOrder(int $languageId, int $newSortOrder): bool
    {
        LanguageCoreMatchedMutations::fence($this->pdo);

        return $this->ordering->moveWithinScope(
            $this->pdo,
            self::orderingConfig(),
            null,
            $languageId,
            $newSortOrder,
        );
    }

    /**
     * Next available sort-order position; throws {@see LanguageStorageException} when `sort_order` column capacity is
     * exhausted.
     */
    public function getNextSortOrder(): int
    {
        LanguageCoreMatchedMutations::fence($this->pdo);
        $sortOrder = $this->ordering->getNextPosition($this->pdo, self::orderingConfig());

        if (!LanguageColumnLimits::sortOrderFits($sortOrder)) {
            throw LanguageStorageException::statementFailed('getNextSortOrder: sort_order column capacity exhausted');
        }

        return $sortOrder;
    }

    /**
     * Runs one fixed settings SELECT and maps its row; the cursor is closed before the result is returned.
     *
     * @param array<string, int|string> $parameters
     */
    private function settingsRow(string $sql, array $parameters): ?LanguageSettingsDTO
    {
        $stmt = PdoStatements::prepare($this->pdo, $sql);

        PdoStatements::execute($stmt, $parameters);

        $row = PdoStatements::fetchRow($stmt);
        PdoStatements::closeCursor($stmt, 'settings read cursor');
        if ($row === null) {
            return null;
        }

        return LanguageRowMapper::settings($row);
    }

    /**
     * Global ordering over every `maa_language_core_language_settings` row: no scope column, no soft delete, no updated-at column.
     */
    private static function orderingConfig(): ScopedOrderingConfig
    {
        return new ScopedOrderingConfig(
            table: 'maa_language_core_language_settings',
            scopeColumn: null,
            idColumn: 'language_id',
            orderColumn: 'sort_order',
            deletedAtColumn: null,
        );
    }
}
