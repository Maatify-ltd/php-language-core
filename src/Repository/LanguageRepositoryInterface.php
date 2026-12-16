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
 * Failures are raised, never returned. For ordinary statements and reads: a thrown native or Host throwable
 * propagates unchanged; false prepare/query/execute raises `LanguageStorageException` with a diagnostic previous
 * only when usable; a fetch ending with an error SQLSTATE or an unreadable row raises `LanguageStorageException`
 * without a previous; a required cursor close returning false also raises `LanguageStorageException` without a
 * previous. A verified duplicate-key failure on `create`
 * or `updateCode` raises `LanguageAlreadyExistsException` instead. The matched updates (`setActive`, `updateName`,
 * `updateCode`, `clearFallbackLanguage`, the fallback write) require a qualified connection through the shared
 * matched-mutation owner and refuse an ordinary raw caller transaction; a library-detected or driver-returned
 * failure propagates as the `maatify/php-persistence` execution exception directly (no package wrapper; no driver
 * `PDOException` is invented), an external or unattributed Throwable escapes unchanged. Exact table: the Package
 * Reference, Failure Handling.
 *
 * The four ordinary matched mutations (`setActive`, `updateName`, `updateCode`, `clearFallbackLanguage`) report a
 * settled Basic matched result: `true` when the language exists (including no-op); `false` when no language has that
 * id; each result may be pending under a retained root. Each is decided by a settled locking lookup before any UPDATE,
 * through the shared `maatify/php-persistence` matched-mutation owner; see the Package Reference, Matched updates and
 * connection qualification. `create` returns a positive int (not a match report). `linkFallbackUnlessCycle` decides
 * its result through locking reads and, if needed, a matched mutation; it reports a settled Basic matched tri-state
 * `?bool`, also potentially pending under a retained root.
 */
interface LanguageRepositoryInterface
{
    /**
     * Inserts an identity row and returns its exact positive id, representable without loss as a PHP int.
     * A non-null initial fallback id outside unsigned INT (0..4294967295) raises `LanguageCoreInvalidArgumentException`
     * before SQL; null is unchanged, zero has no additional positivity restriction here, and a missing in-range
     * fallback is still the database's FK error. This input check is separate from the post-insert id check below.
     *
     * Duplicate-key classification (PDO implementation): the error mode is recorded before execute. A thrown
     * `PDOException` is classified only when the recorded mode is `ERRMODE_EXCEPTION`, it carries exact SQLSTATE
     * `23000` and driver code `1062` (int or string), and fresh statement `errorInfo` confirms that exact pair; a
     * missing or disagreeing pair, or a throwing confirmation, preserves the original object unchanged. If execute
     * returns false, fresh statement `errorInfo` is classified independently of mode: an exact pair raises
     * `LanguageAlreadyExistsException` with a diagnostic previous; otherwise `LanguageStorageException` with a
     * diagnostic previous only when usable. If `errorInfo` inspection itself throws on the false-return path, that
     * throwable propagates. No duplicate attribution is attached to prepare, cursor-close or lastInsertId failures.
     * A Host warning handler's throwable propagates unchanged in every mode. No compensation or replay.
     *
     * A successful INSERT followed by a false cursor-close return raises `LanguageStorageException` without an invented
     * previous before `lastInsertId` is called; a thrown cursor close escapes unchanged. Neither path calls
     * `lastInsertId`: the id cannot be read. An invalid, missing or unrepresentable `lastInsertId` raises
     * `LanguageStorageException`; the identity may already exist in the database. No settings write follows either
     * failure in the management service, and the caller retains transaction ownership: this repository does not roll
     * back, delete the identity or retry.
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
     * sets the fallback link unless it would close a cycle, deciding and writing as one operation that runs one fallback change at a time (the PDO implementation takes a connection-scoped named lock and reads the chain with locking reads, so two concurrent changes cannot both pass; see the Package Reference). `null`: the link would close a cycle, nothing is written. `false`: no target language. `true`: the link matched, including a no-op; Basic settles the result, while under a retained root it may remain pending. An in-range nonexistent fallback id on the matched write is a foreign-key failure: actual shared persistence execution failures escape directly without a package wrapper; thrown native or Host failures escape unchanged. A natural result is returned only after the release of the lock it acquired is proven (a scalar `1` or `'1'` and a successful cursor close). The lock is held in a `maatify/php-persistence` resource scope (subordinate inside the Host's root); acquisition, the locking reads and the release are trusted Host work, and the update is a matched mutation. After a failed update the release runs once, only if the persistence library proves the cleanup qualified (the update's own first failure with a confirmed rollback and idle end in Basic use, or a confirmed local undo inside the Host's root), and retirement and reuse authority follow from the current owner/root settlement and the owner's current state, not from the historical receipt; after a failure of the trusted work (a lock wait timeout, for example) or an unqualified failure no release, rollback or retry follows: the lock's state is claimed only as proven (a failure before a proven acquisition promises no ownership, a release that could not be confirmed leaves it unknown, and a lock proven held stays held until the Host disposes of its session), and the connection must not be reused (`LanguageCoreMatchedMutations`: `isRetired()`, the historical `lastFailureEvidence()` and the root's own `settlement()`). A refused lock acquisition raises `LanguageStorageException`.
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
     * Sets the code without the service checks (only the column limit and the literal-empty guard: an empty code or over 16 characters, or a code not valid UTF-8, raises `LanguageCoreInvalidArgumentException` before any statement, in every `sql_mode`); a code that is already taken raises `LanguageAlreadyExistsException` only when the persistence evidence verifies a duplicate key of the intended UPDATE execute (its previous is the exact first throwable proven by the persistence evidence; never a driver fact that was not reported). Any other failure, a foreign-key error included, is never a duplicate. `false`: no such language.
     */
    public function updateCode(int $id, string $code): bool;
}
