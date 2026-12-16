<?php

declare(strict_types=1);

// Consumer Verification Harness workflow (Testing Standard 3.4). It runs in a clean consumer project: only the Composer
// autoloader of the INSTALLED package and the documented public API are used, never src/, autoload-dev or a test class.

use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionRunner;
use Composer\Autoload\ClassLoader;
use Maatify\LanguageCore\Tests\Consumer\Lib\ConsumerChecks;
use Maatify\LanguageCore\Tests\Consumer\Lib\RacingLanguageRepository;
use Maatify\LanguageCore\Tests\Consumer\Lib\WorkloadDisposal;
use Maatify\LanguageCore\DTO\LanguageDirectoryEntryDTO;
use Maatify\LanguageCore\DTO\LanguageDTO;
use Maatify\LanguageCore\Management\Criteria\LanguageSearchCriteria;
use Maatify\LanguageCore\Enum\LanguageSearchOrderEnum;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageAlreadyExistsException;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;
use Maatify\LanguageCore\Exception\LanguageInvalidFallbackException;
use Maatify\LanguageCore\Exception\LanguageNotFoundException;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Repository\Pdo\LanguageCoreMatchedMutations;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\PhpPersistence\Transaction\Repository\PdoBoundMatchedMutationTransaction;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\LanguageCore\Exception\LanguageUpdateFailedException;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Command\UpdateLanguageSettingsCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageContextQuery;
use Maatify\LanguageCore\Consumer\Repository\Pdo\PdoLanguageDirectoryReader;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSearchReader;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Exception\LanguageCoreExceptionInterface;
use Maatify\Exceptions\Exception\MaatifyException;
use Maatify\PhpPersistence\Ordering\Exception\OrderingExecutionException;

// Destructive-run guard. Deliberately self-contained (no autoload-dev, no test classes): the harness drops the package
// tables, so it must first prove the connection is the disposable instance of this run created by
// scripts/with-integration-db.sh: loopback host, fixed database and user, and the per-run marker database
// `maatify_it_<token>`.
/** Writes the reason to STDERR and exits with code 2 without returning. */
function refuse(string $reason): never
{
    fwrite(STDERR, 'Refusing to run the consumer harness: ' . $reason . '.' . PHP_EOL);
    exit(2);
}

