<?php

declare(strict_types=1);

require_once __DIR__ . '/ReleaseCommandRunner.php';
require_once __DIR__ . '/ReleaseArtifactPolicy.php';

/** A precondition of Release Artifact Verification that is not met (wrong checkout, bad input): nothing is verified. */
final class ReleaseVerificationRefused extends RuntimeException {}

/**
 * Release Artifact Verification, mechanical component A (CI Workflow Standard §§2.5–2.5.2).
 *
 * For one exact target and one exact commit it builds BOTH a `git archive` and a `composer archive` from a fresh
 * clone pinned to that commit, and proves for each archive: the required files are present, no prohibited file is
 * present, every archived file is byte-identical to its blob in the commit's tree, and the relative links of the
 * consumer documents resolve inside it. It then establishes the deterministic facts of the `RP-…` obligations whose
 * proof is `A` or `A+B`. It never decides a semantic (`B`) component: those are reported as the Lead's. A mechanical
 * PASS is therefore never a RAV PASS.
 *
 * @phpstan-type Archive array{name: string, file: string, root: string, sha256: string, listing: list<string>, files: array<string, array{sha256: string, blob: string}>, problems: list<string>}
 *
 * The retained evidence (JSON, both archives, both listings) is written outside the repository and is the immutable
 * input that Published Artifact Verification consumes.
 */
final class ReleaseArtifactVerifier
{
    public const EVIDENCE_FILE = 'release-artifact-evidence.json';
    public const SCHEMA_VERSION = 1;

    /** Proof components per obligation (CI Workflow Standard §2.5.1): `A` mechanical, `B` semantic (the Lead's). */
    private const COMPONENTS = [
        'RP-MANIFEST' => 'A',
        'RP-FILES' => 'A',
        'RP-DIST' => 'A',
        'RP-CL-STRUCT' => 'A',
        'RP-ID-TARGET' => 'A+B',
        'RP-INSTALL' => 'A+B',
        'RP-SEC-LIFECYCLE' => 'A+B',
        'RP-NO-FALSE-PUB' => 'B',
        'RP-TIME-SCOPE' => 'B',
        'RP-CL-SEMANTIC' => 'B',
    ];

    /** @var list<array{command: string, status: int}> */
    private array $commands = [];

    /** @var array<string, list<string>> failures per obligation */
    private array $failures = [];

    /** The exact text of the retained evidence record, to compare with what is read back. */
    private string $recordJson = '';

    /** @var array<string, string> the scrubbed environment of every Git invocation (no ambient configuration, replacement objects or repository overrides) */
    private array $gitEnvironment = [];

    /**
     * @param list<string> $gitCommand the git executable (a test may route it through a wrapper)
     * @param list<string> $composerCommand the composer executable
     * @param list<string> $tarCommand the tar executable
     */
    public function __construct(
        private readonly ReleaseArtifactPolicy $policy,
        private readonly array $gitCommand = ['git'],
        private readonly array $composerCommand = ['composer'],
        private readonly array $tarCommand = ['tar'],
    ) {}

    /**
     * @return array<string, mixed> the retained evidence; `mechanical` is `PASS` or `FAIL`
     * @throws ReleaseVerificationRefused when a precondition is not met (nothing was verified)
     * @throws InvalidArgumentException on malformed input
     */
    public function verify(string $root, string $target, string $sha, string $evidenceDirectory): array
    {
        $this->commands = [];
        $this->failures = [];

        if (!ReleaseArtifactPolicy::isSemVer($target)) {
            throw new InvalidArgumentException('The target must be an exact SemVer version, got: ' . $target);
        }
        if (preg_match('/^[0-9a-f]{40}$/', $sha) !== 1) {
            throw new InvalidArgumentException('The expected commit must be the full 40-character lowercase SHA-1, got: ' . $sha);
        }
        $rootReal = realpath($root);
        if ($rootReal === false) {
            throw new InvalidArgumentException('The repository root does not exist: ' . $root);
        }
        $evidenceReal = ReleaseCommandRunner::prepareOutputDirectory($evidenceDirectory, $rootReal);

        $work = ReleaseCommandRunner::makeTemporaryDirectory('maatify-rav-');
        try {
            $this->gitEnvironment = $this->isolatedGitEnvironment($work);
            $tree = $this->assertCheckout($rootReal, $sha);
            $evidence = $this->verifyInCleanClone($rootReal, $work, $target, $sha, $tree, $evidenceReal);
            $this->assertRetainedBundle($evidenceReal, $evidence);

            return $evidence;
        } finally {
            ReleaseCommandRunner::removeTree($work);
        }
    }

