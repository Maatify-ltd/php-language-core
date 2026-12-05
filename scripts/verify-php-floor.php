<?php

declare(strict_types=1);

// Verifies the ACTUAL installed interpreter against the security patch floor of its minor and records the full version
// (CI Workflow Standard §7.1). A matrix label or a setup input is not evidence. Fails closed below the floor, on a
// minor without a floor, on an Alpha, Beta, RC or development build (a Stable minor is qualified only by a Stable
// patch), and when the version cannot be determined.

require __DIR__ . '/lib/PhpVersionPolicy.php';

echo 'Installed PHP ' . PHP_VERSION . ' (PHP_VERSION_ID ' . PHP_VERSION_ID . ')' . PHP_EOL;

$problem = PhpVersionPolicy::installedProblem(PHP_VERSION_ID, PHP_VERSION);
if ($problem !== null) {
    fwrite(STDERR, $problem . PHP_EOL);
    exit(1);
}

echo 'Patch floor satisfied; Stable release.' . PHP_EOL;
