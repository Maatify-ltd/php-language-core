<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Repository;

use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Repository\Pdo\PdoMatchedUpdate;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationFailureEvidenceDTO;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureSourceEnum;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationFailureStageEnum;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Source-level evidence (the operation's first failure and its persistence evidence are set directly; no native fault is
 * induced): the mapping decides from the evidence of THIS operation's own first failure and the two library exception
 * types, never from the class of an arbitrary Throwable.
 */
final class PdoMatchedUpdateTranslateTest extends TestCase
{
    /** @return array<string, array{\Throwable, MatchedMutationFailureSourceEnum, bool}> */
    public static function cases(): array
    {
        return [
            'engine failure detected by the library' => [self::engine('engine'), MatchedMutationFailureSourceEnum::LibraryDetected, true],
            'engine failure returned by the driver' => [self::engine('engine'), MatchedMutationFailureSourceEnum::DriverReturnedFailure, true],
            'attempt failure detected by the library (the second library type)' => [new TransactionExecutionException('handoff'), MatchedMutationFailureSourceEnum::LibraryDetected, true],
            'attempt failure returned by the driver' => [new TransactionExecutionException('handoff'), MatchedMutationFailureSourceEnum::DriverReturnedFailure, true],
            'same type thrown by an external call' => [new TransactionExecutionException('external'), MatchedMutationFailureSourceEnum::ExternalCallThrew, false],
            'same type, unattributed' => [new TransactionExecutionException('unattributed'), MatchedMutationFailureSourceEnum::Unattributed, false],
            'engine type, external' => [self::engine('external'), MatchedMutationFailureSourceEnum::ExternalCallThrew, false],
            'a configuration refusal even with library evidence' => [new InvalidTransactionConfigurationException('refused'), MatchedMutationFailureSourceEnum::LibraryDetected, false],
        ];
    }

    #[DataProvider('cases')]
    public function test_only_the_operations_own_library_or_driver_attributed_failure_of_the_two_library_types_is_translated(\Throwable $failure, MatchedMutationFailureSourceEnum $source, bool $translated): void
    {
        $update = self::operationWith($failure, $source);

        $result = $update->translate($failure);

        if ($translated) {
            self::assertInstanceOf(LanguageStorageException::class, $result);
            self::assertSame($failure, $result->getPrevious(), 'the real previous cause is kept');
        } else {
            self::assertSame($failure, $result, 'it escapes unchanged');
        }
    }

    public function test_a_failure_that_is_not_this_operations_first_failure_is_never_translated_even_of_the_same_type_and_evidence(): void
    {
        $own = new TransactionExecutionException('own');
        $update = self::operationWith($own, MatchedMutationFailureSourceEnum::LibraryDetected);
        $foreign = new TransactionExecutionException('foreign');

        self::assertSame($foreign, $update->translate($foreign));
    }

    private static function engine(string $message): MatchedMutationExecutionException
    {
        return new MatchedMutationExecutionException($message, MatchedMutationFailureStageEnum::Update);
    }

    private static function operationWith(\Throwable $failure, MatchedMutationFailureSourceEnum $source): PdoMatchedUpdate
    {
        $reflection = new \ReflectionClass(PdoMatchedUpdate::class);
        $update = $reflection->newInstanceWithoutConstructor();
        $settlement = (new \ReflectionClass(MatchedMutationSettlementDTO::class))->newInstanceWithoutConstructor();
        $reflection->getProperty('failure')->setValue($update, $failure);
        $reflection->getProperty('evidence')->setValue($update, new MatchedMutationFailureEvidenceDTO($source, null, null, null, null, false, $settlement));

        return $update;
    }
}
