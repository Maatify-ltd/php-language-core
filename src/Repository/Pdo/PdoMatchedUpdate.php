<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository\Pdo;

use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationAttempt;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain;
use PDO;

/**
 * The eight matched updates of the package, delegated to the shared persistence owner: a locking lookup of the target
 * by its unsigned INT identity, then (only when it exists) one UPDATE, settled by the persistence library. Nothing of
 * the matched-mutation engine is reimplemented here.
 *
 * @internal
 */
final class PdoMatchedUpdate
{
    private const string MAX_IDENTITY = '4294967295';

    /** @var array{0: PdoBoundMatchedMutationAttempt|null, 1: \Throwable|null} */
    private array $trace = [null, null];

    private function __construct() {}

    /**
     * A fresh handle for one operation: it remembers the attempt and its exact first failure so that the caller can
     * ask the owner for the failure's evidence (never a status or driver code alone).
     */
    public static function operation(): self
    {
        return new self();
    }

    /**
     * The reviewed plan of one table for the connection's current database. The database name is read at each
     * operation (never cached) so that a changed default database cannot redirect a write; the Host must not change it
     * while an operation runs.
     *
     * @param list<string> $writable
     *
     * @throws LanguageStorageException
     */
    public static function plan(PDO $pdo, string $table, string $keyColumn, array $writable): SafeMatchedIdentityMutationPlan
    {
        $statement = PdoStatements::query($pdo, 'SELECT DATABASE() AS schema_name');
        try {
            $row = PdoStatements::fetchRow($statement);
        } finally {
            $statement->closeCursor();
        }

        $schema = $row['schema_name'] ?? null;
        if (!is_string($schema) || $schema === '') {
            throw LanguageStorageException::statementFailed('database');
        }

        return new SafeMatchedIdentityMutationPlan($schema, $table, [$keyColumn => MatchedMutationIdentityDomain::integer('0', self::MAX_IDENTITY)], $writable);
    }

    /**
     * Runs the matched update through `$owner` (the shared owner or the scope/root context it passed): `true` when the
     * target exists (also when no value changed), `false` when the settled lookup found none (no UPDATE is sent).
     * The exact first failure is rethrown unchanged after its receipt is recorded for the Host.
     *
     * @param array<string, int|string|bool|null> $assignments
     */
    public function run(PDO $pdo, PdoMatchedMutationOwner $owner, SafeMatchedIdentityMutationPlan $plan, int $id, array $assignments): bool
    {
        $attempt = $owner->newAttempt();
        $this->trace = [$attempt, null];

        try {
            return $attempt->runByIntegerLookup($pdo, $plan, $id, $assignments);
        } catch (\Throwable $failure) {
            $this->trace[1] = $failure;
            LanguageCoreMatchedMutations::for($pdo)->recordFailure($attempt->settlement());

            throw $failure;
        }
    }

    /** Whether `$failure` is exactly this operation's first failure. */
    public function isOwnFailure(\Throwable $failure): bool
    {
        return $this->trace[1] === $failure;
    }

    /** Whether `$failure` is verified, from the persistence evidence, as a duplicate key of the intended UPDATE execute. */
    public function isVerifiedDuplicate(PdoMatchedMutationOwner $owner, \Throwable $failure): bool
    {
        $attempt = $this->trace[0];

        return $attempt !== null && $this->trace[1] === $failure && $owner->failureOf($attempt, $failure)?->verifiedTargetExecuteDuplicate === true;
    }

    /**
     * The package's failure for an exact first failure: the library-detected or driver-returned failure of the
     * persistence engine becomes a `LanguageStorageException` whose previous cause is that real exception (no driver
     * error is invented); every other throwable, a genuine `PDOException` included, is returned unchanged.
     */
    public static function translate(\Throwable $failure): \Throwable
    {
        return $failure instanceof MatchedMutationExecutionException ? LanguageStorageException::statementFailed('update', $failure) : $failure;
    }
}
