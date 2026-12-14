<?php

declare(strict_types=1);

// Example 01 — create languages and read them back through the Operational Read lookups.
//
// Prerequisite: `schema/schema.language_core.sql` is installed in the database named by LANGUAGE_CORE_EXAMPLE_DSN.
// This example requires an empty language registry: it creates its own sample languages and refuses to run,
// writing nothing, when either package table already holds rows, so an existing registry is never altered.
//
//   LANGUAGE_CORE_EXAMPLE_DSN='mysql:host=127.0.0.1;dbname=app;charset=utf8mb4' LANGUAGE_CORE_EXAMPLE_USER=app \
//   LANGUAGE_CORE_EXAMPLE_PASSWORD=secret php examples/01-create-and-read.php

require __DIR__ . '/../vendor/autoload.php';

use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Consumer\Repository\Pdo\PdoLanguageDirectoryReader;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSearchReader;

// A qualified connection: an exact native non-persistent PDO with multi-statements disabled at construction.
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
    fwrite(STDERR, 'Example 01 requires an empty language registry; use a fresh development database.' . PHP_EOL);
    exit(1);
}
unset($rows);

$service = LanguageManagementService::fromPdo($pdo);
$directory = new PdoLanguageDirectoryReader($pdo);
$search = new PdoLanguageSearchReader($pdo);

// Input -> Public Call -> Result: each call creates the identity row and its settings row, and returns the new id.
$english = $service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr, 'flags/en.svg'));
$arabic = $service->createLanguage(new CreateLanguageCommand('Arabic', 'ar', TextDirectionEnum::Rtl, null));
$french = $service->createLanguage(new CreateLanguageCommand('French', 'fr', TextDirectionEnum::Ltr, null, isActive: false, fallbackLanguageId: $english));

$entry = $search->getById($arabic);
echo 'arabic: ' . ($entry->code ?? 'missing') . ' ' . ($entry->direction ?? '-') . ' sort ' . ($entry->sortOrder ?? 0) . PHP_EOL; // ar rtl sort 2

echo 'active: ' . implode(',', array_map(static fn($language): string => $language->code, $directory->listActive())) . PHP_EOL; // en,ar
echo 'default: ' . ($directory->findDefaultActive()->code ?? 'none') . PHP_EOL;                                                 // en

// Each lookup takes either identity: the same entry by id or by code (code equality follows the column collation).
echo 'ar by id = by code: ' . var_export($directory->findActiveById($arabic) == $directory->findActiveByCode('AR'), true) . PHP_EOL; // true

// Boundary: the Consumer lookups see only active languages; the Management lookups see any state; unknown reads as null.
echo 'fr by code: ' . var_export($directory->findActiveByCode('fr') !== null, true) . PHP_EOL;                                  // false
echo 'fr active by id: ' . var_export($directory->findActiveById($french) !== null, true) . PHP_EOL;                         // false
echo 'fr by id: ' . var_export($search->getById($french)?->fallbackLanguageId === $english, true) . PHP_EOL;                  // true
echo 'fr by code, any state: ' . var_export($search->getByCode('fr')?->id === $french, true) . PHP_EOL;                      // true
echo 'unknown: ' . var_export($search->getById(999999) === null, true) . PHP_EOL;                                             // true

if (
    $entry === null || $entry->code !== 'ar' || $entry->direction !== 'rtl' || $entry->sortOrder !== 2
    || array_map(static fn($language): string => $language->code, $directory->listActive()) !== ['en', 'ar']
    || $directory->findDefaultActive()?->code !== 'en'
    || $directory->findActiveByCode('fr') !== null
    || $directory->findActiveById($french) !== null
    || $directory->findActiveById($arabic) != $directory->findActiveByCode('AR')
    || $directory->findActiveById($arabic)?->code !== 'ar'
    || $search->getById($french)?->fallbackLanguageId !== $english
    || $search->getByCode('fr') != $search->getById($french)
    || $search->getByCode('fr')?->isActive !== false
    || $search->getById(999999) !== null
) {
    fwrite(STDERR, 'Example 01 did not produce the documented results.' . PHP_EOL);
    exit(1);
}
