<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\DTO\LanguageDTO;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageAlreadyExistsException;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;
use Maatify\LanguageCore\Exception\LanguageInvalidFallbackException;
use Maatify\LanguageCore\Exception\LanguageNotFoundException;
use Maatify\LanguageCore\Exception\LanguageStorageException;
use Maatify\LanguageCore\Exception\LanguageUpdateFailedException;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PDO;

/**
 * `LanguageManagementService` on real repositories and a real MariaDB (Integration): what each method leaves in the two
 * tables, which exception it raises and what stays untouched when it raises.
 */
final class LanguageManagementServiceIntegrationTest extends MariaDbTestCase
{
    private LanguageManagementService $service;
    private PdoLanguageRepository $languages;
    private PdoLanguageSettingsRepository $settings;

    private RetainedRootGuard $rootGuard;

    protected function tearDown(): void
    {
        // Conservative policy for every workload of this class that is intentionally failed, retired or retained: its session
        // is disposed of and its end affirmatively confirmed before the destructive cleanup (which only uses the fixture
        // connection), else the cleanup is skipped and the instance is left to the disposable-instance orchestration.
        $this->rootGuard->requireEndEvidence();
        if ($this->ownsSchema() && !$this->rootGuard->cleanupPermitted()) {
            return;
        }

        parent::tearDown();
    }

    protected function setUp(): void
    {
        $this->rootGuard = new RetainedRootGuard();
        parent::setUp();
        $this->languages = new PdoLanguageRepository($this->pdo);
        $this->settings = new PdoLanguageSettingsRepository($this->pdo);
        $this->service = new LanguageManagementService($this->languages, $this->settings);
    }

    /** @return array<string, array{string}> */
    public static function sortCapacityModes(): array
    {
        return ['non-strict' => [''], 'strict' => ['STRICT_ALL_TABLES']];
    }

    /** @return array<string, array{string, string}> */
    public static function exhaustedSortOperations(): array
    {
        $cases = [];
        foreach (self::sortCapacityModes() as $mode => [$sqlMode]) {
            foreach (['next position', 'create', 'first settings'] as $operation) {
                $cases[$mode . ' ' . $operation] = [$sqlMode, $operation];
            }
        }
        return $cases;
    }

