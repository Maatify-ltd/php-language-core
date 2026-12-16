<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\DTO\LanguageCollectionDTO;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageContextQuery;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;

/**
 * Three whole-set collection reads: `listAll` and `listAllWithContext` both use an all-state predicate; `listActiveForSelect`
 * uses an active-with-settings predicate. Counts by independent SQL predicate; sizes 100/101/2500 with and without
 * pre-existing rows in rolled-back fixtures. Search and other directory reads have their own tests.
 *
 * Each read has its own predicate (`listAll`/`listAllWithContext`: all states; `listActiveForSelect`: active with
 * settings row), so a fixture is built per read: rows are added until the read's own SQL predicate, counted
 * independently, selects exactly the wanted number. That holds whatever the database already contains (the case "with
 * pre-existing languages" adds active, inactive and settings-less rows first). Everything runs in a transaction that
 * is rolled back.
 */
final class LanguageRegistryHasNoMaximumIntegrationTest extends MariaDbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (!$this->ownsSchema()) {
            return;
        }

        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }

        parent::tearDown();
    }

    /** @return array<string, array{0: string, 1: bool}> every read, with and without pre-existing languages */
    public static function reads(): array
    {
        $cases = [];
        foreach (['listAll', 'listActiveForSelect', 'listAllWithContext'] as $read) {
            $cases[$read . ', empty registry'] = [$read, false];
            $cases[$read . ', with pre-existing languages'] = [$read, true];
        }

        return $cases;
    }

    /** @return array<string, array{0: string, 1: bool, 2: int}> */
    public static function sizes(): array
    {
        $cases = [];
        foreach (self::reads() as $name => [$read, $withPreExisting]) {
            foreach ([100, 101, 2500] as $size) {
                $cases[$name . ', ' . $size . ' languages'] = [$read, $withPreExisting, $size];
            }
        }

        return $cases;
    }

    #[DataProvider('sizes')]
    public function test_every_language_is_returned_whatever_the_registry_size(string $read, bool $withPreExisting, int $size): void
    {
        $this->arrange($read, $size, $withPreExisting);

        self::assertSame($size, $this->matching($read));
        self::assertCount($size, $this->call($read)->items);
    }

    private function arrange(string $read, int $matching, bool $withPreExisting): void
    {
        if ($withPreExisting) {
            // every kind of row a read can see or skip: active with settings, inactive with settings, active without settings
            $this->pdo->exec("INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (9601, 'ZX Pre Active', 'zxp1', 1), (9602, 'ZX Pre Inactive', 'zxp2', 0), (9603, 'ZX Pre Bare', 'zxp3', 1)");
            $this->pdo->exec("INSERT INTO maa_language_core_language_settings (language_id, direction, sort_order) VALUES (9601, 'ltr', 900), (9602, 'ltr', 901)");
        }

        $already = $this->matching($read);
        self::assertLessThanOrEqual($matching, $already, 'the disposable database holds more languages than this case needs');

        for ($i = 1; $i <= $matching - $already; $i++) {
            $id = 9700 + $i;
            $this->pdo->exec("INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES ({$id}, 'ZX Bulk {$i}', 'zxb{$i}', 1)");
            $this->pdo->exec("INSERT INTO maa_language_core_language_settings (language_id, direction, sort_order) VALUES ({$id}, 'ltr', {$i})");
        }
    }

    /** How many rows the read selects, counted independently with the read's own predicate. */
    private function matching(string $read): int
    {
        $sql = match ($read) {
            'listAll', 'listAllWithContext' => 'SELECT COUNT(*) FROM maa_language_core_languages',
            'listActiveForSelect' => 'SELECT COUNT(*) FROM maa_language_core_languages l INNER JOIN maa_language_core_language_settings s ON s.language_id = l.id WHERE l.is_active = 1',
            default => throw new \InvalidArgumentException('Unknown read: ' . $read),
        };

        return IntegrationDatabase::integer($this->pdo, $sql);
    }

    private function call(string $read): LanguageCollectionDTO
    {
        $repository = new PdoLanguageRepository($this->pdo);
        $context = new PdoLanguageContextQuery($this->pdo);

        return match ($read) {
            'listAll' => $repository->listAll(),
            'listActiveForSelect' => (new \Maatify\LanguageCore\Consumer\Repository\Pdo\PdoLanguageDirectoryReader($this->pdo))->listActiveForSelect(),
            'listAllWithContext' => $context->listAllWithContext(),
            default => throw new \InvalidArgumentException('Unknown read: ' . $read),
        };
    }
}
