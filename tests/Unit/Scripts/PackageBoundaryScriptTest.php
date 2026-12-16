<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Scripts;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `scripts/verify-package-boundary.php` from the repository root accepts canonical responsibility directories and
 * rejects the DI, HTTP message, container and Slim references and unknown top-level directories in src, plus explicit
 * Host symbols in src, tests and examples. Comments and fixture strings are not dependencies. Each case runs a copy of
 * the script over a throwaway package tree.
 */
final class PackageBoundaryScriptTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/lc-boundary-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/scripts', 0777, true);
        mkdir($this->root . '/src/Repository', 0777, true);
        copy(dirname(__DIR__, 3) . '/scripts/verify-package-boundary.php', $this->root . '/scripts/verify-package-boundary.php');
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function test_a_clean_tree_passes(): void
    {
        $this->write('src/Repository/Thing.php', "<?php\nnamespace X;\nuse Maatify\\Exceptions\\Foo;\nuse PDO;\n");

        self::assertSame(0, $this->runScript());
    }

    public function test_the_contract_directory_is_allowed(): void
    {
        $this->write('src/Contract/Thing.php', "<?php\nnamespace X;\n");

        self::assertSame(0, $this->runScript());
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function violations(): array
    {
        return [
            'di import' => ['src/Repository/A.php', "<?php\nuse DI\\Container;\n"],
            'psr http import' => ['src/Repository/A.php', "<?php\nuse Psr\\Http\\Message\\ResponseInterface;\n"],
            'psr container import' => ['src/Repository/A.php', "<?php\nuse Psr\\Container\\ContainerInterface;\n"],
            'framework group import' => ['src/Repository/A.php', "<?php\nuse Psr\\{Http\\Message\\ResponseInterface};\n"],
            'slim import' => ['src/Repository/A.php', "<?php\nuse Slim\\App;\n"],
            'fully qualified di' => ['src/Repository/A.php', "<?php\n\$c = new \\DI\\Container();\n"],
            'fully qualified psr http' => ['src/Repository/A.php', "<?php\nfunction f(\\Psr\\Http\\Message\\ServerRequestInterface \$r) {}\n"],
            'unknown top-level directory' => ['src/Http/A.php', "<?php\nnamespace X;\n"],
            'infrastructure directory' => ['src/Infrastructure/A.php', "<?php\nnamespace X;\n"],
        ];
    }

    #[DataProvider('violations')]
    public function test_a_violation_fails(string $path, string $code): void
    {
        $this->write($path, $code);

        self::assertSame(1, $this->runScript());
    }

    /** @return iterable<string, array{string, string}> */
    public static function hostReferences(): iterable
    {
        foreach (['src/Repository', 'tests/Unit', 'examples'] as $directory) {
            foreach (['ExampleHost', 'Maatify\\ExampleKernel', 'Maatify\\ExampleBootstrap', 'Maatify\\ExampleAdapter', 'Tests'] as $namespace) {
                $forms = [
                    'import' => 'use ' . $namespace . '\\Domain\\Foo;',
                    'fully qualified' => '$x = new \\' . $namespace . '\\Domain\\Foo();',
                    'qualified' => '$x = ' . $namespace . '\\Domain\\Foo::class;',
                    'group' => 'use ' . $namespace . '\\{Domain\\Foo, Other as Bar};',
                    'mixed case' => 'use ' . strtolower($namespace) . '\\Domain\\Foo;',
                    'leading group' => 'use \\' . $namespace . '\\{Domain\\Foo};',
                ];
                if (str_starts_with($namespace, 'Maatify\\')) {
                    $forms['parent group'] = 'use Maatify\\{Exceptions\\Foo, ' . substr($namespace, 8) . '\\Domain\\Foo as HostFoo};';
                }
                foreach ($forms as $form => $code) {
                    yield $directory . '/' . $namespace . '/' . $form => [$directory . '/Probe.php', "<?php\n" . $code . "\n"];
                }
            }
        }
    }

    #[DataProvider('hostReferences')]
    public function test_explicit_host_symbols_fail_in_every_guarded_directory(string $path, string $code): void
    {
        $this->write($path, $code);

        self::assertSame(1, $this->runScript());
    }

    public function test_package_dependencies_comments_and_negative_fixture_strings_pass(): void
    {
        $code = <<<'PHP'
            <?php
            namespace Maatify\LanguageCore\Tests\Unit;
            use Maatify\LanguageCore\{Repository\LanguageRepositoryInterface, Tests\Unit\Foo};
            use Maatify\{Exceptions\Contracts\ErrorCodeInterface, PhpPersistence\Pagination\Criteria\PageRequest};
            use PHPUnit\Framework\TestCase;
            use PDO;
            use Maatify\Exceptions\Foo as Tests;
            use ExampleHostExtra\Foo as ExtraFoo;
            use Maatify\ExampleKernelExtra\Foo as Other;
            // use ExampleHost\Infrastructure\Foo;
            /** @see \Maatify\ExampleAdapter\Bootstrap\Foo */
            $closure = function () use ($value) { return Tests(); };
            $fixture = '<?php use ExampleHost\Infrastructure\Foo;';
            $fixture2 = "use Maatify\\ExampleKernel\\Domain\\Foo;";
            $fixture3 = <<<'FIXTURE'
            use Tests\HostFixture;
            FIXTURE;
            PHP;
        foreach (['src/Repository', 'tests/Unit', 'examples'] as $directory) {
            $this->write($directory . '/Allowed.php', $code);
        }

        self::assertSame(0, $this->runScript());
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function namespaceAliases(): iterable
    {
        $cases = [
            'parent alias Host' => ['use Maatify as M; echo M\ExampleKernel\Domain\Foo::class;', 1],
            'parent alias case' => ['use Maatify as M; echo m\ExampleBootstrap\Foo::class;', 1],
            'implicit parent alias' => ['use Maatify; echo Maatify\ExampleAdapter\Foo::class;', 1],
            'parent group alias' => ['use Maatify\{ExampleKernel as Kernel}; echo Kernel\Domain\Foo::class;', 1],
            'group alias Host' => ['use Maatify\{ExampleAdapter as Adapter}; echo adapter\Bootstrap\Foo::class;', 1],
            'implicit group alias' => ['use Maatify\{ExampleBootstrap}; echo ExampleBootstrap\Foo::class;', 1],
            'legitimate alias named ExampleHost' => ['use Maatify\LanguageCore as ExampleHost; echo ExampleHost\DTO\LanguageDTO::class;', 0],
            'legitimate alias named Tests' => ['use Maatify\LanguageCore as Tests; echo tests\DTO\LanguageDTO::class;', 0],
            'legitimate group alias' => ['use Maatify\{LanguageCore as ExampleHost}; echo eXaMpLeHoSt\DTO\LanguageDTO::class;', 0],
            'legitimate parent alias' => ['use Maatify as M; echo M\LanguageCore\DTO\LanguageDTO::class;', 0],
            'FQ bypasses alias' => ['use Maatify\LanguageCore as ExampleHost; echo \ExampleHost\Infrastructure\Foo::class;', 1],
            'closure retains imports' => ['use Maatify as M; $f = function () use ($x) { return M\ExampleKernel\Foo::class; };', 1],
            'trait use retains imports' => ['use Maatify as M; class C { use LocalTrait; public function f() { return M\ExampleKernel\Foo::class; } }', 1],
        ];
        foreach (['src/Repository', 'tests/Unit', 'examples'] as $directory) {
            foreach ($cases as $label => [$code, $status]) {
                yield $directory . '/' . $label => [$directory . '/Probe.php', "<?php\nnamespace Maatify\\LanguageCore\\Probe;\n" . $code, $status];
            }
        }
        yield 'framework parent alias' => ['src/Repository/Probe.php', '<?php use Psr as P; echo P\Http\Message\ResponseInterface::class;', 1];
        yield 'framework group parent alias' => ['src/Repository/Probe.php', '<?php use Psr\{Http as H}; echo h\Message\ResponseInterface::class;', 1];
        yield 'legitimate alias named Slim' => ['src/Repository/Probe.php', '<?php use Maatify\LanguageCore as Slim; echo Slim\DTO\LanguageDTO::class;', 0];
        yield 'semicolon scopes independent' => ['src/Repository/Probe.php', '<?php namespace A; use Maatify as M; namespace B; echo M\ExampleKernel\Foo::class;', 0];
        yield 'braced scopes independent' => ['src/Repository/Probe.php', '<?php namespace A { use Maatify as M; } namespace B { echo M\ExampleKernel\Foo::class; }', 0];
        yield 'braced scopes restore global' => ['src/Repository/Probe.php', '<?php namespace A { use Maatify\LanguageCore as ExampleHost; } namespace { echo ExampleHost\Foo::class; }', 1];
        yield 'alias replaced in next namespace' => ['src/Repository/Probe.php', '<?php namespace A; use Maatify as M; namespace B; use Maatify\LanguageCore as M; echo M\ExampleKernel\Foo::class;', 0];
        yield 'relative namespace bypasses alias' => ['src/Repository/Probe.php', '<?php namespace Maatify\LanguageCore; use Maatify as M; echo namespace\M\ExampleKernel\Foo::class;', 0];
        yield 'function imports do not replace namespace aliases' => ['src/Repository/Probe.php', '<?php use Maatify as M; use function Allowed\factory as M; echo M\ExampleKernel\Foo::class;', 1];
        yield 'multiple function imports keep their own table' => ['src/Repository/Probe.php', '<?php use Maatify as M; use function Allowed\foo, Allowed\bar as M; echo M\ExampleKernel\Foo::class;', 1];
        yield 'multiple constant imports keep their own table' => ['src/Repository/Probe.php', '<?php use Maatify as M; use const Allowed\FOO, Allowed\BAR as M; echo M\ExampleKernel\Foo::class;', 1];
        yield 'constant imports do not replace namespace aliases' => ['src/Repository/Probe.php', '<?php use Maatify as M; use const Allowed\VALUE as M; echo M\ExampleKernel\Foo::class;', 1];
    }

    #[DataProvider('namespaceAliases')]
    public function test_namespace_aliases_are_resolved_in_their_own_scope(string $path, string $code, int $expected): void
    {
        $this->write($path, $code);

        self::assertSame($expected, $this->runScript());
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function structuralTokens(): iterable
    {
        $closing = '$x = "x"; $s = "{$x}}";';
        $opening = '$x = "x"; $s = "{$x}{";';
        $import = 'use Maatify as M;';
        $reference = 'echo M\ExampleKernel\Foo::class;';
        $package = '<?php namespace Maatify\LanguageCore; ';
        $src = 'src/Repository/Probe.php';

        // The nine independent review controls, including both original R1 controls.
        yield 'R1 parent alias' => [$src, $package . $import . $reference, 1];
        yield 'R1 legitimate ExampleHost alias' => [$src, $package . 'use Maatify\LanguageCore as ExampleHost; echo ExampleHost\DTO\LanguageDTO::class;', 0];
        yield 'closing interpolation before import' => [$src, $package . $closing . $import . $reference, 1];
        yield 'closing interpolation after import' => [$src, $package . $import . $closing . $reference, 1];
        yield 'opening interpolation before import' => [$src, $package . $opening . $import . $reference, 1];
        yield 'Host namespace with class' => [$src, '<?php namespace Maatify\ExampleKernel; class Probe {}', 1];
        yield 'Host namespace with unqualified symbol' => [$src, '<?php namespace Maatify\ExampleKernel; echo Foo::class;', 1];
        yield 'inline HTML closing brace after import' => [$src, $package . $import . '?>}<?php ' . $reference, 1];
        yield 'legitimate ExampleHost alias survives interpolation' => [$src, $package . 'use Maatify\LanguageCore as ExampleHost;' . $closing . 'echo ExampleHost\DTO\LanguageDTO::class;', 0];

        foreach (['closing' => $closing, 'opening' => $opening, 'HTML closing' => '?>}<?php ', 'HTML opening' => '?>{<?php '] as $label => $literal) {
            foreach (['before' => $literal . $import, 'after' => $import . $literal] as $position => $body) {
                foreach (['src/Repository', 'tests/Unit', 'examples'] as $directory) {
                    yield $directory . '/braced/' . $label . '/' . $position => [$directory . '/Probe.php', '<?php namespace Maatify\LanguageCore {' . $body . $reference . '}', 1];
                }
            }
        }

        foreach (['ExampleHost', 'Maatify\ExampleKernel', 'Maatify\ExampleBootstrap', 'Maatify\ExampleAdapter', 'Tests', 'DI', 'Psr\Http', 'Psr\Container', 'Slim', 'Maatify\LanguageCore\Tests'] as $namespace) {
            foreach (['src/Repository', 'tests/Unit', 'examples'] as $directory) {
                $host = in_array($namespace, ['ExampleHost', 'Maatify\ExampleKernel', 'Maatify\ExampleBootstrap', 'Maatify\ExampleAdapter', 'Tests'], true);
                $framework = in_array($namespace, ['DI', 'Psr\Http', 'Psr\Container', 'Slim'], true);
                $expected = $host || ($framework && $directory === 'src/Repository') ? 1 : 0;
                foreach (['semicolon' => '; class Probe {}', 'braced' => ' { class Probe {} }'] as $form => $declaration) {
                    yield $directory . '/declaration/' . $namespace . '/' . $form => [$directory . '/Probe.php', '<?php namespace ' . $namespace . $declaration, $expected];
                }
            }
        }

        yield 'comments strings and HTML are not symbols' => [$src, <<<'PHP'
            <?php
            namespace Maatify\LanguageCore;
            use Maatify\LanguageCore as ExampleHost;
            // namespace Maatify\ExampleKernel { use Maatify as M; }
            $fixture = 'namespace ExampleHost; use Maatify\ExampleKernel\Foo; }';
            ?>{ namespace Tests; \ExampleHost\Foo }<?php
            echo ExampleHost\DTO\LanguageDTO::class;
            PHP, 0];
    }

    #[DataProvider('structuralTokens')]
    public function test_only_structural_tokens_change_scope_and_namespace_declarations_are_checked(string $path, string $code, int $expected): void
    {
        $this->write($path, $code);

        self::assertSame($expected, $this->runScript());
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function contextualTokens(): iterable
    {
        $src = 'src/Repository/Probe.php';
        $package = '<?php namespace Maatify\LanguageCore; ';
        $import = 'use Maatify as M;';
        $reference = 'echo M\ExampleKernel\Foo::class;';
        $method = 'class C { public static function namespace() {} }';
        $closing = '$x = "x"; $s = "{$x}}";';
        yield 'R2 interpolation' => [$src, $package . $closing . $import . $reference, 1];
        yield 'R2 legitimate alias' => [$src, $package . 'use Maatify\LanguageCore as ExampleHost;' . $closing . 'echo ExampleHost\DTO\LanguageDTO::class;', 0];
        yield 'R2 Host declaration' => [$src, '<?php namespace Maatify\ExampleKernel; class Probe {}', 1];
        yield 'close tag import' => [$src, $package . 'use Maatify as M ?><?php ' . $reference, 1];
        yield 'close tag namespace' => [$src, '<?php namespace Maatify\ExampleKernel ?><?php echo Foo::class;', 1];
        yield 'method declaration' => [$src, $package . $import . $method . $reference, 1];
        yield 'method access' => [$src, $package . $import . $method . 'C::namespace();' . $reference, 1];
        yield 'constant access in same expression' => [$src, $package . $import . 'class C { const use = 1; } echo C::use, M\ExampleKernel\Foo::class;', 1];
        yield 'legitimate alias with method' => [$src, $package . 'use Maatify\LanguageCore as ExampleHost;' . $method . 'echo ExampleHost\DTO\LanguageDTO::class;', 0];
        yield 'legitimate alias with close tag' => [$src, $package . 'use Maatify\LanguageCore as ExampleHost ?><?php echo ExampleHost\DTO\LanguageDTO::class;', 0];

        $contexts = [
            'method declaration' => $method,
            'method access' => $method . 'C::namespace();',
            'constant declaration' => 'class C { const use = 1; }',
            'constant access' => 'class C { const use = 1; } echo C::use;',
        ];
        foreach (['src/Repository', 'tests/Unit', 'examples'] as $directory) {
            foreach ($contexts as $label => $context) {
                yield $directory . '/Host/' . $label => [$directory . '/Probe.php', $package . $import . $context . $reference, 1];
                yield $directory . '/framework/' . $label => [$directory . '/Probe.php', $package . 'use Psr as P;' . $context . 'echo P\Http\Message\ResponseInterface::class;', $directory === 'src/Repository' ? 1 : 0];
            }
            foreach ([
                'normal parent import' => ['use Maatify as M ?><?php ' . $reference, 1],
                'group Host import' => ['use Maatify\{ExampleKernel as K} ?><?php echo K\Foo::class;', 1],
                'group legitimate import' => ['use Maatify\{LanguageCore as ExampleHost} ?><?php echo ExampleHost\DTO\LanguageDTO::class;', 0],
                'normal framework import' => ['use Psr as P ?><?php echo P\Http\Message\ResponseInterface::class;', $directory === 'src/Repository' ? 1 : 0],
                'group framework import' => ['use Psr\{Http as H} ?><?php echo H\Message\ResponseInterface::class;', $directory === 'src/Repository' ? 1 : 0],
            ] as $label => [$code, $expected]) {
                yield $directory . '/' . $label => [$directory . '/Probe.php', $package . $code, $expected];
            }
            foreach (['ExampleHost', 'Maatify\ExampleKernel', 'Maatify\ExampleBootstrap', 'Maatify\ExampleAdapter', 'Tests', 'DI', 'Psr\Http', 'Psr\Container', 'Slim', 'Maatify\LanguageCore\Tests'] as $namespace) {
                $host = in_array($namespace, ['ExampleHost', 'Maatify\ExampleKernel', 'Maatify\ExampleBootstrap', 'Maatify\ExampleAdapter', 'Tests'], true);
                $framework = in_array($namespace, ['DI', 'Psr\Http', 'Psr\Container', 'Slim'], true);
                yield $directory . '/close namespace/' . $namespace => [$directory . '/Probe.php', '<?php namespace ' . $namespace . ' ?><?php echo Foo::class;', $host || ($framework && $directory === 'src/Repository') ? 1 : 0];
            }
        }
    }

    #[DataProvider('contextualTokens')]
    public function test_contextual_member_names_and_close_tag_terminators(string $path, string $code, int $expected): void
    {
        $this->write($path, $code);

        self::assertSame($expected, $this->runScript());
    }

    public function test_invalid_php_fails_with_the_filename_in_its_diagnostic(): void
    {
        $this->write('examples/Invalid.php', '<?php function broken(');
        $diagnostic = '';

        self::assertSame(1, $this->runScript($diagnostic));
        self::assertStringContainsString('examples/Invalid.php', $diagnostic);
        self::assertStringContainsString('invalid PHP', $diagnostic);
    }

    private function write(string $relative, string $code): void
    {
        $path = $this->root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $code);
    }

    private function runScript(string &$diagnostic = ''): int
    {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->root . '/scripts/verify-package-boundary.php') . ' 2>&1', $output, $status);

        $diagnostic = implode(PHP_EOL, $output);

        return $status;
    }

    private function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        } elseif (file_exists($path)) {
            unlink($path);
        }
    }
}
