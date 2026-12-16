<?php

declare(strict_types=1);

require_once __DIR__ . '/ReleaseCommandRunner.php';
require_once __DIR__ . '/ReleaseArtifactPolicy.php';
require_once __DIR__ . '/ReleaseArtifactVerifier.php';

/**
 * Published Artifact Verification (CI Workflow Standard §2.6): after exact version X is externally published, prove
 * that the approved distribution channel (Packagist with the GitHub `dist`) serves the qualified immutable artifact.
 *
 * It consumes the retained Release Artifact Verification evidence as immutable input and never repeats the semantic
 * review. The qualified representation to compare with is fixed from the channel policy and that evidence BEFORE
 * anything is installed. It then reads the repository metadata of the exact version, installs it into a fresh
 * external Composer root, proves the observed installation mode from Composer's installed metadata, and compares the
 * actual installed files with the qualified representation. Anything missing, ambiguous or different is NOT PASS.
 *
 * This is publication-integrity evidence only. It does not own Publication State and does not requalify the version.
 */
final class PublishedArtifactVerifier
{
    public const EVIDENCE_FILE = 'published-artifact-evidence.json';

    /** The approved channel of this package: Packagist (public) serving the GitHub tag archive as `dist`. */
    public const CHANNEL = 'packagist-public-with-github-dist';

    /** @var list<string> */
    private array $events = [];

    /** @var array<string, list<string>> failures by kind: evidence, channel, content, cleanup */
    private array $failures = [];

    private bool $contentVerified = false;

    /**
     * @param Closure(string): list<array<string, mixed>> $metadata the expanded repository metadata entries of a package
     * @param Closure(string, string, string): array{composerVersion: string, effectiveConfig: string, commands: list<array{command: string, status: int}>, installedPackage: array<string, mixed>, packagePath: string} $installer installs `package` at `version` under the given work directory
     */
    public function __construct(
        private readonly ReleaseArtifactPolicy $policy,
        private readonly Closure $metadata,
        private readonly Closure $installer,
    ) {}

    /**
     * @return array<string, mixed> the PAV result; `result` is `PASS` or `NOT PASS`
     */
    public function verify(string $evidencePath, string $target, string $sha, string $acceptanceReference): array
    {
        $this->events = [];
        $this->failures = [];
        $this->contentVerified = false;
        $details = ['installation' => null, 'metadata' => null];

        $qualified = $this->loadQualifiedEvidence($evidencePath, $target, $sha, $acceptanceReference);
        $this->events[] = 'evidence-validated';

        $representation = null;
        if ($qualified !== null) {
            // Fixed from the channel policy and the retained evidence, before the channel is even asked.
            $representation = ['name' => 'git-archive', 'reason' => 'The approved channel serves the GitHub tag archive as dist; the qualified representation is therefore the git archive of the release-qualified SHA.', 'files' => $qualified['git']];
            $this->events[] = 'representation-fixed';
            $details = $this->verifyChannel($qualified, $representation['files'], $target, $sha);
        }

        return $this->result($evidencePath, $target, $sha, $acceptanceReference, $representation, $details);
    }

    /**
     * @return array{git: array<string, string>, composer: array<string, string>, required: list<string>}|null
     */
    private function loadQualifiedEvidence(string $path, string $target, string $sha, string $acceptance): ?array
    {
        if (trim($acceptance) === '' || preg_match('/\s/', trim($acceptance)) === 1) {
            $this->fail('evidence', 'The reference to the recorded Lead acceptance is missing (a single token such as a comment URL is required).');
        }
        $raw = is_file($path) ? file_get_contents($path) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            $this->fail('evidence', 'The retained Release Artifact Verification evidence is missing or not valid JSON: ' . $path);

            return null;
        }
        if (($data['schema'] ?? null) !== ReleaseArtifactVerifier::SCHEMA_VERSION || ($data['kind'] ?? null) !== 'release-artifact-verification') {
            $this->fail('evidence', 'The evidence is not a Release Artifact Verification record of the supported schema.');
        }
        if (($data['package'] ?? null) !== $this->policy->package) {
            $this->fail('evidence', 'The evidence is for another package.');
        }
        if (($data['target'] ?? null) !== $target) {
            $this->fail('evidence', 'The evidence is for another target (' . (is_string($data['target'] ?? null) ? $data['target'] : '?') . ', expected ' . $target . ').');
        }
        if (($data['sha'] ?? null) !== $sha) {
            $this->fail('evidence', 'The evidence is for another commit than the expected release-qualified SHA.');
        }
        if (($data['mechanical'] ?? null) !== 'PASS') {
            $this->fail('evidence', 'The retained mechanical result is not PASS.');
        }

