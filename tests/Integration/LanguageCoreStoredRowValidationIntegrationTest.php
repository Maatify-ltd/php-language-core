<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageContextQuery;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Management\Criteria\LanguageSearchCriteria;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSearchReader;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;

/**
 * A stored row that is not a valid language is a storage failure, never a silently reinterpreted value. The
 * `is_active` column is `TINYINT(1)` without a `CHECK`, so the database accepts a 2 that the package must refuse.
 */
final class LanguageCoreStoredRowValidationIntegrationTest extends MariaDbTestCase
{
    private const VALID_ID = 9301;
    private const INVALID_ID = 9302;


    protected function setUp(): void
    {
        parent::setUp();
        $this->removeFixture();
        $this->pdo->exec("INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (" . self::VALID_ID . ", 'ZX Valid Flag', 'zxv', 0)");
    }

    protected function tearDown(): void
    {
        if (!$this->ownsSchema()) {
            return;
        }

        $this->removeFixture();

        parent::tearDown();
    }

    public function test_the_flag_values_zero_and_one_are_read_as_inactive_and_active(): void
    {
        $this->pdo->exec('UPDATE maa_language_core_languages SET is_active = 1 WHERE id = ' . self::VALID_ID);
        $repository = new PdoLanguageRepository($this->pdo);

        $active = $repository->getById(self::VALID_ID);
        self::assertNotNull($active);
        self::assertTrue($active->isActive);

        $this->pdo->exec('UPDATE maa_language_core_languages SET is_active = 0 WHERE id = ' . self::VALID_ID);

        $inactive = $repository->getById(self::VALID_ID);
        self::assertNotNull($inactive);
        self::assertFalse($inactive->isActive);
    }

    /** @return array<string, array{0: string}> */
    public static function invalidFlags(): array
    {
        return ['two' => ['2'], 'minus one' => ['-1'], 'larger' => ['127']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidFlags')]
    public function test_a_stored_flag_other_than_zero_or_one_raises_in_identity_and_context_reads(string $flag): void
    {
        $this->pdo->exec("INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (" . self::INVALID_ID . ", 'ZX Bad Flag', 'zxw', {$flag})");
        $languages = new PdoLanguageRepository($this->pdo);
        $context = new PdoLanguageContextQuery($this->pdo);

        $reads = [
            'getById' => static fn() => $languages->getById(self::INVALID_ID),
            'getByIdForUpdate' => static function () use ($languages) {
                return $languages->getByIdForUpdate(self::INVALID_ID);
            },
            'getByCode' => static fn() => $languages->getByCode('zxw'),
            'getByCodeForUpdate' => static fn() => $languages->getByCodeForUpdate('zxw'),
            'listAll' => static fn() => $languages->listAll(),
            'getByIdWithContext' => static fn() => $context->getByIdWithContext(self::INVALID_ID),
            'getByCodeWithContext' => static fn() => $context->getByCodeWithContext('ZXW'),
            'listAllWithContext' => static fn() => $context->listAllWithContext(),
        ];

        foreach ($reads as $name => $read) {
            $this->pdo->beginTransaction();
            try {
                $read();
                self::fail($name . ' must raise LanguageStorageException for is_active = ' . $flag);
            } catch (LanguageStorageException) {
                self::addToAssertionCount(1);
            } finally {
                $this->pdo->rollBack();
            }
        }
    }

    /** @return array<string, array{int}> */
    public static function errorModes(): array
    {
        return ['exception' => [PDO::ERRMODE_EXCEPTION], 'silent' => [PDO::ERRMODE_SILENT], 'warning' => [PDO::ERRMODE_WARNING]];
    }

    #[DataProvider('errorModes')]
    public function test_an_empty_stored_direction_raises_in_selector_context_settings_and_directory_entry_reads(int $errorMode): void
    {
        $this->pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, true);
        self::assertTrue($this->pdo->getAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY));
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, $errorMode);
        $this->pdo->exec('UPDATE maa_language_core_languages SET is_active = 1 WHERE id = ' . self::VALID_ID);
        $mode = IntegrationDatabase::scalar($this->pdo, 'SELECT @@SESSION.sql_mode');
        self::assertIsString($mode);
        $this->pdo->exec("SET SESSION sql_mode = ''");
        try {
            // A non-strict insert stores the invalid ENUM value as the empty ENUM value.
            $this->pdo->exec("INSERT INTO maa_language_core_language_settings (language_id, direction) VALUES (" . self::VALID_ID . ", 'sideways')");
        } finally {
            $this->pdo->exec('SET SESSION sql_mode = ' . $this->pdo->quote($mode));
        }
        self::assertSame('', IntegrationDatabase::scalar($this->pdo, 'SELECT direction FROM maa_language_core_language_settings WHERE language_id = ' . self::VALID_ID), 'the fixture must hold the empty ENUM value');

