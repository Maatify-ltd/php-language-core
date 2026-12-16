<?php

declare(strict_types=1);

// Example 04 — the documented failures: what is raised, how to catch every Maatify failure with one root type, and how a
// Basic caller decides whether its connection may be reused after a failed matched update.
//
// A `LanguageCoreExceptionInterface` marker means a LanguageCore exception, not every failure: native PDO and Host
// throwables keep their own identity, and actual shared maatify/php-persistence exceptions escape directly, so a
// connection's error mode alone does not tell which type to expect. The canonical table is the Package Reference,
// Failure Handling.
//
// Prerequisites: run this only against a fresh, disposable development database that has `schema/schema.language_core.sql`
// installed, with no concurrent users or writers during the run. The schema is destructive and fresh-only: install it
// separately, never on existing data. The example leaves its own sample rows behind, so use a fresh database for each run.
// The empty-registry check below is an initial preflight only, not a concurrency guarantee: it refuses to run, writing
// nothing, when either package table already holds rows. The DSN and credentials are illustrative values for that
// disposable example environment, never for a real database.
//
//   LANGUAGE_CORE_EXAMPLE_DSN='mysql:host=127.0.0.1;dbname=language_core_example_disposable;charset=utf8mb4' \
//   LANGUAGE_CORE_EXAMPLE_USER=example_user LANGUAGE_CORE_EXAMPLE_PASSWORD=example_disposable_password php examples/04-handle-failures.php

require __DIR__ . '/../vendor/autoload.php';

use Maatify\LanguageCore\Enum\LanguageCoreErrorCodeEnum;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageAlreadyExistsException;
use Maatify\LanguageCore\Exception\LanguageCoreExceptionInterface;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;
use Maatify\LanguageCore\Exception\LanguageInvalidFallbackException;
use Maatify\LanguageCore\Exception\LanguageNotFoundException;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\Pdo\LanguageCoreMatchedMutations;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSearchReader;
use Maatify\Exceptions\Exception\MaatifyException;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum;

$dsn = (string) getenv('LANGUAGE_CORE_EXAMPLE_DSN');
$user = (string) getenv('LANGUAGE_CORE_EXAMPLE_USER');
$password = (string) getenv('LANGUAGE_CORE_EXAMPLE_PASSWORD');
$pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false]);

$rows = $pdo->query('SELECT (SELECT COUNT(*) FROM `maa_language_core_languages`) + (SELECT COUNT(*) FROM `maa_language_core_language_settings`)');
$existing = $rows === false ? false : $rows->fetchColumn();
// Only an affirmative zero (native `0` or `'0'`) with the cursor confirmed closed is an empty registry.
if ($rows === false || $rows->closeCursor() !== true || !($existing === 0 || $existing === '0')) {
    fwrite(STDERR, 'Example 04 requires an empty language registry; use a fresh development database.' . PHP_EOL);
    exit(1);
}
unset($rows);

$service = LanguageManagementService::fromPdo($pdo);
$english = $service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr, null));
$french = $service->createLanguage(new CreateLanguageCommand('French', 'fr', TextDirectionEnum::Ltr, null));

/**
 * A fresh read of the owner's retirement: `true` means nothing more is sent on the connection; `false` is never clearance.
 *
 * @phpstan-impure
 */
function isRetired(LanguageCoreMatchedMutations $gate): bool
{
    return $gate->isRetired();
}

/** Fail closed: nothing else runs (the process ends, which disposes of its sessions). */
function stop(string $reason): never
{
    fwrite(STDERR, 'Example 04 did not produce the documented results: ' . $reason . PHP_EOL);
    exit(1);
}

/**
 * The package failure an action raises, validated as the expected concrete type as soon as it is caught: a marker alone
 * is not enough, and an unexpected outcome stops the example before anything else runs.
 *
 * @template T of LanguageCoreExceptionInterface
 * @param class-string<T> $expected
 * @return T
 */
function failureOf(callable $action, string $expected): LanguageCoreExceptionInterface
{
    try {
        $action();
    } catch (LanguageCoreExceptionInterface $failure) {
        if (!$failure instanceof $expected) {
            stop('an action raised ' . $failure::class . ' instead of ' . $expected);
        }

        return $failure;
    }

    stop('an action that must fail did not');
}

// Input -> Public Call -> Result: each failure is a typed exception on the maatify/exceptions hierarchy. These three
// end before any owned transaction: an existence pre-read, a self-link check and a self-validating command.
$unknown = failureOf(static fn() => $service->setLanguageActive(999999, true), LanguageNotFoundException::class);
$selfFallback = failureOf(static fn() => $service->setFallbackLanguage($english, $english), LanguageInvalidFallbackException::class);
$invalid = failureOf(static fn() => new CreateLanguageCommand('Blank code', ' en', TextDirectionEnum::Ltr, null), LanguageCoreInvalidArgumentException::class);

