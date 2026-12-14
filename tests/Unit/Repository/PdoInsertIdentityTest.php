<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Repository;

use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\LanguageSettingsRepositoryInterface;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Post-insert identity failures must never become a different positive id or reach a settings write. */
final class PdoInsertIdentityTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function validIds(): array
    {
        $cases = ['ordinary' => ['42'], 'one' => ['1'], 'signed INT max' => ['2147483647']];
        if (PHP_INT_SIZE === 8) {
            $cases['unsigned INT max'] = ['4294967295'];
            $cases['above signed INT'] = ['2147483648'];
        }
        return $cases;
    }

    /** @return array<string, array{string|false}> */
    public static function invalidIds(): array
    {
        $cases = [
            'false' => [false], 'empty' => [''], 'zero' => ['0'], 'negative' => ['-1'],
            'numeric prefix' => ['42invalid'], 'decimal' => ['42.5'], 'exponent' => ['4e2'],
            'leading zero' => ['042'], 'plus' => ['+42'], 'space' => [' 42'],
            // Decimal text, not integer overflow arithmetic; exceeds the active platform's PHP_INT_MAX.
            'unrepresentable' => [(string) PHP_INT_MAX . '0'],
        ];
        if (PHP_INT_SIZE === 4) {
            $cases['SQL valid but PHP unrepresentable'] = ['2147483648'];
        }
        return $cases;
    }

    #[DataProvider('validIds')]
    public function test_create_returns_the_exact_representable_positive_identity(string $rawId): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('prepare')->willReturn($this->successfulInsert());
        $pdo->expects(self::once())->method('lastInsertId')->willReturn($rawId);

        self::assertSame($rawId, (string) (new PdoLanguageRepository($pdo))->create('New', 'ne', true, null));
    }

    #[DataProvider('invalidIds')]
    public function test_create_refuses_an_invalid_or_unrepresentable_identity_after_one_insert(string|false $rawId): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('prepare')->willReturn($this->successfulInsert());
        $pdo->expects(self::once())->method('lastInsertId')->willReturn($rawId);
        $pdo->expects(self::never())->method('beginTransaction');
        $pdo->expects(self::never())->method('rollBack');
        $pdo->expects(self::never())->method('exec');

        try {
            $returned = (new PdoLanguageRepository($pdo))->create('New', 'ne', true, null);
            self::fail('Invalid identity returned as positive id: ' . $returned);
        } catch (LanguageStorageException $failure) {
            self::assertSame('Language storage operation failed (insert returned no id).', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }

    #[DataProvider('invalidIds')]
    public function test_service_never_mutates_settings_after_the_repository_rejects_an_identity(string|false $rawId): void
    {
        $lookup = $this->createStub(PDOStatement::class);
        $lookup->method('closeCursor')->willReturn(true);
        $lookup->method('execute')->willReturn(true);
        $lookup->method('fetch')->willReturn(false);
        $lookup->method('errorCode')->willReturn('00000');
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::exactly(2))->method('prepare')->willReturnOnConsecutiveCalls($lookup, $this->successfulInsert());
        $pdo->expects(self::once())->method('lastInsertId')->willReturn($rawId);
        $settings = $this->createMock(LanguageSettingsRepositoryInterface::class);
        $settings->expects(self::once())->method('getNextSortOrder')->willReturn(8);
        $settings->expects(self::never())->method('upsert');
        $settings->expects(self::never())->method('updateSortOrder');

        $this->expectException(LanguageStorageException::class);
        (new LanguageManagementService(new PdoLanguageRepository($pdo), $settings, createBoundary: static fn(callable $work): mixed => $work()))
            ->createLanguage(new CreateLanguageCommand('New', 'ne', TextDirectionEnum::Rtl, 'new.svg'));
    }

    public function test_a_throwable_from_last_insert_id_propagates_by_identity(): void
    {
        $original = new PDOException('lastInsertId failed');
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('prepare')->willReturn($this->successfulInsert());
        $pdo->expects(self::once())->method('lastInsertId')->willThrowException($original);

        try {
            (new PdoLanguageRepository($pdo))->create('New', 'ne', true, null);
            self::fail('Expected the original PDOException');
        } catch (PDOException $failure) {
            self::assertSame($original, $failure);
        }
    }

    /**
     * Simulated (not native) evidence: a successful INSERT followed by a close that throws the duplicate-key driver error
     * must propagate that exact failure, never become a duplicate code, and never reach another statement or id read.
     */
    public function test_a_close_failure_after_a_successful_insert_is_never_classified_as_a_duplicate(): void
    {
        $original = new PDOException('close failed');
        $original->errorInfo = ['23000', 1062, 'Duplicate entry'];
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())->method('execute')->willReturn(true);
        $statement->expects(self::once())->method('closeCursor')->willThrowException($original);
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('prepare')->willReturn($statement);
        $pdo->expects(self::never())->method('lastInsertId');
        $pdo->expects(self::never())->method('exec');

        try {
            (new PdoLanguageRepository($pdo))->create('New', 'ne', true, null);
            self::fail('Expected the close failure');
        } catch (PDOException $failure) {
            self::assertSame($original, $failure);
        }
    }

    /** Simulated evidence: a close the driver reports as failed is a storage failure, not a duplicate, and no id is read. */
    public function test_a_failed_close_after_a_successful_insert_is_a_storage_failure(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())->method('execute')->willReturn(true);
        $statement->expects(self::once())->method('closeCursor')->willReturn(false);
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('prepare')->willReturn($statement);
        $pdo->expects(self::never())->method('lastInsertId');

        $this->expectException(LanguageStorageException::class);
        $this->expectExceptionMessage('insert cursor');
        (new PdoLanguageRepository($pdo))->create('New', 'ne', true, null);
    }

    /** An INSERT that really reaches execute once; no simulated INSERT failure can mask an identity failure. */
    private function successfulInsert(): PDOStatement
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->method('closeCursor')->willReturn(true);
        $statement->expects(self::once())->method('execute')->with([
            'name' => 'New', 'code' => 'ne', 'is_active' => 1, 'fallback_language_id' => null,
        ])->willReturn(true);
        return $statement;
    }
}
