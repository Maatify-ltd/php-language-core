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
use Maatify\PhpPersistence\Ordering\Exception\OrderingExecutionException;
use Maatify\PhpPersistence\Ordering\Repository\ScopedOrderingManager;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Repository\LanguageColumnLimits;
use PDO;

/**
 * PDO implementation of `LanguageSettingsRepositoryInterface` on table `maa_language_core_language_settings`; see the interface for the result of each operation.
 */
final readonly class PdoLanguageSettingsRepository implements LanguageSettingsRepositoryInterface
{
    private ScopedOrderingManager $ordering;

    /**
     * @param PDO $pdo the Host's connection, used as given. The matched updates (`updateDirection`, `updateIcon`, `updateSortOrder`) obtain the shared `maatify/php-persistence` owner of this connection (`LanguageCoreMatchedMutations`): a Basic update owns its transaction, inside the Host's retained root it joins it, and a raw caller transaction is refused; the sort-order moves open a transaction only when none is open. The sort-order operations run in every PDO error mode (see the Package Reference, Failure Handling).
     * @param ScopedOrderingManager|null $ordering the `maatify/php-persistence` ordering engine; `null` builds the default one (a seam for tests)
     */
    public function __construct(
        private PDO $pdo,
        ?ScopedOrderingManager $ordering = null,
    ) {
        $this->ordering = $ordering ?? new ScopedOrderingManager();
    }

    public function getByLanguageId(int $languageId): ?LanguageSettingsDTO
    {
        LanguageCoreMatchedMutations::fence($this->pdo);
        $sql = 'SELECT language_id, direction, icon, sort_order
                FROM maa_language_core_language_settings
                WHERE language_id = :language_id
                LIMIT 1';

        $stmt = PdoStatements::prepare($this->pdo, $sql);

        PdoStatements::execute($stmt, ['language_id' => $languageId]);

        $row = PdoStatements::fetchRow($stmt);
        PdoStatements::closeCursor($stmt, 'settings read cursor');
        if ($row === null) {
            return null;
        }

        return LanguageRowMapper::settings($row);
    }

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

    public function updateDirection(int $languageId, TextDirectionEnum $direction): bool
    {
        return $this->updateSettings($languageId, ['direction' => $direction->value]);
    }

    public function updateIcon(int $languageId, ?string $icon): bool
    {
        LanguageColumnLimits::icon($icon);

        return $this->updateSettings($languageId, ['icon' => $icon]);
    }

    public function updateSortOrder(int $languageId, int $sortOrder): bool
    {
        LanguageColumnLimits::sortOrder($sortOrder);

        return $this->updateSettings($languageId, ['sort_order' => $sortOrder]);
    }

    /**
     * The matched update through the shared persistence owner (see `LanguageCoreMatchedMutations`): a settled locking
     * lookup, then one UPDATE only when the settings row exists.
     *
     * @param array<string, int|string|null> $assignments
     */
    private function updateSettings(int $languageId, array $assignments): bool
    {
        return PdoMatchedUpdate::operation()->executeTranslated($this->pdo, 'maa_language_core_language_settings', 'language_id', ['direction', 'icon', 'sort_order'], $languageId, $assignments);
    }

    public function moveSortOrder(int $languageId, int $newSortOrder): bool
    {
        LanguageCoreMatchedMutations::fence($this->pdo);
        try {
            return $this->ordering->moveWithinScope(
                $this->pdo,
                self::orderingConfig(),
                null,
                $languageId,
                $newSortOrder,
            );
        } catch (OrderingExecutionException|TransactionExecutionException $failure) {
            throw LanguageStorageException::statementFailed('moveSortOrder', $failure);
        }
    }

    public function getNextSortOrder(): int
    {
        LanguageCoreMatchedMutations::fence($this->pdo);
        try {
            $sortOrder = $this->ordering->getNextPosition($this->pdo, self::orderingConfig());
        } catch (OrderingExecutionException|TransactionExecutionException $failure) {
            throw LanguageStorageException::statementFailed('getNextSortOrder', $failure);
        }

        if (!LanguageColumnLimits::sortOrderFits($sortOrder)) {
            throw LanguageStorageException::statementFailed('getNextSortOrder: sort_order column capacity exhausted');
        }

        return $sortOrder;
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
