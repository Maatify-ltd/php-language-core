<?php

declare(strict_types=1);

// Example 03 — filter, order, count and page languages for a Host list, and read the language-with-settings model.
//
// Prerequisites: run this only against a fresh, disposable development database that has `schema/schema.language_core.sql`
// installed, with no concurrent users or writers during the run. The schema is destructive and fresh-only: install it
// separately, never on existing data. The example leaves its own sample rows behind, so use a fresh database for each run.
// The empty-registry check below is an initial preflight only, not a concurrency guarantee: it refuses to run, writing
// nothing, when either package table already holds rows. The DSN and credentials are illustrative values for that
// disposable example environment, never for a real database.
//
//   LANGUAGE_CORE_EXAMPLE_DSN='mysql:host=127.0.0.1;dbname=language_core_example_disposable;charset=utf8mb4' \
//   LANGUAGE_CORE_EXAMPLE_USER=example_user LANGUAGE_CORE_EXAMPLE_PASSWORD=example_disposable_password php examples/03-search-and-context.php

require __DIR__ . '/../vendor/autoload.php';

use Maatify\LanguageCore\Management\Criteria\LanguageSearchCriteria;
use Maatify\LanguageCore\DTO\LanguageDirectoryEntryDTO;
use Maatify\LanguageCore\Enum\LanguageSearchOrderEnum;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageContextQuery;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSearchReader;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;

$pdo = new PDO(
    (string) getenv('LANGUAGE_CORE_EXAMPLE_DSN'),
    (string) getenv('LANGUAGE_CORE_EXAMPLE_USER'),
    (string) getenv('LANGUAGE_CORE_EXAMPLE_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false],
);

$rows = $pdo->query('SELECT (SELECT COUNT(*) FROM `maa_language_core_languages`) + (SELECT COUNT(*) FROM `maa_language_core_language_settings`)');
$existing = $rows === false ? false : $rows->fetchColumn();
// Only an affirmative zero (native `0` or `'0'`) with the cursor confirmed closed is an empty registry.
if ($rows === false || $rows->closeCursor() !== true || !($existing === 0 || $existing === '0')) {
    fwrite(STDERR, 'Example 03 requires an empty language registry; use a fresh development database.' . PHP_EOL);
    exit(1);
}
unset($rows);

$service = LanguageManagementService::fromPdo($pdo);
$search = new PdoLanguageSearchReader($pdo);
$context = new PdoLanguageContextQuery($pdo);

$englishId = $service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr, 'flags/en.svg'));
$arabicId = $service->createLanguage(new CreateLanguageCommand('Arabic', 'ar', TextDirectionEnum::Rtl, null));
$frenchId = $service->createLanguage(new CreateLanguageCommand('French', 'fr', TextDirectionEnum::Ltr, null, isActive: false));
$service->updateLanguageSortOrder($service->createLanguage(new CreateLanguageCommand('German', 'de', TextDirectionEnum::Ltr, null)), 1);

/**
 * @param list<LanguageDirectoryEntryDTO> $entries
 * @return list<string>
 */
function codes(array $entries): array
{
    return array_map(static fn(LanguageDirectoryEntryDTO $entry): string => $entry->code, $entries);
}

// Input -> Public Call -> Result: the supplied filters combine with AND; the order always ends with the id.
$byId = codes($search->search(new LanguageSearchCriteria()));
$bySort = codes($search->search(new LanguageSearchCriteria(order: LanguageSearchOrderEnum::BySortOrderThenId)));
$rtl = codes($search->search(new LanguageSearchCriteria(direction: TextDirectionEnum::Rtl)));
$inactive = codes($search->search(new LanguageSearchCriteria(isActive: false)));
$fragment = codes($search->search(new LanguageSearchCriteria(nameContains: 'ngli')));
echo 'by id: ' . implode(',', $byId) . PHP_EOL;       // en,ar,fr,de
echo 'by sort: ' . implode(',', $bySort) . PHP_EOL;   // de,en,ar,fr
echo 'rtl: ' . implode(',', $rtl) . PHP_EOL;          // ar
echo 'active count: ' . $search->count(new LanguageSearchCriteria(isActive: true)) . PHP_EOL; // 3
// A list of codes: any listed code matches (equality under the column collation), still AND-ed with the other filters.
$listed = codes($search->search(new LanguageSearchCriteria(isActive: true, codes: ['FR', 'de', 'ar', 'de'])));
echo 'listed active: ' . implode(',', $listed) . PHP_EOL; // ar,de
// Ids and codes together: a language must satisfy every supplied filter (intersection across filters) and matches a
// list when it is any member of it (membership within a list). English, Arabic and French by id; Arabic, German and
// French by code: only Arabic and French are in both, and only Arabic of those is also active.
$idsAndCodes = new LanguageSearchCriteria(ids: [$englishId, $arabicId, $frenchId], codes: ['ar', 'DE', 'fr']);
$both = codes($search->search($idsAndCodes));
$bothActive = codes($search->search(new LanguageSearchCriteria(ids: [$englishId, $arabicId, $frenchId], codes: ['ar', 'DE', 'fr'], isActive: true)));
echo 'ids and codes: ' . implode(',', $both) . ' count=' . $search->count($idsAndCodes) . ' active: ' . implode(',', $bothActive) . PHP_EOL; // ar,fr count=2 active: ar

