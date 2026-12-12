<?php

declare(strict_types=1);

// Child process of MatchedMutationConcurrencyIntegrationTest: one matched settings update on its own connection,
// started while another connection holds an uncommitted insert of the same target. Prints `true`, `false` or the
// class of the exception it raised.

require __DIR__ . '/../../vendor/autoload.php';

use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;

$pdo = new PDO(
    (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_DSN'),
    (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_USER'),
    (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, Pdo\Mysql::ATTR_MULTI_STATEMENTS => false],
);
$pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL ' . (string) getenv('MATCHED_CHILD_ISOLATION'));
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 30');

try {
    echo (new PdoLanguageSettingsRepository($pdo))->updateSortOrder((int) getenv('MATCHED_CHILD_ID'), 7) ? 'true' : 'false';
} catch (Throwable $failure) {
    echo $failure::class;
}
