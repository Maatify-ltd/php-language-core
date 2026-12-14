<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionRunner;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\DTO\LanguageSettingsDTO;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Command\UpdateLanguageSettingsCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\LanguageSettingsRepositoryInterface;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

/** Initial position is an insert-only stored value, in every SQL/PDO mode and under caller-owned rollback. */
final class InitialSortOrderContractIntegrationTest extends MariaDbTestCase
{
    /** @return array<string, array{int, string}> */
    public static function modes(): array
    {
        $cases = [];
        foreach (LanguageCoreErrorModeIntegrationTest::allErrorModes() as $modeName => [$mode]) {
            foreach (['non-strict' => '', 'strict' => 'STRICT_ALL_TABLES'] as $sqlName => $sql) {
                $cases[$modeName . ' ' . $sqlName] = [$mode, $sql];
            }
        }
        return $cases;
    }

    #[DataProvider('modes')]
    public function test_insert_only_position_range_defaults_duplicates_and_fk(int $mode, string $sqlMode): void
    {
        $pdo = IntegrationDatabase::another($mode);
        $pdo->exec('SET SESSION sql_mode = ' . $pdo->quote($sqlMode));
        $settings = new PdoLanguageSettingsRepository($pdo);
        foreach ([-2147483647 - 1, -1, 0, 2147483647] as $index => $position) {
            $id = $this->addLanguage('Position', 'p' . $index);
            self::assertTrue($settings->upsert($id, TextDirectionEnum::Ltr, 'old.svg', $position));
            self::assertSame($position, $this->stored($settings, $id)->sortOrder);
            self::assertTrue($settings->upsert($id, TextDirectionEnum::Rtl, 'new.svg', 42));
            self::assertTrue($settings->upsert($id, TextDirectionEnum::Rtl, 'new.svg', 42), 'a duplicate no-op succeeds');
            $row = $settings->getByLanguageId($id);
            self::assertNotNull($row);
            self::assertSame([$position, TextDirectionEnum::Rtl, 'new.svg'], [$row->sortOrder, $row->direction, $row->icon]);
            self::assertTrue($settings->upsert($id, TextDirectionEnum::Ltr, null), 'legacy duplicate');
            self::assertSame($position, $this->stored($settings, $id)->sortOrder);
        }
        $legacy = $this->addLanguage('Legacy', 'le');
        self::assertTrue($settings->upsert($legacy, TextDirectionEnum::Ltr, null));
        self::assertSame(0, $this->stored($settings, $legacy)->sortOrder);
        if (PHP_INT_SIZE === 8) {
            foreach ([2147483647 + 1, -2147483647 - 2] as $outside) {
                foreach ([$legacy, 999] as $id) {
                    try {
                        $settings->upsert($id, TextDirectionEnum::Rtl, 'bad.svg', $outside);
                        self::fail('Expected pre-SQL range rejection, even on duplicate or missing FK');
                    } catch (LanguageCoreInvalidArgumentException $failure) {
                        self::assertStringContainsString('sort_order', $failure->getMessage());
                    }
                }
            }
        }
        self::assertSame(0, $this->stored($settings, $legacy)->sortOrder);
        self::assertNull($this->stored($settings, $legacy)->icon);
        // PDO warnings are deliberately allowed to return false here, not converted by a Host handler.
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            try {
                $settings->upsert(999, TextDirectionEnum::Ltr, null, 7);
                self::fail('Expected real foreign-key failure');
            } catch (PDOException|LanguageStorageException $failure) {
                self::assertSame($mode === PDO::ERRMODE_EXCEPTION, $failure instanceof PDOException);
                $driver = $failure instanceof PDOException ? $failure : $failure->getPrevious();
                self::assertInstanceOf(PDOException::class, $driver);
                self::assertSame(1452, IntegrationDatabase::driverCode($driver));
            }
        } finally {
            restore_error_handler();
        }
        self::assertFalse($pdo->inTransaction(), 'upsert never opens a transaction');
    }

    public function test_initialization_and_duplicate_updates_follow_caller_owned_rollback(): void
    {
        $bare = $this->addLanguage('Bare', 'ba');
        $settings = new PdoLanguageSettingsRepository($this->pdo);
        $service = new LanguageManagementService(new PdoLanguageRepository($this->pdo), $settings, createBoundary: fn(callable $work): mixed => (new PdoTransactionRunner($this->pdo))->run($work));
        $this->pdo->beginTransaction();
        try {
            $created = $service->createLanguage(new CreateLanguageCommand('Created', 'cr', TextDirectionEnum::Ltr, null));
            $service->updateLanguageSettings(new UpdateLanguageSettingsCommand($bare, TextDirectionEnum::Rtl, 'bare.svg'));
            self::assertSame(1, $this->stored($settings, $created)->sortOrder);
            self::assertSame(2, $this->stored($settings, $bare)->sortOrder);
            self::assertTrue($settings->upsert($bare, TextDirectionEnum::Ltr, 'changed.svg', 9));
            self::assertSame(2, $this->stored($settings, $bare)->sortOrder);
            self::assertTrue($this->pdo->inTransaction(), 'the service and repository did not commit caller work');
        } finally {
            $this->pdo->rollBack();
        }
        self::assertNull((new PdoLanguageRepository($this->pdo))->getByCode('cr'));
        self::assertNull($settings->getByLanguageId($bare));
        self::assertSame(1, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'));
    }

    public function test_a_host_warning_handler_throwable_leaves_upsert_unchanged(): void
    {
        $pdo = IntegrationDatabase::another(PDO::ERRMODE_WARNING);
        $failure = new \ErrorException('Host converted the PDO warning');
        set_error_handler(static function () use ($failure): never {
            throw $failure;
        }, E_WARNING);
        try {
            try {
                (new PdoLanguageSettingsRepository($pdo))->upsert(999, TextDirectionEnum::Ltr, null, 7);
                self::fail('Expected Host warning conversion');
            } catch (\ErrorException $caught) {
                self::assertSame($failure, $caught);
            }
        } finally {
            restore_error_handler();
        }
        self::assertFalse($pdo->inTransaction());
        self::assertSame([], $this->sortPositions());
    }

    private function stored(PdoLanguageSettingsRepository $settings, int $id): LanguageSettingsDTO
    {
        $row = $settings->getByLanguageId($id);
        self::assertNotNull($row);
        return $row;
    }

    public function test_a_real_settings_statement_failure_leaves_no_identity_through_the_boundary(): void
    {
        $real = new PdoLanguageSettingsRepository($this->pdo);
        $seam = $this->createMock(LanguageSettingsRepositoryInterface::class);
        $seam->expects(self::once())->method('getNextSortOrder')->willReturnCallback($real->getNextSortOrder(...));
        $seam->expects(self::once())->method('upsert')->with(self::anything(), TextDirectionEnum::Ltr, null, 1)->willReturnCallback($real->upsert(...));
        $seam->expects(self::never())->method('updateSortOrder');
        // A real settings SQL failure after the identity INSERT succeeded.
        $this->pdo->exec("CREATE TRIGGER refuse_settings BEFORE INSERT ON maa_language_core_language_settings FOR EACH ROW SIGNAL SQLSTATE '45000'");
        try {
            (new LanguageManagementService(new PdoLanguageRepository($this->pdo), $seam, createBoundary: fn(callable $work): mixed => (new PdoTransactionRunner($this->pdo))->run($work)))
                ->createLanguage(new CreateLanguageCommand('Partial', 'pa', TextDirectionEnum::Ltr, null));
            self::fail('Expected the real settings SQL failure');
        } catch (PDOException $failure) {
            self::assertSame(1644, IntegrationDatabase::driverCode($failure));
            self::assertNull((new PdoLanguageRepository($this->pdo))->getByCode('pa'), 'the identity INSERT was rolled back');
            self::assertFalse($this->pdo->inTransaction());
        }
    }
}
