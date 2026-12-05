<?php

declare(strict_types=1);

// Static symbol guard: explicit PHP names only, not dynamic dependencies built from strings.
// src retains the canonical top-level and framework checks; Host symbols are forbidden in
// src, tests and examples using generic consumer fixture namespaces. Comments, DocBlocks and fixture strings are intentionally ignored.
// This does not replace the independent Composer Consumer Verification Harness.

$root = dirname(__DIR__);
$src = $root . '/src';

$allowedDirectories = ['Contract', 'Command', 'Criteria', 'DTO', 'Service', 'Repository', 'Adapter', 'Exception', 'Enum', 'ValueObject', 'Config', 'Factory', 'Builder', 'Mapper', 'Facade', 'Management', 'Consumer'];
$frameworkPrefixes = ['DI', 'Psr\\Http', 'Psr\\Container', 'Slim'];
$hostPrefixes = ['ExampleHost', 'Maatify\\ExampleKernel', 'Maatify\\ExampleBootstrap', 'Maatify\\ExampleAdapter', 'Tests'];
$violations = [];

foreach (new DirectoryIterator($src) as $entry) {
    if ($entry->isDot() || !$entry->isDir()) {
        continue;
    }
    if (!in_array($entry->getFilename(), $allowedDirectories, true)) {
        $violations[] = 'src/' . $entry->getFilename() . ': not a canonical responsibility directory';
    }
}

/**
 * Reads one normal/group import member. Function and constant aliases live in separate
 * PHP name tables, so only class/namespace imports can expand a qualified name's first part.
 *
 * @param list<PhpToken> $tokens
 * @return array{target: string, alias: string, kind: int, line: int}|null
 */
function importMember(array $tokens, string $prefix, int $kind): ?array
{
    $name = '';
    $alias = '';
    $afterAs = false;
    $line = 1;
    foreach ($tokens as $token) {
        if ($token->is([T_FUNCTION, T_CONST])) {
            $kind = $token->id;
        } elseif ($token->id === T_AS) {
            $afterAs = true;
        } elseif ($afterAs) {
            $alias .= $token->text;
        } else {
            if ($name === '') {
                $line = $token->line;
            }
            $name .= $token->text;
        }
    }
    if ($name === '') {
        return null;
    }
    $target = ltrim($prefix . $name, '\\');
    $parts = explode('\\', $target);

    return ['target' => $target, 'alias' => $alias === '' ? end($parts) : $alias, 'kind' => $kind, 'line' => $line];
}

/**
 * Splits imports at commas and group boundaries; comments and whitespace are already removed.
 *
 * @param list<PhpToken> $tokens
 * @return list<array{target: string, alias: string, kind: int, line: int}>
 */
function namespaceImports(array $tokens): array
{
    $imports = [];
    $member = [];
    $prefix = '';
    $kind = isset($tokens[0]) && $tokens[0]->is([T_FUNCTION, T_CONST]) ? $tokens[0]->id : 0;
    foreach ($tokens as $token) {
        if ($token->id === ord('{')) {
            $group = importMember($member, '', 0);
            $prefix = rtrim($group['target'] ?? '', '\\') . '\\';
            $kind = $group['kind'] ?? 0;
            $member = [];
        } elseif ($token->is([ord(','), ord('}'), ord(';'), T_CLOSE_TAG])) {
            $import = importMember($member, $prefix, $kind);
            if ($import !== null) {
                $imports[] = $import;
            }
            $member = [];
            if ($token->id === ord('}')) {
                $prefix = '';
                $kind = 0;
            }
        } else {
            $member[] = $token;
        }
    }

    return $imports;
}

/**
 * Resolves explicit qualified PHP names using namespace-scoped imports. Fully-qualified
 * and namespace-relative names bypass aliases. This is a bounded symbol guard, not a
 * dynamic dependency analyser; strings, comments and HTML never act as structural punctuation.
 * Nonempty namespace declarations are checked as explicit symbols too. Contextual tokenization
 * distinguishes member names from declarations; close tags terminate namespace/import statements.
 *
 * @return list<array{string, int}>
 */
