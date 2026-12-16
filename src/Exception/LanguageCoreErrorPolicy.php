<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Exception;

use Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum;
use Maatify\Exceptions\Contracts\ErrorCategoryInterface;
use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Contracts\ErrorPolicyInterface;
use Maatify\Exceptions\Policy\DefaultErrorPolicy;

/**
 * Error policy of this package: validates code/category pairs for the four mapped categories and delegates severity to
 * the default policy. Singleton — obtain via {@see instance()}.
 *
 * `validate` restricts four categories (CONFLICT, NOT_FOUND, BUSINESS_RULE, SYSTEM); codes used under any other
 * category pass without restriction. A code that is listed under its category passes silently. A code used under a
 * mapped category it is not registered for throws {@see LanguageCoreErrorPolicyException}. `severity` delegates to
 * {@see DefaultErrorPolicy} unconditionally.
 */
final class LanguageCoreErrorPolicy implements ErrorPolicyInterface
{
    private static ?self $instance = null;

    private function __construct() {}

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /** For the four mapped categories rejects a code not in the allowed set with {@see LanguageCoreErrorPolicyException}; other categories are unrestricted by this policy. */
    public function validate(
        ErrorCodeInterface $code,
        ErrorCategoryInterface $category,
    ): void {
        $allowed = self::allowedCodesByCategory();
        $categoryId = $category->getValue();
        $codeId = $code->getValue();

        if (!isset($allowed[$categoryId])) {
            return;
        }

        if (!in_array($codeId, $allowed[$categoryId], true)) {
            throw new LanguageCoreErrorPolicyException(sprintf(
                'Error code "%s" is not allowed for category "%s" in LanguageCore policy.',
                $codeId,
                $categoryId,
            ));
        }
    }

    /** Delegates category severity unchanged to {@see DefaultErrorPolicy}. */
    public function severity(ErrorCategoryInterface $category): int
    {
        return DefaultErrorPolicy::default()->severity($category);
    }

    /**
     * @return array<string,array<int,string>>
     */
    private static function allowedCodesByCategory(): array
    {
        return [
            'CONFLICT' => [
                LanguageCoreErrorCodeEnum::LanguageAlreadyExists->getValue(),
            ],
            'NOT_FOUND' => [
                LanguageCoreErrorCodeEnum::LanguageNotFound->getValue(),
            ],
            'BUSINESS_RULE' => [
                LanguageCoreErrorCodeEnum::InvalidLanguageFallback->getValue(),
            ],
            'SYSTEM' => [
                LanguageCoreErrorCodeEnum::LanguageCreateFailed->getValue(),
                LanguageCoreErrorCodeEnum::LanguageUpdateFailed->getValue(),
                LanguageCoreErrorCodeEnum::LanguageStorageFailed->getValue(),
                LanguageCoreErrorCodeEnum::LanguageErrorPolicyInvalid->getValue(),
            ],
        ];
    }
}
