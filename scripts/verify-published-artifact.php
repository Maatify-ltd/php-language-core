<?php

declare(strict_types=1);

/**
 * Published Artifact Verification (CI Workflow Standard §2.6), to run AFTER exact version X is published.
 *
 *   composer verify:published-artifact -- --target=1.0.0-rc.1 --sha=<release-qualified SHA> --tree=<its tree> \
 *       --evidence=/path/to/release-artifact-evidence.json --acceptance-reference=<https URL of the recorded Lead acceptance> \
 *       --accepted-evidence-sha256=<digest of the evidence record named by that acceptance> --evidence-dir=/absolute/new/dir
 *
 * The package and the channel are fixed: this package, from public Packagist serving the GitHub archive of its own
 * repository. There is no option to choose another repository or package. The retained Release Artifact Verification
 * bundle (the evidence record with its two archives beside it) is checked for completeness and correspondence before
 * the channel is asked; the exact version is then installed into a fresh external Composer root and compared with the
 * qualified representation. It is a distribution identity check: it does not replace the Consumer Verification
 * Harness, does not review the documents again and does not own Publication State.
 *
 * Exit status: 0 PASS, 1 NOT PASS (or the result could not be retained), 64 usage, 69 missing prerequisite.
 */

require_once __DIR__ . '/lib/PublishedArtifactChannel.php';
require_once __DIR__ . '/lib/PublishedArtifactVerifier.php';

try {
    ReleaseCommandRunner::assertExternalTemporaryRoot();
} catch (RuntimeException $exception) {
    fwrite(STDERR, 'Refused: ' . $exception->getMessage() . "\n");
    exit(1);
}

$options = getopt('', ['target:', 'sha:', 'tree:', 'evidence:', 'acceptance-reference:', 'accepted-evidence-sha256:', 'evidence-dir:']);
$target = $options['target'] ?? null;
$sha = $options['sha'] ?? null;
$tree = $options['tree'] ?? null;
$evidence = $options['evidence'] ?? null;
$acceptance = $options['acceptance-reference'] ?? null;
$digest = $options['accepted-evidence-sha256'] ?? null;
$directory = $options['evidence-dir'] ?? null;
$arguments = array_values(array_filter(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], 'is_string'));
$unknown = array_filter(array_slice($arguments, 1), static fn(string $argument): bool => preg_match('/^--(target|sha|tree|evidence|acceptance-reference|accepted-evidence-sha256|evidence-dir)=/', $argument) !== 1);
$usage = "Usage: composer verify:published-artifact -- --target=<exact SemVer> --sha=<release-qualified SHA> --tree=<its tree> --evidence=<release-artifact-evidence.json> --acceptance-reference=<https URL of the recorded Lead acceptance> --accepted-evidence-sha256=<digest named by that acceptance> --evidence-dir=<absolute new directory>\n";
if (!is_string($target) || !is_string($sha) || !is_string($tree) || !is_string($evidence) || !is_string($acceptance) || !is_string($digest) || !is_string($directory) || $target === '' || $sha === '' || $tree === '' || $evidence === '' || $acceptance === '' || $digest === '' || $directory === '') {
    fwrite(STDERR, $usage);
    exit(64);
}
if ($unknown !== []) {
    fwrite(STDERR, "The package and the channel are fixed; unknown or unsupported option: " . implode(' ', $unknown) . "\n" . $usage);
    exit(64);
}
if ($directory[0] !== '/') {
    fwrite(STDERR, $usage);
    exit(64);
}
if (!ReleaseArtifactPolicy::isSemVer($target) || preg_match('/^[0-9a-f]{40}$/', $sha) !== 1 || preg_match('/^[0-9a-f]{40}$/', $tree) !== 1) {
    fwrite(STDERR, "The target must be an exact SemVer version and the SHA and tree the full 40-character ids.\n");
    exit(64);
}
if (ReleaseCommandRunner::run(['composer', '--version'])['status'] !== 0 || ReleaseCommandRunner::run(['tar', '--version'])['status'] !== 0) {
    fwrite(STDERR, "Missing prerequisite: composer and tar must be on PATH.\n");
    exit(69);
}
try {
    $directory = ReleaseCommandRunner::prepareOutputDirectory($directory, dirname(__DIR__));
} catch (InvalidArgumentException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(64);
} catch (RuntimeException $exception) {
    fwrite(STDERR, 'Refused: ' . $exception->getMessage() . "\n");
    exit(1);
}

$policy = ReleaseArtifactPolicy::forThisPackage();
$profile = PublishedChannelProfile::approved($policy);
$channel = new PublishedArtifactChannel($profile);
$verifier = new PublishedArtifactVerifier(
    $policy,
    $profile,
    static fn(string $package): array => $channel->fetchMetadata($package),
    static fn(string $work, string $package, string $version): array => $channel->installIsolated($work, $package, $version),
    static fn(array $dist, string $work): array => $channel->fetchPublishedContent($dist, $work),
);
$result = $verifier->verify($evidence, $target, $sha, $tree, $acceptance, $digest);

$retained = true;
try {
    PublishedArtifactVerifier::retain($directory, $result);
} catch (RuntimeException $exception) {
    $retained = false;
    fwrite(STDERR, $exception->getMessage() . "\n");
}

fwrite(STDOUT, sprintf("Published Artifact Verification for %s %s: %s\n", $policy->package, $target, $retained ? ReleaseArtifactPolicy::text($result['result']) : 'NOT PASS (the result could not be retained)'));
$failures = $result['failures'];
foreach (is_array($failures) ? $failures : [] as $failure) {
    fwrite(STDOUT, '  - ' . ReleaseArtifactPolicy::text($failure) . "\n");
}
fwrite(STDOUT, 'Cause disposition: ' . ReleaseArtifactPolicy::text($result['causeDisposition']) . "\n");
fwrite(STDOUT, $retained ? 'Evidence retained in ' . $directory . "\n" : "The verification result was NOT retained.\n");
exit($retained && $result['result'] === 'PASS' ? 0 : 1);
