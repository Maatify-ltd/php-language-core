<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Management;

use Maatify\LanguageCore\DTO\LanguageDTO;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;
use Maatify\LanguageCore\Exception\LanguageCreateFailedException;
use Maatify\LanguageCore\Exception\LanguageInvalidFallbackException;
use Maatify\LanguageCore\Exception\LanguageNotFoundException;
use Maatify\LanguageCore\Exception\LanguageUpdateFailedException;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Management\Command\UpdateLanguageSettingsCommand;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\DTO\LanguageSettingsDTO;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\LanguageRepositoryInterface;
use Maatify\LanguageCore\Repository\LanguageSettingsRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * Input and outcome contract of `LanguageManagementService`: an id below 1 is a missing language on every method (no
 * repository call), the 64 and 16 character limits hold, and a write that matched no language is a missing language.
 */
final class LanguageServiceInputContractTest extends TestCase
{
    /** @return array<string, array{0: callable(LanguageManagementService): void}> */
    public static function methodsTakingALanguageId(): array
    {
        return [
            'setLanguageActive' => [static fn(LanguageManagementService $s) => $s->setLanguageActive(0, true)],
            'setFallbackLanguage (language)' => [static fn(LanguageManagementService $s) => $s->setFallbackLanguage(0, 2)],
            'setFallbackLanguage (fallback)' => [static fn(LanguageManagementService $s) => $s->setFallbackLanguage(2, -4)],
            'clearFallbackLanguage' => [static fn(LanguageManagementService $s) => $s->clearFallbackLanguage(-1)],
            'updateLanguageName' => [static fn(LanguageManagementService $s) => $s->updateLanguageName(0, 'Name')],
            'updateLanguageCode' => [static fn(LanguageManagementService $s) => $s->updateLanguageCode(-2, 'xx')],
            'updateLanguageSortOrder' => [static fn(LanguageManagementService $s) => $s->updateLanguageSortOrder(0, 1)],
        ];
    }

    /** @param callable(LanguageManagementService): void $call */
    #[DataProvider('methodsTakingALanguageId')]
    public function test_an_id_below_one_is_a_missing_language_without_touching_storage(callable $call): void
    {
        $languages = $this->createMock(LanguageRepositoryInterface::class);
        $settings = $this->createMock(LanguageSettingsRepositoryInterface::class);
        foreach (['getById', 'setActive', 'linkFallbackUnlessCycle', 'clearFallbackLanguage', 'updateName', 'updateCode', 'getByCode'] as $method) {
            $languages->expects(self::never())->method($method);
        }
        $settings->expects(self::never())->method('moveSortOrder');
        $settings->expects(self::never())->method('upsert');

        $this->expectException(LanguageNotFoundException::class);

        $call(new LanguageManagementService($languages, $settings));
    }

    public function test_a_name_longer_than_64_characters_is_rejected_and_64_is_accepted(): void
    {
        $languages = $this->existingLanguageMock();
        $languages->expects(self::once())->method('updateName')->with(3, str_repeat('n', 64))->willReturn(true);
        $service = new LanguageManagementService($languages, $this->createStub(LanguageSettingsRepositoryInterface::class));

        $service->updateLanguageName(3, str_repeat('n', 64));

        $this->expectException(LanguageCoreInvalidArgumentException::class);
        $service->updateLanguageName(3, str_repeat('n', 65));
    }

    public function test_a_code_longer_than_16_characters_is_rejected_and_16_is_accepted(): void
    {
        $languages = $this->existingLanguageMock();
        $languages->method('getByCode')->willReturn(null);
        $languages->expects(self::once())->method('updateCode')->with(3, str_repeat('c', 16))->willReturn(true);
        $service = new LanguageManagementService($languages, $this->createStub(LanguageSettingsRepositoryInterface::class));

        $service->updateLanguageCode(3, str_repeat('c', 16));

        $this->expectException(LanguageCoreInvalidArgumentException::class);
        $service->updateLanguageCode(3, str_repeat('c', 17));
    }

