<?php

declare(strict_types=1);

/**
 * Qualifies the actual interpreter against the locally pinned PHP Runtime Security Standard.
 * Composer installation eligibility is checked separately by PhpCompatibilityPolicy.
 * This dependency-free guard runs before Composer or any package check.
 */
final class PhpVersionPolicy
{
    /** @var array<int, int> minor base (80400 = 8.4) => the first accepted patch of that minor */
    public const FLOORS = [80400 => 80428, 80500 => 80513];

    /** Exact reviewed PHP 8.6.0 source/basis snapshot; not a numeric runtime floor. */
    private const PHP86_EVIDENCE_SHA256 = 'bda74b4c90cef82e4ce3c794e77e237de5858bea5aadcda23c5b375b5d0ac1e5';

    private function __construct() {}

    /**
     * Why the installed interpreter is not acceptable, or null when its Stable build has a qualified security basis. Refused (fail closed): a version string that cannot be read or does not agree with the numeric
     * version id; an Alpha, Beta, RC or development build (a job that qualifies a Stable minor must run a Stable patch,
     * and the id of `8.5.13RC1` equals the floor of 8.5); a minor or patch without a canonical
     * floor or reviewed official branch basis; a patch below the floor.
     * A distribution suffix of a stable build (`8.4.28-1+deb13u1`,
     * `8.4.28-1ubuntu1`) is not a prerelease marker.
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

        // Exact reviewed patch, not a new canonical numeric floor for this branch.
        if ($versionId === 80600) {
            return null;
        }

        if (!isset(self::FLOORS[$minorBase])) {
            return sprintf('PHP minor %d.%d has no declared floor; qualification requires official branch security evidence.', intdiv($minorBase, 10000), intdiv($minorBase % 10000, 100));
        }

        if ($versionId < self::FLOORS[$minorBase]) {
            return 'Installed PHP ' . self::format($versionId) . ' is below the patch floor of its minor (' . self::format(self::FLOORS[$minorBase]) . ').';
        }

        return null;
    }

    /**
     * Binds the implementation floors to the canonical pinned source and identifies that snapshot.
     * Missing or inconsistent inputs fail before the interpreter can qualify.
     */
    public static function securityEvidence(string $manifest, string $standard, ?string $branchSource = null): string
    {
        if (
            preg_match('/^\- \*\*Adoption Commit:\*\* `([a-f0-9]{40})`$/m', $manifest, $commit) !== 1
            || !str_contains($standard, '**Standard ID:** `std-php-runtime-security`')
            || preg_match('/\*\*Standard Version:\*\* `([0-9]+\.[0-9]+\.[0-9]+)`/', $standard, $version) !== 1
        ) {
            throw new RuntimeException('Cannot identify the pinned PHP runtime security policy.');
        }

        preg_match_all('/^\| (8\.[0-9]+) \| (8\.[0-9]+\.[0-9]+) \|/m', $standard, $rows, PREG_SET_ORDER);
        $floors = [];
        foreach ($rows as $row) {
            $parts = array_map(intval(...), explode('.', $row[2]));
            $minor = $parts[0] * 10000 + $parts[1] * 100;
            if ($row[1] !== $parts[0] . '.' . $parts[1] || isset($floors[$minor])) {
                throw new RuntimeException('Invalid canonical PHP runtime security floor table.');
            }
            $floors[$minor] = $minor + $parts[2];
        }
        if ($floors !== self::FLOORS) {
            throw new RuntimeException('PHP runtime guard floors differ from the pinned security policy.');
        }

        $branchSource ??= (string) file_get_contents(__DIR__ . '/../../docs/verification/php-8.6-security.json');
        if (!hash_equals(self::PHP86_EVIDENCE_SHA256, hash('sha256', $branchSource))) {
            throw new RuntimeException('Unreviewed or incomplete official PHP 8.6.0 security evidence.');
        }
        $branch = json_decode($branchSource, true, 512, JSON_THROW_ON_ERROR);
        if (
            !is_array($branch) || ($branch['php_version'] ?? null) !== '8.6.0'
            || ($branch['release_source'] ?? null) !== 'https://www.php.net/releases/index.php?json&version=8.6'
            || ($branch['advisories_source'] ?? null) !== 'https://api.github.com/repos/php/php-src/security-advisories?per_page=100'
            || !is_array($branch['advisories'] ?? null) || $branch['advisories'] === []
            || count($branch['advisories']) !== ($branch['advisory_count'] ?? null)
        ) {
            throw new RuntimeException('Missing or inconsistent official PHP 8.6 branch evidence.');
        }

        $rangeCount = 0;
        foreach ($branch['advisories'] as $advisory) {
            if (
                !is_array($advisory) || !is_string($advisory['ghsa_id'] ?? null)
                || !is_array($advisory['ranges'] ?? null) || $advisory['ranges'] === []
            ) {
                throw new RuntimeException('Incomplete official PHP branch advisory evidence.');
            }
            foreach ($advisory['ranges'] as $range) {
                if (!is_string($range) || $range === '') {
                    throw new RuntimeException('Unreadable official PHP branch advisory range.');
                }
                ++$rangeCount;
            }
        }
        if ($rangeCount !== ($branch['range_count'] ?? null)) {
            throw new RuntimeException('Official PHP branch evidence range count mismatch.');
        }

        return 'Official branch evidence PHP 8.6.0; SHA-256 ' . hash('sha256', $branchSource) . PHP_EOL
            . 'Security policy std-php-runtime-security ' . $version[1]
            . '; adoption ' . $commit[1] . '; SHA-256 ' . hash('sha256', $standard);
    }

    public static function format(int $versionId): string
    {
        return sprintf('%d.%d.%d', intdiv($versionId, 10000), intdiv($versionId % 10000, 100), $versionId % 100);
    }
}