    /**
     * Every Git invocation runs with no global or system configuration, no replacement objects and no inherited
     * repository variables (GIT_DIR, GIT_INDEX_FILE, GIT_OBJECT_DIRECTORY, …): the environment is built, not filtered.
     *
     * @return array<string, string>
     */
    private function isolatedGitEnvironment(string $work): array
    {
        $home = $work . '/git-home';
        if (!mkdir($home, 0700, true) && !is_dir($home)) {
            throw new ReleaseVerificationRefused('Cannot create the isolated Git home.');
        }

        return ['PATH' => (string) getenv('PATH'), 'HOME' => $home, 'XDG_CONFIG_HOME' => $home, 'GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_NO_REPLACE_OBJECTS' => '1', 'GIT_TERMINAL_PROMPT' => '0', 'LC_ALL' => 'C', 'TMPDIR' => $work];
    }

    /** @return string the tree id of the verified commit */
    private function assertCheckout(string $root, string $sha): string
    {
        $top = $this->git($root, ['rev-parse', '--show-toplevel']);
        if (realpath($top) !== $root) {
            throw new ReleaseVerificationRefused('The root is not the Git root of its repository (' . $top . ').');
        }
        $head = $this->git($root, ['rev-parse', 'HEAD']);
        if ($head !== $sha) {
            throw new ReleaseVerificationRefused('HEAD is ' . $head . ' but the expected commit is ' . $sha . '; check out the exact commit.');
        }
        if ($this->git($root, ['for-each-ref', '--format=%(refname)', 'refs/replace/']) !== '') {
            throw new ReleaseVerificationRefused('The repository carries replacement refs (refs/replace/*), which can make the commit read as other content.');
        }
        $status = $this->git($root, ['status', '--porcelain=v1', '--untracked-files=all']);
        if ($status !== '') {
            throw new ReleaseVerificationRefused("The checkout is not clean; verification needs the exact committed content:\n" . $status);
        }
        $hidden = [];
        foreach (explode("\0", $this->runGit($root, ['ls-files', '-v', '-z'])) as $entry) {
            if ($entry !== '' && $entry[0] !== 'H') {
                $hidden[] = substr($entry, 2);
            }
        }
        if ($hidden !== []) {
            throw new ReleaseVerificationRefused('Tracked files are flagged assume-unchanged or skip-worktree, which hides local changes from Git: ' . implode(', ', $hidden));
        }
        $this->assertWorkingTreeBytes($root, $sha);

        return $this->git($root, ['rev-parse', 'HEAD^{tree}']);
    }

