<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Repository\Pdo;

use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner;
use PDO;

/**
 * The five matched updates of the package, delegated to the shared persistence owner: a locking lookup of the target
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
     * One matched update (the exact failure escapes untranslated): through the shared owner directly when the schema is
     * known, or after a short dedicated resource scope to admit the connection and read the schema (for the first update
     * on this connection). The update never joins a raw caller transaction. Within a Professional retained root the
     * update runs outside `hostWork`; it is not designed to run inside `hostWork`. The brief schema scope ends (handed
     * back) before the matched operation runs.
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
}
