<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Consumer\Lib;

/**
 * The pure checks of the Consumer Verification Harness (Testing Standard §3.4): what the installed closure of the
 * package may contain, which autoload prefixes and environment variables must not exist in a consumer. The harness
 * (`tests/Consumer/consumer.php`) feeds them real data from the consumer project; the Unit tests feed them planted data
 * to prove that a hidden dependency, a leaked Host namespace or a leaked Host variable is caught.
 *
 * Plain PHP with no dependency: it runs in the consumer project, where only the package and its closure are installed.
 */
final class ConsumerChecks
{
    public const ROOT = 'maatify/php-language-core';

    /** The production dependencies the package declares (php and ext-* are platform requirements, not packages). */
    public const DIRECT = ['maatify/exceptions', 'maatify/php-persistence'];

    /** The Stable floor the package's own Composer manifest declares. */
    public const PERSISTENCE_FLOOR = '1.2.0';

    /** Namespaces that belong to the Host or to the package's tests and must not be loadable by a consumer. */
    public const FORBIDDEN_PREFIXES = [
        'ExampleHost\\',
        'Maatify\\ExampleKernel\\',
        'Maatify\\ExampleBootstrap\\',
        'Maatify\\ExampleAdapter\\',
        'Maatify\\LanguageCore\\Tests\\',
        'Tests\\',
    ];

    /** Environment variable prefixes of the Host; a consumer run must not see them. */
    public const FORBIDDEN_ENVIRONMENT_PREFIXES = ['ADMIN_', 'APP_', 'HOST_', 'DB_', 'MAATIFY_', 'REDIS_'];

    private function __construct() {}

    /** MySQL and MariaDB `ER_LOCK_WAIT_TIMEOUT`. */
    public const LOCK_WAIT_TIMEOUT = 1205;

    /** Whether the throwable, or one it wraps, is a driver lock-wait-timeout error (code 1205), and nothing else. */
    public static function isLockWaitTimeout(\Throwable $failure): bool
    {
        for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof \PDOException && ($current->errorInfo[1] ?? null) === self::LOCK_WAIT_TIMEOUT) {
                return true;
            }
        }

        return false;
    }

    /** The class and driver code of a throwable and of every previous one, for a failure message. */
    public static function describe(\Throwable $failure): string
    {
        $parts = [];
        for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
            $driverCode = $current instanceof \PDOException ? ($current->errorInfo[1] ?? null) : null;
            $code = is_int($driverCode) ? ' driver code ' . $driverCode : '';
            $parts[] = $current::class . $code;
        }

        return implode(' <- ', $parts);
    }

    /**
     * The installed packages of a consumer project, read from Composer's `vendor/composer/installed.json`.
     *
     * @return array<string, array{version: string, require: array<string, string>}> package name => facts
     */
    public static function installedFromJson(string $json): array
    {
        $document = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $packages = is_array($document) && is_array($document['packages'] ?? null) ? $document['packages'] : [];

        $installed = [];
        foreach ($packages as $package) {
            if (!is_array($package) || !is_string($package['name'] ?? null) || !is_string($package['version'] ?? null)) {
                throw new \UnexpectedValueException('installed.json holds a package without a name and a version.');
            }
            $require = [];
            $declared = is_array($package['require'] ?? null) ? $package['require'] : [];
            foreach ($declared as $name => $constraint) {
                if (is_string($constraint)) {
                    $require[(string) $name] = $constraint;
                }
            }
            $installed[$package['name']] = ['version' => $package['version'], 'require' => $require];
        }

        return $installed;
    }

    /**
     * Problems with the installed set: every installed package must be the package itself or reachable from it through
     * the `require` entries of installed packages (no hidden dependency), every package it needs must be installed, its
     * direct requirements must be the declared ones, and `maatify/php-persistence` must be a supported Stable release.
     *
     * @param array<string, array{version: string, require: array<string, string>}> $installed package name => facts
     * @return list<string>
     */
    public static function closureProblems(array $installed): array
    {
        if (!isset($installed[self::ROOT])) {
            return ['The package ' . self::ROOT . ' is not installed.'];
        }

        $problems = [];
        $direct = self::packagesOf($installed[self::ROOT]['require']);
        sort($direct);
        $expected = self::DIRECT;
        sort($expected);
        if ($direct !== $expected) {
            $problems[] = 'The package declares the dependencies [' . implode(', ', $direct) . '] but the harness expects [' . implode(', ', $expected) . '].';
        }

        $reached = [self::ROOT => true];
        $queue = [self::ROOT];
        while ($queue !== []) {
            $name = array_shift($queue);
            foreach (self::packagesOf($installed[$name]['require'] ?? []) as $required) {
                if (!isset($installed[$required])) {
                    $problems[] = $name . ' requires ' . $required . ', which is not installed.';
                    continue;
                }
                if (!isset($reached[$required])) {
                    $reached[$required] = true;
                    $queue[] = $required;
                }
            }
        }

        foreach (array_keys($installed) as $name) {
            if (!isset($reached[$name])) {
                $problems[] = 'The installed package ' . $name . ' is not required by ' . self::ROOT . ' or its closure (a hidden dependency).';
            }
        }

        $persistence = $installed['maatify/php-persistence']['version'] ?? null;
        $version = ltrim($persistence ?? '', 'v');
        if (
            preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $version) !== 1
            || version_compare($version, self::PERSISTENCE_FLOOR, '<')
            || version_compare($version, '2.0.0', '>=')
        ) {
            $problems[] = 'maatify/php-persistence is ' . ($persistence ?? 'not installed') . ', outside the supported Stable ^1.2 range.';
        }

        return $problems;
    }

    /**
     * Autoload prefixes or class names that belong to the Host or to the package's tests.
     *
     * @param list<string> $names PSR-4 prefixes and class names the autoloader knows
     * @return list<string>
     */
    public static function forbiddenAutoloadEntries(array $names): array
    {
        $found = [];
        foreach ($names as $name) {
            foreach (self::FORBIDDEN_PREFIXES as $prefix) {
                if (str_starts_with($name, $prefix)) {
                    $found[] = $name;
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * Environment variable names of the Host.
     *
     * @param list<string> $names
     * @return list<string>
     */
    public static function leakedEnvironment(array $names): array
    {
        $leaked = [];
        foreach ($names as $name) {
            foreach (self::FORBIDDEN_ENVIRONMENT_PREFIXES as $prefix) {
                if (str_starts_with($name, $prefix)) {
                    $leaked[] = $name;
                    break;
                }
            }
        }

        return $leaked;
    }

    /**
     * Filters platform requirements and Composer API pseudo-packages: `php`, `ext-*`, `lib-*`,
     * `composer-runtime-api`, and `composer-plugin-api`.
     *
     * @param array<string, string> $require
     * @return list<string>
     */
    private static function packagesOf(array $require): array
    {
        $packages = [];
        foreach (array_keys($require) as $name) {
            if ($name === 'php' || str_starts_with($name, 'ext-') || str_starts_with($name, 'lib-') || $name === 'composer-runtime-api' || $name === 'composer-plugin-api') {
                continue;
            }
            $packages[] = $name;
        }

        return $packages;
    }
}
