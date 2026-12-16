<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Enum;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum;
use Maatify\LanguageCore\Enum\LanguageSearchOrderEnum;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins all three package enums: the `LanguageCoreErrorCodeEnum` case names and serialized values that other systems
 * read; the `TextDirectionEnum` column-value and round-trip assertions; and the `LanguageSearchOrderEnum` documented
 * case set. Each enum has its own test method.
 */
final class EnumsTest extends TestCase
{
    public function test_the_text_direction_values_are_the_column_values(): void
    {
        self::assertSame(['ltr', 'rtl'], array_map(static fn(TextDirectionEnum $d): string => $d->value, TextDirectionEnum::cases()));
        self::assertSame(TextDirectionEnum::Rtl, TextDirectionEnum::from('rtl'));
    }

    /** @return array<string, array{string}> */
    public static function notADirection(): array
    {
        return ['upper case' => ['RTL'], 'mixed case' => ['Ltr'], 'empty' => [''], 'padded' => [' ltr'], 'other' => ['sideways']];
    }

    #[DataProvider('notADirection')]
    public function test_a_direction_is_matched_exactly_the_caller_normalizes_the_case(string $value): void
    {
        self::assertNull(TextDirectionEnum::tryFrom($value));
    }

    public function test_the_search_orders_are_exactly_the_documented_four(): void
    {
        self::assertSame(
            ['ById', 'ByCode', 'BySortOrderThenId', 'BySortOrderThenName'],
            array_map(static fn(LanguageSearchOrderEnum $o): string => $o->name, LanguageSearchOrderEnum::cases()),
        );
    }

    /**
     * The PascalCase case names (PER Coding Style 3.1 section 9) must never change a stored or serialized value: this
     * pins every case of `LanguageCoreErrorCodeEnum` to its exact string, so a rename of a case can only pass this
     * test if the wire and column value stayed the same.
     */
    public function test_the_error_code_case_names_are_pascal_case_and_every_value_is_pinned(): void
    {
        $pinned = [
            'LanguageAlreadyExists' => 'LANGUAGE_ALREADY_EXISTS',
            'LanguageNotFound' => 'LANGUAGE_NOT_FOUND',
            'InvalidLanguageFallback' => 'INVALID_LANGUAGE_FALLBACK',
            'LanguageCreateFailed' => 'LANGUAGE_CREATE_FAILED',
            'LanguageUpdateFailed' => 'LANGUAGE_UPDATE_FAILED',
            'LanguageStorageFailed' => 'LANGUAGE_STORAGE_FAILED',
            'LanguageErrorPolicyInvalid' => 'LANGUAGE_ERROR_POLICY_INVALID',
        ];

        $actual = [];
        foreach (LanguageCoreErrorCodeEnum::cases() as $case) {
            self::assertInstanceOf(ErrorCodeInterface::class, $case);
            self::assertSame($case->value, $case->getValue());
            $actual[$case->name] = $case->value;
        }

        self::assertSame($pinned, $actual, 'case name => string value, in declaration order');
        self::assertSame(array_values($pinned), array_values(array_unique($pinned)));
    }

    public function test_the_text_direction_case_names_are_pascal_case_and_every_value_is_pinned(): void
    {
        $actual = [];
        foreach (TextDirectionEnum::cases() as $case) {
            $actual[$case->name] = $case->value;
        }

        self::assertSame(['Ltr' => 'ltr', 'Rtl' => 'rtl'], $actual);
        self::assertSame(TextDirectionEnum::Ltr, TextDirectionEnum::from('ltr'));
        self::assertSame(TextDirectionEnum::Rtl, TextDirectionEnum::from('rtl'));
    }
}
