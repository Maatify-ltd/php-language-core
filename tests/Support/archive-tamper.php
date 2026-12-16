<?php

declare(strict_types=1);

/**
 * Test-only wrapper around git or composer: `archive-tamper.php <tool> <spec> <tool arguments…>` runs the real tool and,
 * after a successful `archive`, alters the archive it produced as the spec says: `add:<path>`, `remove:<path>`,
 * `corrupt:<path>`. It lets a test make exactly one of the two archives differ from the committed tree.
 */

$argv = array_values(array_map(static fn(mixed $argument): string => is_string($argument) ? $argument : '', is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : []));
$tool = $argv[1] ?? '';
$spec = $argv[2] ?? '';
$arguments = array_slice($argv, 3);
$command = array_merge([$tool], $arguments);
$process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
$status = is_resource($process) ? proc_close($process) : 1;
if ($status !== 0 || ($arguments[0] ?? '') !== 'archive') {
    exit($status);
}

$archive = null;
$directory = null;
$name = null;
foreach ($arguments as $argument) {
    if (str_starts_with($argument, '--output=')) {
        $archive = substr($argument, 9);
    }
    if (str_starts_with($argument, '--dir=')) {
        $directory = substr($argument, 6);
    }
    if (str_starts_with($argument, '--file=')) {
        $name = substr($argument, 7);
    }
}
$archive ??= $directory . '/' . $name . '.tar';
[$action, $path] = explode(':', $spec, 2);
$phar = new PharData($archive);
match ($action) {
    'add' => $phar->addFromString($path, "tampered\n"),
    'remove' => $phar->delete($path),
    'corrupt' => $phar->addFromString($path, "corrupted bytes\n"),
    default => exit(2),
};
unset($phar);
exit(0);
