<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageAlreadyExistsException;
use Maatify\LanguageCore\Exception\LanguageNotFoundException;
use Maatify\LanguageCore\Exception\LanguageUpdateFailedException;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\LanguageSettingsRepositoryInterface;
use Maatify\LanguageCore\Repository\Pdo\LanguageCoreMatchedMutations;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use Maatify\LanguageCore\Tests\Integration\Support\RecordingLanguageRepository;
use Maatify\LanguageCore\Tests\Integration\Support\RetainedRootGuard;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionRunner;
use PDO;
use PDOException;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `LanguageManagementService::fromPdo()` registers a language and its settings atomically: both rows are stored, or a
 * failure after the identity INSERT leaves nothing behind. A custom composition without a boundary is refused before any work.
 */
final class AtomicLanguageRegistrationIntegrationTest extends MariaDbTestCase
{
    private RetainedRootGuard $guard;

    protected function setUp(): void
    {
        $this->guard = new RetainedRootGuard();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        // A stopped workload connection is disposed of and its end confirmed before the destructive cleanup, else the cleanup is skipped.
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

    private function connection(bool $buffered): PDO
    {
        // Same disposable instance as the fixture connection (guarded by the base class setup).
        return new PDO((string) getenv('LANGUAGE_CORE_INTEGRATION_DB_DSN'), (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_USER'), (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            Mysql::ATTR_MULTI_STATEMENTS => false,
            Mysql::ATTR_USE_BUFFERED_QUERY => $buffered,
        ]);
    }

    private function languageCount(): int
    {
        return IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages');
    }

    private function settingsCount(): int
    {
        return IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings');
    }

    #[DataProvider('buffering')]
    public function test_fromPdo_stores_the_language_and_its_settings_together(bool $buffered): void
    {
        $pdo = $this->connection($buffered);
        $service = LanguageManagementService::fromPdo($pdo);

        $english = $service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr));
        $arabic = $service->createLanguage(new CreateLanguageCommand(name: 'Arabic', code: 'ar', direction: TextDirectionEnum::Rtl, icon: 'flags/ar.svg', isActive: false, fallbackLanguageId: $english));