    /** @return array<string, array{0: callable(LanguageManagementService): void}> */
    public static function inputsTheCallerGotWrong(): array
    {
        return [
            'blank name' => [static fn(LanguageManagementService $s) => $s->updateLanguageName(3, '   ')],
            'name of a no-break space' => [static fn(LanguageManagementService $s) => $s->updateLanguageName(3, "\u{00A0}")],
            'name of a zero-width space' => [static fn(LanguageManagementService $s) => $s->updateLanguageName(3, "\u{200B}")],
            'name of an ideographic space' => [static fn(LanguageManagementService $s) => $s->updateLanguageName(3, "\u{3000}")],
            'name of a variation selector' => [static fn(LanguageManagementService $s) => $s->updateLanguageName(3, "\u{FE0F}")],
            'name of a combining grapheme joiner' => [static fn(LanguageManagementService $s) => $s->updateLanguageName(3, "\u{034F}")],
            'name of a hangul filler' => [static fn(LanguageManagementService $s) => $s->updateLanguageName(3, "\u{3164}")],
            'name of a tab and a newline' => [static fn(LanguageManagementService $s) => $s->updateLanguageName(3, "\t\n")],
            'name that is not valid UTF-8' => [static fn(LanguageManagementService $s) => $s->updateLanguageName(3, "\xFF\xFE")],
            'empty code' => [static fn(LanguageManagementService $s) => $s->updateLanguageCode(3, '')],
            'code with surrounding whitespace' => [static fn(LanguageManagementService $s) => $s->updateLanguageCode(3, ' en')],
            'code with an underscore' => [static fn(LanguageManagementService $s) => $s->updateLanguageCode(3, 'en_US')],
            'code with an inner newline' => [static fn(LanguageManagementService $s) => $s->updateLanguageCode(3, "e\nn")],
            'code with markup' => [static fn(LanguageManagementService $s) => $s->updateLanguageCode(3, '<b>x</b>')],
            'code with a doubled hyphen' => [static fn(LanguageManagementService $s) => $s->updateLanguageCode(3, 'en--us')],
            'code that is not valid UTF-8' => [static fn(LanguageManagementService $s) => $s->updateLanguageCode(3, "e\xC3")],
        ];
    }

    /** @param callable(LanguageManagementService): void $call */
    #[DataProvider('inputsTheCallerGotWrong')]
    public function test_a_wrong_name_or_code_is_an_invalid_argument_not_a_system_failure_and_nothing_is_written(callable $call): void
    {
        $languages = $this->existingLanguageMock();
        $languages->method('getByCode')->willReturn(null);
        $languages->expects(self::never())->method('updateName');
        $languages->expects(self::never())->method('updateCode');

        try {
            $call(new LanguageManagementService($languages, $this->createStub(LanguageSettingsRepositoryInterface::class)));
            self::fail('Expected LanguageCoreInvalidArgumentException.');
        } catch (LanguageCoreInvalidArgumentException $e) {
            self::assertSame(400, $e->getHttpStatus());
        }
    }

    public function test_settings_of_a_language_that_has_none_are_created_at_the_next_sort_position(): void
    {
        $settings = $this->createMock(LanguageSettingsRepositoryInterface::class);
        $settings->expects(self::once())->method('getByLanguageId')->with(3)->willReturn(null);
        $settings->method('getNextSortOrder')->willReturn(4);
        $settings->expects(self::once())->method('upsert')->with(3, TextDirectionEnum::Rtl, null, 4)->willReturn(true);
        $settings->expects(self::never())->method('updateSortOrder');

        (new LanguageManagementService($this->existingLanguage(), $settings))
            ->updateLanguageSettings(new UpdateLanguageSettingsCommand(3, TextDirectionEnum::Rtl, null));
    }

    public function test_settings_of_a_language_that_has_them_keep_their_sort_position(): void
    {
        $settings = $this->createMock(LanguageSettingsRepositoryInterface::class);
        $settings->expects(self::once())->method('getByLanguageId')->with(3)->willReturn(new LanguageSettingsDTO(3, TextDirectionEnum::Ltr, null, 2));
        $settings->expects(self::never())->method('getNextSortOrder');
        $settings->expects(self::never())->method('updateSortOrder');
        $settings->expects(self::once())->method('upsert')->with(3, TextDirectionEnum::Rtl, 'a.svg', null)->willReturn(true);

        (new LanguageManagementService($this->existingLanguage(), $settings))
            ->updateLanguageSettings(new UpdateLanguageSettingsCommand(3, TextDirectionEnum::Rtl, 'a.svg'));
    }

