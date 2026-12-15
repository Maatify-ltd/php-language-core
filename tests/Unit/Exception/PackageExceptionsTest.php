<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Exception;

use Maatify\Exceptions\Enum\ErrorCategoryEnum;
use Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum;
use Maatify\LanguageCore\Exception\LanguageAlreadyExistsException;
use Maatify\LanguageCore\Exception\LanguageCoreErrorPolicy;
use Maatify\LanguageCore\Exception\LanguageCoreErrorPolicyException;
use Maatify\LanguageCore\Exception\LanguageCoreExceptionInterface;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;
use Maatify\LanguageCore\Exception\LanguageCreateFailedException;
use Maatify\LanguageCore\Exception\LanguageInvalidFallbackException;
use Maatify\LanguageCore\Exception\LanguageNotFoundException;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Exception\LanguageCoreConflictException;
use Maatify\LanguageCore\Exception\LanguageUpdateFailedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;
use Maatify\Exceptions\Contracts\ApiAwareExceptionInterface;
use Maatify\Exceptions\Exception\MaatifyException;
use Maatify\LanguageCore\Repository\Pdo\PdoStatements;

/**
 * The package exceptions and their error policy (Unit): each exception keeps its error code, category, HTTP status and
 * message shape, and the policy accepts exactly the codes it lists for a category.
 */
final class PackageExceptionsTest extends TestCase
{
    /**
     * @return array<string, array{Throwable, string, string, int, bool, string}>
     *         exception, error code, category, HTTP status, safe to show, message
     */
    public static function exceptions(): array
    {
        return [
            'not found' => [new LanguageNotFoundException(5), 'LANGUAGE_NOT_FOUND', 'NOT_FOUND', 404, true, 'Language not found (5).'],
            'not found by a string identifier' => [new LanguageNotFoundException('xx'), 'LANGUAGE_NOT_FOUND', 'NOT_FOUND', 404, true, 'Language not found (xx).'],
            'already exists' => [new LanguageAlreadyExistsException('en'), 'LANGUAGE_ALREADY_EXISTS', 'CONFLICT', 409, true, 'Language with code "en" already exists.'],
            'invalid fallback' => [new LanguageInvalidFallbackException(3), 'INVALID_LANGUAGE_FALLBACK', 'BUSINESS_RULE', 422, true, 'Language 3 cannot be its own fallback.'],
            'invalid fallback (cycle)' => [new LanguageInvalidFallbackException(3, 5), 'INVALID_LANGUAGE_FALLBACK', 'BUSINESS_RULE', 422, true, 'Language 3 cannot have language 5 as its fallback: the fallback chain would come back to it.'],
            'create failed' => [new LanguageCreateFailedException(), 'LANGUAGE_CREATE_FAILED', 'SYSTEM', 500, false, 'Failed to create language.'],
            'update failed' => [new LanguageUpdateFailedException('name'), 'LANGUAGE_UPDATE_FAILED', 'SYSTEM', 500, false, 'Failed to update language (name).'],
            'storage: statement failed' => [LanguageStorageException::statementFailed('create'), 'LANGUAGE_STORAGE_FAILED', 'SYSTEM', 500, false, 'Language storage operation failed (create).'],
            'storage: ordering statement failed' => [LanguageStorageException::statementFailed('getNextSortOrder'), 'LANGUAGE_STORAGE_FAILED', 'SYSTEM', 500, false, 'Language storage operation failed (getNextSortOrder).'],
            'storage: unreadable row' => [LanguageStorageException::unreadableRow('maa_language_core_languages'), 'LANGUAGE_STORAGE_FAILED', 'SYSTEM', 500, false, 'A stored row of "maa_language_core_languages" cannot be read as a language record.'],
            'invalid argument' => [new LanguageCoreInvalidArgumentException('ids', 'bad'), 'INVALID_ARGUMENT', 'VALIDATION', 400, true, 'Invalid ids: bad.'],
            'error policy invalid' => [new LanguageCoreErrorPolicyException('Error code "LANGUAGE_NOT_FOUND" is not allowed for category "SYSTEM" in LanguageCore policy.'), 'LANGUAGE_ERROR_POLICY_INVALID', 'SYSTEM', 500, false, 'Error code "LANGUAGE_NOT_FOUND" is not allowed for category "SYSTEM" in LanguageCore policy.'],
        ];
    }

