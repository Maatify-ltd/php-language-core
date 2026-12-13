<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\Pdo\LanguageCoreMatchedMutations;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptHostActionEnum;
use Maatify\PhpPersistence\Transaction\Enum\TransactionAttemptTransactionOutcomeEnum;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use PDO;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The supported Professional composition (DEC-014): the service built with the root owner's `hostWork` as its trusted-work
 * boundary, on qualified connections with buffered and unbuffered results.
 */
final class ProfessionalServiceCompositionIntegrationTest extends MariaDbTestCase
{
    /** @return iterable<string, array{bool}> */
    public static function buffering(): iterable
    {
        yield 'buffered' => [true];
        yield 'unbuffered' => [false];
    }

    #[DataProvider('buffering')]
    public function test_a_root_commits_the_whole_service_unit_with_every_cursor_closed(bool $buffered): void
    {
        $pdo = $this->connection($buffered);
        $owner = LanguageCoreMatchedMutations::for($pdo)->owner();
        $service = new LanguageManagementService(new PdoLanguageRepository($pdo), new PdoLanguageSettingsRepository($pdo), static fn(callable $work): mixed => $owner->hostWork($work));

        $root = $owner->newTransaction();
        $root->run(static function () use ($service): void {
            $id = $service->createLanguage(new CreateLanguageCommand('Italian', 'it', TextDirectionEnum::Ltr, null));
            $service->updateLanguageName($id, 'Italiano');
            $service->updateLanguageCode($id, 'ita');
            $service->setLanguageActive($id, false);
        });

        $receipt = $root->settlement();
        self::assertSame(TransactionAttemptHostActionEnum::None, $receipt?->hostAction);
        self::assertSame(TransactionAttemptTransactionOutcomeEnum::Committed, $receipt->transactionOutcome);
        self::assertSame(1, IntegrationDatabase::integer($this->pdo, "SELECT COUNT(*) FROM maa_language_core_languages WHERE code = 'ita' AND name = 'Italiano' AND is_active = 0"));
        self::assertSame(1, IntegrationDatabase::integer($pdo, 'SELECT 1'), 'the cursor of every step was closed: the connection answers a plain statement');
    }

    public function test_a_sort_order_move_is_refused_by_a_trusted_work_service_before_any_sql(): void
    {
        $id = $this->addLanguage('Target', 'tg');
        $this->addSettings($id, 'ltr', null, 1);
        $pdo = $this->connection(true);
        $owner = LanguageCoreMatchedMutations::for($pdo)->owner();
        $service = new LanguageManagementService(new PdoLanguageRepository($pdo), new PdoLanguageSettingsRepository($pdo), static fn(callable $work): mixed => $owner->hostWork($work));

        try {
            $service->updateLanguageSortOrder($id, 2);
            self::fail('A sort-order move must be refused by a service composed with trusted work.');
        } catch (InvalidTransactionConfigurationException) {
            self::assertFalse($pdo->inTransaction());
        }

        self::assertSame(1, IntegrationDatabase::integer($this->pdo, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $id));
    }

    public function test_the_two_argument_service_keeps_moving_positions_as_before(): void
    {
        $a = $this->addLanguage('A', 'aa');
        $b = $this->addLanguage('B', 'bb');
        $this->addSettings($a, 'ltr', null, 1);
        $this->addSettings($b, 'ltr', null, 2);
        $pdo = $this->connection(true);
        $service = new LanguageManagementService(new PdoLanguageRepository($pdo), new PdoLanguageSettingsRepository($pdo));

        $service->updateLanguageSortOrder($b, 1);

        self::assertSame(1, IntegrationDatabase::integer($this->pdo, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $b));
    }

    private function connection(bool $buffered): PDO
    {
        return new PDO((string) getenv('LANGUAGE_CORE_INTEGRATION_DB_DSN'), (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_USER'), (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            Mysql::ATTR_MULTI_STATEMENTS => false,
            Mysql::ATTR_USE_BUFFERED_QUERY => $buffered,
        ]);
    }
}
