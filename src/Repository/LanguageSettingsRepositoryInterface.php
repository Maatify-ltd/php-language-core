<?php

/**
 * @copyright   ©2026 Maatify.dev
 * @author      Mohamed Abdulalim (megyptm) <mohamed@maatify.dev>
 * @since       2026-02-04 01:15
 * @see         https://www.maatify.dev Maatify.dev
 * @note        Distributed in the hope that it will be useful - WITHOUT WARRANTY.
 */

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository;

use Maatify\LanguageCore\DTO\LanguageSettingsDTO;
use Maatify\LanguageCore\Enum\TextDirectionEnum;

/**
 * Persistence of language presentation settings (table `maa_language_core_language_settings`).
 *
 * PDO settings operations consult the retirement fence. For ordinary raw reads: a thrown native or Host throwable
 * propagates unchanged; false prepare/query/execute raises `LanguageStorageException` with a diagnostic previous
 * only when usable; a fetch ending with an error SQLSTATE or an unreadable row raises `LanguageStorageException`
 * without a previous; a required cursor close returning false also raises `LanguageStorageException` without a
 * previous. In `upsert`, an unknown in-range language id is a
 * database FK failure (see `upsert` doc). On a thrown move failure the shared engine attempts cleanup of its owned
 * transaction or operation savepoint as applicable, preserves the primary throwable, and neither cleanup nor
 * connection reuse is proven by the throw; a thrown move failure cannot restore an ordinary caller transaction
 * actually ended by the server. Ordinary raw reads and upsert do not own or undo a caller transaction. In
 * `moveSortOrder` and `getNextSortOrder`, actual `maatify/php-persistence` execution failures propagate directly
 * with no package wrapper; native PDO and Host throwables escape unchanged.
 */
interface LanguageSettingsRepositoryInterface
{
    /**
     * Returns the settings row, or `null` when there is none.
     */
    public function getByLanguageId(int $languageId): ?LanguageSettingsDTO;

    /**
     * Returns the settings row of the language whose code equals the supplied code under the column collation
     * (`utf8mb4_unicode_ci` in the shipped schema, case-insensitive), read in one statement; the same raw result as
     * `getByLanguageId` for that language's id (an icon stored as an empty string stays an empty string). `null` when
     * no language has that code or the language has no settings row; an empty code finds nothing without a query
     * (the empty fast path runs after the retirement fence).
     */
    public function getByLanguageCode(string $code): ?LanguageSettingsDTO;

    /**
     * Inserts settings or updates direction/icon on the existing row. `$initialSortOrder` applies only to INSERT; a
     * `null` value keeps the column default `0`. Duplicate updates do not change the stored position, even when an
     * initial position is supplied. A non-null value must fit signed INT (-2147483648..2147483647), otherwise
     * `LanguageCoreInvalidArgumentException` is raised before SQL. Implementers must accept this optional fourth
     * parameter; existing three-argument calls remain valid. `$icon` is stored as the raw supplied value; a `null`
     * stores `NULL`, an empty string stores an empty string (no mapping). An icon over 255 characters or not valid
     * UTF-8 raises `LanguageCoreInvalidArgumentException` before any statement, in every `sql_mode`. The stored
     * language id must fit unsigned INT (0..4294967295); otherwise `LanguageCoreInvalidArgumentException` is raised
     * before SQL. Zero adds no positivity policy here. An unknown id inside that range is rejected by the foreign key: a thrown native or Host throwable propagates
     * unchanged; a returned statement failure raises `LanguageStorageException` with a diagnostic previous only when
     * usable. The PDO
     * implementation returns `true` on success (including a no-op) or throws — it never returns `false`; an alternate
     * implementation that returns `false` causes `LanguageUpdateFailedException` in the management service. This method
     * does not open, commit or roll back a transaction; it runs a single upsert statement.
     */
    public function upsert(
        int $languageId,
        TextDirectionEnum $direction,
        ?string $icon,
        ?int $initialSortOrder = null,
    ): bool;

    /**
     * Moves a language to a new position in the global order, delegated to `maatify/php-persistence`. A target above
     * the last position is limited to the last position and the languages in between shift by one. `true` on a
     * completed move and on a no-op (already at the position); `false` when the language has no settings row, in which
     * case nothing changed. Inside a Host transaction, an initial locking-read miss returns before creating an
     * operation savepoint. `$newSortOrder` must be at least 1. Actual `maatify/php-persistence` execution failures
     * propagate directly with no package wrapper; native PDO and Host throwables escape unchanged.
     */
    public function moveSortOrder(int $languageId, int $newSortOrder): bool;

    /**
     * `MAX(sort_order) + 1`, or `1` when the table is empty, delegated to `maatify/php-persistence`. A plain read
     * that takes no lock. Actual `maatify/php-persistence` execution failures propagate directly with no package
     * wrapper; native PDO and Host throwables escape unchanged. A next position outside the signed INT column capacity
     * raises `LanguageStorageException` (the local capacity guard; no previous exception) on 64-bit PHP before any
     * subsequent write. On 32-bit PHP, PHP integer exhaustion inside the shared engine raises
     * `OrderingExecutionException` before the local guard fires. This is a storage limit, not a maximum number of
     * languages.
     */
    public function getNextSortOrder(): int;

}