    /**
     * The executing checkout itself is bound to the commit: every tracked file, including the verifier, has exactly the
     * bytes and the executable bit recorded in the commit's tree, whatever Git's index flags or configuration report.
     */
    private function assertWorkingTreeBytes(string $root, string $sha): void
    {
        $differences = [];
        foreach ($this->treeEntries($root, $sha) as $path => $entry) {
            $file = $root . '/' . $path;
            if ($entry['mode'] === '120000' || $entry['type'] !== 'blob') {
                continue;
            }
            if (is_link($file) || !is_file($file)) {
                $differences[] = $path . ' (not a regular file)';
                continue;
            }
            if (ReleaseArtifactPolicy::blobId((string) file_get_contents($file)) !== $entry['oid']) {
                $differences[] = $path . ' (bytes differ from the commit)';
            } elseif ((is_executable($file) ? '100755' : '100644') !== $entry['mode']) {
                $differences[] = $path . ' (mode differs from the commit)';
            }
        }
        if ($differences !== []) {
            throw new ReleaseVerificationRefused("The executing checkout does not carry the committed bytes of the commit:\n" . implode("\n", $differences));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function verifyInCleanClone(string $root, string $work, string $target, string $sha, string $tree, string $evidenceDirectory): array
    {
        $checkout = $work . '/checkout';
        $this->git($work, ['clone', '--quiet', '--no-hardlinks', '--no-checkout', $root, $checkout]);
        $this->git($checkout, ['checkout', '--quiet', '--detach', $sha]);
        if ($this->git($checkout, ['rev-parse', 'HEAD']) !== $sha || $this->git($checkout, ['rev-parse', 'HEAD^{tree}']) !== $tree) {
            throw new ReleaseVerificationRefused('The clean clone does not carry the exact commit and tree.');
        }
        if ($this->git($checkout, ['status', '--porcelain=v1', '--untracked-files=all', '--ignored']) !== '') {
            throw new ReleaseVerificationRefused('The clean clone is not clean.');
        }

        $blobs = $this->treeBlobs($checkout, $sha);
        $evidenceDirectory = (string) realpath($evidenceDirectory);

        $gitArchive = $evidenceDirectory . '/git-archive.tar';
        $this->git($checkout, ['archive', '--format=tar', '--output=' . $gitArchive, $sha]);
        $this->assertWritten($gitArchive);

        $composerOut = $work . '/composer-out';
        mkdir($composerOut, 0700);
        mkdir($work . '/home', 0700);
        $composerArchive = $evidenceDirectory . '/composer-archive.tar';
        $result = ReleaseCommandRunner::run(
            [...$this->composerCommand, 'archive', '--format=tar', '--dir=' . $composerOut, '--file=composer-archive', '--no-interaction'],
            $checkout,
            ['PATH' => (string) getenv('PATH'), 'HOME' => $work . '/home', 'COMPOSER_HOME' => $work . '/home', 'COMPOSER_CACHE_DIR' => $work . '/home/cache', 'COMPOSER_NO_INTERACTION' => '1', 'TMPDIR' => $work],
        );
        $this->record('composer archive', $result['status']);
        $composerProduced = $result['status'] === 0 && is_file($composerOut . '/composer-archive.tar') && rename($composerOut . '/composer-archive.tar', $composerArchive);

        $archives = [];
        $archives['git'] = $this->inspectArchive('git', $gitArchive, $work . '/extract-git', $evidenceDirectory . '/git-archive.listing', $blobs);
        $archives['composer'] = $composerProduced
            ? $this->inspectArchive('composer', $composerArchive, $work . '/extract-composer', $evidenceDirectory . '/composer-archive.listing', $blobs)
            : ['name' => 'composer', 'file' => 'composer-archive.tar', 'root' => '', 'sha256' => '', 'listing' => [], 'files' => [], 'problems' => ['composer archive could not be produced: ' . trim($result['stderr'] . $result['stdout'])]];

        $treeFiles = [];
        foreach ($blobs as $path => $oid) {
            $treeFiles[$path] = (string) hash('sha256', $this->blob($checkout, $oid));
        }
        $this->checkFilesAndDistribution($blobs, $archives);
        $this->checkManifest($checkout, $blobs);
        $this->checkChangelog($checkout, $blobs, $target);
        $this->checkIdentityAndInstall($checkout, $blobs, $target);
        $this->checkSecurityLifecycle($checkout, $blobs, $target);
        $this->checkLinks($archives);

        return $this->writeEvidence($evidenceDirectory, $checkout, $target, $sha, $tree, $archives, $treeFiles, $blobs);
    }

    /**
     * Tree blobs of the commit: path => blob id. A symlink or submodule in the tree is refused (not distributable here).
     *
     * @return array<string, string>
     */
    private function treeBlobs(string $checkout, string $sha): array
    {
        $blobs = [];
        foreach ($this->treeEntries($checkout, $sha) as $path => $entry) {
            if ($entry['type'] !== 'blob' || $entry['mode'] === '120000') {
                $this->fail('RP-FILES', 'The tree carries a ' . ($entry['mode'] === '120000' ? 'symlink' : $entry['type']) . ' that the artifact checks do not support: ' . $path);
                continue;
            }
            $blobs[$path] = $entry['oid'];
        }

        return $blobs;
    }

    /** @return array<string, array{mode: string, type: string, oid: string}> every entry of the commit's tree by path */
    private function treeEntries(string $directory, string $sha): array
    {
        $result = ReleaseCommandRunner::run([...$this->gitCommand, 'ls-tree', '-r', '-z', '--full-tree', $sha], $directory, $this->gitEnvironment);
        $this->record('git ls-tree -r', $result['status']);
        if ($result['status'] !== 0) {
            throw new ReleaseVerificationRefused('git ls-tree failed: ' . $result['stderr']);
        }
        $entries = [];
        foreach (explode("\0", $result['stdout']) as $entry) {
            if ($entry === '') {
                continue;
            }
            if (preg_match('/^(\d{6}) (\w+) ([0-9a-f]{40})\t(.+)$/s', $entry, $match) !== 1) {
                throw new ReleaseVerificationRefused('Unreadable tree entry.');
            }
            $entries[$match[4]] = ['mode' => $match[1], 'type' => $match[2], 'oid' => $match[3]];
        }

        return $entries;
    }

    private function blob(string $checkout, string $oid): string
    {
        $result = ReleaseCommandRunner::run([...$this->gitCommand, 'cat-file', 'blob', $oid], $checkout, $this->gitEnvironment);
        if ($result['status'] !== 0) {
            throw new ReleaseVerificationRefused('Cannot read blob ' . $oid);
        }

        return $result['stdout'];
    }

    /**
     * The sorted entries of a `tar -tf` output: the form in which the listing of an archive is retained and re-checked.
     *
     * @return list<string>
     */
    public static function normalizeListing(string $tarOutput, string $name): array
    {
        $listing = [];
        foreach (explode("\n", trim($tarOutput)) as $line) {
            $entry = rtrim(str_starts_with($line, './') ? substr($line, 2) : $line, '/');
            if ($line === '' || $entry === '') {
                continue;
            }
            if ($line[0] === '/' || in_array('..', explode('/', $entry), true)) {
                throw new ReleaseVerificationRefused('The ' . $name . ' archive has an unsafe entry: ' . $line);
            }
            $listing[] = $entry;
        }
        sort($listing);

        return $listing;
    }

    /**
     * The retained text of a listing.
     *
     * @param list<string> $listing
     */
    public static function listingText(array $listing): string
    {
        return implode("\n", $listing) . "\n";
    }

    /**
     * Lists, extracts and fingerprints one archive.
     *
     * @param array<string, string> $blobs
     * @return Archive
     */
    private function inspectArchive(string $name, string $archive, string $extractTo, string $listingFile, array $blobs): array
    {
        $problems = [];
        $list = ReleaseCommandRunner::run([...$this->tarCommand, '-tf', $archive]);
        $this->record($name . ' archive: tar -tf', $list['status']);
        if ($list['status'] !== 0) {
            throw new ReleaseVerificationRefused('Cannot list the ' . $name . ' archive: ' . $list['stderr']);
        }
        $listing = self::normalizeListing($list['stdout'], $name);
        $this->write($listingFile, self::listingText($listing));

        mkdir($extractTo, 0700);
        $extract = ReleaseCommandRunner::run([...$this->tarCommand, '-xf', $archive, '-C', $extractTo]);
        $this->record($name . ' archive: tar -xf', $extract['status']);
        if ($extract['status'] !== 0) {
            throw new ReleaseVerificationRefused('Cannot extract the ' . $name . ' archive: ' . $extract['stderr']);
        }

        $files = [];
        $base = (string) realpath($extractTo);
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $info) {
            if (!$info instanceof SplFileInfo) {
                continue;
            }
            $path = substr($info->getPathname(), strlen($base) + 1);
            if ($info->isLink()) {
                $problems[] = 'a symlink is not supported: ' . $path;
                continue;
            }
            $bytes = (string) file_get_contents($info->getPathname());
            $files[$path] = ['sha256' => (string) hash('sha256', $bytes), 'blob' => ReleaseArtifactPolicy::blobId($bytes)];
        }
        ksort($files);

        foreach ($files as $path => $fingerprint) {
            if (!isset($blobs[$path])) {
                $problems[] = 'archived file that is not in the commit tree: ' . $path;
            } elseif ($blobs[$path] !== $fingerprint['blob']) {
                $problems[] = 'bytes differ from the commit tree: ' . $path;
            }
        }

        return [
            'name' => $name,
            'file' => basename($archive),
            'root' => $base,
            'sha256' => (string) hash_file('sha256', $archive),
            'listing' => $listing,
            'files' => $files,
            'problems' => $problems,
        ];
    }

    /**
     * @param array<string, string> $blobs
     * @param array<string, Archive> $archives
     */
    private function checkFilesAndDistribution(array $blobs, array $archives): void
    {
        foreach ($blobs as $path => $oid) {
            if (ReleaseArtifactPolicy::isProhibited($path)) {
                $this->fail('RP-FILES', 'The commit tree tracks a prohibited path: ' . $path);
            }
        }
        $required = $this->requiredFiles($blobs);
        foreach ($required as $path) {
            if (!isset($blobs[$path])) {
                $this->fail('RP-FILES', 'A required file is absent from the commit tree: ' . $path);
            }
        }

        foreach ($archives as $name => $archive) {
            $label = $name . ' archive';
            foreach ($required as $path) {
                if (isset($blobs[$path]) && !isset($archive['files'][$path])) {
                    $this->fail('RP-FILES', 'A required file is missing from the ' . $label . ': ' . $path);
                }
            }
            foreach ($blobs as $path => $oid) {
                if (!isset($archive['files'][$path]) && $this->inRequiredTree($path)) {
                    $this->fail('RP-FILES', 'A file of a required directory is missing from the ' . $label . ': ' . $path);
                }
            }
            foreach ($archive['listing'] as $entry) {
                if ($this->policy->isDevelopmentOnly($entry)) {
                    $this->fail('RP-FILES', 'A repository-development path is part of the ' . $label . ': ' . $entry);
                }
                if (ReleaseArtifactPolicy::isProhibited($entry)) {
                    $this->fail('RP-FILES', 'A prohibited path is part of the ' . $label . ': ' . $entry);
                }
            }
            foreach ($archive['problems'] as $problem) {
                $this->fail('RP-DIST', 'The ' . $label . ': ' . $problem);
            }
            if ($archive['files'] === []) {
                $this->fail('RP-DIST', 'The ' . $label . ' holds no files.');
            }
        }

        // The two archives must agree on every release-facing file (and so on every file both carry).
        foreach ($required as $path) {
            $git = $archives['git']['files'][$path]['sha256'] ?? null;
            $composer = $archives['composer']['files'][$path]['sha256'] ?? null;
            if ($git !== null && $composer !== null && $git !== $composer) {
                $this->fail('RP-DIST', 'The git archive and the composer archive carry different bytes for: ' . $path);
            }
        }
    }

    /**
     * @param array<string, string> $blobs
     * @return list<string>
     */
    private function requiredFiles(array $blobs): array
    {
        $required = $this->policy->requiredFiles;
        foreach ($this->policy->conditionalFiles as $path) {
            if (isset($blobs[$path])) {
                $required[] = $path;
            }
        }

        return $required;
    }

    /**
     * The inventory of every tracked file under a required tree: the files RAV proved to be carried by both archives.
     *
     * @param array<string, string> $blobs
     * @return list<string>
     */
    private function requiredTreeFiles(array $blobs): array
    {
        $files = array_values(array_filter(array_keys($blobs), fn(string $path): bool => $this->inRequiredTree($path)));
        sort($files);

        return $files;
    }

    private function inRequiredTree(string $path): bool
    {
        foreach ($this->policy->requiredTrees as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, string> $blobs */
    private function checkManifest(string $checkout, array $blobs): void
    {
        $oid = $blobs[ReleaseArtifactPolicy::MANIFEST] ?? null;
        if ($oid === null) {
            $this->fail('RP-MANIFEST', 'composer.json is absent from the commit tree.');

            return;
        }
        $manifest = json_decode($this->blob($checkout, $oid), true);
        if (!is_array($manifest)) {
            $this->fail('RP-MANIFEST', 'composer.json is not a valid JSON object.');

            return;
        }
        if (($manifest['name'] ?? null) !== $this->policy->package) {
            $this->fail('RP-MANIFEST', 'composer.json names "' . (is_string($manifest['name'] ?? null) ? $manifest['name'] : '?') . '", not ' . $this->policy->package . '.');
        }
        if (array_key_exists('version', $manifest)) {
            $this->fail('RP-MANIFEST', 'composer.json must not hard-code a "version": the exact version comes from the tag.');
        }
    }

    /** @param array<string, string> $blobs */
    private function checkChangelog(string $checkout, array $blobs, string $target): void
    {
        $text = $this->text($checkout, $blobs, ReleaseArtifactPolicy::CHANGELOG);
        if ($text === null) {
            $this->fail('RP-CL-STRUCT', 'CHANGELOG.md is absent from the commit tree.');

            return;
        }
        $headings = [];
        foreach (explode("\n", ReleaseArtifactPolicy::withoutFencedCode($text)) as $line) {
            if (preg_match('/^## \[([^\]]+)\](.*)$/', $line, $match) === 1) {
                $headings[] = [$match[1], rtrim($match[2])];
            }
        }
        $targetEntries = array_values(array_filter($headings, static fn(array $heading): bool => $heading[0] === $target));
        if (count($targetEntries) !== 1) {
            $this->fail('RP-CL-STRUCT', 'The CHANGELOG must carry the exact section [' . $target . '] once (found ' . count($targetEntries) . ').');

            return;
        }
        if ($targetEntries[0][1] !== '') {
            $this->fail('RP-CL-STRUCT', 'The [' . $target . '] section is not undated and plain: "' . $targetEntries[0][1] . '".');
        }
        $versions = array_values(array_filter($headings, static fn(array $heading): bool => $heading[0] !== 'Unreleased'));
        if (($versions[0][0] ?? null) !== $target) {
            $this->fail('RP-CL-STRUCT', 'The [' . $target . '] section must be the newest release section.');
        }
        if (isset($headings[0]) && $headings[0][0] !== 'Unreleased' && array_search('Unreleased', array_column($headings, 0), true) !== false) {
            $this->fail('RP-CL-STRUCT', '[Unreleased] must precede every release section.');
        }
    }

    /** @param array<string, string> $blobs */
    private function checkIdentityAndInstall(string $checkout, array $blobs, string $target): void
    {
        foreach ([ReleaseArtifactPolicy::README, ReleaseArtifactPolicy::SECURITY, ReleaseArtifactPolicy::LLMS] as $file) {
            $text = $this->text($checkout, $blobs, $file);
            if ($text === null || !ReleaseArtifactPolicy::namesTarget($text, $target)) {
                $this->fail('RP-ID-TARGET', $file . ' does not name the exact target ' . $target . '.');
            }
        }

        $readme = $this->text($checkout, $blobs, ReleaseArtifactPolicy::README);
        if ($readme === null) {
            $this->fail('RP-INSTALL', 'README.md is absent from the commit tree.');

            return;
        }
        $package = preg_quote($this->policy->package, '/');
        $count = preg_match_all('/composer require\s+' . $package . '(?::([^\s`\'"]+))?/', $readme, $matches);
        $versions = $matches[1] ?? [];
        if ($count === 0 || !in_array($target, $versions, true)) {
            $this->fail('RP-INSTALL', 'README.md does not show the exact installation command `composer require ' . $this->policy->package . ':' . $target . '`.');
        }
        foreach ($versions as $version) {
            if ($version !== $target) {
                $this->fail('RP-INSTALL', 'README.md shows an installation command for ' . ($version === '' ? 'no exact version' : $version) . ', not the target ' . $target . '.');
            }
        }
    }

    /** @param array<string, string> $blobs */
    private function checkSecurityLifecycle(string $checkout, array $blobs, string $target): void
    {
        $text = $this->text($checkout, $blobs, ReleaseArtifactPolicy::SECURITY);
        if ($text === null) {
            $this->fail('RP-SEC-LIFECYCLE', 'SECURITY.md is absent from the commit tree.');

            return;
        }
        $lines = explode("\n", $text);
        $support = array_search(ReleaseArtifactPolicy::SECURITY_SUPPORT_HEADING, $lines, true);
        $lifecycle = array_search(ReleaseArtifactPolicy::SECURITY_LIFECYCLE_HEADING, $lines, true);
        if ($support === false) {
            $this->fail('RP-SEC-LIFECYCLE', 'SECURITY.md has no "' . ReleaseArtifactPolicy::SECURITY_SUPPORT_HEADING . '" section.');
        }
        if ($lifecycle === false) {
            $this->fail('RP-SEC-LIFECYCLE', 'SECURITY.md has no "' . ReleaseArtifactPolicy::SECURITY_LIFECYCLE_HEADING . '" section that labels the artifact lifecycle separately.');

            return;
        }
        $section = [];
        for ($index = $lifecycle + 1; $index < count($lines) && preg_match('/^#{1,2} /', $lines[$index]) !== 1; ++$index) {
            $section[] = $lines[$index];
        }
        if (!ReleaseArtifactPolicy::namesTarget(implode("\n", $section), $target)) {
            $this->fail('RP-SEC-LIFECYCLE', 'The artifact lifecycle section of SECURITY.md does not name the exact target ' . $target . '.');
        }
    }

    /**
     * @param array<string, Archive> $archives
     */
    private function checkLinks(array $archives): void
    {
        foreach ($archives as $name => $archive) {
            // Every distributed document (Markdown and llms.txt): a link into an excluded or absent file is a broken link.
            foreach (array_keys($archive['files']) as $document) {
                if (!str_ends_with($document, '.md') && $document !== ReleaseArtifactPolicy::LLMS) {
                    continue;
                }
                $text = (string) file_get_contents($this->archiveFilePath($archive, $document));
                foreach ($this->relativeLinks(ReleaseArtifactPolicy::withoutFencedCode($text)) as $link) {
                    $resolved = $this->resolveLink($document, $link);
                    if ($resolved === null || !$this->existsIn($archive, $resolved)) {
                        $this->fail('RP-FILES', 'A relative link of ' . $document . ' does not resolve inside the ' . $name . ' archive: ' . $link);
                    }
                }
            }
        }
    }

    /** @param Archive $archive */
    private function archiveFilePath(array $archive, string $path): string
    {
        return $archive['root'] . '/' . $path;
    }

    /** @return list<string> */
    private function relativeLinks(string $markdown): array
    {
        $links = [];
        $patterns = ['/\]\(\s*<?([^)\s>]+)>?(?:\s+"[^"]*")?\s*\)/', '/^\[[^\]]+\]:\s*(\S+)/m'];
        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $markdown, $matches);
            foreach ($matches[1] as $target) {
                if (preg_match('#^([a-z][a-z0-9+.-]*:|//|\#)#i', $target) === 1) {
                    continue;
                }
                $links[] = $target;
            }
        }

        return array_values(array_unique($links));
    }

    private function resolveLink(string $document, string $link): ?string
    {
        $path = rawurldecode((string) preg_replace('/[?#].*$/', '', $link));
        if ($path === '') {
            return '';
        }
        $base = $path[0] === '/' ? '' : (dirname($document) === '.' ? '' : dirname($document) . '/');

        return ReleaseArtifactPolicy::normalizePath($base . $path);
    }

    /** @param Archive $archive */
    private function existsIn(array $archive, string $path): bool
    {
        if ($path === '' || isset($archive['files'][$path])) {
            return true;
        }
        foreach (array_keys($archive['files']) as $file) {
            if (str_starts_with($file, $path . '/')) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, string> $blobs */
    private function text(string $checkout, array $blobs, string $path): ?string
    {
        return isset($blobs[$path]) ? $this->blob($checkout, $blobs[$path]) : null;
    }

    /**
     * @param array<string, Archive> $archives
     * @param array<string, string> $treeFiles
     * @param array<string, string> $blobs
     * @return array<string, mixed>
     */
    private function writeEvidence(string $directory, string $checkout, string $target, string $sha, string $tree, array $archives, array $treeFiles, array $blobs): array
    {
        $required = $this->requiredFiles($blobs);
        $releaseFacing = [];
        foreach ($required as $path) {
            if (isset($treeFiles[$path])) {
                $releaseFacing[$path] = $treeFiles[$path];
            }
        }

        $components = [];
        foreach (self::COMPONENTS as $id => $proof) {
            $mechanical = str_contains($proof, 'A');
            $failures = $this->failures[$id] ?? [];
            $components[] = [
                'id' => $id,
                'proof' => $proof,
                'mechanical' => $mechanical ? ($failures === [] ? 'PASS' : 'FAIL') : 'NOT-APPLICABLE',
                'semantic' => str_contains($proof, 'B') ? 'LEAD-REQUIRED (not evaluated by this tool)' : 'NOT-REQUIRED',
                'failures' => $failures,
            ];
        }
        $allFailures = [];
        foreach ($this->failures as $id => $list) {
            foreach ($list as $failure) {
                $allFailures[] = $id . ': ' . $failure;
            }
        }

        $archiveEvidence = [];
        foreach ($archives as $name => $archive) {
            $files = [];
            foreach ($archive['files'] as $path => $fingerprint) {
                $files[$path] = $fingerprint['sha256'];
            }
            $archiveEvidence[$name] = ['file' => $archive['file'], 'listing' => $name . '-archive.listing', 'sha256' => $archive['sha256'], 'entryCount' => count($archive['listing']), 'files' => $files];
        }

        $manifest = json_decode((string) $this->text($checkout, $blobs, ReleaseArtifactPolicy::MANIFEST), true);
        $attributes = $this->text($checkout, $blobs, '.gitattributes');
        $evidence = [
            'schema' => self::SCHEMA_VERSION,
            'kind' => 'release-artifact-verification',
            'package' => $this->policy->package,
            'target' => $target,
            'sha' => $sha,
            'tree' => $tree,
            'generatedAt' => gmdate('c'),
            'mechanical' => $allFailures === [] ? 'PASS' : 'FAIL',
            'status' => 'Mechanical component A only. This is NOT a Release Artifact Verification PASS: the semantic B components and the Lead acceptance on the raw files and this evidence are still required (CI Workflow Standard §§2.5.1, 2.5.3).',
            'requiredFiles' => $required,
            'requiredTreeFiles' => $this->requiredTreeFiles($blobs),
            'releaseFacing' => $releaseFacing,
            'archives' => $archiveEvidence,
            'archiveRules' => [
                'composerArchiveKey' => is_array($manifest) ? ($manifest['archive'] ?? null) : null,
                'gitattributes' => $attributes === null ? [] : array_values(array_filter(array_map('trim', explode("\n", $attributes)), static fn(string $line): bool => $line !== '' && $line[0] !== '#')),
            ],
            'tools' => ['php' => PHP_VERSION, 'git' => $this->git($checkout, ['--version']), 'composer' => $this->toolVersion([...$this->composerCommand, '--version']), 'tar' => $this->toolVersion([...$this->tarCommand, '--version'])],
            'commands' => $this->commands,
            'components' => $components,
            'failures' => $allFailures,
        ];
        $this->recordJson = json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $this->write($directory . '/' . self::EVIDENCE_FILE, $this->recordJson);

        return $evidence;
    }

    /** A retained file that cannot be written completely is a refusal: evidence is never silently lost. */
    private function write(string $path, string $contents): void
    {
        if (@file_put_contents($path, $contents) !== strlen($contents)) {
            throw new ReleaseVerificationRefused('The evidence file cannot be written completely: ' . $path);
        }
    }

    private function assertWritten(string $path): void
    {
        if (!is_file($path) || filesize($path) === 0) {
            throw new ReleaseVerificationRefused('The retained file was not produced: ' . $path);
        }
    }

    /**
     * Reads the retained bundle back: the evidence record decodes, and the retained archives and listings exist and
     * carry exactly the hashes and entries the record states. A bundle that cannot be re-read is not evidence.
     *
     * @param array<string, mixed> $evidence
     */
    private function assertRetainedBundle(string $directory, array $evidence): void
    {
        if (@file_get_contents($directory . '/' . self::EVIDENCE_FILE) !== $this->recordJson) {
            throw new ReleaseVerificationRefused('The retained evidence record read back is not exactly the record that was generated.');
        }
        $archives = is_array($evidence['archives'] ?? null) ? $evidence['archives'] : [];
        foreach (['git', 'composer'] as $name) {
            $archive = is_array($archives[$name] ?? null) ? $archives[$name] : [];
            if (($archive['sha256'] ?? null) === '' && $name === 'composer' && $evidence['mechanical'] !== 'PASS') {
                continue; // a failed composer archive is recorded as a failure; its diagnostics are the evidence
            }
            $file = $directory . '/' . ReleaseArtifactPolicy::text($archive['file'] ?? '');
            $listingFile = $directory . '/' . ReleaseArtifactPolicy::text($archive['listing'] ?? '');
            if (!is_file($file) || hash_file('sha256', $file) !== ($archive['sha256'] ?? null) || !is_file($listingFile)) {
                throw new ReleaseVerificationRefused('The retained ' . $name . ' archive or listing is absent or differs from the record.');
            }
            $tar = ReleaseCommandRunner::run([...$this->tarCommand, '-tf', $file]);
            $listing = $tar['status'] === 0 ? self::normalizeListing($tar['stdout'], $name) : null;
            if ($listing === null || @file_get_contents($listingFile) !== self::listingText($listing) || count($listing) !== ($archive['entryCount'] ?? null)) {
                throw new ReleaseVerificationRefused('The retained ' . $name . ' listing is not the listing, with the entry count, of the retained archive.');
            }
        }
    }

    /** @param list<string> $command */
    private function toolVersion(array $command): string
    {
        $result = ReleaseCommandRunner::run($command);

        return trim(strtok($result['stdout'] !== '' ? $result['stdout'] : $result['stderr'], "\n") ?: 'unknown');
    }

    /** @param list<string> $arguments */
    private function git(string $directory, array $arguments): string
    {
        return trim($this->runGit($directory, $arguments));
    }

    /**
     * @param list<string> $arguments
     * @return string the untrimmed standard output
     */
    private function runGit(string $directory, array $arguments): string
    {
        $result = ReleaseCommandRunner::run([...$this->gitCommand, ...$arguments], $directory, $this->gitEnvironment);
        $this->record('git ' . $arguments[0], $result['status']);
        if ($result['status'] !== 0) {
            throw new ReleaseVerificationRefused('git ' . implode(' ', $arguments) . ' failed: ' . trim($result['stderr']));
        }

        return $result['stdout'];
    }

    private function record(string $command, int $status): void
    {
        $this->commands[] = ['command' => $command, 'status' => $status];
    }

    private function fail(string $id, string $message): void
    {
        $this->failures[$id][] = $message;
    }
}
