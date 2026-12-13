<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Repository;

use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageRepository;
use Maatify\LanguageCore\Repository\Pdo\PdoLanguageSettingsRepository;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Range checks belong to stored values, and precede every SQL operation, including named-lock acquisition. */
final class UnsignedStoredIdentityTest extends TestCase
{
    /** @return array<string, array{string, int, string}> */
    public static function invalidWrites(): array
    {
        $cases = [];
        $ids = [-1];
        if (PHP_INT_SIZE === 8) {
            $ids[] = (int) '4294967296';
            $ids[] = PHP_INT_MAX;
        }
        foreach (['upsert' => 'language_id', 'create' => 'fallback_language_id', 'link' => 'fallback_language_id'] as $operation => $field) {
            foreach ($ids as $id) {
                $cases[$operation . ' ' . $id] = [$operation, $id, $field];
            }
        }
        return $cases;
    }

    #[DataProvider('invalidWrites')]
    public function test_out_of_range_stored_identity_is_rejected_before_any_sql(string $operation, int $id, string $field): void
    {
        $pdo = $this->createMock(PDO::class);
        foreach (['prepare', 'query', 'exec', 'lastInsertId', 'beginTransaction', 'commit', 'rollBack'] as $method) {
            $pdo->expects(self::never())->method($method);
        }
        try {
            match ($operation) {
                'upsert' => (new PdoLanguageSettingsRepository($pdo))->upsert($id, TextDirectionEnum::Ltr, null),
                'create' => (new PdoLanguageRepository($pdo))->create('New', 'ne', true, $id),
                default => (new PdoLanguageRepository($pdo))->linkFallbackUnlessCycle(999, $id),
            };
            self::fail('Expected pre-SQL rejection');
        } catch (LanguageCoreInvalidArgumentException $failure) {
            self::assertStringContainsString($field, $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }
    /** @return array<string, array{int}> */
    public static function validIds(): array
    {
        $cases = ['zero' => [0], 'one' => [1], 'shorter decimal starting with nine' => [9], 'signed INT max' => [2147483647]];
        if (PHP_INT_SIZE === 8) {
            $cases['unsigned INT max'] = [(int) '4294967295'];
        }
        return $cases;
    }

    #[DataProvider('validIds')]
    public function test_valid_stored_ids_reach_upsert_and_create_without_a_lower_storage_cap(int $id): void
    {
        $insert = $this->createMock(PDOStatement::class);
        $insert->method('closeCursor')->willReturn(true);
        $insert->expects(self::once())->method('execute')->with([
            'name' => 'New', 'code' => 'ne', 'is_active' => 1, 'fallback_language_id' => $id,
        ])->willReturn(true);
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('prepare')->willReturn($insert);
        $pdo->expects(self::once())->method('lastInsertId')->willReturn('1');
        self::assertSame(1, (new PdoLanguageRepository($pdo))->create('New', 'ne', true, $id));

        $upsert = $this->createMock(PDOStatement::class);

        $upsert->method('closeCursor')->willReturn(true);
        $upsert->expects(self::once())->method('execute')->with([
            'language_id' => $id, 'direction' => 'ltr', 'icon' => null, 'update_direction' => 'ltr', 'update_icon' => null,
        ])->willReturn(true);
        $settingsPdo = $this->createMock(PDO::class);
        $settingsPdo->expects(self::once())->method('prepare')->willReturn($upsert);
        self::assertTrue((new PdoLanguageSettingsRepository($settingsPdo))->upsert($id, TextDirectionEnum::Ltr, null));
    }

}
