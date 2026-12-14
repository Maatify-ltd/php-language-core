<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Management;

use Maatify\LanguageCore\DTO\LanguageDTO;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageAlreadyExistsException;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\LanguageRepositoryInterface;
use Maatify\LanguageCore\Repository\LanguageSettingsRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The service's own duplicate-code check (Unit, test doubles): when another language owns the code the service raises
 * `LanguageAlreadyExistsException` itself, with NO previous exception, and attempts no write; the language's own code
 * is not a conflict. (The database's refusal, which keeps the driver error as previous exception, is a different path
 * and is checked on a real database in `LanguageServiceDuplicateCodeIntegrationTest`.)
 */
final class LanguageServiceDuplicateCodeTest extends TestCase
{
    private function language(int $id, string $code): LanguageDTO
    {
        return new LanguageDTO($id, 'Name ' . $id, $code, true, null, '2026-01-01 00:00:00', null);
    }

    /** @return MockObject&LanguageRepositoryInterface */
    private function repositoryWhereOwnerOfEn(int $ownerId): MockObject
    {
        $languages = $this->createMock(LanguageRepositoryInterface::class);
        $languages->method('getById')->willReturn($this->language(3, 'fr'));
        $languages->method('getByCode')->willReturn($this->language($ownerId, 'en'));

        return $languages;
    }

    public function test_updating_to_a_code_another_language_owns_raises_without_a_previous_exception_and_never_writes(): void
    {
        $languages = $this->repositoryWhereOwnerOfEn(4);
        $languages->expects(self::never())->method('updateCode');
        $service = new LanguageManagementService($languages, $this->createStub(LanguageSettingsRepositoryInterface::class));

        try {
            $service->updateLanguageCode(3, 'en');
            self::fail('Expected LanguageAlreadyExistsException.');
        } catch (LanguageAlreadyExistsException $e) {
            self::assertNull($e->getPrevious());
            self::assertSame('Language with code "en" already exists.', $e->getMessage());
        }
    }

    public function test_updating_to_the_languages_own_code_is_not_a_conflict_and_writes_once(): void
    {
        $languages = $this->repositoryWhereOwnerOfEn(3);
        $languages->expects(self::once())->method('updateCode')->with(3, 'en')->willReturn(true);
        $service = new LanguageManagementService($languages, $this->createStub(LanguageSettingsRepositoryInterface::class));

        $service->updateLanguageCode(3, 'en');
    }

    public function test_creating_with_a_code_that_exists_raises_without_a_previous_exception_and_touches_nothing_else(): void
    {
        $languages = $this->createMock(LanguageRepositoryInterface::class);
        $languages->method('getByCode')->willReturn($this->language(1, 'en'));
        $languages->expects(self::never())->method('getById');
        $languages->expects(self::never())->method('create');
        $settings = $this->createMock(LanguageSettingsRepositoryInterface::class);
        $settings->expects(self::never())->method('getNextSortOrder');
        $settings->expects(self::never())->method('upsert');
        $settings->expects(self::never())->method('updateSortOrder');
        $service = new LanguageManagementService($languages, $settings, createBoundary: static fn(callable $work): mixed => $work());

        try {
            $service->createLanguage(new CreateLanguageCommand('English 2', 'en', TextDirectionEnum::Ltr, null, true, 7));
            self::fail('Expected LanguageAlreadyExistsException.');
        } catch (LanguageAlreadyExistsException $e) {
            self::assertNull($e->getPrevious());
        }
    }
}
