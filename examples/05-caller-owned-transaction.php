<?php

declare(strict_types=1);

// Example 05 — the Host owns the transaction: the service never begins, commits or rolls back one.
//
// Prerequisite: `schema/schema.language_core.sql` is installed in the database named by LANGUAGE_CORE_EXAMPLE_DSN.
// This example requires an empty language registry: it creates its own sample languages and refuses to run,
// writing nothing, when either package table already holds rows, so an existing registry is never altered.
//
//   LANGUAGE_CORE_EXAMPLE_DSN='mysql:host=127.0.0.1;dbname=app;charset=utf8mb4' LANGUAGE_CORE_EXAMPLE_USER=app \
//   LANGUAGE_CORE_EXAMPLE_PASSWORD=secret php examples/05-caller-owned-transaction.php

require __DIR__ . '/../vendor/autoload.php';

use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Consumer\Repository\Pdo\PdoLanguageDirectoryReader;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;

$pdo = new PDO(
    (string) getenv('LANGUAGE_CORE_EXAMPLE_DSN'),
    (string) getenv('LANGUAGE_CORE_EXAMPLE_USER'),
    (string) getenv('LANGUAGE_CORE_EXAMPLE_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

$rows = $pdo->query('SELECT (SELECT COUNT(*) FROM `maa_language_core_languages`) + (SELECT COUNT(*) FROM `maa_language_core_language_settings`)');
if ($rows === false || (int) $rows->fetchColumn() !== 0) {
    fwrite(STDERR, 'Example 05 requires an empty language registry; use a fresh development database.' . PHP_EOL);
    exit(1);
}

$service = new LanguageManagementService(new PdoLanguageRepository($pdo), new PdoLanguageSettingsRepository($pdo));
$directory = new PdoLanguageDirectoryReader($pdo);

// Input -> Public Call -> Result: a creation inside the caller's transaction is the caller's to keep or discard.
$pdo->beginTransaction();
$service->createLanguage(new CreateLanguageCommand('Spanish', 'es', TextDirectionEnum::Ltr, null));
$stillOpen = $pdo->inTransaction();
$visibleInside = $directory->findActiveByCode('es') !== null;
$pdo->rollBack();
$goneAfterRollback = $directory->findActiveByCode('es') === null;
echo 'rolled back: open=' . var_export($stillOpen, true) . ' visible=' . var_export($visibleInside, true) . ' gone=' . var_export($goneAfterRollback, true) . PHP_EOL;

$pdo->beginTransaction();
$service->createLanguage(new CreateLanguageCommand('Spanish', 'es', TextDirectionEnum::Ltr, null));
$pdo->commit();
$keptAfterCommit = $directory->findActiveByCode('es') !== null;
echo 'committed: kept=' . var_export($keptAfterCommit, true) . PHP_EOL;

// Boundary: without a surrounding transaction (autocommit) each write is stored as it runs, and the multi-step
// creation is not atomic on its own; wrap several mutations in your own transaction when they must succeed together.

if (!$stillOpen || !$visibleInside || !$goneAfterRollback || !$keptAfterCommit || $pdo->inTransaction()) {
    fwrite(STDERR, 'Example 05 did not produce the documented results.' . PHP_EOL);
    exit(1);
}
