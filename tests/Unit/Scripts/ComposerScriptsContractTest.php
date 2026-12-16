<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Scripts;

use PHPUnit\Framework\TestCase;

/**
 * The Composer entry points of the package (CI Workflow Standard §2.1 local parity): each gate of the workflow has a
 * named Composer script (the README Development table lists them), the scripts point at files that exist, and the dev tools are declared directly.
 */
final class ComposerScriptsContractTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $composer;

    protected function setUp(): void
    {
        $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $composer = [];
        foreach ($decoded as $key => $value) {
            $composer[(string) $key] = $value;
        }
        $this->composer = $composer;
    }

    public function testCheckStaticRunsEveryStaticGateInOrder(): void
    {
        self::assertSame([
            '@composer validate --strict',
            '@verify:php-constraint',
            '@lint:php',
            '@check:whitespace',
            '@verify:package-boundary',
            '@analyse',
            '@format:check',
        ], $this->scripts()['check:static']);
    }

    public function testEveryGateOfTheWorkflowHasANamedEntryPoint(): void
    {
        $scripts = $this->scripts();

        foreach (['analyse', 'check:static', 'check:whitespace', 'format', 'format:check', 'lint:php', 'lint:workflows', 'test', 'test:integration', 'test:unit', 'verify:composer-capability', 'verify:consumer', 'verify:examples', 'verify:package-boundary', 'verify:php-constraint', 'verify:php-floor', 'verify:published-artifact', 'verify:release-artifact'] as $name) {
            self::assertArrayHasKey($name, $scripts, $name);
        }
        self::assertSame('scripts/with-integration-db.sh scripts/integration-suite.sh', $scripts['test:integration']);
        self::assertSame('scripts/with-integration-db.sh scripts/verify-consumer.sh', $scripts['verify:consumer']);
        self::assertSame('scripts/with-integration-db.sh php scripts/run-examples.php', $scripts['verify:examples']);
        self::assertSame('@php scripts/verify-release-artifact.php', $scripts['verify:release-artifact']);
        self::assertSame('@php scripts/verify-published-artifact.php', $scripts['verify:published-artifact']);
        self::assertSame('phpunit --testsuite Unit', $scripts['test:unit']);
        self::assertSame('php-cs-fixer fix', $scripts['format']);
        self::assertSame('php-cs-fixer fix --dry-run --diff', $scripts['format:check'], 'the non-mutating dry run of the same php-cs-fixer configuration as `format`');
    }

    public function testTheReleaseVerificationEntryPointsAreNotPartOfTheStaticOrTestSuitesBecauseTheyNeedAnExactCommitAndAnEvidenceDirectory(): void
    {
        $scripts = $this->scripts();

        self::assertNotContains('@verify:release-artifact', (array) $scripts['check:static']);
        self::assertNotContains('@verify:release-artifact', (array) $scripts['test']);
        self::assertNotContains('@verify:published-artifact', (array) $scripts['check:static']);
        self::assertNotContains('@verify:published-artifact', (array) $scripts['test']);
    }

    public function testCompleteSuiteIncludesEveryDeclaredPhpunitSuite(): void
    {
        $xml = new \DOMDocument();
        self::assertTrue($xml->load(dirname(__DIR__, 3) . '/phpunit.xml.dist'));
        $expected = [];
        $scripts = $this->scripts();
        foreach ($xml->getElementsByTagName('testsuite') as $suite) {
            $entry = 'test:' . strtolower($suite->getAttribute('name'));
            self::assertArrayHasKey($entry, $scripts, 'Every declared suite needs its focused entry point.');
            $expected[] = '@' . $entry;
        }
        self::assertNotEmpty($expected);
        self::assertEqualsCanonicalizing($expected, $scripts['test'], 'composer test must include every declared suite through its focused entry point.');
    }

    public function testEveryScriptFileAnEntryPointNamesExists(): void
    {
        $root = dirname(__DIR__, 3);

        foreach ($this->scripts() as $name => $commands) {
            foreach ((array) $commands as $command) {
                if (preg_match_all('#\bscripts/[A-Za-z0-9._/-]+\.(?:sh|php)\b#', $command, $files) > 0) {
                    foreach ($files[0] as $file) {
                        self::assertFileExists($root . '/' . $file, $name . ' -> ' . $file);
                    }
                }
            }
        }
    }

    public function testTheDevToolsAreDeclaredDirectlyAndNoPatchIsPinned(): void
    {
        $require = $this->composer['require-dev'] ?? null;
        self::assertIsArray($require);

        foreach (['composer/semver', 'friendsofphp/php-cs-fixer', 'phpstan/phpstan', 'phpunit/phpunit'] as $tool) {
            self::assertArrayHasKey($tool, $require, $tool);
            self::assertIsString($require[$tool]);
            if ($tool === 'phpunit/phpunit') {
                self::assertSame('^12.5 || ^13.4', $require[$tool], 'The approved compatibility policy retains a framework eligible on the technical minimum');
            } else {
                self::assertMatchesRegularExpression('/^\^\d+\.\d+$/', $require[$tool], $tool . ' uses a minor caret, never a patch pin');
            }
        }
    }

    public function testTheOwnerSelectedPhpCompatibilityScopeAndDependencyPolicyRemainIntact(): void
    {
        $require = $this->composer['require'] ?? null;
        self::assertIsArray($require);
        self::assertSame('^8.4', $require['php']);

        $config = $this->composer['config'] ?? null;
        self::assertIsArray($config);
        $policy = $config['policy'] ?? null;
        self::assertIsArray($policy);
        foreach (['advisories', 'abandoned', 'malware'] as $name) {
            $entry = $policy[$name] ?? null;
            self::assertIsArray($entry, $name);
            self::assertSame('fail', $entry['audit'] ?? null, $name . ' audit');
        }
        $advisories = $policy['advisories'] ?? null;
        self::assertIsArray($advisories);
        self::assertSame(true, $advisories['block'] ?? null);
    }

    /**
     * @return array<string, string|list<string>>
     */
    private function scripts(): array
    {
        $scripts = $this->composer['scripts'] ?? null;
        self::assertIsArray($scripts);
        $typed = [];
        foreach ($scripts as $name => $commands) {
            if (is_string($commands)) {
                $typed[(string) $name] = $commands;
            } else {
                self::assertIsArray($commands);
                $list = [];
                foreach ($commands as $command) {
                    self::assertIsString($command);
                    $list[] = $command;
                }
                $typed[(string) $name] = $list;
            }
        }

        return $typed;
    }
}
