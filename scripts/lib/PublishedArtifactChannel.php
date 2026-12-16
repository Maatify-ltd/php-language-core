<?php

declare(strict_types=1);

require_once __DIR__ . '/ReleaseCommandRunner.php';
require_once __DIR__ . '/ReleaseArtifactPolicy.php';

/** The approved distribution channel could not be read or used (metadata, download or installation). */
final class PublishedChannelFault extends RuntimeException {}

/**
 * The distribution channel that Published Artifact Verification accepts (CI Workflow Standard §2.6): the repository
 * that serves the package metadata, and the exact `dist` (type and URL) and `source` that metadata must expose for the
 * qualified commit. The production channel is {@see self::approved()}: public Packagist serving the GitHub archive of
 * the package's own repository. The command line has no way to choose another one; a test builds a `local` profile
 * (a `file://` repository) to exercise the real Composer without any network.
 */
final class PublishedChannelProfile
{
    /** The name of the production channel, reported in the verification result. */
    public const APPROVED = 'packagist-public-with-github-dist';

    /**
     * @param Closure(string): string $distUrl the `dist` URL the metadata must expose for a commit
     * @param (Closure(): string)|null $sourceUrl the `source` URL the metadata must expose, when it exposes one
     * @param (Closure(string, string): bool)|null $archiveOrigin whether a URL (and the commit) is an origin the direct read of the
     *        published archive may be served from, including each redirect hop; null accepts none beyond the dist URL itself
     * @param bool $local a test channel: a `file://` repository is accepted (never the approved channel)
     */
    public function __construct(
        public readonly string $name,
        public readonly string $repositoryUrl,
        public readonly string $distType,
        public readonly Closure $distUrl,
        public readonly ?Closure $sourceUrl,
        public readonly bool $local = false,
        public readonly ?Closure $archiveOrigin = null,
    ) {
        $pattern = $local ? '#^(https://|file://)#' : '#^https://#';
        if (preg_match($pattern, $repositoryUrl) !== 1) {
            throw new InvalidArgumentException('The channel repository must be an https:// URL.');
        }
    }

    /** Public Packagist, serving the GitHub zip archive of the package's own repository as `dist`. */
    public static function approved(ReleaseArtifactPolicy $policy): self
    {
        if (preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $policy->githubRepository) !== 1) {
            throw new InvalidArgumentException('The policy names no GitHub repository for the package.');
        }
        $repository = $policy->githubRepository;

        return new self(
            self::APPROVED,
            'https://repo.packagist.org',
            'zip',
            static fn(string $sha): string => 'https://api.github.com/repos/' . $repository . '/zipball/' . $sha,
            static fn(): string => 'https://github.com/' . $repository . '.git',
            false,
            // The GitHub zipball endpoint of the exact commit, and the codeload archive of that repository and exactly that commit it
            // legitimately redirects to; nothing else (no tag or branch) is an approved origin of the published archive.
            static function (string $url, string $sha) use ($repository): bool {
                $parts = parse_url($url);
                if (preg_match('/^[0-9a-f]{40}$/', $sha) !== 1 || !is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['port']) || isset($parts['query']) || isset($parts['fragment'])) {
                    return false;
                }
                $host = strtolower($parts['host'] ?? '');
                $path = $parts['path'] ?? '';
                if ($host === 'api.github.com') {
                    return strcasecmp($path, '/repos/' . $repository . '/zipball/' . $sha) === 0;
                }
                if ($host === 'codeload.github.com') {
                    // Only the archive of the exact qualified commit: no tag, branch or other ref names it immutably.
                    return preg_match('#^/' . preg_quote($repository, '#') . '/(legacy\\.zip|zip)/' . preg_quote($sha, '#') . '$#i', $path) === 1;
                }

                return false;
            },
        );
    }
}

/**
 * The real boundaries of Published Artifact Verification (CI Workflow Standard §2.6): the authoritative repository
 * metadata of one package, an isolated Composer installation of an exact version, and a direct read of the published
 * `dist` that does not pass through Composer. {@see PublishedArtifactVerifier} receives them as callables so a test can
 * supply deterministic channel behaviour.
 */
final class PublishedArtifactChannel
{
    public function __construct(private readonly PublishedChannelProfile $profile) {}

