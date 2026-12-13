<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Integration;

use Maatify\LanguageCore\Tests\Integration\Support\RetainedRootGuard;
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
}
