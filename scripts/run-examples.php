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

$failed = false;
foreach ($examples as $example) {
    $dropTables();
    IntegrationDatabase::installSchema($schema);

    $result = ProcessRunner::run([PHP_BINARY, $example], $root, $environment);
    $name = basename($example);
    if ($result['status'] !== 0) {
        $failed = true;
        fwrite(STDERR, 'FAILED ' . $name . ' (exit ' . $result['status'] . ')' . PHP_EOL . $result['stdout'] . $result['stderr']);
        continue;
    }
    echo 'ok     ' . $name . PHP_EOL;
}

$dropTables();

if ($failed) {
    exit(1);
}
echo 'Every example ran to completion (' . count($examples) . ').' . PHP_EOL;
