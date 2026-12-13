<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Command\UpdateLanguageSettingsCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\Pdo\LanguageCoreMatchedMutations;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use Maatify\LanguageCore\Tests\Integration\Support\RetainedRootGuard;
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
    private RetainedRootGuard $guard;

    protected function setUp(): void
    {
        // Before the parent setup: a throw after it claimed schema ownership must still find an initialized guard.
        $this->guard = new RetainedRootGuard();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        // Every root of this class runs on an accounted workload connection. Whatever way a test exits, its session is
        // disposed of and its end confirmed before the destructive cleanup (the fixture connection is never a workload);
        // if that cannot be established the cleanup is skipped and the instance is left to the orchestration.
        $this->guard->requireEndEvidence();
        if ($this->ownsSchema() && !$this->guard->cleanupPermitted()) {
            return;
        }

        parent::tearDown();
    }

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

    /**
     * `updateLanguageSettings` inside the root after its trusted pre-reads, next position and upsert were added: for a
     * language with existing settings (position kept) and for one without (it joins the end of the sequence), buffered and
     * unbuffered, with the persisted values and the root's settlement.
     */
    #[DataProvider('buffering')]
    public function test_update_language_settings_runs_in_the_root_for_existing_and_missing_settings(bool $buffered): void
    {
        $withSettings = $this->addLanguage('With', 'ws');
        $this->addSettings($withSettings, 'ltr', null, 4);
        $withoutSettings = $this->addLanguage('Without', 'wo');
        $pdo = $this->connection($buffered);
        $owner = LanguageCoreMatchedMutations::for($pdo)->owner();
        $service = new LanguageManagementService(new PdoLanguageRepository($pdo), new PdoLanguageSettingsRepository($pdo), static fn(callable $work): mixed => $owner->hostWork($work));

        $root = $owner->newTransaction();
        $root->run(static function () use ($service, $withSettings, $withoutSettings): void {
            $service->updateLanguageSettings(new UpdateLanguageSettingsCommand($withSettings, TextDirectionEnum::Rtl, 'with.svg'));
            $service->updateLanguageSettings(new UpdateLanguageSettingsCommand($withoutSettings, TextDirectionEnum::Ltr, null));
        });

        $receipt = $root->settlement();
        self::assertSame(TransactionAttemptHostActionEnum::None, $receipt?->hostAction);
        self::assertSame(TransactionAttemptTransactionOutcomeEnum::Committed, $receipt->transactionOutcome);
        self::assertSame('rtl', IntegrationDatabase::scalar($this->pdo, 'SELECT direction FROM maa_language_core_language_settings WHERE language_id = ' . $withSettings));
        self::assertSame('with.svg', IntegrationDatabase::scalar($this->pdo, 'SELECT icon FROM maa_language_core_language_settings WHERE language_id = ' . $withSettings));
        self::assertSame(4, IntegrationDatabase::integer($this->pdo, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $withSettings), 'existing settings keep their position');
        self::assertSame('ltr', IntegrationDatabase::scalar($this->pdo, 'SELECT direction FROM maa_language_core_language_settings WHERE language_id = ' . $withoutSettings));
        self::assertSame(5, IntegrationDatabase::integer($this->pdo, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $withoutSettings), 'a language without settings joins the end of the sequence');
        self::assertSame(1, IntegrationDatabase::integer($pdo, 'SELECT 1'), 'every cursor of the settings path was closed');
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
        $pdo = new PDO((string) getenv('LANGUAGE_CORE_INTEGRATION_DB_DSN'), (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_USER'), (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            Mysql::ATTR_MULTI_STATEMENTS => false,
            Mysql::ATTR_USE_BUFFERED_QUERY => $buffered,
        ]);
        $this->guard->register($pdo);

        return $pdo;
    }
}
