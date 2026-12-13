<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Consumer\Lib;

/**
 * The decision of the Consumer Verification Harness before its destructive fixture cleanup: the cleanup runs only after
 * every workload session that could hold pending work is AFFIRMATIVELY gone. An unavailable probe, an invalid probe
 * result, an exhausted confirmation budget, an unknown session identity or no known session at all is never proof of
 * an end, so the cleanup is skipped and the disposable instance is left to the existing orchestration.
 *
 * Plain PHP with no dependency, driven through callables so the Unit tests can prove the negative paths with test-only
 * probes (simulated evidence; the harness feeds it the real server probe).
 */
final class WorkloadDisposal
{
    /**
     * @param list<mixed> $sessions the server-side identities of every workload connection of the run
     * @param callable(int): void $dispose asks the server to end one session (a failure is not an end, and not a proof of one)
     * @param callable(int): mixed $liveCount the number of live sessions with that identity: only the integer 0 is an end
     * @param callable(): void $pause the wait between two probes
     * @param callable(): void $cleanup the destructive fixture cleanup
     * @return bool whether the cleanup ran (it ran only after a confirmed end of every session)
     */
    public static function cleanUpAfterConfirmedEnd(array $sessions, callable $dispose, callable $liveCount, int $attempts, callable $pause, callable $cleanup): bool
    {
        if (!self::endConfirmed($sessions, $dispose, $liveCount, $attempts, $pause)) {
            return false;
        }

        $cleanup();

        return true;
    }

    /**
     * @param list<mixed> $sessions
     * @param callable(int): void $dispose
     * @param callable(int): mixed $liveCount
     * @param callable(): void $pause
     */
    public static function endConfirmed(array $sessions, callable $dispose, callable $liveCount, int $attempts, callable $pause): bool
    {
        if ($sessions === [] || $attempts < 1) {
            return false;
        }

        $identities = [];
        foreach ($sessions as $session) {
            if (!is_int($session) || $session < 1) {
                return false;
            }
            $identities[] = $session;
        }

        foreach ($identities as $session) {
            try {
                $dispose($session);
            } catch (\Throwable) {
                // Not an end and not proof of one: only the probe below decides.
            }
        }

        foreach ($identities as $session) {
            $ended = false;
            for ($attempt = 0; $attempt < $attempts; ++$attempt) {
                try {
                    $count = $liveCount($session);
                } catch (\Throwable) {
                    return false;
                }

                if ($count === 0) {
                    $ended = true;
                    break;
                }

                if (!is_int($count)) {
                    return false;
                }

                $pause();
            }

            if (!$ended) {
                return false;
            }
        }

        return true;
    }
}
