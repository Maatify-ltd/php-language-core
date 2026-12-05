<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Consumer;

use Maatify\LanguageCore\Tests\Consumer\Lib\ConsumerChecks;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/Consumer/Lib/ConsumerChecks.php';

/**
 * The pure checks of the Consumer Verification Harness, with planted data: each rule must pass the real closure and
 * fail the planted violation (RED/GREEN of the rule itself).
 */
final class ConsumerChecksTest extends TestCase
{
    /**
     * The declared closure, with optional deviations.
     *
     * @param array<string, string> $extraDirect extra `require` entries of the package itself
     * @param array<string, string> $extraPersistence extra `require` entries of maatify/php-persistence
     * @param list<string> $installedOnly packages installed although nobody requires them
     * @param list<string> $alsoInstalled packages installed (and so not missing), whoever requires them
     * @return array<string, array{version: string, require: array<string, string>}>
     */
    private static function closure(
        array $extraDirect = [],
        array $extraPersistence = [],
        array $installedOnly = [],
        array $alsoInstalled = [],
        string $persistenceVersion = 'v1.1.0',
        bool $withExceptions = true,
    ): array {
        $installed = [
            'maatify/php-language-core' => ['version' => 'dev-main', 'require' => [
                'php' => '>=8.4.27', 'ext-pdo' => '*', 'ext-mbstring' => '*',
                'maatify/exceptions' => '^1.0', 'maatify/php-persistence' => '^1.1',
            ] + $extraDirect],
            'maatify/php-persistence' => ['version' => $persistenceVersion, 'require' => ['php' => '^8.2', 'ext-pdo' => '*', 'maatify/exceptions' => '^1.0'] + $extraPersistence],
        ];
        if ($withExceptions) {
            $installed['maatify/exceptions'] = ['version' => 'v1.1.0', 'require' => ['php' => '^8.2']];
        }
        foreach (array_merge($installedOnly, $alsoInstalled) as $name) {
            $installed[$name] = ['version' => '1.0.0', 'require' => []];
        }

        return $installed;
    }

    public function testTheDeclaredClosureHasNoProblems(): void
    {
        self::assertSame([], ConsumerChecks::closureProblems(self::closure()));
    }

    public function testAnInstalledPackageNobodyRequiresIsAHiddenDependency(): void
    {
        $problems = ConsumerChecks::closureProblems(self::closure(installedOnly: ['psr/log']));

        self::assertCount(1, $problems);
        self::assertStringContainsString('psr/log', $problems[0]);
        self::assertStringContainsString('hidden dependency', $problems[0]);
    }

    public function testAPackageNeededButNotInstalledIsReported(): void
    {
        $problems = implode("\n", ConsumerChecks::closureProblems(self::closure(withExceptions: false)));

        self::assertStringContainsString('maatify/exceptions, which is not installed', $problems);
    }

    public function testADependencyOnlyReachableThroughAnotherPackageIsNotHidden(): void
    {
        self::assertSame([], ConsumerChecks::closureProblems(self::closure(extraPersistence: ['psr/clock' => '^1.0'], alsoInstalled: ['psr/clock'])));
    }

    public function testAChangedDirectRequirementSetIsReported(): void
    {
        $problems = implode("\n", ConsumerChecks::closureProblems(self::closure(extraDirect: ['psr/log' => '^3.0'], alsoInstalled: ['psr/log'])));

        self::assertStringContainsString('declares the dependencies', $problems);
    }

    public function testUnsupportedPersistenceVersionsAreRefused(): void
    {
        foreach (['v1.0.0-rc.2', 'v1.0.0', 'v1.1.0-rc.1', 'dev-main', 'v2.0.0'] as $version) {
            $problems = implode("\n", ConsumerChecks::closureProblems(self::closure(persistenceVersion: $version)));
            self::assertStringContainsString('outside the supported Stable ^1.1 range', $problems, $version);
        }
    }

    public function testCompatibleStablePersistenceVersionsAreAccepted(): void
    {
        foreach (['v1.1.0', '1.1.1', 'v1.2.0', '1.99.0'] as $version) {
            self::assertSame([], ConsumerChecks::closureProblems(self::closure(persistenceVersion: $version)), $version);
        }
    }

    public function testInstalledJsonIsReadIntoPackageFacts(): void
    {
        $json = (string) json_encode(['packages' => [
            ['name' => 'a/b', 'version' => '1.2.3', 'require' => ['php' => '^8.4', 'c/d' => '^1.0']],
            ['name' => 'e/f', 'version' => 'dev-main'],
        ]]);

        self::assertSame(
            ['a/b' => ['version' => '1.2.3', 'require' => ['php' => '^8.4', 'c/d' => '^1.0']], 'e/f' => ['version' => 'dev-main', 'require' => []]],
            ConsumerChecks::installedFromJson($json),
        );
    }

