<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Tooling;

use Maatify\LanguageCore\Tests\Support\ProcessRunner;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use stdClass;

/**
 * Composite coverage of PHP Coding Style Standard §5: representative conforming and non-conforming fixtures run
 * through the REAL composed verification command, `composer format:check`, with the package's own `composer.json`
 * scripts and `.php-cs-fixer.php` (unchanged) in a temporary root: the PER Coding Style 3.1 delta verifier first, then
 * php-cs-fixer's dry run. A conforming fixture must pass the whole command; a violation of a 3.1 difference must fail
 * it at the verifier step (the php-cs-fixer step is then never reached); a violation of a PER Coding Style 3.0 rule
 * must pass the verifier and fail at php-cs-fixer (exit 8). A broken composition (a verifier step that no longer
 * guards) is detected by the same fixtures.
 *
 * The fixtures are `.fixture` files (so that the package's own gate never reads them as code); each test copies one
 * into the temporary root as `src/Fixture.php`. The temporary root links the package `vendor/` directory; Composer
 * is the one on `PATH` (the pinned one in CI).
 */
final class CodingStyleCompositeTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/language-core-style-' . bin2hex(random_bytes(6));
        foreach (['src', 'tests', 'examples', 'scripts/lib'] as $directory) {
            mkdir($this->root . '/' . $directory, 0777, true);
        }
        foreach (['composer.json', '.php-cs-fixer.php', 'scripts/verify-per-cs-3-1.php', 'scripts/lib/PerCs31Verifier.php'] as $file) {
            if (!copy(self::package() . '/' . $file, $this->root . '/' . $file)) {
                throw new RuntimeException('Cannot copy ' . $file);
            }
        }
        if (!symlink(self::package() . '/vendor', $this->root . '/vendor')) {
            throw new RuntimeException('Cannot link vendor');
        }
    }

    protected function tearDown(): void
    {
        unlink($this->root . '/vendor');
        self::remove($this->root);
    }

    private static function remove(string $directory): void
    {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($directory);
    }

    public function testTheComposedCommandIsTheTwoProgramsTheGateRuns(): void
    {
        self::assertSame(
            ['@php scripts/verify-per-cs-3-1.php', 'php-cs-fixer fix --dry-run --diff'],
            self::composerScripts(self::package() . '/composer.json')['format:check'] ?? null,
        );
    }

    /** @return array<string, array{string}> */
    public static function conforming(): array
    {
        return [
            'constructs the delta rules interpret, written conformingly' => ['conforming.fixture'],
            'comments and strings (and Unicode text) that only look like violations' => ['conforming-comments-and-strings.fixture'],
            'anonymous classes with one and two attributes, indented as PER 3.1 section 8 shows' => ['conforming-anonymous-class-attributes.fixture'],
            'ternaries on one and on three lines, short ternaries, nullable types, and PascalCase enum cases' => ['conforming-ternary-and-enum-cases.fixture'],
            'braced if/elseif/else, foreach, while, do-while, for and switch, with split headers written as PER 3.1 section 5 shows' => ['conforming-control-structures.fixture'],
            'three-line ternaries after a postfix increment, decrement, magic constants and a namespace-relative name, beside every nullable-type position' => ['conforming-ternary-condition-ends.fixture'],
        ];
    }

    #[DataProvider('conforming')]
    public function testAConformingFixturePassesTheWholeComposedCommand(string $fixture): void
    {
        $this->install($fixture);

        $result = $this->formatCheck();

        self::assertSame(0, $result['status'], $result['stdout'] . $result['stderr']);
        self::assertStringContainsString('PER Coding Style 3.1 delta verification passed', $result['stdout']);
        self::assertStringContainsString('Found 0 of', $result['stdout'] . $result['stderr'], 'the php-cs-fixer step must have run after the verifier step');
    }

    /** @return array<string, array{string, string}> fixture => a word of the verifier message */
    public static function deltaViolations(): array
    {
        return [
            'case body in braces' => ['nonconforming-case-braces.fixture', 'case'],
            'case without a terminator' => ['nonconforming-case-without-terminator.fixture', 'case'],
            'empty closure body on two lines' => ['nonconforming-empty-closure.fixture', 'closure'],
            'multiline array bracket on its own line' => ['nonconforming-multiline-array-bracket.fixture', 'array'],
            'anonymous class attribute at the indentation of new' => ['nonconforming-anonymous-attribute-same-indent.fixture', 'anonymous class'],
            'anonymous class declaration on the attribute line' => ['nonconforming-anonymous-class-on-attribute-line.fixture', 'anonymous class'],
            'anonymous class declaration indented differently from its attribute' => ['nonconforming-anonymous-class-indentation.fixture', 'anonymous class'],
            'anonymous class attribute on the line of new' => ['nonconforming-anonymous-attribute-on-new-line.fixture', 'anonymous class'],
            'ternary with the question mark on the first of two lines' => ['nonconforming-ternary-question-mark-first.fixture', 'never two'],
            'ternary with both operators on the second of two lines' => ['nonconforming-ternary-both-on-second-line.fixture', 'never two'],
            'ternary operators ending lines' => ['nonconforming-ternary-operator-ends-line.fixture', 'must not end a line'],
            'two-line ternary after a postfix increment' => ['nonconforming-ternary-two-lines-after-increment.fixture', 'never two'],
            'two-line ternary after a postfix decrement' => ['nonconforming-ternary-two-lines-after-decrement.fixture', 'never two'],
            'two-line ternary after __LINE__' => ['nonconforming-ternary-two-lines-after-line-constant.fixture', 'never two'],
            'two-line ternary after __FILE__' => ['nonconforming-ternary-two-lines-after-file-constant.fixture', 'never two'],
            'two-line ternary after a namespace-relative name' => ['nonconforming-ternary-two-lines-after-relative-name.fixture', 'never two'],
            'alternative syntax: switch ... endswitch' => ['nonconforming-alternative-switch.fixture', 'alternative control-structure syntax'],
            'alternative syntax: if / elseif / else ... endif' => ['nonconforming-alternative-if.fixture', 'alternative control-structure syntax'],
            'alternative syntax: foreach ... endforeach' => ['nonconforming-alternative-foreach.fixture', 'alternative control-structure syntax'],
            'alternative syntax: while ... endwhile' => ['nonconforming-alternative-while.fixture', 'alternative control-structure syntax'],
            'alternative syntax: for ... endfor' => ['nonconforming-alternative-for.fixture', 'alternative control-structure syntax'],
            'split if header with the first condition on the header line' => ['nonconforming-header-first-condition-on-header-line.fixture', 'first condition of a split if header'],
            'split if header with the closing parenthesis not on its own line' => ['nonconforming-header-closing-parenthesis-not-on-own-line.fixture', 'closing parenthesis of a split if header'],
            'split while header with the first condition on the header line' => ['nonconforming-while-header-first-condition-on-header-line.fixture', 'first condition of a split while header'],
            'split for header with the first expression on the header line' => ['nonconforming-for-header-first-expression-on-header-line.fixture', 'first condition of a split for header'],
            'split switch header with the closing parenthesis not on its own line' => ['nonconforming-switch-header-closing-parenthesis-not-on-own-line.fixture', 'closing parenthesis of a split switch header'],
            'split do-while header with the first condition on the header line' => ['nonconforming-do-while-first-condition-on-header-line.fixture', 'first condition of a split while header'],
            'enum case in upper snake case' => ['nonconforming-enum-case-upper-snake.fixture', 'pascalcase'],
            'enum case written as a capital-letter acronym (strict reading)' => ['nonconforming-enum-case-acronym.fixture', 'pascalcase'],
            'enum case in camel case' => ['nonconforming-enum-case-camel-case.fixture', 'pascalcase'],
        ];
    }

    #[DataProvider('deltaViolations')]
    public function testADeltaViolationFailsTheComposedCommandAtTheVerifierStep(string $fixture, string $subject): void
    {
        $this->install($fixture);

        $result = $this->formatCheck();

        self::assertSame(1, $result['status'], $result['stdout'] . $result['stderr']);
        self::assertStringContainsString('src/Fixture.php:', $result['stderr']);
        self::assertStringContainsString($subject, strtolower($result['stderr']));
        self::assertStringContainsString('PER Coding Style 3.1 verification failed', $result['stderr']);
        self::assertStringNotContainsString('Found ', $result['stdout'] . $result['stderr'], 'a failing first step must stop the composition: php-cs-fixer must not run');
    }

    /**
     * An alternative-syntax switch followed by a braced switch: exactly the one alternative-syntax violation. The block
     * of each switch is bound to its own header, so the braced switch's (conforming) cases are neither skipped nor
     * attributed to the alternative one, and nothing is reported twice.
     */
    public function testAnAlternativeSwitchBeforeABracedSwitchIsReportedOnceAndOnlyOnce(): void
    {
        $this->install('nonconforming-alternative-switch-then-braced-switch.fixture');

        $result = $this->formatCheck();

        self::assertSame(1, $result['status'], $result['stdout'] . $result['stderr']);
        self::assertSame(1, substr_count($result['stderr'], 'alternative control-structure syntax'), $result['stderr']);
        self::assertStringNotContainsString(': 5.2 ', $result['stderr'], 'no case rule is reported for the conforming braced switch');
        self::assertSame(1, substr_count($result['stderr'], 'src/Fixture.php:'), 'one violation line in total');
    }

    public function testAPerCodingStyle30ViolationPassesTheVerifierAndFailsTheComposedCommandAtPhpCsFixer(): void
    {
        $this->install('nonconforming-style-3-0.fixture');

        $result = $this->formatCheck();

        self::assertSame(8, $result['status'], $result['stdout'] . $result['stderr']);
        self::assertStringContainsString('PER Coding Style 3.1 delta verification passed', $result['stdout'], 'the verifier step ran first and passed');
        self::assertStringContainsString('src/Fixture.php', $result['stdout'] . $result['stderr']);
    }

    /**
     * Negative control of the composition itself: with the verifier step replaced by a no-op the same 3.1 violation
     * is accepted by what remains, so the tests above only fail a broken composition because the verifier step is
     * really in `composer format:check` and really stops it.
     */
    public function testWithoutTheVerifierStepTheDeltaViolationWouldPass(): void
    {
        $this->install('nonconforming-case-braces.fixture');
        $composer = self::composerScripts($this->root . '/composer.json');
        $composer['format:check'] = ['@php -r "exit(0);"', 'php-cs-fixer fix --dry-run --diff'];
        $this->writeScripts($composer);

        $result = $this->formatCheck();

        self::assertSame(0, $result['status'], 'php-cs-fixer alone accepts this 3.1 violation (a braced case body): ' . $result['stdout'] . $result['stderr']);
    }

    public function testACompositionWhoseFirstStepFailsStopsBeforeTheSecond(): void
    {
        $this->install('conforming.fixture');
        $composer = self::composerScripts($this->root . '/composer.json');
        $composer['format:check'] = ['@php -r "exit(3);"', 'php-cs-fixer fix --dry-run --diff'];
        $this->writeScripts($composer);

        $result = $this->formatCheck();

        self::assertSame(3, $result['status'], $result['stdout'] . $result['stderr']);
        self::assertStringNotContainsString('Found ', $result['stdout'] . $result['stderr']);
    }

    public function testScriptReplacementPreservesAnEmptyPlatformObject(): void
    {
        $path = $this->root . '/composer.json';
        $document = json_decode((string) file_get_contents($path), false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $document);
        self::assertInstanceOf(stdClass::class, $document->config);
        $document->config->platform = new stdClass();
        file_put_contents($path, json_encode($document, JSON_THROW_ON_ERROR));
        $this->writeScripts(self::composerScripts($path));
        $this->install('conforming.fixture');

        $result = $this->formatCheck();

        self::assertSame(0, $result['status'], $result['stdout'] . $result['stderr']);
    }

    private function install(string $fixture): void
    {
        $source = self::package() . '/tests/Fixtures/CodingStyle/' . $fixture;
        if (!copy($source, $this->root . '/src/Fixture.php')) {
            throw new RuntimeException('Cannot copy ' . $source);
        }
    }

    /**
     * @param array<string, mixed> $scripts
     */
    private function writeScripts(array $scripts): void
    {
        $document = json_decode((string) file_get_contents($this->root . '/composer.json'), false, 512, JSON_THROW_ON_ERROR);
        if (!$document instanceof stdClass) {
            throw new RuntimeException('composer.json is not an object');
        }
        $document->scripts = $scripts;
        file_put_contents($this->root . '/composer.json', json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /** @return array{status: int, stdout: string, stderr: string} */
    private function formatCheck(): array
    {
        $path = getenv('PATH');
        $environment = [
            'PATH' => $path === false ? '/usr/local/bin:/usr/bin:/bin' : $path,
            'HOME' => $this->root,
            'COMPOSER_HOME' => $this->root . '/.composer',
            'COMPOSER_NO_INTERACTION' => '1',
            'COMPOSER_ALLOW_SUPERUSER' => '1',
            'NO_COLOR' => '1',
        ];

        return ProcessRunner::run(['composer', 'run-script', 'format:check', '--no-interaction'], $this->root, $environment);
    }

    /**
     * @return array<string, mixed>
     */
    private static function composerScripts(string $composerJson): array
    {
        $document = json_decode((string) file_get_contents($composerJson), true, 512, JSON_THROW_ON_ERROR);
        $scripts = is_array($document) && is_array($document['scripts'] ?? null) ? $document['scripts'] : [];
        $typed = [];
        foreach ($scripts as $name => $commands) {
            $typed[(string) $name] = $commands;
        }

        return $typed;
    }

    private static function package(): string
    {
        return dirname(__DIR__, 2);
    }
}
