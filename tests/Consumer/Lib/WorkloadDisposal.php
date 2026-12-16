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
     * @param array<array-key, mixed> $sessions the server-side identities of every workload connection of the run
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
     * Opens one more workload connection with its identity ACCOUNTED FOR FROM THE START: the slot is recorded as `null`
     * before the connection is opened. Either callable throwing leaves the slot `null`; a non-positive-integer (or
     * non-integer) returned by `$identityOf` is recorded in the slot as-is. `endConfirmed` treats both as unknown and
     * returns `false`, which forbids the destructive cleanup.
     *
     * @template T of object
     * @param array<int, mixed> $sessions the registry of workload session identities (by reference)
     * @param callable(): T $open opens the connection
     * @param callable(T): mixed $identityOf reads the server-side identity of that connection (throws on failure)
     * @return T
     */
    public static function register(array &$sessions, callable $open, callable $identityOf): object
    {
        $sessions[] = null;
        $slot = array_key_last($sessions);

        $connection = $open();
        $sessions[$slot] = $identityOf($connection);

        return $connection;
    }

    /**
     * Validates first (empty sessions, insufficient attempts, non-int or non-positive-int identity → returns `false`
     * immediately, without disposal or probing), then attempts disposal of every session, then probes for
     * confirmation; does not run the destructive fixture cleanup. A non-int result from `$liveCount` immediately
     * refuses (not an end). Returns `true` only after every session's end is affirmatively confirmed (the exact
     * integer 0 from `$liveCount`); a dispose failure is not an end. Returns `false` on probe throw or budget
     * exhaustion without an affirmative zero.
     *
     * @param array<array-key, mixed> $sessions
     * @param callable(int): void $dispose
     * @param callable(int): mixed $liveCount only the integer 0 is an end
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
