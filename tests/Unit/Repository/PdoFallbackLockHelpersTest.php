<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Repository;

use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * HELPER-LEVEL, SIMULATED evidence (statement doubles through Reflection; not the public fallback operation and not native
 * fault injection) for the obligations of the retired PDO-double lifecycle suite that DEC-014 keeps: only an affirmative
 * acquisition/release result and a confirmed cursor close are a normal result, and a genuine throw keeps its identity.
 * The public operation's native boundaries are in `MatchedMutationFailureIntegrationTest`.
 */
final class PdoFallbackLockHelpersTest extends TestCase
{
    private const NAME = "'maatify_test_lock'";

    /** @return array<string, array{mixed, bool}> */
    public static function results(): array
    {
        return [
            'integer one' => [1, true],
            'string one' => ['1', true],
            'zero (not acquired / not released)' => [0, false],
            'string zero' => ['0', false],
            'null (lock not held)' => [null, false],
            'false' => [false, false],
            'two' => [2, false],
            'malformed text' => ['yes', false],
        ];
    }

    #[DataProvider('results')]
    public function test_only_an_affirmative_release_result_is_a_normal_result(mixed $value, bool $affirmative): void
    {
        $repository = new PdoLanguageRepository($this->connectionReturning(['released' => $value], true));

        $this->assertOutcome($affirmative, fn() => $this->invoke($repository, 'releaseFallbackLock'));
    }

    #[DataProvider('results')]
    public function test_only_an_affirmative_acquisition_result_starts_the_work(mixed $value, bool $affirmative): void
    {
        $repository = new PdoLanguageRepository($this->connectionReturning(['acquired' => $value], true));

        $this->assertOutcome($affirmative, fn() => $this->invoke($repository, 'acquireFallbackLock'));
    }

    public function test_a_release_without_a_result_row_is_not_a_normal_result(): void
    {
        $repository = new PdoLanguageRepository($this->connectionReturning(false, true));

        $this->assertOutcome(false, fn() => $this->invoke($repository, 'releaseFallbackLock'));
    }

    public function test_a_release_close_that_is_not_confirmed_is_not_a_normal_result(): void
    {
        $repository = new PdoLanguageRepository($this->connectionReturning(['released' => 1], false));

        $this->assertOutcome(false, fn() => $this->invoke($repository, 'releaseFallbackLock'));
    }

    public function test_an_acquisition_close_that_is_not_confirmed_is_not_a_normal_result(): void
    {
        $repository = new PdoLanguageRepository($this->connectionReturning(['acquired' => 1], false));

        $this->assertOutcome(false, fn() => $this->invoke($repository, 'acquireFallbackLock'));
    }

    public function test_a_release_read_that_throws_keeps_the_exact_exception(): void
    {
        $original = new PDOException('read failed');
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('fetch')->willThrowException($original);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willReturn($statement);

        try {
            $this->invoke(new PdoLanguageRepository($pdo), 'releaseFallbackLock');
            self::fail('The read failure must propagate.');
        } catch (PDOException $caught) {
            self::assertSame($original, $caught);
        }
    }

    public function test_a_locking_read_whose_close_is_not_confirmed_stops_the_chain(): void
    {
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('execute')->willReturn(true);
        $statement->method('fetch')->willReturn(['fallback_language_id' => null]);
        $statement->method('errorCode')->willReturn('00000');
        $statement->method('closeCursor')->willReturn(false);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturn($statement);

        $this->expectException(LanguageStorageException::class);
        $this->invoke(new PdoLanguageRepository($pdo), 'lockedFallbackOf', 1);
    }

    private function assertOutcome(bool $expectNormal, callable $call): void
    {
        try {
            $call();
            self::assertTrue($expectNormal, 'a non-affirmative result must not be a normal result');
        } catch (LanguageStorageException) {
            self::assertFalse($expectNormal, 'an affirmative result must be a normal result');
        }
    }

    /** @param array<string, mixed>|false $row */
    private function connectionReturning(array|false $row, bool $closes): PDO
    {
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('execute')->willReturn(true);
        $statement->method('fetch')->willReturn($row);
        $statement->method('errorCode')->willReturn('00000');
        $statement->method('closeCursor')->willReturn($closes);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willReturn($statement);
        $pdo->method('prepare')->willReturn($statement);

        return $pdo;
    }

    private function invoke(PdoLanguageRepository $repository, string $method, mixed ...$arguments): mixed
    {
        $helper = new \ReflectionMethod($repository, $method);

        return $helper->invoke($repository, ...($method === 'lockedFallbackOf' ? $arguments : [self::NAME]));
    }
}