        self::assertSame([$english, $arabic], [1, 2]);
        self::assertFalse($pdo->inTransaction());
        $settings = new PdoLanguageSettingsRepository($this->pdo);
        $first = $settings->getByLanguageId($english);
        $second = $settings->getByLanguageId($arabic);
        self::assertSame(['ltr', null, 1], [$first?->direction->value, $first?->icon, $first?->sortOrder]);
        self::assertSame(['rtl', 'flags/ar.svg', 2], [$second?->direction->value, $second?->icon, $second?->sortOrder]);
        $stored = (new PdoLanguageRepository($this->pdo))->getById($arabic);
        self::assertFalse($stored?->isActive);
        self::assertSame($english, $stored->fallbackLanguageId);
        self::assertSame(1, IntegrationDatabase::integer($pdo, 'SELECT 1'), 'the connection answers a plain statement');
    }

    #[DataProvider('buffering')]
    public function test_a_real_settings_statement_failure_after_the_identity_insert_leaves_nothing(bool $buffered): void
    {
        // A real constraint failure of the settings INSERT, which only runs after the identity INSERT succeeded.
        $this->refuseFirstSortPosition();
        $pdo = $this->connection($buffered);

        try {
            LanguageManagementService::fromPdo($pdo)->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr));
            self::fail('Expected the settings failure.');
        } catch (PDOException $failure) {
            self::assertRefusedFirstSortPosition($failure);
        }

        self::assertSame(0, $this->languageCount(), 'the identity row was rolled back');
        self::assertSame(0, $this->settingsCount());
        self::assertFalse($pdo->inTransaction());
        self::assertSame(1, IntegrationDatabase::integer($pdo, 'SELECT 1'), 'normal handback on the healthy connection');
    }

    public function test_the_settings_failure_inside_an_outer_raw_transaction_stays_with_its_owner(): void
    {
        $this->refuseFirstSortPosition();
        $service = LanguageManagementService::fromPdo($this->pdo);
        $observer = IntegrationDatabase::another();

        $this->pdo->beginTransaction();
        $this->addLanguage('Caller', 'ca');
        try {
            $service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr));
            self::fail('Expected the settings constraint failure.');
        } catch (PDOException $failure) {
            self::assertRefusedFirstSortPosition($failure);
        }

        self::assertTrue($this->pdo->inTransaction(), 'the transaction stays caller-owned: the service neither committed nor rolled it back');
        self::assertSame(2, $this->languageCount(), 'the caller work and the identity are pending in the caller transaction');
        self::assertSame(0, IntegrationDatabase::integer($observer, 'SELECT COUNT(*) FROM maa_language_core_languages'), 'nothing is visible to another connection: no independent commit');
        $this->pdo->rollBack();
        self::assertSame([0, 0], [$this->languageCount(), $this->settingsCount()], 'the caller rollback removed its own work and the identity');
        self::assertSame(0, IntegrationDatabase::integer($observer, 'SELECT COUNT(*) FROM maa_language_core_languages'));
    }

    public function test_a_connection_stopped_by_a_failed_matched_mutation_is_refused_before_transaction_control(): void
    {
        $workload = new PDO((string) getenv('LANGUAGE_CORE_INTEGRATION_DB_DSN'), (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_USER'), (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            Mysql::ATTR_MULTI_STATEMENTS => false,
        ]);
        $this->guard->register($workload);
        $id = $this->addLanguage('Target', 'tg');
        try {
            (new PdoLanguageRepository($workload))->linkFallbackUnlessCycle($id, 5000000);
            self::fail('A fallback to a missing language fails and stops the connection.');
        } catch (PDOException) {
        }
        self::assertTrue(LanguageCoreMatchedMutations::for($workload)->isRetired());

        try {
            LanguageManagementService::fromPdo($workload)->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr));
            self::fail('Expected the retirement fence.');
        } catch (InvalidTransactionConfigurationException) {
        }

        self::assertFalse($workload->inTransaction(), 'no transaction was begun');
        self::assertSame([1, 0], [$this->languageCount(), $this->settingsCount()], 'only the fixture language exists; nothing was registered');
    }

    public function test_a_settings_upsert_returning_false_rolls_the_identity_back_and_keeps_the_exact_error(): void
    {
        $seam = $this->createStub(LanguageSettingsRepositoryInterface::class);
        $seam->method('getNextSortOrder')->willReturn(1);
        $seam->method('upsert')->willReturn(false);
        $service = new LanguageManagementService(new PdoLanguageRepository($this->pdo), $seam, createBoundary: fn(callable $work): mixed => (new PdoTransactionRunner($this->pdo))->run($work));

        try {
            $service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr));
            self::fail('Expected LanguageUpdateFailedException.');
        } catch (LanguageUpdateFailedException) {
            self::assertSame(0, $this->languageCount());
            self::assertFalse($this->pdo->inTransaction());
        }
    }

    public function test_duplicate_and_missing_fallback_keep_their_errors_and_store_nothing(): void
    {
        $service = LanguageManagementService::fromPdo($this->pdo);
        $english = $service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr));

        try {
            $service->createLanguage(new CreateLanguageCommand('Again', 'en', TextDirectionEnum::Ltr));
            self::fail('Expected LanguageAlreadyExistsException.');
        } catch (LanguageAlreadyExistsException) {
        }

        try {
            $service->createLanguage(new CreateLanguageCommand('French', 'fr', TextDirectionEnum::Ltr, fallbackLanguageId: 999));
            self::fail('Expected LanguageNotFoundException.');
        } catch (LanguageNotFoundException) {
        }

        self::assertSame([1, 1], [$this->languageCount(), $this->settingsCount()]);
        self::assertSame(1, $english);
        self::assertFalse($this->pdo->inTransaction());
    }

    public function test_a_custom_composition_without_a_boundary_is_refused_before_any_work(): void
    {
        $languages = new RecordingLanguageRepository($this->pdo);
        $service = new LanguageManagementService($languages, new PdoLanguageSettingsRepository($this->pdo));

        try {
            $service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr));
            self::fail('Expected the refusal.');
        } catch (InvalidTransactionConfigurationException) {
        }

        self::assertSame([], $languages->calls, 'no repository call was made');
        self::assertSame([0, 0], [$this->languageCount(), $this->settingsCount()]);
        self::assertFalse($this->pdo->inTransaction());
    }

    public function test_an_outer_raw_transaction_is_joined_and_stays_with_its_owner(): void
    {
        $service = LanguageManagementService::fromPdo($this->pdo);

        $this->pdo->beginTransaction();
        $rolledBack = $service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr));
        self::assertTrue($this->pdo->inTransaction(), 'the service did not commit the caller transaction');
        self::assertSame([1, 1], [$this->languageCount(), $this->settingsCount()]);
        $this->pdo->rollBack();
        self::assertSame([0, 0], [$this->languageCount(), $this->settingsCount()], 'the caller rolled the whole registration back');
        self::assertSame(1, $rolledBack);

        $this->pdo->beginTransaction();
        try {
            $service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr));
            $service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr));
            self::fail('Expected LanguageAlreadyExistsException.');
        } catch (LanguageAlreadyExistsException) {
            self::assertTrue($this->pdo->inTransaction(), 'the service did not roll the caller transaction back');
            $this->pdo->commit();
        }
        self::assertSame([1, 1], [$this->languageCount(), $this->settingsCount()], 'the caller committed what it kept');
    }

    public function test_the_boundary_is_bound_to_the_connection_of_the_repositories(): void
    {
        // A service from one connection never begins a transaction on another one.
        $other = IntegrationDatabase::another();
        $service = LanguageManagementService::fromPdo($this->pdo);
        $other->beginTransaction();

        $service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr));

        self::assertTrue($other->inTransaction(), 'the other connection stays untouched');
        self::assertFalse($this->pdo->inTransaction());
        $other->rollBack();
        self::assertSame([1, 1], [$this->languageCount(), $this->settingsCount()]);
    }
}
