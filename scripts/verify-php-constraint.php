<?php

declare(strict_types=1);

// Deterministic constraint-boundary verification of composer.json `require.php` (CI Workflow Standard §7.1).
// Uses Composer's own constraint semantics and only simulates versions: no interpreter below a floor is run or
// installed. Needs the dev dependency composer/semver (composer install first).

use Composer\Semver\Semver;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/lib/PhpCompatibilityPolicy.php';

$composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true, 512, JSON_THROW_ON_ERROR);
$constraint = is_array($composer) && is_array($composer['require'] ?? null) && is_string($composer['require']['php'] ?? null)
    ? $composer['require']['php']
    : null;
if ($constraint === null) {
    fwrite(STDERR, 'composer.json has no require.php constraint' . PHP_EOL);
    exit(1);
}

$failed = false;
foreach (PhpCompatibilityPolicy::evaluate($constraint, Semver::satisfies(...)) as [$version, $expected, $actual, $label]) {
    $ok = $actual === $expected;
    $failed = $failed || !$ok;
    printf("%s  %-7s %s (%s)\n", $ok ? 'ok  ' : 'FAIL', $version, $expected ? 'accepted' : 'rejected', $label);
}

if ($failed) {
    fwrite(STDERR, 'require.php does not match the Owner-selected compatibility scope: ' . $constraint . PHP_EOL);
    exit(1);
}
