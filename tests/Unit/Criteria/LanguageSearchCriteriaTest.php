<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Criteria;

use Maatify\LanguageCore\DTO\LanguageDirectoryEntryDTO;
use Maatify\LanguageCore\Management\Criteria\LanguageSearchCriteria;
use Maatify\LanguageCore\Enum\LanguageSearchOrderEnum;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageCoreExceptionInterface;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The read contracts' value types (no database): a criteria object refuses an invalid filter at construction,
 * the number of ids is not limited (the registry has no declared maximum), and the entry DTO has a stable shape.
 */
final class LanguageSearchCriteriaTest extends TestCase
{
    public function test_the_default_criteria_match_everything_ordered_by_id(): void
    {
        $criteria = new LanguageSearchCriteria();

        self::assertSame([], $criteria->ids);
        self::assertSame([], $criteria->codes);
        self::assertNull($criteria->code);
        self::assertNull($criteria->codeContains);
        self::assertNull($criteria->nameContains);
        self::assertNull($criteria->text);
        self::assertNull($criteria->isActive);
        self::assertNull($criteria->direction);
        self::assertFalse($criteria->requireSettings);
        self::assertSame(LanguageSearchOrderEnum::ById, $criteria->order);
    }

    public function test_every_filter_is_kept_as_supplied(): void
    {
        $criteria = new LanguageSearchCriteria(
            ids: [3, 1],
            code: 'ar',
            codeContains: 'a',
            nameContains: 'Arab',
            text: 'ar',
            isActive: false,
            direction: TextDirectionEnum::Rtl,
            requireSettings: true,
            order: LanguageSearchOrderEnum::BySortOrderThenName,
        );

        self::assertSame([3, 1], $criteria->ids);
        self::assertSame('ar', $criteria->code);
        self::assertSame('a', $criteria->codeContains);
        self::assertSame('Arab', $criteria->nameContains);
        self::assertSame('ar', $criteria->text);
        self::assertFalse($criteria->isActive);
        self::assertSame(TextDirectionEnum::Rtl, $criteria->direction);
        self::assertTrue($criteria->requireSettings);
        self::assertSame(LanguageSearchOrderEnum::BySortOrderThenName, $criteria->order);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function invalidFilters(): array
    {
        return [
            'id zero' => [['ids' => [1, 0]], 'ids'],
            'id negative' => [['ids' => [-4]], 'ids'],
            'ids not integers' => [['ids' => ['1']], 'ids'],
            'ids not a list' => [['ids' => [5 => 1]], 'ids'],
            'empty code' => [['code' => ''], 'code'],
            'empty code fragment' => [['codeContains' => ''], 'code fragment'],
            'empty name fragment' => [['nameContains' => ''], 'name fragment'],
            'empty text' => [['text' => ''], 'text'],
            'codes not a list' => [['codes' => [1 => 'en']], 'codes'],
            'codes with an empty member' => [['codes' => ['en', '']], 'codes'],
            'codes with an integer member' => [['codes' => ['en', 12]], 'codes'],
            'codes with a null member' => [['codes' => [null]], 'codes'],
            'codes with invalid UTF-8' => [['codes' => ["\xC3\x28"]], 'codes'],
        ];
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('invalidFilters')]
    public function test_an_invalid_filter_is_refused_when_the_criteria_are_built(array $arguments, string $field): void
    {
        try {
            (new \ReflectionClass(LanguageSearchCriteria::class))->newInstanceArgs($arguments);
            self::fail('Expected LanguageCoreInvalidArgumentException for ' . $field);
        } catch (LanguageCoreInvalidArgumentException $e) {
            self::assertInstanceOf(LanguageCoreExceptionInterface::class, $e);
            self::assertStringContainsString($field, $e->getMessage());
        }
    }

    public function test_codes_are_the_last_constructor_parameter_and_are_kept_exactly_as_supplied(): void
    {
        $parameters = (new \ReflectionMethod(LanguageSearchCriteria::class, '__construct'))->getParameters();
        $last = end($parameters);
        self::assertInstanceOf(\ReflectionParameter::class, $last);
        self::assertSame('codes', $last->getName());
        self::assertSame([], $last->getDefaultValue());

        $supplied = ['EN', ' en ', '0123', '1e2', 'e%n_', 'ar-EG', 'en', 'ß', str_repeat('x', 300), 'EN'];
        $criteria = new LanguageSearchCriteria(ids: [2], code: 'ar', codes: $supplied);
        self::assertSame($supplied, $criteria->codes, 'no trim, case folding, numeric conversion, truncation or deduplication');
        self::assertSame([2], $criteria->ids);
        self::assertSame('ar', $criteria->code);
        self::assertCount(70000, (new LanguageSearchCriteria(codes: array_fill(0, 70000, 'en')))->codes, 'no declared count cap');
    }

    public function test_the_registry_has_no_declared_maximum_so_any_number_of_ids_is_accepted(): void
    {
        self::assertSame(range(1, 101), (new LanguageSearchCriteria(ids: range(1, 101)))->ids);
        self::assertCount(1000, (new LanguageSearchCriteria(ids: range(1, 1000)))->ids);
    }

    public function test_the_order_cases_are_the_four_documented_ones(): void
    {
        self::assertSame(
            ['ById', 'ByCode', 'BySortOrderThenId', 'BySortOrderThenName'],
            array_map(static fn(LanguageSearchOrderEnum $case): string => $case->name, LanguageSearchOrderEnum::cases()),
        );
    }

    public function test_an_entry_reports_whether_it_has_settings_and_serializes_every_field(): void
    {
        $with = new LanguageDirectoryEntryDTO(2, 'Arabic', 'ar', true, 1, '2026-01-01 00:00:00', null, '/i/ar.svg', 'rtl', 2);
        $without = new LanguageDirectoryEntryDTO(3, 'French', 'fr', false, null, '2026-01-02 00:00:00', '2026-02-02 00:00:00', null, null, null);

        self::assertTrue($with->hasSettings());
        self::assertFalse($without->hasSettings());
        self::assertSame([
            'id' => 2, 'name' => 'Arabic', 'code' => 'ar', 'isActive' => true, 'fallbackLanguageId' => 1,
            'createdAt' => '2026-01-01 00:00:00', 'updatedAt' => null, 'icon' => '/i/ar.svg', 'direction' => 'rtl', 'sortOrder' => 2,
        ], $with->jsonSerialize());
    }
}
