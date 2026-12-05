<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Exception\LanguageAlreadyExistsException;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;

/**
 * A duplicate code and a foreign-key error are classified the same way whether the connection throws
 * (`ERRMODE_EXCEPTION`) or stays silent (`ERRMODE_SILENT`, where `execute()` returns `false` and the driver's error is
 * in the statement's error info), on a real database with the real unique key and foreign key.
 */
final class LanguageCoreErrorModeIntegrationTest extends MariaDbTestCase
{
    private const FIRST_ID = 9401;
    private const SECOND_ID = 9402;

    private PDO $setup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setup = $this->pdo;
        $this->removeFixture();
        $this->setup->exec('INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (' . self::FIRST_ID . ", 'ZX First', 'zxf', 1), (" . self::SECOND_ID . ", 'ZX Second', 'zxg', 1)");
    }

    protected function tearDown(): void
    {
        if (!$this->ownsSchema()) {
            return;
        }

        if (isset($this->setup)) {
            $this->removeFixture();
        }

        parent::tearDown();
    }

    /** @return array<string, array{0: int}> */
    public static function errorModes(): array
    {
        return ['exceptions' => [PDO::ERRMODE_EXCEPTION], 'silent' => [PDO::ERRMODE_SILENT]];
    }

    #[DataProvider('errorModes')]
    public function test_creating_a_language_with_a_taken_code_is_a_duplicate_code_in_both_modes(int $mode): void
    {
        $this->expectException(LanguageAlreadyExistsException::class);

        (new PdoLanguageRepository($this->connection($mode)))->create('ZX Again', 'zxf', true, null);
    }

    #[DataProvider('errorModes')]
    public function test_changing_a_code_to_a_taken_one_is_a_duplicate_code_in_both_modes(int $mode): void
    {
        $repository = new PdoLanguageRepository($this->connection($mode));

        try {
            $repository->updateCode(self::SECOND_ID, 'zxf');
            self::fail('Expected LanguageAlreadyExistsException.');
        } catch (LanguageAlreadyExistsException) {
            self::assertSame('zxg', IntegrationDatabase::scalar($this->setup, 'SELECT code FROM maa_language_core_languages WHERE id = ' . self::SECOND_ID), 'the code stays unchanged');
        }
    }

    #[DataProvider('errorModes')]
    public function test_a_foreign_key_error_is_never_reported_as_a_duplicate_code(int $mode): void
    {
        $repository = new PdoLanguageRepository($this->connection($mode));

        try {
            $repository->create('ZX Orphan', 'zxh', true, 999999);
            self::fail('Expected the foreign-key failure.');
        } catch (LanguageAlreadyExistsException) {
            self::fail('A foreign-key error must not become a duplicate-code error.');
        } catch (PDOException|LanguageStorageException $e) {
            $driverError = $e instanceof PDOException ? $e : $e->getPrevious();
            self::assertInstanceOf(PDOException::class, $driverError);
            self::assertSame(1452, $driverError->errorInfo[1] ?? null);
            self::assertSame($mode === PDO::ERRMODE_EXCEPTION, $e instanceof PDOException);
        }
    }

    /** @return array<string, array{0: int}> */
    public static function allErrorModes(): array
    {
        return ['exceptions' => [PDO::ERRMODE_EXCEPTION], 'silent' => [PDO::ERRMODE_SILENT], 'warning' => [PDO::ERRMODE_WARNING]];
    }

    #[DataProvider('allErrorModes')]
    public function test_a_fallback_link_releases_its_lock_in_every_error_mode(int $mode): void
    {
        $repository = new PdoLanguageRepository($this->connection($mode));

        self::assertTrue($repository->linkFallbackUnlessCycle(self::FIRST_ID, self::SECOND_ID));
        self::assertSame(self::SECOND_ID, IntegrationDatabase::integer($this->setup, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . self::FIRST_ID));
        $name = "CONCAT('maatify_language_core_fallback:', MD5(COALESCE(DATABASE(), '')))";
        self::assertSame(1, IntegrationDatabase::integer($this->setup, 'SELECT IS_FREE_LOCK(' . $name . ')'), 'the change released its lock');
    }

    private function connection(int $mode): PDO
    {
        return IntegrationDatabase::another($mode);
    }

    private function removeFixture(): void
    {
        $this->setup->exec('DELETE FROM maa_language_core_languages WHERE id IN (' . self::FIRST_ID . ', ' . self::SECOND_ID . ") OR code IN ('zxf', 'zxg', 'zxh')");
    }
}
