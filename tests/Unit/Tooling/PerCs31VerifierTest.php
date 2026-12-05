<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Tooling;

use Maatify\LanguageCore\Tooling\PerCs31Verifier;
use PhpToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/scripts/lib/PerCs31Verifier.php';

/** Each PER Coding Style 3.1 delta the verifier owns is detected, and compliant code passes. */
final class PerCs31VerifierTest extends TestCase
{
    /** @return array<string, array{string, string}> snippet => expected rule fragment */
    public static function violations(): array
    {
        return [
            '5.2 case body wrapped in braces' => ["<?php\nswitch (\$a) {\n    case 1: {\n        foo();\n        break;\n    }\n}\n", '5.2 a case body must not be wrapped'],
            '5.2 last case without a terminating statement' => ["<?php\nswitch (\$a) {\n    case 1:\n        foo();\n        break;\n    default:\n        bar();\n}\n", '5.2 every non-empty case must end'],
            '5.2 wrapped multi-line case condition with the closing parenthesis after the last condition' => ["<?php\nswitch (true) {\n    case (\n        \$a\n        && \$b):\n        foo();\n        break;\n}\n", '5.2 a multi-line case condition must be wrapped in parentheses closed on their own line'],
            '5.2 multi-line case condition without parentheses' => ["<?php\nswitch (true) {\n    case \$a\n        && \$b:\n        foo();\n        break;\n}\n", '5.2 a multi-line case condition'],
            '5.2 non-final case falls through without a comment' => ["<?php\nswitch (\$a) {\n    case 1:\n        foo();\n    case 2:\n        bar();\n        break;\n}\n", '5.2 every non-empty case must end'],
            '5.2 non-final case with an unrelated comment instead of a fall-through note' => ["<?php\nswitch (\$a) {\n    case 1:\n        foo();\n        // TODO refactor\n    case 2:\n        bar();\n        break;\n}\n", '5.2 every non-empty case must end'],
            '5.2 final case cannot use a fall-through comment' => ["<?php\nswitch (\$a) {\n    case 1:\n        foo();\n        break;\n    default:\n        bar();\n        // No break\n}\n", '5.2 every non-empty case must end'],
            '6.2 pipe operator without spaces' => ["<?php\n\$r = \$x|>trim(...);\n", '6.2 the pipe operator'],
            '7 empty closure body on several lines' => ["<?php\n\$f = function () {\n};\n", '7 an empty closure'],
            '7 empty closure body without a space' => ["<?php\n\$f = function (){};\n", '7 an empty closure'],
            '6.4 ternary with ? on the first of two lines' => ["<?php\n\$x = \$a ? 'b'\n    : 'c';\n", '6.4 a split ternary must occupy three lines, never two'],
            '6.4 ternary with both operators on the second of two lines' => ["<?php\n\$x = \$a\n    ? 'b' : 'c';\n", '6.4 a split ternary must occupy three lines, never two'],
            '6.4 ternary ? ending a line' => ["<?php\n\$x = \$a ?\n    'b'\n    : 'c';\n", '6.4 the ternary operator ? must not end a line'],
            '6.4 ternary : ending a line' => ["<?php\n\$x = \$a\n    ? 'b' :\n    'c';\n", '6.4 the ternary operator : must not end a line'],
            '6.4 short ternary ending a line' => ["<?php\n\$x = \$a ?:\n    'c';\n", '6.4 the ternary operator ?: must not end a line'],
            '6.4 split ternary not indented' => ["<?php\n\$x = \$a\n? 'b'\n: 'c';\n", '6.4 the continuation lines of a split ternary must be indented'],
            '5 alternative switch' => ["<?php\nswitch (\$a):\n    case 0:\n        foo();\n        break;\nendswitch;\n", '5 alternative control-structure syntax is not allowed: the body of each structure must be enclosed by braces'],
            '5 alternative if, elseif and else' => ["<?php\nif (\$a):\n    foo();\nelseif (\$b):\n    bar();\nelse:\n    baz();\nendif;\n", '5 alternative control-structure syntax is not allowed: the body of each structure must be enclosed by braces'],
            '5 alternative foreach' => ["<?php\nforeach (\$a as \$b):\n    foo();\nendforeach;\n", '5 alternative control-structure syntax is not allowed: the body of each structure must be enclosed by braces'],
            '5 alternative while' => ["<?php\nwhile (\$a):\n    foo();\nendwhile;\n", '5 alternative control-structure syntax is not allowed: the body of each structure must be enclosed by braces'],
            '5 alternative for' => ["<?php\nfor (\$i = 0; \$i < 3; \$i++):\n    foo();\nendfor;\n", '5 alternative control-structure syntax is not allowed: the body of each structure must be enclosed by braces'],
            '5 alternative declare' => ["<?php\ndeclare(ticks=1):\n    foo();\nenddeclare;\n", '5 alternative control-structure syntax is not allowed: the body of each structure must be enclosed by braces'],
            '5 split if header with the first condition on the header line' => ["<?php\nif (\$a\n    && \$b\n) {\n    foo();\n}\n", '5 the first condition of a split if header must start on the line after the opening parenthesis'],
            '5 split if header with the closing parenthesis after the last condition' => ["<?php\nif (\n    \$a\n    && \$b) {\n    foo();\n}\n", '5 the closing parenthesis of a split if header must be on its own line'],
            '5 split elseif header' => ["<?php\nif (\$x) {\n    foo();\n} elseif (\$a\n    && \$b) {\n    bar();\n}\n", '5 the first condition of a split elseif header'],
            '5 split while header' => ["<?php\nwhile (\$a\n    && \$b) {\n    foo();\n}\n", '5 the first condition of a split while header'],
            '5 split for header' => ["<?php\nfor (\$i = 0;\n    \$i < 3;\n    \$i++\n) {\n    foo();\n}\n", '5 the first condition of a split for header'],
            '5 split switch header' => ["<?php\nswitch (\$a\n    && \$b) {\n    default:\n        break;\n}\n", '5 the first condition of a split switch header'],
            '5 split do-while header' => ["<?php\ndo {\n    foo();\n} while (\$a\n    && \$b\n);\n", '5 the first condition of a split while header'],
            '7 an empty by-reference closure body on two lines' => ["<?php\n\$f = function &() {\n};\n", '7 an empty closure body'],
            '9 enum case named like a reserved word is still checked' => ["<?php\nenum E {\n    case array;\n}\n", '9 enum case array must use PascalCase'],
            '9 enum case in upper snake case' => ["<?php\nenum E: string {\n    case NOT_FOUND = 'x';\n}\n", '9 enum case NOT_FOUND must use PascalCase'],
            '9 enum case starting with a lower-case letter' => ["<?php\nenum E {\n    case notFound;\n}\n", '9 enum case notFound must use PascalCase'],
            '9 enum case written as a capital-letter acronym' => ["<?php\nenum E {\n    case LTR;\n}\n", '9 enum case LTR must use PascalCase'],
            '9 enum case with an acronym inside the name' => ["<?php\nenum E {\n    case HTTPOk;\n}\n", '9 enum case HTTPOk must use PascalCase'],
            '9 enum case with an underscore between words' => ["<?php\nenum E {\n    case Not_Found;\n}\n", '9 enum case Not_Found must use PascalCase'],
            '8 anonymous class attribute at the indentation of new' => ["<?php\nfunction f() {\n    return new\n    #[Attr]\n    class {};\n}\n", '8 the attributes of an anonymous class must be indented once'],
            '8 anonymous class declaration on the attribute line' => ["<?php\n\$o = new\n    #[Attr] class {};\n", '8 the anonymous class declaration after the final attribute must start on a new line'],
            '8 anonymous class declaration indented differently from the attribute' => ["<?php\n\$o = new\n    #[Attr]\nclass {};\n", '8 the anonymous class declaration after the final attribute must have the same indentation'],
            '8 second attribute group indented differently' => ["<?php\n\$o = new\n    #[A]\n  #[B]\n    class {};\n", '8 the attributes of an anonymous class must be indented once'],
            '8 anonymous class attribute on the new line' => ["<?php\n\$o = new #[Attr]\nclass {\n};\n", '8 attributes of an anonymous class'],
            '9 protected enum constant' => ["<?php\nenum Size\n{\n    case Small;\n\n    protected const HUGE = 1;\n}\n", '9 enum members'],
            '9 protected enum method' => ["<?php\nenum Size\n{\n    case Small;\n\n    protected function f(): void\n    {\n    }\n}\n", '9 enum members'],
            '11 multiline array bracket on its own line' => ["<?php\n\$a =\n    [\n        1,\n    ];\n", '11 the opening bracket'],
            '11 multiline array argument bracket on its own line' => ["<?php\nfoo(\n    [\n        1,\n    ],\n);\n", '11 the opening bracket'],
        ];
    }

