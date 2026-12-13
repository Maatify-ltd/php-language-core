<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use Maatify\LanguageCore\Tests\Integration\Support\IntegrationDatabase;
use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

/** Stored unsigned identities must not be clipped into a different language, regardless of sql_mode. */
final class UnsignedStoredIdentityIntegrationTest extends MariaDbTestCase
{
    /** @return array<string, array{string, int}> */
    public static function invalidStoredIds(): array
    {
        $cases = [];
        foreach (['non-strict' => '', 'strict' => 'STRICT_ALL_TABLES'] as $mode => $sqlMode) {
            $cases[$mode . ' below zero'] = [$sqlMode, -1];
            if (PHP_INT_SIZE === 8) {
                $cases[$mode . ' above unsigned INT'] = [$sqlMode, (int) '4294967296'];
            }
        }
        return $cases;
    }

    /** @return array<string, array{string, int, bool}> */
    public static function invalidUpsertIds(): array
    {
        $cases = [];
        foreach (self::invalidStoredIds() as $name => [$mode, $id]) {
            foreach ([false, true] as $existing) {
                $cases[$name . ($existing ? ' existing settings' : ' absent settings')] = [$mode, $id, $existing];
            }
        }
        return $cases;
    }

    private function mode(string $sqlMode): void
    {
        $this->pdo->exec('SET SESSION sql_mode = ' . $this->pdo->quote($sqlMode));
    }

    /** Proves that id zero is stored literally; the special mode is used for fixture setup only. */
    private function seedZero(): void
    {
        $this->mode('STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO');
        $this->pdo->exec("INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (0, 'Zero', 'ze', 1)");
        self::assertSame('0', (string) $this->scalarValue('SELECT id FROM maa_language_core_languages WHERE id = 0'));
    }

    private function seedMaximum(): int
    {
        self::assertSame(8, PHP_INT_SIZE, 'The full SQL maximum fixture requires a representable PHP int');
        $this->pdo->exec("INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (4294967295, 'Maximum', 'mx', 1)");
        return (int) '4294967295';
    }

    /** @return int|string */
    private function scalarValue(string $sql): int|string
    {
        $value = IntegrationDatabase::scalar($this->pdo, $sql);
        if (!is_int($value) && !is_string($value)) {
            self::fail('Expected an integer or decimal string from PDO');
        }
        return $value;
    }

