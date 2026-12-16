<?php

declare(strict_types=1);

require_once __DIR__ . '/ReleaseCommandRunner.php';

/** The approved distribution channel could not be read or used (metadata, download or installation). */
final class PublishedChannelFault extends RuntimeException {}

/**
 * The real boundaries of Published Artifact Verification (CI Workflow Standard §2.6): the authoritative repository
 * metadata of one package version, and an isolated Composer installation of it. {@see PublishedArtifactVerifier}
 * receives both as callables so a test can supply deterministic channel behaviour.
 */
final class PublishedArtifactChannel
{
    private function __construct() {}

    /**
     * The expanded Composer v2 metadata entries of a package, from `{repository}/p2/{package}.json`.
     *
     * @return list<array<string, mixed>>
     */
    public static function fetchMetadata(string $repositoryUrl, string $package): array
    {
        if (preg_match('#^(https://|file://)#', $repositoryUrl) !== 1) {
            throw new InvalidArgumentException('The repository URL must be https:// (or file:// for a test channel).');
        }
        $url = rtrim($repositoryUrl, '/') . '/p2/' . $package . '.json';
        $context = stream_context_create(['http' => ['timeout' => 30, 'header' => "User-Agent: release-artifact-verification\r\nAccept: application/json\r\n", 'ignore_errors' => true]]);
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

        // Composer's metadata minifier: each entry after the first states only what changed ("__unset" removes a key).
        $expanded = [];
        $current = null;
        foreach ($versions as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            if ($current === null) {
                $current = self::stringKeys($entry);
            } else {
                foreach (self::stringKeys($entry) as $key => $value) {
                    if ($value === '__unset') {
                        unset($current[$key]);
                    } else {
                        $current[$key] = $value;
                    }
                }
            }
            $expanded[] = $current;
        }

        return $expanded;
    }

    /**
     * Installs the exact version into a fresh external Composer root with an isolated home and cache and a scrubbed
     * environment, and returns the installed-package evidence. Nothing of the caller's Composer configuration or
     * environment reaches the installation.
     *
     * @return array{composerVersion: string, effectiveConfig: string, commands: list<array{command: string, status: int}>, installedPackage: array<string, mixed>, packagePath: string}
     */
    public static function installIsolated(string $workDirectory, string $repositoryUrl, string $package, string $version): array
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
                ['type' => 'composer', 'url' => $repositoryUrl],
                ['packagist.org' => false],
            ],
            'require' => [$package => $version],
            'config' => ['preferred-install' => 'dist', 'allow-plugins' => false, 'secure-http' => true],
        ];
        file_put_contents($project . '/composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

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