        $directory = new \Maatify\LanguageCore\Consumer\Repository\Pdo\PdoLanguageDirectoryReader($this->pdo);
        $context = new PdoLanguageContextQuery($this->pdo);
        $search = new PdoLanguageSearchReader($this->pdo);
        $reads = [
            'listActiveForSelect' => static fn() => $directory->listActiveForSelect(),
            'getByIdWithContext' => static fn() => $context->getByIdWithContext(self::VALID_ID),
            'listAllWithContext' => static fn() => $context->listAllWithContext(),
            'getByLanguageId' => fn() => (new PdoLanguageSettingsRepository($this->pdo))->getByLanguageId(self::VALID_ID),
            'getByLanguageCode' => fn() => (new PdoLanguageSettingsRepository($this->pdo))->getByLanguageCode('zxv'),
            'getByCodeWithContext' => static fn() => $context->getByCodeWithContext('zxv'),
            'findActiveByCode' => static fn() => $directory->findActiveByCode('zxv'),
            'findActiveById' => static fn() => $directory->findActiveById(self::VALID_ID),
            'search.getByCode' => static fn() => $search->getByCode('zxv'),
            'search codes' => static fn() => $search->search(new LanguageSearchCriteria(codes: ['zxv'])),
            'findDefaultActive' => static fn() => $directory->findDefaultActive(),
            'listActive' => static fn() => $directory->listActive(),
            'search.getById' => static fn() => $search->getById(self::VALID_ID),
            'search' => static fn() => $search->search(new LanguageSearchCriteria(ids: [self::VALID_ID])),
        ];

        foreach ($reads as $name => $read) {
            try {
                $read();
                self::fail($name . ' must raise LanguageStorageException for an empty stored direction');
            } catch (LanguageStorageException $failure) {
                self::assertSame(LanguageStorageException::class, $failure::class);
                self::assertNull($failure->getPrevious(), $name . ' must preserve the mapper failure, not wrap it');
            }
        }
    }

    public function test_a_language_without_a_settings_row_is_still_read_with_a_null_direction(): void
    {
        $dto = (new PdoLanguageContextQuery($this->pdo))->getByIdWithContext(self::VALID_ID);

        self::assertNotNull($dto);
        self::assertNull($dto->direction);
        $search = new PdoLanguageSearchReader($this->pdo);
        $entries = $search->search(new LanguageSearchCriteria(ids: [self::VALID_ID]));
        self::assertCount(1, $entries);
        foreach ([$search->getById(self::VALID_ID), ...$entries] as $entry) {
            self::assertNotNull($entry);
            self::assertFalse($entry->hasSettings());
            self::assertSame([null, null, null], [$entry->direction, $entry->icon, $entry->sortOrder]);
        }
    }

    private function removeFixture(): void
    {
        $this->pdo->exec('DELETE FROM maa_language_core_language_settings WHERE language_id IN (' . self::VALID_ID . ', ' . self::INVALID_ID . ')');
        $this->pdo->exec('DELETE FROM maa_language_core_languages WHERE id IN (' . self::VALID_ID . ', ' . self::INVALID_ID . ") OR code IN ('zxv', 'zxw')");
    }
}
