<?php

declare(strict_types=1);

// Example 05 — who owns the transaction: a retained root for a business unit of several writes, then an ordinary raw
// caller-owned transaction on the same connection.
//
// The package's matched updates (name, code, active, fallback) join a root opened by
// the Host through `LanguageCoreMatchedMutations`; they do not join a raw `beginTransaction()` (they refuse it before
// any write). The service takes the root's `hostWork` as its trusted-work boundary: its pre-reads and creation run as
// trusted work while its matched updates run outside it, so every management rule is kept. Retain the root and read
// its receipt: `failureOf($caught)` for the actual throwable, `settlement()` after a natural return. Only an owned root
// with the expected outcome, host action None and a current, non-retired gate clears the connection; a returned
// callback or an exception class alone clears nothing, and any unexpected outcome stops the example with no further SQL.
//
// Prerequisites: run this only against a fresh, disposable development database that has `schema/schema.language_core.sql`
// installed, with no concurrent users or writers during the run. The schema is destructive and fresh-only: install it
// separately, never on existing data. The example leaves its own sample rows behind, so use a fresh database for each run.
// The empty-registry check below is an initial preflight only, not a concurrency guarantee: it refuses to run, writing
// nothing, when either package table already holds rows. The DSN and credentials are illustrative values for that
// disposable example environment, never for a real database.
//
//   LANGUAGE_CORE_EXAMPLE_DSN='mysql:host=127.0.0.1;dbname=language_core_example_disposable;charset=utf8mb4' \
//   LANGUAGE_CORE_EXAMPLE_USER=example_user LANGUAGE_CORE_EXAMPLE_PASSWORD=example_disposable_password php examples/05-caller-owned-transaction.php

require __DIR__ . '/../vendor/autoload.php';

use Maatify\LanguageCore\Consumer\Repository\Pdo\PdoLanguageDirectoryReader;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\Pdo\LanguageCoreMatchedMutations;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSearchReader;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\Exceptions\Exception\MaatifyException;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptOwnershipEnum;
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

/** The registry count counts as empty only when it is affirmatively zero: the native integer 0 or the string `'0'` (never `false`, `null`, or any other text). */
function isEmptyRegistry(mixed $count): bool
{
    return $count === 0 || $count === '0';
}

/**
 * A fresh read of the connection's own transaction state: it changes with `beginTransaction()`, `commit()` and `rollBack()`.
 *
 * @phpstan-impure
 */
function isOpen(PDO $pdo): bool
{
    return $pdo->inTransaction();
}

/**
 * A fresh read of the owner's retirement: `true` means nothing more is sent on the connection; `false` is never clearance.
 *
 * @phpstan-impure
 */