    #[DataProvider('exceptions')]
    public function test_each_exception_keeps_its_code_category_status_and_message(Throwable $exception, string $code, string $category, int $status, bool $safe, string $message): void
    {
        self::assertInstanceOf(LanguageCoreExceptionInterface::class, $exception);
        self::assertInstanceOf(\Maatify\Exceptions\Exception\MaatifyException::class, $exception);
        self::assertSame($code, $exception->getErrorCode()->getValue());
        self::assertSame($category, $exception->getCategory()->getValue());
        self::assertSame($status, $exception->getHttpStatus());
        self::assertSame($safe, $exception->isSafe());
        self::assertFalse($exception->isRetryable());
        self::assertSame($message, $exception->getMessage());
    }

    public function test_the_duplicate_code_exception_and_the_storage_exception_keep_their_previous_exception(): void
    {
        $driver = new RuntimeException('driver');

        self::assertSame($driver, (new LanguageAlreadyExistsException('en', $driver))->getPrevious());
        self::assertSame($driver, LanguageStorageException::statementFailed('update', $driver)->getPrevious());
        self::assertNull(LanguageStorageException::statementFailed('update')->getPrevious());
    }

    public function test_already_exists_keeps_conflict_category_and_409_when_its_previous_is_an_api_aware_system_exception(): void
    {
        $previous = LanguageStorageException::statementFailed('update');
        self::assertInstanceOf(ApiAwareExceptionInterface::class, $previous, 'LanguageStorageException is SYSTEM/500 and ApiAwareExceptionInterface');

        // E22-01 BASE regression (narrow execution against BASE 10622f6c2d9e in an isolated worktree, 2026-12-16):
        // `new LanguageAlreadyExistsException('en', $previous)` with a SYSTEM/500 LanguageStorageException previous
        // → category SYSTEM, HTTP 500 (RED — DefaultEscalationPolicy escalated CONFLICT to SYSTEM when the previous
        // exception was ApiAwareExceptionInterface with SYSTEM severity). HEAD GREEN: CONFLICT/409 preserved below.
        // The anonymous structural control demonstrates the same DefaultEscalationPolicy escalation path directly.
        $red = new class ('', 0, $previous) extends LanguageCoreConflictException {
            protected function defaultErrorCode(): \Maatify\Exceptions\Contracts\ErrorCodeInterface
            {
                return \Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum::LanguageAlreadyExists;
            }
        };
        self::assertSame('SYSTEM', $red->getCategory()->getValue(), 'RED: DefaultEscalationPolicy escalates CONFLICT to SYSTEM when previous is SYSTEM/500');
        self::assertSame(500, $red->getHttpStatus(), 'RED: status escalates to 500');

        // GREEN (E22-01 fix): LanguageAlreadyExistsEscalationPolicy keeps CONFLICT/409 regardless of previous severity.
        $exception = new LanguageAlreadyExistsException('en', $previous);

        self::assertSame('CONFLICT', $exception->getCategory()->getValue(), 'GREEN: noop policy preserves CONFLICT regardless of previous severity');
        self::assertSame(409, $exception->getHttpStatus(), 'GREEN: 409 is preserved regardless of previous HTTP status');
        self::assertSame($previous, $exception->getPrevious());
    }

    public function test_constructing_a_package_exception_with_a_mismatched_code_raises_a_policy_exception(): void
    {
        // E22-02 BASE regression (same isolated worktree 10622f6c2d9e, 2026-12-16): the anonymous SYSTEM subclass
        // with LanguageNotFound override raised LogicException (RED — no LanguageCoreErrorPolicyException at BASE).
        // HEAD GREEN: LanguageCoreErrorPolicyException raised with SYSTEM/500 and LANGUAGE_ERROR_POLICY_INVALID code.
        // E22-02: MaatifyException::validateErrorCodeOverride calls the injected LanguageCoreErrorPolicy.
        // LanguageNotFound (NOT_FOUND) is not allowed for a SYSTEM exception; the policy raises LanguageCoreErrorPolicyException
        // (before E22-02 this was LogicException — a non-package, non-API-aware exception).
        try {
            new class ('', 0, null, \Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum::LanguageNotFound) extends \Maatify\LanguageCore\Exception\LanguageCoreSystemException {
                protected function defaultErrorCode(): \Maatify\Exceptions\Contracts\ErrorCodeInterface
                {
                    return \Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum::LanguageStorageFailed;
                }
            };
            self::fail('Expected LanguageCoreErrorPolicyException for a SYSTEM exception with a NOT_FOUND override code.');
        } catch (LanguageCoreErrorPolicyException $e) {
            self::assertSame('LANGUAGE_ERROR_POLICY_INVALID', $e->getErrorCode()->getValue());
            self::assertSame('SYSTEM', $e->getCategory()->getValue());
            self::assertSame(500, $e->getHttpStatus());
            self::assertFalse($e->isSafe());
            self::assertFalse($e->isRetryable());
            self::assertInstanceOf(LanguageCoreExceptionInterface::class, $e);
            self::assertInstanceOf(MaatifyException::class, $e, 'policy exception is on the common Maatify hierarchy');
            self::assertStringContainsString('LANGUAGE_NOT_FOUND', $e->getMessage(), 'diagnostic: rejected code named in message');
            self::assertStringContainsString('SYSTEM', $e->getMessage(), 'diagnostic: target category named in message');
        }
    }

