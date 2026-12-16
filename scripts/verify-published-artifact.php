<?php

declare(strict_types=1);

/**
 * Published Artifact Verification (CI Workflow Standard §2.6), to run AFTER exact version X is published.
 *
 *   composer verify:published-artifact -- --target=1.0.0-rc.1 --sha=<release-qualified SHA> \
 *       --evidence=/path/to/release-artifact-evidence.json --acceptance-reference=<recorded Lead acceptance> \
 *       --evidence-dir=/absolute/new/dir [--repository-url=https://repo.packagist.org] [--package=vendor/name]
 *
 * It consumes the retained Release Artifact Verification evidence, installs the exact version from the approved
 * channel into a fresh external Composer root, and compares the installed package with the qualified representation.
 * It is a distribution identity check: it does not replace the Consumer Verification Harness, does not review the
 * documents again and does not own Publication State.
 *
 * Exit status: 0 PASS, 1 NOT PASS, 64 usage, 69 missing prerequisite.
 */

require_once __DIR__ . '/lib/PublishedArtifactChannel.php';
require_once __DIR__ . '/lib/PublishedArtifactVerifier.php';

$options = getopt('', ['target:', 'sha:', 'evidence:', 'acceptance-reference:', 'evidence-dir:', 'repository-url::', 'package::']);
$target = $options['target'] ?? null;
$sha = $options['sha'] ?? null;
$evidence = $options['evidence'] ?? null;
$acceptance = $options['acceptance-reference'] ?? null;
$directory = $options['evidence-dir'] ?? null;
$repository = $options['repository-url'] ?? 'https://repo.packagist.org';
$package = $options['package'] ?? ReleaseArtifactPolicy::forThisPackage()->package;
if (!is_string($target) || !is_string($sha) || !is_string($evidence) || !is_string($acceptance) || !is_string($directory) || !is_string($repository) || !is_string($package) || $directory === '' || $directory[0] !== '/') {
    fwrite(STDERR, "Usage: composer verify:published-artifact -- --target=<exact SemVer> --sha=<release-qualified SHA> --evidence=<release-artifact-evidence.json> --acceptance-reference=<recorded Lead acceptance> --evidence-dir=<absolute new directory> [--repository-url=<https URL>] [--package=<vendor/name>]\n");
    exit(64);
}
if (!ReleaseArtifactPolicy::isSemVer($target) || preg_match('/^[0-9a-f]{40}$/', $sha) !== 1) {
    fwrite(STDERR, "The target must be an exact SemVer version and the SHA the full 40-character commit.\n");
    exit(64);
}
if (ReleaseCommandRunner::run(['composer', '--version'])['status'] !== 0) {
    fwrite(STDERR, "Missing prerequisite: composer must be on PATH.\n");
    exit(69);
}
if (file_exists($directory) && (!is_dir($directory) || (scandir($directory) ?: []) !== ['.', '..'])) {
    fwrite(STDERR, "The evidence directory must be new or empty.\n");
    exit(64);
}
if (!is_dir($directory) && !mkdir($directory, 0700, true)) {
    fwrite(STDERR, "Cannot create the evidence directory.\n");
    exit(64);
}

// The required-file set comes from the retained evidence; only the package identity is needed here.
$policy = new ReleaseArtifactPolicy($package, [], [], [], []);
$verifier = new PublishedArtifactVerifier(
    $policy,
    static fn(string $package): array => PublishedArtifactChannel::fetchMetadata($repository, $package),
    static fn(string $work, string $package, string $version): array => PublishedArtifactChannel::installIsolated($work, $repository, $package, $version),
);
$result = $verifier->verify($evidence, $target, $sha, $acceptance);
file_put_contents($directory . '/' . PublishedArtifactVerifier::EVIDENCE_FILE, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

fwrite(STDOUT, sprintf("Published Artifact Verification for %s %s: %s\n", $policy->package, $target, ReleaseArtifactPolicy::text($result['result'])));
$failures = $result['failures'];
foreach (is_array($failures) ? $failures : [] as $failure) {
    fwrite(STDOUT, '  - ' . ReleaseArtifactPolicy::text($failure) . "\n");
}
fwrite(STDOUT, 'Cause disposition: ' . ReleaseArtifactPolicy::text($result['causeDisposition']) . "\n");
fwrite(STDOUT, 'Evidence retained in ' . $directory . "\n");
exit($result['result'] === 'PASS' ? 0 : 1);
