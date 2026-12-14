<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Schema;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Schema file contract of LanguageCore (Package Building §6), checked without a database (Unit): the Package owns
 * exactly two `maa_language_core_` tables, each with `PRIMARY KEY (id)`, a COMMENT on every column, the policies in
 * the SQL header and no reference to a Host table, and its SQL never touches an unprefixed table. This test reads the
 * schema file only. `SchemaAppliedToDatabaseIntegrationTest` separately applies it to a real MySQL/MariaDB database
 * and reads `information_schema` to verify the resulting columns, collation, primary/unique keys, foreign keys and
 * ON DELETE actions. The Host half of the former single test (no Host SQL names a legacy table)
 * stays in `tests/admin/Unit/LanguageCore/LanguageCoreSchemaContractTest`.
 */
final class SchemaFileContractTest extends TestCase
{
    private const SCHEMA = 'schema/schema.language_core.sql';
    private const TABLES = ['maa_language_core_languages', 'maa_language_core_language_settings'];

    public function test_the_schema_file_is_named_after_the_package_and_is_the_only_one(): void
    {
        $files = array_map('basename', glob(self::root() . '/schema/*') ?: []);

        self::assertSame(['schema.language_core.sql'], $files);
    }

    public function test_the_package_owns_exactly_the_two_prefixed_tables(): void
    {
        preg_match_all('/^CREATE TABLE (\w+) \(/m', $this->schema(), $matches);

        self::assertSame(self::TABLES, $matches[1]);
        preg_match_all('/^DROP TABLE IF EXISTS (\w+);/m', $this->schema(), $drops);
        self::assertEqualsCanonicalizing(self::TABLES, $drops[1]);
    }

    public function test_every_table_has_primary_key_id_and_unique_identities(): void
    {
        foreach ($this->tableBodies() as $table => $body) {
            self::assertStringContainsString('PRIMARY KEY (id)', $body, $table . ' needs PRIMARY KEY (id)');
            self::assertMatchesRegularExpression('/^    id INT UNSIGNED NOT NULL AUTO_INCREMENT$/m', $body, $table . ' id column');
        }

        $bodies = $this->tableBodies();
        self::assertStringContainsString('UNIQUE KEY uq_maa_language_core_languages_code (code)', $bodies['maa_language_core_languages']);
        self::assertStringContainsString('UNIQUE KEY uq_maa_language_core_language_settings_language (language_id)', $bodies['maa_language_core_language_settings']);
    }

    /** `UNIQUE (language_id)` allows at most one settings row; it does not require one (issue #4). */
    public function test_the_settings_language_id_comment_says_at_most_one_settings_row(): void
    {
        $schema = (string) file_get_contents(self::root() . '/schema/schema.language_core.sql');

        self::assertStringContainsString(
            "COMMENT 'Owning language (maa_language_core_languages.id); at most one settings row per language'",
            $this->tableBodies()['maa_language_core_language_settings'],
        );
        self::assertStringContainsString("at most one settings row\n *   per language", $schema, 'the header states the uniqueness rule as at most one');
        self::assertDoesNotMatchRegularExpression('/exactly\s+one\s+settings\s+row/i', $schema);
    }

    public function test_every_column_has_a_comment_and_every_key_a_prefixed_name(): void
    {
        foreach ($this->tableBodies() as $table => $body) {
            $columns = 0;
            foreach (preg_split('/\n(?=    \w)/', $body) ?: [] as $definition) {
                $definition = trim($definition);
                if ($definition === '') {
                    continue;
                }
                if (preg_match('/^(PRIMARY KEY|UNIQUE KEY|KEY|CONSTRAINT) /', $definition) === 1) {
                    if (preg_match('/^(UNIQUE KEY|KEY|CONSTRAINT) (\w+)/', $definition, $name) === 1) {
                        self::assertStringStartsWith('maa_language_core_', preg_replace('/^(uq|idx|fk)_/', '', $name[2]) ?? '', $table . ': ' . $name[2]);
                    }
                    continue;
                }
                $columns++;
                self::assertMatchesRegularExpression("/\\bCOMMENT '[^']{8,}'/", $definition, $table . ': a column without a meaningful COMMENT: ' . $definition);
            }
            self::assertGreaterThanOrEqual(5, $columns, $table);
        }
    }

