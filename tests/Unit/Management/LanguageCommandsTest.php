<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Management;

use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageCoreExceptionInterface;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Command\UpdateLanguageSettingsCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The self-validating Commands of the LanguageCore package: what they accept, what they reject, and that every
 * rejection is a package exception.
 */
final class LanguageCommandsTest extends TestCase
{
    public function test_create_accepts_a_valid_language_and_keeps_the_values_exactly(): void
    {
        $command = new CreateLanguageCommand('English (US)', 'en-US', TextDirectionEnum::Ltr, 'flags/us.svg', false, 3);

        self::assertSame('English (US)', $command->name);
        self::assertSame('en-US', $command->code);
        self::assertSame(TextDirectionEnum::Ltr, $command->direction);
        self::assertSame('flags/us.svg', $command->icon);
        self::assertFalse($command->isActive);
        self::assertSame(3, $command->fallbackLanguageId);
    }

    public function test_create_defaults_to_active_without_a_fallback(): void
    {
        $command = new CreateLanguageCommand('Arabic', 'ar', TextDirectionEnum::Rtl, null);

        self::assertTrue($command->isActive);
        self::assertNull($command->fallbackLanguageId);
        self::assertNull($command->icon);
    }

    public function test_create_accepts_the_column_limits_exactly(): void
    {
        $command = new CreateLanguageCommand(str_repeat('n', 64), str_repeat('c', 16), TextDirectionEnum::Ltr, str_repeat('i', 255), true, 1);

        self::assertSame(64, mb_strlen($command->name));
        self::assertSame(16, mb_strlen($command->code));
    }

    /** @return array<string, array{string}> */
    public static function acceptedCodes(): array
    {
        return ['base' => ['en'], 'regional' => ['ar-EG'], 'case is kept' => ['EN-gb'], 'script and region' => ['zh-Hant-TW'], 'digits' => ['zt2'], 'region number' => ['es-419'], 'at the limit' => [str_repeat('c', 16)]];
    }

    #[DataProvider('acceptedCodes')]
    public function test_create_accepts_a_code_of_letters_and_digits_in_hyphen_separated_groups_exactly_as_supplied(string $code): void
    {
        self::assertSame($code, (new CreateLanguageCommand('Name', $code, TextDirectionEnum::Ltr, null))->code);
    }

    /** @return array<string, array{string}> names that show something, whatever marks they carry */
    public static function visibleNames(): array
    {
        return [
            'letters with a combining accent' => ["e\u{0301}"],
            'arabic with a vowel mark' => ["\u{0639}\u{0631}\u{0628}\u{064A}\u{0651}"],
            'a letter followed by a variation selector' => ["\u{2764}\u{FE0F}"],
            'a name with an inner no-break space' => ["English\u{00A0}US"],
            'a name with a zero-width joiner between letters' => ["\u{0645}\u{200D}\u{0646}"],
        ];
    }

    #[DataProvider('visibleNames')]
    public function test_create_accepts_a_name_that_shows_something(string $name): void
    {
        self::assertSame($name, (new CreateLanguageCommand($name, 'xx', TextDirectionEnum::Ltr, null))->name);
    }

