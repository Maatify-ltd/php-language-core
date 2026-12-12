<?php

declare(strict_types=1);

// Example 05 — one business unit of several writes: the Host opens the shared matched-mutation owner's root.
//
// The package's matched updates (name, code, active, fallback, direction, icon, sort position) join a root opened by
// the Host through `LanguageCoreMatchedMutations`; they do not join a raw `beginTransaction()` (they refuse it before
// any write). Throw inside the root to roll everything back; the exact failure escapes unchanged.
//
// Prerequisite: `schema/schema.language_core.sql` is installed in the database named by LANGUAGE_CORE_EXAMPLE_DSN.
// This example requires an empty language registry: it creates its own sample languages and refuses to run,
// writing nothing, when either package table already holds rows, so an existing registry is never altered.
//
//   LANGUAGE_CORE_EXAMPLE_DSN='mysql:host=127.0.0.1;dbname=app;charset=utf8mb4' LANGUAGE_CORE_EXAMPLE_USER=app \
//   LANGUAGE_CORE_EXAMPLE_PASSWORD=secret php examples/05-caller-owned-transaction.php

require __DIR__ . '/../vendor/autoload.php';

use Maatify\LanguageCore\Consumer\Repository\Pdo\PdoLanguageDirectoryReader;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\Pdo\LanguageCoreMatchedMutations;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;

// A qualified connection: exact native non-persistent PDO, multi-statements disabled at construction.
$pdo = new PDO(
    (string) getenv('LANGUAGE_CORE_EXAMPLE_DSN'),
    (string) getenv('LANGUAGE_CORE_EXAMPLE_USER'),
    (string) getenv('LANGUAGE_CORE_EXAMPLE_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false],
);

$rows = $pdo->query('SELECT (SELECT COUNT(*) FROM `maa_language_core_languages`) + (SELECT COUNT(*) FROM `maa_language_core_language_settings`)');
if ($rows === false || (int) $rows->fetchColumn() !== 0) {
    fwrite(STDERR, 'Example 05 requires an empty language registry; use a fresh development database.' . PHP_EOL);
    exit(1);
}

$service = new LanguageManagementService(new PdoLanguageRepository($pdo), new PdoLanguageSettingsRepository($pdo));
$directory = new PdoLanguageDirectoryReader($pdo);
$owner = LanguageCoreMatchedMutations::for($pdo)->owner();

// Input -> Public Call -> Result: a business unit inside the root is the Host's to keep or discard.
try {
    $owner->newTransaction()->run(static function () use ($service): void {
        $spanish = $service->createLanguage(new CreateLanguageCommand('Spanish', 'es', TextDirectionEnum::Ltr, null));
        $service->updateLanguageName($spanish, 'Español');

        throw new RuntimeException('the business rule rejects the unit');
    });
} catch (RuntimeException) {
    // The exact first failure escaped; the root rolled the whole unit back.
}
$goneAfterRollback = $directory->findActiveByCode('es') === null;
echo 'rolled back: gone=' . var_export($goneAfterRollback, true) . PHP_EOL;

$owner->newTransaction()->run(static function () use ($service): void {
    $spanish = $service->createLanguage(new CreateLanguageCommand('Spanish', 'es', TextDirectionEnum::Ltr, null));
    $service->updateLanguageName($spanish, 'Español');
});
$keptAfterCommit = $directory->findActiveByCode('es')?->name === 'Español';
echo 'committed: kept=' . var_export($keptAfterCommit, true) . PHP_EOL;

// Boundary: a raw transaction is not joined by a matched update. It is refused before any write and stays yours.
$spanish = $directory->findActiveByCode('es')?->id;
if ($spanish === null) {
    fwrite(STDERR, 'Example 05 did not produce the documented results.' . PHP_EOL);
    exit(1);
}
$pdo->beginTransaction();
$refused = false;
try {
    $service->updateLanguageName($spanish, 'Other');
} catch (Throwable $failure) {
    $refused = $failure instanceof InvalidTransactionConfigurationException;
}
$stillOpen = $pdo->inTransaction();
$pdo->rollBack();
echo 'raw transaction: refused=' . var_export($refused, true) . ' open=' . var_export($stillOpen, true) . PHP_EOL;

// Without any transaction (autocommit) each matched update is stored by its own settlement.

if (!$goneAfterRollback || !$keptAfterCommit || !$refused || !$stillOpen || $pdo->inTransaction()) {
    fwrite(STDERR, 'Example 05 did not produce the documented results.' . PHP_EOL);
    exit(1);
}
