<?php

/**
 * @copyright   ©2026 Maatify.dev
 * @author      Mohamed Abdulalim (megyptm) <mohamed@maatify.dev>
 * @since       2026-02-04 01:19
 * @see         https://www.maatify.dev Maatify.dev
 * @note        Distributed in the hope that it will be useful - WITHOUT WARRANTY.
 */

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository\Pdo;

use Maatify\LanguageCore\Repository\LanguageRepositoryInterface;
use Maatify\LanguageCore\DTO\LanguageCollectionDTO;
use Maatify\LanguageCore\DTO\LanguageDTO;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner;
use PDO;
use PDOStatement;
use Maatify\LanguageCore\Exception\LanguageAlreadyExistsException;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Repository\LanguageColumnLimits;

/**
 * PDO implementation of `LanguageRepositoryInterface` on table `maa_language_core_languages`. Identity reads use the
 * retirement fence and confirm cursor close before mapping or returning absence. Raw create owns no transaction.
 * Matched changes require the qualified shared owner; Basic settlement vs a pending result in a retained root, no raw
 * caller transaction. Consult current settlement and the retirement state, not a historical receipt.
 */
final readonly class PdoLanguageRepository implements LanguageRepositoryInterface
{
    /** Seconds `linkFallbackUnlessCycle` waits for another fallback change to finish before it fails. */
    private const int FALLBACK_LOCK_WAIT_SECONDS = 5;

    private const string TABLE = 'maa_language_core_languages';

    /** @var list<string> */
    private const array WRITABLE = ['name', 'code', 'is_active', 'fallback_language_id'];

    /**
     * @param PDO $pdo the Host's connection, used as given. The matched updates and the fallback operation obtain the shared `maatify/php-persistence` owner of this connection (`LanguageCoreMatchedMutations`), which owns the transaction of a Basic update and joins the Host's retained root; a raw caller transaction is refused for them. Use a connection in `PDO::ERRMODE_EXCEPTION` (see the Package Reference, Failure Handling).
     */
    public function __construct(
        private PDO $pdo,
    ) {}

    /**
     * Validates inputs before SQL, applies the retirement fence, executes INSERT once and confirms cursor close before
     * reading the positive losslessly representable id. Only verified duplicate evidence is classified as described in
     * `LanguageRepositoryInterface::create`; other native and Host throwables escape unchanged. No owned transaction,
     * replay or compensation.
     */
    public function create(
        string $name,
        string $code,
        bool $isActive,
        ?int $fallbackLanguageId,
    ): int {
        LanguageColumnLimits::name($name);
        LanguageColumnLimits::code($code);
        if ($fallbackLanguageId !== null) {
            LanguageColumnLimits::unsignedIdentity('fallback_language_id', $fallbackLanguageId);
        }

        LanguageCoreMatchedMutations::fence($this->pdo);
        $sql = 'INSERT INTO maa_language_core_languages (name, code, is_active, fallback_language_id)
                VALUES (:name, :code, :is_active, :fallback_language_id)';

        $stmt = PdoStatements::prepare($this->pdo, $sql);
        $parameters = [
            'name' => $name,
            'code' => $code,
            'is_active' => $isActive ? 1 : 0,
            'fallback_language_id' => $fallbackLanguageId,
        ];

        // Read the mode before execute so a handler cannot change it between the execute and the check.
        $errMode = $this->pdo->getAttribute(\PDO::ATTR_ERRMODE);

        try {
            $executed = $stmt->execute($parameters);
        } catch (\PDOException $e) {
            // Only classify as a duplicate when the connection is in EXCEPTION mode (the driver threw, not a handler),
            // the exception itself carries the 23000/1062 pair, and the statement's fresh errorInfo confirms the same
            // pair. Any failure of the confirmation step preserves the original exception unchanged.
            if ($errMode === \PDO::ERRMODE_EXCEPTION && PdoStatements::isDuplicateKeyRaw($e->errorInfo ?? [])) {
                // Separate the evidence check (inside try/catch) from the domain-exception throw (outside it):
                // any Throwable the confirmation step produces — including a LanguageAlreadyExistsException
                // thrown by an externally supplied statement — must not replace $e.
                $confirmed = false;
                try {
                    $confirmed = PdoStatements::isDuplicateKeyRaw($stmt->errorInfo());
                } catch (\Throwable) {
                    // Confirmation step threw; preserve $e unchanged.
                }
                if ($confirmed) {
                    throw new LanguageAlreadyExistsException($code, $e);
                }
            }

            throw $e;
        }

        if ($executed === false) {
            // ERRMODE_SILENT or ERRMODE_WARNING returned false: classify from the statement's fresh errorInfo directly.
            $info = $stmt->errorInfo();
            if (PdoStatements::isDuplicateKeyRaw($info)) {
                throw new LanguageAlreadyExistsException($code, PdoStatements::driverError($info));
            }
            throw LanguageStorageException::statementFailed('execute', PdoStatements::driverError($info));
        }

        // Outside the duplicate classification: the INSERT already succeeded, so a close failure is never a duplicate code.
        PdoStatements::closeCursor($stmt, 'insert cursor');

        $rawId = $this->pdo->lastInsertId();
        $id = (int) $rawId;

        if ($id <= 0 || (string) $id !== $rawId) {
            throw LanguageStorageException::statementFailed('insert returned no id');
        }

        return $id;
    }

    /** Identity only (no settings join); `null` on no match. No input fast path: queries even when `$id` is below 1. */
    public function getById(int $id): ?LanguageDTO
    {
        return $this->identityBy('id', $id, false);
    }

    /** Identity only, locking read (FOR UPDATE); `null` on no match. Caller must own the transaction. No input fast path. */
    public function getByIdForUpdate(int $id): ?LanguageDTO
    {
        return $this->identityBy('id', $id, true);
    }

    /** Identity only (no settings join); `null` on no match. No input fast path: queries even when `$code` is empty. */
    public function getByCode(string $code): ?LanguageDTO
    {
        return $this->identityBy('code', $code, false);
    }

    /** Identity only, locking read (FOR UPDATE); `null` on no match. Caller must own the transaction. No input fast path. */
    public function getByCodeForUpdate(string $code): ?LanguageDTO
    {
        return $this->identityBy('code', $code, true);
    }

    /** All languages in every state, ordered by `id ASC`. */
    public function listAll(): LanguageCollectionDTO
    {
        LanguageCoreMatchedMutations::fence($this->pdo);
        $sql = 'SELECT id, name, code, is_active, fallback_language_id, created_at, updated_at
                FROM maa_language_core_languages ORDER BY id ASC';

        $stmt = PdoStatements::query($this->pdo, $sql);

        $rows = PdoStatements::allRows($stmt);
        PdoStatements::closeCursor($stmt, 'language read cursor');

        return new LanguageCollectionDTO(array_map(LanguageRowMapper::language(...), $rows));
    }

    /** Settled matched mutation on the `is_active` column; `false` when no language row exists for `$id`. */
    public function setActive(int $id, bool $isActive): bool
    {
        return $this->updateLanguage($id, ['is_active' => $isActive ? 1 : 0]);
    }

    /**
     * Named-lock scope, locking reads and, if needed, a matched mutation. Any natural tri-state result is returned only after proven
     * lock release. `false` when the language row for `$id` does not exist; `null` when the link would form a cycle;
     * `true` on a settled Basic matched result (including a no-op); `true` may be pending under a retained root. The
     * lock scope is Basic outside a Host root, subordinate inside one.
     */
    public function linkFallbackUnlessCycle(int $id, int $fallbackLanguageId): ?bool
    {
        LanguageColumnLimits::unsignedIdentity('fallback_language_id', $fallbackLanguageId);

        $name = "CONCAT('maatify_language_core_fallback:', MD5(COALESCE(DATABASE(), '')))";
        $gate = LanguageCoreMatchedMutations::for($this->pdo);
        $owner = $gate->owner();
        $operation = PdoMatchedUpdate::operation();

        // One resource scope holds the named lock across the locking reads and the matched UPDATE (Basic outside a
        // root, subordinate inside the Host's root). The lock is acquired and released only by trusted Host work.
        return $owner->scope(function (PdoMatchedMutationOwner $scope) use ($id, $fallbackLanguageId, $name, $gate, $operation): ?bool {
            $gate->adoptSchema($scope);
            $plan = $gate->plan(self::TABLE, 'id', self::WRITABLE);
            $scope->hostWork(fn(): null => $this->acquireFallbackLock($name));

            try {
                // Locking reads (current reads, whatever the isolation level): inside a Host root the row locks of the
                // language and of every link followed are held until the root ends, so a concurrent change of any of
                // them waits (or, crossing ours, is rolled back by the database as a deadlock) instead of being missed.
                if ($scope->hostWork(fn(): int|false|null => $this->lockedFallbackOf($id)) === false) {
                    $result = false;
                } else {
                    $visited = [];
                    $current = $fallbackLanguageId;
                    $cycle = false;

                    while ($current !== null && !isset($visited[$current])) {
                        if ($current === $id) {
                            $cycle = true;
                            break;
                        }

                        $visited[$current] = true;
                        $next = $scope->hostWork(fn(): int|false|null => $this->lockedFallbackOf($current));
                        $current = $next === false ? null : $next;
                    }

                    $result = $cycle ? null : $operation->run($this->pdo, $scope, $plan, $id, ['fallback_language_id' => $fallbackLanguageId]);
                }
            } catch (\Throwable $first) {
                // Only the matched update's own first failure can qualify the cleanup (a confirmed rollback and idle
                // end in Basic use, or a confirmed local undo inside the Host's root); a failure of trusted Host work has already stopped the resource. The release runs at most
                // once and only on the persistence library's proof: never a blind release, retry or reuse.
                if ($operation->isOwnFailure($first)) {
                    $scope->stopAfterCompositeFailure($first, fn() => $this->releaseFallbackLock($name));
                }

                throw $first;
            }

            $scope->hostWork(fn(): null => $this->releaseFallbackLock($name));

            return $result;
        });
    }

    /** Only the scalar results `1` and `'1'` prove that MySQL/MariaDB granted or released the named lock. */
    private function isAffirmativeLockResult(mixed $value): bool
    {
        return $value === 1 || $value === '1';
    }

    private function closeLockCursor(PDOStatement $statement, string $operation): void
    {
        PdoStatements::closeCursor($statement, $operation);
    }

    /**
     * Trusted Host work of the resource scope: an affirmative `GET_LOCK` with its cursor closed, or a genuine throw.
     *
     * @throws LanguageStorageException
     */
    private function acquireFallbackLock(string $name): null
    {
        $lock = PdoStatements::prepare($this->pdo, 'SELECT GET_LOCK(' . $name . ', :wait) AS acquired');
        PdoStatements::execute($lock, ['wait' => self::FALLBACK_LOCK_WAIT_SECONDS]);
        $row = PdoStatements::fetchRow($lock);
        $owned = $this->isAffirmativeLockResult($row['acquired'] ?? null);
        $this->closeLockCursor($lock, 'fallback lock cursor');

        if (!$owned) {
            throw LanguageStorageException::statementFailed('fallback lock');
        }

        return null;
    }

    /**
     * Trusted Host work: an affirmative `RELEASE_LOCK` with its cursor closed, or a genuine throw.
     *
     * @throws LanguageStorageException
     */
    private function releaseFallbackLock(string $name): null
    {
        $statement = PdoStatements::query($this->pdo, 'SELECT RELEASE_LOCK(' . $name . ') AS released');
        $row = PdoStatements::fetchRow($statement);
        $this->closeLockCursor($statement, 'fallback lock cursor');

        if ($row === null || !$this->isAffirmativeLockResult($row['released'] ?? null)) {
            throw LanguageStorageException::statementFailed('fallback lock release');
        }

        return null;
    }

    /**
     * Locking read of one language's fallback link: `false` when no such language, `null` when it has none.
     *
     * @throws LanguageStorageException
     */
    private function lockedFallbackOf(int $id): int|false|null
    {
        $statement = PdoStatements::prepare($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = :id FOR UPDATE');
        PdoStatements::execute($statement, ['id' => $id]);
        $row = PdoStatements::fetchRow($statement);
        $this->closeLockCursor($statement, 'fallback lock cursor');

        if ($row === null) {
            return false;
        }

        return ($row['fallback_language_id'] ?? null) === null
            ? null
            : PdoStatements::integer($row['fallback_language_id'], 'maa_language_core_languages', 1);
    }

    /** Settled matched mutation: sets `fallback_language_id` to `null`; `false` when no row exists for `$languageId`. */
    public function clearFallbackLanguage(int $languageId): bool
    {
        return $this->updateLanguage($languageId, ['fallback_language_id' => null]);
    }

    /** Validates via {@see LanguageColumnLimits::name}, then a settled matched mutation; `false` when no row exists. */
    public function updateName(int $id, string $name): bool
    {
        LanguageColumnLimits::name($name);

        return $this->updateLanguage($id, ['name' => $name]);
    }

    /**
     * Validates via {@see LanguageColumnLimits::code}, then a matched UPDATE with duplicate-key attribution; `false`
     * when no row exists; throws {@see LanguageAlreadyExistsException} when the UPDATE raises a verified duplicate.
     */
    public function updateCode(int $id, string $code): bool
    {
        LanguageColumnLimits::code($code);

        $operation = PdoMatchedUpdate::operation();

        try {
            return $operation->execute($this->pdo, self::TABLE, 'id', self::WRITABLE, $id, ['code' => $code]);
        } catch (\Throwable $failure) {
            // A duplicate code only when the persistence evidence proves the intended UPDATE execute raised it.
            throw $operation->isVerifiedDuplicate($failure) ? new LanguageAlreadyExistsException($code, $failure) : $failure;
        }
    }

    /**
     * The identity read shared by the id and code lookups: the retirement fence, one SELECT on a fixed identity column
     * (with a fixed `FOR UPDATE` suffix for the locking reads, which rely on the caller's transaction), the cursor
     * closed before the row is mapped.
     *
     * @param 'id'|'code' $column a fixed identity column chosen by the caller, never input
     */
    private function identityBy(string $column, int|string $value, bool $forUpdate): ?LanguageDTO
    {
        LanguageCoreMatchedMutations::fence($this->pdo);
        $sql = 'SELECT id, name, code, is_active, fallback_language_id, created_at, updated_at
                FROM maa_language_core_languages WHERE ' . $column . ' = :' . $column . ' LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : '');

        $stmt = PdoStatements::prepare($this->pdo, $sql);

        PdoStatements::execute($stmt, [$column => $value]);

        $row = PdoStatements::fetchRow($stmt);
        PdoStatements::closeCursor($stmt, 'language read cursor');
        if ($row === null) {
            return null;
        }

        return LanguageRowMapper::language($row);
    }

    /**
     * The matched update through the shared persistence owner (see `LanguageCoreMatchedMutations`): a settled locking
     * lookup, then one UPDATE only when the language exists.
     *
     * @param array<string, int|string|bool|null> $assignments
     */
    private function updateLanguage(int $id, array $assignments): bool
    {
        return PdoMatchedUpdate::operation()->execute($this->pdo, self::TABLE, 'id', self::WRITABLE, $id, $assignments);
    }
}