        $archives = is_array($data['archives'] ?? null) ? $data['archives'] : [];
        $maps = [];
        foreach (['git', 'composer'] as $name) {
            $archive = is_array($archives[$name] ?? null) ? $archives[$name] : [];
            $files = is_array($archive['files'] ?? null) ? $archive['files'] : [];
            $map = [];
            foreach ($files as $file => $hash) {
                if (is_string($hash) && preg_match('/^[0-9a-f]{64}$/', $hash) === 1) {
                    $map[(string) $file] = $hash;
                }
            }
            if ($map === [] || count($map) !== count($files)) {
                $this->fail('evidence', 'The evidence holds no complete file hashes for the ' . $name . ' archive.');
            }
            if (!is_string($archive['sha256'] ?? null) || preg_match('/^[0-9a-f]{64}$/', $archive['sha256']) !== 1) {
                $this->fail('evidence', 'The evidence holds no archive hash for the ' . $name . ' archive.');
            }
            $maps[$name] = $map;
        }

        $required = [];
        foreach (is_array($data['requiredFiles'] ?? null) ? $data['requiredFiles'] : [] as $file) {
            if (is_string($file)) {
                $required[] = $file;
            }
        }
        if ($required === []) {
            $this->fail('evidence', 'The evidence lists no required files.');
        }
        $releaseFacing = is_array($data['releaseFacing'] ?? null) ? $data['releaseFacing'] : [];
        foreach ($required as $file) {
            $git = $maps['git'][$file] ?? null;
            $composer = $maps['composer'][$file] ?? null;
            if ($git === null || $composer === null) {
                $this->fail('evidence', 'A required file has no hash in one of the archives: ' . $file);
            } elseif ($git !== $composer || ($releaseFacing[$file] ?? null) !== $git) {
                $this->fail('evidence', 'The retained hashes of a release-facing file disagree between the archives and the tree: ' . $file);
            }
        }

        if (($this->failures['evidence'] ?? []) !== []) {
            return null;
        }

