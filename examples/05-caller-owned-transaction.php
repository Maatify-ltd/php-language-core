<?php

declare(strict_types=1);

// Example 05 — one business unit of several writes: the Host retains the shared matched-mutation owner's root.
//
// The package's matched updates (name, code, active, fallback, direction, icon, sort position) join a root opened by
// the Host through `LanguageCoreMatchedMutations`; they do not join a raw `beginTransaction()` (they refuse it before
// any write). Raw work of your own (here the service's creation and a dependent read) runs as trusted work at a
// `hostWork` boundary; the matched updates are called outside `hostWork`. Retain the root and read its settlement
// on return and on throw: its host action, not a missing exception, says whether the connection is usable.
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
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Repository\PdoMatchedMutationOwner;

/**
 * Trusted, non-participating Host work at a hostWork boundary of one resource scope of the owner.
 *
 * @param callable(): int $work
 */
function trusted(PdoMatchedMutationOwner $owner, callable $work): int
{
    return $owner->scope(static fn(PdoMatchedMutationOwner $scope): int => $scope->hostWork($work));
}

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

$languages = new PdoLanguageRepository($pdo);
$service = new LanguageManagementService($languages, new PdoLanguageSettingsRepository($pdo));
$directory = new PdoLanguageDirectoryReader($pdo);
$owner = LanguageCoreMatchedMutations::for($pdo)->owner();

// Input -> Public Call -> Result: the unit is rejected, so the root rolls everything back and the exact failure escapes.
$expected = new RuntimeException('the business rule rejects the unit');
$rejected = $owner->newTransaction();
$caught = null;
try {
    $rejected->run(static function () use ($service, $languages, $owner, $expected): void {
        $spanish = trusted($owner, static fn(): int => $service->createLanguage(new CreateLanguageCommand('Spanish', 'es', TextDirectionEnum::Ltr, null)));
        $languages->updateName($spanish, 'Español');

        throw $expected;
    });
} catch (Throwable $thrown) {
    $caught = $thrown;
}
$rollback = $rejected->failureOf($expected);
$rolledBack = $caught === $expected
    && $rollback?->hostAction === TransactionAttemptHostActionEnum::None
    && $rollback->transactionOutcome === TransactionAttemptTransactionOutcomeEnum::RolledBack
    && $directory->findActiveByCode('es') === null;
echo 'rolled back: ' . var_export($rolledBack, true) . PHP_EOL;

$unit = $owner->newTransaction();
$unit->run(static function () use ($service, $languages, $owner): void {
    $spanish = trusted($owner, static fn(): int => $service->createLanguage(new CreateLanguageCommand('Spanish', 'es', TextDirectionEnum::Ltr, null)));
    $languages->updateName($spanish, 'Español');
});
$receipt = $unit->settlement();
$committed = $receipt?->hostAction === TransactionAttemptHostActionEnum::None
    && $receipt->transactionOutcome === TransactionAttemptTransactionOutcomeEnum::Committed
    && $directory->findActiveByCode('es')?->name === 'Español';
echo 'committed: ' . var_export($committed, true) . PHP_EOL;

// Boundary: a raw transaction is not joined by a matched update. It is refused before any write and stays yours.
$spanish = $directory->findActiveByCode('es')?->id;
$pdo->beginTransaction();
$refused = false;
try {
    $languages->updateName($spanish ?? 0, 'Other');
} catch (InvalidTransactionConfigurationException) {
    $refused = true;
}
$stillOpen = $pdo->inTransaction();
$pdo->rollBack();
echo 'raw transaction: refused=' . var_export($refused, true) . ' open=' . var_export($stillOpen, true) . PHP_EOL;

// Without any transaction (autocommit) each matched update is stored by its own settlement.

if (!$rolledBack || !$committed || !$refused || !$stillOpen || $pdo->inTransaction()) {
    fwrite(STDERR, 'Example 05 did not produce the documented results.' . PHP_EOL);
    exit(1);
}
