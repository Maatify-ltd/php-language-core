<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\PhpPersistence\Transaction\Repository\PdoTransactionRunner;
use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageAlreadyExistsException;
use Maatify\LanguageCore\Management\Command\CreateLanguageCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use Maatify\LanguageCore\Tests\Integration\Support\RecordingLanguageRepository;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Who refuses a taken code, and when (Integration, real MariaDB): the service looks the code up BEFORE any write and
 * refuses with a `LanguageAlreadyExistsException` that has no previous exception and no write attempted; only when two
 * writers pass that check together does the unique key refuse, and then the repository raises the same type WITH the
 * driver's `PDOException` as previous exception, after a rejected write. The documented order of operations is
 * "lookup by code, then write" (Package Reference, Failure Handling).
 */
final class LanguageServiceDuplicateCodeIntegrationTest extends MariaDbTestCase
{
    private RecordingLanguageRepository $languages;
    private LanguageManagementService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->languages = new RecordingLanguageRepository($this->pdo);
        $this->service = new LanguageManagementService($this->languages, new PdoLanguageSettingsRepository($this->pdo), createBoundary: fn(callable $work): mixed => (new PdoTransactionRunner($this->pdo))->run($work));
    }

    /** @return array<string, array{string}> the taken code `en` as it may be written */
    public static function takenCodeSpellings(): array
    {
        return ['same case' => ['en'], 'upper case' => ['EN'], 'mixed case' => ['En']];
    }

    #[DataProvider('takenCodeSpellings')]
    public function test_updating_to_a_code_another_language_owns_is_refused_before_any_write_without_a_previous_exception(string $spelling): void
    {
        $this->addLanguage('English', 'en');
        $other = $this->addLanguage('French', 'fr');
        $this->languages->calls = [];

        try {
            $this->service->updateLanguageCode($other, $spelling);
            self::fail('Expected LanguageAlreadyExistsException.');
        } catch (LanguageAlreadyExistsException $e) {
            self::assertNull($e->getPrevious(), 'the service refused it itself: there is no driver error behind it');
            self::assertSame(['getById', 'getByCode'], $this->languages->calls, 'the language and the code were looked up; updateCode was never called');
            self::assertSame('fr', $this->storedCode($other));
            self::assertNull(IntegrationDatabase::scalar($this->pdo, 'SELECT updated_at FROM maa_language_core_languages WHERE id = ' . $other), 'no UPDATE touched the row');
        }
    }

    public function test_updating_to_the_languages_own_code_is_not_a_conflict_and_writes(): void
    {
        $id = $this->addLanguage('English', 'en');
        $this->languages->calls = [];

        $this->service->updateLanguageCode($id, 'en');
        $this->service->updateLanguageCode($id, 'EN');

        self::assertSame(['getById', 'getByCode', 'updateCode', 'getById', 'getByCode', 'updateCode'], $this->languages->calls);
        self::assertSame('EN', $this->storedCode($id), 'the code is stored exactly as supplied');
    }

    public function test_updating_to_a_free_code_looks_it_up_and_then_writes(): void
    {
        $id = $this->addLanguage('English', 'en');
        $this->languages->calls = [];

        $this->service->updateLanguageCode($id, 'en-GB');

        self::assertSame(['getById', 'getByCode', 'updateCode'], $this->languages->calls, 'lookup first, write last');
    }

    #[DataProvider('takenCodeSpellings')]
    public function test_creating_with_a_taken_code_is_refused_before_any_write_without_a_previous_exception(string $spelling): void
    {
        $this->addLanguage('English', 'en');
        $this->languages->calls = [];

        try {
            $this->service->createLanguage(new CreateLanguageCommand('Other', $spelling, TextDirectionEnum::Ltr, null));
            self::fail('Expected LanguageAlreadyExistsException.');
        } catch (LanguageAlreadyExistsException $e) {
            self::assertNull($e->getPrevious(), 'the service refused it itself: there is no driver error behind it');
            self::assertSame(['getByCode'], $this->languages->calls, 'only the code lookup ran; no create, no fallback lookup');
            self::assertSame(1, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'));
            self::assertSame(0, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings'));
        }
    }

    public function test_creating_with_a_free_code_looks_it_up_first_and_inserts_after(): void
    {
        $this->service->createLanguage(new CreateLanguageCommand('English', 'en', TextDirectionEnum::Ltr, null));

        self::assertSame(['getByCode', 'create'], $this->languages->calls, 'the code lookup, then the insert');
    }

    public function test_when_the_lookup_is_passed_the_unique_key_refuses_with_the_driver_error_as_previous_exception(): void
    {
        $this->addLanguage('English', 'en');
        $other = $this->addLanguage('French', 'fr');
        $repository = new PdoLanguageRepository($this->pdo);

        foreach ([
            'update' => static fn() => $repository->updateCode($other, 'EN'),
            'create' => static fn() => $repository->create('Other', 'EN', true, null),
        ] as $label => $write) {
            try {
                $write();
                self::fail('Expected LanguageAlreadyExistsException on ' . $label . '.');
            } catch (LanguageAlreadyExistsException $e) {
                self::assertInstanceOf(PDOException::class, $e->getPrevious(), $label . ': the repository keeps the driver error');
                self::assertSame(1062, IntegrationDatabase::driverCode($e->getPrevious()), $label);
            }
        }
        self::assertSame('fr', $this->storedCode($other));
    }

    private function storedCode(int $id): string
    {
        $code = IntegrationDatabase::scalar($this->pdo, 'SELECT code FROM maa_language_core_languages WHERE id = ' . $id);
        self::assertIsString($code);

        return $code;
    }
}
