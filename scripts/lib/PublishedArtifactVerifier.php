<?php

declare(strict_types=1);

require_once __DIR__ . '/ReleaseCommandRunner.php';
require_once __DIR__ . '/ReleaseArtifactPolicy.php';
require_once __DIR__ . '/ReleaseArtifactVerifier.php';
require_once __DIR__ . '/PublishedArtifactChannel.php';

/**
 * Published Artifact Verification (CI Workflow Standard §2.6): after exact version X is externally published, prove
 * that the approved distribution channel serves the qualified immutable artifact.
 *
 * It consumes the retained Release Artifact Verification bundle as immutable input and never repeats the semantic
 * review. The input is checked for completeness and correspondence BEFORE the channel is asked: the exact package,
 * target, commit and tree; the applicable required set taken from the policy rather than from the record; the retained
 * archives and every file hash, recomputed from the retained bytes; the mechanical result of every component; and the
 * digest of the record that the recorded Lead acceptance names. The qualified representation is then fixed from the
 * channel profile, the exact version is read from the repository metadata and installed into a fresh external Composer
 * root, the installation mode is proven from Composer's installed metadata, and the installed files are compared with the
 * qualified representation. Anything missing, ambiguous or different is NOT PASS, and the cause is classified only as far
 * as it is proven.
 *
 * This is publication-integrity evidence only. It does not own Publication State and does not requalify the version.
 */
final class PublishedArtifactVerifier
{
    public const EVIDENCE_FILE = 'published-artifact-evidence.json';

    /** Every obligation of the retained record and whether its mechanical component A applies (CI Workflow Standard §2.5.1). */
    private const COMPONENTS = [
        'RP-MANIFEST' => true,
        'RP-FILES' => true,
        'RP-DIST' => true,
        'RP-CL-STRUCT' => true,
        'RP-ID-TARGET' => true,
        'RP-INSTALL' => true,
        'RP-SEC-LIFECYCLE' => true,
        'RP-NO-FALSE-PUB' => false,
        'RP-TIME-SCOPE' => false,
        'RP-CL-SEMANTIC' => false,
    ];

    /** @var list<string> */
    private array $events = [];

    /** @var array<string, list<string>> failures by kind: evidence, channel, content, cleanup */
    private array $failures = [];

    private bool $contentVerified = false;

    /** @var 'not-run'|'matches'|'differs'|'unavailable' what the direct read of the published dist established */
    private string $publishedContent = 'not-run';

    /**
     * @param Closure(string): list<array<string, mixed>> $metadata the metadata entries of a package
     * @param Closure(string, string, string): array{composerVersion: string, effectiveConfig: string, commands: list<array{command: string, status: int}>, installedPackage: array<string, mixed>, packagePath: string} $installer installs `package` at `version` under the given work directory
     * @param Closure(array<array-key, mixed>, string): array{files: array<string, string>, response: array<string, mixed>} $published reads the published dist directly: the response identity and path => sha256
     * @param list<string> $tarCommand the tar executable
     */
    public function __construct(
        private readonly ReleaseArtifactPolicy $policy,
        private readonly PublishedChannelProfile $profile,
        private readonly Closure $metadata,
        private readonly Closure $installer,
        private readonly Closure $published,
        private readonly array $tarCommand = ['tar'],
    ) {}

    /**
     * @param string $evidencePath the retained release-artifact-evidence.json; the retained archives sit beside it
     * @param string $acceptanceReference the URL of the recorded Lead acceptance
     * @param string $acceptedEvidenceSha256 the digest of the evidence record that acceptance names
     * @return array<string, mixed> the PAV result; `result` is `PASS` or `NOT PASS`
     */
    public function verify(string $evidencePath, string $target, string $sha, string $tree, string $acceptanceReference, string $acceptedEvidenceSha256): array
    {
        $this->events = [];
        $this->failures = [];
        $this->contentVerified = false;
        $this->publishedContent = 'not-run';
        $details = ['installation' => null, 'metadata' => null, 'published' => null];

        $qualified = $this->loadQualifiedEvidence($evidencePath, $target, $sha, $tree, $acceptanceReference, $acceptedEvidenceSha256);
        $this->events[] = 'evidence-validated';

        $representation = null;
        if ($qualified !== null) {
            // Fixed from the channel profile and the retained evidence, before the channel is even asked.
            $representation = ['name' => 'git-archive', 'reason' => 'The approved channel serves the GitHub archive of the tag as dist; the qualified representation is therefore the git archive of the release-qualified SHA.', 'files' => $qualified['git']];
            $this->events[] = 'representation-fixed';
            $details = $this->verifyChannel($qualified, $representation['files'], $target, $sha);
        }

        return $this->result($evidencePath, $target, $sha, $tree, $acceptanceReference, $acceptedEvidenceSha256, $representation, $details);
    }

