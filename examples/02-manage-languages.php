<?php

declare(strict_types=1);

// Example 02 — change the registry through the Management API: activation, settings, name, code, fallback and order.
//
// Prerequisite: `schema/schema.language_core.sql` is installed in the database named by LANGUAGE_CORE_EXAMPLE_DSN.
// This example requires an empty language registry: it creates its own sample languages and refuses to run,
// writing nothing, when either package table already holds rows, so an existing registry is never altered.
//
//   LANGUAGE_CORE_EXAMPLE_DSN='mysql:host=127.0.0.1;dbname=app;charset=utf8mb4' LANGUAGE_CORE_EXAMPLE_USER=app \
//   LANGUAGE_CORE_EXAMPLE_PASSWORD=secret php examples/02-manage-languages.php

require __DIR__ . '/../vendor/autoload.php';

use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Command\UpdateLanguageSettingsCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageContextQuery;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSearchReader;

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
    fwrite(STDERR, 'Example 02 requires an empty language registry; use a fresh development database.' . PHP_EOL);
    exit(1);
}
unset($rows);

$service = new LanguageManagementService(new PdoLanguageRepository($pdo), new PdoLanguageSettingsRepository($pdo));
$search = new PdoLanguageSearchReader($pdo);
$context = new PdoLanguageContextQuery($pdo);

$english = $service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr, null));
$arabic = $service->createLanguage(new CreateLanguageCommand('Arabic', 'ar', TextDirectionEnum::Rtl, null));
$french = $service->createLanguage(new CreateLanguageCommand('French', 'fr', TextDirectionEnum::Ltr, null));

// Input -> Public Call -> Result: every call returns nothing; the registry changed and a later read shows it.
$service->setLanguageActive($french, false);
$service->updateLanguageSettings(new UpdateLanguageSettingsCommand($arabic, TextDirectionEnum::Rtl, 'flags/ar.svg'));
$service->updateLanguageName($french, 'Français');
$service->updateLanguageCode($french, 'fr-FR');
$service->setFallbackLanguage($french, $english);

// Sort order: the last language moves to the first position and the others shift by one.
$service->updateLanguageSortOrder($french, 1);
$order = array_map(static fn($language): string => $language->code, $context->listAllWithContext()->items);
echo 'order: ' . implode(',', $order) . PHP_EOL; // fr-FR,en,ar

$frenchEntry = $search->getById($french);
echo 'french: ' . ($frenchEntry->name ?? '-') . ' ' . ($frenchEntry->code ?? '-') . ' active=' . var_export($frenchEntry->isActive ?? null, true) . PHP_EOL;

// Boundary: a fallback is a stored link only; clearing it is explicit. The arabic icon was replaced as a whole.
$service->clearFallbackLanguage($french);
$clearedFrench = $search->getById($french);
echo 'fallback cleared: ' . var_export($clearedFrench !== null && $clearedFrench->fallbackLanguageId === null, true) . PHP_EOL; // true
echo 'arabic icon: ' . ($search->getById($arabic)->icon ?? 'none') . PHP_EOL;                                  // flags/ar.svg

if (
    $order !== ['fr-FR', 'en', 'ar']
    || $frenchEntry === null || $frenchEntry->name !== 'Français' || $frenchEntry->code !== 'fr-FR' || $frenchEntry->isActive || $frenchEntry->fallbackLanguageId !== $english
    || $clearedFrench === null || $clearedFrench->id !== $french || $clearedFrench->code !== 'fr-FR' || $clearedFrench->fallbackLanguageId !== null
    || $search->getById($arabic)?->icon !== 'flags/ar.svg'
) {
    fwrite(STDERR, 'Example 02 did not produce the documented results.' . PHP_EOL);
    exit(1);
}
