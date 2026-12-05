<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Management;

use Maatify\LanguageCore\DTO\LanguageDTO;
use Maatify\LanguageCore\Exception\LanguageInvalidFallbackException;
use Maatify\LanguageCore\Exception\LanguageNotFoundException;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\LanguageRepositoryInterface;
use Maatify\LanguageCore\Repository\LanguageSettingsRepositoryInterface;
use PHPUnit\Framework\TestCase;

/**
 * Fallback cycles (Unit, test doubles): `setFallbackLanguage` hands the decision and the write to the repository's one
 * guarded operation `linkFallbackUnlessCycle` and maps its answer: `null` (the link would close a cycle) raises
 * `LanguageInvalidFallbackException`, `false` raises `LanguageNotFoundException`, `true` is success. The chain walk and
 * its locking are the repository's and are tested against a real database.
 */
final class LanguageServiceFallbackCycleTest extends TestCase
{
    private function repositoryAnswering(?bool $answer): LanguageRepositoryInterface&\PHPUnit\Framework\MockObject\MockObject
    {
        $languages = $this->createMock(LanguageRepositoryInterface::class);
        $languages->method('getById')->willReturnCallback(
            static fn(int $id): LanguageDTO => new LanguageDTO($id, 'Name ' . $id, 'c' . $id, true, null, '2026-01-01 00:00:00', null),
        );
        $languages->expects(self::once())->method('linkFallbackUnlessCycle')->with(1, 2)->willReturn($answer);

        return $languages;
    }

    public function test_a_link_that_would_close_a_cycle_raises_the_invalid_fallback_exception(): void
    {
        $service = new LanguageManagementService($this->repositoryAnswering(null), $this->createStub(LanguageSettingsRepositoryInterface::class));

        try {
            $service->setFallbackLanguage(1, 2);
            self::fail('Expected LanguageInvalidFallbackException.');
        } catch (LanguageInvalidFallbackException $e) {
            self::assertStringContainsString('1', $e->getMessage());
            self::assertStringContainsString('2', $e->getMessage());
            self::assertStringContainsString('come back', $e->getMessage());
        }
    }

    public function test_a_language_that_vanished_before_the_write_is_a_missing_language(): void
    {
        $service = new LanguageManagementService($this->repositoryAnswering(false), $this->createStub(LanguageSettingsRepositoryInterface::class));

        $this->expectException(LanguageNotFoundException::class);
        $service->setFallbackLanguage(1, 2);
    }

    public function test_an_accepted_link_is_written_by_the_guarded_operation_only(): void
    {
        (new LanguageManagementService($this->repositoryAnswering(true), $this->createStub(LanguageSettingsRepositoryInterface::class)))->setFallbackLanguage(1, 2);
    }
}
