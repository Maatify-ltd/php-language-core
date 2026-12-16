<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Integration;

use Maatify\LanguageCore\Tests\Integration\Support\MariaDbTestCase;
use Maatify\LanguageCore\Tests\Support\ProcessRunner;
use PHPUnit\Framework\Attributes\DataProvider;

/** Temporary example mutations prove that the documented result checks reject false evidence. */
final class ExampleVerificationEvidenceTest extends MariaDbTestCase
{
    /** @return array<string, array{string, string, string}> */
    public static function mutations(): array
    {
        return [
            'cleared language disappeared' => ['02-manage-languages.php', '$clearedFrench = $search->getById($french);', '$clearedFrench = null;'],
            'cleared language has another identity' => ['02-manage-languages.php', '$clearedFrench = $search->getById($french);', '$clearedFrench = $search->getById($english);'],
            'page loses active filter' => ['03-search-and-context.php', 'new LanguageSearchCriteria(isActive: true),', 'new LanguageSearchCriteria(),'],
            'silent mode changed' => ['04-handle-failures.php', '$silentService->updateLanguageSortOrder($english, 1);', '$silentService->updateLanguageSortOrder($english, 1); $silent->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);'],
            'selector result from the id-ordered active list' => ['01-create-and-read.php', '$picker = $directory->listActiveForSelect()->items;', '$picker = array_values(array_filter($directory->listActive(), static fn($language): bool => $language->code !== \'bare\'));'],
            'stale before receipt substituted for after' => ['04-handle-failures.php', '$after = $gate->lastAttemptSettlement();', '$after = $before;'],
            'position read missing' => ['04-handle-failures.php', '$preservedEnglish = (new PdoLanguageSearchReader($silent))->getById($english);', '$preservedEnglish = null;'],
        ];
    }

    #[DataProvider('mutations')]
    public function testIncorrectEvidenceFailsTheExample(string $example, string $original, string $replacement): void
    {
        $root = dirname(__DIR__, 2);
        $source = file_get_contents($root . '/examples/' . $example);
        self::assertNotFalse($source);
        self::assertStringContainsString($original, $source);
        $source = str_replace($original, $replacement, $source);
        $source = str_replace("__DIR__ . '/../vendor/autoload.php'", var_export($root . '/vendor/autoload.php', true), $source);
        $temporary = tempnam(sys_get_temp_dir(), 'language-core-example-negative-');
        self::assertNotFalse($temporary);
        try {
            file_put_contents($temporary, $source);
            $result = ProcessRunner::run([PHP_BINARY, $temporary], $root, [
                'PATH' => (string) getenv('PATH'),
                'HOME' => (string) getenv('HOME'),
                'LANGUAGE_CORE_EXAMPLE_DSN' => (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_DSN'),
                'LANGUAGE_CORE_EXAMPLE_USER' => (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_USER'),
                'LANGUAGE_CORE_EXAMPLE_PASSWORD' => (string) getenv('LANGUAGE_CORE_INTEGRATION_DB_PASSWORD'),
            ]);
            self::assertSame(1, $result['status'], $result['stdout'] . $result['stderr']);
            self::assertStringContainsString('did not produce the documented', $result['stderr']);
            self::assertStringNotContainsString('Fatal error', $result['stderr']);
        } finally {
            unlink($temporary);
        }
    }
}