$dsn = (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_DSN');
$user = (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_USER');
$token = (string) getenv('LANGUAGE_CORE_INTEGRATION_RUN_TOKEN');

if (preg_match('/[:;]host=([^;]+)/', $dsn, $host) !== 1 || !in_array($host[1], ['127.0.0.1', '::1', 'localhost'], true)) {
    refuse('the DSN host is not loopback');
}
if (preg_match('/[:;]dbname=([^;]+)/', $dsn, $name) !== 1 || $name[1] !== 'language_core_integration') {
    refuse('the DSN database is not language_core_integration');
}
if ($user !== 'language_core_it') {
    refuse('the user is not language_core_it');
}
if (preg_match('/^[0-9a-f]{16}$/', $token) !== 1) {
    refuse('LANGUAGE_CORE_INTEGRATION_RUN_TOKEN is missing or malformed');
}

// The fixture connection installs and removes the schema (a multi-statement file); the workload below runs on its own
// qualified connection (multi-statements disabled at construction), as the matched updates require.
$fixture = new PDO(
    $dsn,
    $user,
    (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
// Every workload connection is accounted for from the moment it is about to exist (see WorkloadDisposal::register): an
// identity that could not be read stays unknown and forbids the destructive cleanup.
$workloadSessions = [null];
$pdo = new PDO(
    $dsn,
    $user,
    (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false],
);

$marker = $fixture->query('SHOW DATABASES');
$databases = $marker === false ? [] : $marker->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('maatify_it_' . $token, $databases, true)) {
    refuse('the run marker database is absent, so this is not the disposable instance of this run');
}

// The harness runs from the consumer project root (see scripts/verify-consumer.sh).
require getcwd() . '/vendor/autoload.php';
require __DIR__ . '/Lib/ConsumerChecks.php';
require __DIR__ . '/Lib/WorkloadDisposal.php';
require __DIR__ . '/Lib/RacingLanguageRepository.php';

$workloadSessions[0] = count_of($pdo, 'SELECT CONNECTION_ID()');

/**
 * The one fail-closed exit: every workload session of the run (whose root or locks may be in an unknown state) is disposed
 * of first, and the package tables are removed through the independent fixture connection only after the end of ALL of
 * them is affirmatively confirmed by the server (the count of live sessions is the integer 0). An unavailable probe, an
 * invalid answer, an exhausted budget or an unknown session is not proof: the cleanup is then skipped and the disposable
 * instance is left to the orchestration. Nothing more runs on a workload connection, and the primary failure is already
 * on stderr; a failed cleanup never replaces it.
 */
function failClosed(string $message): never
{
    fwrite(STDERR, 'Consumer harness failed: ' . $message . PHP_EOL);

    $fixture = $GLOBALS['fixture'] ?? null;
    $sessions = $GLOBALS['workloadSessions'] ?? [];
    if ($fixture instanceof PDO && is_array($sessions)) {
        try {
            $ran = WorkloadDisposal::cleanUpAfterConfirmedEnd(
                array_values($sessions),
                static function (int $session) use ($fixture): void {
                    $fixture->exec('KILL ' . $session);
                },
                static function (int $session) use ($fixture): ?int {
                    $alive = $fixture->query('SELECT COUNT(*) FROM information_schema.processlist WHERE id = ' . $session);
                    $count = $alive === false ? false : $alive->fetchColumn();

                    if (is_int($count)) {
                        return $count;
                    }

                    return is_string($count) && preg_match('/^(0|[1-9][0-9]*)$/', $count) === 1 ? (int) $count : null;
                },
                100,
                static function (): void {
                    usleep(50_000);
                },
                static function () use ($fixture): void {
                    fwrite(STDERR, 'Consumer harness: the end of every workload session is confirmed; removing the fixture tables' . PHP_EOL);
                    $fixture->exec('SET SESSION lock_wait_timeout = 5');
                    dropTables($fixture);
                    fwrite(STDERR, 'Consumer harness: the fixture tables are removed' . PHP_EOL);
                },
            );
            if (!$ran) {
                fwrite(STDERR, 'Consumer harness: the end of the workload sessions is NOT confirmed; the fixture cleanup is skipped and the disposable instance is left to the orchestration' . PHP_EOL);
            }
        } catch (Throwable) {
            // The disposable database of the run is removed by the orchestration anyway.
        }
    } else {
        fwrite(STDERR, 'Consumer harness: no workload session is known; the fixture cleanup is skipped' . PHP_EOL);
    }

    exit(1);
}

/**
 * A failed harness assertion. It is THROWN, never exited from: inside a retained root the root's own handler then owns the
 * failure (it reads the receipt), and every exit still reaches the one confirmed-disposal path of failClosed.
 */
final class HarnessFailure extends RuntimeException {}

/** Throws `HarnessFailure` unconditionally; inside a retained root the root's own handler owns the failure. */
function fail(string $message): never
{
    throw new HarnessFailure($message);
}

set_exception_handler(static function (Throwable $unexpected): never {
    failClosed($unexpected instanceof HarnessFailure ? $unexpected->getMessage() : 'unexpected ' . $unexpected::class . ': ' . $unexpected->getMessage());
});

/**
 * Runs a retained root and reads the receipt only on an unexpected throw, then fails closed (the connection is never
 * reused); `$allowed` is the one expected throw and does not trigger a receipt read. The caller checks the natural
 * and expected-throw receipt separately; no implicit handback is assumed.
 */
function runRoot(PdoBoundMatchedMutationTransaction $root, callable $unit, ?Throwable $allowed = null): void
{
    try {
        $root->run($unit);
    } catch (Throwable $thrown) {
        if ($allowed !== null && $thrown === $allowed) {
            return;
        }

        $receipt = $root->failureOf($thrown);
        failClosed('the root raised ' . $thrown::class . ' (' . $thrown->getMessage() . '); receipt: ' . ($receipt === null ? 'none' : $receipt->hostAction->name . '/' . $receipt->transactionOutcome->name));
    }
}

/** Calls `fail` with `$message` when `$condition` is false; a no-op when it is true. */
function check(bool $condition, string $message): void
{
    if (!$condition) {
        fail($message);
    }
}

/**
 * The number a single-value query returns. Accepts any PHP `int` or a canonical non-negative decimal string cast to
 * `int`; confirms cursor close. No integer round-trip guarantee. A failed query, a missing/non-castable value or an
 * unconfirmed close all throw.
 */
function count_of(PDO $pdo, string $sql): int
{
    $statement = $pdo->query($sql);
    if ($statement === false) {
        throw new RuntimeException('the query failed: ' . $sql);
    }

    $value = $statement->fetchColumn();
    if ($statement->closeCursor() !== true) {
        throw new RuntimeException('the cursor of the query was not confirmed closed: ' . $sql);
    }

    if (is_int($value)) {
        return $value;
    }

    if (!is_string($value) || preg_match('/^(0|[1-9][0-9]*)$/', $value) !== 1) {
        throw new RuntimeException('the query did not return an integer: ' . $sql);
    }

    return (int) $value;
}

/**
 * The codes of languages, in the order given.
 *
 * @param list<LanguageDirectoryEntryDTO|LanguageDTO> $languages
 * @return list<string>
 */
function codes_of(array $languages): array
{
    return array_map(static fn(LanguageDirectoryEntryDTO|LanguageDTO $language): string => $language->code, $languages);
}

/** A language that must exist, as the Management search reader returns it by id. */
function entry(PdoLanguageSearchReader $search, int $id): LanguageDirectoryEntryDTO
{
    return $search->getById($id) ?? fail('the language ' . $id . ' is missing');
}

/**
 * Asserts that `$action` throws an instance of `$expected`; rethrows `HarnessFailure` from within the action
 * unchanged; calls `fail()` if nothing is thrown or the thrown type does not match.
 *
 * @param class-string<Throwable> $expected
 */
function throws(string $expected, callable $action, string $message): Throwable
{
    try {
        $action();
    } catch (HarnessFailure $failure) {
        throw $failure;
    } catch (Throwable $caught) {
        check($caught instanceof $expected, $message . ' (expected ' . $expected . ', got ' . $caught::class . ')');

        return $caught;
    }
    fail($message . ' (nothing was thrown)');
}

// ---- No hidden Host dependency -------------------------------------------------------------------------------------

// The installed set equals the declared closure (php-persistence in the Stable ^1.2 range).
$installed = ConsumerChecks::installedFromJson((string) file_get_contents(getcwd() . '/vendor/composer/installed.json'));
$problems = ConsumerChecks::closureProblems($installed);
check($problems === [], 'the installed closure is not the declared one: ' . implode(' | ', $problems));

// Production autoload only: no test or Host namespace is known to the autoloader, and none of their classes loads.
$loader = require getcwd() . '/vendor/autoload.php';
if (!$loader instanceof ClassLoader) {
    fail('the autoloader is not the Composer class loader');
}
$known = array_map('strval', array_keys($loader->getPrefixesPsr4()));
foreach (array_keys($loader->getClassMap()) as $class) {
    $known[] = (string) $class;
}
$forbidden = ConsumerChecks::forbiddenAutoloadEntries($known);
check($forbidden === [], 'the autoloader knows Host or test names: ' . implode(', ', $forbidden));
foreach ([
    'ExampleHost\\ExampleHostAdminClient',
    'Maatify\\ExampleKernel\\Bootstrap\\Container',
    'Maatify\\ExampleAdapter\\Bootstrap\\ExampleAdapterBindings',
    'Maatify\\LanguageCore\\Tests\\Integration\\Support\\MariaDbTestCase',
    'Maatify\\LanguageCore\\Tests\\Support\\DisposableDatabaseGuard',
    'Tests\\TestCase',
] as $class) {
    check(!class_exists($class), 'the class ' . $class . ' is reachable in the consumer');
}
check($loader->isClassMapAuthoritative(), 'the consumer autoloader is not an authoritative classmap');

// The run sees none of the Host environment.
$leaked = ConsumerChecks::leakedEnvironment(array_map('strval', array_keys(getenv())));
check($leaked === [], 'Host environment variables are visible: ' . implode(', ', $leaked));

// ---- Schema from the installed package -----------------------------------------------------------------------------

$schema = getcwd() . '/vendor/maatify/php-language-core/schema/schema.language_core.sql';
check(is_file($schema), 'schema/schema.language_core.sql is not shipped in the installed artifact');

const TABLES = ['maa_language_core_language_settings', 'maa_language_core_languages'];

/** Drops the two package tables in dependency order using `DROP TABLE IF EXISTS`; on the guarded disposable fixture only; the caller must establish cleanup authority. */
function dropTables(PDO $pdo): void
{
    foreach (TABLES as $table) {
        $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
    }
}

dropTables($fixture);
{
    $fixture->exec((string) file_get_contents($schema));
    foreach (TABLES as $table) {
        check(count_of($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '" . $table . "'") === 1, 'the installed schema did not create ' . $table);
    }

    $service = LanguageManagementService::fromPdo($pdo);
    $directory = new PdoLanguageDirectoryReader($pdo);
    $search = new PdoLanguageSearchReader($pdo);
    $context = new PdoLanguageContextQuery($pdo);

    // Create: identity, settings, next sort position; the code is the identity.
    $en = $service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr, 'flags/en.svg'));
    $ar = $service->createLanguage(new CreateLanguageCommand('Arabic', 'ar', TextDirectionEnum::Rtl, null));
    $fr = $service->createLanguage(new CreateLanguageCommand('French', 'fr', TextDirectionEnum::Ltr, null, isActive: false, fallbackLanguageId: $en));
    check($en > 0 && $ar > $en && $fr > $ar, 'ids are assigned in creation order');

    $entry = entry($search, $ar);
    check($entry->code === 'ar' && $entry->direction === 'rtl' && $entry->hasSettings() && $entry->isActive, 'getById returns the created language with its settings');
    check($entry->sortOrder === 2, 'a new language gets the next sort position');
    check(entry($search, $fr)->fallbackLanguageId === $en, 'the fallback given at creation is stored');
    check($search->getById(999999) === null, 'an unknown id reads as null');

    // Documented failures.
    throws(LanguageAlreadyExistsException::class, static fn() => $service->createLanguage(new CreateLanguageCommand('Again', 'en', TextDirectionEnum::Ltr, null)), 'a taken code');
    throws(LanguageNotFoundException::class, static fn() => $service->createLanguage(new CreateLanguageCommand('Ghost', 'xx', TextDirectionEnum::Ltr, null, fallbackLanguageId: 999999)), 'a missing fallback at creation');
    check($directory->findActiveByCode('xx') === null && count_of($pdo, 'SELECT COUNT(*) FROM maa_language_core_languages') === 3, 'a refused creation leaves no row behind');
    throws(LanguageInvalidFallbackException::class, static fn() => $service->setFallbackLanguage($en, $en), 'a language as its own fallback');
    throws(LanguageNotFoundException::class, static fn() => $service->setLanguageActive(999999, true), 'activating an unknown language');
    throws(LanguageCoreInvalidArgumentException::class, static fn() => $service->updateLanguageName($en, '   '), 'a blank name');
    throws(LanguageCoreInvalidArgumentException::class, static fn() => $service->updateLanguageCode($en, ' en'), 'a code with surrounding whitespace');
    throws(LanguageAlreadyExistsException::class, static fn() => $service->updateLanguageCode($en, 'ar'), 'a code owned by another language');

    // Fallback, activation, settings, name, code.
    $service->setFallbackLanguage($ar, $en);
    check(entry($search, $ar)->fallbackLanguageId === $en, 'setFallbackLanguage');
    $service->clearFallbackLanguage($ar);
    check(entry($search, $ar)->fallbackLanguageId === null, 'clearFallbackLanguage');

    $service->setLanguageActive($fr, true);
    check($directory->findActiveByCode('fr')?->id === $fr, 'an activated language is found by code');
    $service->setLanguageActive($fr, false);
    check($directory->findActiveByCode('fr') === null, 'a deactivated language is not found by code');

    $service->updateLanguageSettings(new UpdateLanguageSettingsCommand($ar, TextDirectionEnum::Ltr, 'flags/ar.svg'));
    check(entry($search, $ar)->direction === 'ltr' && entry($search, $ar)->icon === 'flags/ar.svg', 'updateLanguageSettings');
    $service->updateLanguageSettings(new UpdateLanguageSettingsCommand($ar, TextDirectionEnum::Rtl, null));
    check(entry($search, $ar)->direction === 'rtl' && entry($search, $ar)->icon === null, 'settings are replaced, an icon can be cleared');

    $service->updateLanguageName($fr, 'Français');
    check(entry($search, $fr)->name === 'Français', 'a name with non-ASCII characters round-trips');
    $service->updateLanguageCode($fr, 'fr-FR');
    check(entry($search, $fr)->code === 'fr-FR', 'updateLanguageCode');

    // Sort order through maatify/php-persistence: move the last language to the first position.
    $service->updateLanguageSortOrder($fr, 1);
    $ordered = array_map(static fn($language) => $language->code, $context->listAllWithContext()->items);
    check($ordered === ['fr-FR', 'en', 'ar'], 'updateLanguageSortOrder moves the language and shifts the others: ' . implode(',', $ordered));
    throws(LanguageNotFoundException::class, static fn() => $service->updateLanguageSortOrder(999999, 1), 'moving an unknown language');

    // Data on which the documented orders and defaults differ from plausible wrong ones: among the ACTIVE languages
    // the id order is [en, ar, de] but the sort order is [de, ar, en]; `en` has the smallest id and a fallback, `ar`
    // and `de` have none, and `de` sorts first, so the default (the active language without a fallback and the
    // smallest id) must be `ar`, not `en` (has a fallback) and not `de` (first by sort position).
    $de = $service->createLanguage(new CreateLanguageCommand('German', 'de', TextDirectionEnum::Ltr, null));
    $service->updateLanguageSortOrder($de, 1);
    $service->setFallbackLanguage($en, $ar);

    // Readers: directory.
    check(codes_of($directory->listActive()) === ['en', 'ar', 'de'], 'listActive is ordered by id, not by sort position: ' . implode(',', codes_of($directory->listActive())));
    check($directory->findDefaultActive()?->code === 'ar', 'findDefaultActive is the active language without a fallback and the smallest id (en has a fallback, de has the first sort position)');
    $select = [];
    foreach ($directory->listActiveForSelect()->items as $selectable) {
        $select[$selectable->code] = $selectable;
    }
    check(isset($select['en'], $select['ar']) && $select['en']->direction === 'ltr' && $select['en']->icon === 'flags/en.svg' && $select['ar']->direction === 'rtl' && $select['ar']->icon === null, 'listActiveForSelect items carry the settings direction and icon');
    $selectJson = json_encode($select['en']);
    check(is_string($selectJson) && !str_contains($selectJson, 'sortOrder') && str_contains($selectJson, 'direction'), 'listActiveForSelect items are LanguageDTO: their public shape has the direction and no sortOrder');
    check(codes_of($directory->listActiveForSelect()->items) === ['de', 'en', 'ar'], 'listActiveForSelect is the active languages with settings by sort position (not by id) and leaves out the inactive fr-FR: ' . implode(',', codes_of($directory->listActiveForSelect()->items)));
    $service->clearFallbackLanguage($en);
    check($directory->findDefaultActive()?->code === 'en', 'once en has no fallback it is the default again (smallest id)');
    // Every active language has a fallback, and the chain ends at the inactive fr-FR (a cycle is refused, so the only way
    // to leave no active root is a root that is inactive).
    $service->clearFallbackLanguage($fr);
    $service->setFallbackLanguage($en, $ar);
    $service->setFallbackLanguage($ar, $fr);
    $service->setFallbackLanguage($de, $en);
    check($directory->findDefaultActive() === null, 'no active language without a fallback means no default');
    throws(LanguageInvalidFallbackException::class, static fn() => $service->setFallbackLanguage($fr, $de), 'a link that would close the chain de, en, ar, fr-FR into a cycle');
    check(entry($search, $fr)->fallbackLanguageId === null, 'the refused link changed nothing');
    $service->clearFallbackLanguage($ar);
    $service->clearFallbackLanguage($de);
    check($directory->findDefaultActive()?->code === 'ar', 'the default is the smallest-id active language without a fallback again');

    // Readers: search (filters and orders) on the same data.
    check($search->count(new LanguageSearchCriteria(isActive: true)) === 3, 'search count of active languages');
    check(codes_of($search->search(new LanguageSearchCriteria(isActive: false))) === ['fr-FR'], 'search of inactive languages');
    check(codes_of($search->search(new LanguageSearchCriteria())) === ['en', 'ar', 'fr-FR', 'de'], 'search by default is ordered by id');
    check(codes_of($search->search(new LanguageSearchCriteria(order: LanguageSearchOrderEnum::BySortOrderThenId))) === ['de', 'fr-FR', 'en', 'ar'], 'search ordered by sort position');
    check(codes_of($search->search(new LanguageSearchCriteria(order: LanguageSearchOrderEnum::ByCode))) === ['ar', 'de', 'en', 'fr-FR'], 'search ordered by code');
    check(codes_of($search->search(new LanguageSearchCriteria(ids: [$de, $en]))) === ['en', 'de'], 'search by ids, ordered by id');
    check(codes_of($search->search(new LanguageSearchCriteria(nameContains: 'ngli'))) === ['en'], 'a name fragment matches inside the name');
    check($search->search(new LanguageSearchCriteria(nameContains: '%')) === [] && $search->search(new LanguageSearchCriteria(nameContains: '_')) === [] && $search->search(new LanguageSearchCriteria(codeContains: '%')) === [], '% and _ in a fragment are literal characters, not wildcards');
    check(codes_of($search->search(new LanguageSearchCriteria(direction: TextDirectionEnum::Rtl))) === ['ar'], 'search by direction');
    check(codes_of($search->search(new LanguageSearchCriteria(direction: TextDirectionEnum::Ltr))) === ['en', 'fr-FR', 'de'], 'search by the other direction');

    // A language without a settings row (written directly: the service always creates the settings row): it never
    // matches a direction, is dropped by requireSettings, has no settings in the entry and sorts last.
    $pdo->exec("INSERT INTO maa_language_core_languages (name, code, is_active) VALUES ('Bare', 'bare', 1)");
    {
        $bare = ($directory->findActiveByCode('bare') ?? fail('the settings-less language is missing'));
        check(!$bare->hasSettings() && $bare->direction === null && $bare->sortOrder === null, 'a language without settings has no direction and no sort position');
        check(!in_array('bare', codes_of($directory->listActiveForSelect()->items), true) && codes_of($directory->listActiveForSelect()->items) === ['de', 'en', 'ar'], 'listActiveForSelect leaves out an active language without a settings row');
        check(!in_array('bare', codes_of($search->search(new LanguageSearchCriteria(direction: TextDirectionEnum::Ltr))), true), 'a language without settings never matches a direction');
        check(!in_array('bare', codes_of($search->search(new LanguageSearchCriteria(requireSettings: true))), true) && in_array('bare', codes_of($search->search(new LanguageSearchCriteria())), true), 'requireSettings keeps only languages with a settings row');
        $sorted = array_map(static fn($language) => $language->code, $context->listAllWithContext()->items);
        check(end($sorted) === 'bare' && array_slice($sorted, 0, 4) === ['de', 'fr-FR', 'en', 'ar'], 'listAllWithContext is ordered by sort position with settings-less languages last: ' . implode(',', $sorted));
        check(codes_of($search->search(new LanguageSearchCriteria(isActive: true, order: LanguageSearchOrderEnum::BySortOrderThenId))) === ['de', 'en', 'ar', 'bare'], 'BySortOrderThenId puts languages without settings last');
    }
    // Only on success: an exceptional exit takes the single confirmed-disposal path of failClosed, never a local cleanup.
    $fixture->exec("DELETE FROM maa_language_core_languages WHERE code = 'bare'");

    check($context->getByIdWithContext($en)?->icon === 'flags/en.svg', 'context query returns the settings icon');
    check($context->getByIdWithContext($en)?->fallbackLanguageId === $ar, 'context query returns the stored fallback');

    // Every reading contract reads one language by either identity, with the same scope and result.
    $identity = new PdoLanguageRepository($pdo);
    $settingsReader = new PdoLanguageSettingsRepository($pdo);
    check($directory->findActiveById($en) == $directory->findActiveByCode('EN') && $directory->findActiveById($en)?->code === 'en', 'findActiveById is the entry findActiveByCode returns');
    check($directory->findActiveById(0) === null && $directory->findActiveById(999999) === null, 'findActiveById finds nothing for an impossible or unknown id');
    check($search->getByCode('AR') == $search->getById($ar) && $search->getByCode('AR')?->code === 'ar', 'getByCode is the entry getById returns, with the stored spelling');
    check($context->getByCodeWithContext('en')?->id === $en && $context->getByCodeWithContext('en') == $context->getByIdWithContext($en), 'getByCodeWithContext finds that language and is the context getByIdWithContext returns');
    check($settingsReader->getByLanguageCode('ar')?->languageId === $ar && $settingsReader->getByLanguageCode('ar') == $settingsReader->getByLanguageId($ar) && $settingsReader->getByLanguageCode('zz') === null, 'getByLanguageCode finds the settings row of that language');
    check($search->count(new LanguageSearchCriteria(codes: ['EN', 'ar', 'zz', 'ar'])) === 2 && codes_of($search->search(new LanguageSearchCriteria(ids: [$en], codes: ['en', 'ar']))) === ['en'], 'a codes list matches any listed code and combines with ids by AND');
    $pdo->beginTransaction();
    check($identity->getByCodeForUpdate('EN')?->id === $en && $identity->getByCodeForUpdate('EN') == $identity->getByIdForUpdate($en) && $pdo->inTransaction(), 'getByCodeForUpdate finds the row getByIdForUpdate locks, inside the caller transaction');
    $pdo->rollBack();

    // Transaction ownership: creation joins the caller's ordinary transaction without settling it; the caller owns the end.
    $pdo->beginTransaction();
    $inside = $service->createLanguage(new CreateLanguageCommand('Spanish', 'es', TextDirectionEnum::Ltr, null));
    check($pdo->inTransaction(), 'the service must not end the caller transaction');
    check($search->getById($inside) !== null, 'the creation is visible inside the caller transaction');
    $pdo->rollBack();
    check($search->getById($inside) === null && $directory->findActiveByCode('es') === null, 'the caller rollback removes the creation');
    $pdo->beginTransaction();
    $service->createLanguage(new CreateLanguageCommand('Spanish', 'es', TextDirectionEnum::Ltr, null));
    $pdo->commit();
    check($directory->findActiveByCode('es') !== null, 'the caller commit keeps the creation');
    check(!$pdo->inTransaction(), 'no transaction is left open');

    // Professional composition: the Host retains the root and passes its hostWork boundary to the service, so
    // every management rule and pre-read of the service stays, the raw work (pre-reads, creation, dependent reads) runs
    // as trusted work and the matched updates run outside hostWork in the same root. The root's own settlement is read
    // on return and on throw, and nothing else runs on the connection until the handback is confirmed.
    $languages = new PdoLanguageRepository($pdo);
    $owner = LanguageCoreMatchedMutations::for($pdo)->owner();
    $professional = new LanguageManagementService($languages, new PdoLanguageSettingsRepository($pdo), static fn(callable $work): mixed => $owner->hostWork($work));
    $root = $owner->newTransaction();
    runRoot($root, static function () use ($professional, $owner, $pdo): void {
        $italian = $professional->createLanguage(new CreateLanguageCommand('Italian', 'it', TextDirectionEnum::Ltr, null));
        check($owner->hostWork(static fn(): int => count_of($pdo, "SELECT COUNT(*) FROM maa_language_core_languages WHERE code = 'it'")) === 1, 'dependent work sees the pending creation inside the root');
        $professional->updateLanguageName($italian, 'Italiano');
        $professional->setLanguageActive($italian, false);
        check($owner->hostWork(static fn(): int => count_of($pdo, "SELECT COUNT(*) FROM maa_language_core_languages WHERE name = 'Italiano' AND is_active = 0")) === 1, 'the pending updates are visible to the dependent work of the same root');
        try {
            $professional->updateLanguageName($italian, '');
            fail('a blank name was accepted: the management rules must hold in the root');
        } catch (LanguageCoreInvalidArgumentException) {
            // The service's own validation ran after its trusted pre-read.
        }
    });
    $receipt = $root->settlement();
    check($receipt?->hostAction === TransactionAttemptHostActionEnum::None && $receipt->transactionOutcome === TransactionAttemptTransactionOutcomeEnum::Committed, 'the root handed the connection back committed');
    check(count_of($fixture, "SELECT COUNT(*) FROM maa_language_core_languages WHERE code = 'it' AND name = 'Italiano' AND is_active = 0") === 1, 'the root commit keeps the whole unit (read on the independent fixture connection)');

    $expected = new RuntimeException('the unit is rejected');
    $rejected = $owner->newTransaction();
    runRoot($rejected, static function () use ($professional, $expected): void {
        try {
            $professional->updateLanguageName(999999, 'Nobody');
            fail('a missing language was updated');
        } catch (LanguageNotFoundException) {
            // The service's own pre-read found nothing, as in Basic use.
        }

        throw $expected;
    }, $expected);
    $rolledBack = $rejected->failureOf($expected);
    check($rolledBack?->hostAction === TransactionAttemptHostActionEnum::None && $rolledBack->transactionOutcome === TransactionAttemptTransactionOutcomeEnum::RolledBack, 'the root receipt of the failure says rolled back and usable');
    check(!$pdo->inTransaction(), 'the root ended its transaction');

    $pdo->beginTransaction();
    try {
        $languages->updateName(1, 'Raw');
        fail('a matched update joined a raw caller transaction');
    } catch (InvalidTransactionConfigurationException) {
        check($pdo->inTransaction(), 'the refused matched update left the raw transaction to its owner');
    }
    $pdo->rollBack();

    // Concurrency, with two real connections and the installed public API only (no sleeps, no timing).
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false];
    $other = WorkloadDisposal::register(
        $workloadSessions,
        static fn(): PDO => new PDO($dsn, $user, (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'), $options),
        static fn(PDO $connection): int => count_of($connection, 'SELECT CONNECTION_ID()'),
    );
    $otherService = LanguageManagementService::fromPdo($other);

    // (a) Same-code race: both writers pass the existence check; the other writer commits first; the late insert is
    // refused by the unique code as the documented LanguageAlreadyExistsException, and exactly one row is stored.
    $racing = new RacingLanguageRepository($pdo, static function () use ($otherService): void {
        $otherService->createLanguage(new CreateLanguageCommand('Race Winner', 'race', TextDirectionEnum::Ltr, null));
    });
    $lateService = new LanguageManagementService($racing, new PdoLanguageSettingsRepository($pdo), createBoundary: static fn(callable $work): mixed => (new PdoTransactionRunner($pdo))->run($work));
    throws(LanguageAlreadyExistsException::class, static fn() => $lateService->createLanguage(new CreateLanguageCommand('Race Loser', 'race', TextDirectionEnum::Ltr, null)), 'the late writer of a same-code race');
    check($racing->hookRan, 'the other writer did not run inside the race window');
    check(count_of($pdo, "SELECT COUNT(*) FROM maa_language_core_languages WHERE code = 'race'") === 1, 'a same-code race stored more than one row');
    check($directory->findActiveByCode('race')?->name === 'Race Winner', 'the committed writer owns the code');
    check(count_of($pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings s LEFT JOIN maa_language_core_languages l ON l.id = s.language_id WHERE l.id IS NULL') === 0, 'the refused writer left a settings row behind');

    // (b) Sort-order moves are serialized: while one writer holds an open move, another writer's move waits for the
    // lock and, with a one second lock wait, is refused instead of interleaving; once the first commits, the second
    // succeeds and the positions are still exactly 1..n without duplicates or gaps.
    $mover = ($directory->findActiveByCode('es') ?? fail('the committed language es is missing'))->id;
    $total = count_of($pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings');
    $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $pdo->beginTransaction();
    $service->updateLanguageSortOrder($mover, 1);
    $refused = null;
    try {
        $otherService->updateLanguageSortOrder($en, $total);
    } catch (Throwable $caught) {
        $refused = $caught;
    }
    if ($refused === null) {
        fail('a sort-order move was not serialized behind an open move (it was not refused)');
    }
    check(ConsumerChecks::isLockWaitTimeout($refused), 'the second move failed, but not with a lock wait timeout (error 1205): ' . ConsumerChecks::describe($refused));
    $pdo->commit();
    $otherService->updateLanguageSortOrder($en, $total);
    check(count_of($pdo, 'SELECT COUNT(DISTINCT sort_order) FROM maa_language_core_language_settings') === $total, 'sort positions are duplicated after concurrent moves');
    check(count_of($pdo, 'SELECT MIN(sort_order) FROM maa_language_core_language_settings') === 1 && count_of($pdo, 'SELECT MAX(sort_order) FROM maa_language_core_language_settings') === $total, 'sort positions have a gap after concurrent moves');
    check(entry($search, $mover)->sortOrder === 1 && entry($search, $en)->sortOrder === $total, 'the two moves did not both take effect');
    $other = null;

    // A connection that does not throw runs the sort-order operations (H11): a move succeeds and leaves the error mode alone.
    $silent = WorkloadDisposal::register(
        $workloadSessions,
        static fn(): PDO => new PDO($dsn, $user, (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false]),
        static fn(PDO $connection): int => count_of($connection, 'SELECT CONNECTION_ID()'),
    );
    $silentService = LanguageManagementService::fromPdo($silent);
    $silentService->updateLanguageSortOrder($en, 1);
    check(entry($search, $en)->sortOrder === 1 && entry($search, $mover)->sortOrder === 2, 'a sort-order move on a silent connection did not take effect');
    $silentService->updateLanguageSortOrder($en, $total);
    check(entry($search, $en)->sortOrder === $total && entry($search, $mover)->sortOrder === 1, 'the move back on a silent connection did not restore the positions');
    check($silent->getAttribute(PDO::ATTR_ERRMODE) === PDO::ERRMODE_SILENT && !$silent->inTransaction(), 'the silent connection was changed or left in a transaction');

    // Cross-library catch witness: a real shared persistence failure on a registered silent connection under lock
    // contention is caught via MaatifyException (the common root) but NOT via LanguageCoreExceptionInterface (the local
    // package marker) — proving the distinction at runtime from an actual installed public call. A consumer that catches
    // only LanguageCoreExceptionInterface misses ordering and matched-update failures entirely.
    $crossLibSession = WorkloadDisposal::register(
        $workloadSessions,
        static fn(): PDO => new PDO($dsn, $user, (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false]),
        static fn(PDO $connection): int => count_of($connection, 'SELECT CONNECTION_ID()'),
    );
    check($crossLibSession->exec('SET SESSION innodb_lock_wait_timeout = 1') !== false, 'failed to set lock_wait_timeout on the cross-library session; the contention witness would not trigger');
    $crossLibService = LanguageManagementService::fromPdo($crossLibSession);
    $pdo->beginTransaction();
    $service->updateLanguageSortOrder($mover, $total);
    $sharedCaughtViaRoot = false;
    try {
        $crossLibService->updateLanguageSortOrder($en, 1);
    } catch (LanguageCoreExceptionInterface) {
        fail('a shared persistence failure must not carry LanguageCoreExceptionInterface');
    } catch (MaatifyException $failure) {
        $sharedCaughtViaRoot = $failure instanceof OrderingExecutionException;
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
    check($sharedCaughtViaRoot, 'the shared persistence failure was not caught via MaatifyException');
    // LanguageAlreadyExistsException carries both the local marker and the common root (the race above proved it throws).
    check(is_a(LanguageAlreadyExistsException::class, MaatifyException::class, true), 'LanguageAlreadyExistsException is not on the common Maatify hierarchy'); // @phpstan-ignore function.alreadyNarrowedType
    check(is_a(LanguageAlreadyExistsException::class, LanguageCoreExceptionInterface::class, true), 'LanguageAlreadyExistsException does not carry the local marker'); // @phpstan-ignore function.alreadyNarrowedType

    // No registry maximum. Creation never refuses a language because the registry is "full", and every read
    // returns the whole set: a registry of thousands of languages (far past the old maximum of 100) is created through the service and read back whole.
    $active = static fn(): int => count_of($pdo, 'SELECT COUNT(*) FROM maa_language_core_languages WHERE is_active = 1');
    $everyLanguage = static fn(): int => count_of($pdo, 'SELECT COUNT(*) FROM maa_language_core_languages');
    for ($i = 1; $everyLanguage() < 2000; $i++) {
        $service->createLanguage(new CreateLanguageCommand('Filler ' . $i, 'f' . $i, TextDirectionEnum::Ltr, null));
    }
    check($everyLanguage() === 2000, 'the service created a registry of 2000 languages');
    check(count($search->search(new LanguageSearchCriteria())) === 2000, 'an unfiltered search returns every language');
    check(count($search->search(new LanguageSearchCriteria(isActive: true))) === $active(), 'a search of active languages returns every one');
    check(count($directory->listActive()) === $active(), 'listActive returns every active language');
    check(count($context->listAllWithContext()->items) === 2000, 'listAllWithContext returns every language');
    check($search->count(new LanguageSearchCriteria(isActive: true)) === $active(), 'count agrees with the search');
}

// Success path only: an unexpected throw or a failed check never reaches here (see failClosed).
dropTables($fixture);

// Residue: the package tables are gone and nothing else of the package is left in the database.
check(count_of($pdo, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'maa\\_language\\_core\\_%'") === 0, 'the harness left package tables behind');

echo 'Consumer harness passed.' . PHP_EOL;