    public function test_INSERT_duplicate_misclassification_is_corrected(): void
    {
        // E22-03 BASE regression (narrow execution against BASE 10622f6c2d9e in an isolated worktree, 2026-12-16):
        // `PdoStatements::isDuplicateKey()` at BASE used `is_scalar($code) && (int)$code === 1062`, which coerces
        // floats and non-canonical strings: isDuplicateKey(PDOException{errorInfo=['23000',1062.0,'msg']}) returned true
        // (RED — float 1062.0 misclassified as duplicate); same for non-canonical '1062.0' and float 1062.9.
        // Verification command: `php scripts/e22_03_base.php` → 3/3 FAIL at BASE.
        // HEAD GREEN: isDuplicateKeyRaw(['23000', 1062.0, 'msg']) = false; ['23000', '1062.0', 'msg'] = false;
        //             ['23000', 1062.9, 'msg'] = false; ['23000', 1062, 'msg'] = true; ['23000', '1062', 'msg'] = true.
        // The PdoStatementsDuplicateKeyTest data-provider cases cover these exact values.
        self::assertFalse(PdoStatements::isDuplicateKeyRaw(['23000', 1062.0, 'msg']), 'float 1062.0 must not be a duplicate (RED at BASE: coerced to 1062)');
        self::assertFalse(PdoStatements::isDuplicateKeyRaw(['23000', '1062.0', 'msg']), "non-canonical '1062.0' must not be a duplicate (RED at BASE: coerced to 1062)");
        self::assertFalse(PdoStatements::isDuplicateKeyRaw(['23000', 1062.9, 'msg']), 'float 1062.9 must not be a duplicate (RED at BASE: coerced to 1062)');
        self::assertTrue(PdoStatements::isDuplicateKeyRaw(['23000', 1062, 'msg']), 'int 1062 must be a duplicate (GREEN baseline)');
        self::assertTrue(PdoStatements::isDuplicateKeyRaw(['23000', '1062', 'msg']), "string '1062' must be a duplicate (GREEN baseline)");
    }

    public function test_every_error_code_belongs_to_exactly_one_category_of_the_policy(): void
    {
        $policy = LanguageCoreErrorPolicy::instance();
        $categories = [ErrorCategoryEnum::CONFLICT, ErrorCategoryEnum::NOT_FOUND, ErrorCategoryEnum::BUSINESS_RULE, ErrorCategoryEnum::SYSTEM];

        foreach (LanguageCoreErrorCodeEnum::cases() as $code) {
            $accepted = [];
            foreach ($categories as $category) {
                try {
                    $policy->validate($code, $category);
                    $accepted[] = $category->value;
                } catch (LanguageCoreErrorPolicyException) {
                    // not allowed in this category
                }
            }

            self::assertCount(1, $accepted, $code->value . ' must be allowed in exactly one category: ' . implode(', ', $accepted));
        }
    }

    public function test_the_policy_names_the_code_and_the_category_when_it_refuses_a_pair(): void
    {
        $this->expectException(LanguageCoreErrorPolicyException::class);
        $this->expectExceptionMessage('Error code "LANGUAGE_NOT_FOUND" is not allowed for category "SYSTEM" in LanguageCore policy.');

        LanguageCoreErrorPolicy::instance()->validate(LanguageCoreErrorCodeEnum::LanguageNotFound, ErrorCategoryEnum::SYSTEM);
    }

    public function test_the_policy_does_not_restrict_a_category_it_does_not_list(): void
    {
        $this->expectNotToPerformAssertions();

        LanguageCoreErrorPolicy::instance()->validate(LanguageCoreErrorCodeEnum::LanguageNotFound, ErrorCategoryEnum::VALIDATION);
    }

    public function test_the_policy_is_one_shared_instance_and_ranks_severity_like_the_default(): void
    {
        self::assertSame(LanguageCoreErrorPolicy::instance(), LanguageCoreErrorPolicy::instance());
        $default = \Maatify\Exceptions\Policy\DefaultErrorPolicy::default();

        foreach (ErrorCategoryEnum::cases() as $category) {
            self::assertSame($default->severity($category), LanguageCoreErrorPolicy::instance()->severity($category), $category->value);
        }
    }
}
