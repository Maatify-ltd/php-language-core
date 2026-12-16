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
        $stdoutFile = tempnam(sys_get_temp_dir(), 'rcr-out');
        $stderrFile = tempnam(sys_get_temp_dir(), 'rcr-err');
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

    /** A fresh private temporary directory outside any repository. */
    public static function makeTemporaryDirectory(string $prefix): string
    {
        $base = realpath(sys_get_temp_dir());
        if ($base === false) {
            throw new RuntimeException('No usable temporary directory.');
        }
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            $path = $base . '/' . $prefix . bin2hex(random_bytes(6));
            if (@mkdir($path, 0700)) {
                return $path;
            }
        }

        throw new RuntimeException('Cannot create a temporary directory.');
    }
}
