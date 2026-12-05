<?php

declare(strict_types=1);

// Verifies the PER Coding Style 3.1 rules that php-cs-fixer's @PER-CS3x0 set does not cover, over every
// package-owned PHP file (see docs/verification/CODING_STYLE.md). Read-only; exits non-zero when any file
// violates a rule. An optional argument names another root (used by the fixtures of the composite coverage
// test); the default is the package root.

require_once __DIR__ . '/lib/PerCs31Verifier.php';

use Maatify\LanguageCore\Tooling\PerCs31Verifier;

$root = $argv[1] ?? dirname(__DIR__);
if (!is_dir($root)) {
    fwrite(STDERR, 'Not a directory: ' . $root . PHP_EOL);
    exit(2);
}

$verifier = new PerCs31Verifier();
$failed = false;
$checked = 0;

$files = [];
if (is_file($root . '/.php-cs-fixer.php')) {
    $files[] = $root . '/.php-cs-fixer.php';
}
foreach (['src', 'tests', 'scripts', 'examples'] as $directory) {
    if (!is_dir($root . '/' . $directory)) {
        continue;
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }
}
sort($files);

if ($files === []) {
    fwrite(STDERR, 'No PHP file found under ' . $root . ': nothing was verified.' . PHP_EOL);
    exit(2);
}

foreach ($files as $path) {
    $code = file_get_contents($path);
    if ($code === false) {
        fwrite(STDERR, 'Cannot read ' . $path . PHP_EOL);
        exit(1);
    }
    ++$checked;
    foreach ($verifier->verify($code) as $violation) {
        $failed = true;
        fwrite(STDERR, substr($path, strlen($root) + 1) . ':' . $violation . PHP_EOL);
    }
    // SHOULD recommendations are reported but never fail the gate.
    foreach ($verifier->advise($code) as $advisory) {
        fwrite(STDOUT, 'advisory ' . substr($path, strlen($root) + 1) . ':' . $advisory . PHP_EOL);
    }
}

if ($failed) {
    fwrite(STDERR, 'PER Coding Style 3.1 verification failed.' . PHP_EOL);
    exit(1);
}

echo 'PER Coding Style 3.1 delta verification passed (' . $checked . ' files).' . PHP_EOL;
