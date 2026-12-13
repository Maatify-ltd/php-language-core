<?php

declare(strict_types=1);

// Child process of MatchedMutationConcurrencyIntegrationTest: one matched settings update on its own connection,
// started while another connection holds an uncommitted insert of the same target. Prints `true`, `false` or the
// class of the exception it raised.

require __DIR__ . '/../../vendor/autoload.php';

use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;

// The same disposable-database guard as every Integration connection (the run token is part of the environment).
$pdo = Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase::connect();
$pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL ' . (string) getenv('MATCHED_CHILD_ISOLATION'));
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 30');

try {
    echo (new PdoLanguageSettingsRepository($pdo))->updateSortOrder((int) getenv('MATCHED_CHILD_ID'), 7) ? 'true' : 'false';
} catch (Throwable $failure) {
    echo $failure::class;
}