    /**
     * Writes the result and reads it back. A result that cannot be retained completely is an error, never a silent PASS.
     *
     * @param array<string, mixed> $result
     */
    public static function retain(string $directory, array $result): void
    {
        $path = $directory . '/' . self::EVIDENCE_FILE;
        $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        if (@file_put_contents($path, $json) !== strlen($json) || @file_get_contents($path) !== $json) {
            throw new RuntimeException('The verification result cannot be retained completely: ' . $path);
        }
    }

    /**
     * @return array{git: array<string, string>, composer: array<string, string>, required: list<string>, bundle: array<string, string>}|null
     */
    private function loadQualifiedEvidence(string $path, string $target, string $sha, string $tree, string $acceptance, string $acceptedDigest): ?array
    {
        $parts = parse_url($acceptance);
        if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || ($parts['host'] ?? '') === '' || preg_match('/\s/', $acceptance) === 1) {
            $this->fail('evidence', 'The reference to the recorded Lead acceptance must be the https URL of that record.');
        }
        $raw = is_file($path) ? file_get_contents($path) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            $this->fail('evidence', 'The retained Release Artifact Verification evidence is missing or not valid JSON: ' . $path);

            return null;
        }
        if (preg_match('/^[0-9a-f]{64}$/', $acceptedDigest) !== 1 || !hash_equals($acceptedDigest, (string) hash('sha256', (string) $raw))) {
            $this->fail('evidence', 'The evidence digest named by the recorded acceptance does not match the retained evidence record: the acceptance was not given for this evidence.');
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
        if (preg_match('/^[0-9a-f]{40}$/', $tree) !== 1 || ($data['tree'] ?? null) !== $tree) {
            $this->fail('evidence', 'The evidence records no tree, or another tree than the expected release-qualified tree.');
        }
        $this->checkResult($data);

        $archives = is_array($data['archives'] ?? null) ? $data['archives'] : [];
        $maps = [];
        $bundle = [];
        foreach (['git', 'composer'] as $name) {
            $archive = is_array($archives[$name] ?? null) ? $archives[$name] : [];
            $maps[$name] = $this->checkArchive($name, $archive, dirname($path), $bundle);
        }

        $required = [];
        foreach (is_array($data['requiredFiles'] ?? null) ? $data['requiredFiles'] : [] as $file) {
            if (is_string($file)) {
                $required[] = $file;
            }
        }
        $this->checkRequiredSet($required, $maps['git'], $maps['composer'], is_array($data['releaseFacing'] ?? null) ? $data['releaseFacing'] : []);
        $treeFiles = $this->checkTreeInventory($data['requiredTreeFiles'] ?? null, $maps['git'], $maps['composer']);

        if (($this->failures['evidence'] ?? []) !== []) {
            return null;
        }

        return ['git' => $maps['git'], 'composer' => $maps['composer'], 'required' => array_values(array_unique([...$required, ...$treeFiles])), 'bundle' => $bundle];
    }

    /**
     * The mechanical result must be complete and consistent: a PASS summary, no failure, and every obligation present
     * with a PASS for each mechanical component A.
     *
     * @param array<array-key, mixed> $data
     */
    private function checkResult(array $data): void
    {
        if (($data['mechanical'] ?? null) !== 'PASS') {
            $this->fail('evidence', 'The retained mechanical result is not PASS.');
        }
        if (!is_array($data['failures'] ?? null) || $data['failures'] !== []) {
            $this->fail('evidence', 'The retained record lists failures (or does not state that it has none), so its PASS summary is not consistent.');
        }
        $seen = [];
        foreach (is_array($data['components'] ?? null) ? $data['components'] : [] as $component) {
            if (!is_array($component) || !is_string($component['id'] ?? null)) {
                $this->fail('evidence', 'The retained record holds a component that cannot be read.');
                continue;
            }
            $id = $component['id'];
            if (!array_key_exists($id, self::COMPONENTS) || isset($seen[$id])) {
                $this->fail('evidence', 'The retained record holds an unknown or repeated component: ' . $id);
                continue;
            }
            $seen[$id] = true;
            $failures = $component['failures'] ?? null;
            if (!is_array($failures) || $failures !== []) {
                $this->fail('evidence', 'The component ' . $id . ' lists failures or does not state that it has none.');
            }
            $expected = self::COMPONENTS[$id] ? 'PASS' : 'NOT-APPLICABLE';
            if (($component['mechanical'] ?? null) !== $expected) {
                $this->fail('evidence', 'The component ' . $id . ' has the mechanical result "' . ReleaseArtifactPolicy::text($component['mechanical'] ?? '') . '", expected ' . $expected . '.');
            }
        }
        foreach (array_keys(self::COMPONENTS) as $id) {
            if (!isset($seen[$id])) {
                $this->fail('evidence', 'The retained record has no result for the component ' . $id . '.');
            }
        }
    }

    /**
     * One archive of the record against the retained bytes: the archive file hash, then every file hash recomputed from
     * the extracted archive, must equal what the record states.
     *
     * @param array<array-key, mixed> $archive
     * @param array<string, string> $bundle
     * @return array<string, string> path => sha256 (verified against the retained archive)
     */
    private function checkArchive(string $name, array $archive, string $directory, array &$bundle): array
    {
        $files = is_array($archive['files'] ?? null) ? $archive['files'] : [];
        $map = [];
        foreach ($files as $file => $hash) {
            if (is_string($hash) && preg_match('/^[0-9a-f]{64}$/', $hash) === 1) {
                $map[(string) $file] = $hash;
            }
        }
        if ($map === [] || count($map) !== count($files)) {
            $this->fail('evidence', 'The evidence holds no complete file hashes for the ' . $name . ' archive.');

            return [];
        }
        $digest = $archive['sha256'] ?? null;
        $file = $archive['file'] ?? null;
        if (!is_string($digest) || preg_match('/^[0-9a-f]{64}$/', $digest) !== 1) {
            $this->fail('evidence', 'The evidence holds no archive hash for the ' . $name . ' archive.');

            return [];
        }
        if (!is_string($file) || $file === '' || basename($file) !== $file) {
            $this->fail('evidence', 'The evidence names no retained file for the ' . $name . ' archive.');

            return [];
        }
        $retained = $directory . '/' . $file;
        if (!is_file($retained)) {
            $this->fail('evidence', 'The retained ' . $name . ' archive is absent beside the evidence record: ' . $file);

            return [];
        }
        $bundle[$name] = (string) hash_file('sha256', $retained);
        if ($bundle[$name] !== $digest) {
            $this->fail('evidence', 'The retained ' . $name . ' archive does not have the hash the record states.');

            return [];
        }
        $read = $this->readRetainedArchive($retained, $name);
        if ($read === null) {
            $this->fail('evidence', 'The retained ' . $name . ' archive cannot be read.');

            return [];
        }
        $actual = $read['files'];
        $this->checkListing($name, $archive, $directory, $read['listing']);
        if ($actual !== $map) {
            $differing = array_values(array_unique([...array_keys(array_diff_assoc($actual, $map)), ...array_keys(array_diff_assoc($map, $actual))]));
            sort($differing);
            $this->fail('evidence', 'The file hashes of the ' . $name . ' archive in the record differ from the retained archive: ' . implode(', ', array_slice($differing, 0, 10)));

            return [];
        }

        return $map;
    }

    /**
     * The retained listing must be the listing of the retained archive, with the entry count the record states: a
     * missing, truncated or altered listing is rejected before the channel is asked.
     *
     * @param array<array-key, mixed> $archive
     * @param list<string> $actual the normalized entries of the retained archive
     */
    private function checkListing(string $name, array $archive, string $directory, array $actual): void
    {
        $listing = $archive['listing'] ?? null;
        if (!is_string($listing) || $listing === '' || basename($listing) !== $listing) {
            $this->fail('evidence', 'The evidence names no retained listing for the ' . $name . ' archive.');

            return;
        }
        $path = $directory . '/' . $listing;
        if (!is_file($path)) {
            $this->fail('evidence', 'The retained ' . $name . ' listing is absent beside the evidence record: ' . $listing);

            return;
        }
        if (@file_get_contents($path) !== ReleaseArtifactVerifier::listingText($actual)) {
            $this->fail('evidence', 'The retained ' . $name . ' listing is not the listing of the retained archive (missing, truncated or altered).');
        }
        if (($archive['entryCount'] ?? null) !== count($actual)) {
            $this->fail('evidence', 'The entry count of the ' . $name . ' archive in the record is not the count of the retained archive.');
        }
    }

    /** @return array{files: array<string, string>, listing: list<string>}|null path => sha256 of every file, and the entries, of a retained archive */
    private function readRetainedArchive(string $archive, string $name): ?array
    {
        $work = ReleaseCommandRunner::makeTemporaryDirectory('maatify-pav-bundle-');
        try {
            $list = ReleaseCommandRunner::run([...$this->tarCommand, '-tf', $archive]);
            $result = ReleaseCommandRunner::run([...$this->tarCommand, '-xf', $archive, '-C', $work]);
            if ($list['status'] !== 0 || $result['status'] !== 0) {
                return null;
            }
            $files = [];
            $base = (string) realpath($work);
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $info) {
                if ($info instanceof SplFileInfo && ($info->isFile() || $info->isLink())) {
                    $files[substr($info->getPathname(), strlen($base) + 1)] = $info->isLink() ? 'symlink' : (string) hash_file('sha256', $info->getPathname());
                }
            }
            ksort($files);

            return ['files' => $files, 'listing' => ReleaseArtifactVerifier::normalizeListing($list['stdout'], $name)];
        } finally {
            $this->removeConfirmed($work);
        }
    }

    /** A temporary directory is removed and its removal is confirmed; otherwise the cleanup failure is part of the result. */
    private function removeConfirmed(string $directory): void
    {
        ReleaseCommandRunner::removeTree($directory);
        if (file_exists($directory)) {
            $this->fail('cleanup', 'A temporary directory was not removed: ' . $directory);
        }
    }

    /**
     * The inventory of the files under the required trees that RAV proved to be carried by both archives is consumed
     * from the bound record, and checked against the fixed policy trees and against both retained archives: every file
     * of the qualified (git) archive under a required tree is in the inventory and in the composer archive too.
     *
     * @param array<string, string> $git
     * @param array<string, string> $composer
     * @return list<string>
     */
    private function checkTreeInventory(mixed $recorded, array $git, array $composer): array
    {
        if ($git === [] || $composer === []) {
            return [];
        }
        if (!is_array($recorded) || !array_is_list($recorded)) {
            $this->fail('evidence', 'The record carries no required-tree inventory.');

            return [];
        }
        $inventory = [];
        foreach ($recorded as $file) {
            $inventory[] = ReleaseArtifactPolicy::text($file);
        }
        $expected = [];
        foreach (array_keys($git) as $file) {
            foreach ($this->policy->requiredTrees as $tree) {
                if (str_starts_with($file, $tree)) {
                    $expected[] = $file;
                    break;
                }
            }
        }
        sort($expected);
        $sorted = $inventory;
        sort($sorted);
        if ($sorted !== $expected) {
            $differing = array_values(array_unique([...array_diff($expected, $sorted), ...array_diff($sorted, $expected)]));
            $this->fail('evidence', 'The recorded required-tree inventory is not the set of files of the qualified archive under the required trees: ' . implode(', ', array_slice($differing, 0, 10)));
        }
        foreach ($expected as $file) {
            if (!isset($composer[$file])) {
                $this->fail('evidence', 'A file under a required tree is missing from the composer archive: ' . $file);
            }
        }

        return $expected;
    }

    /**
     * The applicable required set is the policy's, not whatever the record lists: a record cannot shrink it.
     *
     * @param list<string> $recorded
     * @param array<string, string> $git
     * @param array<string, string> $composer
     * @param array<array-key, mixed> $releaseFacing
     */
    private function checkRequiredSet(array $recorded, array $git, array $composer, array $releaseFacing): void
    {
        if ($git === [] || $composer === []) {
            return;
        }
        $applicable = $this->policy->requiredFiles;
        foreach ($this->policy->conditionalFiles as $conditional) {
            if (isset($git[$conditional]) || isset($composer[$conditional])) {
                $applicable[] = $conditional;
            }
        }
        $applicable = array_values(array_unique($applicable));
        sort($applicable);
        $recordedSorted = array_values(array_unique($recorded));
        sort($recordedSorted);
        if (count($recorded) !== count($recordedSorted)) {
            $this->fail('evidence', 'The recorded required set repeats a file.');
        }
        $missing = array_values(array_diff($applicable, $recordedSorted));
        if ($missing !== []) {
            $this->fail('evidence', 'The recorded required set is shorter than the applicable required set: ' . implode(', ', $missing));
        }
        $extra = array_values(array_diff($recordedSorted, $applicable));
        if ($extra !== []) {
            $this->fail('evidence', 'The recorded required set names files that are not in the applicable required set: ' . implode(', ', $extra));
        }
        foreach ($this->policy->requiredTrees as $tree) {
            foreach (['git' => $git, 'composer' => $composer] as $name => $map) {
                $has = false;
                foreach (array_keys($map) as $file) {
                    $has = $has || str_starts_with($file, $tree);
                }
                if (!$has) {
                    $this->fail('evidence', 'The ' . $name . ' archive of the record holds nothing under the required tree ' . $tree);
                }
            }
        }
        foreach ($applicable as $file) {
            $gitHash = $git[$file] ?? null;
            $composerHash = $composer[$file] ?? null;
            if ($gitHash === null || $composerHash === null) {
                $this->fail('evidence', 'A required file has no hash in one of the archives: ' . $file);
            } elseif ($gitHash !== $composerHash || ($releaseFacing[$file] ?? null) !== $gitHash) {
                $this->fail('evidence', 'The retained hashes of a release-facing file disagree between the archives and the tree: ' . $file);
            }
        }
        if (array_diff(array_keys($releaseFacing), $applicable) !== []) {
            $this->fail('evidence', 'The release-facing hashes name files outside the applicable required set.');
        }
    }

    /**
     * @param array{git: array<string, string>, composer: array<string, string>, required: list<string>, bundle: array<string, string>} $qualified
     * @param array<string, string> $expected
     * @return array{installation: array<string, mixed>|null, metadata: array<string, mixed>|null, published: array<string, mixed>|null}
     */
    private function verifyChannel(array $qualified, array $expected, string $target, string $sha): array
    {
        $details = ['installation' => null, 'metadata' => null, 'published' => null];

        try {
            $entries = ($this->metadata)($this->policy->package);
        } catch (Throwable $exception) {
            $this->fail('channel', 'The authoritative repository metadata is unavailable: ' . $exception->getMessage());

            return $details;
        }
        $this->events[] = 'metadata-read';
        $entry = $this->selectEntry($entries, $target);
        if ($entry === null) {
            return $details;
        }
        $details['metadata'] = ['name' => $entry['name'] ?? null, 'version' => $entry['version'] ?? null, 'version_normalized' => $entry['version_normalized'] ?? null, 'dist' => $entry['dist'] ?? null, 'source' => $entry['source'] ?? null];
        $metadataDist = $this->checkMetadataEntry($entry, $target, $sha);
        if ($metadataDist === null || ($this->failures['channel'] ?? []) !== []) {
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
            $details['installation'] = $this->compareInstallation($installation, $metadataDist, $qualified, $expected, $target, $sha, $work);
            if (($this->failures['content'] ?? []) !== []) {
                $details['published'] = $this->readPublishedContent($metadataDist, $expected, $work);
            }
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
     * Exactly one metadata entry must be the target by Composer's version semantics: `1.0.0-rc.1`, `v1.0.0-rc.1` and
     * `1.0.0-RC1` are one version, and its `version_normalized`, when stated, must agree with the pretty version.
     *
     * @param list<array<string, mixed>> $entries
     * @return array<string, mixed>|null
     */
    private function selectEntry(array $entries, string $target): ?array
    {
        $normalizedTarget = ReleaseArtifactPolicy::normalizeVersion($target);
        if ($normalizedTarget === null) {
            $this->fail('channel', 'The target is not a version Composer can normalize: ' . $target);

            return null;
        }
        $candidates = [];
        foreach ($entries as $candidate) {
            $pretty = is_string($candidate['version'] ?? null) ? ReleaseArtifactPolicy::normalizeVersion($candidate['version']) : null;
            $stated = $candidate['version_normalized'] ?? null;
            if ($pretty === $normalizedTarget || $stated === $normalizedTarget) {
                $candidates[] = $candidate;
            }
        }
        if ($candidates === []) {
            $this->fail('channel', 'The repository metadata exposes no exact version ' . $target . '.');

            return null;
        }
        if (count($candidates) > 1) {
            $this->fail('channel', 'The repository metadata exposes ' . count($candidates) . ' entries for ' . $target . ' (duplicate or ambiguous); none is trusted.');

            return null;
        }
        $entry = $candidates[0];
        $pretty = is_string($entry['version'] ?? null) ? ReleaseArtifactPolicy::normalizeVersion($entry['version']) : null;
        $stated = $entry['version_normalized'] ?? null;
        if ($pretty !== $normalizedTarget || ($stated !== null && $stated !== $normalizedTarget)) {
            $this->fail('channel', 'The metadata entry for ' . $target . ' is self-contradictory: its version and version_normalized do not agree.');

            return null;
        }

        return $entry;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<array-key, mixed>|null the dist object
     */
    private function checkMetadataEntry(array $entry, string $target, string $sha): ?array
    {
        if (($entry['name'] ?? null) !== $this->policy->package) {
            $this->fail('channel', 'The metadata entry names another package.');
        }
        $dist = is_array($entry['dist'] ?? null) ? $entry['dist'] : null;
        if ($dist === null || !is_string($dist['url'] ?? null) || !is_string($dist['type'] ?? null)) {
            $this->fail('channel', 'The repository metadata exposes no dist for ' . $target . '; a source-only delivery has no ACTIVE Decision and a source fallback is not a pass.');

            return null;
        }
        $this->checkDist($dist, $sha, 'metadata');
        if (array_key_exists('source', $entry)) {
            // An absent source is optional; an exposed one is never ignored: a malformed one is ambiguous and not trusted.
            if (is_array($entry['source']) && !array_is_list($entry['source'])) {
                $this->checkSource($entry['source'], $sha, 'metadata');
            } else {
                $this->fail('channel', 'The metadata exposes a source that is not an object, so its reference cannot be trusted.');
            }
        }

        return $dist;
    }

    /** @param array<array-key, mixed> $dist */
    private function checkDist(array $dist, string $sha, string $where): void
    {
        if (($dist['reference'] ?? null) !== $sha) {
            $this->fail('channel', 'The ' . $where . ' dist reference is not the release-qualified SHA.');
        }
        if (($dist['type'] ?? null) !== $this->profile->distType) {
            $this->fail('channel', 'The ' . $where . ' dist type is not the approved channel\'s (' . $this->profile->distType . ').');
        }
        $url = is_string($dist['url'] ?? null) ? $dist['url'] : '';
        if (strcasecmp($url, ($this->profile->distUrl)($sha)) !== 0) {
            $this->fail('channel', 'The ' . $where . ' dist URL is not the approved channel\'s archive of the qualified commit: ' . $url);
        }
    }

    /** @param array<array-key, mixed> $source */
    private function checkSource(array $source, string $sha, string $where): void
    {
        if (($source['reference'] ?? null) !== $sha) {
            $this->fail('channel', 'The ' . $where . ' source reference is not the release-qualified SHA.');
        }
        if ($this->profile->sourceUrl !== null && (($source['type'] ?? null) !== 'git' || strcasecmp(is_string($source['url'] ?? null) ? $source['url'] : '', ($this->profile->sourceUrl)()) !== 0)) {
            $this->fail('channel', 'The ' . $where . ' source is not the approved repository of the package.');
        }
    }

    /**
     * @param array{composerVersion: string, effectiveConfig: string, commands: list<array{command: string, status: int}>, installedPackage: array<string, mixed>, packagePath: string} $installation
     * @param array<array-key, mixed> $metadataDist
     * @param array{git: array<string, string>, composer: array<string, string>, required: list<string>, bundle: array<string, string>} $qualified
     * @param array<string, string> $expected
     * @return array<string, mixed> the retained installation evidence
     */
    private function compareInstallation(array $installation, array $metadataDist, array $qualified, array $expected, string $target, string $sha, string $work): array
    {
        $package = $installation['installedPackage'];
        $this->checkInstalledIdentity($package, $metadataDist, $target, $sha);
        $this->checkInstallationCommands($installation);

        $pathReal = realpath($installation['packagePath']);
        $workReal = realpath($work);
        $bound = realpath($work . '/project/vendor');
        // The vendor directory itself must be the real private one: a vendor that is a link to elsewhere bounds nothing.
        $vendorIsPrivate = $workReal !== false && $bound !== false && $bound === $workReal . '/project/vendor';
        $inside = $vendorIsPrivate && $pathReal !== false && str_starts_with($pathReal . '/', $bound . '/') && $pathReal !== $bound;
        if (!$inside) {
            $this->fail('channel', 'The installed package path is not inside the fresh external installation root.');
        }
        $installed = $inside ? $this->installedFiles($installation['packagePath']) : null;
        $problems = 0;
        if ($installed === null) {
            $this->fail('content', 'The installed package path cannot be inspected.');
            ++$problems;
        } else {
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
        }
        $this->events[] = 'compared';
        $this->contentVerified = $problems === 0;

        return [
            'composerVersion' => $installation['composerVersion'],
            'effectiveConfig' => $installation['effectiveConfig'],
            'commands' => $installation['commands'],
            'observedMode' => $package['installation-source'] ?? null,
            'packageIdentity' => ['name' => $package['name'] ?? null, 'version' => $package['version'] ?? null, 'version_normalized' => $package['version_normalized'] ?? null, 'dist' => $package['dist'] ?? null, 'source' => $package['source'] ?? null, 'install-path' => $package['install-path'] ?? null],
            'package' => ['version' => $package['version'] ?? null, 'dist' => $package['dist'] ?? null, 'source' => $package['source'] ?? null],
            'path' => $installation['packagePath'],
            'pathInsideInstallationRoot' => $inside,
            'fileCount' => $installed === null ? null : count($installed),
            'contentHashes' => $installed,
        ];
    }

    /**
     * @param array<string, mixed> $package
     * @param array<array-key, mixed> $metadataDist
     */
    private function checkInstalledIdentity(array $package, array $metadataDist, string $target, string $sha): void
    {
        if (($package['name'] ?? null) !== $this->policy->package) {
            $this->fail('channel', 'The installed package is not ' . $this->policy->package . '.');
        }
        $normalizedTarget = ReleaseArtifactPolicy::normalizeVersion($target);
        $installedVersion = is_string($package['version'] ?? null) ? ReleaseArtifactPolicy::normalizeVersion($package['version']) : null;
        $stated = $package['version_normalized'] ?? null;
        if ($installedVersion === null || $installedVersion !== $normalizedTarget || ($stated !== null && $stated !== $normalizedTarget)) {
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
        if (array_key_exists('source', $package)) {
            if (is_array($package['source']) && !array_is_list($package['source'])) {
                $this->checkSource($package['source'], $sha, 'installed');
            } else {
                $this->fail('channel', 'The installed record exposes a source that is not an object, so its reference cannot be trusted.');
            }
        }
    }

    /** @param array{composerVersion: string, effectiveConfig: string, commands: list<array{command: string, status: int}>, installedPackage: array<string, mixed>, packagePath: string} $installation */
    private function checkInstallationCommands(array $installation): void
    {
        $seen = ['--version' => false, 'update' => false, 'config' => false];
        foreach ($installation['commands'] as $command) {
            if ($command['status'] !== 0) {
                $this->fail('channel', 'An installation command did not succeed (status ' . $command['status'] . '): ' . $command['command']);
            }
            foreach (array_keys($seen) as $word) {
                $seen[$word] = $seen[$word] || str_contains($command['command'], 'composer ' . $word);
            }
        }
        foreach ($seen as $word => $present) {
            if (!$present) {
                $this->fail('channel', 'The installation evidence holds no successful `composer ' . $word . '` command.');
            }
        }
        if (preg_match('/^Composer version \S+/', $installation['composerVersion']) !== 1) {
            $this->fail('channel', 'The Composer version of the installation was not observed.');
        }
        if (trim($installation['effectiveConfig']) === '') {
            $this->fail('channel', 'The effective Composer configuration of the installation was not observed.');
        }
    }

    /**
     * Reads the published `dist` directly, outside Composer, its cache and any mirror, to establish whether the
     * published immutable content itself differs from the qualified content.
     *
     * @param array<array-key, mixed> $dist
     * @param array<string, string> $expected
     * @return array<string, mixed>
     */
    private function readPublishedContent(array $dist, array $expected, string $work): array
    {
        $record = ['url' => $dist['url'] ?? null, 'type' => $dist['type'] ?? null];
        try {
            $read = ($this->published)($dist, $work);
        } catch (Throwable $exception) {
            $this->publishedContent = 'unavailable';

            return [...$record, 'observed' => 'unavailable', 'reason' => $exception->getMessage()];
        }
        // Only a positively established read can classify the cause: a complete response identity and fingerprints.
        $content = $read['files'];
        $response = $read['response'];
        $complete = $content !== []
            && ($response['finalStatus'] ?? null) === 200
            && is_string($response['archiveSha256'] ?? null) && preg_match('/^[0-9a-f]{64}$/', $response['archiveSha256']) === 1
            && ($response['fileCount'] ?? null) === count($content)
            && array_filter($content, static fn(string $hash): bool => $hash !== 'symlink' && preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) === [];
        if (!$complete) {
            $this->publishedContent = 'unavailable';

            return [...$record, 'observed' => 'unavailable', 'reason' => 'The direct read did not establish a complete response identity and file fingerprints.', 'response' => $response];
        }
        $record['response'] = $response;
        $record['contentHashes'] = $content;
        if ($content === $expected) {
            $this->publishedContent = 'matches';

            return [...$record, 'observed' => 'matches', 'fileCount' => count($content)];
        }
        $this->publishedContent = 'differs';
        $differing = array_values(array_unique([...array_keys(array_diff_assoc($content, $expected)), ...array_keys(array_diff_assoc($expected, $content))]));
        sort($differing);

        return [...$record, 'observed' => 'differs', 'fileCount' => count($content), 'differences' => array_slice($differing, 0, 50)];
    }

    /** @return array<string, string>|null path => sha256 of every installed file */
    private function installedFiles(string $path): ?array
    {
        $base = realpath($path);
        if ($base === false || !is_dir($base)) {
            return null;
        }
        $files = [];
        try {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $info) {
                if ($info instanceof SplFileInfo && ($info->isFile() || $info->isLink())) {
                    $relative = substr($info->getPathname(), strlen($base) + 1);
                    $files[$relative] = $info->isLink() ? 'symlink' : (string) hash_file('sha256', $info->getPathname());
                }
            }
        } catch (UnexpectedValueException) {
            return null;
        }
        ksort($files);

        return $files;
    }

    /**
     * The cause is classified only as far as it is proven (CI Workflow Standard §2.6, §2.7): the installed bytes
     * differing is NOT PASS but does not by itself prove that the published immutable content is defective.
     */
    private function disposition(): string
    {
        if ($this->failures === []) {
            return 'none';
        }
        if (isset($this->failures['evidence'])) {
            return 'input-fault: the retained qualification input is missing or inconsistent; publication integrity is NOT PASS until it is restored.';
        }
        if (isset($this->failures['content'])) {
            return match ($this->publishedContent) {
                'differs' => 'content-fault (proven): the published dist, read directly from the approved channel with a positively established response (approved origin, final HTTP 200, complete fingerprints retained in the evidence), differs from the qualified content as well as the installation; the immutable published content is defective, so a new exact release is required (CI Workflow Standard §2.7). Never retag or rewrite the published version.',
                'matches' => 'channel-fault with the qualified content intact: the published dist read directly from the approved channel carries the qualified content, so the differing installation came through the installer, cache, mirror or repository configuration; correct that and repeat PAV without a new release.',
                default => 'undetermined: the installed content differs but the published immutable content could not be read independently, so neither a content fault nor a channel fault is established; the result is NOT PASS and no new release is prescribed.',
            };
        }
        if (isset($this->failures['channel']) && $this->contentVerified) {
            return 'channel-fault with the qualified content intact: correct the channel (metadata, cache, mirror or repository configuration) and repeat PAV without a new release.';
        }
        if (!isset($this->failures['channel'])) {
            return 'cleanup-fault: the verification evidence is complete but its temporary installation root was not removed; remove it and repeat PAV. No release is implied.';
        }

        return 'undetermined: the cause is not established, so the result remains NOT PASS and no new release is prescribed.';
    }

    /**
     * @param array{name: string, reason: string, files: array<string, string>}|null $representation
     * @param array{installation: array<string, mixed>|null, metadata: array<string, mixed>|null, published: array<string, mixed>|null} $details
     * @return array<string, mixed>
     */
    private function result(string $evidencePath, string $target, string $sha, string $tree, string $acceptance, string $acceptedDigest, ?array $representation, array $details): array
    {
        $failures = [];
        foreach ($this->failures as $kind => $list) {
            foreach ($list as $message) {
                $failures[] = $kind . ': ' . $message;
            }
        }
        $pass = $failures === [];

        return [
            'schema' => 2,
            'kind' => 'published-artifact-verification',
            'package' => $this->policy->package,
            'target' => $target,
            'sha' => $sha,
            'tree' => $tree,
            'channel' => $this->profile->name,
            'generatedAt' => gmdate('c'),
            'result' => $pass ? 'PASS' : 'NOT PASS',
            'meaning' => 'Publication-integrity evidence only: it neither establishes Publication State nor re-runs the semantic Release Artifact review.',
            'releaseArtifactEvidence' => $evidencePath,
            'acceptance' => ['reference' => $acceptance, 'acceptedEvidenceSha256' => $acceptedDigest],
            'expectedRepresentation' => $representation === null ? null : ['name' => $representation['name'], 'reason' => $representation['reason'], 'fileCount' => count($representation['files'])],
            'metadata' => $details['metadata'],
            'installation' => $details['installation'],
            'publishedContent' => $details['published'],
            'sequence' => $this->events,
            'failures' => $failures,
            'causeDisposition' => $this->disposition(),
        ];
    }

    private function fail(string $kind, string $message): void
    {
        $this->failures[$kind][] = $message;
    }
}
