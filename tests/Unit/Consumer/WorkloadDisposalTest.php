<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Consumer;

use Maatify\LanguageCore\Tests\Consumer\Lib\WorkloadDisposal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/Consumer/Lib/WorkloadDisposal.php';

/**
 * The fail-closed cleanup decision of the Consumer Verification Harness, with test-only probes (simulated evidence, not a
 * native server): the destructive cleanup runs only after an AFFIRMATIVE end of every workload session.
 */
final class WorkloadDisposalTest extends TestCase
{
    /** @return array<string, array{list<mixed>, callable(int): mixed}> */
    public static function unconfirmed(): array
    {
        return [
            'no known session' => [[], static fn(int $s): int => 0],
            'unknown identity' => [[null], static fn(int $s): int => 0],
            'non-positive identity' => [[0], static fn(int $s): int => 0],
            'string identity' => [['12'], static fn(int $s): int => 0],
            'probe throws' => [[12], static function (int $s): int {
                throw new \RuntimeException('the probe is unavailable');
            }],
            'probe returns false' => [[12], static fn(int $s): bool => false],
            'probe returns null' => [[12], static fn(int $s): mixed => null],
            'probe returns a non-integer string' => [[12], static fn(int $s): string => '0'],
            'session still alive after the budget' => [[12], static fn(int $s): int => 1],
            'one of two sessions still alive' => [[12, 13], static fn(int $s): int => $s === 13 ? 1 : 0],
        ];
    }

    /**
     * @param list<mixed> $sessions
     * @param callable(int): mixed $probe
     */
    #[DataProvider('unconfirmed')]
    public function test_an_unconfirmed_end_never_permits_the_cleanup(array $sessions, callable $probe): void
    {
        $cleanups = 0;

        $ran = WorkloadDisposal::cleanUpAfterConfirmedEnd($sessions, static function (int $s): void {}, $probe, 3, static function (): void {}, static function () use (&$cleanups): void {
            ++$cleanups;
        });

        self::assertFalse($ran);
        self::assertSame(0, $cleanups, 'the destructive cleanup must not run without an affirmative end');
    }

    public function test_the_budget_is_bounded_and_every_wait_is_a_pause_between_probes(): void
    {
        $probes = 0;
        $pauses = 0;

        $confirmed = WorkloadDisposal::endConfirmed([12], static function (int $s): void {}, static function (int $s) use (&$probes): int {
            ++$probes;

            return 1;
        }, 4, static function () use (&$pauses): void {
            ++$pauses;
        });

        self::assertFalse($confirmed);
        self::assertSame(4, $probes);
        self::assertSame(4, $pauses);
    }

    public function test_the_cleanup_runs_once_and_only_after_every_session_was_disposed_of_and_confirmed_gone(): void
    {
        $events = [];
        $alive = [12 => 2, 13 => 0];

        $ran = WorkloadDisposal::cleanUpAfterConfirmedEnd(
            [12, 13],
            static function (int $s) use (&$events): void {
                $events[] = 'dispose ' . $s;
            },
            static function (int $s) use (&$alive, &$events): int {
                $events[] = 'probe ' . $s;

                return $alive[$s] > 0 ? $alive[$s]-- : 0;
            },
            5,
            static function (): void {},
            static function () use (&$events): void {
                $events[] = 'cleanup';
            },
        );

        self::assertTrue($ran);
        self::assertSame('cleanup', array_pop($events));
        self::assertNotContains('cleanup', $events);
        self::assertSame(['dispose 12', 'dispose 13'], array_slice($events, 0, 2), 'every session is disposed of before any probe');
        self::assertContains('probe 12', $events);
        self::assertContains('probe 13', $events);
    }

    public function test_a_failed_disposal_request_alone_is_neither_an_end_nor_blocks_an_affirmative_probe(): void
    {
        $confirmed = WorkloadDisposal::endConfirmed([12], static function (int $s): void {
            throw new \RuntimeException('unknown thread id');
        }, static fn(int $s): int => 0, 2, static function (): void {});

        self::assertTrue($confirmed, 'a session that is already gone is confirmed by the probe, not by the request');
    }
}