    #[DataProvider('violations')]
    public function testEveryDeltaViolationIsDetected(string $code, string $expected): void
    {
        $violations = (new PerCs31Verifier())->verify($code);

        self::assertNotSame([], $violations, 'No violation reported.');
        self::assertStringContainsString($expected, implode("\n", $violations));
    }

    /** @return array<string, array{string}> */
    public static function compliant(): array
    {
        return [
            'clone without parentheses is only a SHOULD, not a violation' => ["<?php\n\$b = clone \$a;\n"],
            'clone with parentheses' => ["<?php\n\$b = clone(\$a);\n\$c = clone(\$a, ['k' => 1]);\n"],
            'switch with terminated cases' => ["<?php\nswitch (\$a) {\n    case 1:\n        foo();\n        break;\n    case 2:\n    case 3:\n        return 1;\n    default:\n        throw new RuntimeException();\n}\n"],
            'wrapped multi-line case condition' => ["<?php\nswitch (true) {\n    case (\n        \$a === 10\n        && \$b === 20\n    ):\n        foo();\n        break;\n}\n"],
            'documented deliberate fall-through (No break)' => ["<?php\nswitch (\$a) {\n    case 1:\n        foo();\n        // No break\n    case 2:\n        bar();\n        break;\n}\n"],
            'documented deliberate fall-through (Deliberate fall-through, block comment)' => ["<?php\nswitch (\$a) {\n    case 1:\n        foo();\n        /* Deliberate fall-through */\n    case 2:\n        bar();\n        return 1;\n}\n"],
            'documented fall-through (falls through)' => ["<?php\nswitch (\$a) {\n    case 1:\n        foo();\n        // falls through\n    default:\n        bar();\n        break;\n}\n"],
            'pipe operator with spaces' => ["<?php\n\$r = \$x |> trim(...) |> strtoupper(...);\n"],
            'empty closure and arrow function' => ["<?php\n\$f = function () {};\n\$g = fn() => null;\n"],
            'non-empty closure' => ["<?php\n\$f = function () {\n    return 1;\n};\n"],
            'anonymous class with a nested expression line: attributes indented once from the line of new' => ["<?php\nfunction f() {\n    return new\n        #[Attr]\n        class {};\n}\n"],
            'ternary on one line, on three lines, short, and a nested parenthesized one' => ["<?php\n\$a = \$x ? 1 : 2;\n\$b = \$x\n    ? 1\n    : 2;\n\$c = \$x ?: 3;\n\$d = \$x\n    ?: 3;\n\$e = \$x\n    ? (\$y ? 1 : 2)\n    : 3;\n"],
            'ternary as a call argument on three lines' => ["<?php\nfoo(\$x\n    ? 1\n    : 2, 3);\n"],
            'nullable types, nullsafe and coalesce are not ternaries' => ["<?php\nfunction f(?int \$a, ?string \$b = null): ?int { return \$a ?? \$b?->c; }\nclass A { public ?int \$x = null; }\n"],
            'PascalCase enum cases with digits, a one-letter case and a short word' => ["<?php\nenum E {\n    case Hearts;\n    case HighCard;\n    case Level2;\n    case V2;\n    case A;\n    case Ltr;\n}\n"],
            'a switch case label in an enum method is not an enum case' => ["<?php\nenum E {\n    case A;\n    public function f(int \$v): int {\n        switch (\$v) {\n            case 1:\n                return 1;\n        }\n        return 0;\n    }\n}\n"],
            'an index access continued on the next line after a constant, a property and a string' => ["<?php\n\$a = FOO\n[\n    0\n];\n\$b = \$o->p\n[\n    0\n];\n\$c = Foo::BAR\n[\n    0\n];\n\$d = 'abc'\n[\n    0\n];\n\$e = foo()\n[\n    0\n];\n"],
            'braced if, elseif, else, foreach, while, for and switch' => ["<?php\nif (\$a) {\n    foo();\n} elseif (\$b) {\n    bar();\n} else {\n    baz();\n}\nforeach (\$x as \$y) {\n    foo();\n}\nwhile (\$a) {\n    foo();\n}\nfor (\$i = 0; \$i < 3; \$i++) {\n    foo();\n}\nswitch (\$a) {\n    default:\n        break;\n}\n"],
            'split headers written as section 5 shows (if, elseif, while, do-while, for, switch)' => ["<?php\nif (\n    \$a\n    && \$b\n) {\n    foo();\n} elseif (\n    \$a\n    || \$b\n) {\n    bar();\n}\nwhile (\n    \$a\n    && \$b\n) {\n    foo();\n}\ndo {\n    foo();\n} while (\n    \$a\n    && \$b\n);\nfor (\n    \$i = 0;\n    \$i < 3;\n    \$i++\n) {\n    foo();\n}\nswitch (\n    \$a\n    && \$b\n) {\n    default:\n        break;\n}\n"],
            'a call with a multi-line argument list in a header-free statement is not a split header' => ["<?php\nfoo(\n    \$a,\n    \$b\n);\n"],
            'an empty body of a named by-reference function is not a closure' => ["<?php\nfunction &named()\n{\n}\n"],
            'anonymous class with two attributes' => ["<?php\n\$o = new\n    #[A]\n    #[B]\n    class {};\n"],
            'anonymous class with a compound attribute' => ["<?php\n\$o = new\n    #[A, B(1)]\n    class {};\n"],
            'anonymous class without attributes and a plain new' => ["<?php\n\$o = new class {};\n\$p = new Foo();\n"],
            'anonymous class attribute on the next line' => ["<?php\n\$o = new\n    #[Attr]\n    class {\n    };\n"],
            'private enum constant and public method' => ["<?php\nenum Size: string\n{\n    case Small = 's';\n\n    private const HUGE = 1;\n\n    public function label(): string\n    {\n        return \$this->value;\n    }\n}\n"],
            'multiline array bracket on the assignment line' => ["<?php\n\$a = [\n    1,\n];\nfoo([\n    1,\n]);\nreturn [\n    1,\n];\n"],
            'index access continued on the next line' => ["<?php\n\$v = \$array\n    ['key'];\n"],
            'enum used as a class constant and name' => ["<?php\n\$x = Foo::enum;\nfunction enum() {}\n"],
        ];
    }

