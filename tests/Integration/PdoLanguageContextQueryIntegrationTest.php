<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\DTO\LanguageDTO;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageContextQuery;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;

/**
 * `PdoLanguageContextQuery` on a real MariaDB (Integration): one whole-set list and two lookups (id and code), on
 * both native and emulated prepared-statement connections. The list read joins optional settings, orders by position
 * (languages without settings last, then id), and returns all states. The whole-set size contract is verified in
 * `LanguageRegistryHasNoMaximumIntegrationTest`.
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

    public function test_by_code_is_the_same_language_and_context_as_by_id_in_any_state(): void
    {
        $with = $this->addLanguage('Arabic', 'ar-EG');
        $without = $this->addLanguage('Bare', 'ba', false, $with);
        $empty = $this->addLanguage('Empty icon', 'ei');
        $numeric = $this->addLanguage('Numeric', '123');
        $this->addSettings($with, 'rtl', 'a.svg', 2);
        $this->addSettings($empty, 'ltr', '', 3);

        foreach ([[$with, 'AR-eg'], [$without, 'BA'], [$empty, 'ei'], [$numeric, '123']] as [$id, $code]) {
            $byCode = $this->query->getByCodeWithContext($code);
            self::assertNotNull($byCode);
            self::assertEquals($this->query->getByIdWithContext($id), $byCode);
            self::assertSame($this->query->getByIdWithContext($id)?->jsonSerialize(), $byCode->jsonSerialize());
        }
        $found = $this->query->getByCodeWithContext('ar-eg');
        self::assertSame(['ar-EG', 'a.svg', 'rtl'], [$found?->code, $found?->icon, $found?->direction], 'the stored spelling and the settings context');
        self::assertArrayNotHasKey('sortOrder', $found?->jsonSerialize() ?? []);
        self::assertSame([false, null, null], [$this->query->getByCodeWithContext('ba')?->isActive, $this->query->getByCodeWithContext('ba')?->icon, $this->query->getByCodeWithContext('ba')?->direction]);
        self::assertNull($this->query->getByCodeWithContext('ei')?->icon, 'an empty icon is normalized as in every LanguageDTO');
        self::assertNull($this->query->getByCodeWithContext('zz'));
        self::assertNull($this->query->getByCodeWithContext('0123'));
        self::assertNull($this->query->getByCodeWithContext('ar%'));
        self::assertNull($this->query->getByCodeWithContext(''));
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

    public function test_the_list_is_an_empty_collection_on_an_empty_registry(): void
    {
        self::assertTrue($this->query->listAllWithContext()->isEmpty());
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
