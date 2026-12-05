<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\DTO;

use Maatify\LanguageCore\DTO\LanguageCollectionDTO;
use Maatify\LanguageCore\DTO\LanguageDirectoryEntryDTO;
use Maatify\LanguageCore\DTO\LanguageDTO;
use Maatify\LanguageCore\DTO\LanguageSettingsDTO;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use PHPUnit\Framework\TestCase;

/**
 * The read DTOs of the package (Unit): the shape each one serializes to and the meaning of its nullable fields.
 */
final class LanguageDirectoryEntryDTOTest extends TestCase
{
    public function test_an_entry_with_settings_serializes_every_field_in_camel_case(): void
    {
        $entry = new LanguageDirectoryEntryDTO(7, 'Arabic', 'ar', true, 1, '2026-01-01 00:00:00', '2026-02-02 00:00:00', 'flags/ar.svg', 'rtl', 3);

        self::assertTrue($entry->hasSettings());
        self::assertSame([
            'id' => 7,
            'name' => 'Arabic',
            'code' => 'ar',
            'isActive' => true,
            'fallbackLanguageId' => 1,
            'createdAt' => '2026-01-01 00:00:00',
            'updatedAt' => '2026-02-02 00:00:00',
            'icon' => 'flags/ar.svg',
            'direction' => 'rtl',
            'sortOrder' => 3,
        ], $entry->jsonSerialize());
        self::assertSame($entry->jsonSerialize(), json_decode((string) json_encode($entry), true));
    }

    public function test_an_entry_without_settings_has_null_settings_fields_and_says_so(): void
    {
        $entry = new LanguageDirectoryEntryDTO(8, 'French', 'fr', false, null, '2026-01-01 00:00:00', null, null, null, null);

        self::assertFalse($entry->hasSettings());
        self::assertNull($entry->jsonSerialize()['direction']);
        self::assertNull($entry->jsonSerialize()['sortOrder']);
        self::assertNull($entry->jsonSerialize()['updatedAt']);
        self::assertFalse($entry->jsonSerialize()['isActive']);
    }

    public function test_a_null_icon_does_not_mean_there_is_no_settings_row(): void
    {
        $entry = new LanguageDirectoryEntryDTO(9, 'German', 'de', true, null, '2026-01-01 00:00:00', null, null, 'ltr', 2);

        self::assertNull($entry->icon);
        self::assertTrue($entry->hasSettings());
    }

    public function test_the_language_dto_carries_the_settings_only_when_they_are_joined(): void
    {
        $plain = new LanguageDTO(1, 'English', 'en', true, null, '2026-01-01 00:00:00', null);
        $joined = new LanguageDTO(1, 'English', 'en', true, null, '2026-01-01 00:00:00', null, 'flags/en.svg', 'ltr');

        self::assertNull($plain->icon);
        self::assertNull($plain->direction);
        self::assertSame('flags/en.svg', $joined->jsonSerialize()['icon']);
        self::assertSame('ltr', $joined->jsonSerialize()['direction']);
    }

    public function test_the_settings_dto_serializes_the_direction_as_its_value(): void
    {
        $settings = new LanguageSettingsDTO(4, TextDirectionEnum::Rtl, null, 12);

        self::assertSame(['languageId' => 4, 'direction' => 'rtl', 'icon' => null, 'sortOrder' => 12], $settings->jsonSerialize());
    }

    public function test_the_collection_iterates_in_order_serializes_its_items_and_reports_emptiness(): void
    {
        $first = new LanguageDTO(2, 'B', 'b', true, null, '2026-01-01 00:00:00', null);
        $second = new LanguageDTO(1, 'A', 'a', true, null, '2026-01-01 00:00:00', null);
        $collection = new LanguageCollectionDTO([$first, $second]);

        self::assertFalse($collection->isEmpty());
        self::assertSame([$first, $second], iterator_to_array($collection));
        self::assertSame(['items' => [$first, $second]], $collection->jsonSerialize());
        self::assertTrue((new LanguageCollectionDTO([]))->isEmpty());
        self::assertSame(['items' => []], (new LanguageCollectionDTO([]))->jsonSerialize());
    }
}
