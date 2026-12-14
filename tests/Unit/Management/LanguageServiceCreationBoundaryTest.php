<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Management;

use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageCreateFailedException;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\LanguageRepositoryInterface;
use Maatify\LanguageCore\Repository\LanguageSettingsRepositoryInterface;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use PHPUnit\Framework\TestCase;

/**
 * The creation boundary of a custom composition (Unit, test doubles): a service without a creation boundary or trusted
 * work refuses `createLanguage` before any repository call, and `CreateLanguageCommand` defaults the icon to `null`.
 */
final class LanguageServiceCreationBoundaryTest extends TestCase
{
    public function test_creation_without_a_boundary_is_refused_before_any_repository_call(): void
    {
        $languages = $this->createMock(LanguageRepositoryInterface::class);
        $languages->expects(self::never())->method(self::anything());
        $settings = $this->createMock(LanguageSettingsRepositoryInterface::class);
        $settings->expects(self::never())->method(self::anything());

        $this->expectException(InvalidTransactionConfigurationException::class);

        (new LanguageManagementService($languages, $settings))
            ->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr));
    }

    public function test_a_creation_boundary_receives_the_whole_registration_once(): void
    {
        $languages = $this->createStub(LanguageRepositoryInterface::class);
        $languages->method('create')->willReturn(7);
        $settings = $this->createStub(LanguageSettingsRepositoryInterface::class);
        $settings->method('upsert')->willReturn(true);
        $calls = 0;

        $id = (new LanguageManagementService($languages, $settings, createBoundary: static function (callable $work) use (&$calls): mixed {
            ++$calls;

            return $work();
        }))->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr));

        self::assertSame(7, $id);
        self::assertSame(1, $calls);
    }

    public function test_a_failure_after_the_work_is_raised_unchanged_and_never_replaced_by_an_id(): void
    {
        $languages = $this->createStub(LanguageRepositoryInterface::class);
        $languages->method('create')->willReturn(7);
        $settings = $this->createStub(LanguageSettingsRepositoryInterface::class);
        $settings->method('upsert')->willReturn(true);
        $failure = new \RuntimeException('COMMIT failed after the work ran');

        $service = new LanguageManagementService($languages, $settings, createBoundary: static function (callable $work) use ($failure): never {
            $work();

            throw $failure;
        });

        try {
            $service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr));
            self::fail('Expected the boundary failure.');
        } catch (\RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
    }

    public function test_a_boundary_result_that_is_not_a_positive_int_is_no_id(): void
    {
        $languages = $this->createStub(LanguageRepositoryInterface::class);
        $languages->method('create')->willReturn(7);
        $settings = $this->createStub(LanguageSettingsRepositoryInterface::class);
        $settings->method('upsert')->willReturn(true);

        $refused = 0;
        foreach ([null, '7', 0, false] as $result) {
            $service = new LanguageManagementService($languages, $settings, createBoundary: static function (callable $work) use ($result): mixed {
                $work();

                return $result;
            });

            try {
                $service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr));
                self::fail('Expected LanguageCreateFailedException.');
            } catch (LanguageCreateFailedException) {
                ++$refused;
            }
        }

        self::assertSame(4, $refused);
    }

    public function test_trusted_work_and_a_creation_boundary_are_exclusive(): void
    {
        $this->expectException(InvalidTransactionConfigurationException::class);

        new LanguageManagementService(
            $this->createStub(LanguageRepositoryInterface::class),
            $this->createStub(LanguageSettingsRepositoryInterface::class),
            static fn(callable $work): mixed => $work(),
            static fn(callable $work): mixed => $work(),
        );
    }

    public function test_the_icon_defaults_to_null_and_every_other_value_is_unchanged(): void
    {
        $command = new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr);

        self::assertNull($command->icon);
        self::assertTrue($command->isActive);
        self::assertNull($command->fallbackLanguageId);
        self::assertSame('flags/en.svg', (new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr, 'flags/en.svg'))->icon);
    }
}
