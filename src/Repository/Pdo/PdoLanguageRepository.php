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
use PDO;
use PDOStatement;
use Maatify\LanguageCore\Exception\LanguageAlreadyExistsException;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Repository\LanguageColumnLimits;

/**
 * PDO implementation of `LanguageRepositoryInterface` on table `maa_language_core_languages`; see the interface for the result of each operation.
 */
final readonly class PdoLanguageRepository implements LanguageRepositoryInterface
{
    /** Seconds `linkFallbackUnlessCycle` waits for another fallback change to finish before it fails. */
    private const int FALLBACK_LOCK_WAIT_SECONDS = 5;

    /**
     * @param PDO $pdo the Host's connection, used as given: this class opens no transaction of its own. Use a connection in `PDO::ERRMODE_EXCEPTION` (see the Package Reference, Failure Handling).
     */
    public function __construct(
        private PDO $pdo,
    ) {}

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

        $sql = 'INSERT INTO maa_language_core_languages (name, code, is_active, fallback_language_id)
                VALUES (:name, :code, :is_active, :fallback_language_id)';

        $stmt = PdoStatements::prepare($this->pdo, $sql);

        try {
            PdoStatements::execute($stmt, [
                'name' => $name,
                'code' => $code,
                'is_active' => $isActive ? 1 : 0,
                'fallback_language_id' => $fallbackLanguageId,
            ]);
        } catch (\PDOException|LanguageStorageException $e) {
            throw $this->duplicateCodeOrOriginal($e, $code);
        }

        $rawId = $this->pdo->lastInsertId();
        $id = (int) $rawId;

        if ($id <= 0 || (string) $id !== $rawId) {
            throw LanguageStorageException::statementFailed('insert returned no id');
        }

        return $id;
    }

    public function getById(int $id): ?LanguageDTO
    {
        $sql = 'SELECT id, name, code, is_active, fallback_language_id, created_at, updated_at
                FROM maa_language_core_languages WHERE id = :id LIMIT 1';

        $stmt = PdoStatements::prepare($this->pdo, $sql);

        PdoStatements::execute($stmt, ['id' => $id]);

        $row = PdoStatements::fetchRow($stmt);
        if ($row === null) {
            return null;
        }

        return LanguageRowMapper::language($row);
    }

    public function getByIdForUpdate(int $id): ?LanguageDTO
    {
        $sql = 'SELECT id, name, code, is_active, fallback_language_id, created_at, updated_at
                FROM maa_language_core_languages WHERE id = :id LIMIT 1 FOR UPDATE';

        $stmt = PdoStatements::prepare($this->pdo, $sql);

        PdoStatements::execute($stmt, ['id' => $id]);

        $row = PdoStatements::fetchRow($stmt);
        if ($row === null) {
            return null;
        }

        return LanguageRowMapper::language($row);
    }

    public function getByCode(string $code): ?LanguageDTO
    {
        $sql = 'SELECT id, name, code, is_active, fallback_language_id, created_at, updated_at
                FROM maa_language_core_languages WHERE code = :code LIMIT 1';

        $stmt = PdoStatements::prepare($this->pdo, $sql);

        PdoStatements::execute($stmt, ['code' => $code]);

        $row = PdoStatements::fetchRow($stmt);
        if ($row === null) {
            return null;
        }

        return LanguageRowMapper::language($row);
    }

    public function listAll(): LanguageCollectionDTO
    {
        $sql = 'SELECT id, name, code, is_active, fallback_language_id, created_at, updated_at
                FROM maa_language_core_languages ORDER BY id ASC';

        $stmt = PdoStatements::query($this->pdo, $sql);

        return new LanguageCollectionDTO(array_map(LanguageRowMapper::language(...), PdoStatements::allRows($stmt)));
    }

    public function setActive(int $id, bool $isActive): bool
    {
        return $this->updateLanguage('UPDATE maa_language_core_languages SET is_active = :is_active WHERE id = :id', $id, ['is_active' => $isActive ? 1 : 0]);
    }

    /**
     * The unguarded write of a fallback link on an existing row. Private on purpose: the only public way to change the link of an existing language is `linkFallbackUnlessCycle`, which refuses a cycle (`create` gives a new row its initial link; a new row has no incoming link, so it cannot close one).
     */
    private function writeFallbackLanguage(int $id, ?int $fallbackLanguageId): bool
    {
        return $this->updateLanguage('UPDATE maa_language_core_languages SET fallback_language_id = :fallback_language_id WHERE id = :id', $id, ['fallback_language_id' => $fallbackLanguageId]);
    }

    public function linkFallbackUnlessCycle(int $id, int $fallbackLanguageId): ?bool
    {
        LanguageColumnLimits::unsignedIdentity('fallback_language_id', $fallbackLanguageId);

        $name = "CONCAT('maatify_language_core_fallback:', MD5(COALESCE(DATABASE(), '')))";
        $owned = false;
        $result = null;
        $primaryFailure = null;

        try {
            $lock = PdoStatements::prepare($this->pdo, 'SELECT GET_LOCK(' . $name . ', :wait) AS acquired');
            try {
                PdoStatements::execute($lock, ['wait' => self::FALLBACK_LOCK_WAIT_SECONDS]);
                $row = PdoStatements::fetchRow($lock);
            } catch (\Throwable $failure) {
                $this->closeDiscardedCursor($lock);
                throw $failure;
            }
            // Ownership is recorded before the close: a close failure must still release the confirmed acquisition.
            $owned = $this->isAffirmativeLockResult($row['acquired'] ?? null);
            $this->closeLockCursor($lock, 'fallback lock cursor');

            if (!$owned) {
                throw LanguageStorageException::statementFailed('fallback lock');
            }

            // Locking reads (current reads, whatever the isolation level): inside a caller-owned transaction the row
            // locks of the language and of every link followed are held until the caller ends it, so a concurrent change
            // of any of them waits (or, crossing ours, is rolled back by the database as a deadlock) instead of being missed.
            if ($this->lockedFallbackOf($id) === false) {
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
                    $next = $this->lockedFallbackOf($current);
                    $current = $next === false ? null : $next;
                }

                $result = $cycle ? null : $this->writeFallbackLanguage($id, $fallbackLanguageId);
            }
        } catch (\Throwable $failure) {
            $primaryFailure = $failure;
        }

        // Exactly one release attempt for a proven acquisition, on every exit path. Its failure is raised only when
        // there is no primary failure: cleanup never replaces the failure that caused it.
        $releaseFailure = null;
        if ($owned) {
            try {
                $this->releaseFallbackLock($name);
            } catch (\Throwable $failure) {
                $releaseFailure = $failure;
            }
        }

        if ($primaryFailure !== null) {
            throw $primaryFailure;
        }
        if ($releaseFailure !== null) {
            throw $releaseFailure;
        }

        return $result;
    }

    /** Only the scalar results `1` and `'1'` prove that MySQL/MariaDB granted or released the named lock. */
    private function isAffirmativeLockResult(mixed $value): bool
    {
        return $value === 1 || $value === '1';
    }

    private function closeLockCursor(PDOStatement $statement, string $operation): void
    {
        if ($statement->closeCursor() === false) {
            throw LanguageStorageException::statementFailed($operation);
        }
    }

    /**
     * Best-effort close of a fallback statement whose operation failed. The first failure is the one that is raised:
     * a failure of this close must not hide it. No ownership is invented here, and the connection stays uncertain.
     */
    private function closeDiscardedCursor(PDOStatement $statement): void
    {
        try {
            $statement->closeCursor();
        } catch (\Throwable) {
            // The original failure is kept by the caller.
        }
    }

    /** @throws LanguageStorageException */
    private function releaseFallbackLock(string $name): void
    {
        $statement = PdoStatements::query($this->pdo, 'SELECT RELEASE_LOCK(' . $name . ') AS released');
        try {
            $row = PdoStatements::fetchRow($statement);
        } catch (\Throwable $failure) {
            $this->closeDiscardedCursor($statement);
            throw $failure;
        }
        $this->closeLockCursor($statement, 'fallback lock cursor');

        if ($row === null || !$this->isAffirmativeLockResult($row['released'] ?? null)) {
            throw LanguageStorageException::statementFailed('fallback lock release');
        }
    }

    /**
     * Locking read of one language's fallback link: `false` when no such language, `null` when it has none.
     *
     * @throws LanguageStorageException
     */
    private function lockedFallbackOf(int $id): int|false|null
    {
        $statement = PdoStatements::prepare($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = :id FOR UPDATE');
        try {
            PdoStatements::execute($statement, ['id' => $id]);
            $row = PdoStatements::fetchRow($statement);
        } catch (\Throwable $failure) {
            $this->closeDiscardedCursor($statement);
            throw $failure;
        }
        $this->closeLockCursor($statement, 'fallback lock cursor');

        if ($row === null) {
            return false;
        }

        return ($row['fallback_language_id'] ?? null) === null
            ? null
            : PdoStatements::integer($row['fallback_language_id'], 'maa_language_core_languages', 1);
    }

    public function clearFallbackLanguage(int $languageId): bool
    {
        return $this->updateLanguage('UPDATE maa_language_core_languages SET fallback_language_id = NULL WHERE id = :id', $languageId, []);
    }

    public function updateName(int $id, string $name): bool
    {
        LanguageColumnLimits::name($name);

        return $this->updateLanguage('UPDATE maa_language_core_languages SET name = :name WHERE id = :id', $id, ['name' => $name]);
    }

    public function updateCode(int $id, string $code): bool
    {
        LanguageColumnLimits::code($code);

        try {
            return $this->updateLanguage('UPDATE maa_language_core_languages SET code = :code WHERE id = :id', $id, ['code' => $code]);
        } catch (\PDOException|LanguageStorageException $e) {
            throw $this->duplicateCodeOrOriginal($e, $code);
        }
    }

    /**
     * MySQL and MariaDB report a duplicate key as driver code 1062, as a thrown `PDOException` or, on a connection that
     * is not in exception mode, in the error info of the failed statement (carried by `LanguageStorageException`). The
     * only unique key besides the primary key is the code, so a duplicate on an insert or a code update is a code that
     * is already taken (two writers can pass the service's check at the same time). Any other failure, a foreign-key
     * error included, is returned unchanged.
     */
    private function duplicateCodeOrOriginal(\PDOException|LanguageStorageException $failure, string $code): \Throwable
    {
        return PdoStatements::isDuplicateKey($failure) ? new LanguageAlreadyExistsException($code, PdoStatements::driverErrorOf($failure)) : $failure;
    }

    /**
     * @param array<string, scalar|null> $parameters values of the SET clause; `:id` is added
     */
    private function updateLanguage(string $sql, int $id, array $parameters): bool
    {
        return PdoStatements::update(
            $this->pdo,
            $sql,
            $parameters + ['id' => $id],
            'SELECT 1 FROM maa_language_core_languages WHERE id = :id',
            ['id' => $id],
        );
    }
}
