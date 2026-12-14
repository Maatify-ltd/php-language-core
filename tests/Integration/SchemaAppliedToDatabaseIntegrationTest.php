<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use PDO;
use PDOException;

/**
 * `schema/schema.language_core.sql` applied to a fresh MariaDB or MySQL (the engine of the run: see
 * `compose.integration.yaml`), read back from `information_schema` (Integration): the tables, columns, defaults, keys,
 * foreign keys with their ON DELETE rules, the character set and collation, the constraints the data must obey, and
 * the re-application of the file. The two engines spell some values differently (`int(10) unsigned` / `int unsigned`,
 * `current_timestamp()` / `CURRENT_TIMESTAMP`, a quoted or bare enum default, `NULL` as text or as null); the test
 * compares the normalized form, so the same assertions hold on both. The file text itself is checked without a database
 * by `Unit/Schema/SchemaFileContractTest`.
 */
final class SchemaAppliedToDatabaseIntegrationTest extends MariaDbTestCase
{
    private PDO $meta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->meta = IntegrationDatabase::informationSchema();
    }

    public function test_the_schema_creates_exactly_the_two_package_tables_as_innodb_utf8mb4_unicode_ci(): void
    {
        $tables = $this->metaRows("SELECT TABLE_NAME, ENGINE, TABLE_COLLATION, TABLE_COMMENT, TABLE_TYPE FROM TABLES WHERE TABLE_SCHEMA = :schema ORDER BY TABLE_NAME");

        $names = array_map(static fn(array $table): string => self::text($table['TABLE_NAME']), $tables);
        sort($names, SORT_STRING);
        self::assertSame(['maa_language_core_language_settings', 'maa_language_core_languages'], $names);
        foreach ($tables as $table) {
            self::assertSame('BASE TABLE', $table['TABLE_TYPE']);
            self::assertSame('InnoDB', $table['ENGINE']);
            self::assertSame('utf8mb4_unicode_ci', $table['TABLE_COLLATION']);
            self::assertNotSame('', $table['TABLE_COMMENT'], self::text($table['TABLE_NAME']) . ' needs a table comment');
        }
        self::assertSame([], $this->metaRows('SELECT TRIGGER_NAME FROM TRIGGERS WHERE TRIGGER_SCHEMA = :schema'), 'the package creates no trigger');
        self::assertSame([], $this->metaRows("SELECT TABLE_NAME FROM VIEWS WHERE TABLE_SCHEMA = :schema"), 'the package creates no view');
        self::assertSame([], $this->metaRows('SELECT ROUTINE_NAME FROM ROUTINES WHERE ROUTINE_SCHEMA = :schema'), 'the package creates no routine');
    }

    /**
     * @return array<string, array<string, array{string, string, string|null, string}>>
     *         table => column => [column type, nullable, default, extra], in the normalized form (see `normalize()`)
     */
    public static function expectedColumns(): array
    {
        return [
            'maa_language_core_languages' => [
                'id' => ['int unsigned', 'NO', null, 'auto_increment'],
                'name' => ['varchar(64)', 'NO', null, ''],
                'code' => ['varchar(16)', 'NO', null, ''],
                'is_active' => ['tinyint(1)', 'NO', '1', ''],
                'fallback_language_id' => ['int unsigned', 'YES', null, ''],
                'created_at' => ['datetime', 'NO', 'current_timestamp', ''],
                'updated_at' => ['datetime', 'YES', null, 'on update current_timestamp'],
            ],
            'maa_language_core_language_settings' => [
                'id' => ['int unsigned', 'NO', null, 'auto_increment'],
                'language_id' => ['int unsigned', 'NO', null, ''],
                'direction' => ["enum('ltr','rtl')", 'NO', 'ltr', ''],
                'icon' => ['varchar(255)', 'YES', null, ''],
                'sort_order' => ['int', 'NO', '0', ''],
            ],
        ];
    }

    public function test_every_column_has_the_declared_type_nullability_default_and_a_comment(): void
    {
        foreach (self::expectedColumns() as $table => $expected) {
            $rows = $this->metaRows('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLUMN_COMMENT, ORDINAL_POSITION FROM COLUMNS WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = \'' . $table . '\' ORDER BY ORDINAL_POSITION');

            self::assertSame(array_keys($expected), array_column($rows, 'COLUMN_NAME'), $table . ': the columns and their order');
            foreach ($rows as $row) {
                $name = self::text($row['COLUMN_NAME']);
                self::assertSame($expected[$name], self::normalize($row), $table . '.' . $name);
                self::assertNotSame('', $row['COLUMN_COMMENT'], $table . '.' . $name . ' needs a comment');
            }
        }
    }

    /** The installed column metadata states the uniqueness rule as at most one settings row (issue #4). */
    public function test_the_settings_language_id_column_comment_says_at_most_one_settings_row(): void
    {
        $rows = $this->metaRows("SELECT COLUMN_COMMENT FROM COLUMNS WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = 'maa_language_core_language_settings' AND COLUMN_NAME = 'language_id'");

        self::assertCount(1, $rows);
        self::assertSame('Owning language (maa_language_core_languages.id); at most one settings row per language', $rows[0]['COLUMN_COMMENT']);
    }

    public function test_the_text_columns_are_utf8mb4_with_the_unicode_ci_collation(): void
    {
        $rows = $this->metaRows("SELECT TABLE_NAME, COLUMN_NAME, CHARACTER_SET_NAME, COLLATION_NAME FROM COLUMNS WHERE TABLE_SCHEMA = :schema AND CHARACTER_SET_NAME IS NOT NULL ORDER BY TABLE_NAME, COLUMN_NAME");

        $columns = array_map(static fn(array $row): string => self::text($row['TABLE_NAME']) . '.' . self::text($row['COLUMN_NAME']), $rows);
        sort($columns, SORT_STRING);
        self::assertSame([
            'maa_language_core_language_settings.direction',
            'maa_language_core_language_settings.icon',
            'maa_language_core_languages.code',
            'maa_language_core_languages.name',
        ], $columns, 'the character columns');
        foreach ($rows as $row) {
            self::assertSame(['utf8mb4', 'utf8mb4_unicode_ci'], [$row['CHARACTER_SET_NAME'], $row['COLLATION_NAME']], self::text($row['TABLE_NAME']) . '.' . self::text($row['COLUMN_NAME']));
        }
    }

    public function test_the_keys_are_the_primary_keys_the_two_unique_keys_and_the_listed_indexes(): void
    {
        $rows = $this->metaRows('SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SEQ_IN_INDEX FROM STATISTICS WHERE TABLE_SCHEMA = :schema ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX');
        $keys = [];
        foreach ($rows as $row) {
            $keys[self::text($row['TABLE_NAME']) . '.' . self::text($row['INDEX_NAME'])][] = [IntegrationDatabase::toInt($row['NON_UNIQUE']), $row['COLUMN_NAME']];
        }
        ksort($keys, SORT_STRING);

        self::assertSame([
            'maa_language_core_language_settings.PRIMARY' => [[0, 'id']],
            'maa_language_core_language_settings.idx_maa_language_core_language_settings_sort_order' => [[1, 'sort_order']],
            'maa_language_core_language_settings.uq_maa_language_core_language_settings_language' => [[0, 'language_id']],
            'maa_language_core_languages.PRIMARY' => [[0, 'id']],
            'maa_language_core_languages.idx_maa_language_core_languages_fallback' => [[1, 'fallback_language_id']],
            'maa_language_core_languages.idx_maa_language_core_languages_is_active' => [[1, 'is_active']],
            'maa_language_core_languages.uq_maa_language_core_languages_code' => [[0, 'code']],
        ], $keys);
    }

    public function test_the_foreign_keys_stay_inside_the_package_and_set_null_or_cascade_on_delete(): void
    {
        $rows = $this->metaRows('SELECT CONSTRAINT_NAME, TABLE_NAME, REFERENCED_TABLE_NAME, DELETE_RULE FROM REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = :schema');
        usort($rows, static fn(array $a, array $b): int => strcmp(self::text($a['CONSTRAINT_NAME']), self::text($b['CONSTRAINT_NAME'])));

        self::assertSame([
            ['fk_maa_language_core_language_settings_language', 'maa_language_core_language_settings', 'maa_language_core_languages', 'CASCADE'],
            ['fk_maa_language_core_languages_fallback', 'maa_language_core_languages', 'maa_language_core_languages', 'SET NULL'],
        ], array_map(static fn(array $r): array => [$r['CONSTRAINT_NAME'], $r['TABLE_NAME'], $r['REFERENCED_TABLE_NAME'], $r['DELETE_RULE']], $rows));

        $columns = $this->metaRows('SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_COLUMN_NAME FROM KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = :schema AND REFERENCED_TABLE_NAME IS NOT NULL');
        usort($columns, static fn(array $a, array $b): int => strcmp(self::text($a['CONSTRAINT_NAME']), self::text($b['CONSTRAINT_NAME'])));
        self::assertSame([
            ['fk_maa_language_core_language_settings_language', 'language_id', 'id'],
            ['fk_maa_language_core_languages_fallback', 'fallback_language_id', 'id'],
        ], array_map(static fn(array $r): array => [$r['CONSTRAINT_NAME'], $r['COLUMN_NAME'], $r['REFERENCED_COLUMN_NAME']], $columns));
    }

    public function test_the_columns_refuse_what_the_service_limits_refuse_and_a_direction_outside_the_enum(): void
    {
        $id = $this->addLanguage('Base', 'ba');
        $refused = [
            'a 65 character name' => fn() => $this->addLanguage(str_repeat('n', 65), 'n65'),
            'a 17 character code' => fn() => $this->addLanguage('Long code', str_repeat('c', 17)),
            'a direction outside the enum' => fn() => $this->addSettings($id, 'sideways'),
            'a settings row for no language' => fn() => $this->addSettings(999),
            'a fallback to no language' => fn() => $this->addLanguage('Orphan', 'or', true, 999),
        ];

        foreach ($refused as $label => $insert) {
            try {
                $insert();
                self::fail('The database must refuse ' . $label . '.');
            } catch (PDOException) {
                self::assertSame(1, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'), $label . ' left a row behind');
            }
        }

        $this->addLanguage(str_repeat('n', 64), 'n64');
        $this->addLanguage('Max code', str_repeat('c', 16));
        self::assertSame(3, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'), 'the limits themselves are accepted');
    }

    public function test_the_code_is_unique_without_regard_to_case_and_the_column_defaults_apply(): void
    {
        $this->pdo->exec("INSERT INTO maa_language_core_languages (name, code) VALUES ('English', 'en')");

        try {
            $this->pdo->exec("INSERT INTO maa_language_core_languages (name, code) VALUES ('English upper', 'EN')");
            self::fail('The unique key must refuse a code that differs only in case.');
        } catch (PDOException $e) {
            self::assertSame(1062, IntegrationDatabase::driverCode($e));
        }

        $row = IntegrationDatabase::rows($this->pdo, "SELECT is_active, fallback_language_id, updated_at FROM maa_language_core_languages WHERE code = 'en'")[0];
        self::assertSame([1, null, null], [IntegrationDatabase::toInt($row['is_active']), $row['fallback_language_id'], $row['updated_at']], 'new rows are active, without a fallback and never updated');
        $this->pdo->exec('INSERT INTO maa_language_core_language_settings (language_id) VALUES (1)');
        $settings = IntegrationDatabase::rows($this->pdo, 'SELECT direction, icon, sort_order FROM maa_language_core_language_settings')[0];
        self::assertSame(['ltr', null, 0], [$settings['direction'], $settings['icon'], IntegrationDatabase::toInt($settings['sort_order'])], 'new settings are ltr, without an icon, at position 0');
    }

    public function test_applying_the_schema_again_recreates_the_same_empty_tables_without_error(): void
    {
        $id = $this->addLanguage('English', 'en');
        $this->addSettings($id);
        $before = $this->metaRows('SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE FROM COLUMNS WHERE TABLE_SCHEMA = :schema ORDER BY TABLE_NAME, ORDINAL_POSITION');

        IntegrationDatabase::installSchema(self::schemaSql());
        IntegrationDatabase::installSchema(self::schemaSql());

        self::assertSame($before, $this->metaRows('SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE FROM COLUMNS WHERE TABLE_SCHEMA = :schema ORDER BY TABLE_NAME, ORDINAL_POSITION'));
        self::assertSame(0, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'), 'the file is destructive by design: it drops the tables first');
        self::assertSame(0, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings'));
        self::assertSame(1, $this->addLanguage('Again', 'ag'), 'the identity restarts');
    }

    /**
     * The column facts in an engine-neutral form: integer display widths dropped (`int(10)` -> `int`; `tinyint(1)` is kept: it is the boolean column type), the default without quotes and with a
     * textual or missing NULL read as null, function names lower-cased without parentheses, and the `DEFAULT_GENERATED`
     * marker of MySQL left out of the extra column.
     *
     * @param array<string, mixed> $row
     * @return array{string, string, string|null, string}
     */
    private static function normalize(array $row): array
    {
        $type = (string) preg_replace('/^((?:small|medium|big)?int)\(\d+\)/', '$1', self::text($row['COLUMN_TYPE']));

        $default = $row['COLUMN_DEFAULT'];
        if ($default !== null) {
            $text = trim(self::text($default), "'");
            $default = strtoupper($text) === 'NULL' ? null : strtolower((string) preg_replace('/\(\)$/', '', $text));
        }

        $extra = strtolower(trim((string) preg_replace('/\bdefault_generated\b/i', '', self::text($row['EXTRA']))));
        $extra = (string) preg_replace('/\(\)/', '', $extra);

        return [$type, self::text($row['IS_NULLABLE']), $default, trim((string) preg_replace('/\s+/', ' ', $extra))];
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value)) {
            throw new \RuntimeException('Not a text value: ' . get_debug_type($value));
        }

        return $value;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function metaRows(string $sql): array
    {
        $statement = $this->meta->prepare($sql);
        $statement->execute(['schema' => IntegrationDatabase::databaseName()]);
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $named = [];
                foreach ($row as $column => $value) {
                    $named[(string) $column] = $value;
                }
                $rows[] = $named;
            }
        }

        return $rows;
    }
}
