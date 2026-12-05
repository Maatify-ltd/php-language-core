<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Tooling;

use Maatify\LanguageCore\Tooling\PerCs31Verifier;
use PhpToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

require_once dirname(__DIR__, 3) . '/scripts/lib/PerCs31Verifier.php';

/**
 * The classification behind the section 6.4 ternary rule: which `?` token is the question mark of a ternary and which
 * is the marker of a nullable type. It runs over the real tokenizer, for every nullable-type position of the PHP
 * grammar (they must NOT be treated as a ternary) and for every family of token that can end the condition of a
 * ternary (they MUST be), because a condition ending in a token the verifier does not know would otherwise let a
 * two-line ternary through unseen.
 */
final class PerCs31VerifierClassificationTest extends TestCase
{
    /** @return list<bool> the classification of every lone `?` token of the snippet, in order */
    private static function classify(string $code): array
    {
        $tokens = PhpToken::tokenize($code);
        $method = new ReflectionMethod(PerCs31Verifier::class, 'isTernaryQuestionMark');
        $verifier = new PerCs31Verifier();

        $result = [];
        foreach ($tokens as $index => $token) {
            if ($token->text === '?') {
                $result[] = (bool) $method->invoke($verifier, $tokens, $index);
            }
        }

        return $result;
    }

    /** @return array<string, array{string, int}> snippet => the number of nullable-type question marks it holds */
    public static function nullableTypePositions(): array
    {
        return [
            'parameters, a default and a return type' => ["<?php function f(?int \$a, ?string \$b = null): ?int { return \$a; }", 3],
            'typed, static and readonly properties' => ["<?php class A { public ?int \$x = null; protected static ?string \$s = null; private readonly ?int \$r; var ?int \$v; }", 4],
            'promoted constructor parameters' => ["<?php class A { public function __construct(private ?int \$a, protected readonly ?string \$b = null) {} }", 2],
            'closures and arrow functions, parameters and returns' => ["<?php \$f = function (?int \$a) use (\$z): ?int { return \$a; }; \$g = fn(?int \$a): ?int => \$a; \$h = static fn(?int \$a): ?int => \$a;", 6],
            'an interface method and a typed constant' => ["<?php interface I { public function f(?int \$a): ?string; const ?int X = null; }", 3],
            'attributes before a parameter' => ["<?php function f(#[SensitiveParameter] ?string \$secret, #[A(1)] #[B] ?int \$n) {}", 2],
            'asymmetric visibility properties' => ["<?php class A { public private(set) ?int \$x = null; public protected(set) ?string \$y = null; }", 2],
            'abstract and final members' => ["<?php abstract class A { abstract public function f(?A \$a): ?A; final public const ?int Z = 1; }", 3],
            'an enum method' => ["<?php enum E { case A; public function f(?E \$o): ?E { return \$o; } }", 2],
            'a by-reference function returning a nullable' => ["<?php function &g(?int &\$r): ?array { return null; }", 2],
        ];
    }

    #[DataProvider('nullableTypePositions')]
    public function testANullableTypeMarkerIsNeverATernary(string $code, int $nullableMarkers): void
    {
        self::assertSame(array_fill(0, $nullableMarkers, false), self::classify($code), 'every nullable-type `?` must be classified as not a ternary');
    }

    public function testTheTernaryBesideNullableTypesInOneSnippetIsStillFound(): void
    {
        // `$a ? fn(?int $v): ?int => $v : null`: the first `?` is the ternary, the two others are nullable types.
        self::assertSame([true, false, false], self::classify("<?php \$x = \$a ? fn(?int \$v): ?int => \$v : null;"));
    }

    public function testTokensThatAreNotALoneQuestionMarkAreNotClassified(): void
    {
        self::assertSame([], self::classify("<?php \$x = \$a?->b ?? \$c; \$d ??= 1; ?>"));
    }

    /** @return array<string, array{string}> a condition ending in each family of token */
    public static function conditionEnds(): array
    {
        return [
            'a variable' => ['$a'],
            'a constant name' => ['FOO'],
            'a qualified name' => ['Foo\\BAR'],
            'a fully qualified name' => ['\\Foo\\BAR'],
            'a namespace-relative name' => ['namespace\\FOO'],
            'an integer' => ['1'],
            'a float' => ['1.5'],
            'a string' => ["'s'"],
            'an interpolated string' => ['"s"'],
            'a postfix increment' => ['$counter++'],
            'a postfix decrement' => ['$counter--'],
            'a line constant' => ['__LINE__'],
            'a file constant' => ['__FILE__'],
            'a directory constant' => ['__DIR__'],
            'a class constant' => ['__CLASS__'],
            'a function constant' => ['__FUNCTION__'],
            'a method constant' => ['__METHOD__'],
            'a namespace constant' => ['__NAMESPACE__'],
            'a trait constant' => ['__TRAIT__'],
            'a call' => ['foo()'],
            'an index' => ['$a[0]'],
            'an array literal' => ['[1, 2]'],
            'a property' => ['$a->b'],
            'a static property' => ['static::$x'],
            'a class constant access' => ['Foo::BAR'],
            'a comparison' => ['$a === 1'],
            'a negation' => ['!$a'],
            'a logical and' => ['$a and $b'],
            'an instanceof' => ['$a instanceof Foo'],
            'a cast' => ['(int) $a'],
            'a boolean literal' => ['true'],
            'null' => ['null'],
            'a coalesce' => ['$a ?? $b'],
            'a backtick command' => ['`ls`'],
            'a heredoc' => ["<<<TXT\nx\nTXT"],
        ];
    }

    #[DataProvider('conditionEnds')]
    public function testTheQuestionMarkAfterAnyConditionEndIsATernary(string $condition): void
    {
        $classification = self::classify("<?php \$x = {$condition} ? 'a' : 'b';\n");

        self::assertNotSame([], $classification);
        self::assertSame(true, $classification[count($classification) - 1], 'the last `?` of the snippet is the ternary');
    }

    #[DataProvider('conditionEnds')]
    public function testATwoLineTernaryAfterAnyConditionEndIsRejectedAndTheThreeLineFormIsAccepted(string $condition): void
    {
        $verifier = new PerCs31Verifier();
        $head = "<?php\n\$x = {$condition}";

        $violations = $verifier->verify($head . " ? 'a'\n    : 'b';\n");
        self::assertStringContainsString('6.4 a split ternary must occupy three lines, never two', implode("\n", $violations), 'two lines after ' . $condition);

        self::assertSame([], $verifier->verify($head . "\n    ? 'a'\n    : 'b';\n"), 'three lines after ' . $condition);
    }

    public function testAColonThatIntroducesAReturnTypeInsideABranchIsNotTheTernaryColon(): void
    {
        $verifier = new PerCs31Verifier();

        self::assertSame([], $verifier->verify("<?php\n\$x = \$a\n    ? function (): int { return 1; }\n    : 2;\n"));
        self::assertSame([], $verifier->verify("<?php\n\$x = \$a\n    ? function () use (\$z): int { return 1; }\n    : fn(): int => 2;\n"));
        self::assertStringContainsString('never two', implode("\n", $verifier->verify("<?php\n\$x = \$a ? function (): int { return 1; }\n    : 2;\n")));
    }
}
