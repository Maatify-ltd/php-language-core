<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use Maatify\LanguageCore\Tests\Support\ProcessRunner;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The examples write sample languages, so each one refuses to run unless both package tables are empty: a run against
 * a development database must never alter an existing registry.
 */
final class ExamplesEmptyRegistryGuardTest extends MariaDbTestCase
{
    /** @return array<string, array{string}> */
    public static function examples(): array
    {
        return [
            '01 create and read' => ['01-create-and-read.php'],
            '02 manage languages' => ['02-manage-languages.php'],
            '03 search and context' => ['03-search-and-context.php'],
            '04 handle failures' => ['04-handle-failures.php'],
            '05 caller-owned transaction' => ['05-caller-owned-transaction.php'],
        ];
    }

    #[DataProvider('examples')]
    public function testItRefusesANonEmptyRegistryAndLeavesItUntouched(string $example): void
    {
        $this->pdo->exec("INSERT INTO maa_language_core_languages (name, code, is_active) VALUES ('Existing', 'xx', 1)");
        $before = $this->snapshot();

        $result = $this->runExample($example);

        self::assertNotSame(0, $result['status']);
        self::assertStringContainsString('requires an empty language registry', $result['stderr']);
        self::assertSame($before, $this->snapshot(), 'The existing rows, ids and timestamps must be unchanged.');
    }

    public function testAnExampleRunsOnAnEmptyRegistry(): void
    {
        $result = $this->runExample('01-create-and-read.php');

        self::assertSame(0, $result['status'], $result['stdout'] . $result['stderr']);
        self::assertStringContainsString('default: en', $result['stdout']);
    }

    /** @return array{status: int, stdout: string, stderr: string} */
    private function runExample(string $example): array
    {
        $root = dirname(__DIR__, 2);

        return ProcessRunner::run([PHP_BINARY, $root . '/examples/' . $example], $root, [
            'PATH' => (string) getenv('PATH'),
            'HOME' => (string) getenv('HOME'),
            'LANGUAGE_CORE_EXAMPLE_DSN' => (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_DSN'),
            'LANGUAGE_CORE_EXAMPLE_USER' => (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_USER'),
            'LANGUAGE_CORE_EXAMPLE_PASSWORD' => (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'),
        ]);
    }

    /** @return array<array-key, mixed> */
    private function snapshot(): array
    {
        $rows = [];
        foreach (['maa_language_core_languages', 'maa_language_core_language_settings'] as $table) {
            $statement = $this->pdo->query('SELECT * FROM `' . $table . '` ORDER BY `id`');
            self::assertNotFalse($statement);
            $rows[$table] = $statement->fetchAll(PDO::FETCH_ASSOC);
        }

        return $rows;
    }
}
