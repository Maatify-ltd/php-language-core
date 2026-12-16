<?php

/**
 * @copyright   ©2026 Maatify.dev
 * @author      Mohamed Abdulalim (megyptm) <mohamed@maatify.dev>
 * @since       2026-02-04 01:14
 * @see         https://www.maatify.dev Maatify.dev
 * @note        Distributed in the hope that it will be useful - WITHOUT WARRANTY.
 */

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository;

use Maatify\LanguageCore\DTO\LanguageCollectionDTO;
use Maatify\LanguageCore\DTO\LanguageDTO;

/**
 * Persistence of language identity (table `maa_language_core_languages`).
 *
 * Failures are raised, never returned. With the connection in `ERRMODE_EXCEPTION` a database error is the connection's
 * own `PDOException`, unchanged; in `ERRMODE_SILENT` or `ERRMODE_WARNING` a failed statement raises
 * `LanguageStorageException` with a diagnostic `PDOException` from the fresh `errorInfo` as its previous (or no
 * previous when the driver reports nothing usable); in `ERRMODE_WARNING` a Host error handler that throws for the
 * `E_WARNING` supplies the throwable itself. A verified duplicate-key failure on `create` or `updateCode` raises
 * `LanguageAlreadyExistsException` instead. The matched updates (`setActive`, `updateName`,
 * `updateCode`, `clearFallbackLanguage`, the fallback write) keep the genuine first failure and decide from the
 * persistence evidence instead: a library-detected or driver-returned failure propagates as the
 * `maatify/php-persistence` execution exception directly (no package wrapper; no driver `PDOException` is invented),
 * an external or unattributed Throwable escapes unchanged. A stored row that cannot be read as a language raises
 * `LanguageStorageException` in every mode. Exact table: the Package Reference, Failure Handling.
 *
 * The four settled matched mutations (`setActive`, `updateName`, `updateCode`, `clearFallbackLanguage`) report whether
 * a target row matched: `true` when the language exists, also when the values did not change; `false` when no language
 * has that id. Each is decided by a settled locking lookup before any UPDATE, through the shared `maatify/php-persistence`
 * matched-mutation owner; see the Package Reference, Matched updates and connection qualification. `create` returns a
 * positive int (not a match report). `linkFallbackUnlessCycle` returns a tri-state `?bool`.
 */
interface LanguageRepositoryInterface
{
    /**
     * Inserts an identity row and returns its exact positive id, representable without loss as a PHP int.
     * A non-null initial fallback id outside unsigned INT (0..4294967295) raises `LanguageCoreInvalidArgumentException`
     * before SQL; null is unchanged, zero has no additional positivity restriction here, and a missing in-range
     * fallback is still the database's FK error. This input check is separate from the post-insert id check below.
     *
     * Duplicate-key classification (PDO implementation): in `ERRMODE_EXCEPTION` the error mode is recorded before the
     * execute; if the execute throws, the implementation inspects the original `PDOException` for SQLSTATE `23000` and
     * driver code `1062` (integer or string), confirms with fresh statement errorInfo that the evidence agrees, and
     * raises `LanguageAlreadyExistsException` with the original exception as its cause; if that inspection or the
     * confirmation itself throws, the original exception is preserved and rethrown unchanged. In `ERRMODE_SILENT` and
     * `ERRMODE_WARNING` a failed execute that did not throw classifies the fresh `errorInfo` and raises
     * `LanguageAlreadyExistsException` with a diagnostic `PDOException` from that `errorInfo` as its cause, or
     * `LanguageStorageException` for other failures.
     * A Host warning handler's exception propagates unchanged in every mode. No duplicate attribution is attached to
     * prepare, cursor-close or lastInsertId failures; failed cursor close after a successful INSERT prevents the id
     * read and raises `LanguageStorageException`. No compensation or replay follows any failure.
     *
     * An invalid, missing or unrepresentable lastInsertId raises `LanguageStorageException` after the INSERT; the
     * identity may already exist in the database. No settings write follows that failure in the management service, and
     * the caller retains transaction ownership: this repository does not roll back, delete the identity or retry.
     * An empty name or code, a name over 64 characters, a code over 16 or either not valid UTF-8 raises
     * `LanguageCoreInvalidArgumentException` before any statement, in every `sql_mode` (a non-strict session would
     * otherwise store it silently cut). This is the repository's literal-empty boundary rule, not the service's
     * blank-name or code-format rule: no value is trimmed.
     */
    public function create(string $name, string $code, bool $isActive, ?int $fallbackLanguageId): int;

    /**
     * Returns the language, or `null` when it does not exist. Runs one statement regardless of the id value. The
     * cursor is closed explicitly on a successful read.
     */
    public function getById(int $id): ?LanguageDTO;