    /**
     * The metadata entries of a package, from `{repository}/p2/{package}.json`. Composer's minified form (declared by
     * `"minified": "composer/2.0"`) is expanded; a document that does not declare it is read as complete entries; a
     * different declaration is not understood and is refused.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchMetadata(string $package): array
    {
        $url = rtrim($this->profile->repositoryUrl, '/') . '/p2/' . $package . '.json';
        $context = stream_context_create(['http' => ['timeout' => 30, 'max_redirects' => 0, 'follow_location' => 0, 'header' => "User-Agent: release-artifact-verification\r\nAccept: application/json\r\n", 'ignore_errors' => true]]);
        $body = @file_get_contents($url, false, $context);
        if (!is_string($body) || $body === '') {
            throw new PublishedChannelFault('The repository metadata could not be read: ' . $url);
        }
        $status = 200;
        foreach (http_get_last_response_headers() ?? [] as $header) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $header, $match) === 1) {
                $status = (int) $match[1];
            }
        }
        if ($status !== 200) {
            throw new PublishedChannelFault('The repository answered HTTP ' . $status . ' for ' . $url);
        }
        $data = json_decode($body, true);
        $packages = is_array($data) ? ($data['packages'] ?? null) : null;
        $versions = is_array($packages) ? ($packages[$package] ?? null) : null;
        if (!is_array($versions)) {
            throw new PublishedChannelFault('The repository metadata has no entry for ' . $package . '.');
        }
        $minified = $data['minified'] ?? null;
        if ($minified !== null && $minified !== 'composer/2.0') {
            throw new PublishedChannelFault('The repository metadata declares an unsupported minification: ' . (is_string($minified) ? $minified : 'unreadable'));
        }

        $entries = [];
        $current = null;
        foreach ($versions as $entry) {
            if (!is_array($entry)) {
                throw new PublishedChannelFault('The repository metadata holds an entry that is not an object.');
            }
            $entry = self::stringKeys($entry);
            if ($minified === null) {
                $entries[] = $entry;
                continue;
            }
            // Composer's metadata minifier: each entry after the first states only what changed ("__unset" removes a key).
            if ($current === null) {
                $current = $entry;
            } else {
                foreach ($entry as $key => $value) {
                    if ($value === '__unset') {
                        unset($current[$key]);
                    } else {
                        $current[$key] = $value;
                    }
                }
            }
            $entries[] = $current;
        }

        return $entries;
    }

    /**
     * Installs the exact version into a fresh external Composer root with an isolated home and cache and a scrubbed
     * environment, and returns the installed-package evidence. Nothing of the caller's Composer configuration or
     * environment reaches the installation.
     *
     * @return array{composerVersion: string, effectiveConfig: string, commands: list<array{command: string, status: int}>, installedPackage: array<string, mixed>, packagePath: string}
     */
    public function installIsolated(string $workDirectory, string $package, string $version): array
    {
        $home = $workDirectory . '/home';
        $project = $workDirectory . '/project';
        foreach ([$home, $home . '/cache', $project] as $directory) {
            if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new PublishedChannelFault('Cannot create ' . $directory);
            }
        }
        $manifest = [
            'name' => 'example/published-artifact-verification',
            'type' => 'project',
            'repositories' => [
                ['type' => 'composer', 'url' => $this->profile->repositoryUrl],
                ['packagist.org' => false],
            ],
            'require' => [$package => $version],
            'config' => ['preferred-install' => 'dist', 'allow-plugins' => false, 'secure-http' => true],
        ];
        if (@file_put_contents($project . '/composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n") === false) {
            throw new PublishedChannelFault('Cannot write the installation manifest.');
        }

        $environment = ['PATH' => (string) getenv('PATH'), 'HOME' => $home, 'COMPOSER_HOME' => $home, 'COMPOSER_CACHE_DIR' => $home . '/cache', 'COMPOSER_NO_INTERACTION' => '1', 'TMPDIR' => $workDirectory];
        $commands = [];
        $run = static function (array $command) use ($project, $environment, &$commands): array {
            $result = ReleaseCommandRunner::run($command, $project, $environment);
            $commands[] = ['command' => implode(' ', $command), 'status' => $result['status']];

            return $result;
        };

        $versionOutput = $run(['composer', '--version', '--no-ansi']);
        $install = $run(['composer', 'update', '--no-dev', '--no-scripts', '--no-plugins', '--prefer-dist', '--no-progress', '--no-ansi']);
        if ($install['status'] !== 0) {
            throw new PublishedChannelFault('composer update failed: ' . trim($install['stderr'] . $install['stdout']));
        }
        $config = $run(['composer', 'config', '--list', '--no-ansi']);

        $installedFile = $project . '/vendor/composer/installed.json';
        $installed = is_file($installedFile) ? json_decode((string) file_get_contents($installedFile), true) : null;
        $packages = is_array($installed) ? ($installed['packages'] ?? null) : null;
        foreach (is_array($packages) ? $packages : [] as $entry) {
            if (is_array($entry) && ($entry['name'] ?? null) === $package) {
                $relative = is_string($entry['install-path'] ?? null) ? $entry['install-path'] : '';
                $path = realpath($project . '/vendor/composer/' . $relative);
                if ($path === false) {
                    throw new PublishedChannelFault('The installed package path does not exist.');
                }

                return [
                    'composerVersion' => trim($versionOutput['stdout']),
                    'effectiveConfig' => $config['stdout'],
                    'commands' => $commands,
                    'installedPackage' => self::stringKeys($entry),
                    'packagePath' => $path,
                ];
            }
        }

        throw new PublishedChannelFault('Composer installed no ' . $package . ' entry.');
    }