function explicitSymbols(string $code): array
{
    $symbols = [];
    $tokens = array_values(array_filter(PhpToken::tokenize($code, TOKEN_PARSE), static fn(PhpToken $token): bool => !$token->isIgnorable()));
    $namespace = '';
    $aliases = [];
    $depth = 0;
    $namespaceDepth = 0;
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if ($token->id === T_NAMESPACE) {
            $namespace = '';
            $aliases = [];
            while (++$i < $count && !$tokens[$i]->is([ord(';'), ord('{'), T_CLOSE_TAG])) {
                $namespace .= $tokens[$i]->text;
            }
            if ($i < $count && $tokens[$i]->id === ord('{')) {
                $depth++;
            }
            $namespaceDepth = $depth;
            if ($namespace !== '') {
                $symbols[] = [$namespace, $token->line];
            }
        } elseif ($token->id === T_USE && $depth === $namespaceDepth && ($tokens[$i + 1]->id ?? null) !== ord('(')) {
            // A namespace-level import, not a trait use or closure capture.
            $importTokens = [];
            while (++$i < $count) {
                $importTokens[] = $tokens[$i];
                if ($tokens[$i]->is([ord(';'), T_CLOSE_TAG])) {
                    break;
                }
            }
            foreach (namespaceImports($importTokens) as $import) {
                $symbols[] = [$import['target'], $import['line']];
                if ($import['kind'] === 0) {
                    $aliases[strtolower($import['alias'])] = $import['target'];
                }
            }
        } elseif ($token->is([ord('{'), T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
            $depth++;
        } elseif ($token->id === ord('}')) {
            if ($depth === $namespaceDepth) {
                $namespace = '';
                $aliases = [];
                $namespaceDepth = 0;
            }
            $depth--;
        } elseif ($token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE])) {
            $name = $token->text;
            if ($token->id === T_NAME_FULLY_QUALIFIED) {
                $name = ltrim($name, '\\');
            } elseif ($token->id === T_NAME_RELATIVE) {
                $name = ltrim($namespace . '\\' . substr($name, strlen('namespace\\')), '\\');
            } else {
                $parts = explode('\\', $name, 2);
                $imported = $aliases[strtolower($parts[0])] ?? null;
                $name = $imported === null
                    ? ltrim($namespace . '\\' . $name, '\\')
                    : $imported . '\\' . $parts[1];
            }
            $symbols[] = [$name, $token->line];
        }
    }

    return $symbols;
}

foreach (['src', 'tests', 'examples'] as $directory) {
    if (!is_dir($root . '/' . $directory)) {
        continue;
    }
    $prefixes = $directory === 'src' ? [...$frameworkPrefixes, ...$hostPrefixes] : $hostPrefixes;
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $code = file_get_contents($file->getPathname());
        if ($code === false) {
            fwrite(STDERR, 'Cannot read ' . $file->getPathname() . PHP_EOL);
            exit(1);
        }
        try {
            $symbols = explicitSymbols($code);
        } catch (ParseError $error) {
            $violations[] = substr($file->getPathname(), strlen($root) + 1) . ': invalid PHP: ' . $error->getMessage();
            continue;
        }
        foreach ($symbols as [$name, $line]) {
            foreach ($prefixes as $prefix) {
                if (strcasecmp($name, $prefix) === 0 || str_starts_with(strtolower($name), strtolower($prefix) . '\\')) {
                    $violations[] = substr($file->getPathname(), strlen($root) + 1) . ':' . $line . ': references ' . $prefix . '\\*';
                }
            }
        }
    }
}

foreach ($violations as $violation) {
    fwrite(STDERR, $violation . PHP_EOL);
}
exit($violations === [] ? 0 : 1);