    #[DataProvider('compliant')]
    public function testCompliantCodeIsAccepted(string $code): void
    {
        self::assertSame([], (new PerCs31Verifier())->verify($code));
    }

    /**
     * A switch is bound to its OWN header: an alternative-syntax switch has no brace block, so the braced switch that
     * follows is neither analysed twice nor given to the alternative one. Exactly the alternative violation, once.
     */
    public function testAnAlternativeSwitchBeforeABracedSwitchGivesExactlyTheAlternativeViolation(): void
    {
        $code = "<?php\nswitch (\$a):\n    case 1:\n        foo();\n        break;\nendswitch;\nswitch (\$b) {\n    case 1:\n        bar();\n        break;\n}\n";

        self::assertSame(
            ['6: 5 alternative control-structure syntax is not allowed: the body of each structure must be enclosed by braces'],
            (new PerCs31Verifier())->verify($code),
        );
    }

    public function testTheViolationsOfABracedSwitchThatFollowsAnAlternativeOneAreReportedOnceForTheBracedSwitch(): void
    {
        $code = "<?php\nswitch (\$a):\n    case 1:\n        foo();\n        break;\nendswitch;\nswitch (\$b) {\n    case 1: {\n        bar();\n        break;\n    }\n}\n";

        $violations = (new PerCs31Verifier())->verify($code);

        self::assertCount(1, array_filter($violations, static fn(string $v): bool => str_contains($v, '5 alternative')));
        self::assertCount(1, array_filter($violations, static fn(string $v): bool => str_contains($v, '5.2 a case body must not be wrapped')), 'the braced switch is analysed once, with its own cases');
    }