function isRetired(LanguageCoreMatchedMutations $gate): bool
{
    return $gate->isRetired();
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
$settings = new PdoLanguageSettingsRepository($pdo);
$gate = LanguageCoreMatchedMutations::for($pdo);
$owner = $gate->owner();
// Professional composition: the service keeps every management rule and pre-read; its raw work runs through the
// root's hostWork boundary, and its matched updates run outside it.
$service = new LanguageManagementService($languages, $settings, static fn(callable $work): mixed => $owner->hostWork($work));
$directory = new PdoLanguageDirectoryReader($pdo);
$search = new PdoLanguageSearchReader($pdo);

// Input -> Public Call -> Result: the unit is rejected, so the root rolls everything back and the exact failure escapes.
$expected = new RuntimeException('the business rule rejects the unit');
$attemptedId = null;
$rejected = $owner->newTransaction();
$caught = thrownBy(static function () use ($rejected, $service, $expected, &$attemptedId): void {
    $rejected->run(static function () use ($service, $expected, &$attemptedId): void {
        $attemptedId = $service->createLanguage(new CreateLanguageCommand('Spanish', 'es', TextDirectionEnum::Ltr, null));
        $service->updateLanguageName($attemptedId, 'Español');

        throw $expected;
    });
});
if ($caught === null) {
    // It returned instead of throwing: read the root's actual settlement for that outcome and stop, with no further SQL.
    $returned = $rejected->settlement();
    stop('the rejected unit returned; root receipt ' . ($returned === null ? 'none' : $returned->ownership->name . '/' . $returned->hostAction->name . '/' . $returned->transactionOutcome->name));
}
// Read the root's own receipt for the actual caught object; no further SQL unless it is the expected throwable, an
// owned root with a confirmed rollback and host action None, and the current gate is not retired.
$rollback = $rejected->failureOf($caught);
if (
    $caught !== $expected || $rollback === null || isRetired($gate)
    || $rollback->ownership !== TransactionAttemptOwnershipEnum::Owned
    || $rollback->hostAction !== TransactionAttemptHostActionEnum::None
    || $rollback->transactionOutcome !== TransactionAttemptTransactionOutcomeEnum::RolledBack
    || !is_int($attemptedId)
) {
    stop('the rollback was not confirmed');
}
if ($search->getById($attemptedId) !== null || $search->getByCode('es') !== null || $settings->getByLanguageId($attemptedId) !== null) {
    stop('the rejected unit left a language or its settings behind');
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
// A returned callback proves nothing by itself: the root's receipt and the current gate decide before the read.
$receipt = $unit->settlement();
if ($receipt === null || isRetired($gate) || $receipt->ownership !== TransactionAttemptOwnershipEnum::Owned || $receipt->hostAction !== TransactionAttemptHostActionEnum::None || $receipt->transactionOutcome !== TransactionAttemptTransactionOutcomeEnum::Committed) {
    stop('the commit was not confirmed');
}
$stored = $directory->findActiveByCode('es');
if ($stored === null || $stored->name !== 'Español' || $settings->getByLanguageId($stored->id) === null) {
    stop('the committed unit is not stored');
}
echo 'committed: true' . PHP_EOL;

// Ordinary caller ownership, after the root is confirmed ended: a raw transaction you open yourself. Creation and the
// Ordering move (not a matched update, not a trusted-root operation) join it and stay pending until you end it. Unlike a
// failed Basic matched update, whose handback is unproven until its receipt says otherwise, this scope is known to be
// yours because you began it and read `inTransaction()`; nothing is inferred from an exception.
if ($pdo->beginTransaction() !== true || !isOpen($pdo)) {
    stop('the raw transaction did not begin');
}
$ordinary = LanguageManagementService::fromPdo($pdo);
$german = $ordinary->createLanguage(new CreateLanguageCommand('German', 'de', TextDirectionEnum::Ltr, null));
$ordinary->updateLanguageSortOrder($german, 1);
if (isRetired($gate) || !isOpen($pdo)) {
    stop('the owned transaction is retired or no longer open; nothing more is read or sent');
}
$pending = $search->getById($german);
$pendingSettings = $settings->getByLanguageId($german);
$shifted = $search->getById($stored->id);
if (
    $pending === null || $pending->id !== $german || $pending->code !== 'de'
    || $pendingSettings === null || $pendingSettings->languageId !== $german || $pendingSettings->sortOrder !== 1
    || $shifted === null || $shifted->code !== 'es' || $shifted->sortOrder !== 2
    || !isOpen($pdo) || isRetired($gate)
) {
    stop('the pending work was not confirmed inside the still open owned transaction');
}
echo 'pending in own transaction: ' . $pending->code . ' sort ' . $pendingSettings->sortOrder . ', es shifted to ' . $shifted->sortOrder . PHP_EOL;

// Boundary: a matched update does not join a raw transaction; it is refused before any write with the shared
// configuration refusal, a Maatify exception that is not the local marker. It is caught as the common root and must be
// that concrete type; a return or any other throwable stops the example. The raw scope stays yours, known open from the
// Host's own state, never because of the exception.
$other = null;
try {
    $languages->updateName($stored->id, 'Other');
} catch (MaatifyException $other) {
    // Native PDO and Host throwables are not necessarily Maatify exceptions and would end the run here.
}
if (!$other instanceof InvalidTransactionConfigurationException) {
    stop('the matched update was not refused by the shared configuration exception');
}
// Retirement first, then the known open scope; only then the documented expected end of the scope you opened.
if (isRetired($gate) || !isOpen($pdo)) {
    stop('the raw transaction is retired or no longer open; nothing more is sent');
}
// Native PDO::rollBack() follows the session's completion_type and could chain or release, so end the known scope
// explicitly without either, as the persistence library's own qualified end does. Keep the actual result: `0` is the
// acknowledged success and only a strict `false` or a throw is a refusal, which stops at once with no probe or retry.
try {
    $ended = $pdo->exec('ROLLBACK AND NO CHAIN NO RELEASE');
} catch (Throwable) {
    stop('the raw rollback raised; no further SQL, probe or retry is attempted');
}
if ($ended === false) {
    stop('the raw rollback was refused; no further SQL, probe or retry is attempted');
}
// On an acknowledged end: retirement first, then idle, before any data read.
if (isRetired($gate) || isOpen($pdo)) {
    stop('the raw rollback was not confirmed idle; no further recovery is attempted');
}
// A reader built after the end: nothing read inside the owned scope is carried over.
$after = new PdoLanguageSearchReader($pdo);
$kept = $after->getById($stored->id);
if (
    $after->getById($german) !== null || $after->getByCode('de') !== null || $settings->getByLanguageId($german) !== null
    || $kept === null || $kept->name !== 'Español' || $kept->sortOrder !== 1
) {
    stop('the rolled back scope left pending work behind or changed the committed row');
}
echo 'raw transaction: refused=true rolled back=true pending gone=true committed intact=true' . PHP_EOL;