    public function test_a_failed_initial_settings_upsert_fails_loudly(): void
    {
        $settings = $this->createStub(LanguageSettingsRepositoryInterface::class);
        $settings->method('getByLanguageId')->willReturn(null);
        $settings->method('getNextSortOrder')->willReturn(4);
        $settings->method('upsert')->willReturn(false);

        $this->expectException(LanguageUpdateFailedException::class);

        (new LanguageManagementService($this->existingLanguage(), $settings))
            ->updateLanguageSettings(new UpdateLanguageSettingsCommand(3, TextDirectionEnum::Ltr, null));
    }

    /** @return array<string, array{0: callable(LanguageManagementService): void, 1: string}> */
    public static function writesThatMatchNothing(): array
    {
        return [
            'setLanguageActive' => [static fn(LanguageManagementService $s) => $s->setLanguageActive(3, false), 'setActive'],
            'clearFallbackLanguage' => [static fn(LanguageManagementService $s) => $s->clearFallbackLanguage(3), 'clearFallbackLanguage'],
            'updateLanguageName' => [static fn(LanguageManagementService $s) => $s->updateLanguageName(3, 'Name'), 'updateName'],
            'updateLanguageCode' => [static fn(LanguageManagementService $s) => $s->updateLanguageCode(3, 'xx'), 'updateCode'],
            'setFallbackLanguage' => [static fn(LanguageManagementService $s) => $s->setFallbackLanguage(3, 4), 'linkFallbackUnlessCycle'],
        ];
    }

    /** @param callable(LanguageManagementService): void $call */
    #[DataProvider('writesThatMatchNothing')]
    public function test_a_write_that_matched_no_language_is_a_missing_language(callable $call, string $method): void
    {
        $languages = $this->existingLanguage();
        $languages->method('getByCode')->willReturn(null);
        $languages->method($method)->willReturn(false);

        $this->expectException(LanguageNotFoundException::class);

        $call(new LanguageManagementService($languages, $this->createStub(LanguageSettingsRepositoryInterface::class)));
    }

    /** @return array<string, array{int}> */
    public static function nonPositiveCreateResults(): array
    {
        return ['zero' => [0], 'negative' => [-1]];
    }

    #[DataProvider('nonPositiveCreateResults')]
    public function test_creating_a_language_rejects_a_non_positive_repository_id_before_any_settings_write(int $result): void
    {
        $calls = [];
        $languages = $this->createMock(LanguageRepositoryInterface::class);
        $languages->expects(self::once())->method('getByCode')->with('nw')->willReturnCallback(static function () use (&$calls): ?LanguageDTO {
            $calls[] = 'lookup by code';

            return null;
        });
        $languages->expects(self::once())->method('create')->with('New', 'nw', true, null)->willReturnCallback(static function () use (&$calls, $result): int {
            $calls[] = 'create';

            return $result;
        });
        $settings = $this->createMock(LanguageSettingsRepositoryInterface::class);
        $settings->expects(self::once())->method('getNextSortOrder')->willReturnCallback(static function () use (&$calls): int {
            $calls[] = 'next position';

            return 4;
        });
        $settings->expects(self::never())->method('upsert');
        $settings->expects(self::never())->method('updateSortOrder');

        try {
            (new LanguageManagementService($languages, $settings, createBoundary: static fn(callable $work): mixed => $work()))->createLanguage(
                new CreateLanguageCommand('New', 'nw', TextDirectionEnum::Ltr, null),
            );
            self::fail('Expected LanguageCreateFailedException from the service.');
        } catch (LanguageCreateFailedException) {
            self::assertSame(['lookup by code', 'next position', 'create'], $calls);
        }
    }

    public function test_creating_a_language_fails_loudly_when_its_initial_settings_upsert_returns_false(): void
    {
        $languages = $this->createStub(LanguageRepositoryInterface::class);
        $languages->method('getByCode')->willReturn(null);
        $languages->method('create')->willReturn(11);
        $settings = $this->createMock(LanguageSettingsRepositoryInterface::class);
        $settings->method('getNextSortOrder')->willReturn(4);
        $settings->expects(self::once())->method('upsert')->with(11, TextDirectionEnum::Ltr, null, 4)->willReturn(false);
        $settings->expects(self::never())->method('updateSortOrder');

        $this->expectException(LanguageUpdateFailedException::class);

        (new LanguageManagementService($languages, $settings, createBoundary: static fn(callable $work): mixed => $work()))
            ->createLanguage(new \Maatify\LanguageCore\Management\Command\CreateLanguageCommand('New', 'nw', \Maatify\LanguageCore\Enum\TextDirectionEnum::Ltr, null));
    }

