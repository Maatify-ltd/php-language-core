<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Consumer\Repository\LanguageDirectoryReaderInterface;
use Maatify\LanguageCore\Consumer\Repository\Pdo\PdoLanguageDirectoryReader;
use PDO;
use PDOException;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;

/**
 * `LanguageDirectoryReaderInterface` on a real database: what each read returns for the stored rows, the pinned
 * ordering (by id) and default-language choice, the absence of a registry maximum (`listActive` returns every active
 * language) and the failure semantics. Every test runs in a transaction that is rolled back; rows that existed
 * before are deactivated inside it (an UPDATE, which no foreign key blocks) so the assertions are exact.
 */
final class LanguageDirectoryReaderIntegrationTest extends MariaDbTestCase
{
    private const BASE = 9500;


    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->beginTransaction();
        $this->pdo->exec('UPDATE maa_language_core_languages SET is_active = 0');
    }

    protected function tearDown(): void
    {
        if (!$this->ownsSchema()) {
            return;
        }

        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }

        parent::tearDown();
    }

    public function test_the_reader_is_the_contract_and_not_a_mutator(): void
    {
        $reader = new PdoLanguageDirectoryReader($this->pdo);

        self::assertInstanceOf(LanguageDirectoryReaderInterface::class, $reader);
        self::assertSame(
            ['findActiveByCode', 'findActiveById', 'findDefaultActive', 'listActive', 'listActiveForSelect'],
            $this->publicMethods(LanguageDirectoryReaderInterface::class),
        );
    }

    public function test_find_active_by_code_returns_only_an_active_language(): void
    {
        $this->language(self::BASE + 4, 'ZX On', 'zxn', true, null);
        $this->language(self::BASE + 5, 'ZX Off', 'zxf', false, null);
        $reader = new PdoLanguageDirectoryReader($this->pdo);

        self::assertSame(self::BASE + 4, $reader->findActiveByCode('zxn')?->id);
        self::assertNull($reader->findActiveByCode('zxf'), 'an inactive language is not found');
        self::assertNull($reader->findActiveByCode('zx-unknown'));
        self::assertNull($reader->findActiveByCode(''), 'no language has an empty code');
    }

    public function test_find_active_by_id_is_the_same_active_entry_as_find_active_by_code(): void
    {
        $this->language(self::BASE + 60, 'ZX With', 'zxw', true, null);
        $this->language(self::BASE + 61, 'ZX Bare', 'zxb', true, self::BASE + 60);
        $this->language(self::BASE + 62, 'ZX Off', 'zxo', false, null);
        $this->language(self::BASE + 63, 'ZX Empty Icon', 'zxe', true, null);
        $this->settings(self::BASE + 60, 'rtl', '/i/w.svg', 4);
        $this->settings(self::BASE + 62, 'ltr', null, 5);
        $this->settings(self::BASE + 63, 'ltr', '', 6);
        $reader = new PdoLanguageDirectoryReader($this->pdo);

        foreach ([[self::BASE + 60, 'zxw'], [self::BASE + 61, 'zxb'], [self::BASE + 63, 'ZXE']] as [$id, $code]) {
            $byId = $reader->findActiveById($id);
            self::assertNotNull($byId);
            self::assertEquals($reader->findActiveByCode($code), $byId, 'the full entry is the same for both keys');
            self::assertSame($byId->jsonSerialize(), $reader->findActiveByCode($code)?->jsonSerialize());
        }
        self::assertSame(['/i/w.svg', 'rtl', 4, true], [$reader->findActiveById(self::BASE + 60)?->icon, $reader->findActiveById(self::BASE + 60)?->direction, $reader->findActiveById(self::BASE + 60)?->sortOrder, $reader->findActiveById(self::BASE + 60)?->hasSettings()]);
        self::assertSame([null, null, null, false, self::BASE + 60], [$reader->findActiveById(self::BASE + 61)?->icon, $reader->findActiveById(self::BASE + 61)?->direction, $reader->findActiveById(self::BASE + 61)?->sortOrder, $reader->findActiveById(self::BASE + 61)?->hasSettings(), $reader->findActiveById(self::BASE + 61)?->fallbackLanguageId]);
        self::assertSame([null, true], [$reader->findActiveById(self::BASE + 63)?->icon, $reader->findActiveById(self::BASE + 63)?->hasSettings()], 'an empty stored icon is normalized as in every entry');
        self::assertNull($reader->findActiveById(self::BASE + 62), 'an inactive language is not found, even with settings');
        self::assertNull($reader->findActiveById(self::BASE + 999));
        self::assertNull($reader->findActiveById(0));
        self::assertNull($reader->findActiveById(-1));
    }

    public function test_code_equality_is_case_insensitive_and_returns_the_stored_spelling(): void
    {
        $this->language(self::BASE + 50, 'ZX Regional', 'zx-GB', true, null);
        $this->language(self::BASE + 51, 'ZX Off', 'zx-Off', false, null);
        $reader = new PdoLanguageDirectoryReader($this->pdo);

        $entry = $reader->findActiveByCode('ZX-gb');
        self::assertSame(self::BASE + 50, $entry?->id);
        self::assertSame('zx-GB', $entry->code);
        self::assertNull($reader->findActiveByCode('ZX-off'));
        self::assertNull($reader->findActiveByCode('ZX'));
        self::assertNull($reader->findActiveByCode('ZX-%'));
    }

    public function test_list_active_returns_the_active_languages_ordered_by_id(): void
    {
        $this->language(self::BASE + 8, 'ZX Third', 'zx3', true, null);
        $this->language(self::BASE + 6, 'ZX First', 'zx1', true, null);
        $this->language(self::BASE + 9, 'ZX Hidden', 'zx4', false, null);
        $this->language(self::BASE + 7, 'ZX Second', 'zx2', true, null);
        $this->settings(self::BASE + 8, 'ltr', null, 1);
        $this->settings(self::BASE + 6, 'ltr', null, 3);

        $list = (new PdoLanguageDirectoryReader($this->pdo))->listActive();

        self::assertSame([self::BASE + 6, self::BASE + 7, self::BASE + 8], array_map(static fn($e) => $e->id, $list));
        self::assertSame([3, null, 1], array_map(static fn($e) => $e->sortOrder, $list), 'settings are joined; a language without settings has none');
        self::assertFalse($list[1]->hasSettings());
        self::assertSame([null, null, null], [$list[1]->direction, $list[1]->icon, $list[1]->sortOrder]);
    }

    public function test_the_default_language_is_the_smallest_active_one_without_a_fallback(): void
    {
        $this->language(self::BASE + 10, 'ZX Root B', 'zxb2', true, null);
        $this->language(self::BASE + 11, 'ZX Root A', 'zxa2', true, null);
        $this->language(self::BASE + 12, 'ZX Child', 'zxc2', true, self::BASE + 10);
        $this->language(self::BASE + 13, 'ZX Off Root', 'zxd2', false, null);

        $default = (new PdoLanguageDirectoryReader($this->pdo))->findDefaultActive();

        self::assertSame(self::BASE + 10, $default?->id, 'ordered by id ascending: the three former copies had LIMIT 1 without ORDER BY');
    }

    public function test_an_active_language_with_a_fallback_is_returned_by_the_reads_and_excluded_only_from_the_default_choice(): void
    {
        $this->language(self::BASE + 30, 'ZX Root', 'zxr3', true, null);
        $this->language(self::BASE + 31, 'ZX Child', 'zxc3', true, self::BASE + 30);
        $this->language(self::BASE + 32, 'ZX Off Child', 'zxo3', false, self::BASE + 30);
        $reader = new PdoLanguageDirectoryReader($this->pdo);

        self::assertSame(self::BASE + 31, $reader->findActiveByCode('zxc3')?->id, 'an active language with a fallback is found by code');
        self::assertSame(self::BASE + 30, $reader->findActiveByCode('zxr3')?->id, 'an active language without a fallback is found by code');
        self::assertNull($reader->findActiveByCode('zxo3'), 'an inactive language with a fallback is not found');
        self::assertSame([self::BASE + 30, self::BASE + 31], array_map(static fn($e) => $e->id, $reader->listActive()), 'both active languages are listed, the inactive one is not');
        self::assertSame(self::BASE + 30, $reader->findDefaultActive()?->id, 'the child is never the default; its presence does not change the default');
    }

    public function test_a_stored_link_to_an_inactive_language_is_reported_as_stored_but_the_inactive_language_is_never_returned(): void
    {
        $this->language(self::BASE + 40, 'ZX Off Base', 'zxo4', false, null);
        $this->language(self::BASE + 41, 'ZX Regional', 'zxr4', true, self::BASE + 40);
        $this->settings(self::BASE + 40, 'ltr', null, 1);
        $this->settings(self::BASE + 41, 'ltr', null, 2);
        $reader = new PdoLanguageDirectoryReader($this->pdo);

        self::assertNull($reader->findActiveByCode('zxo4'), 'the inactive language is not found');
        self::assertSame([self::BASE + 41], array_map(static fn($e) => $e->id, $reader->listActive()));
        self::assertSame(self::BASE + 40, $reader->findActiveByCode('zxr4')?->fallbackLanguageId, 'the stored link is reported as stored: the consumer decides what to do with it');
        self::assertSame([self::BASE + 41], array_map(static fn($l) => $l->id, $reader->listActiveForSelect()->items));
        self::assertNull($reader->findDefaultActive(), 'a language that holds a stored fallback is not the default, whatever the state of its target');
    }

    public function test_list_active_for_select_is_active_with_settings_only_ordered_by_position_then_id(): void
    {
        $this->language(self::BASE + 40, 'ZX Late', 'zxl4', true, null);
        $this->language(self::BASE + 41, 'ZX Early', 'zxe4', true, null);
        $this->language(self::BASE + 42, 'ZX Tie', 'zxt4', true, null);
        $this->language(self::BASE + 43, 'ZX Inactive', 'zxi4', false, null);
        $this->language(self::BASE + 44, 'ZX Bare', 'zxb4', true, null);
        $this->settings(self::BASE + 40, 'ltr', null, 5);
        $this->settings(self::BASE + 41, 'rtl', 'e.svg', 1);
        $this->settings(self::BASE + 42, 'ltr', null, 5);
        $this->settings(self::BASE + 43, 'ltr', null, 2);

        $items = (new PdoLanguageDirectoryReader($this->pdo))->listActiveForSelect()->items;

        self::assertSame([self::BASE + 41, self::BASE + 40, self::BASE + 42], array_map(static fn($l): int => $l->id, $items));
        self::assertSame(['rtl', 'e.svg'], [$items[0]->direction, $items[0]->icon], 'the select list carries the settings');
        self::assertNotContains(self::BASE + 44, array_map(static fn($l): int => $l->id, $items), 'a language without settings is not selectable');
        self::assertNotContains(self::BASE + 43, array_map(static fn($l): int => $l->id, $items), 'an inactive language is not selectable');
    }

    public function test_there_is_no_default_language_when_no_active_language_is_a_root(): void
    {
        $this->language(self::BASE + 14, 'ZX Root', 'zxr', true, null);
        $this->language(self::BASE + 15, 'ZX Child', 'zxs', true, self::BASE + 14);
        $this->pdo->exec('UPDATE maa_language_core_languages SET is_active = 0 WHERE id = ' . (self::BASE + 14));

        self::assertNull((new PdoLanguageDirectoryReader($this->pdo))->findDefaultActive());
    }

    public function test_every_active_language_is_returned_however_many_there_are(): void
    {
        $this->bulkActive(101);

        self::assertCount(101, (new PdoLanguageDirectoryReader($this->pdo))->listActive());
    }

    public function test_inactive_languages_are_not_in_the_active_list_whatever_the_registry_size(): void
    {
        $this->bulkActive(100);
        $this->language(self::BASE + 99, 'ZX Inactive', 'zxin', false, null);
        $total = IntegrationDatabase::scalar($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages');

        self::assertSame(101, (int) (is_numeric($total) ? $total : 0), 'the registry holds 101 languages, 100 of them active');
        self::assertCount(100, (new PdoLanguageDirectoryReader($this->pdo))->listActive());
    }

    public function test_a_stored_row_that_is_not_a_valid_language_raises_in_every_read(): void
    {
        // an active language whose required `name` is empty cannot be read as a language
        $this->language(self::BASE + 16, '', 'zxz', true, null);
        $this->settings(self::BASE + 16, 'ltr', null, 1);
        $this->pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, true);
        self::assertTrue($this->pdo->getAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY));
        self::assertSame(1, IntegrationDatabase::integer($this->pdo, "SELECT COUNT(*) FROM maa_language_core_languages l INNER JOIN maa_language_core_language_settings s ON s.language_id = l.id WHERE l.is_active = 1 AND l.name = ''"), 'the selector INNER JOIN must really encounter the invalid language');
        $reader = new PdoLanguageDirectoryReader($this->pdo);

        $reads = [
            'findActiveByCode' => static fn() => $reader->findActiveByCode('zxz'),
            'findActiveById' => static fn() => $reader->findActiveById(self::BASE + 16),
            'listActive' => static fn() => $reader->listActive(),
            'findDefaultActive' => static fn() => $reader->findDefaultActive(),
            'listActiveForSelect' => static fn() => $reader->listActiveForSelect(),
        ];

        foreach ($reads as $name => $read) {
            try {
                $read();
                self::fail($name . ' must raise LanguageStorageException for an unreadable row');
            } catch (LanguageStorageException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_a_failing_statement_is_the_connections_exception_or_a_storage_exception_by_error_mode(): void
    {
        foreach ([PDO::ERRMODE_EXCEPTION => PDOException::class, PDO::ERRMODE_SILENT => LanguageStorageException::class] as $mode => $expected) {
            $reader = new PdoLanguageDirectoryReader($this->connectionWithoutTables($mode));

            foreach (['findActiveByCode' => fn() => $reader->findActiveByCode('en'), 'findActiveById' => fn() => $reader->findActiveById(1), 'listActiveForSelect' => fn() => $reader->listActiveForSelect(), 'listActive' => fn() => $reader->listActive(), 'findDefaultActive' => fn() => $reader->findDefaultActive()] as $name => $read) {
                try {
                    $read();
                    self::fail($name . ' must fail on a database without the tables (mode ' . $mode . ')');
                } catch (\Throwable $e) {
                    self::assertInstanceOf($expected, $e, $name . ' in mode ' . $mode);
                }
            }
        }
    }

    /**
     * @param class-string $interface
     * @return list<string>
     */
    private function publicMethods(string $interface): array
    {
        $methods = array_map(static fn(\ReflectionMethod $m): string => $m->getName(), (new \ReflectionClass($interface))->getMethods());
        sort($methods);

        return $methods;
    }

    private function language(int $id, string $name, string $code, bool $active, ?int $fallback): void
    {
        $this->pdo->prepare('INSERT INTO maa_language_core_languages (id, name, code, is_active, fallback_language_id) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $name, $code, $active ? 1 : 0, $fallback]);
    }

    private function settings(int $languageId, string $direction, ?string $icon, int $sortOrder): void
    {
        $this->pdo->prepare('INSERT INTO maa_language_core_language_settings (language_id, direction, icon, sort_order) VALUES (?, ?, ?, ?)')
            ->execute([$languageId, $direction, $icon, $sortOrder]);
    }

    private function bulkActive(int $count): void
    {
        $this->pdo->exec('UPDATE maa_language_core_languages SET is_active = 0');
        for ($i = 1; $i <= $count; $i++) {
            $this->language(self::BASE + 100 + $i, 'ZX Bulk ' . $i, 'zxk' . $i, true, null);
        }
    }

    private function connectionWithoutTables(int $mode): PDO
    {
        return IntegrationDatabase::informationSchema($mode);
    }
}