    #[DataProvider('invalidUpsertIds')]
    public function test_upsert_refuses_out_of_range_identity_without_mutating_or_creating_settings(string $mode, int $requested, bool $existing): void
    {
        if ($requested < 0) {
            $this->seedZero();
            $stored = 0;
        } else {
            $stored = $this->seedMaximum();
        }
        if ($existing) {
            $this->addSettings($stored, 'ltr', 'old.svg', 7);
        }
        $this->mode($mode);
        $settings = new PdoLanguageSettingsRepository($this->pdo);

        try {
            $matched = $settings->upsert($requested, TextDirectionEnum::Rtl, 'new.svg');
        } catch (LanguageCoreInvalidArgumentException $failure) {
            self::assertStringContainsString('language_id', $failure->getMessage());
            self::assertSame($existing ? 1 : 0, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings'));
            if ($existing) {
                // A zero-id fixture is legal SQL storage but is outside the mapper's positive-id read contract.
                self::assertSame(['ltr', 'old.svg', 7], [
                    $this->scalarValue('SELECT direction FROM maa_language_core_language_settings'),
                    $this->scalarValue('SELECT icon FROM maa_language_core_language_settings'),
                    IntegrationDatabase::integer($this->pdo, 'SELECT sort_order FROM maa_language_core_language_settings'),
                ]);
            }
            return;
        } catch (PDOException $failure) {
            self::fail('Expected pre-SQL range rejection; driver=' . IntegrationDatabase::driverCode($failure));
        }

        self::fail(sprintf(
            'Range not rejected: matched=%s requested=%d stored_language_id=%s direction=%s icon=%s',
            $matched ? 'true' : 'false',
            $requested,
            $this->scalarValue('SELECT language_id FROM maa_language_core_language_settings'),
            $this->scalarValue('SELECT direction FROM maa_language_core_language_settings'),
            $this->scalarValue('SELECT icon FROM maa_language_core_language_settings'),
        ));
    }

    #[DataProvider('invalidStoredIds')]
    public function test_fallback_link_refuses_out_of_range_identity_and_keeps_the_link_null_and_lock_free(string $mode, int $requested): void
    {
        if ($requested < 0) {
            $this->seedZero();
            $target = $this->addLanguage('Target', 'ta');
        } else {
            $target = $this->seedMaximum();
        }
        $this->mode($mode);
        try {
            $matched = (new PdoLanguageRepository($this->pdo))->linkFallbackUnlessCycle($target, $requested);
        } catch (LanguageCoreInvalidArgumentException $failure) {
            self::assertStringContainsString('fallback_language_id', $failure->getMessage());
            self::assertNull(IntegrationDatabase::scalar($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $target));
            self::assertSame(1, IntegrationDatabase::integer($this->pdo, "SELECT IS_FREE_LOCK(CONCAT('maatify_language_core_fallback:', MD5(COALESCE(DATABASE(), ''))))"));
            return;
        } catch (PDOException $failure) {
            self::fail('Expected pre-SQL range rejection; driver=' . IntegrationDatabase::driverCode($failure));
        }
        self::fail(sprintf(
            'Range not rejected: matched=%s requested=%d target=%d stored_fallback=%s',
            $matched ? 'true' : 'false',
            $requested,
            $target,
            $this->scalarValue('SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $target),
        ));
    }

    #[DataProvider('invalidStoredIds')]
    public function test_create_refuses_initial_fallback_outside_the_column_before_inserting(string $mode, int $requested): void
    {
        // Only id zero is seeded: AUTO_INCREMENT still has room for a legitimate new identity.
        $this->seedZero();
        $this->mode($mode);
        try {
            $id = (new PdoLanguageRepository($this->pdo))->create('New', 'ne', true, $requested);
        } catch (LanguageCoreInvalidArgumentException $failure) {
            self::assertStringContainsString('fallback_language_id', $failure->getMessage());
            self::assertSame(1, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'));
            return;
        } catch (PDOException $failure) {
            self::fail('Initial fallback reached SQL before rejection; driver=' . IntegrationDatabase::driverCode($failure));
        }
        self::fail(sprintf(
            'Initial fallback not rejected: new_id=%d requested=%d stored_fallback=%s',
            $id,
            $requested,
            $this->scalarValue("SELECT fallback_language_id FROM maa_language_core_languages WHERE code = 'ne'"),
        ));
    }
    /** @return array<string, array{string}> */
    public static function validModes(): array
    {
        return ['non-strict' => [''], 'strict' => ['STRICT_ALL_TABLES']];
    }

    #[DataProvider('validModes')]
    public function test_zero_null_valid_ids_and_the_representable_upper_boundary_keep_their_storage_contracts(string $mode): void
    {
        $this->seedZero();
        $this->mode($mode);
        $languages = new PdoLanguageRepository($this->pdo);
        $settings = new PdoLanguageSettingsRepository($this->pdo);
        $first = $languages->create('First', 'fi', true, null);
        self::assertNull(IntegrationDatabase::scalar($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $first));
        $withZero = $languages->create('Zero fallback', 'zf', true, 0);
        self::assertSame('0', (string) $this->scalarValue('SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $withZero));
        self::assertTrue($languages->linkFallbackUnlessCycle($first, 0));
        self::assertSame('0', (string) $this->scalarValue('SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $first));
        self::assertTrue($settings->upsert(0, TextDirectionEnum::Rtl, 'zero.svg'));
        self::assertTrue($settings->upsert(0, TextDirectionEnum::Rtl, 'zero.svg'), 'a valid no-op upsert still succeeds');
        self::assertSame('0', (string) $this->scalarValue('SELECT language_id FROM maa_language_core_language_settings'));

        $target = $languages->create('Target', 'ta', true, null);
        // Do not try another AUTO_INCREMENT insert after seeding the full SQL maximum.
        $largest = PHP_INT_SIZE === 8 ? (int) '4294967295' : PHP_INT_MAX;
        $this->pdo->exec("INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (" . $largest . ", 'Largest', 'lg', 1)");
        self::assertTrue($settings->upsert($largest, TextDirectionEnum::Ltr, 'largest.svg'));
        self::assertSame($largest, $settings->getByLanguageId($largest)?->languageId);
        self::assertTrue($languages->linkFallbackUnlessCycle($target, $largest));
        self::assertSame((string) $largest, (string) $this->scalarValue('SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $target));
        self::assertNull($languages->linkFallbackUnlessCycle($largest, $target), 'valid inputs still enter the existing cycle guard');
        self::assertSame(1, IntegrationDatabase::integer($this->pdo, "SELECT IS_FREE_LOCK(CONCAT('maatify_language_core_fallback:', MD5(COALESCE(DATABASE(), ''))))"));

        $missing = PHP_INT_SIZE === 8 ? (int) '4294967296' : 999;
        self::assertNull($languages->getById($missing));
        self::assertNull($settings->getByLanguageId($missing));
        self::assertFalse($settings->updateDirection($missing, TextDirectionEnum::Rtl));
        self::assertFalse($languages->setActive($missing, false));
        self::assertFalse($languages->linkFallbackUnlessCycle($missing, $largest), 'WHERE target absence is not a stored-value range error');
    }

    /**
     * The matched lookup of an EXISTING row at both ends of the unsigned INT domain (zero and the maximum), not only the
     * absent target, for the SIX single-row matched updates (name, active flag, code, direction, icon, sort position): each
     * finds the row, reports `true` and stores the value. The two fallback-link operations at zero and at the maximum are
     * covered by `test_zero_null_valid_ids_and_the_representable_upper_boundary_keep_their_storage_contracts`.
     */
    #[DataProvider('validModes')]
    public function test_the_matched_updates_find_an_existing_row_at_zero_and_at_the_maximum(string $mode): void
    {
        $this->seedZero();
        $maximum = PHP_INT_SIZE === 8 ? 4294967295 : PHP_INT_MAX;
        $this->pdo->exec('INSERT INTO maa_language_core_languages (id, name, code, is_active) VALUES (' . $maximum . ", 'Largest', 'lg', 1)");
        $this->pdo->exec('INSERT INTO maa_language_core_language_settings (language_id, direction, icon, sort_order) VALUES (0, \'ltr\', NULL, 1), (' . $maximum . ", 'ltr', NULL, 2)");
        $this->mode($mode);
        $languages = new PdoLanguageRepository($this->pdo);
        $settings = new PdoLanguageSettingsRepository($this->pdo);

        foreach ([0 => 'z', $maximum => 'm'] as $id => $tag) {
            self::assertTrue($languages->updateName($id, 'Name ' . $tag), 'updateName at ' . $id);
            self::assertTrue($languages->setActive($id, false), 'setActive at ' . $id);
            self::assertTrue($languages->updateCode($id, 'c' . $tag), 'updateCode at ' . $id);
            self::assertTrue($settings->updateDirection($id, TextDirectionEnum::Rtl), 'updateDirection at ' . $id);
            self::assertTrue($settings->updateIcon($id, $tag . '.svg'), 'updateIcon at ' . $id);
            self::assertTrue($settings->updateSortOrder($id, 9), 'updateSortOrder at ' . $id);
            self::assertSame('Name ' . $tag, IntegrationDatabase::scalar($this->pdo, 'SELECT name FROM maa_language_core_languages WHERE id = ' . $id));
            self::assertSame(0, IntegrationDatabase::integer($this->pdo, 'SELECT is_active FROM maa_language_core_languages WHERE id = ' . $id));
            self::assertSame('c' . $tag, IntegrationDatabase::scalar($this->pdo, 'SELECT code FROM maa_language_core_languages WHERE id = ' . $id));
            self::assertSame('rtl', IntegrationDatabase::scalar($this->pdo, 'SELECT direction FROM maa_language_core_language_settings WHERE language_id = ' . $id));
            self::assertSame($tag . '.svg', IntegrationDatabase::scalar($this->pdo, 'SELECT icon FROM maa_language_core_language_settings WHERE language_id = ' . $id));
            self::assertSame(9, IntegrationDatabase::integer($this->pdo, 'SELECT sort_order FROM maa_language_core_language_settings WHERE language_id = ' . $id));
        }
    }

    /** @return array<string, array{string, string}> */
    public static function missingForeignKeys(): array
    {
        $cases = [];
        foreach (self::validModes() as $name => [$mode]) {
            foreach (['create', 'upsert', 'link'] as $operation) {
                $cases[$name . ' ' . $operation] = [$mode, $operation];
            }
        }
        return $cases;
    }

    #[DataProvider('missingForeignKeys')]
    public function test_missing_foreign_key_inside_the_range_is_still_the_driver_fk_failure(string $mode, string $operation): void
    {
        $this->mode($mode);
        $target = $this->addLanguage('Target', 'ta');
        $observer = IntegrationDatabase::another();
        $languages = new PdoLanguageRepository($this->pdo);
        try {
            match ($operation) {
                'create' => $languages->create('New', 'ne', true, 42),
                'upsert' => (new PdoLanguageSettingsRepository($this->pdo))->upsert(42, TextDirectionEnum::Ltr, null),
                default => $languages->linkFallbackUnlessCycle($target, 42),
            };
            self::fail('Expected the real FK failure for a missing id inside the storage range');
        } catch (PDOException $failure) {
            self::assertSame(1452, IntegrationDatabase::driverCode($failure));
        } finally {
            // A guarded fallback failure leaves its connection uncertain even after a proven release (F03).
            $this->pdo = $observer;
            unset($languages);
        }
        self::assertSame(1, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_languages'));
        self::assertSame(0, IntegrationDatabase::integer($this->pdo, 'SELECT COUNT(*) FROM maa_language_core_language_settings'));
        self::assertNull(IntegrationDatabase::scalar($this->pdo, 'SELECT fallback_language_id FROM maa_language_core_languages WHERE id = ' . $target));
    }

}
