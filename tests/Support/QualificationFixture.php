<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Support;

use ReleaseArtifactPolicy;
use ReleaseCommandRunner;
use RuntimeException;

require_once dirname(__DIR__, 2) . '/scripts/lib/ReleaseArtifactPolicy.php';
require_once dirname(__DIR__, 2) . '/scripts/lib/ReleaseCommandRunner.php';

/**
 * The one test-owned source of qualification state for the release verification tests (Testing Standard §4.5): a
 * neutral library `example/example-package` targeting `1.2.3`, committed into a throw-away Git repository. Nothing
 * here reads the live documents, the network or a local release tag.
 */
final class QualificationFixture
{
    public const PACKAGE = 'example/example-package';
    public const TARGET = '1.2.3';
    public const RC_TARGET = '1.2.3-rc.1';

    private function __construct() {}

    public static function policy(): ReleaseArtifactPolicy
    {
        return new ReleaseArtifactPolicy(
            self::PACKAGE,
            ['composer.json', 'LICENSE', 'README.md', 'CHANGELOG.md', 'SECURITY.md', 'llms.txt', 'src/Example.php'],
            ['src/'],
            ['DEPRECATIONS.md'],
            ['.dev/', 'DEV.md'],
            'example/example-package',
        );
    }

    /** @return array<string, string> */
    public static function files(string $target = self::TARGET): array
    {
        $files = [
            'composer.json' => json_encode(['name' => self::PACKAGE, 'description' => 'Example.', 'type' => 'library', 'license' => 'proprietary', 'require' => ['php' => '^8.4'], 'autoload' => ['psr-4' => ['Example\\' => 'src/']]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
            'LICENSE' => "Example license text.\n",
            'README.md' => "# Example Package v1.2.3\n\nAfter publication, install with `composer require example/example-package:1.2.3`.\n\nSee the [changelog](CHANGELOG.md), the [security policy](SECURITY.md#reporting) and the [sources](src/).\n",
            'CHANGELOG.md' => "# Changelog\n\n## [Unreleased]\n\n## [1.2.3]\n\n- Example release change.\n",
            'SECURITY.md' => "# Security Policy\n\n## Supported versions\n\nNo release line is supported yet.\n\n## Release artifact lifecycle\n\nStatus: 1.2.3 is a release target. Stable support starts after publication.\n\n## Reporting\n\nReport privately.\n",
            'llms.txt' => "# Example Package\n\n> Example artifact for 1.2.3, not published yet.\n\n- [README](README.md)\n",
            'src/Example.php' => "<?php\n\nnamespace Example;\n\nfinal class Example {}\n",
        ];

        return array_map(static fn(string $content): string => str_replace(self::TARGET, $target, $content), $files);
    }

    /**
     * Commits the fixture files, with the given changes (a null content removes a file), into a new repository.
     *
     * @param array<string, string|null> $changes
     * @return array{root: string, sha: string}
     */
    public static function repository(array $changes = [], string $target = self::TARGET): array
    {
        $root = ReleaseCommandRunner::makeTemporaryDirectory('maatify-fixture-');
        $files = array_merge(self::files($target), $changes);
        foreach ($files as $path => $content) {
            if ($content === null) {
                continue;
            }
            if (!is_dir(dirname($root . '/' . $path))) {
                mkdir(dirname($root . '/' . $path), 0777, true);
            }
            file_put_contents($root . '/' . $path, $content);
        }
        self::git($root, ['init', '--quiet', '--initial-branch=main']);
        self::git($root, ['add', '--all']);
        self::git($root, ['-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid', '-c', 'commit.gpgsign=false', 'commit', '--quiet', '--message=Fixture']);

        return ['root' => $root, 'sha' => self::git($root, ['rev-parse', 'HEAD'])];
    }

    /**
     * A JSON-shaped value as a string-keyed map (empty when it is not an array).
     *
     * @return array<string, mixed>
     */
    public static function map(mixed $value): array
    {
        $map = [];
        foreach (is_array($value) ? $value : [] as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }

    /** @param list<string> $arguments */
    public static function git(string $root, array $arguments): string
    {
        $result = ReleaseCommandRunner::run(['git', ...$arguments], $root, ['PATH' => (string) getenv('PATH'), 'HOME' => $root, 'GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_SYSTEM' => '/dev/null']);
        if ($result['status'] !== 0) {
            throw new RuntimeException('git ' . implode(' ', $arguments) . ': ' . $result['stderr']);
        }

        return trim($result['stdout']);
    }
}