    /** @return array<string, array{0: string, 1: string, 2: ?string, 3: ?int, 4: string}> */
    public static function invalidCreateInput(): array
    {
        return [
            'empty name' => ['', 'xx', null, null, 'name'],
            'blank name' => ['   ', 'xx', null, null, 'name'],
            'name of a no-break space' => ["\u{00A0}", 'xx', null, null, 'name'],
            'name of a zero-width space' => ["\u{200B}", 'xx', null, null, 'name'],
            'name of a variation selector' => ["\u{FE0F}", 'xx', null, null, 'name'],
            'name of a combining grapheme joiner' => ["\u{034F}", 'xx', null, null, 'name'],
            'name of a hangul filler' => ["\u{3164}", 'xx', null, null, 'name'],
            'name of an ideographic space' => ["\u{3000}", 'xx', null, null, 'name'],
            'name over 64' => [str_repeat('n', 65), 'xx', null, null, 'name'],
            'empty code' => ['Name', '', null, null, 'code'],
            'blank code' => ['Name', '  ', null, null, 'code'],
            'code with leading space' => ['Name', ' xx', null, null, 'code'],
            'code with trailing space' => ['Name', 'xx ', null, null, 'code'],
            'code over 16' => ['Name', str_repeat('c', 17), null, null, 'code'],
            'icon over 255' => ['Name', 'xx', str_repeat('i', 256), null, 'icon'],
            'name not valid UTF-8' => ["\xFF\xFE", 'xx', null, null, 'name'],
            'code with an underscore' => ['Name', 'en_US', null, null, 'code'],
            'code with an inner space' => ['Name', 'en us', null, null, 'code'],
            'code with an inner newline' => ['Name', "e\nn", null, null, 'code'],
            'code with a NUL' => ['Name', "e\0n", null, null, 'code'],
            'code with markup' => ['Name', '<b>x</b>', null, null, 'code'],
            'code with a percent sign' => ['Name', 'en%', null, null, 'code'],
            'code with non-ASCII letters' => ['Name', 'عر', null, null, 'code'],
            'code with an inner no-break space' => ['Name', "en\u{00A0}us", null, null, 'code'],
            'code ending with a hyphen' => ['Name', 'en-', null, null, 'code'],
            'code starting with a hyphen' => ['Name', '-en', null, null, 'code'],
            'code with a doubled hyphen' => ['Name', 'en--us', null, null, 'code'],
            'code not valid UTF-8' => ['Name', "x\xC3", null, null, 'code'],
            'icon not valid UTF-8' => ['Name', 'xx', "i\x80", null, 'icon'],
            'fallback id zero' => ['Name', 'xx', null, 0, 'fallback language id'],
            'fallback id negative' => ['Name', 'xx', null, -1, 'fallback language id'],
        ];
    }

    #[DataProvider('invalidCreateInput')]
    public function test_create_rejects_invalid_input(string $name, string $code, ?string $icon, ?int $fallback, string $field): void
    {
        try {
            new CreateLanguageCommand($name, $code, TextDirectionEnum::Ltr, $icon, true, $fallback);
            self::fail('Expected LanguageCoreInvalidArgumentException.');
        } catch (LanguageCoreInvalidArgumentException $e) {
            self::assertInstanceOf(LanguageCoreExceptionInterface::class, $e);
            self::assertStringContainsString($field, $e->getMessage());
        }
    }

    public function test_update_settings_accepts_a_valid_intent(): void
    {
        $command = new UpdateLanguageSettingsCommand(7, TextDirectionEnum::Rtl, str_repeat('i', 255));

        self::assertSame(7, $command->languageId);
        self::assertSame(TextDirectionEnum::Rtl, $command->direction);
        self::assertSame(255, mb_strlen((string) $command->icon));
    }

    public function test_update_settings_accepts_no_icon(): void
    {
        self::assertNull((new UpdateLanguageSettingsCommand(1, TextDirectionEnum::Ltr, null))->icon);
    }

    /** @return array<string, array{0: int, 1: ?string, 2: string}> */
    public static function invalidSettingsInput(): array
    {
        return [
            'id zero' => [0, null, 'language id'],
            'id negative' => [-5, null, 'language id'],
            'icon over 255' => [1, str_repeat('i', 256), 'icon'],
            'icon not valid UTF-8' => [1, "i\x80", 'icon'],
        ];
    }

    #[DataProvider('invalidSettingsInput')]
    public function test_update_settings_rejects_invalid_input(int $id, ?string $icon, string $field): void
    {
        try {
            new UpdateLanguageSettingsCommand($id, TextDirectionEnum::Ltr, $icon);
            self::fail('Expected LanguageCoreInvalidArgumentException.');
        } catch (LanguageCoreInvalidArgumentException $e) {
            self::assertStringContainsString($field, $e->getMessage());
        }
    }
}
