<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Real concurrency GREEN for #1 (the historical RED stays in `tests/Diagnostics/MatchedMutationRaceProbe.php`): a
 * second process updates a settings row while another connection holds an uncommitted insert of that very target.
 * The locking lookup waits for the insert's outcome, so the result is decided by what is really there afterwards: the
 * update applies to a committed row (`true`, the requested value stored over the competitor's) and finds nothing after
 * a rollback (`false`, no row). It can no longer report success for a value that was never applied.
 */
final class MatchedMutationConcurrencyIntegrationTest extends MariaDbTestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function outcomes(): iterable
    {
        foreach (['READ COMMITTED', 'REPEATABLE READ'] as $isolation) {
            yield $isolation . ' competitor commits' => [$isolation, true];
            yield $isolation . ' competitor rolls back' => [$isolation, false];
        }
    }

    #[DataProvider('outcomes')]
    public function test_the_update_waits_for_the_competing_insert_and_reports_what_is_really_there(string $isolation, bool $competitorCommits): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $competitor = IntegrationDatabase::another();
        $competitor->beginTransaction();
        $competitor->exec('INSERT INTO maa_language_core_language_settings (language_id, direction, sort_order) VALUES (' . $id . ", 'ltr', 5)");

        $environment = [
            'PATH' => (string) getenv('PATH'),
            'LANGUAGE_CORE_INTEGRATION_DB_DSN' => (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_DSN'),
            'LANGUAGE_CORE_INTEGRATION_DB_USER' => (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_USER'),
            'LANGUAGE_CORE_INTEGRATION_DB_PASSWORD' => (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'),
            'MATCHED_CHILD_ISOLATION' => $isolation,
            'MATCHED_CHILD_ID' => (string) $id,
            'LANGUAGE_CORE_INTEGRATION_RUN_TOKEN' => (string) getenv('LANGUAGE_CORE_INTEGRATION_RUN_TOKEN'),
        ];
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/Support/matched-update-child.php'], $descriptors, $pipes, null, $environment);
        self::assertIsResource($process);

        try {
            // Deterministic witness, bounded: the child's first waiting statement is the locking lookup (a SELECT ... FOR UPDATE
            // in flight on the server), never an UPDATE. A process that is merely running proves nothing.
            $witness = null;
            for ($i = 0; $i < 100 && $witness === null; ++$i) {
                foreach (IntegrationDatabase::rows($this->pdo, 'SHOW FULL PROCESSLIST') as $thread) {
                    $statement = is_string($thread['Info'] ?? null) ? $thread['Info'] : '';
                    if (stripos($statement, 'FOR UPDATE') !== false && stripos($statement, 'maa_language_core_language_settings') !== false) {
                        $witness = $statement;
                    }
                }
                if ($witness === null) {
                    usleep(100_000);
                }
            }
            self::assertNotNull($witness, 'the matched update is waiting in its locking lookup for the competing insert');
            self::assertStringStartsWith('SELECT', ltrim($witness), 'the waiting statement is the lookup, so no UPDATE was sent before it');
            self::assertTrue(proc_get_status($process)['running'], 'the child is still waiting for the competitor');

            $competitorCommits ? $competitor->commit() : $competitor->rollBack();

            $output = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
        } finally {
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }

        self::assertSame('', $errors);
        if ($competitorCommits) {
            self::assertSame('true', $output, 'the row exists after the commit, so the update is matched and applied');
            self::assertSame(7, IntegrationDatabase::integer($this->pdo, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $id), 'the requested value, not the competitor\'s 5, is stored');
        } else {
            self::assertSame('false', $output, 'nothing exists after the rollback: no false success');
            self::assertSame(0, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings WHERE language_id = ' . $id));
        }
    }
}
