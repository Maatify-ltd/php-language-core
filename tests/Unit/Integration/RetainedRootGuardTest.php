<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Integration;

use Maatify\LanguageCore\Tests\Integration\Support\RetainedRootGuard;
use Maatify\PhpPersistence\Transaction\DTO\TransactionAttemptSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptCleanupStatusEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptConnectionObservationEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOperationOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOwnershipEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Controlled (simulated) evidence of the non-handback cleanup decision of the integration tests: no native fault is
 * induced here, the probes are test-only.
 */
final class RetainedRootGuardTest extends TestCase
{
    public function test_a_confirmed_handback_permits_the_cleanup_without_any_session_disposal(): void
    {
        $disposed = 0;
        $guard = new RetainedRootGuard(static function (int $s) use (&$disposed): void {
            ++$disposed;
        }, static fn(int $s): int => 0);
        $guard->registerIdentity(41);
        $guard->noteHandback(true);

        self::assertTrue($guard->cleanupPermitted());
        self::assertSame(0, $disposed);
    }

    public function test_an_unconfirmed_handback_disposes_of_the_session_and_permits_the_cleanup_only_after_its_confirmed_end(): void
    {
        $events = [];
        $alive = 2;
        $guard = new RetainedRootGuard(static function (int $s) use (&$events): void {
            $events[] = 'dispose ' . $s;
        }, static function (int $s) use (&$alive, &$events): int {
            $events[] = 'probe';

            return $alive > 0 ? $alive-- : 0;
        });
        $guard->registerIdentity(41);
        $guard->noteHandback(false);

        self::assertTrue($guard->cleanupPermitted());
        self::assertSame('dispose 41', $events[0]);
        self::assertSame('probe', $events[1]);
    }

    public function test_an_unconfirmed_handback_with_a_session_that_does_not_end_never_permits_the_cleanup(): void
    {
        $guard = new RetainedRootGuard(static function (int $s): void {}, static fn(int $s): int => 1);
        $guard->registerIdentity(41);
        $guard->noteHandback(false);

        self::assertFalse($guard->cleanupPermitted());
    }

    public function test_an_unconfirmed_handback_with_an_unknown_session_never_permits_the_cleanup(): void
    {
        $guard = new RetainedRootGuard(static function (int $s): void {}, static fn(int $s): int => 0);
        $guard->registerIdentity(null);
        $guard->noteHandback(false);

        self::assertFalse($guard->cleanupPermitted());
    }

    public function test_an_unavailable_probe_is_not_an_end(): void
    {
        $guard = new RetainedRootGuard(static function (int $s): void {}, static function (int $s): int {
            throw new \RuntimeException('probe unavailable');
        });
        $guard->registerIdentity(41);
        $guard->noteHandback(false);

        self::assertFalse($guard->cleanupPermitted());
    }

    private static function receipt(TransactionAttemptOwnershipEnum $ownership, TransactionAttemptTransactionOutcomeEnum $outcome, TransactionAttemptHostActionEnum $action): TransactionAttemptSettlementDTO
    {
        return new TransactionAttemptSettlementDTO(
            $ownership,
            TransactionAttemptOperationOutcomeEnum::NotRun,
            $outcome,
            TransactionAttemptConnectionObservationEnum::NotObserved,
            $action,
            null,
            TransactionAttemptCleanupStatusEnum::NotNeeded,
            null,
            null,
            null,
            null,
            null,
        );
    }

    /** @return array<string, array{TransactionAttemptSettlementDTO|null, bool}> */
    public static function receipts(): array
    {
        $none = TransactionAttemptHostActionEnum::None;
        $owned = TransactionAttemptOwnershipEnum::Owned;

        return [
            'committed, None' => [self::receipt($owned, TransactionAttemptTransactionOutcomeEnum::Committed, $none), true],
            'rolled back, None' => [self::receipt($owned, TransactionAttemptTransactionOutcomeEnum::RolledBack, $none), true],
            'a known refusal: None with NotAdmitted / NotStarted (settles nothing, takes over no raw transaction)' => [self::receipt(TransactionAttemptOwnershipEnum::NotAdmitted, TransactionAttemptTransactionOutcomeEnum::NotStarted, $none), false],
            'NotStarted outcome, None' => [self::receipt($owned, TransactionAttemptTransactionOutcomeEnum::NotStarted, $none), false],
            'not owned pending, None' => [self::receipt($owned, TransactionAttemptTransactionOutcomeEnum::NotOwnedPending, $none), false],
            'unknown, StopAndReconcile' => [self::receipt($owned, TransactionAttemptTransactionOutcomeEnum::Unknown, TransactionAttemptHostActionEnum::StopAndReconcileConnection), false],
            'lost, StopAndReconcile' => [self::receipt($owned, TransactionAttemptTransactionOutcomeEnum::Lost, TransactionAttemptHostActionEnum::StopAndReconcileConnection), false],
            'rolled back but a host action is required' => [self::receipt($owned, TransactionAttemptTransactionOutcomeEnum::RolledBack, TransactionAttemptHostActionEnum::ResolveHostScope), false],
            'no receipt' => [null, false],
        ];
    }

    /** The receipt-to-decision boundary, with controlled (constructed, not native) receipts: used on return and on throw. */
    #[DataProvider('receipts')]
    public function test_only_an_admitted_owned_end_with_host_action_none_is_a_confirmed_handback(?TransactionAttemptSettlementDTO $receipt, bool $expected): void
    {
        self::assertSame($expected, RetainedRootGuard::handbackConfirmed($receipt));
    }

    public function test_an_unknown_identity_blocks_the_cleanup_even_when_no_unconfirmed_handback_was_recorded(): void
    {
        $guard = new RetainedRootGuard(static function (int $s): void {}, static fn(int $s): int => 0);
        $guard->registerIdentity(41);
        $guard->registerIdentity(null);

        self::assertFalse($guard->cleanupPermitted(), 'a workload whose registration did not resolve is never implicitly cleared');
    }

    public function test_a_known_registry_with_a_confirmed_handback_and_an_empty_registry_permit_the_cleanup(): void
    {
        $probed = 0;
        $guard = new RetainedRootGuard(static function (int $s): void {}, static function (int $s) use (&$probed): int {
            ++$probed;

            return 0;
        });
        self::assertTrue($guard->cleanupPermitted(), 'no workload ever started');
        $guard->registerIdentity(41);
        self::assertTrue($guard->cleanupPermitted());
        self::assertSame(0, $probed);
    }

    public function test_requiring_end_evidence_demands_the_proof_only_when_a_workload_was_registered(): void
    {
        $none = new RetainedRootGuard(static function (int $s): void {}, static fn(int $s): int => 1);
        $none->requireEndEvidence();
        self::assertTrue($none->cleanupPermitted(), 'nothing registered: no workload ever started');

        $alive = new RetainedRootGuard(static function (int $s): void {}, static fn(int $s): int => 1);
        $alive->registerIdentity(41);
        $alive->requireEndEvidence();
        self::assertFalse($alive->cleanupPermitted(), 'a registered session that is still alive blocks the cleanup');

        $gone = new RetainedRootGuard(static function (int $s): void {}, static fn(int $s): int => 0);
        $gone->registerIdentity(41);
        $gone->requireEndEvidence();
        self::assertTrue($gone->cleanupPermitted(), 'a registered session affirmatively gone permits it');
    }
}