    public function test_initialization_rethrows_the_original_upsert_failure_without_a_sort_write(): void
    {
        foreach ([false, true] as $create) {
            $failure = new \PDOException('Original upsert failure');
            $languages = $this->existingLanguage();
            $languages->method('getByCode')->willReturn(null);
            $languages->method('create')->willReturn(3);
            $settings = $this->createMock(LanguageSettingsRepositoryInterface::class);
            $settings->method('getByLanguageId')->willReturn(null);
            $settings->method('getNextSortOrder')->willReturn(4);
            $settings->expects(self::once())->method('upsert')->with(3, TextDirectionEnum::Ltr, null, 4)->willThrowException($failure);
            $settings->expects(self::never())->method('updateSortOrder');
            $service = new LanguageManagementService($languages, $settings, createBoundary: static fn(callable $work): mixed => $work());
            try {
                if ($create) {
                    $service->createLanguage(new \Maatify\LanguageCore\Management\Command\CreateLanguageCommand('New', 'nw', TextDirectionEnum::Ltr, null));
                } else {
                    $service->updateLanguageSettings(new UpdateLanguageSettingsCommand(3, TextDirectionEnum::Ltr, null));
                }
                self::fail('Expected the original upsert failure');
            } catch (\Throwable $caught) {
                self::assertSame($failure, $caught);
            }
        }
    }

    public function test_creating_a_language_stops_at_the_next_position_step_after_its_lookups_and_before_any_write(): void
    {
        $calls = [];
        $languages = $this->createMock(LanguageRepositoryInterface::class);
        $languages->expects(self::once())->method('getByCode')->willReturnCallback(static function () use (&$calls) {
            $calls[] = 'lookup by code';

            return null;
        });
        $languages->expects(self::once())->method('getById')->with(3)->willReturnCallback(static function () use (&$calls) {
            $calls[] = 'lookup of the fallback';

            return new LanguageDTO(3, 'Existing', 'ex', true, null, '2026-01-01 00:00:00', null);
        });
        $languages->expects(self::never())->method('create');
        $settings = $this->createMock(LanguageSettingsRepositoryInterface::class);
        $settings->expects(self::once())->method('getNextSortOrder')->willReturnCallback(static function () use (&$calls): int {
            $calls[] = 'next position';

            throw \Maatify\LanguageCore\Exception\LanguageStorageException::statementFailed('getNextSortOrder');
        });
        $settings->expects(self::never())->method('upsert');
        $settings->expects(self::never())->method('updateSortOrder');

        try {
            (new LanguageManagementService($languages, $settings, createBoundary: static fn(callable $work): mixed => $work()))->createLanguage(
                new \Maatify\LanguageCore\Management\Command\CreateLanguageCommand('New', 'nw', \Maatify\LanguageCore\Enum\TextDirectionEnum::Ltr, null, true, 3),
            );
            self::fail('Expected LanguageStorageException.');
        } catch (\Maatify\LanguageCore\Exception\LanguageStorageException) {
            self::assertSame(['lookup by code', 'lookup of the fallback', 'next position'], $calls);
        }
    }

    public function test_a_language_cannot_be_its_own_fallback(): void
    {
        $this->expectException(LanguageInvalidFallbackException::class);

        (new LanguageManagementService($this->createStub(LanguageRepositoryInterface::class), $this->createStub(LanguageSettingsRepositoryInterface::class)))
            ->setFallbackLanguage(5, 5);
    }

    /** @return LanguageRepositoryInterface&MockObject */
    /** An existing language (id 3) to verify calls on: a mock, because the caller sets expectations. */
    private function existingLanguageMock(): MockObject&LanguageRepositoryInterface
    {
        $languages = $this->createMock(LanguageRepositoryInterface::class);
        $languages->method('getById')->willReturn(new LanguageDTO(3, 'Existing', 'ex', true, null, '2026-01-01 00:00:00', null));

        return $languages;
    }

    /** An existing language (id 3) that only answers lookups: a stub. */
    private function existingLanguage(): Stub&LanguageRepositoryInterface
    {
        $languages = $this->createStub(LanguageRepositoryInterface::class);
        $languages->method('getById')->willReturn(new LanguageDTO(3, 'Existing', 'ex', true, null, '2026-01-01 00:00:00', null));

        return $languages;
    }
}