    /**
     * Same as `getById()` but takes a row lock (`SELECT ... FOR UPDATE`). Requires a caller-owned transaction; this
     * method does not open, commit or roll back any transaction. Runs one statement regardless of the id value. The
     * cursor is closed explicitly on a successful read.
     */
    public function getByIdForUpdate(int $id): ?LanguageDTO;

    /**
     * Returns the language whose code equals the supplied code under the column collation (`utf8mb4_unicode_ci` in the
     * shipped schema, case-insensitive), or `null` when none matches. This is equality, not a substring or wildcard
     * lookup. Input is not normalized; the DTO returns the stored code and its casing, not necessarily the supplied
     * spelling. Runs one statement regardless of the code value (no fast-path for empty code). The cursor is closed
     * explicitly on a successful read.
     */
    public function getByCode(string $code): ?LanguageDTO;

    /**
     * Same as `getByCode()` but takes a row lock (`SELECT ... FOR UPDATE`), with the same code equality. Requires a
     * caller-owned transaction; this method does not open, commit or roll back any transaction. Runs one statement
     * regardless of the code value (no fast-path for empty code). The cursor is closed explicitly on a successful read.
     * Any gap or next-key lock the database takes for a missing code follows the unique code index and the isolation
     * level, and is not claimed to match the primary-key lookup of `getByIdForUpdate()`.
     */
    public function getByCodeForUpdate(string $code): ?LanguageDTO;

    /**
     * All languages ordered by id; an empty collection only when there are none.
     */
    public function listAll(): LanguageCollectionDTO;

    /**
     * Sets the activation flag. `false`: no such language.
     */
    public function setActive(int $id, bool $isActive): bool;

    /**
     * Refuses a fallback id outside unsigned INT (0..4294967295) with `LanguageCoreInvalidArgumentException` before
     * any SQL or lock acquisition, even for a missing target. Zero remains a storable value; target ids used only
     * in WHERE keep their existing absence semantics. For valid stored ids,
     * sets the fallback link unless it would close a cycle, deciding and writing as one operation that runs one fallback change at a time (the PDO implementation takes a connection-scoped named lock and reads the chain with locking reads, so two concurrent changes cannot both pass; see the Package Reference). `null`: the link would close a cycle, nothing is written. `false`: no such language. `true`: linked. A write failure is the connection's database error; an in-range fallback id that does not exist is rejected by the foreign key. A natural result is returned only after the release of the lock it acquired is proven (a scalar `1` or `'1'` and a successful cursor close). The lock is held in a `maatify/php-persistence` resource scope (subordinate inside the Host's root); acquisition, the locking reads and the release are trusted Host work, and the update is a matched mutation. After a failed update the release runs once, only if the persistence library proves the cleanup qualified (the update's own first failure with a confirmed rollback and idle end in Basic use, or a confirmed local undo inside the Host's root), and the connection is retired afterwards; after a failure of the trusted work (a lock wait timeout, for example) or an unqualified failure no release, rollback or retry follows: the lock's state is claimed only as proven (a failure before a proven acquisition promises no ownership, a release that could not be confirmed leaves it unknown, and a lock proven held stays held until the Host disposes of its session), and the connection must not be reused (`LanguageCoreMatchedMutations`: `isRetired()`, the historical `lastFailureEvidence()` and the root's own `settlement()`). A refused lock acquisition raises `LanguageStorageException`.
     */
    public function linkFallbackUnlessCycle(int $id, int $fallbackLanguageId): ?bool;

    /**
     * Clears the fallback link. `false`: no such language.
     */
    public function clearFallbackLanguage(
        int $languageId,
    ): bool;

    /**
     * Sets the display name. `false`: no such language. An empty name, a name over 64 characters or a name not valid UTF-8 raises `LanguageCoreInvalidArgumentException` before any statement; no trimming or blank-name rule is added here.
     */
    public function updateName(int $id, string $name): bool;

    /**
     * Sets the code without the service checks (only the column limit and the literal-empty guard: an empty code or over 16 characters, or a code not valid UTF-8, raises `LanguageCoreInvalidArgumentException` before any statement, in every `sql_mode`); a code that is already taken raises `LanguageAlreadyExistsException` only when the persistence evidence verifies a duplicate key of the intended UPDATE execute (its previous exception is that same first failure: the original `PDOException` in exception mode, the persistence execution exception in silent/warning mode; never a driver fact that was not reported). Any other failure, a foreign-key error included, is never a duplicate. `false`: no such language.
     */
    public function updateCode(int $id, string $code): bool;
}