    /** PHP 8.5 tokenizes `|>` as a single token; simulate that stream on any PHP version. */
    public function testThePipeOperatorIsCheckedWhenItIsASingleToken(): void
    {
        $pipe = 100_000;
        $verifier = new PerCs31Verifier($pipe);

        $spaced = [
            new PhpToken(T_VARIABLE, '$x', 1),
            new PhpToken(T_WHITESPACE, ' ', 1),
            new PhpToken($pipe, '|>', 1),
            new PhpToken(T_WHITESPACE, ' ', 1),
            new PhpToken(T_STRING, 'trim', 1),
        ];
        self::assertSame([], $verifier->verifyTokens($spaced));

        $tight = [
            new PhpToken(T_VARIABLE, '$x', 1),
            new PhpToken($pipe, '|>', 1),
            new PhpToken(T_STRING, 'trim', 1),
        ];
        self::assertStringContainsString('6.2 the pipe operator', implode("\n", $verifier->verifyTokens($tight)));

        $spaceOnlyBefore = [
            new PhpToken(T_VARIABLE, '$x', 1),
            new PhpToken(T_WHITESPACE, ' ', 1),
            new PhpToken($pipe, '|>', 1),
            new PhpToken(T_STRING, 'trim', 1),
        ];
        self::assertNotSame([], $verifier->verifyTokens($spaceOnlyBefore));
    }

