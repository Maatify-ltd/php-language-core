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
 * Real duplicate-key and foreign-key failures are exercised in all three PDO error modes. In `ERRMODE_WARNING` the
 * FK witness suppresses the warning (false execute becomes `LanguageStorageException` with diagnostic PDO previous
 * carrying driver code 1452), or throws a `PDOException` or `LanguageStorageException` containing a fake duplicate
 * pair. In both throwing-handler cases the exact handler throwable escapes unchanged, including its existing previous
 * if any. The error mode is unchanged and no row is stored. The local warning handler is restored in `finally`.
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
        return ['exceptions' => [PDO::ERRMODE_EXCEPTION], 'silent' => [PDO::ERRMODE_SILENT], 'warning' => [PDO::ERRMODE_WARNING]];
    }

    #[DataProvider('errorModes')]
    public function test_creating_a_language_with_a_taken_code_is_a_duplicate_code_in_both_modes(int $mode): void
    {
        $this->expectException(LanguageAlreadyExistsException::class);

        $this->suppressingWarnings($mode, fn() => (new PdoLanguageRepository($this->connection($mode)))->create('ZX Again', 'zxf', true, null));
    }

    #[DataProvider('errorModes')]
    public function test_changing_a_code_to_a_taken_one_is_a_duplicate_code_in_both_modes(int $mode): void
    {
        $repository = new PdoLanguageRepository($this->connection($mode));

        try {
            $this->suppressingWarnings($mode, fn() => $repository->updateCode(self::SECOND_ID, 'zxf'));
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
            $this->suppressingWarnings($mode, fn() => $repository->create('ZX Orphan', 'zxh', true, 999999));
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

    /** Suppress `E_WARNING` only for `ERRMODE_WARNING` mode during callable dispatch; restore the handler in `finally`. */
    private function suppressingWarnings(int $mode, callable $fn): mixed
    {
        if ($mode === PDO::ERRMODE_WARNING) {
            set_error_handler(static fn(): bool => true, E_WARNING);
        }
        try {
            return $fn();
        } finally {
            if ($mode === PDO::ERRMODE_WARNING) {
                restore_error_handler();
            }
        }
    }

    /**
     * @return array<string, array{0: ?\Throwable}>
     */
    public static function fkWarningHandlerExceptions(): array
    {
        $pdoException = new PDOException('handler threw for FK warning');
        $pdoException->errorInfo = ['23000', 1062, 'fake duplicate pair'];

        $pdoPrevious = new PDOException('pdo previous carried by storage exception');
        $pdoPrevious->errorInfo = ['23000', 1062, 'fake pair'];

        return [
            'suppressed' => [null],
            'handler throws PDOException with fake 23000/1062 pair' => [$pdoException],
            'handler throws LanguageStorageException with PDO previous 23000/1062' => [LanguageStorageException::statementFailed('handler', $pdoPrevious)],
        ];
    }

    #[DataProvider('fkWarningHandlerExceptions')]
    public function test_a_fk_warning_in_errmode_warning_escapes_correctly_regardless_of_handler_type(?\Throwable $handlerException): void
    {
        // The same real FK failure (invalid fallback id 999999) in ERRMODE_WARNING with three handler configurations:
        // - suppressed: warning is suppressed; create() sees false → LanguageStorageException with PDO previous 1452.
        // - handler-PDOException: handler throws PDOException 23000/1062; mode guard prevents reclassification → exact object escapes.
        // - handler-LanguageStorageException: handler throws LanguageStorageException with PDO previous 23000/1062; not
        //   caught by the PDOException catch branch → exact object escapes unchanged.
        // In every case: error mode is unchanged and no row is stored.
        if ($handlerException !== null) {
            set_error_handler(static function () use ($handlerException): never {
                throw $handlerException;
            }, E_WARNING);
        } else {
            set_error_handler(static fn(): bool => true, E_WARNING);
        }

        $connection = $this->connection(PDO::ERRMODE_WARNING);

        try {
            (new PdoLanguageRepository($connection))->create('ZX FK WH', 'zxh', true, 999999);
            self::fail('Expected the foreign-key failure.');
        } catch (LanguageAlreadyExistsException) {
            self::fail('A FK warning must never become LanguageAlreadyExistsException.');
        } catch (LanguageStorageException $e) {
            if ($handlerException === null) {
                // suppressed configuration: library wraps the false return with the driver PDO cause
                $previous = $e->getPrevious();
                self::assertInstanceOf(PDOException::class, $previous);
                self::assertSame(1452, $previous->errorInfo[1] ?? null, 'driver code 1452 is preserved as the PDO previous');
            } else {
                // handler threw LanguageStorageException — exact same object must escape unchanged
                self::assertSame($handlerException, $e, 'the exact handler throwable escapes unchanged');
                $previous = $e->getPrevious();
                self::assertInstanceOf(PDOException::class, $previous, 'the handler exception carries its PDO previous');
                self::assertSame('23000', $previous->errorInfo[0] ?? null, 'fake SQLSTATE is preserved in the PDO previous');
                self::assertSame(1062, $previous->errorInfo[1] ?? null, 'fake driver code is preserved in the PDO previous');
            }
        } catch (\Throwable $e) {
            self::assertNotNull($handlerException, 'only handler-throws configurations raise a non-storage throwable');
            self::assertSame($handlerException, $e, 'the exact handler throwable escapes unchanged');
        } finally {
            restore_error_handler();
        }

        self::assertSame(PDO::ERRMODE_WARNING, $connection->getAttribute(PDO::ATTR_ERRMODE), 'error mode is unchanged after the failure');
        self::assertFalse(
            IntegrationDatabase::scalar($this->setup, "SELECT id FROM maa_language_core_languages WHERE code = 'zxh'"),
            'a failed FK insert stores no row',
        );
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
