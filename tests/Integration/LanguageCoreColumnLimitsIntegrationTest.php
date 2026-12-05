<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Consumer\Repository\Pdo\PdoLanguageDirectoryReader;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageContextQuery;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The signed INT sort_order range (including zero and negative values) and the text columns of the registry (`name` 64, `code` 16, `icon` 255, valid UTF-8) are limits of the repositories
 * themselves, whatever the session's `sql_mode`: in a non-strict session the database would store a longer value
 * silently cut, which for a code is a different identity. Each repository write that carries one of the columns
 * refuses a value outside the limit with `LanguageCoreInvalidArgumentException` before any statement, and nothing
 * is stored. The literal empty `name` and `code` are refused at the same boundary because such a row cannot be read;
 * the empty `icon` keeps its documented meaning and is not affected.
 */
final class LanguageCoreColumnLimitsIntegrationTest extends MariaDbTestCase
{
    /** @return array<string, array{string}> the session's `sql_mode` the write runs under */
    public static function sessionModes(): array
    {
        return ['non-strict session' => [''], 'strict session' => ['STRICT_ALL_TABLES']];
    }

    private function mode(string $sqlMode): void
    {
        $this->pdo->exec('SET SESSION sql_mode = ' . $this->pdo->quote($sqlMode));
    }

    /** @return array<string, array{string, bool}> SQL mode and which signed INT boundary is exceeded */
    public static function outsideSortOrders(): array
    {
        return [
            'non-strict above' => ['', true],
            'non-strict below' => ['', false],
            'strict above' => ['STRICT_ALL_TABLES', true],
            'strict below' => ['STRICT_ALL_TABLES', false],
        ];
    }

    #[DataProvider('outsideSortOrders')]
    public function test_raw_sort_order_outside_the_column_is_refused_without_changing_the_row(string $sqlMode, bool $above): void
    {
        if (PHP_INT_SIZE === 4) {
            // Every PHP int is already a signed INT on this platform; no out-of-range int can be supplied.
            self::assertSame(2147483647, PHP_INT_MAX);
            self::assertSame(-2147483647 - 1, PHP_INT_MIN);
            return;
        }

        $this->mode($sqlMode);
        $id = $this->addLanguage('English', 'en');
        $this->addSettings($id, sortOrder: 7);
        $settings = new PdoLanguageSettingsRepository($this->pdo);
        $position = $above ? 2147483647 + 1 : -2147483647 - 2;

        try {
            $matched = $settings->updateSortOrder($id, $position);
        } catch (LanguageCoreInvalidArgumentException) {
            self::assertSame(7, $settings->getByLanguageId($id)?->sortOrder);
            return;
        } catch (\PDOException $failure) {
            self::fail('Expected rejection before SQL; driver code ' . IntegrationDatabase::driverCode($failure));
        }

        self::fail(sprintf('Expected rejection before SQL; matched=%s, stored=%d, requested=%d', $matched ? 'true' : 'false', $settings->getByLanguageId($id)?->sortOrder, $position));
    }

    #[DataProvider('sessionModes')]
    public function test_raw_sort_order_keeps_signed_int_boundaries_zero_negative_and_match_semantics(string $sqlMode): void
    {
        $this->mode($sqlMode);
        $id = $this->addLanguage('English', 'en');
        $this->addSettings($id);
        $settings = new PdoLanguageSettingsRepository($this->pdo);

        foreach ([-2147483647 - 1, 2147483647, 0, -1] as $position) {
            self::assertTrue($settings->updateSortOrder($id, $position));
            self::assertSame($position, $settings->getByLanguageId($id)?->sortOrder);
            self::assertTrue($settings->updateSortOrder($id, $position), 'no-op is a match');
            self::assertFalse($settings->updateSortOrder(999, $position));
        }
    }