// A filtered, code-ascending page: total counts the registry; filtered counts active languages.
foreach ([1 => ['ar', 'de'], 2 => ['en']] as $number => $expectedCodes) {
    $page = $search->searchPage(
        new LanguageSearchCriteria(isActive: true),
        new PageRequest(page: $number, perPage: 2, sortBy: 'code', sortDirection: 'ASC'),
    );
    echo 'active page ' . $page->page . ': ' . implode(',', codes($page->data))
        . ' total=' . $page->total . ' filtered=' . $page->filtered . ' pages=' . $page->totalPages . PHP_EOL;
    // page 1: ar,de total=4 filtered=3 pages=2; page 2: en total=4 filtered=3 pages=2.
    if (
        codes($page->data) !== $expectedCodes || $page->total !== 4 || $page->filtered !== 3
        || $page->totalPages !== 2 || $page->page !== $number || $page->perPage !== 2
        || $page->hasNext !== ($number === 1) || $page->hasPrevious !== ($number === 2)
    ) {
        fwrite(STDERR, 'Example 03 did not produce the documented pages.' . PHP_EOL);
        exit(1);
    }
}

// A page of a codes list: duplicates and case do not matter; fr matches although inactive, because only the list filters.
$codesPage = $search->searchPage(
    new LanguageSearchCriteria(codes: ['FR', 'de', 'ar', 'de']),
    new PageRequest(page: 1, perPage: 2, sortBy: 'code', sortDirection: 'ASC'),
);
$codesCount = $search->count(new LanguageSearchCriteria(codes: ['FR', 'de', 'ar', 'de']));
echo 'codes page ' . $codesPage->page . ': ' . implode(',', codes($codesPage->data))
    . ' total=' . $codesPage->total . ' filtered=' . $codesPage->filtered . ' count=' . $codesCount . PHP_EOL;
// codes page 1: ar,de total=4 filtered=3 count=3
if (
    codes($codesPage->data) !== ['ar', 'de'] || $codesPage->total !== 4 || $codesPage->filtered !== 3
    || $codesCount !== 3 || $codesPage->totalPages !== 2 || !$codesPage->hasNext
) {
    fwrite(STDERR, 'Example 03 did not produce the documented codes page.' . PHP_EOL);
    exit(1);
}

// Boundary: '%' and '_' in a fragment are literal characters, so they match nothing here.
$wildcard = $search->search(new LanguageSearchCriteria(nameContains: '%'));

// The joined read model, serialized as the camelCase JSON a Host would return.
$english = $context->getByIdWithContext($englishId);
echo 'json: ' . json_encode($english, JSON_THROW_ON_ERROR) . PHP_EOL;
// The same language and context by code.
$englishByCode = $context->getByCodeWithContext('EN');
echo 'same by code: ' . var_export($englishByCode == $english, true) . PHP_EOL; // true

if (
    $byId !== ['en', 'ar', 'fr', 'de'] || $bySort !== ['de', 'en', 'ar', 'fr'] || $rtl !== ['ar'] || $inactive !== ['fr'] || $fragment !== ['en']
    || $search->count(new LanguageSearchCriteria(isActive: true)) !== 3 || $wildcard !== []
    || $english === null || $english->icon !== 'flags/en.svg' || $english->direction !== 'ltr'
    || $listed !== ['ar', 'de'] || $both !== ['ar', 'fr'] || $search->count($idsAndCodes) !== 2 || $bothActive !== ['ar'] || $englishByCode != $english || $englishByCode?->code !== 'en'
) {
    fwrite(STDERR, 'Example 03 did not produce the documented results.' . PHP_EOL);
    exit(1);
}
