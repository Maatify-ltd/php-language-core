<?php

declare(strict_types=1);

/**
 * The PHP security patch floors of the package and the two checks that use them (CI Workflow Standard §7.1).
 *
 * The floors are owned by the Composer Package Standard §15.1.1 (minor => first accepted patch, as a PHP_VERSION_ID);
 * this class only verifies them: `verify-php-floor.php` checks the interpreter that is actually installed (its patch
 * against the floor, and that it is a Stable build) and
 * `verify-php-constraint.php` checks the `require.php` constraint with Composer's own constraint semantics, by
 * simulating versions (no interpreter below a floor is ever run or installed).
 *
 * Plain PHP with no dependency: the floor check runs right after the interpreter is set up, before Composer.
 */
final class PhpVersionPolicy
{
    /** @var array<int, int> minor base (80400 = 8.4) => the first accepted patch of that minor */
    public const FLOORS = [80400 => 80427, 80500 => 80512];

    private function __construct() {}

    /**
     * Why the installed interpreter is not acceptable, or null when it is a Stable release at or above the patch floor
     * of its minor. Refused (fail closed): a version string that cannot be read or does not agree with the numeric
     * version id; an Alpha, Beta, RC or development build (a job that qualifies a Stable minor must run a Stable patch,
     * and the id of `8.5.12RC1` equals the floor of 8.5); a minor without a declared floor (outside the supported
     * constraint); a patch below the floor. A distribution suffix of a stable build (`8.4.27-1+deb13u1`,
     * `8.4.27-1ubuntu1`) is not a prerelease marker.
     *
     * @param string $versionString the full `PHP_VERSION` (numeric version plus any extra part)
     */
    public static function installedProblem(int $versionId, string $versionString): ?string
    {
        if (preg_match('/^(\d+)\.(\d+)\.(\d+)(.*)$/', $versionString, $parts) !== 1) {
            return 'The installed PHP version "' . $versionString . '" cannot be read.';
        }

        if ((int) $parts[1] * 10000 + (int) $parts[2] * 100 + (int) $parts[3] !== $versionId) {
            return 'The installed PHP version "' . $versionString . '" does not agree with PHP_VERSION_ID ' . $versionId . '.';
        }

        if (preg_match('/^[-_.+~]?(?:alpha|beta|rc|dev)(?![a-z])/i', $parts[4]) === 1) {
            return 'Installed PHP ' . $versionString . ' is a prerelease (Alpha, Beta, RC or development build), not a Stable patch.';
        }

        $minorBase = intdiv($versionId, 100) * 100;

        if (!isset(self::FLOORS[$minorBase])) {
            return sprintf('PHP minor %d.%d has no declared floor and is outside the supported constraint.', intdiv($minorBase, 10000), intdiv($minorBase % 10000, 100));
        }

        if ($versionId < self::FLOORS[$minorBase]) {
            return 'Installed PHP ' . self::format($versionId) . ' is below the patch floor of its minor (' . self::format(self::FLOORS[$minorBase]) . ').';
        }

        return null;
    }

    /**
     * The versions a correct `require.php` must accept or reject: each floor is accepted, the patch below it is
     * rejected, and the first patch of the next minor without a floor is rejected.
     *
     * @return list<array{string, bool, string}> version, expected acceptance, label
     */
    public static function boundaryCases(): array
    {
        $cases = [];
        foreach (self::FLOORS as $minorBase => $floor) {
            $minor = intdiv($minorBase, 10000) . '.' . intdiv($minorBase % 10000, 100);
            $patch = $floor % 100;
            $cases[] = [$minor . '.' . $patch, true, 'floor of ' . $minor];
            $cases[] = [$minor . '.' . ($patch - 1), false, 'patch below the floor of ' . $minor];
        }
        $lastMinor = array_key_last(self::FLOORS);
        $cases[] = [intdiv($lastMinor, 10000) . '.' . (intdiv($lastMinor % 10000, 100) + 1) . '.0', false, 'first patch of the next minor without a floor'];

        return $cases;
    }

    /**
     * Evaluates every boundary case against a `require.php` constraint with Composer's own semantics.
     *
     * @param callable(string, string): bool $satisfies (version, constraint) => whether the constraint accepts it
     * @return list<array{string, bool, bool, string}> version, expected, actual, label
     */
    public static function evaluate(string $constraint, callable $satisfies): array
    {
        $results = [];
        foreach (self::boundaryCases() as [$version, $expected, $label]) {
            $results[] = [$version, $expected, $satisfies($version, $constraint), $label];
        }

        return $results;
    }

    public static function format(int $versionId): string
    {
        return sprintf('%d.%d.%d', intdiv($versionId, 10000), intdiv($versionId % 10000, 100), $versionId % 100);
    }
}
