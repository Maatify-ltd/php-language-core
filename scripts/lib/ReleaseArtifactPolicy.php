<?php

declare(strict_types=1);

/**
 * What a release artifact of one package must and must not contain (Composer Package Standard §26, Library
 * Presentation Standard §6), shared by Release Artifact Verification and Published Artifact Verification.
 *
 * The policy is data: the package-specific instance is {@see self::forThisPackage()}; a test supplies its own.
 */
final class ReleaseArtifactPolicy
{
    public const README = 'README.md';
    public const CHANGELOG = 'CHANGELOG.md';
    public const SECURITY = 'SECURITY.md';
    public const LLMS = 'llms.txt';
    public const MANIFEST = 'composer.json';

    /** The SECURITY.md headings that keep the artifact lifecycle apart from the published support lines (§8.1.2, §14). */
    public const SECURITY_SUPPORT_HEADING = '## Supported versions';
    public const SECURITY_LIFECYCLE_HEADING = '## Release artifact lifecycle';

    /** @var list<string> path patterns that must never be part of a distributed artifact */
    public const PROHIBITED_PATTERNS = [
        '#(^|/)vendor(/|$)#',
        '#(^|/)composer\.lock$#',
        '#(^|/)\.env(\..*)?$#',
        '#\.(pem|key|p12|pfx)$#i',
        '#(^|/)id_(rsa|dsa|ecdsa|ed25519)(\.pub)?$#',
        '#(^|/)(credentials|secrets?)\.(json|ya?ml|env|txt)$#i',
        '#(^|/)\.(idea|vscode)(/|$)#',
        '#(^|/)\.DS_Store$#',
        '#(^|/)\.php-cs-fixer\.cache$#',
        '#(^|/)\.phpunit\.(result\.)?cache(/|$)#',
        '#(^|/)\.claude/settings\.local\.json$#',
        '#(\.(swp|swo)|~)$#',
        '#(^|/)\.git(/|$)#',
    ];

    /**
     * @param list<string> $requiredFiles every release-facing and consumer file the artifact must carry
     * @param list<string> $requiredTrees directory prefixes (ending in `/`) in which every tracked file must be carried
     * @param list<string> $conditionalFiles files that must be carried when the tree has them
     * @param list<string> $developmentOnly repository-development paths (directory prefixes ending in `/`, or files) that must not be distributed
     * @param string $githubRepository the GitHub repository (`owner/name`) that hosts the package: the only source of its Packagist `dist`
     */
    public function __construct(
        public readonly string $package,
        public readonly array $requiredFiles,
        public readonly array $requiredTrees,
        public readonly array $conditionalFiles,
        public readonly array $developmentOnly,
        public readonly string $githubRepository = '',
    ) {}

    public static function forThisPackage(): self
    {
        return new self(
            'maatify/php-language-core',
            [
                'composer.json',
                'LICENSE',
                'README.md',
                'CHANGELOG.md',
                'SECURITY.md',
                'LANGUAGE_CORE_PACKAGE_REFERENCE.md',
                'llms.txt',
                'docs/guides/USAGE_GUIDE.md',
                'schema/schema.language_core.sql',
                'DATABASE.md',
                'ARCHITECTURE.md',
                'examples/01-create-and-read.php',
                'examples/02-manage-languages.php',
                'examples/03-search-and-context.php',
                'examples/04-handle-failures.php',
                'examples/05-caller-owned-transaction.php',
            ],
            ['src/', 'examples/', 'schema/', 'docs/guides/'],
            ['DEPRECATIONS.md'],
            ['.agents/', '.claude/', 'docs/php-engineering-standards/', 'AGENTS.md'],
            'Maatify-ltd/php-language-core',
        );
    }

    /**
     * Composer's normalized form of a version (VersionParser::normalize for numeric versions), so that `1.0.0-rc.1`,
     * `v1.0.0-rc.1` and `1.0.0-RC1` are one version and `1.0.0-rc.10` is another. Null when it is not such a version.
     */
    public static function normalizeVersion(string $version): ?string
    {
        $version = trim($version);
        if (preg_match('{^v?(\d{1,5})(\.\d++)?(\.\d++)?(\.\d++)?[._-]?(?:(stable|beta|b|RC|alpha|a|patch|pl|p)((?:[.-]?\d+)*+)?)?([.-]?dev)?(\+.*)?$}i', $version, $match) !== 1) {
            return null;
        }
        $normalized = $match[1] . (($match[2] ?? '') !== '' ? $match[2] : '.0') . (($match[3] ?? '') !== '' ? $match[3] : '.0') . (($match[4] ?? '') !== '' ? $match[4] : '.0');
        $stability = strtolower($match[5] ?? '');
        if ($stability !== '' && $stability !== 'stable') {
            $expanded = match ($stability) {
                'alpha', 'a' => 'alpha',
                'beta', 'b' => 'beta',
                'rc' => 'RC',
                default => 'patch',
            };
            $normalized .= '-' . $expanded . ltrim($match[6] ?? '', '.-');
        }

        return ($match[7] ?? '') !== '' ? $normalized . '-dev' : $normalized;
    }

    public function isDevelopmentOnly(string $path): bool
    {
        foreach ($this->developmentOnly as $entry) {
            if ($path === rtrim($entry, '/') || (str_ends_with($entry, '/') && str_starts_with($path . '/', $entry))) {
                return true;
            }
        }

        return false;
    }

    public static function isProhibited(string $path): bool
    {
        foreach (self::PROHIBITED_PATTERNS as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return true;
            }
        }

        return false;
    }

    /** A printable form of a report value (reports are JSON-shaped, so their values are untyped). */
    public static function text(mixed $value): string
    {
        if (is_scalar($value) || $value === null) {
            return (string) $value;
        }

        $json = json_encode($value, JSON_UNESCAPED_SLASHES);

        return $json === false ? '' : $json;
    }

    /** The Git blob id of the bytes, as `git hash-object` computes it (no filters). */
    public static function blobId(string $bytes): string
    {
        return sha1('blob ' . strlen($bytes) . "\0" . $bytes);
    }

    /** `^\d+\.\d+\.\d+(-prerelease)?(+build)?$` per SemVer 2.0.0. */
    public static function isSemVer(string $version): bool
    {
        return preg_match('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(-((0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*)(\.(0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*))*))?(\+[0-9a-zA-Z-]+(\.[0-9a-zA-Z-]+)*)?$/', $version) === 1;
    }

    /** Collapses `.` and `..` segments of a relative path; null when it climbs out of the root. */
    public static function normalizePath(string $path): ?string
    {
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments === []) {
                    return null;
                }
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }

        return implode('/', $segments);
    }

    /** The text with every fenced code block blanked, so headings and links inside examples are never read as structure. */
    public static function withoutFencedCode(string $text): string
    {
        $lines = explode("\n", $text);
        $fence = null;
        foreach ($lines as $index => $line) {
            if (preg_match('/^\s{0,3}(`{3,}|~{3,})/', $line, $match) === 1) {
                $marker = $match[1][0];
                if ($fence === null) {
                    $fence = $marker;
                } elseif ($fence === $marker) {
                    $fence = null;
                }
                $lines[$index] = '';
                continue;
            }
            if ($fence !== null) {
                $lines[$index] = '';
            }
        }

        return implode("\n", $lines);
    }
}