    /** The split `|` `>` form of PHP 8.4 stays covered, independent of the running PHP, when a single token id is also known. */
    public function testTheSplitPipeFormIsStillCheckedWhenASingleTokenIdIsKnown(): void
    {
        $verifier = new PerCs31Verifier(100_000);

        $tight = [
            new PhpToken(T_VARIABLE, '$x', 1),
            new PhpToken(ord('|'), '|', 1),
            new PhpToken(ord('>'), '>', 1),
            new PhpToken(T_STRING, 'trim', 1),
        ];
        self::assertStringContainsString('6.2 the pipe operator', implode("\n", $verifier->verifyTokens($tight)));

        $spaced = [
            new PhpToken(T_VARIABLE, '$x', 1),
            new PhpToken(T_WHITESPACE, ' ', 1),
            new PhpToken(ord('|'), '|', 1),
            new PhpToken(ord('>'), '>', 1),
            new PhpToken(T_WHITESPACE, ' ', 1),
            new PhpToken(T_STRING, 'trim', 1),
        ];
        self::assertSame([], $verifier->verifyTokens($spaced));
    }

    /** On PHP 8.5 and later the real tokenizer is used, so the single-token path is exercised for real. */
    public function testTheRealTokenizerOfThisPhpVersionIsHandled(): void
    {
        if (!defined('T_PIPE')) {
            // PHP 8.4 tokenizes the operator as `|` and `>`; that split form is covered above.
            $this->expectNotToPerformAssertions();

            return;
        }

        $verifier = new PerCs31Verifier();

        self::assertNotSame([], $verifier->verify("<?php\n\$r = \$x|>trim(...);\n"));
        self::assertSame([], $verifier->verify("<?php\n\$r = \$x |> trim(...);\n"));
        self::assertSame([], $verifier->verify("<?php\n\$r = '<foo>'\n    |> strtoupper(...)\n    |> htmlspecialchars(...);\n"));
    }

    public function testCloneWithoutParenthesesIsAnAdvisoryNotAViolation(): void
    {
        $verifier = new PerCs31Verifier();

        self::assertSame([], $verifier->verify("<?php\n\$b = clone \$a;\n"));
        self::assertStringContainsString('4.7 clone should be called with parentheses (SHOULD)', implode("\n", $verifier->advise("<?php\n\$b = clone \$a;\n")));
        self::assertSame([], $verifier->advise("<?php\n\$b = clone(\$a);\n\$c = clone(\$a, ['k' => 1]);\n"));
    }