// Common-root catch: MaatifyException is the shared root of the local package exceptions (LanguageCoreExceptionInterface)
// and of shared maatify/php-persistence exceptions (example 05 catches a shared configuration refusal with it). Native
// PDO and Host throwables are not necessarily caught by it. Here a real Basic matched update fails on the occupied code
// and the same connection is then judged from the persistence receipt, never from the exception type.
$languages = new PdoLanguageRepository($pdo);
$gate = LanguageCoreMatchedMutations::for($pdo);
// First a real successful Basic matched call (a harmless no-op): it must leave a fresh, non-null, confirmed-idle receipt.
if ($languages->updateName($french, 'French') !== true) {
    stop('the successful Basic matched update did not report its target');
}
$earlier = $gate->lastAttemptSettlement();
if (isRetired($gate) || $earlier === null || $earlier->disposition !== MatchedMutationDispositionEnum::IdleConfirmed) {
    stop('the successful Basic update left no confirmed idle receipt');
}
// For ONE serialized failing call on the exact connection, that confirmed receipt is what was read before it.
$before = $earlier;
$caughtViaRoot = null;
try {
    $languages->updateCode($french, 'en');
} catch (MaatifyException $caughtViaRoot) {
    // Only a Maatify failure is caught here; a native PDO or Host throwable is not necessarily one and would end the run.
}
// Require the actual verified duplicate and its code before any output or further SQL.
if (!$caughtViaRoot instanceof LanguageAlreadyExistsException || $caughtViaRoot->getErrorCode() !== LanguageCoreErrorCodeEnum::LanguageAlreadyExists) {
    stop('the update to the occupied code did not raise the verified duplicate');
}
echo 'caught via common root: local-marker ' . $caughtViaRoot->getErrorCode()->getValue() . PHP_EOL; // local-marker LANGUAGE_ALREADY_EXISTS

// Basic handback: retirement first, then a current receipt that is new, non-null and IdleConfirmed. Anything else stops
// here: no further SQL, no speculative rollback, probe or retry; reconcile or dispose of the connection through its owner.
$after = $gate->lastAttemptSettlement();
if (isRetired($gate) || $after === null || $after === $before || $after->disposition !== MatchedMutationDispositionEnum::IdleConfirmed) {
    stop('the connection is not confirmed idle after the failed update; stop and reconcile through its owner');
}
// IdleConfirmed is handback evidence only. For this verified duplicate the example's own re-read shows that the target
// kept its original code; that is not a general promise about every failed matched write.
$unchanged = (new PdoLanguageSearchReader($pdo))->getById($french);
if ($unchanged === null || $unchanged->id !== $french || $unchanged->code !== 'fr') {
    stop('the target did not keep its original code');
}
echo 'code unchanged after the refused update: true' . PHP_EOL;

// Boundary: the sort-order operations also run on a connection that does not throw. This call succeeds as a no-op (the
// language is already first) and leaves the error mode and the position alone; it is a successful operation, not a
// witness of any execution failure.
$silent = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false]);
$silentService = LanguageManagementService::fromPdo($silent);
$silentService->updateLanguageSortOrder($english, 1);
$preservedEnglish = (new PdoLanguageSearchReader($silent))->getById($english);
echo 'silent mode preserved: ' . var_export($silent->getAttribute(PDO::ATTR_ERRMODE) === PDO::ERRMODE_SILENT, true) . PHP_EOL;
echo 'position after no-op: ' . ($preservedEnglish->sortOrder ?? 'missing') . PHP_EOL; // 1
if (
    $silent->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_SILENT
    || $preservedEnglish === null || $preservedEnglish->id !== $english || $preservedEnglish->sortOrder !== 1
) {
    stop('the successful no-op changed the mode or the position');
}

// The duplicate creation runs last, on its own disposable session that is never used again: a creation that fails owns
// a transaction whose best-effort rollback is not proof that its connection may be reused.
$disposable = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false]);
$taken = failureOf(
    static fn() => LanguageManagementService::fromPdo($disposable)->createLanguage(new CreateLanguageCommand('Again', 'en', TextDirectionEnum::Ltr, null)),
    LanguageAlreadyExistsException::class,
);
$disposable = null; // disposed of: no SQL or recovery on it after the failure

foreach ([$taken, $unknown, $selfFallback, $invalid] as $failure) {
    echo $failure::class . ': ' . $failure->getMessage() . PHP_EOL;
}
echo 'error code of the first: ' . $taken->getErrorCode()->getValue() . PHP_EOL; // LANGUAGE_ALREADY_EXISTS

if ($taken->getErrorCode() !== LanguageCoreErrorCodeEnum::LanguageAlreadyExists) {
    stop('the duplicate creation did not carry the documented error code');
}
