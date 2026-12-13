<?php

declare(strict_types=1);

// Example 05 — one business unit of several writes: the Host retains the shared matched-mutation owner's root.
//
// The package's matched updates (name, code, active, fallback, direction, icon, sort position) join a root opened by
// the Host through `LanguageCoreMatchedMutations`; they do not join a raw `beginTransaction()` (they refuse it before
// any write). The service takes the root's `hostWork` as its trusted-work boundary: its pre-reads and creation run as
// trusted work while its matched updates run outside it, so every management rule is kept. Retain the root and read
// its settlement on return and on throw: its host action, not a missing exception, says whether the connection is
// usable; on any unexpected outcome this example stops at once.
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

/** The Throwable that `$work` raised, or `null` when it returned. */
function thrownBy(callable $work): ?Throwable
{
    try {
        $work();
    } catch (Throwable $thrown) {
        return $thrown;
    }

    return null;
}

/** The registry count counts as empty only when it is affirmatively zero in a native representation (never `false`, `null` or text). */
function isEmptyRegistry(mixed $count): bool
{
    return $count === 0 || $count === '0';
}

/** Fail closed: nothing else runs on the connection (the process ends, which disposes of its session). */
function stop(string $reason): never
{
    fwrite(STDERR, 'Example 05 did not produce the documented results: ' . $reason . PHP_EOL);
    exit(1);
}

// A qualified connection: exact native non-persistent PDO, multi-statements disabled at construction.
$pdo = new PDO(
    (string) getenv('LANGUAGE_CORE_EXAMPLE_DSN'),
    (string) getenv('LANGUAGE_CORE_EXAMPLE_USER'),
    (string) getenv('LANGUAGE_CORE_EXAMPLE_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false],
);

// The one raw read before the root: its cursor is closed affirmatively, so no open result outlives it.
$rows = $pdo->query('SELECT (SELECT COUNT(*) FROM `maa_language_core_languages`) + (SELECT COUNT(*) FROM `maa_language_core_language_settings`)');
$existing = $rows === false ? false : $rows->fetchColumn();
if ($rows === false || $rows->closeCursor() !== true) {
    stop('the registry check could not be completed and its cursor closed');
}
if (!isEmptyRegistry($existing)) {
    fwrite(STDERR, 'Example 05 requires an empty language registry; use a fresh development database.' . PHP_EOL);
    exit(1);
}
unset($rows);

$languages = new PdoLanguageRepository($pdo);
$owner = LanguageCoreMatchedMutations::for($pdo)->owner();
// Professional composition: the service keeps every management rule and pre-read; its raw work runs through the
// root's hostWork boundary, and its matched updates run outside it.
$service = new LanguageManagementService($languages, new PdoLanguageSettingsRepository($pdo), static fn(callable $work): mixed => $owner->hostWork($work));
$directory = new PdoLanguageDirectoryReader($pdo);

// Input -> Public Call -> Result: the unit is rejected, so the root rolls everything back and the exact failure escapes.
$expected = new RuntimeException('the business rule rejects the unit');
$rejected = $owner->newTransaction();
$caught = thrownBy(static fn() => $rejected->run(static function () use ($service, $expected): void {
    $spanish = $service->createLanguage(new CreateLanguageCommand('Spanish', 'es', TextDirectionEnum::Ltr, null));
    $service->updateLanguageName($spanish, 'Español');

    throw $expected;
}));
$rollback = $rejected->failureOf($expected);
if ($caught !== $expected || $rollback?->hostAction !== TransactionAttemptHostActionEnum::None || $rollback->transactionOutcome !== TransactionAttemptTransactionOutcomeEnum::RolledBack) {
    stop('the rollback was not confirmed');
}
$leftover = $directory->findActiveByCode('es');
if ($leftover !== null) {
    stop('the rejected unit left a language behind');
}
echo 'rolled back: true' . PHP_EOL;

$unit = $owner->newTransaction();
$unexpected = thrownBy(static fn() => $unit->run(static function () use ($service): void {
    $spanish = $service->createLanguage(new CreateLanguageCommand('Spanish', 'es', TextDirectionEnum::Ltr, null));
    $service->updateLanguageName($spanish, 'Español');
}));
if ($unexpected !== null) {
    // Read the retained root's receipt, then stop at once: the connection is not reused.
    $failed = $unit->failureOf($unexpected);
    stop('the unit raised ' . $unexpected::class . '; root receipt ' . ($failed === null ? 'none' : $failed->hostAction->name . '/' . $failed->transactionOutcome->name));
}
$receipt = $unit->settlement();
if ($receipt?->hostAction !== TransactionAttemptHostActionEnum::None || $receipt->transactionOutcome !== TransactionAttemptTransactionOutcomeEnum::Committed) {
    stop('the commit was not confirmed');
}
$stored = $directory->findActiveByCode('es');
if ($stored === null || $stored->name !== 'Español') {
    stop('the committed unit is not stored');
}
echo 'committed: true' . PHP_EOL;

// Boundary: a raw transaction is not joined by a matched update. It is refused before any write and stays yours.
$pdo->beginTransaction();
$other = thrownBy(static fn() => $languages->updateName($stored->id, 'Other'));
if (!$other instanceof InvalidTransactionConfigurationException || !$pdo->inTransaction()) {
    // The known refusal and the raw transaction's ownership are not established: no rollback is issued, nothing else runs.
    stop('the raw transaction was not refused and left to its owner');
}
$pdo->rollBack();
echo 'raw transaction: refused=true open=true' . PHP_EOL;

// Without any transaction (autocommit) each matched update is stored by its own settlement.
