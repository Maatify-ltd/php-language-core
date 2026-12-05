<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\DTO\LanguageDTO;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageContextQuery;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;

/**
 * `PdoLanguageContextQuery` on a real MariaDB (Integration): the four reads join the settings when there are any,
 * order the lists by position (languages without settings last, then id) and read an unknown language as none. The
 * registry bound of the two list reads is checked in `LanguageRegistryBoundIntegrationTest`.
 */
final class PdoLanguageContextQueryIntegrationTest extends MariaDbTestCase
{
    private PdoLanguageContextQuery $query;

    protected function setUp(): void
    {
        parent::setUp();
        $this->query = new PdoLanguageContextQuery($this->pdo);
    }

    public function test_by_id_joins_the_settings_and_a_language_without_settings_has_null_icon_and_direction(): void
    {
        $with = $this->addLanguage('Arabic', 'ar');
        $without = $this->addLanguage('Bare', 'ba', false, $with);
        $this->addSettings($with, 'rtl', 'a.svg', 2);

        $found = $this->query->getByIdWithContext($with);
        self::assertNotNull($found);
        self::assertSame([$with, 'Arabic', 'ar', true, null, 'a.svg', 'rtl'], [$found->id, $found->name, $found->code, $found->isActive, $found->fallbackLanguageId, $found->icon, $found->direction]);

        $bare = $this->query->getByIdWithContext($without);
        self::assertNotNull($bare);
        self::assertSame([false, $with, null, null], [$bare->isActive, $bare->fallbackLanguageId, $bare->icon, $bare->direction]);
    }

    public function test_by_id_reads_an_unknown_or_impossible_id_as_none(): void
    {
        $this->addLanguage('English', 'en');

        self::assertNull($this->query->getByIdWithContext(999));
        self::assertNull($this->query->getByIdWithContext(0));
        self::assertNull($this->query->getByIdWithContext(-1));
    }

    public function test_by_code_follows_the_column_collation_and_returns_the_stored_code(): void
    {
        $id = $this->addLanguage('Arabic (EG)', 'ar-EG');
        $this->addSettings($id, 'rtl', null, 1);

        $found = $this->query->getByCodeWithContext('AR-eg');

        self::assertNotNull($found);
        self::assertSame([$id, 'ar-EG', 'rtl'], [$found->id, $found->code, $found->direction]);
        self::assertNull($this->query->getByCodeWithContext('ar'));
        self::assertNull($this->query->getByCodeWithContext(''));
    }

    public function test_by_code_reads_a_language_without_settings_with_null_icon_and_direction(): void
    {
        $id = $this->addLanguage('Bare', 'ba');

        $found = $this->query->getByCodeWithContext('ba');

        self::assertNotNull($found);
        self::assertSame([$id, null, null], [$found->id, $found->icon, $found->direction]);
    }

    public function test_the_list_of_all_languages_is_ordered_by_position_with_languages_without_settings_last_then_by_id(): void
    {
        $bareLow = $this->addLanguage('Bare low id', 'b1');
        $second = $this->addLanguage('Second', 'sc');
        $first = $this->addLanguage('First', 'fi');
        $tie = $this->addLanguage('Tie', 'ti');
        $inactive = $this->addLanguage('Inactive', 'in', false);
        $bareHigh = $this->addLanguage('Bare high id', 'b2');
        $this->addSettings($second, 'ltr', null, 5);
        $this->addSettings($first, 'rtl', null, 1);
        $this->addSettings($tie, 'ltr', null, 5);
        $this->addSettings($inactive, 'ltr', null, 3);

        $ids = $this->ids($this->query->listAllWithContext()->items);

        self::assertSame([$first, $inactive, $second, $tie, $bareLow, $bareHigh], $ids);
    }

    public function test_the_list_of_active_languages_leaves_out_the_inactive_ones_and_keeps_the_same_order(): void
    {
        $bare = $this->addLanguage('Bare', 'ba');
        $second = $this->addLanguage('Second', 'sc');
        $first = $this->addLanguage('First', 'fi');
        $inactive = $this->addLanguage('Inactive', 'in', false);
        $this->addSettings($second, 'ltr', null, 2);
        $this->addSettings($first, 'rtl', 'f.svg', 1);
        $this->addSettings($inactive, 'ltr', null, 0);

        $items = $this->query->listActiveWithContext()->items;

        self::assertSame([$first, $second, $bare], $this->ids($items), 'a language without settings is listed (last), an inactive one is not');
        self::assertSame(['f.svg', 'rtl'], [$items[0]->icon, $items[0]->direction]);
    }

    public function test_the_lists_are_empty_collections_on_an_empty_registry(): void
    {
        self::assertTrue($this->query->listAllWithContext()->isEmpty());
        self::assertTrue($this->query->listActiveWithContext()->isEmpty());
    }

    /**
     * @param list<LanguageDTO> $items
     * @return list<int>
     */
    private function ids(array $items): array
    {
        return array_map(static fn(LanguageDTO $language): int => $language->id, $items);
    }
}
