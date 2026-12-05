<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Management;

use Maatify\LanguageCore\DTO\LanguageDTO;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Command\UpdateLanguageSettingsCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\LanguageColumnLimits;
use Maatify\LanguageCore\Repository\LanguageRepositoryInterface;
use Maatify\LanguageCore\Repository\LanguageSettingsRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The length limits count UTF-8 characters, whatever `mb_internal_encoding()` the consuming application set: `mb_strlen()`
 * without an encoding follows that setting, so under `UTF-32` a value four times too long would pass and be cut by a
 * non-strict database, and under a single-byte encoding a valid Arabic name would be refused.
 */
final class InternalEncodingIndependenceTest extends TestCase
{
    private string $encoding = 'UTF-8';

    protected function setUp(): void
    {
        $this->encoding = mb_internal_encoding();
    }

    protected function tearDown(): void
    {
        mb_internal_encoding($this->encoding);
    }

    /** @return array<string, array{string}> */
    public static function internalEncodings(): array
    {
        return ['UTF-32 (counts a quarter)' => ['UTF-32'], 'ISO-8859-1 (counts bytes)' => ['ISO-8859-1'], 'ASCII (counts bytes)' => ['ASCII']];
    }

    private function service(): LanguageManagementService
    {
        $languages = $this->createStub(LanguageRepositoryInterface::class);
        $languages->method('getById')->willReturn(new LanguageDTO(3, 'Name', 'xx', true, null, '2026-01-01 00:00:00', null));
        $languages->method('getByCode')->willReturn(null);
        $languages->method('updateName')->willReturn(true);
        $languages->method('updateCode')->willReturn(true);

        return new LanguageManagementService($languages, $this->createStub(LanguageSettingsRepositoryInterface::class));
    }

    private function refused(callable $call, string $what): bool
    {
        try {
            $call();
        } catch (LanguageCoreInvalidArgumentException) {
            return true;
        }

        self::fail($what . ': expected LanguageCoreInvalidArgumentException.');
    }

    #[DataProvider('internalEncodings')]
    public function test_a_value_over_the_limit_is_refused_under_any_internal_encoding(string $internal): void
    {
        mb_internal_encoding($internal);

        self::assertTrue($this->refused(static fn() => LanguageColumnLimits::name(str_repeat('n', 65)), 'column name'));
        self::assertTrue($this->refused(static fn() => LanguageColumnLimits::code(str_repeat('c', 17)), 'column code'));
        self::assertTrue($this->refused(static fn() => LanguageColumnLimits::icon(str_repeat('i', 256)), 'column icon'));
        self::assertTrue($this->refused(static fn() => new CreateLanguageCommand(str_repeat('n', 65), 'xx', TextDirectionEnum::Ltr, null), 'create name'));
        self::assertTrue($this->refused(static fn() => new CreateLanguageCommand('Name', str_repeat('c', 17), TextDirectionEnum::Ltr, null), 'create code'));
        self::assertTrue($this->refused(static fn() => new CreateLanguageCommand('Name', 'xx', TextDirectionEnum::Ltr, str_repeat('i', 256)), 'create icon'));
        self::assertTrue($this->refused(static fn() => new UpdateLanguageSettingsCommand(3, TextDirectionEnum::Ltr, str_repeat('i', 256)), 'settings icon'));
        self::assertTrue($this->refused(fn() => $this->service()->updateLanguageName(3, str_repeat('n', 65)), 'service name'));
        self::assertTrue($this->refused(fn() => $this->service()->updateLanguageCode(3, str_repeat('c', 17)), 'service code'));
    }

    #[DataProvider('internalEncodings')]
    public function test_a_value_at_the_limit_is_accepted_under_any_internal_encoding_including_multibyte_text(string $internal): void
    {
        mb_internal_encoding($internal);
        $arabic = str_repeat("\u{0639}", 64);

        LanguageColumnLimits::name($arabic);
        LanguageColumnLimits::code(str_repeat('c', 16));
        LanguageColumnLimits::icon(str_repeat("\u{0639}", 255));
        self::assertSame($arabic, (new CreateLanguageCommand($arabic, str_repeat('c', 16), TextDirectionEnum::Ltr, str_repeat("\u{0639}", 255)))->name);
        self::assertSame(255, mb_strlen((new UpdateLanguageSettingsCommand(3, TextDirectionEnum::Ltr, str_repeat("\u{0639}", 255)))->icon ?? '', 'UTF-8'));
        $this->service()->updateLanguageName(3, $arabic);
        $this->service()->updateLanguageCode(3, str_repeat('c', 16));
    }
}
