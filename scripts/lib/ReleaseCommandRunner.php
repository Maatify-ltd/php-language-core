<?php

declare(strict_types=1);

/**
 * Runs an external command without a shell and returns its exit status and output. Output goes through temporary
 * files, so a large output can never block the child on a full pipe.
 */
final class ReleaseCommandRunner
{
    private function __construct() {}

    /**
     * @param list<string> $command
     * @param array<string, string>|null $environment null inherits the caller's environment
     * @return array{status: int, stdout: string, stderr: string}
     */
    public static function run(array $command, ?string $workingDirectory = null, ?array $environment = null): array
    {
        $temporary = self::assertExternalTemporaryRoot();
        $stdoutFile = tempnam($temporary, 'rcr-out');
        $stderrFile = tempnam($temporary, 'rcr-err');
        if ($stdoutFile === false || $stderrFile === false) {
            throw new RuntimeException('Cannot create temporary output files.');
        }

        try {
            $pipes = [];
            $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $stdoutFile, 'w'], 2 => ['file', $stderrFile, 'w']], $pipes, $workingDirectory, $environment);
            if (!is_resource($process)) {
                throw new RuntimeException('Cannot start ' . implode(' ', $command));
            }
            $status = proc_close($process);

            return [
                'status' => $status,
                'stdout' => (string) file_get_contents($stdoutFile),
                'stderr' => (string) file_get_contents($stderrFile),
            ];
        } finally {
            @unlink($stdoutFile);
            @unlink($stderrFile);
        }
    }

    /** Removes a directory tree that this process created (never follows a symlink out of it). */
    public static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $entries = scandir($path);
        foreach ($entries === false ? [] : $entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . '/' . $entry);
            }
        }
        @chmod($path, 0700);
        @rmdir($path);
    }

    /**
     * An evidence output directory: absolute, new or empty, not a symbolic link, and outside the governed repository even
     * through an aliased parent. Returns its real path.
     *
     * @throws InvalidArgumentException
     */
    public static function prepareOutputDirectory(string $directory, string $rootReal): string
    {
        if ($directory === '' || $directory[0] !== '/') {
            throw new InvalidArgumentException('The evidence directory must be an absolute path outside the repository.');
        }
        $parent = realpath(dirname($directory));
        if ($parent === false) {
            throw new InvalidArgumentException('The parent of the evidence directory does not exist.');
        }
        $resolved = $parent . '/' . basename($directory);
        if (is_link($resolved)) {
            throw new InvalidArgumentException('The evidence directory must not be a symbolic link: ' . $resolved);
        }
        if ($resolved === $rootReal || str_starts_with($resolved . '/', $rootReal . '/')) {
            throw new InvalidArgumentException('The evidence directory must be outside the repository: evidence is retained apart from the artifact.');
        }
        if (is_dir($resolved)) {
            $entries = scandir($resolved);
            if ($entries === false || count($entries) > 2) {
                throw new InvalidArgumentException('The evidence directory must be new or empty: ' . $resolved);
            }

            return (string) realpath($resolved);
        }
        if (file_exists($resolved) || !mkdir($resolved, 0700)) {
            throw new InvalidArgumentException('Cannot create the evidence directory: ' . $resolved);
        }

        return (string) realpath($resolved);
    }

    /**
     * The temporary root must be outside the repository that holds these tools, even when TMPDIR points into it:
     * verification never writes into the governed checkout.
     *
     * @return string the real path of the temporary root
     * @throws RuntimeException
     */
    public static function assertExternalTemporaryRoot(): string
    {
        $base = realpath(sys_get_temp_dir());
        $repository = realpath(__DIR__ . '/../..');
        if ($base === false || $repository === false) {
            throw new RuntimeException('No usable temporary directory.');
        }
        if ($base === $repository || str_starts_with($base . '/', $repository . '/')) {
            throw new RuntimeException('The temporary directory (' . $base . ') is inside the governed repository; set TMPDIR to a location outside it.');
        }

        return $base;
    }

    /** A fresh private temporary directory outside any repository. */
    public static function makeTemporaryDirectory(string $prefix): string
    {
        $base = self::assertExternalTemporaryRoot();
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            $path = $base . '/' . $prefix . bin2hex(random_bytes(6));
            if (@mkdir($path, 0700)) {
                return $path;
            }
        }

        throw new RuntimeException('Cannot create a temporary directory.');
    }
}
