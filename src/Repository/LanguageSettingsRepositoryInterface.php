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
 * Failures are raised, never returned, as described in `LanguageRepositoryInterface`: the connection's `PDOException` in
 * `ERRMODE_EXCEPTION`, `LanguageStorageException` in the other modes (in `ERRMODE_WARNING` a Host error handler that turns the `E_WARNING` into
 * an exception supplies the exception itself) and for a stored row that cannot be read.
 * `moveSortOrder()` and `getNextSortOrder()` follow the same rule: a statement that fails on a connection that does not
 * throw propagates the `maatify/php-persistence` execution exception directly (no package wrapper; the library does not
 * expose the driver's error, so none is invented). The matched updates of the settings row keep the genuine first
 * failure and decide from the persistence evidence (a library-detected or driver-returned failure propagates as the
 * library's execution exception directly; an external or unattributed Throwable escapes unchanged). A move that fails after one of its statements
 * ran is undone on a best-effort basis (its own transaction is rolled back, or the savepoint inside the caller's transaction
 * is rolled back to). Stable Persistence preserves the original throwable when secondary cleanup fails;
 * this does not prove rollback succeeded or the connection is reusable.
 * A server that ended the caller's transaction (deadlock, lock timeout) cannot be undone. The update
 * operations report whether a target settings row matched (`true` also when nothing changed, `false` when the language
 * has no settings row). They run through the shared `maatify/php-persistence`
 * matched-mutation owner (a settled locking lookup, then one UPDATE only when the row exists), which closes the former
 * zero-row-update window of F07 (PR #9 merged, #1 closed); a raw caller-owned transaction is refused, the Host's
 * root is used instead (Package Reference, Matched updates and connection qualification).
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
     * Inserts settings or updates direction/icon on the existing row; `true` on success, including a no-op.
     * `$initialSortOrder` is used only by INSERT; `null` keeps the column default 0. Duplicate updates never change
     * the stored position, even when an initial position is supplied. A non-null value must fit signed INT
     * (-2147483648..2147483647), otherwise `LanguageCoreInvalidArgumentException` is raised before SQL.
     * Implementers must accept this optional fourth parameter; existing three-argument calls remain valid.
     * An icon over 255 characters or not valid UTF-8 raises `LanguageCoreInvalidArgumentException` before any statement, in every `sql_mode`. The stored language id must fit unsigned INT (0..4294967295); otherwise `LanguageCoreInvalidArgumentException` is raised before SQL. Zero adds no positivity policy here. An unknown id inside that range is rejected by the foreign key (a database error: the `PDOException` in `ERRMODE_EXCEPTION`, a `LanguageStorageException` otherwise).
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
     * takes no lock. A database error is the connection's `PDOException` in `ERRMODE_EXCEPTION` and the
     * `maatify/php-persistence` execution exception propagated directly in the other modes (no package wrapper). A next
     * position outside the signed INT column range raises `OrderingExecutionException` before a caller starts writing.
     * On 64-bit PHP this capacity failure has no previous exception; on 32-bit PHP the persistence engine rejects PHP
     * integer exhaustion first and its execution exception remains the previous exception. This is a storage limit, not
     * a maximum number of languages.
     */
    public function getNextSortOrder(): int;

}
