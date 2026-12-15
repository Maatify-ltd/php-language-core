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
 * A duplicate code and a foreign-key error are classified the same way in all three PDO error modes, on a real
 * database with the real unique key and foreign key. `ERRMODE_WARNING` with a handler that throws a PDOException
 * carrying a 23000/1062 pair from a foreign-key E_WARNING must not be reclassified as a duplicate code.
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

    /** @return array<string, array{0: bool}> */
    public static function fkWarningHandlerModes(): array
    {
        return ['suppressed' => [false], 'handler throws fake 23000/1062 pair' => [true]];
    }

    #[DataProvider('fkWarningHandlerModes')]
    public function test_a_fk_warning_raises_correctly_in_both_handler_configurations(bool $handlerThrows): void
    {
        // The same real FK failure (invalid fallback id) in ERRMODE_WARNING with two handler configurations:
        // - suppressed: warning is suppressed; create() gets false → LanguageStorageException with PDO previous 1452.
        // - handler-throws: handler throws PDOException with 23000/1062; mode guard blocks reclassification.
        $handlerException = null;
        if ($handlerThrows) {
            $handlerException = new PDOException('handler threw for FK warning');
            $handlerException->errorInfo = ['23000', 1062, 'fake duplicate pair'];
            set_error_handler(static function () use ($handlerException): never {
                throw $handlerException;
            }, E_WARNING);
        } else {
            set_error_handler(static fn(): bool => true, E_WARNING);
        }

        try {
            (new PdoLanguageRepository($this->connection(PDO::ERRMODE_WARNING)))->create('ZX FK WH', 'zxh', true, 999999);
            self::fail('Expected the foreign-key failure.');
        } catch (LanguageAlreadyExistsException) {
            self::fail('A FK warning must never become LanguageAlreadyExistsException.');
        } catch (PDOException $e) {
            self::assertTrue($handlerThrows, 'only the handler-throws configuration escapes as PDOException');
            self::assertSame($handlerException, $e, 'the exact handler throwable escapes unchanged');
        } catch (LanguageStorageException $e) {
            self::assertFalse($handlerThrows, 'only the suppressed configuration raises LanguageStorageException');
            $previous = $e->getPrevious();
            self::assertInstanceOf(PDOException::class, $previous);
            self::assertSame(1452, $previous->errorInfo[1] ?? null, 'driver code 1452 is preserved as the PDO previous');
        } finally {
            restore_error_handler();
        }
    }

    public function test_a_warning_handler_that_throws_a_fake_duplicate_pair_on_a_fk_error_escapes_unchanged(): void
    {
        // A warning handler may throw a PDOException with SQLSTATE 23000/1062 when the real failure is a FK violation
        // (1452). The mode check in create() must prevent this from being reclassified as LanguageAlreadyExistsException.
        $handlerException = new PDOException('handler threw for FK warning');
        $handlerException->errorInfo = ['23000', 1062, 'fake duplicate pair from handler'];

        set_error_handler(static function () use ($handlerException): never {
            throw $handlerException;
        }, E_WARNING);

        try {
            (new PdoLanguageRepository($this->connection(PDO::ERRMODE_WARNING)))->create('ZX Handler', 'zxw', true, 999999);
            self::fail('Expected the handler\'s exception to escape.');
        } catch (LanguageAlreadyExistsException) {
            self::fail('A handler PDOException with 23000/1062 from a FK E_WARNING must not become a duplicate-code error.');
        } catch (PDOException $caught) {
            self::assertSame($handlerException, $caught, 'the exact handler throwable escapes unchanged');
        } finally {
            restore_error_handler();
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
