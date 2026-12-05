<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit;

use Maatify\LanguageCore\DTO\LanguageCollectionDTO;
use Maatify\LanguageCore\DTO\LanguageDTO;
use Maatify\LanguageCore\DTO\LanguageSettingsDTO;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageCoreExceptionInterface;
use PHPUnit\Framework\TestCase;

/**
 * Package-level contracts of LanguageCore that need no database: every package exception carries the package
 * marker, and the DTOs serialize to the documented shape.
 */
final class LanguageCorePackageContractTest extends TestCase
{
    public function test_every_package_exception_implements_the_marker(): void
    {
        $directory = dirname(__DIR__, 2) . '/src/Exception';
        $checked = 0;

        foreach (glob($directory . '/*Exception.php') ?: [] as $file) {
            $class = 'Maatify\\LanguageCore\\Exception\\' . basename($file, '.php');
            self::assertTrue(class_exists($class), $class);
            self::assertTrue(is_subclass_of($class, LanguageCoreExceptionInterface::class), $class . ' must implement the marker');
            $checked++;
        }

        self::assertGreaterThanOrEqual(10, $checked);
    }

    public function test_the_package_keeps_no_local_ordering_engine(): void
    {
        $root = dirname(__DIR__, 2) . '/src';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $scanned = 0;

        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $scanned++;
            self::assertDoesNotMatchRegularExpression(
                '/sort_order\s*[+-]\s*1/i',
                (string) file_get_contents($file->getPathname()),
                $file->getFilename() . ' must not shift positions locally; ordering is delegated to maatify/php-persistence',
            );
        }

        self::assertGreaterThan(10, $scanned);
        self::assertStringContainsString(
            'Ordering\\Repository\\ScopedOrderingManager',
            (string) file_get_contents($root . '/Repository/Pdo/PdoLanguageSettingsRepository.php'),
        );
    }

    public function test_language_dto_serializes_to_the_documented_shape(): void
    {
        $dto = new LanguageDTO(1, 'English', 'en', true, null, '2026-01-01 00:00:00', null, 'flags/en.svg', 'ltr');

        self::assertSame(
            ['id' => 1, 'name' => 'English', 'code' => 'en', 'isActive' => true, 'fallbackLanguageId' => null, 'createdAt' => '2026-01-01 00:00:00', 'updatedAt' => null, 'icon' => 'flags/en.svg', 'direction' => 'ltr'],
            $dto->jsonSerialize(),
        );
    }

    public function test_settings_dto_serializes_the_direction_as_its_value(): void
    {
        $dto = new LanguageSettingsDTO(2, TextDirectionEnum::Rtl, null, 5);

        self::assertSame(['languageId' => 2, 'direction' => 'rtl', 'icon' => null, 'sortOrder' => 5], $dto->jsonSerialize());
    }

    public function test_collection_serializes_its_items_and_reports_emptiness(): void
    {
        $item = new LanguageDTO(1, 'English', 'en', true, null, '2026-01-01 00:00:00', null);
        $collection = new LanguageCollectionDTO([$item]);

        self::assertFalse($collection->isEmpty());
        self::assertSame(['items' => [$item]], $collection->jsonSerialize());
        self::assertTrue((new LanguageCollectionDTO([]))->isEmpty());
        self::assertSame('{"items":[]}', json_encode(new LanguageCollectionDTO([])));
    }
}
