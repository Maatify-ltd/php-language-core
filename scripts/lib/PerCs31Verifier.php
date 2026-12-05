<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tooling;

use PhpToken;

/**
 * Verifies the PER Coding Style 3.1 rules that php-cs-fixer's newest rule set
 * (`@PER-CS3x0`, PER Coding Style 3.0) does not enforce.
 *
 * It complements the fixer: the fixer proves the 3.0 baseline, this verifier proves
 * the deltas introduced by 3.1 (spec sections 4.7, 5.2, 6.2, 6.4, 7, 8, 9 and 11).
 * It is a read-only, deterministic token check.
 *
 * Findings have a severity that follows the RFC 2119 keyword of the PER rule: a MUST / MUST NOT
 * rule produces a violation (returned by {@see self::verify()}, fails `composer format:check`); a
 * SHOULD rule produces an advisory (returned by {@see self::advise()}, printed but never failing).
 */
final class PerCs31Verifier
{
    /** @var list<string> */
    private const TERMINATORS = ['break', 'continue', 'return', 'throw', 'goto', 'exit', 'die'];

    /** A clear comment marking a deliberate lack of `break` (3.1 section 5.2), for example "No break". */
    /**
     * PascalCase for an enum case name (3.1 section 9), under the strict reading the Owner decided (DEC-007): every
     * word is a capital letter followed by lower-case letters or digits, so an acronym is not written in capitals
     * (`Ltr`, not `LTR`; `HttpOk`, not `HTTPOk`) and no separator is used. Only the first word may be a single capital
     * letter (`A`).
     */
    private const ENUM_CASE_NAME = '/^[A-Z][a-z0-9]*(?:[A-Z][a-z0-9]+)*$/';

    /** Tokens after which a `?` is the nullable-type marker, not a ternary (see isTernaryQuestionMark()). */
    private const TYPE_MODIFIERS = [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_READONLY, T_VAR, T_CONST, T_FINAL, T_ABSTRACT, T_PUBLIC_SET, T_PROTECTED_SET, T_PRIVATE_SET];

    /** Token ids that can end an operand (see endsOperand()). */
    private const OPERAND_ENDS = [
        T_VARIABLE, T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_LNUMBER, T_DNUMBER,
        T_CONSTANT_ENCAPSED_STRING, T_END_HEREDOC, T_INC, T_DEC, T_LINE, T_FILE, T_DIR, T_CLASS_C, T_FUNC_C,
        T_METHOD_C, T_NS_C, T_TRAIT_C, T_STATIC,
    ];

    private const FALL_THROUGH_COMMENT = '/\b(?:no[\s-]*break|fall[\s-]*s?[\s-]*through|falls?\s+through|deliberate|intentional(?:ly)?)\b/i';

    private readonly ?int $pipeTokenId;

    /**
     * @param int|null $pipeTokenId id of the single `|>` token; null resolves it from the running PHP:
     *                              `T_PIPE` on PHP 8.5 and later, none on PHP 8.4 where `|>` is tokenized
     *                              as `|` followed by `>`. Tests pass an id to simulate the 8.5 tokenizer.
     */
    public function __construct(?int $pipeTokenId = null)
    {
        $this->pipeTokenId = $pipeTokenId ?? self::runtimePipeTokenId();
    }

    private static function runtimePipeTokenId(): ?int
    {
        return defined('T_PIPE') ? self::asInt(constant('T_PIPE')) : null;
    }

