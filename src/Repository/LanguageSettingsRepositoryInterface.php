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
 * All operations check the retirement fence before any statement. Ordinary read/upsert failures follow
 * `LanguageRepositoryInterface`: the connection's own PDOException propagates unchanged when thrown; a statement
 * reported failed without throwing raises LanguageStorageException, as does an unreadable stored row. In
 * ERRMODE_WARNING a throwing Host error handler supplies the original throwable. An upsert FK violation (unknown
 * language id inside the unsigned INT range) is a database error, not a package exception. In moveSortOrder() and
 * getNextSortOrder(), actual maatify/php-persistence execution exceptions propagate directly, with no package
 * wrapper; native PDO and Host throwables still escape unchanged. A returned next position outside
 * signed INT column capacity raises LanguageStorageException (no previous) after the shared next-position read and
 * before any subsequent write; PHP integer exhaustion inside the shared engine raises OrderingExecutionException
 * first. A move that fails after one of its statements ran attempts undo (the savepoint inside a caller
 * transaction is rolled back, or outside a caller transaction an owned transaction is rolled back); if the cleanup
 * itself throws, Stable Persistence preserves the original throwable and does not prove rollback succeeded or the
 * connection is reusable. This undo is distinct from the best-effort undo of an ordinary read/write path, but it is
 * not guaranteed. A deadlock or lock timeout that the server uses to end the caller's transaction cannot be
 * undone by this package; a lock timeout that did not end the caller's transaction is a separate case.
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
     * no language has that code or the language has no settings row; an empty code finds nothing without a query.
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
     * before SQL. Zero adds no positivity policy here. An unknown id inside that range is rejected by the foreign key
     * (a database error: the `PDOException` in `ERRMODE_EXCEPTION`, a `LanguageStorageException` otherwise). The PDO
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
     * case nothing changed. Inside a Host transaction, an initial locking-read miss returns before creating an operation
     * savepoint. A target-update miss after the mutation window requires confirmed rollback to and release of that
     * savepoint; an owned `false` requires confirmed rollback. A failed mandatory settlement raises and does not
     * prove connection reusability. `$newSortOrder` must be at least 1. A database error is the connection's
     * `PDOException` in `ERRMODE_EXCEPTION` and the `maatify/php-persistence` execution exception propagated directly
     * in the other modes (no package wrapper; see the interface description for the undo).
     */
    public function moveSortOrder(int $languageId, int $newSortOrder): bool;

    /**
     * `MAX(sort_order) + 1`, or `1` when the table is empty, delegated to `maatify/php-persistence`. A plain read that
     * takes no lock. A database or statement error propagates as the connection's own `PDOException` in
     * `ERRMODE_EXCEPTION`, or as the `maatify/php-persistence` execution exception (`OrderingExecutionException`)
     * directly in the other modes (no package wrapper; no previous exception is invented). A next position outside the
     * signed INT column capacity raises `LanguageStorageException` (the local capacity guard; no previous exception) on
     * 64-bit PHP before any subsequent write. On 32-bit PHP, PHP integer exhaustion inside the shared engine raises
     * `OrderingExecutionException` before the local guard fires. This is a storage limit, not a maximum number of
     * languages.
     */
    public function getNextSortOrder(): int;

}