    #[DataProvider('exhaustedSortOperations')]
    public function test_exhausted_sort_capacity_refuses_next_position_and_service_writes(string $sqlMode, string $operation): void
    {
        $this->pdo->exec('SET SESSION sql_mode = ' . $this->pdo->quote($sqlMode));
        $last = $this->addLanguage('Last', 'la');
        $this->addSettings($last, sortOrder: 2147483647);
        $bare = $this->addLanguage('Bare', 'ba');

        $operations = [
            'next position' => fn() => $this->settings->getNextSortOrder(),
            'create' => fn() => $this->service->createLanguage(new CreateLanguageCommand('New', 'ne', TextDirectionEnum::Ltr, null)),
            'first settings' => fn() => $this->service->updateLanguageSettings(new UpdateLanguageSettingsCommand($bare, TextDirectionEnum::Rtl, 'b.svg')),
        ];
        try {
            $operations[$operation]();
            self::fail($operation . ': expected LanguageStorageException before any write');
        } catch (LanguageStorageException $failure) {
            if (PHP_INT_SIZE === 8) {
                self::assertNull($failure->getPrevious(), 'capacity exhaustion is not a driver failure');
            } else {
                self::assertInstanceOf(\Maatify\PhpPersistence\Ordering\Exception\OrderingExecutionException::class, $failure->getPrevious());
            }
        }
        self::assertSame(2, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'));
        self::assertSame([$last => 2147483647], $this->sortPositions());
        self::assertNull($this->settings->getByLanguageId($bare));
        self::assertFalse($this->pdo->inTransaction());

        $this->service->updateLanguageSettings(new UpdateLanguageSettingsCommand($last, TextDirectionEnum::Rtl, 'last.svg'));
        $settings = $this->settings->getByLanguageId($last);
        self::assertNotNull($settings);
        self::assertSame([2147483647, TextDirectionEnum::Rtl, 'last.svg'], [$settings->sortOrder, $settings->direction, $settings->icon]);
    }

    #[DataProvider('sortCapacityModes')]
    public function test_last_representable_next_position_is_stored_without_clipping(string $sqlMode): void
    {
        $this->pdo->exec('SET SESSION sql_mode = ' . $this->pdo->quote($sqlMode));
        $last = $this->addLanguage('Last', 'la');
        $this->addSettings($last, sortOrder: 2147483646);
        self::assertSame(2147483647, $this->settings->getNextSortOrder());
        $created = $this->service->createLanguage(new CreateLanguageCommand('New', 'ne', TextDirectionEnum::Ltr, null));
        self::assertSame(2147483647, $this->settings->getByLanguageId($created)?->sortOrder);
    }

    /** @return array<string, array{bool}> */
    public static function insertIdentityTransactions(): array
    {
        return ['autocommit' => [false], 'caller-owned transaction' => [true]];
    }

    #[DataProvider('insertIdentityTransactions')]
    public function test_create_above_signed_int_preserves_the_old_identity_and_settings(bool $callerTransaction): void
    {
        $this->pdo->exec("INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (2147483647, 'Old', 'ol', 1)");
        $this->addSettings(2147483647, 'ltr', 'old.svg', 7);
        $this->pdo->exec('ALTER TABLE maa_language_core_languages AUTO_INCREMENT = 2147483648');
        if ($callerTransaction) {
            $this->pdo->beginTransaction();
        }

        try {
            if (PHP_INT_SIZE === 8) {
                $id = $this->service->createLanguage(new CreateLanguageCommand('New', 'ne', TextDirectionEnum::Rtl, 'new.svg'));
                self::assertSame('2147483648', (string) $id);
                $settings = $this->settings->getByLanguageId($id);
                self::assertNotNull($settings);
                self::assertSame([TextDirectionEnum::Rtl, 'new.svg', 8], [$settings->direction, $settings->icon, $settings->sortOrder]);
            } else {
                try {
                    $this->service->createLanguage(new CreateLanguageCommand('New', 'ne', TextDirectionEnum::Rtl, 'new.svg'));
                    self::fail('Expected post-insert identity rejection on 32-bit PHP');
                } catch (LanguageStorageException $failure) {
                    self::assertNull($failure->getPrevious());
                }
                self::assertSame(1, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings'));
                self::assertSame(0, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings WHERE language_id = 2147483648'));
            }

            // Do not cast this identity through the test helper: the 32-bit failure leaves the INSERT in place.
            $storedId = IntegrationDatabase::scalar($this->pdo, "SELECT id FROM maa_language_core_languages WHERE code = 'ne'");
            if (!is_int($storedId) && !is_string($storedId)) {
                self::fail('Expected an integer or decimal-string identity from PDO');
            }
            self::assertSame('2147483648', (string) $storedId);
            $old = $this->settings->getByLanguageId(2147483647);
            self::assertNotNull($old);
            self::assertSame([TextDirectionEnum::Ltr, 'old.svg', 7], [$old->direction, $old->icon, $old->sortOrder]);
            self::assertSame($callerTransaction, $this->pdo->inTransaction());
        } finally {
            if ($callerTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }

        self::assertSame($callerTransaction ? 0 : 1, IntegrationDatabase::integer($this->pdo, "SELECT COUNT(*) FROM maa_language_core_languages WHERE code = 'ne'"));
        if ($callerTransaction) {
            self::assertSame(1, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings'));
        }
    }

    // ── createLanguage ──

    public function test_create_writes_the_language_and_its_settings_at_the_first_position(): void
    {
        $id = $this->service->createLanguage(new CreateLanguageCommand('Arabic', 'ar', TextDirectionEnum::Rtl, 'flags/ar.svg'));

        $language = $this->languages->getById($id);
        self::assertNotNull($language);
        self::assertSame(['Arabic', 'ar', true, null], [$language->name, $language->code, $language->isActive, $language->fallbackLanguageId]);
        $settings = $this->settings->getByLanguageId($id);
        self::assertNotNull($settings);
        self::assertSame([TextDirectionEnum::Rtl, 'flags/ar.svg', 1], [$settings->direction, $settings->icon, $settings->sortOrder]);
        self::assertFalse($this->pdo->inTransaction(), 'the service opens no transaction');
    }

    public function test_create_appends_each_new_language_after_the_last_position_even_with_gaps(): void
    {
        $existing = $this->addLanguage('Existing', 'zz');
        $this->addSettings($existing, 'ltr', null, 40);

        $first = $this->service->createLanguage(new CreateLanguageCommand('One', 'o1', TextDirectionEnum::Ltr, null));
        $second = $this->service->createLanguage(new CreateLanguageCommand('Two', 'o2', TextDirectionEnum::Ltr, null));

        self::assertSame([$existing => 40, $first => 41, $second => 42], $this->sortPositions());
    }

    public function test_create_stores_the_code_and_name_exactly_as_supplied_and_honours_an_inactive_flag_and_a_fallback(): void
    {
        $base = $this->service->createLanguage(new CreateLanguageCommand('Spanish', 'es', TextDirectionEnum::Ltr, null));
        $id = $this->service->createLanguage(new CreateLanguageCommand('Español (MX)', 'es-MX', TextDirectionEnum::Ltr, null, false, $base));

        $language = $this->languages->getById($id);
        self::assertNotNull($language);
        self::assertSame(['Español (MX)', 'es-MX', false, $base], [$language->name, $language->code, $language->isActive, $language->fallbackLanguageId]);
        $settings = $this->settings->getByLanguageId($id);
        self::assertNotNull($settings);
        self::assertNull($settings->icon);
    }

    public function test_create_refuses_a_taken_code_and_writes_nothing(): void
    {
        $this->service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr, null));

        $this->expectException(LanguageAlreadyExistsException::class);
        try {
            $this->service->createLanguage(new CreateLanguageCommand('Other English', 'en', TextDirectionEnum::Ltr, null));
        } finally {
            self::assertSame(1, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'));
            self::assertSame(1, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings'));
        }
    }

    public function test_create_matches_the_code_with_the_column_collation_so_another_case_is_a_taken_code(): void
    {
        $this->service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr, null));

        $this->expectException(LanguageAlreadyExistsException::class);

        $this->service->createLanguage(new CreateLanguageCommand('English upper', 'EN', TextDirectionEnum::Ltr, null));
    }

    public function test_create_has_no_registry_maximum_and_adds_the_101st_language_with_its_settings(): void
    {
        for ($i = 1; $i <= 100; $i++) {
            $this->addLanguage('Language ' . $i, 'l' . $i);
        }
        self::assertSame(100, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'));

        $id = $this->service->createLanguage(new CreateLanguageCommand('The 101st', 'over', TextDirectionEnum::Ltr, null));

        self::assertSame(101, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'));
        self::assertSame(1, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings WHERE language_id = ' . $id));
        self::assertSame($id, $this->languages->getByCode('over')?->id);
    }

    public function test_create_refuses_a_missing_fallback_language_and_writes_nothing(): void
    {
        try {
            $this->service->createLanguage(new CreateLanguageCommand('Orphan', 'or', TextDirectionEnum::Ltr, null, true, 999));
            self::fail('Expected LanguageNotFoundException.');
        } catch (LanguageNotFoundException) {
            self::assertSame(0, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'));
        }
    }

    // ── setLanguageActive ──

    public function test_set_active_switches_the_flag_both_ways_and_touches_nothing_else(): void
    {
        $id = $this->service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr, null));

        $this->service->setLanguageActive($id, false);
        self::assertFalse($this->stored($id)->isActive);
        $this->service->setLanguageActive($id, false);
        self::assertFalse($this->stored($id)->isActive, 'setting the same value is not an error');
        $this->service->setLanguageActive($id, true);
        self::assertTrue($this->stored($id)->isActive);
        self::assertSame('en', $this->stored($id)->code);
    }

    /** @return array<string, array{int}> */
    public static function missingIds(): array
    {
        return ['zero' => [0], 'negative' => [-1], 'unknown' => [999]];
    }

    #[DataProvider('missingIds')]
    public function test_every_write_on_a_missing_language_is_a_not_found(int $id): void
    {
        $calls = [
            fn() => $this->service->setLanguageActive($id, true),
            fn() => $this->service->setFallbackLanguage($id, 1),
            fn() => $this->service->clearFallbackLanguage($id),
            fn() => $this->service->updateLanguageSortOrder($id, 1),
            fn() => $this->service->updateLanguageName($id, 'Name'),
            fn() => $this->service->updateLanguageCode($id, 'code'),
        ];

        if ($id >= 1) {
            // the settings command refuses an id below 1 when it is built, so only an unknown id reaches the service
            $calls[] = fn() => $this->service->updateLanguageSettings(new UpdateLanguageSettingsCommand($id, TextDirectionEnum::Rtl, null));
        }

        $this->addLanguage('Present', 'pr');
        $raised = 0;
        foreach ($calls as $call) {
            try {
                $call();
                self::fail('Expected LanguageNotFoundException.');
            } catch (LanguageNotFoundException) {
                $raised++;
            }
        }
        self::assertSame(count($calls), $raised, 'every write raised LanguageNotFoundException');
        self::assertSame(1, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'));
    }

    // ── updateLanguageSettings ──

    public function test_update_settings_replaces_direction_and_icon_and_keeps_the_position(): void
    {
        $id = $this->service->createLanguage(new CreateLanguageCommand('Arabic', 'ar', TextDirectionEnum::Ltr, 'old.svg'));
        $this->service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr, null));

        $this->service->updateLanguageSettings(new UpdateLanguageSettingsCommand($id, TextDirectionEnum::Rtl, 'new.svg'));

        $settings = $this->settings->getByLanguageId($id);
        self::assertNotNull($settings);
        self::assertSame([TextDirectionEnum::Rtl, 'new.svg', 1], [$settings->direction, $settings->icon, $settings->sortOrder]);

        $this->service->updateLanguageSettings(new UpdateLanguageSettingsCommand($id, TextDirectionEnum::Rtl, null));
        self::assertNull($this->settings->getByLanguageId($id)?->icon, 'a command without an icon clears the icon');
        self::assertSame(2, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings'), 'one settings row per language');
    }

    public function test_update_settings_creates_the_settings_of_a_language_that_has_none_at_the_next_position(): void
    {
        $existing = $this->addLanguage('English', 'en');
        $this->addSettings($existing, 'ltr', null, 40);
        $id = $this->addLanguage('Bare', 'ba');

        $this->service->updateLanguageSettings(new UpdateLanguageSettingsCommand($id, TextDirectionEnum::Rtl, 'bare.svg'));

        $settings = $this->settings->getByLanguageId($id);
        self::assertNotNull($settings);
        self::assertSame([TextDirectionEnum::Rtl, 'bare.svg', 41], [$settings->direction, $settings->icon, $settings->sortOrder], 'a new settings row joins the end of the sequence, never position 0');
        self::assertSame(40, $this->settings->getByLanguageId($existing)?->sortOrder, 'the other positions are untouched');
    }

    public function test_update_settings_creates_the_first_settings_row_at_position_one(): void
    {
        $id = $this->addLanguage('Bare', 'ba');

        $this->service->updateLanguageSettings(new UpdateLanguageSettingsCommand($id, TextDirectionEnum::Ltr, null));

        self::assertSame(1, $this->settings->getByLanguageId($id)?->sortOrder);
    }

    public function test_update_settings_of_an_unknown_language_creates_no_settings_row(): void
    {
        try {
            $this->service->updateLanguageSettings(new UpdateLanguageSettingsCommand(9999, TextDirectionEnum::Ltr, null));
            self::fail('Expected LanguageNotFoundException.');
        } catch (LanguageNotFoundException) {
            self::assertSame(0, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings'));
        }
    }

    // ── fallback ──

    public function test_set_and_clear_fallback_link_and_unlink_two_languages(): void
    {
        $base = $this->addLanguage('Arabic', 'ar');
        $regional = $this->addLanguage('Arabic (EG)', 'ar-EG');

        $this->service->setFallbackLanguage($regional, $base);
        self::assertSame($base, $this->stored($regional)->fallbackLanguageId);

        $this->service->clearFallbackLanguage($regional);
        self::assertNull($this->stored($regional)->fallbackLanguageId);
        $this->service->clearFallbackLanguage($regional);
        self::assertNull($this->stored($regional)->fallbackLanguageId, 'clearing a clear link is not an error');
    }

    public function test_a_fallback_link_may_point_to_an_inactive_language_and_deactivating_a_language_keeps_the_links_to_it(): void
    {
        $base = $this->addLanguage('Arabic', 'ar');
        $regional = $this->addLanguage('Arabic (EG)', 'ar-EG');
        $other = $this->addLanguage('Arabic (SA)', 'ar-SA');
        $this->service->setFallbackLanguage($other, $base);

        $this->service->setLanguageActive($other, false);
        self::assertSame($base, $this->stored($other)->fallbackLanguageId, 'deactivating a language keeps the link it holds');

        $this->service->setFallbackLanguage($regional, $other);
        self::assertSame($other, $this->stored($regional)->fallbackLanguageId, 'a link to an already inactive language is accepted');

        $this->service->setLanguageActive($base, false);
        self::assertSame($other, $this->stored($regional)->fallbackLanguageId, 'deactivating the target does not touch the links that point at it');
        self::assertSame($base, $this->stored($other)->fallbackLanguageId);
        self::assertFalse($this->stored($base)->isActive);
    }

    public function test_a_language_cannot_be_its_own_fallback_and_nothing_changes(): void
    {
        $id = $this->addLanguage('English', 'en');

        $this->expectException(LanguageInvalidFallbackException::class);
        try {
            $this->service->setFallbackLanguage($id, $id);
        } finally {
            self::assertNull($this->stored($id)->fallbackLanguageId);
        }
    }

    public function test_a_link_that_closes_a_fallback_cycle_is_refused_and_nothing_changes(): void
    {
        $a = $this->addLanguage('A', 'a');
        $b = $this->addLanguage('B', 'b');
        $c = $this->addLanguage('C', 'c');
        $this->service->setFallbackLanguage($c, $b);
        $this->service->setFallbackLanguage($b, $a);

        foreach ([[$a, $b], [$a, $c]] as [$language, $fallback]) {
            try {
                $this->service->setFallbackLanguage($language, $fallback);
                self::fail('Expected LanguageInvalidFallbackException.');
            } catch (LanguageInvalidFallbackException) {
                self::assertNull($this->stored($a)->fallbackLanguageId, 'the refused link was not written');
            }
        }
        self::assertSame($a, $this->stored($b)->fallbackLanguageId);
        self::assertSame($b, $this->stored($c)->fallbackLanguageId);
    }

    public function test_relinking_inside_a_chain_without_closing_it_is_accepted(): void
    {
        $a = $this->addLanguage('A', 'a');
        $b = $this->addLanguage('B', 'b');
        $c = $this->addLanguage('C', 'c');
        $this->service->setFallbackLanguage($c, $b);
        $this->service->setFallbackLanguage($b, $a);

        $this->service->setFallbackLanguage($c, $a);
        self::assertSame($a, $this->stored($c)->fallbackLanguageId);

        $this->service->clearFallbackLanguage($b);
        $this->service->setFallbackLanguage($a, $b);
        self::assertSame($b, $this->stored($a)->fallbackLanguageId, 'once the chain is open the reverse link is no cycle');
    }

    /** @return iterable<string, array{string}> */
    public static function isolationLevels(): iterable
    {
        yield 'repeatable read' => ['REPEATABLE READ'];
        yield 'read committed' => ['READ COMMITTED'];
    }

    /**
     * The ring C to A to B to D to C: A to B and D to C are stored; the first connection adds C to A and the second B to D,
     * each on rows and parents the other does not touch, so no foreign-key lock hides the race: only the guarded
     * operation keeps both from passing.
     */
    #[DataProvider('isolationLevels')]
    public function test_two_connections_cannot_close_a_fallback_cycle_between_them_while_the_first_link_is_uncommitted(string $isolation): void
    {
        $a = $this->addLanguage('A', 'a');
        $b = $this->addLanguage('B', 'b');
        $c = $this->addLanguage('C', 'c');
        $d = $this->addLanguage('D', 'd');
        $this->service->setFallbackLanguage($a, $b);
        $this->service->setFallbackLanguage($d, $c);
        $other = IntegrationDatabase::another();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $other->exec('SET SESSION TRANSACTION ISOLATION LEVEL ' . $isolation);
        // The Host's root runs on its OWN workload connection, never on the fixture PDO that the inherited teardown uses for
        // DROP and the residue check: an unexpected stop can then never hand a stopped workload PDO to that teardown.
        $workload = IntegrationDatabase::another();
        $workload->exec('SET SESSION TRANSACTION ISOLATION LEVEL ' . $isolation);
        $this->rootGuard->register($workload);
        // The competitor is intentionally failed and retired: it belongs to the same teardown decision, so an exceptional
        // path can never skip its disposal and confirmation before the destructive cleanup.
        $this->rootGuard->register($other);
        $otherService = new LanguageManagementService(new PdoLanguageRepository($other), new PdoLanguageSettingsRepository($other));
        $failedConnection = $other;
        $failedService = $otherService;
        $failedSession = IntegrationDatabase::integer($other, 'SELECT CONNECTION_ID()');
        // The closure of the root must not keep the failed connection alive.
        $held = new \ArrayObject([$otherService, $failedConnection]);

        // The first link is uncommitted inside the Host's root (the approved Professional composition).
        // The first (root) service is the Professional composition: the SAME exact owner's hostWork is its trusted-work
        // boundary, so its existence pre-reads are trusted work. The competitor stays the ordinary Basic service.
        $owner = LanguageCoreMatchedMutations::for($workload)->owner();
        $professional = new LanguageManagementService(new PdoLanguageRepository($workload), new PdoLanguageSettingsRepository($workload), static fn(callable $work): mixed => $owner->hostWork($work));
        $root = $owner->newTransaction();
        $this->rootGuard->run($root, function () use ($a, $c, $b, $d, $held, $professional): void {
            [$otherService, $failedConnection] = $held->getArrayCopy();
            self::assertInstanceOf(LanguageManagementService::class, $otherService);
            self::assertInstanceOf(PDO::class, $failedConnection);
            $professional->setFallbackLanguage($c, $a);

            $failure = null;
            try {
                $otherService->setFallbackLanguage($b, $d);
            } catch (\Throwable $caught) {
                $failure = $caught;
            }
            self::assertInstanceOf(\PDOException::class, $failure, 'The second link must wait for the first one, not close the ring.');
            self::assertSame(1205, IntegrationDatabase::driverCode($failure), 'lock wait timeout on a row of the chain');
            // The trusted work that failed stopped the resource: nothing is released on it, so the named lock stays held
            // by the stopped connection until the Host disposes of it.
            self::assertTrue(LanguageCoreMatchedMutations::for($failedConnection)->isRetired());
            self::assertSame(0, $this->isFreeFallbackLock(), 'the stopped connection still holds the named lock; nothing blind released it');
            unset($otherService, $failedConnection, $failure, $caught);
        });
        $held->exchangeArray([]);
        // The root's own receipt: the connection is handed back (committed, host action None) before any further use.
        $handback = $root->settlement();
        self::assertSame(TransactionAttemptHostActionEnum::None, $handback?->hostAction, 'the root must hand the connection back before it is used again');
        self::assertSame(TransactionAttemptTransactionOutcomeEnum::Committed, $handback->transactionOutcome);

        // The 1205 failure stopped the second connection. The Host disposes of it through its real owner (here the server
        // session is ended, which releases its named lock) and performs a new call on a fresh connection, not a retry.
        unset($failedService, $failedConnection, $otherService, $other, $root);
        $terminator = IntegrationDatabase::another();
        try {
            $terminator->exec('KILL ' . $failedSession);
        } catch (\PDOException $gone) {
            // Some runtimes free the stopped session as soon as the Host lets go of it (1094: unknown thread id); the
            // session is then already disposed of and the named lock is released with it.
            self::assertSame(1094, IntegrationDatabase::driverCode($gone));
        }
        unset($terminator);
        for ($i = 0; $i < 50 && $this->isFreeFallbackLock() !== 1; ++$i) {
            usleep(100_000);
        }
        self::assertSame(1, $this->isFreeFallbackLock(), 'disposing of the stopped connection released the named lock');
        $recovered = IntegrationDatabase::another();
        $recovered->exec('SET SESSION TRANSACTION ISOLATION LEVEL ' . $isolation);
        $recoveredService = new LanguageManagementService(new PdoLanguageRepository($recovered), new PdoLanguageSettingsRepository($recovered));

        try {
            $recoveredService->setFallbackLanguage($b, $d);
            self::fail('Expected LanguageInvalidFallbackException.');
        } catch (LanguageInvalidFallbackException) {
            self::assertSame($a, $this->stored($c)->fallbackLanguageId);
            self::assertNull($this->stored($b)->fallbackLanguageId, 'the new call on a fresh connection was refused and not written');
        }
    }

    public function test_a_fallback_change_waits_for_the_fallback_lock_of_another_connection_and_fails_when_it_is_not_released(): void
    {
        $a = $this->addLanguage('A', 'a');
        $b = $this->addLanguage('B', 'b');
        $other = IntegrationDatabase::another();
        $this->rootGuard->register($other);
        $name = "CONCAT('maatify_language_core_fallback:', MD5(COALESCE(DATABASE(), '')))";
        self::assertSame(1, IntegrationDatabase::integer($other, 'SELECT GET_LOCK(' . $name . ', 0)'));
        // The failing operation runs on its own accounted workload connection, never on the fixture connection.
        $failing = IntegrationDatabase::another();
        $this->rootGuard->register($failing);
        $failedSession = IntegrationDatabase::integer($failing, 'SELECT CONNECTION_ID()');
        $failingService = new LanguageManagementService(new PdoLanguageRepository($failing), new PdoLanguageSettingsRepository($failing));

        $failure = null;
        try {
            $failingService->setFallbackLanguage($a, $b);
        } catch (\Throwable $caught) {
            $failure = $caught;
        }
        self::assertSame(1, IntegrationDatabase::integer($other, 'SELECT RELEASE_LOCK(' . $name . ')'), 'the competing holder releases its own lock');
        self::assertInstanceOf(LanguageStorageException::class, $failure, 'The change must not run while another connection holds the fallback lock.');
        self::assertSame('Language storage operation failed (fallback lock).', $failure->getMessage());
        // No acquisition was proven, so no release was attempted; the observer still proves the failed connection
        // holds no named lock while it is open (nothing is sent on it).
        $this->assertFallbackLockFreeFromIndependentConnection($failedSession, 'the timed-out connection holds no fallback lock while still open');

        self::assertNull($this->stored($a)->fallbackLanguageId, 'nothing was written');
        $fresh = IntegrationDatabase::another();
        $this->rootGuard->register($fresh);
        (new LanguageManagementService(new PdoLanguageRepository($fresh), new PdoLanguageSettingsRepository($fresh)))->setFallbackLanguage($a, $b);
        self::assertSame($b, $this->stored($a)->fallbackLanguageId);
        $this->assertFallbackLockFreeFromIndependentConnection(IntegrationDatabase::integer($fresh, 'SELECT CONNECTION_ID()'), 'the new call on a fresh connection released its lock');
    }

    public function test_a_missing_fallback_language_is_a_not_found_and_nothing_changes(): void
    {
        $id = $this->addLanguage('English', 'en');

        try {
            $this->service->setFallbackLanguage($id, 999);
            self::fail('Expected LanguageNotFoundException.');
        } catch (LanguageNotFoundException) {
            self::assertNull($this->stored($id)->fallbackLanguageId);
        }
        // This refusal happens before GET_LOCK, so there is no uncertain guarded operation and no release to prove;
        // the same connection may continue. It is not evidence about the fallback lock lifecycle.
        $other = $this->addLanguage('French', 'fr');
        $this->service->setFallbackLanguage($id, $other);
        self::assertSame($other, $this->stored($id)->fallbackLanguageId, 'the same connection can still work after the pre-acquisition refusal');
    }

    // ── updateLanguageSortOrder ──

    public function test_sort_order_moves_a_language_up_and_shifts_the_ones_it_passes(): void
    {
        [$a, $b, $c, $d] = $this->fourLanguagesAtPositions123And4();

        $this->service->updateLanguageSortOrder($d, 2);

        self::assertSame([$a => 1, $d => 2, $b => 3, $c => 4], $this->sortPositions());
    }

    public function test_sort_order_moves_a_language_down_and_shifts_the_ones_it_passes(): void
    {
        [$a, $b, $c, $d] = $this->fourLanguagesAtPositions123And4();

        $this->service->updateLanguageSortOrder($a, 3);

        self::assertSame([$b => 1, $c => 2, $a => 3, $d => 4], $this->sortPositions());
    }

    public function test_sort_order_beyond_the_last_position_is_limited_to_the_last(): void
    {
        [$a, $b, $c, $d] = $this->fourLanguagesAtPositions123And4();

        $this->service->updateLanguageSortOrder($a, 1000);

        self::assertSame([$b => 1, $c => 2, $d => 3, $a => 4], $this->sortPositions());
    }

    public function test_sort_order_to_the_current_position_changes_nothing(): void
    {
        [$a, $b, $c, $d] = $this->fourLanguagesAtPositions123And4();

        $this->service->updateLanguageSortOrder($c, 3);

        self::assertSame([$a => 1, $b => 2, $c => 3, $d => 4], $this->sortPositions());
    }

    public function test_sort_order_below_one_is_an_invalid_argument_before_any_write(): void
    {
        [$a] = $this->fourLanguagesAtPositions123And4();

        $this->expectException(LanguageCoreInvalidArgumentException::class);
        try {
            $this->service->updateLanguageSortOrder($a, 0);
        } finally {
            self::assertSame(1, $this->sortPositions()[$a]);
        }
    }

    public function test_sort_order_of_a_language_without_a_settings_row_is_a_not_found(): void
    {
        $bare = $this->addLanguage('Bare', 'ba');

        $this->expectException(LanguageNotFoundException::class);

        $this->service->updateLanguageSortOrder($bare, 1);
    }

    public function test_sort_order_runs_in_its_own_transaction_when_the_caller_has_none(): void
    {
        [$a, $b] = $this->fourLanguagesAtPositions123And4();

        $this->service->updateLanguageSortOrder($b, 1);

        self::assertFalse($this->pdo->inTransaction(), 'the move committed its own transaction and left none open');
        self::assertSame(1, $this->sortPositions()[$b]);
        self::assertSame(2, $this->sortPositions()[$a]);
    }

    public function test_sort_order_joins_the_callers_transaction_and_follows_its_commit_or_rollback(): void
    {
        [$a, $b, $c, $d] = $this->fourLanguagesAtPositions123And4();

        $this->pdo->beginTransaction();
        $this->service->updateLanguageSortOrder($d, 1);
        self::assertTrue($this->pdo->inTransaction(), 'the move did not end the caller\'s transaction');
        self::assertSame([$d => 1, $a => 2, $b => 3, $c => 4], $this->sortPositions());
        $this->pdo->rollBack();

        self::assertSame([$a => 1, $b => 2, $c => 3, $d => 4], $this->sortPositions(), 'a rollback by the caller undoes the move');

        $this->pdo->beginTransaction();
        $this->service->updateLanguageSortOrder($d, 1);
        $this->pdo->commit();

        self::assertSame([$d => 1, $a => 2, $b => 3, $c => 4], $this->sortPositions(), 'a commit by the caller keeps the move');
    }

    // ── updateLanguageName ──

    public function test_update_name_changes_only_the_name_and_accepts_the_column_length(): void
    {
        $id = $this->addLanguage('Old', 'ol');

        $this->service->updateLanguageName($id, str_repeat('ع', 64));

        $language = $this->languages->getById($id);
        self::assertNotNull($language);
        self::assertSame([str_repeat('ع', 64), 'ol'], [$language->name, $language->code], '64 multibyte characters fit the 64-character column');
    }

    /** @return array<string, array{string}> */
    public static function invalidNames(): array
    {
        return ['empty' => [''], 'blank' => ['   '], 'tab and newline' => ["\t\n"], 'one over the limit' => [str_repeat('n', 65)], 'not valid UTF-8' => ["\xFF\xFE"]];
    }

    #[DataProvider('invalidNames')]
    public function test_update_name_refuses_a_blank_or_too_long_name_and_keeps_the_old_one(string $name): void
    {
        $id = $this->addLanguage('Keep', 'kp');

        $this->expectException(LanguageCoreInvalidArgumentException::class);
        try {
            $this->service->updateLanguageName($id, $name);
        } finally {
            self::assertSame('Keep', $this->stored($id)->name);
        }
    }

    // ── updateLanguageCode ──

    public function test_update_code_stores_the_code_exactly_as_supplied(): void
    {
        $id = $this->addLanguage('English', 'en');

        $this->service->updateLanguageCode($id, 'en-GB');
        self::assertSame('en-GB', $this->stored($id)->code);

        $this->service->updateLanguageCode($id, 'EN-gb');
        self::assertSame('EN-gb', $this->stored($id)->code, 'a change of case only is a change, stored verbatim');

        $this->service->updateLanguageCode($id, 'EN-gb');
        self::assertSame('EN-gb', $this->stored($id)->code, 'the language\'s own code is not a duplicate');
    }

    public function test_update_code_refuses_a_code_another_language_owns_in_any_case(): void
    {
        $this->addLanguage('English', 'en');
        $other = $this->addLanguage('French', 'fr');

        try {
            $this->service->updateLanguageCode($other, 'EN');
            self::fail('Expected LanguageAlreadyExistsException.');
        } catch (LanguageAlreadyExistsException) {
            self::assertSame('fr', $this->stored($other)->code);
        }
    }

    /** @return array<string, array{string}> */
    public static function invalidCodes(): array
    {
        return ['empty' => [''], 'blank' => ['  '], 'leading space' => [' en'], 'trailing space' => ['en '], 'one over the limit' => [str_repeat('c', 17)], 'not valid UTF-8' => ["e\xC3"], 'underscore' => ['en_US'], 'inner newline' => ["e\nn"], 'markup' => ['<b>x</b>']];
    }

    #[DataProvider('invalidCodes')]
    public function test_update_code_refuses_an_unusable_code_and_keeps_the_old_one(string $code): void
    {
        $id = $this->addLanguage('English', 'en');

        $this->expectException(LanguageCoreInvalidArgumentException::class);
        try {
            $this->service->updateLanguageCode($id, $code);
        } finally {
            self::assertSame('en', $this->stored($id)->code);
        }
    }

    public function test_update_code_accepts_the_column_length(): void
    {
        $id = $this->addLanguage('English', 'en');

        $this->service->updateLanguageCode($id, str_repeat('c', 16));

        self::assertSame(str_repeat('c', 16), $this->stored($id)->code);
    }

    /**
     * Observe the named lock from a second connection while the connection used by the failed operation is still
     * alive, so the proof cannot be an artefact of disconnecting it. The observer is then discarded.
     */
    private function isFreeFallbackLock(): int
    {
        $name = "CONCAT('maatify_language_core_fallback:', MD5(COALESCE(DATABASE(), '')))";
        $observer = IntegrationDatabase::another();

        return IntegrationDatabase::integer($observer, 'SELECT IS_FREE_LOCK(' . $name . ')');
    }

    /** The session identity is known beforehand; nothing is sent on the operation connection (it may be retired). */
    private function assertFallbackLockFreeFromIndependentConnection(int $workSession, string $message): void
    {
        $name = "CONCAT('maatify_language_core_fallback:', MD5(COALESCE(DATABASE(), '')))";
        $observer = IntegrationDatabase::another();
        try {
            self::assertSame(1, IntegrationDatabase::integer($observer, 'SELECT COUNT(*) FROM information_schema.processlist WHERE id = ' . $workSession), 'the operation session is still open during the observation');
            self::assertSame(1, IntegrationDatabase::integer($observer, 'SELECT IS_FREE_LOCK(' . $name . ')'), $message);
        } finally {
            unset($observer);
        }
    }

    private function stored(int $id): LanguageDTO
    {
        $language = $this->languages->getById($id);
        self::assertNotNull($language, 'language ' . $id . ' must exist');

        return $language;
    }

    /**
     * @return array{int, int, int, int} four languages with settings at positions 1, 2, 3 and 4
     */
    private function fourLanguagesAtPositions123And4(): array
    {
        $ids = [];
        foreach ([['A', 'la'], ['B', 'lb'], ['C', 'lc'], ['D', 'ld']] as [$name, $code]) {
            $ids[] = $this->service->createLanguage(new CreateLanguageCommand($name, $code, TextDirectionEnum::Ltr, null));
        }
        self::assertSame([$ids[0] => 1, $ids[1] => 2, $ids[2] => 3, $ids[3] => 4], $this->sortPositions());

        return [$ids[0], $ids[1], $ids[2], $ids[3]];
    }
}
