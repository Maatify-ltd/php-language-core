<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Diagnostics;

use Closure;
use PDO;
use PDOException;
use PDOStatement;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Enum\TextDirectionEnum;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/** A test-only interleaving hook over real PDO statements, not an eligible shared-API connection. */
final class RaceStatement extends PDOStatement
{
    public static ?Closure $afterZeroUpdate = null;
    protected function __construct() {}

    /** @param array<array-key, mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        $result = parent::execute($params);
        if ($result && str_starts_with($this->queryString, 'UPDATE maa_language_core_language_settings') && parent::rowCount() === 0 && self::$afterZeroUpdate !== null) {
            $callback = self::$afterZeroUpdate;
            self::$afterZeroUpdate = null;
            $callback();
        }
        return $result;
    }
}
$setup = IntegrationDatabase::connect();
IntegrationDatabase::assertEmpty($setup);
$schema = file_get_contents(dirname(__DIR__, 2) . '/schema/schema.language_core.sql');
if ($schema === false) {
    throw new \RuntimeException('Cannot read the package schema.');
}
$setup->exec($schema);
/** Reads disposable-run variables only after IntegrationDatabase has verified the instance. */
function requiredEnvironment(string $name): string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        throw new \RuntimeException('Missing disposable-run variable: ' . $name);
    }

    return $value;
}
$failures = 0;
$cases = 0;
try {
    $setup->exec("INSERT INTO maa_language_core_languages (id,name,code,is_active) VALUES (1,'Race','qx',1)");
    foreach ([false, true] as $foundRows) {
        foreach (['autocommit', 'READ COMMITTED', 'REPEATABLE READ'] as $ownership) {
            foreach (['direction', 'icon', 'sort_order'] as $column) {
                $setup->exec('DELETE FROM maa_language_core_language_settings');
                $pdo = new PDO(requiredEnvironment('LANGUAGE_CORE_INTEGRATION_DB_DSN'), requiredEnvironment('LANGUAGE_CORE_INTEGRATION_DB_USER'), requiredEnvironment('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, \Pdo\Mysql::ATTR_FOUND_ROWS => $foundRows, PDO::ATTR_STATEMENT_CLASS => [RaceStatement::class]]);
                if ($ownership !== 'autocommit') {
                    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL ' . $ownership);
                    $pdo->beginTransaction();
                }
                $inserted = false;
                $insertBlocked = false;
                RaceStatement::$afterZeroUpdate = function () use ($setup, &$inserted, &$insertBlocked): void {
                    $setup->exec('SET SESSION innodb_lock_wait_timeout=1');
                    try {
                        $setup->exec("INSERT INTO maa_language_core_language_settings (language_id,direction,icon,sort_order) VALUES (1,'ltr','other.svg',0)");
                        $inserted = true;
                    } catch (PDOException $e) {
                        if (($e->errorInfo[1] ?? 0) !== 1205) {
                            throw $e;
                        }
                        $insertBlocked = true;
                    }
                };
                $repository = new PdoLanguageSettingsRepository($pdo);
                $requested = match ($column) {
                    'direction' => 'rtl',
                    'icon' => 'requested.svg',
                    'sort_order' => 7,
                };
                $matched = match ($column) {
                    'direction' => $repository->updateDirection(1, TextDirectionEnum::Rtl),
                    'icon' => $repository->updateIcon(1, $requested),
                    'sort_order' => $repository->updateSortOrder(1, $requested),
                };
                $value = IntegrationDatabase::scalar($pdo, 'SELECT ' . $column . ' FROM maa_language_core_language_settings WHERE language_id=1');
                if (!is_scalar($value) && $value !== null) {
                    throw new \RuntimeException('Unexpected stored column type.');
                }
                ++$cases;
                $falseSuccess = $matched && (string) $value !== (string) $requested;
                if ($falseSuccess) {
                    ++$failures;
                }
                echo json_encode(compact('foundRows', 'ownership', 'column', 'matched', 'value', 'requested', 'inserted', 'insertBlocked', 'falseSuccess'), JSON_THROW_ON_ERROR) . PHP_EOL;
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $pdo = null;
            }
        }
    }
} finally {
    RaceStatement::$afterZeroUpdate = null;
    unset($repository, $pdo);
    IntegrationDatabase::dropTable($setup, 'maa_language_core_language_settings');
    IntegrationDatabase::dropTable($setup, 'maa_language_core_languages');
    IntegrationDatabase::assertEmpty($setup);
}
echo "Cases=$cases; false successes=$failures\n";
exit($failures > 0 ? 1 : 0);