    /**
     * Reads the published `dist` directly (not through Composer, its cache or a mirror) and returns the identity of the
     * response and the sha256 of every file it holds, with a single archive root directory removed (GitHub archives carry
     * one). Only a positively established read is returned: every redirect hop is an origin the approved channel allows
     * for this repository and commit, the final status is exactly 200, and the archive and every file were fingerprinted.
     * Anything else is a fault, so it can never be taken as proof about the immutable content.
     *
     * @param array<array-key, mixed> $dist the `dist` object of the metadata entry
     * @return array{files: array<string, string>, response: array<string, mixed>}
     * @throws PublishedChannelFault
     */
    public function fetchPublishedContent(array $dist, string $workDirectory): array
    {
        $url = is_string($dist['url'] ?? null) ? $dist['url'] : '';
        $type = is_string($dist['type'] ?? null) ? $dist['type'] : '';
        $sha = is_string($dist['reference'] ?? null) ? $dist['reference'] : '';
        if (preg_match($this->profile->local ? '#^(https://|file://|http://127\.0\.0\.1:)#' : '#^https://#', $url) !== 1) {
            throw new PublishedChannelFault('The published dist URL is not readable by the approved channel: ' . $url);
        }
        $hops = [];
        if (str_starts_with($url, 'file://')) {
            $bytes = @file_get_contents($url);
            $hops[] = ['url' => $url, 'status' => 200];
        } else {
            [$bytes, $hops] = $this->download($url, $sha);
        }
        if (!is_string($bytes) || $bytes === '') {
            throw new PublishedChannelFault('The published dist could not be downloaded: ' . $url);
        }
        $archiveHash = hash('sha256', $bytes);

        $archive = $workDirectory . '/published-dist.' . ($type === 'zip' ? 'zip' : 'tar');
        $extracted = $workDirectory . '/published-content';
        if (@file_put_contents($archive, $bytes) !== strlen($bytes) || (!mkdir($extracted, 0700, true) && !is_dir($extracted))) {
            throw new PublishedChannelFault('Cannot stage the published dist.');
        }
        if ($type === 'zip') {
            $this->extractZip($archive, $extracted);
        } elseif ($type === 'tar') {
            $result = ReleaseCommandRunner::run(['tar', '-xf', $archive, '-C', $extracted]);
            if ($result['status'] !== 0) {
                throw new PublishedChannelFault('The published dist cannot be extracted: ' . trim($result['stderr']));
            }
        } else {
            throw new PublishedChannelFault('The published dist type is not supported: ' . $type);
        }
        $files = self::hashTree($extracted);

        return [
            'files' => $files,
            'response' => [
                'requestedUrl' => $url,
                'finalUrl' => $hops[count($hops) - 1]['url'],
                'finalStatus' => $hops[count($hops) - 1]['status'],
                'hops' => $hops,
                'archiveType' => $type,
                'archiveBytes' => strlen($bytes),
                'archiveSha256' => $archiveHash,
                'fileCount' => count($files),
            ],
        ];
    }

