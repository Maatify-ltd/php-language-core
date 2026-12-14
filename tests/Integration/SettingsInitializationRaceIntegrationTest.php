<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionRunner;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Command\UpdateLanguageSettingsCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\LanguageSettingsRepositoryInterface;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Public management workflows on three real autocommit connections. The interface seam pauses A immediately before
 * its upsert, after its next-position read (and identity INSERT for create). B initializes, C moves, then A resumes.
 * Every persistence operation uses the real repository; no sleep, transaction, schema change or simulated SQL result.
 */
final class SettingsInitializationRaceIntegrationTest extends MariaDbTestCase
{
    /** @return array<string, array{bool}> */
    public static function initializers(): array
    {
        return ['first settings update' => [false], 'create language' => [true]];
    }

    #[DataProvider('initializers')]
    public function test_a_late_initializer_preserves_a_completed_move(bool $create): void
    {
        $first = $this->addLanguage('First', 'fi');
        $second = $this->addLanguage('Second', 'se');
        $this->addSettings($first, sortOrder: 1);
        $this->addSettings($second, sortOrder: 2);
        $existingLanguageId = $create ? null : $this->addLanguage('Target', 'ta');
        $b = IntegrationDatabase::another();
        $c = IntegrationDatabase::another();
        $realA = new PdoLanguageSettingsRepository($this->pdo);
        $realB = new PdoLanguageSettingsRepository($b);
        $serviceB = new LanguageManagementService(new PdoLanguageRepository($b), $realB, createBoundary: static fn(callable $work): mixed => (new PdoTransactionRunner($b))->run($work));
        $serviceC = LanguageManagementService::fromPdo($c);
        $events = [];
        $settingsA = $this->createMock(LanguageSettingsRepositoryInterface::class);
        $settingsA->method('getByLanguageId')->willReturnCallback($realA->getByLanguageId(...));
        $settingsA->expects(self::once())->method('getNextSortOrder')->willReturnCallback(function () use ($realA, &$events): int {
            $next = $realA->getNextSortOrder();
            self::assertSame(3, $next);
            $events[] = 'A read 3';

            return $next;
        });
        $settingsA->method('updateSortOrder')->willReturnCallback($realA->updateSortOrder(...));
        $settingsA->expects(self::once())->method('upsert')->willReturnCallback(
            function (int $id, TextDirectionEnum $direction, ?string $icon, ?int $initialSortOrder = null) use ($create, $realA, $realB, $serviceB, $serviceC, $b, $c, $first, $second, &$events): bool {
                if ($create) {
                    // The registration is one transaction: its identity is not visible to another connection until the settings row is stored too.
                    self::assertTrue($this->pdo->inTransaction());
                    self::assertNull((new PdoLanguageRepository($b))->getById($id), 'the uncommitted identity is invisible to another connection');
                    $events[] = 'identity invisible';

                    return $initialSortOrder === null
                        ? $realA->upsert($id, $direction, $icon)
                        : $realA->upsert($id, $direction, $icon, $initialSortOrder);
                }

                self::assertFalse($this->pdo->inTransaction());
                self::assertFalse($b->inTransaction());
                self::assertFalse($c->inTransaction());
                self::assertNotNull((new PdoLanguageRepository($b))->getById($id), 'the identity is visible before A initializes');
                self::assertSame(0, IntegrationDatabase::integer($b, 'SELECT COUNT(*) FROM maa_language_core_language_settings WHERE language_id = ' . $id), 'A has not initialized the settings yet');
                $serviceB->updateLanguageSettings(new UpdateLanguageSettingsCommand($id, TextDirectionEnum::Ltr, 'b.svg'));
                self::assertSame(3, $realB->getByLanguageId($id)?->sortOrder);
                $events[] = 'B completed';
                $serviceC->updateLanguageSortOrder($id, 1);
                self::assertSame([$id => 1, $first => 2, $second => 3], $this->sortPositions(), 'C completed its move and shifts');
                $events[] = 'C completed';

                return $initialSortOrder === null
                    ? $realA->upsert($id, $direction, $icon)
                    : $realA->upsert($id, $direction, $icon, $initialSortOrder);
            },
        );
        $serviceA = new LanguageManagementService(new PdoLanguageRepository($this->pdo), $settingsA, createBoundary: fn(callable $work): mixed => (new PdoTransactionRunner($this->pdo))->run($work));
        if ($existingLanguageId === null) {
            $target = $serviceA->createLanguage(new CreateLanguageCommand('Target', 'ta', TextDirectionEnum::Rtl, 'a.svg'));
        } else {
            $target = $existingLanguageId;
            $serviceA->updateLanguageSettings(new UpdateLanguageSettingsCommand($target, TextDirectionEnum::Rtl, 'a.svg'));
        }
        $events[] = 'A completed';

        self::assertSame($create ? ['A read 3', 'identity invisible', 'A completed'] : ['A read 3', 'B completed', 'C completed', 'A completed'], $events, 'every request completed successfully');
        $stored = $realA->getByLanguageId($target);
        self::assertNotNull($stored);
        self::assertSame([TextDirectionEnum::Rtl, 'a.svg'], [$stored->direction, $stored->icon], 'A remains the last direction/icon writer');
        self::assertSame($create ? [$first => 1, $second => 2, $target => 3] : [$target => 1, $first => 2, $second => 3], $this->sortPositions(), $create ? 'the new language joins the end' : 'A must preserve C and every shifted row');
        self::assertFalse($this->pdo->inTransaction());
        self::assertFalse($b->inTransaction());
        self::assertFalse($c->inTransaction());
    }
}
