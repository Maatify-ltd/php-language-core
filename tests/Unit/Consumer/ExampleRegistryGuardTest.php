<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Consumer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Example 05's empty-registry prerequisite accepts only an affirmative zero in a native representation: a missing or
 * invalid aggregate (`false`, `null`, text) must never authorize a write. The guard function is read from the example's
 * own source, so the test fails if the example stops using it.
 */
final class ExampleRegistryGuardTest extends TestCase
{
    /** @return array<string, array{mixed, bool}> */
    public static function counts(): array
    {
        return [
            'integer zero' => [0, true],
            'string zero' => ['0', true],
            'false (a failed fetch)' => [false, false],
            'null' => [null, false],
            'non-numeric text' => ['abc', false],
            'empty string' => ['', false],
            'zero with padding' => ['00', false],
            'float zero' => [0.0, false],
            'one row' => [1, false],
            'one row as text' => ['1', false],
        ];
    }

    #[DataProvider('counts')]
    public function test_only_an_affirmative_zero_is_an_empty_registry(mixed $count, bool $expected): void
    {
        self::assertSame($expected, self::guard()($count));
    }

    public function test_the_example_uses_the_guard_before_any_composition_or_write(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/examples/05-caller-owned-transaction.php');

        $guardCall = strpos($source, 'if (!isEmptyRegistry($existing))');
        self::assertNotFalse($guardCall);
        self::assertStringNotContainsString('(int) $existing', $source);
        self::assertLessThan((int) strpos($source, 'new LanguageManagementService('), $guardCall);
    }

    /** @return array<string, array{string}> */
    public static function examples(): array
    {
        return ['01' => ['01-create-and-read'], '02' => ['02-manage-languages'], '03' => ['03-search-and-context'], '04' => ['04-handle-failures'], '05' => ['05-caller-owned-transaction']];
    }

    #[DataProvider('examples')]
    public function test_every_example_accepts_only_an_affirmative_zero_with_a_confirmed_cursor_close(string $example): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/examples/' . $example . '.php');

        self::assertStringNotContainsString('(int) $rows->fetchColumn()', $source, 'a cast would turn false or text into zero');
        self::assertStringNotContainsString('(int) $existing', $source);
        self::assertStringContainsString('closeCursor() !== true', $source, 'the cursor close is checked');
        self::assertTrue(str_contains($source, "=== 0 || \$existing === '0'") || str_contains($source, 'isEmptyRegistry($existing)'), 'only a native zero is accepted');
    }

    /** @return callable(mixed): bool */
    private static function guard(): callable
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/examples/05-caller-owned-transaction.php');
        self::assertSame(1, preg_match('/function isEmptyRegistry\(mixed \$count\): bool\n\{.*?\n\}\n/s', $source, $match));
        $code = $match[0] ?? '';

        if (!function_exists('isEmptyRegistry')) {
            eval($code);
        }

        /** @var callable(mixed): bool $guard */
        $guard = 'isEmptyRegistry';

        return $guard;
    }
}
