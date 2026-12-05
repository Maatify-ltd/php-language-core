<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Management;

use Maatify\LanguageCore\Exception\LanguageCoreExceptionInterface;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;
use Maatify\LanguageCore\Exception\LanguageNotFoundException;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\LanguageRepositoryInterface;
use Maatify\LanguageCore\Repository\LanguageSettingsRepositoryInterface;
use PHPUnit\Framework\TestCase;

/**
 * `LanguageManagementService::updateLanguageSortOrder` hands the move to the settings repository (which delegates to
 * `maatify/php-persistence`) and maps its result: `false` means the language has no settings row, a position below 1
 * is rejected before any write.
 */
final class LanguageSortOrderServiceTest extends TestCase
{
    public function test_a_completed_move_is_forwarded_with_the_requested_position(): void
    {
        $settings = $this->createMock(LanguageSettingsRepositoryInterface::class);
        $settings->expects(self::once())->method('moveSortOrder')->with(7, 3)->willReturn(true);

        $this->service($settings)->updateLanguageSortOrder(7, 3);
    }

    public function test_a_missing_settings_row_raises_language_not_found(): void
    {
        $settings = $this->createMock(LanguageSettingsRepositoryInterface::class);
        $settings->expects(self::once())->method('moveSortOrder')->with(404, 1)->willReturn(false);

        $this->expectException(LanguageNotFoundException::class);

        $this->service($settings)->updateLanguageSortOrder(404, 1);
    }

    public function test_a_position_below_one_is_rejected_before_any_write(): void
    {
        $settings = $this->createMock(LanguageSettingsRepositoryInterface::class);
        $settings->expects(self::never())->method('moveSortOrder');

        try {
            $this->service($settings)->updateLanguageSortOrder(7, 0);
            self::fail('Expected LanguageCoreInvalidArgumentException.');
        } catch (LanguageCoreInvalidArgumentException $e) {
            self::assertInstanceOf(LanguageCoreExceptionInterface::class, $e);
            self::assertStringContainsString('sort order', $e->getMessage());
        }
    }

    /** @return array<string, array{0: int}> */
    public static function invalidLanguageIds(): array
    {
        return ['zero' => [0], 'negative' => [-3]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidLanguageIds')]
    public function test_an_invalid_language_id_raises_language_not_found_without_reaching_persistence(int $languageId): void
    {
        $settings = $this->createMock(LanguageSettingsRepositoryInterface::class);
        $settings->expects(self::never())->method('moveSortOrder');

        $this->expectException(LanguageNotFoundException::class);

        $this->service($settings)->updateLanguageSortOrder($languageId, 1);
    }

    public function test_a_database_error_from_the_move_is_not_swallowed(): void
    {
        $settings = $this->createStub(LanguageSettingsRepositoryInterface::class);
        $settings->method('moveSortOrder')->willThrowException(new \PDOException('lock wait timeout'));

        $this->expectException(\PDOException::class);

        $this->service($settings)->updateLanguageSortOrder(7, 2);
    }

    private function service(LanguageSettingsRepositoryInterface $settings): LanguageManagementService
    {
        return new LanguageManagementService($this->createStub(LanguageRepositoryInterface::class), $settings);
    }
}
