<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Scripts;

use Maatify\LanguageCore\Tests\Support\ProcessRunner;
use PHPUnit\Framework\TestCase;

/**
 * Exercises scripts/with-integration-db.sh against a stand-in `docker` so the
 * teardown contract is proven without a daemon: a failed teardown must never be
 * reported as success, and a failing command keeps its own status.
 */
final class IntegrationOrchestrationTest extends TestCase
{
    private string $bin;

    protected function setUp(): void
    {
        $this->bin = sys_get_temp_dir() . '/language-core-fake-docker-' . bin2hex(random_bytes(4));
        mkdir($this->bin);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->bin . '/*') ?: []);
        rmdir($this->bin);
    }

    public function testAFailedTeardownFailsTheRunEvenWhenTheCommandSucceeded(): void
    {
        [$status, $stderr] = $this->invoke(downSucceeds: false, command: 'true');

        self::assertSame(70, $status);
        self::assertStringContainsString('Teardown failed', $stderr);
    }

    public function testASuccessfulTeardownKeepsTheSuccessfulStatus(): void
    {
        [$status] = $this->invoke(downSucceeds: true, command: 'true');

        self::assertSame(0, $status);
    }

    public function testAFailingCommandKeepsItsOwnStatusAndStillTearsDown(): void
    {
        [$status] = $this->invoke(downSucceeds: true, command: 'exit 3');

        self::assertSame(3, $status);
        self::assertFileExists($this->bin . '/down.called');
    }

    public function testAFailingCommandIsNotMaskedByAFailingTeardown(): void
    {
        [$status] = $this->invoke(downSucceeds: false, command: 'exit 3');

        self::assertSame(3, $status);
    }

    public function testACallerProjectNameIsUsedWhenDockerConfirmsItIsEmpty(): void
    {
        [$status] = $this->invoke(downSucceeds: true, command: 'true', env: ['LANGUAGE_CORE_INTEGRATION_COMPOSE_PROJECT' => 'consumer_host-ci-0123abcd-language-core']);

        self::assertSame(0, $status);
        self::assertStringContainsString('--project-name consumer_host-ci-0123abcd-language-core', (string) file_get_contents($this->bin . '/docker.log'));
    }

    public function testACallerProjectNameThatIsNotAValidComposeNameIsRefused(): void
    {
        [$status, $stderr] = $this->invoke(downSucceeds: true, command: 'true', env: ['LANGUAGE_CORE_INTEGRATION_COMPOSE_PROJECT' => 'Bad Name!']);

        self::assertSame(64, $status);
        self::assertStringContainsString('Invalid LANGUAGE_CORE_INTEGRATION_COMPOSE_PROJECT', $stderr);
        self::assertFileDoesNotExist($this->bin . '/down.called', 'nothing was started');
    }

    public function testACallerProjectThatStillHoldsContainersIsNotReused(): void
    {
        [$status, $stderr] = $this->invoke(downSucceeds: true, command: 'true', env: ['LANGUAGE_CORE_INTEGRATION_COMPOSE_PROJECT' => 'consumer_host-ci-0123abcd-language-core', 'FAKE_DOCKER_PS' => 'abc123']);

        self::assertSame(70, $status);
        self::assertStringContainsString("Docker did not confirm it is empty", $stderr);
        self::assertStringNotContainsString('--project-name', (string) @file_get_contents($this->bin . '/docker.log'), 'no step was started on the leftover project');
    }

    public function testWithoutACallerProjectEveryRunGetsItsOwnUniqueName(): void
    {
        $this->invoke(downSucceeds: true, command: 'true');

        self::assertMatchesRegularExpression('/--project-name maatify-php-language-core-it-\d+-\d+/', (string) file_get_contents($this->bin . '/docker.log'));
    }

    /**
     * @param array<string, string> $env
     * @return array{int, string}
     */
    private function invoke(bool $downSucceeds, string $command, array $env = []): array
    {
        $down = $downSucceeds ? 'touch "$(dirname "$0")/down.called"; exit 0' : 'touch "$(dirname "$0")/down.called"; exit 1';
        file_put_contents($this->bin . '/docker', <<<SH
            #!/usr/bin/env bash
            echo "\$*" >> "\$(dirname "\$0")/docker.log"
            case "\$*" in
                "compose version"|"info") exit 0 ;;
                ps\ *) printf '%s' "\${FAKE_DOCKER_PS:-}"; exit 0 ;;
            esac
            for arg in "\$@"; do
                case "\$arg" in
                    port) echo "127.0.0.1:49152"; exit 0 ;;
                    down) {$down} ;;
                esac
            done
            exit 0
            SH);
        chmod($this->bin . '/docker', 0755);

        $script = dirname(__DIR__, 3) . '/scripts/with-integration-db.sh';
        $result = ProcessRunner::run(
            ['bash', $script, 'bash', '-c', $command],
            null,
            ['PATH' => $this->bin . ':' . (string) getenv('PATH'), 'HOME' => (string) getenv('HOME')] + $env,
        );

        return [$result['status'], $result['stderr']];
    }
}
