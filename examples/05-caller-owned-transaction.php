<?php

declare(strict_types=1);

// Example 05 — who owns the transaction: a retained root for a business unit of several writes, then an ordinary raw
// caller-owned transaction on the same connection.
//
// The package's matched updates (name, code, active, fallback) join a root opened by
// the Host through `LanguageCoreMatchedMutations`; they do not join a raw `beginTransaction()` (they refuse it before
// any write). The service takes the root's `hostWork` as its trusted-work boundary: its pre-reads and creation run as
// trusted work while its matched updates run outside it, so every management rule is kept. Retain the root and read
// its settlement on return and on throw: its host action, not a missing exception, says whether the connection is
// usable; on any unexpected outcome this example stops at once.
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
use Maatify\LanguageCore\Exception\LanguageCoreExceptionInterface;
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
    stop('the rejected unit did not throw');
}
// Read the root's own receipt for the actual caught object; no further SQL unless it is the expected throwable, a
// confirmed rollback with host action None, and the current gate is not retired.
$rollback = $rejected->failureOf($caught);
if (
    $caught !== $expected || $rollback === null || isRetired($gate)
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
if ($receipt === null || isRetired($gate) || $receipt->hostAction !== TransactionAttemptHostActionEnum::None || $receipt->transactionOutcome !== TransactionAttemptTransactionOutcomeEnum::Committed) {
    stop('the commit was not confirmed');
}
$stored = $directory->findActiveByCode('es');
if ($stored === null || $stored->name !== 'Español' || $settings->getByLanguageId($stored->id) === null) {
    stop('the committed unit is not stored');
}
echo 'committed: true' . PHP_EOL;

// Ordinary caller ownership, after the root is confirmed ended: a raw transaction you open yourself. Creation and the
// Ordering move (not a matched update, not a trusted-root operation) join it and stay pending until you end it.
if ($pdo->beginTransaction() !== true || !isOpen($pdo)) {
    stop('the raw transaction did not begin');
}
$ordinary = LanguageManagementService::fromPdo($pdo);
$german = $ordinary->createLanguage(new CreateLanguageCommand('German', 'de', TextDirectionEnum::Ltr, null));
$ordinary->updateLanguageSortOrder($german, 1);
$pending = $search->getById($german);
$pendingSettings = $settings->getByLanguageId($german);
if ($pending === null || $pendingSettings === null || $pendingSettings->sortOrder !== 1 || $search->getById($stored->id)?->sortOrder !== 2) {
    stop('the pending work was not visible inside the owned transaction');
}
echo 'pending in own transaction: ' . $pending->code . ' sort ' . $pendingSettings->sortOrder . PHP_EOL;

// Boundary: a matched update does not join a raw transaction; it is refused before any write with the shared
// configuration refusal (common Maatify root, not the local marker). The raw scope is known to be open because the
// Host began it and checks `inTransaction()`, never because of the exception.
$other = thrownBy(static fn() => $languages->updateName($stored->id, 'Other'));
if (
    !$other instanceof MaatifyException || $other instanceof LanguageCoreExceptionInterface
    || !$other instanceof InvalidTransactionConfigurationException || !isOpen($pdo) || isRetired($gate)
) {
    // The known refusal and the raw transaction's ownership are not established: no rollback is issued, nothing else runs.
    stop('the raw transaction was not refused and left to its owner');
}
// Only the documented expected path ends the scope you opened: roll it back and confirm both the return and the state.
if ($pdo->rollBack() !== true || isOpen($pdo)) {
    stop('the raw rollback was not confirmed');
}
// A reader built after the rollback: nothing read inside the owned scope is carried over.
$after = new PdoLanguageSearchReader($pdo);
$kept = $after->getById($stored->id);
if (
    $after->getById($german) !== null || $after->getByCode('de') !== null || $settings->getByLanguageId($german) !== null
    || $kept === null || $kept->name !== 'Español' || $kept->sortOrder !== 1
) {
    stop('the rolled back scope left pending work behind or changed the committed row');
}
echo 'raw transaction: refused=true rolled back=true pending gone=true committed intact=true' . PHP_EOL;
