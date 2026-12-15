<?php

declare(strict_types=1);

// Example 04 — the documented failures: what is raised, and how to catch every package failure with one type.
//
// Prerequisite: `schema/schema.language_core.sql` is installed in the database named by LANGUAGE_CORE_EXAMPLE_DSN.
// This example requires an empty language registry: it creates its own sample languages and refuses to run,
// writing nothing, when either package table already holds rows, so an existing registry is never altered.
//
//   LANGUAGE_CORE_EXAMPLE_DSN='mysql:host=127.0.0.1;dbname=app;charset=utf8mb4' LANGUAGE_CORE_EXAMPLE_USER=app \
//   LANGUAGE_CORE_EXAMPLE_PASSWORD=secret php examples/04-handle-failures.php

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
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSearchReader;
use Maatify\Exceptions\Exception\MaatifyException;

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

// Common-root catch: MaatifyException is the shared root of both local package exceptions (LanguageCoreExceptionInterface)
// and shared maatify/php-persistence exceptions (OrderingExecutionException, PaginationExecutionException,
// MatchedMutationExecutionException, TransactionExecutionException). The same catch block works for both failure kinds;
// re-throwing $taken here makes the pattern executable with the exception already in hand.
$caughtViaRoot = null;
try {
    throw $taken;
} catch (MaatifyException $f) {
    $caughtViaRoot = $f;
}
echo 'caught via common root: ' . ($caughtViaRoot instanceof LanguageCoreExceptionInterface ? 'local-marker' : 'shared') . PHP_EOL; // local-marker

// Boundary: the sort-order operations also run on a connection that does not throw. This call is a move that succeeds
// (a no-op here) and leaves the error mode alone. A statement failure in sort-order operations propagates the
// shared maatify/php-persistence execution exception directly (no package wrapper; not LanguageCoreExceptionInterface)
// and is caught via MaatifyException, not LanguageCoreExceptionInterface.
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
    || $silent->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_SILENT
    || $preservedEnglish === null || $preservedEnglish->id !== $english || $preservedEnglish->sortOrder !== 1
) {
    fwrite(STDERR, 'Example 04 did not produce the documented results.' . PHP_EOL);
    exit(1);
}
