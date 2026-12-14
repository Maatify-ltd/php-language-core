<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use PDO;
use PDOException;

/**
 * `PdoLanguageSettingsRepository` on a real MariaDB (Integration): one settings row per language, the cascade, the
 * result each update reports, and the sort positions managed through `maatify/php-persistence`.
 */
final class PdoLanguageSettingsRepositoryIntegrationTest extends MariaDbTestCase
{
    private PdoLanguageSettingsRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = new PdoLanguageSettingsRepository($this->pdo);
    }

    public function test_upsert_inserts_once_then_updates_the_same_row_and_keeps_the_position(): void
    {
        $id = $this->addLanguage('Arabic', 'ar');

        self::assertTrue($this->repository->upsert($id, TextDirectionEnum::Rtl, 'a.svg'));
        $this->pdo->exec('UPDATE maa_language_core_language_settings SET sort_order = 7 WHERE language_id = ' . $id);
        self::assertTrue($this->repository->upsert($id, TextDirectionEnum::Ltr, null));

        $settings = $this->repository->getByLanguageId($id);
        self::assertNotNull($settings);
        self::assertSame([$id, TextDirectionEnum::Ltr, null, 7], [$settings->languageId, $settings->direction, $settings->icon, $settings->sortOrder]);
        self::assertSame(1, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings'));
    }

    public function test_upsert_raises_no_server_warning_on_the_insert_or_the_update_path(): void
    {
        $id = $this->addLanguage('Arabic', 'ar');

        $this->repository->upsert($id, TextDirectionEnum::Rtl, 'a.svg');
        self::assertSame([], $this->serverWarnings(), 'the insert path');

        $this->repository->upsert($id, TextDirectionEnum::Ltr, null);
        self::assertSame([], $this->serverWarnings(), 'the duplicate-key update path (MySQL 8.4 warns for `VALUES()` in it)');
    }

    /** @return list<array<string, mixed>> */
    private function serverWarnings(): array
    {
        $statement = $this->pdo->query('SHOW WARNINGS');
        self::assertInstanceOf(\PDOStatement::class, $statement);

        /** @var list<array<string, mixed>> $warnings */
        $warnings = array_values($statement->fetchAll(PDO::FETCH_ASSOC));

        return $warnings;
    }

    public function test_a_new_settings_row_starts_at_position_zero(): void
    {
        $id = $this->addLanguage('Arabic', 'ar');

        $this->repository->upsert($id, TextDirectionEnum::Rtl, null);

        self::assertSame(0, $this->repository->getByLanguageId($id)?->sortOrder);
    }

    public function test_settings_of_a_language_without_a_row_or_with_an_impossible_id_read_as_none(): void
    {
        $id = $this->addLanguage('Bare', 'ba');

        self::assertNull($this->repository->getByLanguageId($id));
        self::assertNull($this->repository->getByLanguageId(0));
        self::assertNull($this->repository->getByLanguageId(-4));
    }

    public function test_settings_by_code_are_the_raw_row_of_that_languages_id_in_any_state(): void
    {
        $active = $this->addLanguage('Arabic', 'ar-EG');
        $inactive = $this->addLanguage('Hidden', 'hd', false);
        $bare = $this->addLanguage('Bare', 'ba');
        $numeric = $this->addLanguage('Numeric', '123');
        $this->addSettings($active, 'rtl', '', 4);
        $this->addSettings($inactive, 'ltr', 'h.svg', 2);
        $this->addSettings($numeric, 'ltr', null, 1);

        foreach ([[$active, 'AR-eg'], [$inactive, 'HD'], [$numeric, '123']] as [$id, $code]) {
            $byCode = $this->repository->getByLanguageCode($code);
            self::assertNotNull($byCode);
            self::assertEquals($this->repository->getByLanguageId($id), $byCode);
            self::assertSame($this->repository->getByLanguageId($id)?->jsonSerialize(), $byCode->jsonSerialize());
        }
        $raw = $this->repository->getByLanguageCode('ar-eg');
        self::assertSame([$active, TextDirectionEnum::Rtl, '', 4], [$raw?->languageId, $raw?->direction, $raw?->icon, $raw?->sortOrder], 'the empty icon stays an empty string');
        self::assertNull($this->repository->getByLanguageId($bare));
        self::assertNull($this->repository->getByLanguageCode('ba'), 'a language without a settings row');
        self::assertNull($this->repository->getByLanguageCode('zz'), 'no language has that code');
        self::assertNull($this->repository->getByLanguageCode('0123'), 'no numeric coercion');
        self::assertNull($this->repository->getByLanguageCode('ar%'), 'no wildcard');
        self::assertNull($this->repository->getByLanguageCode(''));
    }

    public function test_settings_for_a_missing_language_are_the_foreign_key_error(): void
    {
        try {
            $this->repository->upsert(999, TextDirectionEnum::Ltr, null);
            self::fail('Expected a foreign key PDOException.');
        } catch (PDOException $e) {
            self::assertSame(1452, IntegrationDatabase::driverCode($e));
        }
    }

    public function test_a_second_settings_row_for_one_language_is_refused_by_the_unique_key(): void
    {
        $id = $this->addLanguage('Arabic', 'ar');
        $this->addSettings($id);

        try {
            $this->addSettings($id, 'rtl');
            self::fail('Expected a duplicate key PDOException.');
        } catch (PDOException $e) {
            self::assertSame(1062, IntegrationDatabase::driverCode($e));
        }
    }

    public function test_deleting_a_language_deletes_its_settings(): void
    {
        $kept = $this->addLanguage('Kept', 'ke');
        $gone = $this->addLanguage('Gone', 'go');
        $this->addSettings($kept);
        $this->addSettings($gone);

        $this->pdo->exec('DELETE FROM maa_language_core_languages WHERE id = ' . $gone);

        self::assertNotNull($this->repository->getByLanguageId($kept));
        self::assertNull($this->repository->getByLanguageId($gone), 'ON DELETE CASCADE removed the settings');
    }

    public function test_the_next_position_is_one_on_an_empty_table_and_one_past_the_maximum_otherwise(): void
    {
        self::assertSame(1, $this->repository->getNextSortOrder());

        $a = $this->addLanguage('A', 'la');
        $b = $this->addLanguage('B', 'lb');
        $this->addSettings($a, 'ltr', null, 5);
        $this->addSettings($b, 'ltr', null, 40);

        self::assertSame(41, $this->repository->getNextSortOrder());
    }

    public function test_a_move_shifts_the_languages_between_the_old_and_the_new_position(): void
    {
        [$a, $b, $c] = $this->threeAtPositions123();

        self::assertTrue($this->repository->moveSortOrder($c, 1));
        self::assertSame([$c => 1, $a => 2, $b => 3], $this->sortPositions());

        self::assertTrue($this->repository->moveSortOrder($c, 3));
        self::assertSame([$a => 1, $b => 2, $c => 3], $this->sortPositions());
    }

    public function test_a_move_beyond_the_last_position_is_limited_and_a_move_to_the_same_position_is_a_match_without_change(): void
    {
        [$a, $b, $c] = $this->threeAtPositions123();

        self::assertTrue($this->repository->moveSortOrder($a, PHP_INT_MAX));
        self::assertSame([$b => 1, $c => 2, $a => 3], $this->sortPositions());
        self::assertTrue($this->repository->moveSortOrder($b, 1));
        self::assertSame([$b => 1, $c => 2, $a => 3], $this->sortPositions());
    }

    public function test_a_move_of_a_language_without_settings_reports_no_match_and_changes_nothing(): void
    {
        [$a, $b, $c] = $this->threeAtPositions123();
        $bare = $this->addLanguage('Bare', 'ba');

        self::assertFalse($this->repository->moveSortOrder($bare, 1));
        self::assertFalse($this->repository->moveSortOrder(999, 1));
        self::assertSame([$a => 1, $b => 2, $c => 3], $this->sortPositions());
    }

    /**
     * @return array{int, int, int}
     */
    private function threeAtPositions123(): array
    {
        $ids = [];
        foreach ([['A', 'la'], ['B', 'lb'], ['C', 'lc']] as $position => [$name, $code]) {
            $id = $this->addLanguage($name, $code);
            $this->addSettings($id, 'ltr', null, $position + 1);
            $ids[] = $id;
        }

        return [$ids[0], $ids[1], $ids[2]];
    }
}
