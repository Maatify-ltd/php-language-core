<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Scripts;

use PHPUnit\Framework\TestCase;

/**
 * Structural contract of `.github/workflows/ci.yml` (CI Workflow Standard §3, §7, §12, §13, §16, §17). Plain-text
 * checks, no YAML library: they cannot prove how GitHub evaluates the workflow (that is `actionlint` and the real
 * run), but they keep the hardening rules from regressing silently. The path is relative to the package root, which is
 * the repository root once the package is extracted.
 */
final class CiWorkflowContractTest extends TestCase
{
    private string $workflow;

    protected function setUp(): void
    {
        $workflow = file_get_contents(dirname(__DIR__, 3) . '/.github/workflows/ci.yml');
        self::assertIsString($workflow);
        $this->workflow = $workflow;
    }

    public function testLeastPrivilegeAtWorkflowLevelAndNoWritePermissionAnywhere(): void
    {
        self::assertMatchesRegularExpression('/^permissions:\n  contents: read$/m', $this->workflow);
        self::assertDoesNotMatchRegularExpression('/:\s*write\b/', $this->workflow);
    }

    public function testEveryExternalActionIsPinnedToAFullCommitShaWithItsVersionInAComment(): void
    {
        preg_match_all('/^\s*-?\s*uses:\s*(\S+)@(\S+)(.*)$/m', $this->workflow, $matches, PREG_SET_ORDER);

        self::assertNotSame([], $matches);
        foreach ($matches as [, $action, $ref, $rest]) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $ref, $action . ' must be pinned to a commit SHA');
            self::assertMatchesRegularExpression('/#\s*v?\d+(\.\d+)*/', $rest, $action . ' documents its release in a comment');
        }
    }

    public function testNoHiddenFailureAndNoUntrustedTriggerOrSecret(): void
    {
        foreach (['continue-on-error', '|| true', 'pull_request_target', 'secrets.', '--ignore-platform-req', 'ignore-platform-reqs', 'fail-fast: true'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $this->workflow, $forbidden);
        }
        self::assertStringContainsString('persist-credentials: false', $this->workflow);
    }

    public function testTriggersAreThePullRequestAndThePushToTheDefaultBranchAndAManualRun(): void
    {
        self::assertMatchesRegularExpression('/^on:\n  pull_request:\n    branches: \[main\]\n  push:\n    branches: \[main\]\n  workflow_dispatch:$/m', $this->workflow);
    }

    public function testEveryJobHasATimeoutAndTheWorkflowAPullRequestOnlyCancellingConcurrency(): void
    {
        $jobs = $this->jobs();

        self::assertSame(['quality', 'workflow-lint', 'tests', 'consumer', 'examples', 'historical-release-artifact', 'gate'], array_keys($jobs));
        foreach ($jobs as $name => $body) {
            self::assertMatchesRegularExpression('/^    timeout-minutes: \d+$/m', $body, $name . ' needs a timeout');
        }
        self::assertStringContainsString("cancel-in-progress: \${{ github.event_name == 'pull_request' }}", $this->workflow);
    }

    public function testTheStableGateInspectsEveryOtherJobAndAlwaysRuns(): void
    {
        $jobs = $this->jobs();
        $gate = $jobs['gate'];

        self::assertStringContainsString('name: Package CI gate', $gate);
        self::assertMatchesRegularExpression('/^    if: always\(\)$/m', $gate);
        self::assertStringContainsString('needs: [quality, workflow-lint, tests, consumer, examples, historical-release-artifact]', $gate);
        self::assertSame(['quality', 'workflow-lint', 'tests', 'consumer', 'examples', 'historical-release-artifact'], array_values(array_diff(array_keys($jobs), ['gate'])));
        self::assertStringContainsString('join(needs.*.result', $gate);
        self::assertStringContainsString('!= "success"', $gate, 'only success passes: a skipped or cancelled job fails the gate');
    }

    public function testTheMatrixCoversTheMinimumAndTheLatestPhpMinorLatestAndLowestDependenciesAndBothEngines(): void
    {
        $tests = $this->jobs()['tests'];

        self::assertStringContainsString('fail-fast: false', $tests);
        preg_match_all('/- \{ php: "([0-9.]+)", dependencies: (\w+), database: "([^"]+)" \}/', $tests, $legs, PREG_SET_ORDER);

        $combinations = array_map(static fn(array $leg): string => $leg[1] . ' ' . $leg[2] . ' ' . $leg[3], $legs);
        self::assertSame([
            '8.4 latest mariadb:11.8',
            '8.4 lowest mariadb:11.8',
            '8.4 latest mysql:8.4',
            '8.5 latest mariadb:11.8',
            '8.5 latest mysql:8.4',
            '8.6 latest mariadb:11.8',
            '8.6 latest mysql:8.4',
        ], $combinations);
        foreach ($legs as $leg) {
            self::assertStringNotContainsString('latest', $leg[3], 'a database image tag is explicit, never `latest`');
        }
    }

    public function testEveryJobThatRunsThePackageVerifiesThePhpPatchFloorAndTheJobsUseTheCanonicalEntries(): void
    {
        $jobs = $this->jobs();

        foreach (['quality', 'tests', 'consumer', 'examples'] as $name) {
            self::assertStringContainsString('php scripts/verify-php-floor.php', $jobs[$name], $name);
            self::assertStringContainsString('scripts/install-composer.sh', $jobs[$name], $name);
        }
        foreach (['quality', 'tests'] as $name) {
            self::assertStringContainsString('composer check-platform-reqs', $jobs[$name], $name);
        }
        self::assertStringContainsString('composer validate --strict', $jobs['quality']);
        self::assertStringContainsString('composer audit --abandoned=fail', $jobs['quality']);
        self::assertStringContainsString('composer check:static', $jobs['quality']);
        self::assertStringContainsString('scripts/verify-composer-capability.sh', $jobs['quality']);
        self::assertStringContainsString('scripts/lint-workflows.sh .github/workflows', $jobs['workflow-lint']);
        self::assertStringContainsString('composer test:unit', $jobs['tests']);
        self::assertStringContainsString('composer test:integration', $jobs['tests']);
        self::assertStringContainsString('--prefer-lowest --prefer-stable', $jobs['tests']);
        self::assertStringContainsString('LANGUAGE_CORE_INTEGRATION_DB_IMAGE: ${{ matrix.database }}', $jobs['tests']);
    }

    public function testTheConsumerJobRunsTheHarnessOnBothPhpMinorsAndBothEnginesThroughTheCanonicalEntry(): void
    {
        $consumer = $this->jobs()['consumer'];

        self::assertStringContainsString('fail-fast: false', $consumer);
        preg_match_all('/- \{ php: "([0-9.]+)", database: "([^"]+)" \}/', $consumer, $legs, PREG_SET_ORDER);
        self::assertSame(
            ['8.4 mariadb:11.8', '8.6 mysql:8.4'],
            array_map(static fn(array $leg): string => $leg[1] . ' ' . $leg[2], $legs),
        );
        self::assertStringContainsString('run: composer verify:consumer', $consumer);
        self::assertStringContainsString('LANGUAGE_CORE_INTEGRATION_DB_IMAGE: ${{ matrix.database }}', $consumer);
        self::assertStringNotContainsString('composer update', $consumer, 'the consumer installs the artifact, not the working tree dependencies');
        self::assertStringNotContainsString('composer install', $consumer, 'the harness script runs the consumer install itself');
    }

    public function testTheExamplesJobRunsTheSmokeVerificationOnBothPhpMinorsAndBothEnginesAndIsPartOfTheGate(): void
    {
        $examples = $this->jobs()['examples'];

        self::assertStringContainsString('fail-fast: false', $examples);
        preg_match_all('/- \{ php: "([0-9.]+)", database: "([^"]+)" \}/', $examples, $legs, PREG_SET_ORDER);
        self::assertSame(
            ['8.4 mariadb:11.8', '8.6 mysql:8.4'],
            array_map(static fn(array $leg): string => $leg[1] . ' ' . $leg[2], $legs),
        );
        self::assertStringContainsString('run: composer verify:examples', $examples);
        self::assertStringContainsString('LANGUAGE_CORE_INTEGRATION_DB_IMAGE: ${{ matrix.database }}', $examples);
        self::assertStringContainsString('composer check-platform-reqs', $examples);
        self::assertStringContainsString('needs: [quality, workflow-lint, tests, consumer, examples, historical-release-artifact]', $this->jobs()['gate']);
    }

    public function testTheLowestDependenciesLegAlsoRunsTheStaticChecksBeforeTheSuites(): void
    {
        $tests = $this->jobs()['tests'];

        self::assertMatchesRegularExpression(
            "/- name: Static checks on the lowest supported dependencies[^\\n]*\\n        if: matrix\\.dependencies == 'lowest'\\n        run: composer check:static\\n/",
            $tests,
        );
        self::assertLessThan(
            (int) strpos($tests, 'composer test:unit'),
            (int) strpos($tests, 'composer check:static'),
            'the static checks run after resolution and before the suites',
        );
        self::assertGreaterThan((int) strpos($tests, '--prefer-lowest'), (int) strpos($tests, 'composer check:static'));
    }

    public function testLatestResolutionUsesTheActualPlatformAndLowestRetainsTheDeclaredMinimum(): void
    {
        $jobs = $this->jobs();
        foreach (['quality', 'examples'] as $name) {
            self::assertStringContainsString("composer config --unset platform.php\n          composer update", $jobs[$name]);
            self::assertStringContainsString('composer show maatify/php-persistence', $jobs[$name]);
        }
        self::assertStringContainsString(
            'if [ "$DEPENDENCIES" = "lowest" ]; then' . "\n"
                . '            composer update --prefer-lowest --prefer-stable --prefer-dist --no-progress' . "\n"
                . '          else' . "\n"
                . '            composer config --unset platform.php' . "\n"
                . '            composer update --prefer-dist --no-progress',
            $jobs['tests'],
        );
        self::assertStringContainsString('composer show maatify/php-persistence', $jobs['tests']);
    }

    public function testTheHistoricalReleaseArtifactJobChecksOutTheTagSeparatelyAndPinsTheRecordedReferenceIndependentlyOfIntegration(): void
    {
        $job = $this->jobs()['historical-release-artifact'];

        self::assertStringContainsString('name: Historical Release Artifact Verification (1.0.0-rc.1, qualified 6c1017db)', $job, 'the job is labelled historical');
        self::assertStringContainsString('HISTORICAL_TARGET: "1.0.0-rc.1"', $job);
        self::assertStringContainsString('HISTORICAL_REF: "refs/tags/v1.0.0-rc.1"', $job);
        self::assertStringContainsString('HISTORICAL_SHA: "6c1017db754591b8f5f7e274ceefcf08ed81e151"', $job, 'the independently recorded qualification SHA');
        self::assertStringContainsString("ref: \${{ env.HISTORICAL_REF }}\n          path: historical-release", $job, 'the tag is checked out separately from the integration commit');
        self::assertSame(2, substr_count($job, 'actions/checkout@'), 'the integration commit (guard script) and the tag checkout');
        self::assertStringContainsString('bash scripts/verify-historical-release-artifact.sh', $job);
        foreach (['"${GITHUB_WORKSPACE}/historical-release"', '"${HISTORICAL_REF}"', '"${HISTORICAL_SHA}"', '"${HISTORICAL_TARGET}"', '"${RUNNER_TEMP}/historical-release-artifact-evidence"'] as $argument) {
            self::assertStringContainsString($argument, $job);
        }
        foreach (['github.sha', 'GITHUB_SHA', 'RELEASE_ARTIFACT_TARGET', 'CHANGELOG', 'composer verify:release-artifact'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $job, 'the historical job takes nothing from the integration commit or the current CHANGELOG (' . $forbidden . ')');
        }
        self::assertStringContainsString('name: historical-release-artifact-evidence-6c1017db754591b8f5f7e274ceefcf08ed81e151', $job, 'the evidence is named by the historical SHA, not the integration SHA');
        self::assertStringContainsString("if: always()\n        uses: actions/upload-artifact@", $job, 'the evidence is retained for a failing run too');
        self::assertStringContainsString('retention-days: 90', $job);
        self::assertStringContainsString('if-no-files-found: error', $job, 'a missing evidence bundle fails the job instead of passing with a warning');
        self::assertStringContainsString('scripts/install-composer.sh', $job);
        $floor = strpos($job, 'php scripts/verify-php-floor.php');
        $setup = strpos($job, 'shivammathur/setup-php@');
        $verify = strpos($job, 'bash scripts/verify-historical-release-artifact.sh');
        self::assertNotFalse($floor, 'CI Workflow Standard §7.1: the installed interpreter patch is verified in this qualifying lane');
        self::assertNotFalse($setup);
        self::assertNotFalse($verify);
        self::assertTrue($setup < $floor && $floor < $verify, 'the floor is verified after PHP setup and before any package check');
        self::assertTrue($floor < (int) strpos($job, 'install-composer.sh'), 'the floor gate precedes every other step that executes package tooling');
        foreach (['composer update', 'composer install', 'composer config', 'platform'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $job, 'the tagged commit is verified unchanged: no resolution, no platform change (' . $forbidden . ')');
        }
        self::assertStringNotContainsString('continue-on-error', $job);
    }

    public function testTheIntegrationJobsAreNotBoundToTheHistoricalReferenceAndTheGateStillFailsOnAnyFailedJob(): void
    {
        foreach (['quality', 'tests', 'consumer', 'examples'] as $name) {
            self::assertStringNotContainsString('HISTORICAL_', $this->jobs()[$name], $name . ' runs on the actual integration or push SHA');
        }
        $gate = $this->jobs()['gate'];
        self::assertStringContainsString('if: always()', $gate);
        self::assertStringContainsString('if [ "$result" != "success" ]; then', $gate);
    }

    public function testTheWorkflowNoLongerRunsTheUndatedTargetVerifierOnTheLiveTree(): void
    {
        self::assertStringNotContainsString('RELEASE_ARTIFACT_TARGET', $this->workflow);
        self::assertSame(1, substr_count($this->workflow, 'verify-historical-release-artifact.sh'));
        self::assertStringNotContainsString('composer verify:release-artifact', $this->workflow, 'the verifier is reached only through the guard script, inside the tag checkout');
    }

    public function testEveryScriptTheWorkflowCallsExistsAndIsExecutable(): void
    {
        $root = dirname(__DIR__, 3);
        preg_match_all('#\b(scripts/[A-Za-z0-9._-]+\.(?:sh|php))\b#', $this->workflow, $matches);

        self::assertNotSame([], $matches[1]);
        foreach (array_unique($matches[1]) as $script) {
            self::assertFileExists($root . '/' . $script);
            if (str_ends_with($script, '.sh')) {
                self::assertTrue(is_executable($root . '/' . $script), $script . ' must be executable');
            }
        }
    }

    /**
     * @return array<string, string> job id => its text
     */
    private function jobs(): array
    {
        $start = strpos($this->workflow, "\njobs:\n");
        self::assertNotFalse($start);
        $text = substr($this->workflow, $start + 7);
        $parts = preg_split('/^  ([a-z][a-z-]*):\n/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        self::assertIsArray($parts);

        $jobs = [];
        for ($i = 0; $i + 1 < count($parts); $i += 2) {
            $jobs[$parts[$i]] = $parts[$i + 1];
        }

        return $jobs;
    }
}