    private static function asInt(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    /**
     * @return list<string> one `line: message` entry per violation of a MUST rule
     */
    public function verify(string $code): array
    {
        return $this->verifyTokens(PhpToken::tokenize($code));
    }

    /**
     * @return list<string> one `line: message` entry per departure from a SHOULD recommendation
     */
    public function advise(string $code): array
    {
        return $this->adviseTokens(PhpToken::tokenize($code));
    }

    /**
     * Verifies an already tokenized file; lets tests exercise the token shapes of other PHP versions.
     *
     * @param array<PhpToken> $tokens
     * @return list<string> one `line: message` entry per violation of a MUST rule
     */
    public function verifyTokens(array $tokens): array
    {
        return $this->analyse($tokens)['violations'];
    }

    /**
     * @param array<PhpToken> $tokens
     * @return list<string> one `line: message` entry per departure from a SHOULD recommendation
     */
    public function adviseTokens(array $tokens): array
    {
        return $this->analyse($tokens)['advisories'];
    }

    /**
     * @param array<PhpToken> $tokens
     * @return array{violations: list<string>, advisories: list<string>}
     */
    private function analyse(array $tokens): array
    {
        $violations = [];
        $advisories = [];

        foreach ($tokens as $index => $token) {
            $line = $token->line;

            // 4.7 says clone() SHOULD always be called with parentheses: an advisory, not a violation.
            if ($token->id === T_CLONE && ($this->nextSignificant($tokens, $index)?->text !== '(')) {
                $advisories[] = $line . ': 4.7 clone should be called with parentheses (SHOULD)';
            }

            // PHP 8.5 tokenizes `|>` as one token; PHP 8.4 as `|` followed by `>`.
            $singleToken = $this->pipeTokenId !== null && $token->id === $this->pipeTokenId;
            $splitTokens = $token->text === '|' && ($tokens[$index + 1]->text ?? '') === '>';
            if ($singleToken || $splitTokens) {
                $after = $tokens[$index + ($singleToken ? 1 : 2)] ?? null;
                if (!$this->isWhitespace($tokens[$index - 1] ?? null) || !$this->isWhitespace($after)) {
                    $violations[] = $line . ': 6.2 the pipe operator must be preceded and followed by a space';
                }
                $violations = [...$violations, ...$this->pipePlacement($tokens, $index, $index + ($singleToken ? 1 : 2))];
            }

            if ($token->id === T_FUNCTION) {
                $violations = [...$violations, ...$this->emptyClosure($tokens, $index)];
            }

            if ($token->id === T_NEW) {
                $violations = [...$violations, ...$this->anonymousClassAttributes($tokens, $index)];
            }

            if ($token->text === '[') {
                $violations = [...$violations, ...$this->arrayBracket($tokens, $index)];
            }

            if ($token->text === '?' && $this->isTernaryQuestionMark($tokens, $index)) {
                $violations = [...$violations, ...$this->ternaryPlacement($tokens, $index)];
            }

            // 5: the body of each structure is enclosed by braces. The `end...` tokens exist only in the alternative
            // (colon) syntax, so each one marks one structure written without braces.
            if (in_array($token->id, [T_ENDIF, T_ENDFOR, T_ENDFOREACH, T_ENDWHILE, T_ENDSWITCH, T_ENDDECLARE], true)) {
                $violations[] = $line . ': 5 alternative control-structure syntax is not allowed: the body of each structure must be enclosed by braces';
            }

            if (in_array($token->id, [T_IF, T_ELSEIF, T_WHILE, T_FOR, T_SWITCH], true)) {
                $violations = [...$violations, ...$this->splitHeader($tokens, $index)];
            }

            if ($token->id === T_SWITCH) {
                $violations = [...$violations, ...$this->switchBody($tokens, $index)];
            }

            if ($token->id === T_ENUM && $this->isEnumDeclaration($tokens, $index)) {
                $violations = [...$violations, ...$this->enumMembers($tokens, $index)];
            }
        }

        return ['violations' => $violations, 'advisories' => $advisories];
    }

    /**
     * 6.4: a split pipe chain keeps `|>` at the beginning of each continuation line, and every
     * continuation line is indented relative to the first line of the statement.
     *
     * @param array<PhpToken> $tokens
     * @return list<string>
     */
    private function pipePlacement(array $tokens, int $pipe, int $afterIndex): array
    {
        $line = $tokens[$pipe]->line;
        // Whitespace and comments after the operator count: a comment between `|>` and the line
        // break does not make the operator the first token of the continuation line.
        for ($i = $afterIndex; $i < count($tokens) && $tokens[$i]->isIgnorable(); ++$i) {
            if (str_contains($tokens[$i]->text, "\n")) {
                return [$line . ': 6.4 the pipe operator must begin the continuation line, not end a line'];
            }
        }

        $before = $tokens[$pipe - 1] ?? null;
        if ($before === null || !$this->isWhitespace($before) || !str_contains($before->text, "\n")) {
            return [];
        }
        $continuationIndent = strlen(substr($before->text, (int) strrpos($before->text, "\n") + 1));
        if ($continuationIndent <= $this->statementIndent($tokens, $pipe)) {
            return [$line . ': 6.4 the continuation lines of a pipe chain must be indented'];
        }

        return [];
    }

    /**
     * Indentation (in characters) of the first line of the statement that contains the token.
     *
     * @param array<PhpToken> $tokens
     */
    private function statementIndent(array $tokens, int $index): int
    {
        $start = 0;
        for ($i = $index - 1; $i >= 0; --$i) {
            if ($tokens[$i]->text === ';' || $tokens[$i]->text === '{' || $tokens[$i]->text === '}' || $tokens[$i]->id === T_OPEN_TAG) {
                $start = $i + 1;
                break;
            }
        }
        while ($start < $index && $tokens[$start]->isIgnorable()) {
            ++$start;
        }
        for ($j = $start - 1; $j >= 0; --$j) {
            $position = strrpos($tokens[$j]->text, "\n");
            if ($position !== false) {
                return strlen(substr($tokens[$j]->text, $position + 1));
            }
        }

        return 0;
    }

    /**
     * @param array<PhpToken> $tokens
     * @return list<string>
     */
    private function emptyClosure(array $tokens, int $function): array
    {
        $nextIndex = $this->nextSignificantIndex($tokens, $function);
        if ($nextIndex !== null && $tokens[$nextIndex]->text === '&') {
            $nextIndex = $this->nextSignificantIndex($tokens, $nextIndex);
        }
        // A closure has its parameter list right after `function` (or `function &`); a named function has a name there.
        if ($nextIndex === null || $tokens[$nextIndex]->text !== '(') {
            return [];
        }

        $open = $this->findBodyOpen($tokens, $function);
        if ($open === null) {
            return [];
        }
        $close = $this->nextSignificantIndex($tokens, $open);
        if ($close === null || $tokens[$close]->text !== '}') {
            return [];
        }
        $between = '';
        for ($i = $open + 1; $i < $close; ++$i) {
            $between .= $tokens[$i]->text;
        }
        if ($between !== '' || !$this->isSingleSpaceBefore($tokens, $open)) {
            return [$tokens[$function]->line . ': 7 an empty closure body must be written as {} on the same line, after a space'];
        }

        return [];
    }

    /**
     * 8: an anonymous class with attributes has them start on the line after `new`, indented once (4 spaces) deeper than
     * the line that contains `new`; the declaration after the final attribute starts on a new line with the same
     * indentation as the attributes. Several attribute groups: every group that starts a line is indented like the first;
     * a group that follows another on the same line is left alone (12 is not verified, see CODING_STYLE.md).
     *
     * @param array<PhpToken> $tokens
     * @return list<string>
     */
    private function anonymousClassAttributes(array $tokens, int $new): array
    {
        $first = $this->nextSignificantIndex($tokens, $new);
        if ($first === null || $tokens[$first]->id !== T_ATTRIBUTE) {
            return [];
        }

        $line = $tokens[$new]->line;
        if (!$this->hasLineBreakBetween($tokens, $new, $first)) {
            return [$line . ': 8 attributes of an anonymous class must start on the line after new'];
        }

        $expected = $this->lineIndent($tokens, $new) . '    ';
        $violations = [];
        $groupStart = $first;
        while (true) {
            if (str_contains($tokens[$groupStart - 1]->text, "\n") && $this->lineIndent($tokens, $groupStart) !== $expected) {
                $violations[] = $tokens[$groupStart]->line . ': 8 the attributes of an anonymous class must be indented once (4 spaces) deeper than the line that contains new';
            }
            $end = $this->attributeGroupEnd($tokens, $groupStart);
            if ($end === null) {
                return $violations;
            }
            $next = $this->nextSignificantIndex($tokens, $end);
            if ($next === null) {
                return $violations;
            }
            if ($tokens[$next]->id === T_ATTRIBUTE) {
                $groupStart = $next;
                continue;
            }
            if (!$this->hasLineBreakBetween($tokens, $end, $next)) {
                $violations[] = $tokens[$next]->line . ': 8 the anonymous class declaration after the final attribute must start on a new line';
            } elseif ($this->lineIndent($tokens, $next) !== $expected) {
                $violations[] = $tokens[$next]->line . ': 8 the anonymous class declaration after the final attribute must have the same indentation as the attributes';
            }

            return $violations;
        }
    }

    /**
     * Index of the `]` that closes the attribute group opened at `$open` (a T_ATTRIBUTE token), or null.
     *
     * @param array<PhpToken> $tokens
     */
    private function attributeGroupEnd(array $tokens, int $open): ?int
    {
        $depth = 0;
        for ($i = $open; $i < count($tokens); ++$i) {
            if ($tokens[$i]->id === T_ATTRIBUTE || $tokens[$i]->text === '[') {
                ++$depth;
            } elseif ($tokens[$i]->text === ']') {
                --$depth;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * Whether a line break lies between two token indexes (in the text of the tokens strictly between them).
     *
     * @param array<PhpToken> $tokens
     */
    private function hasLineBreakBetween(array $tokens, int $from, int $to): bool
    {
        for ($i = $from + 1; $i < $to; ++$i) {
            if (str_contains($tokens[$i]->text, "\n")) {
                return true;
            }
        }

        return false;
    }

    /**
     * The leading whitespace of the line that contains the token (the token's own line start).
     *
     * @param array<PhpToken> $tokens
     */
    private function lineIndent(array $tokens, int $index): string
    {
        $prefix = '';
        for ($i = $index - 1; $i >= 0; --$i) {
            $position = strrpos($tokens[$i]->text, "\n");
            if ($position !== false) {
                $prefix = substr($tokens[$i]->text, $position + 1) . $prefix;
                break;
            }
            $prefix = $tokens[$i]->text . $prefix;
        }
        return substr($prefix, 0, strspn($prefix, " \t"));
    }

    /**
     * Whether the `?` at the index is the question mark of a ternary. The decision is a deny-list of the only places a
     * lone `?` token is NOT a ternary, because that set is closed by the PHP grammar (the lexer already separates `??`,
     * `??=`, `?->` and the `?>` close tag, which are never a lone `?`): the `?` of a nullable type, which can only follow
     * `(` (a parameter), `,` (the next parameter), `:` (a return type), a modifier that precedes a typed property or
     * constant (`public`, `static`, `readonly`, `var`, `const`, ... and the asymmetric `private(set)` forms) or the
     * `]` that closes an attribute (`#[SensitiveParameter] ?string $x`). Anywhere else the `?` follows the end of an
     * expression, whatever token that is (`$i++`, `__LINE__`, `namespace\FOO`, a backtick, a heredoc, ...).
     *
     * @param array<PhpToken> $tokens
     */
    private function isTernaryQuestionMark(array $tokens, int $index): bool
    {
        $previousIndex = $this->previousSignificantIndex($tokens, $index);
        if ($previousIndex === null) {
            return false;
        }
        $previous = $tokens[$previousIndex];

        if (in_array($previous->text, ['(', ',', ':'], true) || in_array($previous->id, self::TYPE_MODIFIERS, true)) {
            return false;
        }

        return !($previous->text === ']' && $this->closesAttribute($tokens, $previousIndex));
    }

    /**
     * Whether the `]` at the index closes an attribute group (`#[...]`) rather than an array or an index.
     *
     * @param array<PhpToken> $tokens
     */
    private function closesAttribute(array $tokens, int $close): bool
    {
        $depth = 0;
        for ($i = $close; $i >= 0; --$i) {
            if ($tokens[$i]->text === ']') {
                ++$depth;
            } elseif ($tokens[$i]->text === '[' || $tokens[$i]->id === T_ATTRIBUTE) {
                --$depth;
                if ($depth === 0) {
                    return $tokens[$i]->id === T_ATTRIBUTE;
                }
            }
        }

        return false;
    }

    /**
     * Whether the token can be the last token of an operand (an expression that a `[` would then index): a variable,
     * a name, a literal, a magic constant, a postfix `++` or `--`, or a closing `)`, `]`, `}`, quote or backtick.
     */
    private function endsOperand(PhpToken $token): bool
    {
        return in_array($token->id, self::OPERAND_ENDS, true) || in_array($token->text, [')', ']', '}', '"', '`'], true);
    }

    /**
     * 6.4: a split ternary occupies three lines, never two: `?` and `:` each begin their own continuation line,
     * indented relative to the statement; an operator never ends a line. The short ternary `?:` is one operator on one
     * continuation line. Ternaries inside parentheses or arguments are modelled the same way (depth-aware); a ternary
     * whose operators are separated by a nested ternary's `:` that is not parenthesized is outside what PHP 8 allows.
     *
     * @param array<PhpToken> $tokens
     * @return list<string>
     */
    private function ternaryPlacement(array $tokens, int $question): array
    {
        $line = $tokens[$question]->line;
        $next = $this->nextSignificantIndex($tokens, $question);
        $short = $next !== null && $tokens[$next]->text === ':';
        $colon = $short ? $next : $this->ternaryColon($tokens, $question);
        if ($colon === null) {
            return [];
        }

        $violations = [];
        $breakBeforeQuestion = $this->lineBreakBefore($tokens, $question);
        $breakBeforeColon = $short ? $breakBeforeQuestion : $this->lineBreakBefore($tokens, $colon);

        if (!$short && $this->hasLineBreakBetween($tokens, $question, (int) $this->nextSignificantIndex($tokens, $question))) {
            $violations[] = $line . ': 6.4 the ternary operator ? must not end a line; it begins the continuation line';
        }
        $afterColon = $this->nextSignificantIndex($tokens, $colon);
        if ($afterColon !== null && $this->hasLineBreakBetween($tokens, $colon, $afterColon)) {
            $violations[] = $tokens[$colon]->line . ': 6.4 the ternary operator ' . ($short ? '?:' : ':') . ' must not end a line; it begins the continuation line';
        }

        if (!$short && $breakBeforeQuestion !== $breakBeforeColon) {
            return [...$violations, $line . ': 6.4 a split ternary must occupy three lines, never two'];
        }
        if ($breakBeforeQuestion) {
            $statement = $this->statementIndent($tokens, $question);
            foreach ($short ? [$question] : [$question, $colon] as $operator) {
                if (strlen($this->lineIndent($tokens, $operator)) <= $statement) {
                    $violations[] = $tokens[$operator]->line . ': 6.4 the continuation lines of a split ternary must be indented';
                }
            }
        }

        return $violations;
    }

    /**
     * Index of the `:` that closes the ternary opened by the `?` at the index (same nesting depth, nested
     * ternaries skipped), or null.
     *
     * @param array<PhpToken> $tokens
     */
    private function ternaryColon(array $tokens, int $question): ?int
    {
        $depth = 0;
        $nested = 0;
        for ($i = $question + 1; $i < count($tokens); ++$i) {
            $text = $tokens[$i]->text;
            if (in_array($text, ['(', '[', '{'], true) || $tokens[$i]->id === T_CURLY_OPEN || $tokens[$i]->id === T_DOLLAR_OPEN_CURLY_BRACES) {
                ++$depth;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                if ($depth === 0) {
                    return null;
                }
                --$depth;
            } elseif ($depth === 0) {
                if ($text === ';' || $text === ',') {
                    return null;
                }
                if ($text === '?' && $this->isTernaryQuestionMark($tokens, $i)) {
                    ++$nested;
                } elseif ($text === ':' && !$this->isReturnTypeColon($tokens, $i)) {
                    if ($nested === 0) {
                        return $i;
                    }
                    --$nested;
                }
            }
        }

        return null;
    }

    /**
     * Whether the `:` at the index introduces a return type: it follows the `)` of a closure or arrow-function parameter
     * list, or of the `use (...)` list of a closure (not the `)` of a call, which a ternary `:` may follow).
     *
     * @param array<PhpToken> $tokens
     */
    private function isReturnTypeColon(array $tokens, int $colon): bool
    {
        $close = $this->previousSignificantIndex($tokens, $colon);
        if ($close === null || $tokens[$close]->text !== ')') {
            return false;
        }
        $depth = 0;
        for ($i = $close; $i >= 0; --$i) {
            if ($tokens[$i]->text === ')') {
                ++$depth;
            } elseif ($tokens[$i]->text === '(') {
                --$depth;
                if ($depth === 0) {
                    $before = $this->previousSignificant($tokens, $i);
                    if ($before !== null && $before->text === '&') {
                        $before = $this->previousSignificant($tokens, (int) $this->previousSignificantIndex($tokens, $i));
                    }

                    return $before !== null && in_array($before->id, [T_FUNCTION, T_FN, T_USE], true);
                }
            }
        }

        return false;
    }

    /**
     * Whether the whitespace immediately before the token holds a line break.
     *
     * @param array<PhpToken> $tokens
     */
    private function lineBreakBefore(array $tokens, int $index): bool
    {
        $before = $tokens[$index - 1] ?? null;

        return $before !== null && $this->isWhitespace($before) && str_contains($before->text, "\n");
    }

    /**
     * 5.1 to 5.4: when the parenthesized header of `if`, `elseif`, `while`, `do ... while`, `for` or `switch` is split
     * across lines, the first condition (expression) starts on the line after the opening parenthesis and, except
     * for the closing `while (...)` of a `do`, the closing parenthesis starts its line (it shares that line only with the
     * opening brace).
     *
     * @param array<PhpToken> $tokens
     * @return list<string>
     */
    private function splitHeader(array $tokens, int $keyword): array
    {
        $open = $this->nextSignificantIndex($tokens, $keyword);
        if ($open === null || $tokens[$open]->text !== '(') {
            return [];
        }
        $close = $this->matchingParenthesis($tokens, $open);
        if ($close === null) {
            return [];
        }

        $split = false;
        for ($i = $open + 1; $i < $close; ++$i) {
            if (str_contains($tokens[$i]->text, "\n")) {
                $split = true;
                break;
            }
        }
        if (!$split) {
            return [];
        }

        $name = strtolower($tokens[$keyword]->text);
        $line = $tokens[$keyword]->line;
        $violations = [];
        if (!$this->lineBreakAfter($tokens, $open)) {
            $violations[] = $line . ': 5 the first condition of a split ' . $name . ' header must start on the line after the opening parenthesis';
        }
        $after = $this->nextSignificant($tokens, $close);
        $isDoWhileTail = $tokens[$keyword]->id === T_WHILE && $after !== null && $after->text === ';';
        if (!$isDoWhileTail && !$this->lineBreakBefore($tokens, $close)) {
            $violations[] = $line . ': 5 the closing parenthesis of a split ' . $name . ' header must be on its own line, together with the opening brace';
        }

        return $violations;
    }

    /**
     * Index of the `)` that matches the `(` at the index, or null.
     *
     * @param array<PhpToken> $tokens
     */
    private function matchingParenthesis(array $tokens, int $open): ?int
    {
        $depth = 0;
        for ($i = $open; $i < count($tokens); ++$i) {
            if ($tokens[$i]->text === '(') {
                ++$depth;
            } elseif ($tokens[$i]->text === ')') {
                --$depth;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * Whether the whitespace immediately after the token holds a line break.
     *
     * @param array<PhpToken> $tokens
     */
    private function lineBreakAfter(array $tokens, int $index): bool
    {
        $after = $tokens[$index + 1] ?? null;

        return $after !== null && $this->isWhitespace($after) && str_contains($after->text, "\n");
    }

    /**
     * @param array<PhpToken> $tokens
     * @return list<string>
     */
    private function arrayBracket(array $tokens, int $index): array
    {
        $before = $tokens[$index - 1] ?? null;
        $after = $tokens[$index + 1] ?? null;
        if ($before === null || !$this->isWhitespace($before) || !str_contains($before->text, "\n")) {
            return [];
        }
        if ($after === null || !$this->isWhitespace($after) || !str_contains($after->text, "\n")) {
            return [];
        }
        $previous = $this->previousSignificant($tokens, $index);
        // An index access (`$a\n['k']`, `FOO\n['k']`, `$a->b\n['k']`, `foo()\n['k']`) is not an array literal.
        if ($previous === null || $this->endsOperand($previous)) {
            return [];
        }

        return [$tokens[$index]->line . ': 11 the opening bracket of a multiline array must not be on its own line'];
    }

    /**
     * @param array<PhpToken> $tokens
     * @return list<string>
     */
    private function switchBody(array $tokens, int $switch): array
    {
        $violations = [];
        // The block of this switch is the `{` that directly follows ITS OWN parenthesized header. In the alternative
        // syntax a `:` follows the header instead: the switch has no brace block (it is reported as alternative syntax)
        // and no later brace is ever taken for its body.
        $open = $this->blockOpenAfterHeader($tokens, $switch);
        if ($open === null) {
            return [];
        }
        $close = $this->matchingBrace($tokens, $open);
        $groupStart = null;
        $depth = 0;
        for ($i = $open + 1; $i < $close; ++$i) {
            $token = $tokens[$i];
            if ($token->text === '{' || $token->id === T_CURLY_OPEN || $token->id === T_DOLLAR_OPEN_CURLY_BRACES) {
                ++$depth;
            } elseif ($token->text === '}') {
                --$depth;
            }
            if ($depth !== 0 || ($token->id !== T_CASE && $token->id !== T_DEFAULT)) {
                continue;
            }
            if ($groupStart !== null) {
                $violations = [...$violations, ...$this->caseGroup($tokens, $groupStart, $i, false)];
            }
            $groupStart = $i;
        }
        if ($groupStart !== null) {
            $violations = [...$violations, ...$this->caseGroup($tokens, $groupStart, $close, true)];
        }

        return $violations;
    }

    /**
     * @param array<PhpToken> $tokens
     * @return list<string>
     */
    private function caseGroup(array $tokens, int $start, int $end, bool $isLastGroup): array
    {
        $label = null;
        $paren = 0;
        for ($i = $start + 1; $i < $end; ++$i) {
            if ($tokens[$i]->text === '(') {
                ++$paren;
            } elseif ($tokens[$i]->text === ')') {
                --$paren;
            } elseif ($paren === 0 && ($tokens[$i]->text === ':' || $tokens[$i]->text === ';')) {
                $label = $i;
                break;
            }
        }
        if ($label === null) {
            return [];
        }

        $violations = [];
        $first = $this->nextSignificantIndex($tokens, $label);
        if ($first !== null && $first < $end && $tokens[$first]->text === '{') {
            $violations[] = $tokens[$start]->line . ': 5.2 a case body must not be wrapped in {}';
        }

        $statements = [];
        $statementEnds = [];
        $statementStart = null;
        $depth = 0;
        for ($i = $label + 1; $i < $end; ++$i) {
            $token = $tokens[$i];
            if ($token->isIgnorable()) {
                continue;
            }
            $statementStart ??= $i;
            if ($token->text === '{' || $token->text === '(' || $token->text === '[') {
                ++$depth;
            } elseif ($token->text === '}' || $token->text === ')' || $token->text === ']') {
                --$depth;
            }
            if ($depth === 0 && ($token->text === ';' || $token->text === '}')) {
                $statements[] = $statementStart;
                $statementEnds[] = $i;
                $statementStart = null;
            }
        }
        $lastStatement = count($statements) - 1;
        if ($lastStatement >= 0 && !in_array(strtolower($tokens[$statements[$lastStatement]]->text), self::TERMINATORS, true)) {
            $documentedFallThrough = !$isLastGroup && $this->hasFallThroughComment($tokens, $statementEnds[$lastStatement], $end);
            if (!$documentedFallThrough) {
                $violations[] = $tokens[$start]->line . ': 5.2 every non-empty case must end with a terminating statement, or with a clear comment when it deliberately falls through to the next case';
            }
        }

        $condition = '';
        for ($i = $start + 1; $i < $label; ++$i) {
            $condition .= $tokens[$i]->text;
        }
        if (str_contains($condition, "\n") && !$this->wrappedMultilineCase($tokens, $start, $label)) {
            $violations[] = $tokens[$start]->line . ': 5.2 a multi-line case condition must be wrapped in parentheses closed on their own line';
        }

        return $violations;
    }

    /**
     * A non-empty case may continue into the next one only with a clear comment after its last
     * statement (3.1 section 5.2); the final case of a switch has nothing to fall into.
     *
     * @param array<PhpToken> $tokens
     */
    private function hasFallThroughComment(array $tokens, int $afterIndex, int $end): bool
    {
        for ($i = $afterIndex + 1; $i < $end; ++$i) {
            if (($tokens[$i]->id === T_COMMENT || $tokens[$i]->id === T_DOC_COMMENT) && preg_match(self::FALL_THROUGH_COMMENT, $tokens[$i]->text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @param array<PhpToken> $tokens */
    private function wrappedMultilineCase(array $tokens, int $start, int $label): bool
    {
        $first = $this->nextSignificant($tokens, $start);
        $last = $this->previousSignificant($tokens, $label);
        if ($first === null || $last === null || $first->text !== '(' || $last->text !== ')') {
            return false;
        }
        $beforeClose = $tokens[$label - 1] ?? null;
        $lastIndex = $this->previousSignificantIndex($tokens, $label);

        return $lastIndex !== null && $beforeClose !== null && str_contains($tokens[$lastIndex - 1]->text, "\n");
    }

    /** @param array<PhpToken> $tokens */
    private function isEnumDeclaration(array $tokens, int $index): bool
    {
        $next = $this->nextSignificant($tokens, $index);
        $before = $this->previousSignificant($tokens, $index);

        return $next !== null && $next->id === T_STRING && ($before === null || $before->id !== T_DOUBLE_COLON);
    }

    /**
     * @param array<PhpToken> $tokens
     * @return list<string>
     */
    private function enumMembers(array $tokens, int $enum): array
    {
        $open = $this->findBlockOpen($tokens, $enum);
        if ($open === null) {
            return [];
        }
        $close = $this->matchingBrace($tokens, $open);
        $violations = [];
        $depth = 0;
        for ($i = $open + 1; $i < $close; ++$i) {
            if ($tokens[$i]->text === '{') {
                ++$depth;
            } elseif ($tokens[$i]->text === '}') {
                --$depth;
            } elseif ($depth === 0 && $tokens[$i]->id === T_PROTECTED) {
                $violations[] = $tokens[$i]->line . ': 9 enum members must be public or private, never protected';
            } elseif ($depth === 0 && $tokens[$i]->id === T_CASE) {
                $name = $this->nextSignificant($tokens, $i);
                // Any identifier-like token is a case name, including a reserved word that PHP allows there.
                if ($name !== null && preg_match('/^[A-Za-z_\x80-\xff]/', $name->text) === 1 && preg_match(self::ENUM_CASE_NAME, $name->text) !== 1) {
                    $violations[] = $name->line . ': 9 enum case ' . $name->text . ' must use PascalCase (each word a capital letter followed by lower-case letters or digits; no capital-letter acronym, no separator)';
                }
            }
        }

        return $violations;
    }

    /** @param array<PhpToken> $tokens */
    private function findBodyOpen(array $tokens, int $function): ?int
    {
        $depth = 0;
        for ($i = $function + 1; $i < count($tokens); ++$i) {
            $text = $tokens[$i]->text;
            if ($text === '(') {
                ++$depth;
            } elseif ($text === ')') {
                --$depth;
            } elseif ($depth === 0 && $text === '{') {
                return $i;
            } elseif ($depth === 0 && ($text === ';' || $tokens[$i]->id === T_DOUBLE_ARROW)) {
                return null;
            }
        }

        return null;
    }

    /**
     * The `{` that directly follows the parenthesized header of the construct at `$keyword` (`switch (...) {`), or
     * null when the header is followed by anything else (the alternative syntax `:`).
     *
     * @param array<PhpToken> $tokens
     */
    private function blockOpenAfterHeader(array $tokens, int $keyword): ?int
    {
        $open = $this->nextSignificantIndex($tokens, $keyword);
        if ($open === null || $tokens[$open]->text !== '(') {
            return null;
        }
        $close = $this->matchingParenthesis($tokens, $open);
        if ($close === null) {
            return null;
        }
        $block = $this->nextSignificantIndex($tokens, $close);

        return $block !== null && $tokens[$block]->text === '{' ? $block : null;
    }

    /** @param array<PhpToken> $tokens */
    private function findBlockOpen(array $tokens, int $from): ?int
    {
        $depth = 0;
        for ($i = $from + 1; $i < count($tokens); ++$i) {
            $text = $tokens[$i]->text;
            if ($text === '(') {
                ++$depth;
            } elseif ($text === ')') {
                --$depth;
            } elseif ($depth === 0 && $text === '{') {
                return $i;
            }
        }

        return null;
    }

    /** @param array<PhpToken> $tokens */
    private function matchingBrace(array $tokens, int $open): int
    {
        $depth = 0;
        for ($i = $open; $i < count($tokens); ++$i) {
            $token = $tokens[$i];
            if ($token->text === '{' || $token->id === T_CURLY_OPEN || $token->id === T_DOLLAR_OPEN_CURLY_BRACES) {
                ++$depth;
            } elseif ($token->text === '}') {
                --$depth;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return count($tokens) - 1;
    }

    /** @param array<PhpToken> $tokens */
    private function isSingleSpaceBefore(array $tokens, int $open): bool
    {
        $before = $tokens[$open - 1] ?? null;

        return $before !== null && $before->text === ' ';
    }

    private function isWhitespace(?PhpToken $token): bool
    {
        return $token !== null && $token->id === T_WHITESPACE;
    }

    /** @param array<PhpToken> $tokens */
    private function nextSignificant(array $tokens, int $index): ?PhpToken
    {
        $next = $this->nextSignificantIndex($tokens, $index);

        return $next === null ? null : $tokens[$next];
    }

    /** @param array<PhpToken> $tokens */
    private function nextSignificantIndex(array $tokens, int $index): ?int
    {
        for ($i = $index + 1; $i < count($tokens); ++$i) {
            if (!$tokens[$i]->isIgnorable()) {
                return $i;
            }
        }

        return null;
    }

    /** @param array<PhpToken> $tokens */
    private function previousSignificant(array $tokens, int $index): ?PhpToken
    {
        $previous = $this->previousSignificantIndex($tokens, $index);

        return $previous === null ? null : $tokens[$previous];
    }

    /** @param array<PhpToken> $tokens */
    private function previousSignificantIndex(array $tokens, int $index): ?int
    {
        for ($i = $index - 1; $i >= 0; --$i) {
            if (!$tokens[$i]->isIgnorable()) {
                return $i;
            }
        }

        return null;
    }
}
