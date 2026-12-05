<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Scripts;

use Maatify\LanguageCore\Tests\Support\ProcessRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Proves the real suite script observes residue before a later runner can erase it. */
final class IntegrationSuiteResidueTest extends TestCase
{
    /** @return array<string, array{string, string, string, int, string}> */
    public static function scenarios(): array
    {
        return [
            'clean rounds' => ['', '', '', 0, "guard\nrun\nguard\nrun\nguard\n"],
            'dirty before first round' => ['initial', '', '', 1, "guard\n"],
            'round two would erase round one residue' => ['first', '', '', 1, "guard\nrun\nguard\n"],
            'first runner fails' => ['', 'yes', '', 7, "guard\nrun\n"],
            'guard fails after first round' => ['', '', '2', 1, "guard\nrun\nguard\n"],
            'guard fails after second round' => ['', '', '3', 1, "guard\nrun\nguard\nrun\nguard\n"],
        ];
    }

    #[DataProvider('scenarios')]
    public function testEveryRoundIsBoundedBySuccessfulEmptyChecks(string $residue, string $runnerFailure, string $guardFailure, int $status, string $events): void
    {
        $directory = sys_get_temp_dir() . '/language-core-residue-' . bin2hex(random_bytes(6));
        mkdir($directory . '/vendor/bin', 0777, true);
        file_put_contents($directory . '/vendor/bin/phpunit', <<<'SH'
            #!/usr/bin/env bash
            echo run >> events
            [[ -z "$RUNNER_FAILURE" ]] || exit 7
            if [[ "$RESIDUE" == first ]]; then
                if [[ -f residue ]]; then rm residue; else touch residue; fi
            fi
            SH);
        file_put_contents($directory . '/php', <<<'SH'
            #!/usr/bin/env bash
            echo guard >> events
            echo guard >> checks
            [[ "$(wc -l < checks | tr -d ' ')" != "$GUARD_FAILURE" && ! -f residue ]]
            SH);
        chmod($directory . '/vendor/bin/phpunit', 0755);
        chmod($directory . '/php', 0755);
        if ($residue === 'initial') {
            touch($directory . '/residue');
        }
        try {
            $result = ProcessRunner::run(
                ['bash', dirname(__DIR__, 3) . '/scripts/integration-suite.sh'],
                $directory,
                ['PATH' => $directory . ':' . (string) getenv('PATH'), 'RESIDUE' => $residue, 'RUNNER_FAILURE' => $runnerFailure, 'GUARD_FAILURE' => $guardFailure],
            );
            self::assertSame($status, $result['status'], $result['stderr']);
            self::assertSame($events, file_get_contents($directory . '/events'));
            if ($residue !== '') {
                self::assertFileExists($directory . '/residue', 'The guard must not erase the evidence.');
            }
        } finally {
            foreach (['vendor/bin/phpunit', 'php', 'events', 'checks', 'residue'] as $file) {
                if (is_file($directory . '/' . $file)) {
                    unlink($directory . '/' . $file);
                }
            }
            rmdir($directory . '/vendor/bin');
            rmdir($directory . '/vendor');
            rmdir($directory);
        }
    }
}