    public function test_the_header_documents_every_policy(): void
    {
        $header = substr($this->schema(), 0, (int) strpos($this->schema(), 'SET FOREIGN_KEY_CHECKS=0'));

        foreach (['Primary key:', 'Soft delete:', 'Display order:', 'Uniqueness:', 'Foreign keys', 'No FK and no JOIN to a Host table', 'Charset/collation:', 'Install:'] as $policy) {
            self::assertStringContainsString($policy, $header, 'the SQL header must document: ' . $policy);
        }
    }

    public function test_the_schema_references_only_its_own_tables(): void
    {
        preg_match_all('/REFERENCES\s+(\w+)/', $this->schema(), $matches);

        self::assertNotSame([], $matches[1]);
        foreach ($matches[1] as $referenced) {
            self::assertContains($referenced, self::TABLES, 'FK to a table outside the Package: ' . $referenced);
        }
    }

    public function test_the_package_sql_touches_only_prefixed_tables(): void
    {
        $scanned = 0;
        foreach ($this->files(self::root() . '/src', ['php']) as $file) {
            $scanned++;
            foreach (self::referencedTables(self::withoutComments((string) file_get_contents($file))) as $table) {
                self::assertStringStartsWith('maa_language_core_', $table, $file . ' touches a table outside the Package namespace');
            }
        }

        self::assertGreaterThan(10, $scanned);
    }

    public function test_json_table_function_is_not_a_table_but_real_unprefixed_tables_remain_visible(): void
    {
        self::assertSame(['maa_language_core_languages', 'admin_users', 'JSON_TABLE', 'JSON_TABLE', 'JSON_TABLE'], self::referencedTables(
            "SELECT * FROM maa_language_core_languages WHERE id IN (SELECT id FROM JSON_TABLE(:ids_json, '$[*]' COLUMNS (id BIGINT PATH '$')) AS ids_filter) JOIN admin_users ON 1=1; SELECT * FROM JSON_TABLE; SELECT * FROM `JSON_TABLE` (id); INSERT INTO JSON_TABLE (id) VALUES (1)",
        ));
    }

    /**
     * SQL JSON_TABLE is a table-valued function only after FROM/JOIN, unquoted and followed by its argument list.
     * @return list<string>
     */
    private static function referencedTables(string $source): array
    {
        preg_match_all('/\b(FROM|JOIN|INTO|(?<!KEY )UPDATE|TABLE)\s+(`?)(\w+)\2(\s*\()?/', $source, $matches, PREG_SET_ORDER);
        $tables = [];
        foreach ($matches as $match) {
            if (in_array($match[1], ['FROM', 'JOIN'], true) && $match[2] === '' && $match[3] === 'JSON_TABLE' && isset($match[4])) {
                continue;
            }
            $tables[] = $match[3];
        }
        return $tables;
    }

    public function test_the_ordering_config_names_the_prefixed_settings_table(): void
    {
        $source = (string) file_get_contents(self::root() . '/src/Repository/Pdo/PdoLanguageSettingsRepository.php');

        self::assertStringContainsString("table: 'maa_language_core_language_settings'", $source);
        self::assertStringContainsString("idColumn: 'language_id'", $source);
    }

    /**
     * Drops whole-line comments (`*`, `/*`, `//`, `--`, `#`): prose may mention a table, only code and SQL access one.
     */
    private static function withoutComments(string $content): string
    {
        return (string) preg_replace('~^\s*(?:\*|/\*|//|--|#).*$~m', '', $content);
    }

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function schema(): string
    {
        $sql = file_get_contents(self::root() . '/' . self::SCHEMA);
        self::assertIsString($sql);

        return $sql;
    }

    /**
     * @return array<string, string> table => the text between the parentheses of its CREATE TABLE
     */
    private function tableBodies(): array
    {
        preg_match_all('/^CREATE TABLE (\w+) \((.*?)\n\) ENGINE/ms', $this->schema(), $matches, PREG_SET_ORDER);
        $bodies = [];
        foreach ($matches as $match) {
            $bodies[$match[1]] = $match[2];
        }
        self::assertSame(self::TABLES, array_keys($bodies));

        return $bodies;
    }

    /**
     * @param list<string> $extensions
     * @return iterable<string>
     */
    private function files(string $directory, array $extensions): iterable
    {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }
            if ($file->isFile() && in_array($file->getExtension(), $extensions, true) && !str_contains($file->getPathname(), '/vendor/') && !str_contains($file->getPathname(), '/node_modules/')) {
                yield $file->getPathname();
            }
        }
    }
}