    /**
     * Follows the redirects by hand so that each hop is checked: an approved origin for this repository and commit, at most
     * three hops, and a final answer that is exactly HTTP 200.
     *
     * @return array{0: string, 1: list<array{url: string, status: int}>}
     * @throws PublishedChannelFault
     */
    private function download(string $url, string $sha): array
    {
        $origin = $this->profile->archiveOrigin;
        $hops = [];
        for ($hop = 0; $hop < 4; ++$hop) {
            if ($origin === null || !$origin($url, $sha)) {
                throw new PublishedChannelFault('The published dist is not served from an origin approved for this repository and commit: ' . $url);
            }
            $context = stream_context_create(['http' => ['timeout' => 120, 'follow_location' => 0, 'max_redirects' => 0, 'header' => "User-Agent: release-artifact-verification\r\n", 'ignore_errors' => true]]);
            $bytes = @file_get_contents($url, false, $context);
            $status = null;
            $location = null;
            foreach (http_get_last_response_headers() ?? [] as $header) {
                if (preg_match('#^HTTP/\S+ (\d{3})#', $header, $match) === 1) {
                    $status = (int) $match[1];
                    $location = null;
                } elseif (stripos($header, 'Location:') === 0) {
                    $location = trim(substr($header, 9));
                }
            }
            if ($status === null) {
                throw new PublishedChannelFault('The published dist answered with no HTTP status: ' . $url);
            }
            $hops[] = ['url' => $url, 'status' => $status];
            if ($status === 200) {
                if (!is_string($bytes) || $bytes === '') {
                    throw new PublishedChannelFault('The published dist answered HTTP 200 with no content: ' . $url);
                }

                return [$bytes, $hops];
            }
            if (in_array($status, [301, 302, 303, 307, 308], true) && $location !== null && $location !== '') {
                $parts = parse_url($url);
                $url = $location[0] === '/' && is_array($parts) && isset($parts['scheme'], $parts['host'])
                    ? $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . $location
                    : $location;
                continue;
            }
            throw new PublishedChannelFault('The published dist did not answer exactly HTTP 200 (answered ' . $status . '): ' . $url);
        }

        throw new PublishedChannelFault('The published dist redirected more than three times.');
    }

    private function extractZip(string $archive, string $destination): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw new PublishedChannelFault('The zip extension is not available to read the published dist.');
        }
        $zip = new ZipArchive();
        if ($zip->open($archive) !== true) {
            throw new PublishedChannelFault('The published dist is not a readable zip archive.');
        }
        try {
            for ($index = 0; $index < $zip->numFiles; ++$index) {
                $name = (string) $zip->getNameIndex($index);
                if ($name === '' || $name[0] === '/' || in_array('..', explode('/', $name), true)) {
                    throw new PublishedChannelFault('The published dist holds an unsafe entry: ' . $name);
                }
            }
            if (!$zip->extractTo($destination)) {
                throw new PublishedChannelFault('The published dist cannot be extracted.');
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * @return array<string, string> path => sha256 of every file; an unreadable or unfingerprinted entry is a fault
     * @throws PublishedChannelFault
     */
    private static function hashTree(string $directory): array
    {
        $base = realpath($directory);
        if ($base === false) {
            throw new PublishedChannelFault('The extracted published content is not readable.');
        }
        $top = array_values(array_diff(scandir($base) ?: [], ['.', '..']));
        if (count($top) === 1 && is_dir($base . '/' . $top[0]) && !is_link($base . '/' . $top[0])) {
            $base .= '/' . $top[0];
        }
        $files = [];
        try {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $info) {
                if (!$info instanceof SplFileInfo) {
                    continue;
                }
                if ($info->isLink()) {
                    $files[substr($info->getPathname(), strlen($base) + 1)] = 'symlink';
                } elseif ($info->isFile()) {
                    $hash = @hash_file('sha256', $info->getPathname());
                    if ($hash === false) {
                        throw new PublishedChannelFault('A file of the published content could not be fingerprinted: ' . $info->getPathname());
                    }
                    $files[substr($info->getPathname(), strlen($base) + 1)] = $hash;
                }
            }
        } catch (UnexpectedValueException $exception) {
            throw new PublishedChannelFault('The published content tree is incomplete or unreadable: ' . $exception->getMessage());
        }
        if ($files === []) {
            throw new PublishedChannelFault('The published dist holds no file.');
        }
        ksort($files);

        return $files;
    }

    /**
     * @param array<array-key, mixed> $array
     * @return array<string, mixed>
     */
    private static function stringKeys(array $array): array
    {
        $result = [];
        foreach ($array as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }
}
