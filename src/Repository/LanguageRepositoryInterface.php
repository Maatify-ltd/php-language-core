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
 * own `PDOException`, unchanged; in `ERRMODE_SILENT` or `ERRMODE_WARNING` it is a `LanguageStorageException` (for a failed
 * statement with the driver's error as its previous exception; in `ERRMODE_WARNING` a Host error handler that turns the
 * `E_WARNING` into an exception supplies the exception itself). A stored row that cannot be read as a language raises
 * `LanguageStorageException` in every mode. Exact table: the Package Reference, Failure Handling.
 *
 * Every mutator reports whether a target row matched: `true` when the language exists, also when the values did not
 * change; `false` when no language has that id (decided by a locking read right after an update that changed no row; see
 * `PdoStatements::update()` for its locks).
 */
interface LanguageRepositoryInterface
{
    /**
     * Inserts an identity row and returns its exact positive id, representable without loss as a PHP int.
     * A non-null initial fallback id outside unsigned INT (0..4294967295) raises `LanguageCoreInvalidArgumentException`
     * before SQL; null is unchanged, zero has no additional positivity restriction here, and a missing in-range
     * fallback is still the database's FK error. This input check is separate from the post-insert id check below.
     * An invalid, missing or unrepresentable lastInsertId raises `LanguageStorageException` after the INSERT; the
     * identity may already exist. No settings write follows that failure in the management service, and the caller
     * retains transaction ownership: this repository does not roll back, delete the identity or retry.
     * Raises `LanguageAlreadyExistsException` (previous exception: the driver error) when the code is already taken, in
     * every error mode; any other database error is raised as described above. An empty name or code, a name over 64
     * characters, a code over 16 or either not valid UTF-8 raises `LanguageCoreInvalidArgumentException` before any
     * statement, in every `sql_mode` (a non-strict session would otherwise store it silently cut). This is the
     * repository's literal-empty boundary rule, not the service's blank-name or code-format rule: no value is trimmed.
     */
    public function create(string $name, string $code, bool $isActive, ?int $fallbackLanguageId): int;

    /**
     * Returns the language, or `null` when it does not exist.
     */
    public function getById(int $id): ?LanguageDTO;

    /**
     * Same as getById() but takes a row lock (`SELECT ... FOR UPDATE`).
     * Must be called inside a transaction; used to serialize identity
     * (code) transitions so they never act on a stale code.
     */
    public function getByIdForUpdate(int $id): ?LanguageDTO;

    /**
     * Returns the language whose code equals the supplied code under the column collation
     * (`utf8mb4_unicode_ci` in the shipped schema, case-insensitive), or `null` when none matches.
     * This is equality, not a substring or wildcard lookup. Input is not normalized; the DTO
     * returns the stored code and its casing, not necessarily the supplied spelling.
     */
    public function getByCode(string $code): ?LanguageDTO;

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
     * sets the fallback link unless it would close a cycle, deciding and writing as one operation that runs one fallback change at a time (the PDO implementation takes a connection-scoped named lock and reads the chain with locking reads, so two concurrent changes cannot both pass; see the Package Reference). `null`: the link would close a cycle, nothing is written. `false`: no such language. `true`: linked. A write failure is the connection's database error; an in-range fallback id that does not exist is rejected by the foreign key. A natural result is returned only after this call has proven the release of the lock it acquired: one release attempt, a scalar `1` or `'1'`, and a successful cursor close. A statement of this lock path whose `execute` or `fetch` fails is closed on a best-effort basis; a failure of the locking-read cursor close stops the chain. A primary failure keeps its original throwable even when the cleanup fails too; a cleanup-only failure is raised under the connection's failure policy (a `LanguageStorageException` for an unconfirmed result or a `false` close, the connection's own `PDOException` for a release that throws, or a Host warning handler's throwable). If acquisition or release is uncertain (for example its result cannot be read), no unproven lock is released, the call fails, and the caller must not reuse that connection or blindly retry (a failure after the write is not a rollback). A proven release proves the lock only: after any failure of the guarded lock path (after pre-SQL range validation), including one whose cleanup succeeded, the connection is uncertain and must not be reused for further database work.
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
     * Sets the code without the service checks (only the column limit and the literal-empty guard: an empty code or over 16 characters, or a code not valid UTF-8, raises `LanguageCoreInvalidArgumentException` before any statement, in every `sql_mode`); a code that is already taken raises `LanguageAlreadyExistsException` (previous exception: the driver error) in every error mode. `false`: no such language.
     */
    public function updateCode(int $id, string $code): bool;
}