    public function testAnInstalledJsonPackageWithoutAVersionIsRefused(): void
    {
        $this->expectException(\UnexpectedValueException::class);

        ConsumerChecks::installedFromJson((string) json_encode(['packages' => [['name' => 'a/b']]]));
    }

    private static function driverError(int $code): \PDOException
    {
        $error = new \PDOException('driver error');
        $error->errorInfo = ['HY000', $code, 'message'];

        return $error;
    }

    public function testALockWaitTimeoutIsRecognizedDirectlyAndWhenWrapped(): void
    {
        self::assertTrue(ConsumerChecks::isLockWaitTimeout(self::driverError(1205)));
        self::assertTrue(ConsumerChecks::isLockWaitTimeout(new \RuntimeException('wrapped', 0, self::driverError(1205))));
    }

    public function testOtherFailuresAreNotALockWaitTimeout(): void
    {
        self::assertFalse(ConsumerChecks::isLockWaitTimeout(self::driverError(1213)), 'a deadlock is another error');
        self::assertFalse(ConsumerChecks::isLockWaitTimeout(self::driverError(2006)), 'a lost connection is another error');
        self::assertFalse(ConsumerChecks::isLockWaitTimeout(new \RuntimeException('a bug')));
        self::assertFalse(ConsumerChecks::isLockWaitTimeout(new \PDOException('no error info')));
    }

    public function testTheFailureDescriptionNamesEveryClassAndTheDriverCode(): void
    {
        self::assertSame(
            'RuntimeException <- PDOException driver code 1213',
            ConsumerChecks::describe(new \RuntimeException('x', 0, self::driverError(1213))),
        );
    }

    public function testAMissingPackageIsReported(): void
    {
        self::assertSame(['The package maatify/php-language-core is not installed.'], ConsumerChecks::closureProblems([]));
    }

    public function testHostAndTestNamespacesAreForbiddenInTheAutoloader(): void
    {
        $found = ConsumerChecks::forbiddenAutoloadEntries([
            'Maatify\\LanguageCore\\',
            'Maatify\\Exceptions\\',
            'Maatify\\PhpPersistence\\',
            'ExampleHost\\',
            'Maatify\\ExampleKernel\\Bootstrap\\Container',
            'Maatify\\LanguageCore\\Tests\\',
            'Tests\\',
        ]);

        self::assertSame(['ExampleHost\\', 'Maatify\\ExampleKernel\\Bootstrap\\Container', 'Maatify\\LanguageCore\\Tests\\', 'Tests\\'], $found);
    }

    public function testAPlantedTestNamespaceClassIsStillFlaggedWhileTheRequiredHelpersAreNotAutoloaded(): void
    {
        self::assertSame(
            ['Maatify\\LanguageCore\\Tests\\Other'],
            ConsumerChecks::forbiddenAutoloadEntries(['Maatify\\LanguageCore\\Repository\\LanguageColumnLimits', 'Maatify\\LanguageCore\\Tests\\Other']),
        );
    }

    public function testTheProductionNamespacesAreNotForbidden(): void
    {
        self::assertSame([], ConsumerChecks::forbiddenAutoloadEntries(['Maatify\\LanguageCore\\', 'Maatify\\LanguageCore\\Repository\\Pdo\\PdoLanguageRepository', 'Composer\\Autoload\\ClassLoader']));
    }

    public function testHostEnvironmentVariablesAreReported(): void
    {
        self::assertSame(
            ['ADMIN_DB_HOST', 'APP_ENV', 'DB_PASSWORD', 'REDIS_URL'],
            ConsumerChecks::leakedEnvironment(['PATH', 'ADMIN_DB_HOST', 'APP_ENV', 'DB_PASSWORD', 'LANGUAGE_CORE_INTEGRATION_DB_DSN', 'REDIS_URL', 'COMPOSER_HOME']),
        );
    }

    public function testTheIntegrationVariablesAreNotHostVariables(): void
    {
        self::assertSame([], ConsumerChecks::leakedEnvironment(['LANGUAGE_CORE_INTEGRATION_DB_DSN', 'LANGUAGE_CORE_INTEGRATION_DB_USER', 'LANGUAGE_CORE_INTEGRATION_RUN_TOKEN', 'PATH', 'HOME']));
    }
}
