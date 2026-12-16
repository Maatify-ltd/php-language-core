<?php

declare(strict_types=1);

/**
 * Release Artifact Verification, mechanical component A (CI Workflow Standard §2.5).
 *
 *   composer verify:release-artifact -- --target=1.0.0-rc.1 --sha=<40-character commit> --evidence-dir=/absolute/new/dir
 *
 * Run it from a clean checkout of the exact commit. The target and the commit are explicit inputs: no tag is needed
 * and nothing is chosen from the produced archives. The evidence directory must be outside the repository.
 *
 * Exit status: 0 mechanical PASS, 1 mechanical FAIL or a refused precondition, 64 usage, 69 missing prerequisite.
 * A mechanical PASS is not a Release Artifact Verification PASS: the Lead's semantic review is still required.
 */

require_once __DIR__ . '/lib/ReleaseArtifactVerifier.php';

try {
    ReleaseCommandRunner::assertExternalTemporaryRoot();
} catch (RuntimeException $exception) {
    fwrite(STDERR, 'Refused: ' . $exception->getMessage() . "\n");
    exit(1);
}

$options = getopt('', ['target:', 'sha:', 'evidence-dir:']);
$target = $options['target'] ?? null;
$sha = $options['sha'] ?? null;
$evidence = $options['evidence-dir'] ?? null;
// The verifier verifies the checkout it executes from: there is no root option, so its own bytes are bound to the commit.
$root = dirname(__DIR__);
$unknown = array_filter(array_slice(array_values(array_filter(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], 'is_string')), 1), static fn(string $argument): bool => preg_match('/^--(target|sha|evidence-dir)=/', $argument) !== 1);
if ($unknown !== [] || !is_string($target) || !is_string($sha) || !is_string($evidence)) {
    fwrite(STDERR, "Usage: composer verify:release-artifact -- --target=<exact SemVer> --sha=<full commit SHA> --evidence-dir=<absolute new directory>\n");
    exit(64);
}

foreach (['git', 'composer', 'tar'] as $tool) {
    $probe = ReleaseCommandRunner::run([$tool, '--version']);
    if ($probe['status'] !== 0) {
        fwrite(STDERR, "Missing prerequisite: {$tool} must be on PATH.\n");
        exit(69);
    }
}

try {
    $report = (new ReleaseArtifactVerifier(ReleaseArtifactPolicy::forThisPackage()))->verify($root, $target, $sha, $evidence);
} catch (InvalidArgumentException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(64);
} catch (ReleaseVerificationRefused $exception) {
    // Preserve the diagnostics next to whatever was retained before the refusal (best effort: the exit status is 1 either way).
    if (is_dir($evidence)) {
        @file_put_contents($evidence . '/release-artifact-refusal.txt', $exception->getMessage() . "\n");
    }
    fwrite(STDERR, 'Refused: ' . $exception->getMessage() . "\n");
    exit(1);
}

$components = $report['components'] ?? [];
fwrite(STDOUT, sprintf("Release Artifact Verification (mechanical A) for %s %s at %s\n", ReleaseArtifactPolicy::text($report['package']), $target, $sha));
foreach (is_array($components) ? $components : [] as $component) {
    if (!is_array($component)) {
        continue;
    }
    fwrite(STDOUT, sprintf("  %-18s A: %-14s B: %s\n", ReleaseArtifactPolicy::text($component['id']), ReleaseArtifactPolicy::text($component['mechanical']), ReleaseArtifactPolicy::text($component['semantic'])));
    foreach (is_array($component['failures']) ? $component['failures'] : [] as $failure) {
        fwrite(STDOUT, '      - ' . ReleaseArtifactPolicy::text($failure) . "\n");
    }
}
fwrite(STDOUT, 'Evidence retained in ' . $evidence . "\n");
if ($report['mechanical'] !== 'PASS') {
    fwrite(STDERR, "Mechanical verification FAILED.\n");
    exit(1);
}
fwrite(STDOUT, "Mechanical PASS. Not a RAV PASS: the Lead's semantic review of the raw files and this evidence is still required.\n");