    #[DataProvider('sessionModes')]
    public function test_create_refuses_a_name_a_code_over_the_column_or_not_valid_utf8_and_stores_nothing(string $sqlMode): void
    {
        $this->mode($sqlMode);
        $languages = new PdoLanguageRepository($this->pdo);

        foreach ([
            'name over 64' => [str_repeat('n', 65), 'xx'],
            'code over 16' => ['Name', str_repeat('c', 17)],
            'name not utf-8' => ["\xFF\xFE", 'xx'],
            'code not utf-8' => ['Name', "x\xC3"],
        ] as $case => [$name, $code]) {
            try {
                $languages->create($name, $code, true, null);
                self::fail($case . ': expected LanguageCoreInvalidArgumentException.');
            } catch (LanguageCoreInvalidArgumentException) {
            }
        }

        self::assertSame(0, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'));
    }

    #[DataProvider('sessionModes')]
    public function test_create_refuses_an_empty_name_or_code_and_stores_nothing(string $sqlMode): void
    {
        $this->mode($sqlMode);
        $languages = new PdoLanguageRepository($this->pdo);

        foreach ([
            'empty name' => static fn() => $languages->create('', 'xx', true, null),
            'empty code' => static fn() => $languages->create('Name', '', true, null),
        ] as $case => $call) {
            try {
                $call();
                self::fail($case . ': expected LanguageCoreInvalidArgumentException.');
            } catch (LanguageCoreInvalidArgumentException $exception) {
                self::assertStringContainsString('must not be empty', $exception->getMessage(), $case);
            }
        }

        self::assertSame(0, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'));

        $id = $languages->create('Valid Name', 'va', true, null);
        $settings = new PdoLanguageSettingsRepository($this->pdo);
        self::assertTrue($settings->upsert($id, TextDirectionEnum::Ltr, 'flags/va.svg'));

        $directory = new PdoLanguageDirectoryReader($this->pdo);
        self::assertSame($id, $directory->findActiveByCode('va')?->id, 'a valid row created after the refusals is found by code');
        self::assertContains('va', array_map(static fn($entry): string => $entry->code, $directory->listActive()));
        $selectable = $directory->listActiveForSelect()->items;
        self::assertCount(1, $selectable);
        self::assertSame('va', $selectable[0]->code);
        self::assertSame('flags/va.svg', $selectable[0]->icon, 'the selector reads the same valid row with its settings');
    }

    #[DataProvider('sessionModes')]
    public function test_the_exact_limits_are_stored_as_supplied(string $sqlMode): void
    {
        $this->mode($sqlMode);
        $languages = new PdoLanguageRepository($this->pdo);

        $id = $languages->create(str_repeat('n', 64), str_repeat('c', 16), true, null);

        self::assertSame(64, IntegrationDatabase::integer($this->pdo, 'SELECT CHAR_LENGTH(name) FROM maa_language_core_languages WHERE id = ' . $id));
        self::assertSame(str_repeat('c', 16), IntegrationDatabase::scalar($this->pdo, 'SELECT code FROM maa_language_core_languages WHERE id = ' . $id));
    }

    #[DataProvider('sessionModes')]
    public function test_updates_of_name_and_code_refuse_a_value_over_the_column_and_change_nothing(string $sqlMode): void
    {
        $id = $this->addLanguage('English', 'en');
        $this->mode($sqlMode);
        $languages = new PdoLanguageRepository($this->pdo);

        foreach ([
            static fn() => $languages->updateName($id, str_repeat('n', 65)),
            static fn() => $languages->updateName($id, "\xFF\xFE"),
            static fn() => $languages->updateCode($id, str_repeat('c', 17)),
            static fn() => $languages->updateCode($id, "x\xC3"),
        ] as $call) {
            try {
                $call();
                self::fail('Expected LanguageCoreInvalidArgumentException.');
            } catch (LanguageCoreInvalidArgumentException) {
            }
        }

        self::assertSame(['English', 'en'], [
            IntegrationDatabase::scalar($this->pdo, 'SELECT name FROM maa_language_core_languages WHERE id = ' . $id),
            IntegrationDatabase::scalar($this->pdo, 'SELECT code FROM maa_language_core_languages WHERE id = ' . $id),
        ]);
    }

    #[DataProvider('sessionModes')]
    public function test_updates_of_name_and_code_refuse_an_empty_value_and_change_nothing(string $sqlMode): void
    {
        $id = $this->addLanguage('English', 'en');
        $this->mode($sqlMode);
        $languages = new PdoLanguageRepository($this->pdo);

        foreach ([
            'empty name' => static fn() => $languages->updateName($id, ''),
            'empty code' => static fn() => $languages->updateCode($id, ''),
        ] as $case => $call) {
            try {
                $call();
                self::fail($case . ': expected LanguageCoreInvalidArgumentException.');
            } catch (LanguageCoreInvalidArgumentException $exception) {
                self::assertStringContainsString('must not be empty', $exception->getMessage(), $case);
            }
        }

        self::assertSame(['English', 'en'], [
            IntegrationDatabase::scalar($this->pdo, 'SELECT name FROM maa_language_core_languages WHERE id = ' . $id),
            IntegrationDatabase::scalar($this->pdo, 'SELECT code FROM maa_language_core_languages WHERE id = ' . $id),
        ]);

        $language = $languages->getById($id);
        self::assertNotNull($language);
        self::assertSame('English', $language->name);
        self::assertSame('en', $language->code);
        self::assertCount(1, $languages->listAll()->items, 'the valid row is still readable through both read paths');

        $directory = new PdoLanguageDirectoryReader($this->pdo);
        self::assertSame($id, $directory->findActiveByCode('en')?->id, 'the unchanged row is still found by its active code');
        self::assertContains('en', array_map(static fn($entry): string => $entry->code, $directory->listActive()));
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> the stored name, code and the empty column */
    public static function emptyIdentityRows(): array
    {
        return [
            'empty name' => ['', 'zx-empty-name', 'name'],
            'empty code' => ['ZX Empty Code', '', 'code'],
        ];
    }

    #[DataProvider('emptyIdentityRows')]
    public function test_an_empty_name_or_code_written_directly_to_sql_is_unreadable(string $name, string $code, string $emptyColumn): void
    {
        $this->pdo->exec(sprintf(
            'INSERT INTO maa_language_core_languages (name, code, is_active) VALUES (%s, %s, 1)',
            $this->pdo->quote($name),
            $this->pdo->quote($code),
        ));
        $id = (int) $this->pdo->lastInsertId();

        self::assertSame(1, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages WHERE id = ' . $id));
        self::assertSame('', IntegrationDatabase::scalar($this->pdo, 'SELECT ' . $emptyColumn . ' FROM maa_language_core_languages WHERE id = ' . $id), 'the corrupt fixture is stored as supplied');

        $languages = new PdoLanguageRepository($this->pdo);
        $context = new PdoLanguageContextQuery($this->pdo);
        $directory = new PdoLanguageDirectoryReader($this->pdo);

        foreach ([
            'getById' => static fn() => $languages->getById($id),
            'listAll' => static fn() => $languages->listAll(),
            'getByIdWithContext' => static fn() => $context->getByIdWithContext($id),
            'listAllWithContext' => static fn() => $context->listAllWithContext(),
            'listActive' => static fn() => $directory->listActive(),
        ] as $read => $call) {
            try {
                $call();
                self::fail($read . ' must raise LanguageStorageException for an empty stored ' . $emptyColumn);
            } catch (LanguageStorageException) {
                self::addToAssertionCount(1);
            }
        }

        // A count and a lookup for another code are not reads of this row.
        self::assertSame(0, IntegrationDatabase::integer($this->pdo, "SELECT COUNT(*) FROM maa_language_core_languages WHERE code = " . $this->pdo->quote('not-the-row')));
        self::assertNull($directory->findActiveByCode('not-the-row'));
    }

    #[DataProvider('sessionModes')]
    public function test_the_icon_is_refused_over_255_characters_or_not_valid_utf8_by_update_icon_and_upsert(string $sqlMode): void
    {
        $id = $this->addLanguage('English', 'en');
        $settings = new PdoLanguageSettingsRepository($this->pdo);
        $settings->upsert($id, TextDirectionEnum::Ltr, 'flags/en.svg');
        $this->mode($sqlMode);

        foreach ([
            static fn() => $settings->updateIcon($id, str_repeat('i', 256)),
            static fn() => $settings->updateIcon($id, "i\x80"),
            static fn() => $settings->upsert($id, TextDirectionEnum::Rtl, str_repeat('i', 256)),
            static fn() => $settings->upsert($id, TextDirectionEnum::Rtl, "i\x80"),
        ] as $call) {
            try {
                $call();
                self::fail('Expected LanguageCoreInvalidArgumentException.');
            } catch (LanguageCoreInvalidArgumentException) {
            }
        }

        self::assertSame(['ltr', 'flags/en.svg'], [
            IntegrationDatabase::scalar($this->pdo, 'SELECT direction FROM maa_language_core_language_settings WHERE language_id = ' . $id),
            IntegrationDatabase::scalar($this->pdo, 'SELECT icon FROM maa_language_core_language_settings WHERE language_id = ' . $id),
        ]);

        self::assertTrue($settings->updateIcon($id, str_repeat('i', 255)), 'exactly 255 is stored as supplied');
        self::assertSame(255, IntegrationDatabase::integer($this->pdo, 'SELECT CHAR_LENGTH(icon) FROM maa_language_core_language_settings WHERE language_id = ' . $id));

        // The new empty guard is for name and code only: an empty icon keeps its documented meaning.
        $context = new PdoLanguageContextQuery($this->pdo);
        $withIcon = $context->getByIdWithContext($id);
        self::assertNotNull($withIcon);
        self::assertSame(str_repeat('i', 255), $withIcon->icon, 'a nonempty stored icon is read as supplied');

        self::assertTrue($settings->upsert($id, TextDirectionEnum::Rtl, ''));
        self::assertSame('', IntegrationDatabase::scalar($this->pdo, 'SELECT icon FROM maa_language_core_language_settings WHERE language_id = ' . $id));
        $emptySettings = $settings->getByLanguageId($id);
        self::assertNotNull($emptySettings);
        self::assertSame('', $emptySettings->icon, 'LanguageSettingsDTO keeps the icon exactly as stored');
        $afterUpsert = $context->getByIdWithContext($id);
        self::assertNotNull($afterUpsert);
        self::assertNull($afterUpsert->icon, 'LanguageDTO reads the stored empty icon as null after upsert');
        $selectable = (new PdoLanguageDirectoryReader($this->pdo))->listActiveForSelect()->items;
        self::assertCount(1, $selectable);
        self::assertNull($selectable[0]->icon, 'the active selector reads the same empty icon as null');

        self::assertTrue($settings->updateIcon($id, 'flags/en-2.svg'));
        $beforeUpdate = $context->getByIdWithContext($id);
        self::assertNotNull($beforeUpdate);
        self::assertSame('flags/en-2.svg', $beforeUpdate->icon, 'the update-icon empty case starts from a nonempty stored value');
        self::assertTrue($settings->updateIcon($id, ''));
        self::assertSame('', IntegrationDatabase::scalar($this->pdo, 'SELECT icon FROM maa_language_core_language_settings WHERE language_id = ' . $id));
        $emptySettings = $settings->getByLanguageId($id);
        self::assertNotNull($emptySettings);
        self::assertSame('', $emptySettings->icon, 'LanguageSettingsDTO keeps the icon exactly as stored after updateIcon');
        $afterUpdate = $context->getByIdWithContext($id);
        self::assertNotNull($afterUpdate);
        self::assertNull($afterUpdate->icon, 'LanguageDTO reads the stored empty icon as null after updateIcon from a nonempty value');

        self::assertTrue($settings->updateIcon($id, null));
    }
}
