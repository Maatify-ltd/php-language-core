<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration\Support;

use Maatify\LanguageCore\Tests\Consumer\Lib\WorkloadDisposal;
use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOwnershipEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationTransaction;
use PDO;

/**
 * Test-owned cleanup decision for a test that runs a retained bound root on its own workload connection.
 *
 * The root's AUTHENTIC receipt (read on return and on throw, the primary failure always kept) decides whether the
 * connection was handed back. `PDO::inTransaction()` is never the evidence. When the handback is not confirmed, no raw
 * rollback or reuse follows: the workload sessions are disposed of through an independent connection and the
 * destructive fixture cleanup is permitted only after the end of every registered session is affirmatively confirmed
 * (the harness' own `WorkloadDisposal` decision); otherwise the cleanup is skipped and the disposable instance is left
 * to the existing orchestration. No production session management is involved.
 */
final class RetainedRootGuard
{
    /** @var array<int, mixed> */
    private array $sessions = [];

    private bool $handbackUnconfirmed = false;

    /**
     * @param (callable(int): void)|null $dispose asks the server to end one session; default: `KILL` on an independent connection
     * @param (callable(int): mixed)|null $liveCount live sessions with that identity; default: the process list of an independent connection
     */
    public function __construct(private readonly mixed $dispose = null, private readonly mixed $liveCount = null) {}

    /** Accounts for a workload connection (its identity stays unknown, and forbids the cleanup, when it cannot be read). */
    public function register(PDO $workload): void
    {
        WorkloadDisposal::register(
            $this->sessions,
            static fn(): PDO => $workload,
            static fn(PDO $connection): int => IntegrationDatabase::integer($connection, 'SELECT CONNECTION_ID()'),
        );
    }

    /** Accounts for a workload session by identity (an unknown identity forbids the destructive cleanup). */
    public function registerIdentity(mixed $identity): void
    {
        $this->sessions[] = $identity;
    }

    /** Runs the retained root, records its terminal handback on return AND on throw, and rethrows the primary failure. */
    public function run(PdoBoundMatchedMutationTransaction $root, callable $unit): void
    {
        try {
            $root->run($unit);
        } catch (\Throwable $primary) {
            $this->noteHandback(self::handbackConfirmed($root->failureOf($primary)));

            throw $primary;
        }

        $this->noteHandback(self::handbackConfirmed($root->settlement()));
    }

    /**
     * The one affirmative rule, the same on return and on throw: only a receipt of an ADMITTED root that ended its own
     * transaction (committed or rolled back) with host action `None` is a confirmed handback. A missing receipt, a known
     * refusal (`None` with `NotAdmitted` / `NotStarted`, which settles nothing and does not take over an existing raw
     * transaction), a pending, lost or unknown outcome and any host action other than `None` are not.
     */
    public static function handbackConfirmed(?TransactionAttemptSettlementDTO $receipt): bool
    {
        return $receipt !== null
            && $receipt->hostAction === TransactionAttemptHostActionEnum::None
            && $receipt->ownership !== TransactionAttemptOwnershipEnum::NotAdmitted
            && ($receipt->transactionOutcome === TransactionAttemptTransactionOutcomeEnum::Committed
                || $receipt->transactionOutcome === TransactionAttemptTransactionOutcomeEnum::RolledBack);
    }

    /**
     * The conservative teardown policy, whether the test exits by success or by failure: every REGISTERED workload session
     * must be disposed of and its end confirmed before the destructive cleanup. With nothing registered no workload ever
     * started, so there is nothing to prove.
     */
    public function requireEndEvidence(): void
    {
        if ($this->sessions !== []) {
            $this->handbackUnconfirmed = true;
        }
    }

    /**
     * Records an unconfirmed handback. The unconfirmed flag is sticky: a later confirmed handback does not clear it.
     * Call on every return and throw of `run()`.
     */
    public function noteHandback(bool $confirmed): void
    {
        if (!$confirmed) {
            $this->handbackUnconfirmed = true;
        }
    }

    /**
     * Whether the destructive fixture cleanup may run: after a confirmed handback, only when every registered session
     * also carries a positive-integer identity (an unknown identity carries the same guard as an unconfirmed handback);
     * after an unconfirmed handback, only once every registered workload session is affirmatively gone.
     */
    public function cleanupPermitted(): bool
    {
        // A registered session whose identity is unknown is a resource whose end cannot be proven: it takes the same path as
        // an unconfirmed handback (an empty registry with a confirmed handback proves no workload ever started).
        $unknownIdentity = false;
        foreach ($this->sessions as $session) {
            if (!is_int($session) || $session < 1) {
                $unknownIdentity = true;
            }
        }
        if (!$this->handbackUnconfirmed && !$unknownIdentity) {
            return true;
        }

        $observer = null;
        $dispose = $this->dispose ?? static function (int $session) use (&$observer): void {
            $observer ??= IntegrationDatabase::another();
            $observer->exec('KILL ' . $session);
        };
        $liveCount = $this->liveCount ?? static function (int $session) use (&$observer): ?int {
            $observer ??= IntegrationDatabase::another();
            $count = IntegrationDatabase::scalar($observer, 'SELECT COUNT(*) FROM information_schema.processlist WHERE id = ' . $session);

            return is_int($count) ? $count : (is_string($count) && preg_match('/^(0|[1-9][0-9]*)$/', $count) === 1 ? (int) $count : null);
        };

        return WorkloadDisposal::endConfirmed($this->sessions, $dispose, $liveCount, 100, static function (): void {
            usleep(50_000);
        });
    }
}