    /** @return array<string, array{string, string}> code => expected violation fragment ('' means compliant) */
    public static function pipeChains(): array
    {
        return [
            'chain with the operator leading each indented continuation line' => ["<?php\n\$r = '<foo>'\n    |> strtoupper(...)\n    |> htmlspecialchars(...);\n", ''],
            'single-line chain' => ["<?php\n\$r = \$x |> trim(...) |> strtoupper(...);\n", ''],
            'operator ending a line' => ["<?php\n\$r = \$input |>\n    trim(...);\n", '6.4 the pipe operator must begin the continuation line'],
            'operator followed by a line comment, then the operand on the next line' => ["<?php\n\$r = \$input |> // note\n    trim(...);\n", '6.4 the pipe operator must begin the continuation line'],
            'operator followed by a hash comment, then the operand on the next line' => ["<?php\n\$r = \$input |> # note\n    trim(...);\n", '6.4 the pipe operator must begin the continuation line'],
            'operator followed by a block comment, then the operand on the next line' => ["<?php\n\$r = \$input |> /* note */\n    trim(...);\n", '6.4 the pipe operator must begin the continuation line'],
            'comment before a leading operator is fine' => ["<?php\n\$r = \$input // note\n    |> trim(...);\n", ''],
            'second operator ending a line' => ["<?php\n\$r = '<foo>'\n    |> strtoupper(...) |>\n    htmlspecialchars(...);\n", '6.4 the pipe operator must begin the continuation line'],
            'continuation line not indented' => ["<?php\n\$r = '<foo>'\n|> strtoupper(...);\n", '6.4 the continuation lines of a pipe chain must be indented'],
            'continuation line indented like the statement inside a block' => ["<?php\nfunction f() {\n    \$r = '<foo>'\n    |> strtoupper(...);\n}\n", '6.4 the continuation lines of a pipe chain must be indented'],
            'indented chain inside a block' => ["<?php\nfunction f() {\n    \$r = '<foo>'\n        |> strtoupper(...);\n}\n", ''],
        ];
    }

    /**
     * The 6.2 / 6.4 pipe rules hold for both tokenizations, on whatever PHP runs the suite: the
     * single `T_PIPE` token of PHP 8.5 and the split `|` `>` of PHP 8.4.
     */
    #[DataProvider('pipeChains')]
    public function testPipePlacementIsCheckedForBothTokenShapes(string $code, string $expected): void
    {
        $pipeId = self::pipeTokenId();
        $verifier = new PerCs31Verifier($pipeId);

        foreach ([true, false] as $single) {
            $violations = $verifier->verifyTokens(self::shape(PhpToken::tokenize($code), $pipeId, $single));
            $label = $single ? 'single T_PIPE token' : 'split | and > tokens';

            if ($expected === '') {
                self::assertSame([], $violations, $label);
            } else {
                self::assertStringContainsString($expected, implode("\n", $violations), $label);
            }
        }
    }

    /** The real `T_PIPE` id on PHP 8.5 and later, a simulated id on older PHP. */
    private static function pipeTokenId(): int
    {
        return defined('T_PIPE') ? self::integer(constant('T_PIPE')) : 100_000;
    }

    private static function integer(mixed $value): int
    {
        return is_int($value) ? $value : 100_000;
    }

    /**
     * Rewrites a token stream into the requested shape: `|` `>` merged into one token with the pipe id,
     * or a single pipe token split back into `|` and `>`.
     *
     * @param array<PhpToken> $tokens
     * @return array<PhpToken>
     */
    private static function shape(array $tokens, int $pipeId, bool $single): array
    {
        $result = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if ($single && $token->text === '|' && ($tokens[$i + 1]->text ?? '') === '>') {
                $result[] = new PhpToken($pipeId, '|>', $token->line, $token->pos);
                ++$i;
            } elseif (!$single && $token->text === '|>') {
                $result[] = new PhpToken(ord('|'), '|', $token->line, $token->pos);
                $result[] = new PhpToken(ord('>'), '>', $token->line, $token->pos + 1);
            } else {
                $result[] = $token;
            }
        }

        return $result;
    }
}
