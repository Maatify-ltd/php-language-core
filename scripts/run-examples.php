<?php

declare(strict_types=1);

// Smoke execution of every root example on the disposable database provisioned by scripts/with-integration-db.sh
// (composer verify:examples). Each example starts from a freshly installed `schema/schema.language_core.sql`; the
// package tables are removed afterwards.

require __DIR__ . '/../vendor/autoload.php';

use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Support\ProcessRunner;

$root = dirname(__DIR__);
$pdo = IntegrationDatabase::connect();
$schema = file_get_contents($root . '/schema/schema.language_core.sql');
if ($schema === false) {
    fwrite(STDERR, 'Cannot read schema/schema.language_core.sql' . PHP_EOL);
    exit(1);
}

$examples = glob($root . '/examples/[0-9][0-9]-*.php');
if ($examples === false || $examples === []) {
    fwrite(STDERR, 'No examples found.' . PHP_EOL);
    exit(1);
}
sort($examples);

$environment = [
    'PATH' => (string) getenv('PATH'),
    'HOME' => (string) getenv('HOME'),
    'LANGUAGE_CORE_EXAMPLE_DSN' => (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_DSN'),
    'LANGUAGE_CORE_EXAMPLE_USER' => (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_USER'),
    'LANGUAGE_CORE_EXAMPLE_PASSWORD' => (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'),
];

/** Removes both package tables, the settings table first (it references the languages table). */
$dropTables = static function () use ($pdo): void {
    $pdo->exec('DROP TABLE IF EXISTS `maa_language_core_language_settings`');
    $pdo->exec('DROP TABLE IF EXISTS `maa_language_core_languages`');
};

$fixtureSession = IntegrationDatabase::integer($pdo, 'SELECT CONNECTION_ID()');
// The sessions of this user that exist before any example ran belong to their own owners and are excluded by identity.
$baseline = array_map(IntegrationDatabase::toInt(...), array_column(IntegrationDatabase::rows($pdo, 'SELECT id FROM information_schema.processlist WHERE user = SUBSTRING_INDEX(USER(), \'@\', 1)'), 'id'));
$baseline[] = $fixtureSession;
/** Affirmative evidence only: an independent probe's process-list count excludes the baseline sessions, the fixture session, and the probe itself (`CONNECTION_ID()`); bounded at 100 attempts; returns true only on the exact integer 0 or the string '0', false on probe failure or exhaustion (fail-closed). The independent probe connection is established outside try and can throw; no cleanup authority is implied. */
$otherSessionsGone = static function () use ($baseline): bool {
    $probe = IntegrationDatabase::another();
    for ($attempt = 0; $attempt < 100; ++$attempt) {
        try {
            $count = IntegrationDatabase::scalar($probe, 'SELECT COUNT(*) FROM information_schema.processlist WHERE user = SUBSTRING_INDEX(USER(), \'@\', 1) AND id NOT IN (' . implode(', ', $baseline) . ', CONNECTION_ID())');
        } catch (\Throwable) {
            return false;
        }
        if ($count === 0 || $count === '0') {
            return true;
        }
        usleep(50_000);
    }

    return false;
};

$failed = false;
foreach ($examples as $example) {
    $dropTables();
    IntegrationDatabase::installSchema($schema);

    $result = ProcessRunner::run([PHP_BINARY, $example], $root, $environment);
    $name = basename($example);
    if ($result['status'] !== 0) {
        $failed = true;
        fwrite(STDERR, 'FAILED ' . $name . ' (exit ' . $result['status'] . ')' . PHP_EOL . $result['stdout'] . $result['stderr']);
        // The example process has ended, but a destructive fixture replacement needs AFFIRMATIVE evidence that no other
        // session of the example user is left (its pending work could hold locks). Not confirmed: nothing more is dropped
        // or run, and the disposable instance is left to the orchestration.
        if (!$otherSessionsGone()) {
            fwrite(STDERR, 'The end of the example workload session is NOT confirmed; the fixture cleanup is skipped and the disposable instance is left to the orchestration.' . PHP_EOL);
            exit(1);
        }
        continue;
    }
    echo 'ok     ' . $name . PHP_EOL;
}

$dropTables();

if ($failed) {
    exit(1);
}
echo 'Every example ran to completion (' . count($examples) . ').' . PHP_EOL;
