<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository\Pdo;

use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner;
use PDO;

/**
 * The eight matched updates of the package, delegated to the shared persistence owner: a locking lookup of the target
 * by its unsigned INT identity, then (only when it exists) one UPDATE, settled by the persistence library. Nothing of
 * the matched-mutation engine is reimplemented here, and no SQL is sent before the library admitted the connection.
 *
 * @internal
 */
final class PdoMatchedUpdate
{
    private ?\Throwable $failure = null;

    private ?MatchedMutationFailureEvidenceDTO $evidence = null;

    private function __construct() {}

    /**
     * A fresh handle for one operation: it remembers the exact first failure and the persistence evidence about it, so
     * that every decision about the failure rests on the library's source evidence (never on a type, a stage or a
     * driver code alone).
     */
    public static function operation(): self
    {
        return new self();
    }

    /**
     * One matched update outside any scope of the caller (the exact failure escapes untranslated): through the owner directly once the schema is known, and
     * after a short resource scope (which admits the connection first) for the first update of a connection.
     *
     * @param list<string> $writable
     * @param array<string, int|string|bool|null> $assignments
     */
    public function execute(PDO $pdo, string $table, string $keyColumn, array $writable, int $id, array $assignments): bool
    {
        $gate = LanguageCoreMatchedMutations::for($pdo);
        $owner = $gate->owner();

        if (!$gate->hasSchema()) {
            // The first update of a connection reads the database name as trusted work in a short resource scope of its
            // own, which ends (handed back) before the update: a failure of the update itself never stops this scope.
            $owner->scope(static function (PdoMatchedMutationOwner $scope) use ($gate): null {
                $gate->adoptSchema($scope);

                return null;
            });
        }

        return $this->run($pdo, $owner, $gate->plan($table, $keyColumn, $writable), $id, $assignments);
    }

    /**
     * {@see self::execute()} whose own first failure leaves as the package's translated failure (see `translate`).
     *
     * @param list<string> $writable
     * @param array<string, int|string|bool|null> $assignments
     */
    public function executeTranslated(PDO $pdo, string $table, string $keyColumn, array $writable, int $id, array $assignments): bool
    {
        try {
            return $this->execute($pdo, $table, $keyColumn, $writable, $id, $assignments);
        } catch (\Throwable $failure) {
            throw $this->translate($failure);
        }
    }

    /**
     * Runs the matched update through `$owner` (the shared owner or the scope/root context it passed): `true` when the
     * target exists (also when no value changed), `false` when the settled lookup found none (no UPDATE is sent).
     * The exact first failure is rethrown unchanged after its evidence is recorded for the Host.
     *
     * @param array<string, int|string|bool|null> $assignments
     */
    public function run(PDO $pdo, PdoMatchedMutationOwner $owner, SafeMatchedIdentityMutationPlan $plan, int $id, array $assignments): bool
    {
        $attempt = $owner->newAttempt();
        $gate = LanguageCoreMatchedMutations::for($pdo);

        try {
            $matched = $attempt->runByIntegerLookup($pdo, $plan, $id, $assignments);
        } catch (\Throwable $failure) {
            $this->failure = $failure;
            $this->evidence = $owner->failureOf($attempt, $failure);
            $gate->recordAttempt($attempt->settlement(), $this->evidence);

            throw $failure;
        }

        $gate->recordAttempt($attempt->settlement(), null);

        return $matched;
    }

    /** Whether `$failure` is exactly this operation's first failure. */
    public function isOwnFailure(\Throwable $failure): bool
    {
        return $this->failure === $failure;
    }

    /** Whether the library's evidence for this operation's first failure verifies a duplicate key of the intended UPDATE execute. */
    public function isVerifiedDuplicate(\Throwable $failure): bool
    {
        return $this->failure === $failure && $this->evidence?->verifiedTargetExecuteDuplicate === true;
    }

    /**
     * The package's failure for a throwable: only this operation's own first failure that the persistence evidence
     * attributes to the library or to a driver-returned failure becomes a `LanguageStorageException` whose previous
     * cause is that real exception. The library raises two types for such failures: `MatchedMutationExecutionException`
     * (the engine's own) and `TransactionExecutionException` (its attempt's detected paths, such as an admission
     * contradiction or a missing terminal handoff); both are mapped only on the evidence of this operation's own first
     * failure, never by type alone. An external Throwable (a warning handler's, a driver's), an unattributed failure,
     * a configuration or lifecycle refusal and anything of the trusted Host work escape unchanged.
     */
    public function translate(\Throwable $failure): \Throwable
    {
        if ($this->failure !== $failure || !($failure instanceof MatchedMutationExecutionException || $failure instanceof TransactionExecutionException)) {
            return $failure;
        }

        $source = $this->evidence?->source;

        return $source === MatchedMutationFailureSourceEnum::LibraryDetected || $source === MatchedMutationFailureSourceEnum::DriverReturnedFailure
            ? LanguageStorageException::statementFailed('update', $failure)
            : $failure;
    }
}
