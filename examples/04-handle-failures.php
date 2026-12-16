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

/** The package failure an action raises; any other outcome stops the example. */
function failureOf(callable $action): LanguageCoreExceptionInterface
{
    try {
        $action();
    } catch (LanguageCoreExceptionInterface $failure) {
        return $failure;
    }

    fwrite(STDERR, 'Example 04: an action that must fail did not.' . PHP_EOL);
    exit(1);
}

// Input -> Public Call -> Result: each failure is a typed exception on the maatify/exceptions hierarchy.
$taken = failureOf(static fn() => $service->createLanguage(new CreateLanguageCommand('Again', 'en', TextDirectionEnum::Ltr, null)));
$unknown = failureOf(static fn() => $service->setLanguageActive(999999, true));
$selfFallback = failureOf(static fn() => $service->setFallbackLanguage($english, $english));
$invalid = failureOf(static fn() => new CreateLanguageCommand('Blank code', ' en', TextDirectionEnum::Ltr, null));

foreach ([$taken, $unknown, $selfFallback, $invalid] as $failure) {
    echo $failure::class . ': ' . $failure->getMessage() . PHP_EOL;
}
echo 'error code of the first: ' . ($taken instanceof LanguageAlreadyExistsException ? $taken->getErrorCode()->getValue() : '-') . PHP_EOL; // LANGUAGE_ALREADY_EXISTS

// Common-root catch: MaatifyException is the shared root of the local package exceptions (LanguageCoreExceptionInterface)
// and of shared maatify/php-persistence exceptions (example 05 catches a shared configuration refusal with it). Native
// PDO and Host throwables are not necessarily caught by it. Here a real Basic `updateCode` on a second language to the
// occupied code is caught through the root, and its connection is then judged from the persistence receipt.
$french = $service->createLanguage(new CreateLanguageCommand('French', 'fr', TextDirectionEnum::Ltr, null));
$languages = new PdoLanguageRepository($pdo);
$gate = LanguageCoreMatchedMutations::for($pdo);
$before = $gate->lastAttemptSettlement(); // for ONE serialized call: read before it, on the exact connection
$caughtViaRoot = null;
try {
    $languages->updateCode($french, 'en');
} catch (MaatifyException $caughtViaRoot) {
    // The failure is the call's own; whether the connection may be reused is decided below, before any further SQL.
}
echo 'caught via common root: ' . ($caughtViaRoot instanceof LanguageCoreExceptionInterface ? 'local-marker' : 'shared') . PHP_EOL; // local-marker

// Basic handback: retirement first, then a receipt that is new, present and IdleConfirmed. Anything else stops here:
// no further SQL, no speculative rollback, probe or retry; reconcile or dispose of the connection through its owner.
$after = $gate->lastAttemptSettlement();
if ($gate->isRetired() || $after === null || $after === $before || $after->disposition !== MatchedMutationDispositionEnum::IdleConfirmed) {
    fwrite(STDERR, 'Example 04 did not produce the documented results: the connection is not confirmed idle after the failed update; stop and reconcile through its owner.' . PHP_EOL);
    exit(1);
}
// Only after the confirmed idle handback is the connection read again: the target kept its original code.
$unchanged = (new PdoLanguageSearchReader($pdo))->getById($french);
echo 'code unchanged after the refused update: ' . var_export($unchanged?->code === 'fr', true) . PHP_EOL; // true

// Boundary: the sort-order operations also run on a connection that does not throw. This call succeeds (a no-op here)
// and leaves the error mode and the position alone; it is a successful operation, not a witness of any execution failure.
$silent = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false]);
$silentService = LanguageManagementService::fromPdo($silent);
$silentService->updateLanguageSortOrder($english, 1);
$preservedEnglish = (new PdoLanguageSearchReader($silent))->getById($english);
echo 'silent mode preserved: ' . var_export($silent->getAttribute(PDO::ATTR_ERRMODE) === PDO::ERRMODE_SILENT, true) . PHP_EOL;
echo 'position after no-op: ' . ($preservedEnglish->sortOrder ?? 'missing') . PHP_EOL; // 1

if (
    !$taken instanceof LanguageAlreadyExistsException || $taken->getErrorCode() !== LanguageCoreErrorCodeEnum::LanguageAlreadyExists
    || !$unknown instanceof LanguageNotFoundException
    || !$selfFallback instanceof LanguageInvalidFallbackException
    || !$invalid instanceof LanguageCoreInvalidArgumentException
    || !$caughtViaRoot instanceof LanguageAlreadyExistsException || $caughtViaRoot->getErrorCode() !== LanguageCoreErrorCodeEnum::LanguageAlreadyExists
    || $unchanged === null || $unchanged->id !== $french || $unchanged->code !== 'fr'
    || $silent->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_SILENT
    || $preservedEnglish === null || $preservedEnglish->id !== $english || $preservedEnglish->sortOrder !== 1
) {
    fwrite(STDERR, 'Example 04 did not produce the documented results.' . PHP_EOL);
    exit(1);
}
