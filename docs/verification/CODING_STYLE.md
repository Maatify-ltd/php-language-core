# Coding Style Verification

The package follows **PHP-FIG PER Coding Style 3.1** (`std-php-coding-style`, see the
[standards manifest](../php-engineering-standards/STANDARDS_MANIFEST.md)). Verification is
repository-owned, non-mutating and deterministic:

```bash
composer format:check    # PER-CS 3.1 delta verifier + php-cs-fixer dry run
composer test:tooling    # conforming / non-conforming fixtures through the same two programs
composer format          # applies the php-cs-fixer part (mutating; never run by a gate)
```

`composer check:static` runs both `format:check` and `test:tooling`, so the package CI `quality` job and
the lowest-dependencies leg apply them.

## Verification surface

PHP-CS-Fixer does not yet ship a PER Coding Style 3.1 rule set; its newest is `@PER-CS3x0`
(PER Coding Style 3.0). The two programs together cover the complete 3.1 baseline:

| Obligation | Verified by |
|---|---|
| Every PER Coding Style 3.0 rule | php-cs-fixer, `@PER-CS3x0` in [`.php-cs-fixer.php`](../../.php-cs-fixer.php), with no rule disabled or overridden (so no inherited coverage is removed) |
| 3.1 §4.7 `clone()` called with parentheses (**SHOULD**) | [`scripts/lib/PerCs31Verifier.php`](../../scripts/lib/PerCs31Verifier.php), as an **advisory** only: printed by `composer format:check`, never failing, because the rule is a recommendation and not a MUST |
| 3.1 §5.2 `case` body not wrapped in `{}`; every non-empty `case` terminated, except a non-final `case` that deliberately falls through and says so with a clear comment ("No break", "Deliberate fall-through", "falls through", ...); multi-line `case` condition wrapped in parentheses | `PerCs31Verifier` |
| 3.1 §6.2 pipe operator `\|>` surrounded by spaces; §6.4 a split chain keeps `\|>` at the beginning of each continuation line, and every continuation line is indented relative to the first line of the statement | `PerCs31Verifier`, for both tokenizations: the single `T_PIPE` token of PHP 8.5 and the `\|` followed by `>` of PHP 8.4 |
| 3.1 §7 empty closure body written `{}` on the same line | `PerCs31Verifier` |
| 3.1 §8 anonymous class with attributes: the first attribute starts on the line after `new`; every attribute line is indented once (4 spaces) deeper than the line that contains `new`; the declaration after the final attribute starts on a new line with the same indentation as the attributes | `PerCs31Verifier` |
| 3.1 §9 enum members public or private, never protected; enum case names PascalCase under the **strict reading** (each word a capital letter followed by lower-case letters or digits; an acronym is not written in capitals: `Ltr`, not `LTR`; no separator) | `PerCs31Verifier` |
| 3.1 §6.4 a split ternary occupies three lines, never two (`?` and `:` each begin their own continuation line, indented; no operator ends a line; `?:` is one operator on one continuation line) | `PerCs31Verifier` (php-cs-fixer's `@PER-CS3x0` was run on two-line ternaries and accepts them, so it does not cover this clause) |
| 3.1 §11 opening bracket of a multiline array not on its own line | `PerCs31Verifier` |

Scope of both programs: the package-owned PHP files `src`, `tests`, `scripts` and `.php-cs-fixer.php`
(the verifier also reads `examples` when that directory exists). `vendor` is never read. The fixtures live
in `tests/Fixtures/CodingStyle` as `.fixture` files, so the gate never reads a deliberately non-conforming
fixture as code.

## Clause audit of the delta rules against the PER Coding Style 3.1 text

Each rule the verifier implements, read against the published clause (section numbers as in the 3.1 document;
RFC 2119 level in brackets), with what the verifier enforces and what it does not. What is not enforced here is
either owned by php-cs-fixer's `@PER-CS3x0` (a 3.0 rule) or a documented limit; nothing is dropped silently.

| Clause | Enforced by `PerCs31Verifier` | Not enforced by the verifier (owner or limit) |
|---|---|---|
| §4.7 `clone()` called with parentheses [SHOULD] | `clone` not followed by `(` is an advisory (never fails) | `clone` with its optional second argument form is accepted as written |
| §5.2 `switch`: `case` body not wrapped in `{}` [MUST] | a `{` as the first token of a case body | – |
| §5.2 non-empty `case` ends with `break`/`return`/`continue`/`throw`/`goto`/`exit`/`die`, or a clear comment when it deliberately continues [MUST] | the last statement of a non-empty case group must be a terminator, or (non-final group) be followed by a comment that matches a fall-through phrase ("No break", "falls through", "deliberate", "intentional", ...) | whether the comment is *clear* is judged by the phrase list only (a limit); a terminator nested inside an `if` is not a terminator of the case |
| §5.2 a multi-line `case` condition is wrapped in parentheses, `)` and `:` together on their own line [MUST] | the condition is `(`...`)` and the `)` starts its line | the `case` line shape (`case`, one space, condition, `:`) and `default:` spacing are php-cs-fixer's (3.0) |
| §6.2 pipe operator `\|>` surrounded by spaces [MUST] | both tokenizations (PHP 8.4 `\|` + `>`, PHP 8.5 `T_PIPE`) | other binary operators: php-cs-fixer (3.0) |
| §6.4 operator at the start of the continuation line; the continuation is indented [MUST] | `\|>` ending a line, or a continuation not indented deeper than the statement's first line; **ternary**: `?` and `:` each at the start of their own continuation line (three lines, never two), no ternary operator ending a line, the continuation lines indented, `?:` as one operator on one continuation line | the same placement for other operators is php-cs-fixer's (3.0); ternaries are recognised by the token before the `?` (a nullable type, `?->` and `??` are not ternaries) and matched to their `:` at the same nesting depth, so an unparenthesized chain of ternaries is outside what PHP 8 allows and is not modelled |
| §7 empty closure body written `{}` on the same line, after a space [MUST] | `function (...) {}` closures | the SHOULD to replace an empty closure with an arrow function is not checked; empty method and function bodies are php-cs-fixer's (3.0) |
| §8 anonymous class attributes [MUST] | see the §8 row above (first attribute on the next line; indented once; declaration after the last attribute on a new line at the same indentation; each further group that starts a line is indented like the first) | an attribute group that follows another on the same line is not judged (§12.3 placement is not verified); the empty `()` after `class` when there are no constructor arguments, and the brace position of an anonymous class, are php-cs-fixer's (3.0) |
| §9 enum members public or private, never protected; enum case declarations PascalCase [MUST] | the `protected` modifier at the top level of an enum body; every case name must match a capital letter followed by lower-case letters or digits, repeated (strict reading, DEC-007: `Ltr` accepted, `LTR` and `HTTPOk` rejected; `Level2` and `V2` accepted) | enum constant naming (PascalCase / UPPER_CASE) is not checked; the strict reading is the Owner's decision (DEC-007): the PER text gives no acronym rule, so the verifier states the reading instead of leaving it implicit |
| §11 a multiline array's opening bracket is not on its own line [MUST] | a `[` alone on its line that opens an array literal (not an index access) | short array syntax and trailing commas: php-cs-fixer (3.0) |
| §12 attributes (placement, grouping) | only inside anonymous classes (§8) | attribute placement before classes, methods, properties and parameters: php-cs-fixer's `@PER-CS3x0` (3.0 attribute rules) |

Where the table names php-cs-fixer as the owner of a clause it relies on the `@PER-CS3x0` rule set; this package demonstrates the composition on fixtures (below) but does not re-prove every individual php-cs-fixer rule.

The conforming fixtures were re-read line by line against these clauses (the audit found one non-conforming
"conforming" fixture: its anonymous class declared the attribute and `class` at the indentation of the `new`
line, which §8 does not allow; both the verifier and the fixture were fixed in the same change). A later review
found two clauses no program applied (§6.4 three-line ternaries and §9 PascalCase case names): php-cs-fixer was
run on two-line ternaries to prove it does not reject them, and both clauses are now verifier rules with fixtures.

## Control structures (PER 3.1 section 5): every MUST and who applies it

Section 5 (and 5.1 to 5.4) states the rules below; sections 5.5 (`foreach`), 5.6 (`try`/`catch`/`finally`) and the
`match` example state no normative sentence of their own beyond the introductory ones. For each MUST, either a
php-cs-fixer rule of `@PER-CS3x0` rejects a violation (**proven by running the package configuration on a violating
snippet**: exit status 8) or a verifier rule does; nothing is left as a "known limit". Every verifier rule has
fixtures through the composed command and Unit cases.

| Clause (RFC 2119) | Applied by | Evidence |
|---|---|---|
| §5 one space after the keyword; no space after `(` or before `)`; one space between `)` and `{` [MUST] | php-cs-fixer (`single_space_around_construct`, `spaces_inside_parentheses`, `control_structure_braces`, `braces_position`) | violating snippets `if(`, `if ( $a)`, `if ($a )`, `if ($a){`, `if ($a)  {` all exit 8 |
| §5 the body is indented once; starts on the line after `{`; `}` on the line after the body [MUST] | php-cs-fixer (`statement_indentation`, `control_structure_braces`, `no_multiple_statements_per_line`) | body not indented, indented twice, on the brace line, closing brace on the body line: exit 8 |
| §5 the body of each structure is enclosed by braces [MUST] | php-cs-fixer for a missing body brace (`control_structure_braces`: `if`, `foreach`, `while`, `for` without braces exit 8); **verifier** for the alternative (colon) syntax (`endif`, `endfor`, `endforeach`, `endwhile`, `endswitch`, `enddeclare`), which `@PER-CS3x0` does not reject (`no_alternative_syntax` is not part of the set; the six alternative forms exit 0) | verifier rule `5 alternative control-structure syntax is not allowed`, one violation per structure, from the `end...` tokens that exist only in that syntax |
| §5.1 `elseif` instead of `else if` [SHOULD] | php-cs-fixer (`elseif`) | `else if` exits 8 |
| §5.1 to §5.4 a split header: the first condition starts on the next line [MUST] (`if`, `elseif`, `switch`, `while`, `do ... while`, `for`) | **verifier** (`5 the first condition of a split ... header must start on the line after the opening parenthesis`); php-cs-fixer exits 0 on a first condition on the header line | fixtures and Unit cases for `if`, `elseif`, `while`, `for`, `switch`, `do ... while` |
| §5.1 to §5.4 a split header: the closing parenthesis and the opening brace sit together on their own line [MUST] (`if`, `elseif`, `switch`, `while`, `for`; the text states no such sentence for the tail of `do ... while`) | php-cs-fixer for a `)` on its own line apart from the `{` (`control_structure_braces`/`braces_position`: exit 8); **verifier** for a `)` that follows the last condition on its line (`5 the closing parenthesis of a split ... header must be on its own line`), which php-cs-fixer accepts (exit 0) | fixtures and Unit cases for `if`, `elseif`, `while`, `switch` |
| §5.1 to §5.3 boolean operators between conditions are at the beginning of the line [MUST] | php-cs-fixer (`operator_linebreak`, position beginning) | operators at the end of the line in `if`, `while` and `do ... while` headers: exit 8 |
| §5.2 `case` and `default` indented once from `switch`; a `case` body indented once from `case` [MUST] | php-cs-fixer (`statement_indentation`) | `case` not indented, body not indented, `default` not indented: exit 8 |
| §5.2 a `case` line holds only `case`, one space, the condition and `:`; `default` is followed by `:` with no space [MUST] | php-cs-fixer (`switch_case_space`) | `case 0 :`, `case  0:`, `default :`: exit 8 |
| §5.2 a multi-line `case` condition is wrapped in parentheses, `(` on the `case` line; the last line holds only `):` with no space [MUST] | **verifier** for the missing parentheses and the `)` not on its own line (`5.2 a multi-line case condition must be wrapped in parentheses closed on their own line`); php-cs-fixer for a space between `)` and `:` (exit 8) | fixtures and Unit cases |
| §5.2 a non-empty `case` that falls through carries a clear comment [MUST]; every other non-empty `case` ends with `break`, `return` or similar, even the last [MUST] | **verifier** (`5.2 every non-empty case must end with a terminating statement, or with a clear comment ...`); php-cs-fixer (`no_break_comment`) also rewrites an unterminated `case` (exit 8) | fixtures and Unit cases; "clear" is judged by a phrase list (a documented property of the comment, not a missed MUST) |
| §5.2 a `case` body is not wrapped in `{}` [MUST NOT] | **verifier** (`5.2 a case body must not be wrapped in {}`); php-cs-fixer exits 0 on it | fixture and Unit cases |
| §5.2 `match` | no normative sentence in section 5 (the trailing comma of a multiline list is §2.6, php-cs-fixer `trailing_comma_in_multiline`) | – |
| §5.4 `for`: boolean-operator and condition rules | the text states none beyond the split-header rules above | – |

Not asked by any MUST of section 5 and therefore not verified: the `do ... while` closing `);` placement, the
`foreach` and `try` layouts beyond the introductory rules.

## Verifier heuristics and their assumptions

The verifier works on PHP tokens, not on a syntax tree, so each rule rests on a small piece of structural reasoning.
A review found that one of them (which `?` is a ternary) listed the token kinds that may end a condition, so a
condition ending in any other kind (`$i++`, `__LINE__`, `namespace\FOO`, ...) silently skipped the rule. Every
heuristic was then audited for the same weakness. Each is listed with what it assumes, the counter-example test that
guards it (`tests/Unit/Tooling/PerCs31VerifierTest.php`, `PerCs31VerifierClassificationTest.php`) and what stays a limit.

| Heuristic | Assumption (and its shape) | Guard | Remaining limit |
|---|---|---|---|
| Which `?` is a ternary (§6.4) | **Deny-list** of the places a lone `?` is a nullable type, closed by the PHP grammar: after `(`, `,`, `:` (return type), a type modifier (`public`, `protected`, `private`, `static`, `readonly`, `var`, `const`, `final`, `abstract`, the `(set)` forms) or the `]` closing an attribute. Everything else is a ternary, whatever token ends the condition (the lexer already separates `??`, `??=`, `?->`, `?>`) | A data-driven test over the real tokenizer: every nullable-type position of the grammar must not be a ternary; 35 condition-end families (variables, names of every kind, literals, magic constants, `++`/`--`, calls, indexes, casts, backticks, heredocs, ...) must be, each with a rejected two-line form and an accepted three-line form; composed-command fixtures for the same | A grammar position added by a later PHP version needs adding to the deny-list; the test fails loudly for a nullable marker it would misread |
| Which `:` closes a ternary (§6.4) | The first `:` at the same bracket depth after the `?`, skipping nested ternaries and the `:` that introduces a closure or arrow-function return type (`)` of `function (...)`, `fn (...)` or `use (...)`) | Return-type colons inside a branch are tested | An unparenthesized chain of ternaries is not valid PHP 8 and is not modelled |
| Pipe operator `\|>` (§6.2, §6.4) | PHP 8.4 tokenizes it as `\|` followed by `>`, PHP 8.5 as one token; both forms are matched | Tested with the real tokenizer on 8.5 and simulated token streams everywhere | `\|` immediately followed by `>` is taken for the operator (nothing else in valid PHP produces that pair) |
| First line of a statement (pipe and ternary indentation) | The statement starts after the previous `;`, `{`, `}` or the open tag | Pipe and ternary indentation cases | A statement that contains a closure or a match block uses the line after the last `}` as its start; the continuation-indentation check can then be looser or stricter than the statement's own first line |
| `[` of an array literal versus an index (§11) | An index follows an operand: **the set of operand-ending tokens** (variables, every kind of name, literals, magic constants, `++`/`--`, `)`, `]`, `}`, quotes, backtick) means the `[` is an index; otherwise it opens an array. This is an allow-list, kept in one place (`OPERAND_ENDS`) | Index access continued on the next line after a constant, a property, a class constant, a string and a call is accepted | A new operand-ending token kind would be read as the start of an array literal and could be flagged wrongly (a false positive, never a missed array) |
| Empty closure (§7) | A closure is `function` (optionally `function &`) followed directly by a parameter list; a named function has a name there. The body is the first `{` at parenthesis depth 0 after the signature | An empty body of a named by-reference function is not a closure; an empty by-reference closure on two lines is rejected | Arrow functions (`fn`) are not checked (the SHOULD to prefer them is not verified) |
| Anonymous class attributes (§8) | The attributes, if any, are the first significant tokens after `new` | The §8 cases above, and a plain `new Foo()` is untouched | An attribute group that follows another group on the same line is not judged |
| `switch` (§5.2) | The block of a `switch` is the `{` that directly follows ITS OWN parenthesized header (the header is skipped by matching parentheses); the cases are the `case`/`default` tokens at brace depth 0 of that block. A `switch` written in the alternative syntax (`switch (...):`) has no brace block: it is rejected by the alternative-syntax rule (§5) and no later brace is ever taken for its body | An alternative `switch` before a braced `switch` yields exactly the one alternative-syntax violation and the braced switch is analysed once with its own cases (Unit tests and a composed-command fixture) | – |
| A `case` ends with a terminator (§5.2) | The last statement of the group (statements end at `;` or at a closing `}`) is `break`/`return`/`continue`/`throw`/`goto`/`exit`/`die`, or a clear fall-through comment follows | Terminated, unterminated and commented cases | A terminator nested inside an `if` does not count; "clear" is judged by a phrase list |
| `enum` declaration and case names (§9) | `enum` followed by an identifier and not preceded by `::` opens an enum; `case` tokens at brace depth 0 of its body are cases, and any identifier-like token after `case` (including a reserved word) is the name | A class constant named `enum`, a function named `enum`, a `switch` `case` inside an enum method and a reserved-word case name | – |

## Evidence that the composition accepts and rejects (Standard §5, Composite Verification Coverage)

- `tests/Unit/Tooling/PerCs31VerifierTest.php` (also run by the Host Unit suite): every delta detected,
  compliant code accepted; the single-token pipe form is exercised with simulated token streams on every
  PHP version and with the real tokenizer when the suite runs on PHP 8.5 or later, which the standalone CI
  matrix does.
- `tests/Tooling/CodingStyleCompositeTest.php` (`composer test:tooling`): the REAL composed command, `composer run-script
  format:check`, with the package's own `composer.json` scripts and `.php-cs-fixer.php` unchanged, in a temporary root
  that links the package `vendor/` and holds one fixture as `src/Fixture.php`:
  - **six conforming fixtures** pass the whole command (verifier first, then php-cs-fixer): one written conformingly
    with the constructs the delta rules interpret; one with anonymous classes with one and two attributes in the §8
    form; one with one-line, three-line and short ternaries, nullable types and PascalCase enum cases; one with
    three-line ternaries after `++`, `--`, `__LINE__`, `__FILE__` and a namespace-relative name beside every
    nullable-type position; one with braced `if`/`elseif`/`else`, `foreach`, `while`, `do ... while`, `for` and
    `switch`, including headers split as §5 shows; one whose comments and strings (including Unicode text) only
    *look like* violations (`case 3: {`, `|>`, an empty-closure and a bracket-on-its-own-line text) and must not be
    flagged;
  - **31 non-conforming fixtures** fail the composed command at the verifier step (exit status 1, a `file:line`
    message) and php-cs-fixer is never reached: 30 are cases of the data provider of `CodingStyleCompositeTest`
    (a braced `case` body, a `case` without a terminator, an empty closure body on two lines, a multiline array
    bracket on its own line, four anonymous-class attribute faults, ternary faults (three layouts and five two-line
    ternaries after `++`, `--`, `__LINE__`, `__FILE__` and a namespace-relative name), enum case names (upper snake
    case, camel case, an acronym), the alternative syntax of `switch`, `if`, `foreach`, `while` and `for`, and six
    split-header faults of `if`, `while`, `for`, `switch` and `do ... while`) and one is the alternative `switch`
    followed by a braced `switch`, which must report exactly the one alternative-syntax violation (the braced
    switch's conforming cases are neither skipped nor reported);
  - one fixture that violates only a PER Coding Style 3.0 rule passes the verifier step and fails the composed
    command at php-cs-fixer (exit status 8), 32 non-conforming fixture files in all;
  - negative controls of the composition itself: with the verifier step replaced by a no-op, the braced-`case`
    violation is accepted by what remains (php-cs-fixer does not own that rule), and a first step that fails with
    status 3 stops the composition before php-cs-fixer runs, so a broken order, a missing verifier step or a failing
    step that does not stop the command would be caught;
  - the test also asserts the `format:check` entry of `composer.json` is exactly the two programs.
- Comment- and string-interpreting rules (Standard v1.0.2 §5: "where a rule interprets comments, Unicode or quoting
  cases may be included"): the verifier's `case`, closure and array rules read tokens, so the comments-and-strings
  fixture above (with Unicode) is their fixture; the verifier's Unit test also holds token-level cases.

## Known limits

- **php-cs-fixer and a compound attribute on an anonymous class.** For `new` followed by a compound attribute group
  such as `#[First, Second]` and the declaration on the next line, php-cs-fixer 3.95's `@PER-CS3x0` rewrites the
  source (it adds `()` to `First` and moves the declaration back to the indentation of the `new` line), which
  contradicts the §8 sentence that the declaration keeps the indentation of the attributes. The verifier accepts the
  §8 form (Unit-tested), but php-cs-fixer does not, so such code cannot pass the composed command; the package has no
  such code and the composite fixtures therefore use single and separately-placed attributes only. Per the Standard
  (§5, tool limitation), this Standard stays authoritative; the source shape to use in the package is the
  one-attribute-group-per-line form.

- The §6.4 indentation check compares the continuation line with the first line of the
  statement; it does not model every possible way of writing a statement that contains a pipe
  chain inside another expression.
- Findings carry the RFC 2119 level of the PER rule: MUST rules fail the gate, SHOULD
  recommendations (§4.7 `clone()`) are advisories only.
- The package verifier is a copy of the verifier from a sibling consumer settings module that has since gained the §6.4 ternary, §8 and §9 rules; the sibling copy is not changed by this package (its own enums would fail the strict §9 reading, which is why the rules are not backported here).
- The composite fixtures prove the rules the fixtures exercise; they are representative, not an
  exhaustive proof of every PER Coding Style 3.1 sentence.
- When php-cs-fixer adds a PER Coding Style 3.1 rule set, replace `@PER-CS3x0` with it and
  remove the corresponding checks from the verifier.