        return ['git' => $maps['git'], 'composer' => $maps['composer'], 'required' => $required];
    }

    /**
     * @param array{git: array<string, string>, composer: array<string, string>, required: list<string>} $qualified
     * @param array<string, string> $expected
     * @return array{installation: array<string, mixed>|null, metadata: array<string, mixed>|null}
     */
    private function verifyChannel(array $qualified, array $expected, string $target, string $sha): array
    {
        $details = ['installation' => null, 'metadata' => null];

        try {
            $entries = ($this->metadata)($this->policy->package);
        } catch (Throwable $exception) {
            $this->fail('channel', 'The authoritative repository metadata is unavailable: ' . $exception->getMessage());

            return $details;
        }
        $this->events[] = 'metadata-read';
        $entry = null;
        foreach ($entries as $candidate) {
            if (($candidate['version'] ?? null) === $target) {
                $entry = $candidate;
            }
        }
        if ($entry === null) {
            $this->fail('channel', 'The repository metadata exposes no exact version ' . $target . '.');

            return $details;
        }
        $details['metadata'] = ['name' => $entry['name'] ?? null, 'version' => $target, 'dist' => $entry['dist'] ?? null, 'source' => $entry['source'] ?? null];
        $metadataDist = is_array($entry['dist'] ?? null) ? $entry['dist'] : null;
        if (($entry['name'] ?? null) !== $this->policy->package) {
            $this->fail('channel', 'The metadata entry names another package.');
        }
        if ($metadataDist === null || !is_string($metadataDist['url'] ?? null) || !is_string($metadataDist['type'] ?? null)) {
            $this->fail('channel', 'The repository metadata exposes no dist for ' . $target . '; a source-only delivery has no ACTIVE Decision and a source fallback is not a pass.');

            return $details;
        }
        if (($metadataDist['reference'] ?? null) !== $sha) {
            $this->fail('channel', 'The metadata dist reference is not the release-qualified SHA.');
        }
        $metadataSource = is_array($entry['source'] ?? null) ? $entry['source'] : null;
        if ($metadataSource !== null && ($metadataSource['reference'] ?? null) !== $sha) {
            $this->fail('channel', 'The metadata source reference is not the release-qualified SHA.');
        }
        if ($this->failures !== []) {
            return $details;
        }

        $work = ReleaseCommandRunner::makeTemporaryDirectory('maatify-pav-');
        try {
            try {
                $installation = ($this->installer)($work, $this->policy->package, $target);
            } catch (Throwable $exception) {
                $this->fail('channel', 'The installation from the channel failed: ' . $exception->getMessage());

                return $details;
            }
            $this->events[] = 'installed';
            $this->compareInstallation($installation, $metadataDist, $qualified, $expected, $target, $sha);
            $details['installation'] = [
                'composerVersion' => $installation['composerVersion'],
                'effectiveConfig' => $installation['effectiveConfig'],
                'commands' => $installation['commands'],
                'observedMode' => $installation['installedPackage']['installation-source'] ?? null,
                'package' => ['version' => $installation['installedPackage']['version'] ?? null, 'dist' => $installation['installedPackage']['dist'] ?? null, 'source' => $installation['installedPackage']['source'] ?? null],
            ];
        } finally {
            ReleaseCommandRunner::removeTree($work);
            $this->events[] = 'cleanup';
            if (file_exists($work)) {
                $this->fail('cleanup', 'The temporary installation root was not removed: ' . $work);
            }
        }

        return $details;
    }

    /**
     * @param array{composerVersion: string, effectiveConfig: string, commands: list<array{command: string, status: int}>, installedPackage: array<string, mixed>, packagePath: string} $installation
     * @param array<array-key, mixed> $metadataDist
     * @param array{git: array<string, string>, composer: array<string, string>, required: list<string>} $qualified
     * @param array<string, string> $expected
     */
    private function compareInstallation(array $installation, array $metadataDist, array $qualified, array $expected, string $target, string $sha): void
    {
        $package = $installation['installedPackage'];
        if (($package['version'] ?? null) !== $target) {
            $this->fail('channel', 'The installed version is not the exact version ' . $target . '.');
        }
        // The mode is proven from Composer's installed metadata, never from a flag or a requested preference.
        $mode = $package['installation-source'] ?? null;
        if ($mode !== 'dist') {
            $this->fail('channel', 'The observed installation mode is "' . (is_string($mode) ? $mode : 'unknown') . '", not dist (a source fallback is not a pass).');
        }
        $installedDist = is_array($package['dist'] ?? null) ? $package['dist'] : null;
        if ($installedDist === null || ($installedDist['reference'] ?? null) !== $sha) {
            $this->fail('channel', 'The installed dist reference is not the release-qualified SHA.');
        } elseif (($installedDist['url'] ?? null) !== ($metadataDist['url'] ?? null) || ($installedDist['type'] ?? null) !== ($metadataDist['type'] ?? null)) {
            $this->fail('channel', 'The installed dist type or URL differs from the repository metadata.');
        }
        $installedSource = is_array($package['source'] ?? null) ? $package['source'] : null;
        if ($installedSource !== null && ($installedSource['reference'] ?? null) !== $sha) {
            $this->fail('channel', 'The installed source reference is not the release-qualified SHA.');
        }

        $installed = $this->installedFiles($installation['packagePath']);
        if ($installed === null) {
            $this->fail('content', 'The installed package path cannot be inspected.');

            return;
        }
        $problems = 0;
        foreach ($qualified['required'] as $file) {
            if (!isset($installed[$file])) {
                $this->fail('content', 'A required file is missing from the installed package: ' . $file);
                ++$problems;
            }
        }
        foreach ($expected as $file => $hash) {
            if (!isset($installed[$file])) {
                if (!in_array($file, $qualified['required'], true)) {
                    $this->fail('content', 'A file of the qualified representation is missing from the installed package: ' . $file);
                    ++$problems;
                }
            } elseif ($installed[$file] !== $hash) {
                $this->fail('content', 'An installed file differs from the qualified representation: ' . $file);
                ++$problems;
            }
        }
        foreach (array_keys($installed) as $file) {
            if (!isset($expected[$file])) {
                $this->fail('content', 'An installed file is not part of the qualified representation: ' . $file);
                ++$problems;
            }
        }
        $this->events[] = 'compared';
        $this->contentVerified = $problems === 0;
    }

    /** @return array<string, string>|null path => sha256 of every installed file */
    private function installedFiles(string $path): ?array
    {
        $base = realpath($path);
        if ($base === false || !is_dir($base)) {
            return null;
        }
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $info) {
            if ($info instanceof SplFileInfo && ($info->isFile() || $info->isLink())) {
                $relative = substr($info->getPathname(), strlen($base) + 1);
                $files[$relative] = $info->isLink() ? 'symlink' : (string) hash_file('sha256', $info->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    /**
     * @param array{name: string, reason: string, files: array<string, string>}|null $representation
     * @param array{installation: array<string, mixed>|null, metadata: array<string, mixed>|null} $details
     * @return array<string, mixed>
     */
    private function result(string $evidencePath, string $target, string $sha, string $acceptance, ?array $representation, array $details): array
    {
        $failures = [];
        foreach ($this->failures as $kind => $list) {
            foreach ($list as $message) {
                $failures[] = $kind . ': ' . $message;
            }
        }
        $pass = $failures === [];

        if ($pass) {
            $disposition = 'none';
        } elseif (isset($this->failures['content'])) {
            $disposition = 'content-fault: the published immutable content differs from the qualified content; a new exact release is required (CI Workflow Standard §2.7); do not retag or rewrite.';
        } elseif (isset($this->failures['evidence'])) {
            $disposition = 'input-fault: the retained qualification input is missing or inconsistent; publication integrity is NOT PASS until it is restored.';
        } elseif (isset($this->failures['channel']) && $this->contentVerified) {
            $disposition = 'channel-fault with the qualified content intact: correct the channel (metadata, cache, mirror or repository configuration) and repeat PAV without a new release.';
        } else {
            $disposition = 'undetermined: the cause is not established, so the result remains NOT PASS.';
        }

        return [
            'schema' => 1,
            'kind' => 'published-artifact-verification',
            'package' => $this->policy->package,
            'target' => $target,
            'sha' => $sha,
            'channel' => self::CHANNEL,
            'generatedAt' => gmdate('c'),
            'result' => $pass ? 'PASS' : 'NOT PASS',
            'meaning' => 'Publication-integrity evidence only: it neither establishes Publication State nor re-runs the semantic Release Artifact review.',
            'releaseArtifactEvidence' => $evidencePath,
            'leadAcceptanceReference' => $acceptance,
            'expectedRepresentation' => $representation === null ? null : ['name' => $representation['name'], 'reason' => $representation['reason'], 'fileCount' => count($representation['files'])],
            'metadata' => $details['metadata'],
            'installation' => $details['installation'],
            'sequence' => $this->events,
            'failures' => $failures,
            'causeDisposition' => $disposition,
        ];
    }

    private function fail(string $kind, string $message): void
    {
        $this->failures[$kind][] = $message;
    }
}
