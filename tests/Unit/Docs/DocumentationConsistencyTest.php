<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Docs;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Mechanical checks that the supporting documents agree with the code (W6e): ARCHITECTURE and DATABASE do not restate
 * what the schema file and the Package Reference own, every type the code declares is named where the documents
 * inventory it, the CI statements match the workflow, the source DocBlock coverage of register row 31 holds, and the
 * register states a reason for every row that is still open.
 */
final class DocumentationConsistencyTest extends TestCase
{
    /** @return list<class-string> */
    private static function sourceTypes(): array
    {
        $types = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::absolute('src'), \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $relative = substr($file->getPathname(), strlen(self::absolute('src')) + 1, -4);
                /** @var class-string $type */
                $type = 'Maatify\\LanguageCore\\' . str_replace('/', '\\', $relative);
                $types[] = $type;
            }
        }
        sort($types);

        return $types;
    }

    /** @return array<string, array{class-string}> */
    public static function sourceTypeCases(): array
    {
        $cases = [];
        foreach (self::sourceTypes() as $type) {
            $cases[substr($type, strlen('Maatify\\LanguageCore\\'))] = [$type];
        }

        return $cases;
    }

    /**
     * Register row 31, PHP Source Documentation section 4: every class, interface and enum has a DocBlock.
     *
     * @param class-string $type
     */
    #[DataProvider('sourceTypeCases')]
    public function testEveryTypeHasADocBlock(string $type): void
    {
        self::assertNotFalse((new ReflectionClass($type))->getDocComment(), $type . ' has no DocBlock.');
    }

    /**
     * Register row 31, section 5: a constructor that takes parameters and has a contract beyond its signature (a
     * Command, a concrete exception, a PDO implementation) documents it.
     *
     * @param class-string $type
     */
    #[DataProvider('sourceTypeCases')]
    public function testEveryContractCarryingConstructorHasADocBlock(string $type): void
    {
        $class = new ReflectionClass($type);
        $constructor = $class->getConstructor();
        if (
            $constructor === null
            || !$constructor->isPublic()
            || $constructor->getNumberOfParameters() === 0
            || $constructor->getDeclaringClass()->getName() !== $type
            || !self::constructorHasContract($class)
        ) {
            self::addToAssertionCount(1);

            return;
        }

        self::assertNotFalse($constructor->getDocComment(), $type . '::__construct() has no DocBlock.');
    }

    /** @param ReflectionClass<object> $class */
    private static function constructorHasContract(ReflectionClass $class): bool
    {
        $namespace = $class->getNamespaceName();
        $classDoc = $class->getDocComment();
        $internal = is_string($classDoc) && str_contains($classDoc, '@internal');

        return $namespace === 'Maatify\\LanguageCore\\Management\\Command'
            || $namespace === 'Maatify\\LanguageCore\\Exception'
            || ($namespace === 'Maatify\\LanguageCore\\Repository\\Pdo' && !$internal);
    }

    public function testArchitectureLinksTheSchemaInsteadOfRestatingItsColumns(): void
    {
        $architecture = self::read('ARCHITECTURE.md');

        self::assertStringContainsString('(DATABASE.md)', $architecture);
        self::assertStringContainsString('(schema/schema.language_core.sql)', $architecture);
        foreach (['`fallback_language_id`', '`sort_order`', '`direction` (enum)', '**Columns:**'] as $restated) {
            self::assertStringNotContainsString($restated, $architecture, 'ARCHITECTURE restates a column list that DATABASE.md and the schema file own: ' . $restated);
        }
    }

    /** @return array<string, array{string, string}> */
    public static function inventoriedDirectories(): array
    {
        return [
            'DTO' => ['src/DTO', 'DTO'],
            'Enum' => ['src/Enum', 'Enum'],
            'Criteria' => ['src/Management/Criteria', 'Criteria'],
        ];
    }

    /** ARCHITECTURE section 4, 5 and 3 name every DTO, enum and criteria class the code declares. */
    #[DataProvider('inventoriedDirectories')]
    public function testArchitectureNamesEveryTypeOfTheDirectory(string $directory, string $label): void
    {
        $architecture = self::read('ARCHITECTURE.md');
        $files = glob(self::absolute($directory) . '/*.php');
        self::assertIsArray($files);
        self::assertNotSame([], $files);

        foreach ($files as $file) {
            self::assertStringContainsString('`' . basename($file, '.php') . '`', $architecture, basename($file) . ' (' . $label . ') is not named in ARCHITECTURE.md.');
        }
    }

    public function testArchitectureDoesNotClaimTheExamplesAndPresentationAreStillToCome(): void
    {
        $architecture = self::read('ARCHITECTURE.md');

        self::assertStringNotContainsString('later W6 pull requests', $architecture);
        self::assertStringNotContainsString('the example smoke run and the presentation files', $architecture);
        self::assertStringContainsString('`composer verify:examples`', $architecture, 'The example smoke run exists and is part of the gate.');
    }

    public function testArchitectureAndReferenceStateTheSortOrderTransactionException(): void
    {
        $architecture = (string) preg_replace('/\s+/', ' ', self::read('ARCHITECTURE.md'));
        self::assertStringContainsString('the service opens no transaction of its own', $architecture);
        self::assertStringContainsString('The one exception is the sort-order move', $architecture);
        self::assertStringContainsString('opens its own only when none is open', $architecture);

        $reference = self::read('LANGUAGE_CORE_PACKAGE_REFERENCE.md');
        self::assertStringContainsString('The service opens no transaction (only the sort-order move opens one, when none is open)', $reference);
        self::assertStringContainsString('opens its own only when none is open', self::read('README.md'));
    }

    public function testArchitectureDoesNotClaimThatTheWorkflowCallsOnlyTheScriptsItLists(): void
    {
        self::assertStringNotContainsString('calls only the Composer scripts above', self::read('ARCHITECTURE.md'));
    }

    public function testArchitectureLinksTheDecisionInsteadOfRepeatingThePersistencePinDetails(): void
    {
        $architecture = self::read('ARCHITECTURE.md');

        self::assertStringContainsString('(docs/decisions/DEC-014-bound-matched-mutation-owner.md)', $architecture, 'ARCHITECTURE.md must reference DEC-014 as the current floor decision.');
        self::assertStringContainsString('(docs/decisions/DEC-011-php-persistence-stable-floor.md)', $architecture, 'ARCHITECTURE.md must still reference DEC-011 as the superseded floor.');
        self::assertStringContainsString('^1.2', $architecture, 'ARCHITECTURE.md must state the current ^1.2 requirement.');
        self::assertStringNotContainsString('34c3b874525d36ae064c162cdd553bc75d18772b', $architecture, 'The revision is recorded in the register and DEC-010.');
    }

    public function testConformanceRegisterIsConsumerNeutral(): void
    {
        $register = self::read('docs/conformance/STANDARDS_CONFORMANCE_REGISTER.md');

        self::assertStringContainsString('consumer table-namespace migration', $register, 'Row 13 must use a generic consumer-role description instead of an external test name.');
        self::assertStringContainsString('consumer governance standards', $register, 'H5 must use a generic governance description instead of an external identifier.');
    }

    public function testConsumerApiAnalysisIsHistoricallyBounded(): void
    {
        $analysis = self::read('docs/conformance/CONSUMER_API_STRUCTURAL_ANALYSIS.md');

        self::assertStringNotContainsString('has no Host caller', $analysis, 'Present-tense Host caller claim must not appear; use historical form.');
        self::assertStringContainsString('monorepo package source path', $analysis, 'The analysis must use a generic location description in place of a monorepo path.');
        self::assertStringContainsString('had no consumer caller at the time of this analysis', $analysis, 'No-caller claims must be historically bounded.');
    }

    public function testDatabaseDocumentStatesTheDefaultsAndCollationOfTheSchemaFile(): void
    {
        $database = self::read('DATABASE.md');
        $schema = self::read('schema/schema.language_core.sql');

        self::assertStringContainsString('sort_order INT NOT NULL DEFAULT 0', $schema);
        self::assertStringContainsString('default `0`', $database, 'sort_order defaults to 0 in the schema file.');
        self::assertStringContainsString('utf8mb4_unicode_ci', $schema);
        self::assertStringContainsString('`utf8mb4_unicode_ci`', $database, 'The collation decides what a code collides with.');
        self::assertStringContainsString('case-insensitively', $database);
    }

    public function testSchemaFileDocblockIdentifiesTheExistingDatabaseVerification(): void
    {
        $doc = (new ReflectionClass(\Maatify\LanguageCore\Tests\Unit\Schema\SchemaFileContractTest::class))->getDocComment();
        self::assertIsString($doc);
        self::assertStringContainsString('SchemaAppliedToDatabaseIntegrationTest', $doc);
        self::assertStringContainsString('information_schema', $doc);
        self::assertStringNotContainsString('W5b adds', $doc);
    }

    /**
     * `UNIQUE(language_id)` forbids a second settings row; it does not require a first one, and the code treats the row
     * as optional (`LEFT JOIN`, `hasSettings()`). The two documents must not say "exactly one" (issue #1106).
     */
    public function testTheSettingsRowIsDocumentedAsOptionalNotAsExactlyOnePerLanguage(): void
    {
        foreach (['DATABASE.md', 'LANGUAGE_CORE_PACKAGE_REFERENCE.md'] as $document) {
            $text = self::read($document);

            self::assertDoesNotMatchRegularExpression('/exactly\s+one\s+settings\s+row/i', $text, $document . ' says a language has exactly one settings row; the row is optional.');
            self::assertStringContainsString('at most one settings row per language', $text, $document . ' states the uniqueness rule as at most one.');
            self::assertMatchesRegularExpression('/(is optional|does not require|may have none|no settings row)/i', $text, $document . ' states that the settings row may be absent.');
        }

        $database = self::read('DATABASE.md');
        self::assertStringContainsString('does not require a row', $database, 'DATABASE.md says the unique key does not make the row mandatory.');
    }

    /**
     * Textual structure only: the read SQL still joins the settings row with a `LEFT JOIN` and the DTO still has
     * `hasSettings()`. The behaviour (`false` without a settings row, `true` with one) is proved by
     * `LanguageDirectoryEntryDTOTest`, and the join against a real database by `LanguageDirectoryReaderIntegrationTest`.
     */
    public function testTheCodeCarriesTheTextualStructureOfAnOptionalSettingsRow(): void
    {
        self::assertStringContainsString('LEFT JOIN maa_language_core_language_settings', self::read('src/Repository/Pdo/LanguageDirectorySql.php'));
        self::assertStringContainsString('function hasSettings', self::read('src/DTO/LanguageDirectoryEntryDTO.php'));
    }

    /** @return list<string> the legs of the `tests` job in `ci.yml` as `php|dependencies|database` */
    private static function workflowTestLegs(): array
    {
        $workflow = self::read('.github/workflows/ci.yml');
        $start = (int) strpos($workflow, "\n  tests:\n");
        $end = (int) strpos($workflow, "\n  consumer:\n");
        preg_match_all('/- \{ php: "([^"]+)", dependencies: (\w+), database: "([^"]+)" \}/', substr($workflow, $start, $end - $start), $matches, PREG_SET_ORDER);

        return array_map(static fn(array $m): string => $m[1] . '|' . $m[2] . '|' . $m[3], $matches);
    }

    public function testTheDocumentedTestMatrixIsExactlyTheSevenLegsOfTheWorkflow(): void
    {
        self::assertSame(
            ['8.4|latest|mariadb:11.8', '8.4|lowest|mariadb:11.8', '8.4|latest|mysql:8.4', '8.5|latest|mariadb:11.8', '8.5|latest|mysql:8.4', '8.6|latest|mariadb:11.8', '8.6|latest|mysql:8.4'],
            self::workflowTestLegs(),
            'The workflow matrix changed: update the README, register row 18 and the sentences asserted below together with this list.',
        );

        $readme = (string) preg_replace('/\s+/', ' ', self::read('README.md'));
        self::assertStringContainsString('`Tests` on seven legs: PHP 8.4 with the latest dependencies on MariaDB 11.8 and on MySQL 8.4, PHP 8.4 with the lowest dependencies on MariaDB 11.8, and PHP 8.5 and 8.6 with the latest dependencies on both', $readme);
        self::assertStringNotContainsString('`Tests` on PHP 8.4 (latest and lowest dependencies) and PHP 8.5 against', $readme);
        self::assertStringNotContainsString('(PHP 8.4 and 8.5, latest and lowest dependencies)', $readme);

        $row = self::registerRows()[18]['line'];
        self::assertStringContainsString('seven legs (PHP 8.4 with the latest dependencies on MariaDB 11.8 and on MySQL 8.4, PHP 8.4 with the lowest dependencies on MariaDB 11.8 only, PHP 8.5 and 8.6 with the latest dependencies on MariaDB 11.8 and on MySQL 8.4;', $row);
        self::assertStringNotContainsString('PHP 8.4 and 8.5 with latest and lowest dependencies', $row, 'That wording implies lowest legs on both PHP minors and both engines.');
    }

    public function testLocalVerificationAndArchitectureDescribeTheActualPhpPolicy(): void
    {
        $contributing = self::read('CONTRIBUTING.md');
        $architecture = self::read('ARCHITECTURE.md');
        self::assertStringContainsString("composer config --unset platform.php\ncomposer update --prefer-dist", $contributing);
        self::assertStringContainsString('retain `config.platform.php: 8.4.0`', $contributing);
        self::assertStringContainsString('Stable PHP 8.4, 8.5 and 8.6', $contributing);
        self::assertStringContainsString('PHP 8.6 with MySQL 8.4', $contributing);
        self::assertStringNotContainsString('both supported PHP minors', $contributing);
        foreach ([$contributing, $architecture] as $document) {
            self::assertStringContainsString('^12.5 || ^13.4', $document);
            self::assertStringContainsString('branch', $document);
            self::assertStringContainsString('composer check-platform-reqs --no-dev', $document);
        }
        self::assertStringContainsString('Composer eligibility', $architecture);
    }

    public function testReadmeDoesNotClaimEveryJobVerifiesThePhpFloor(): void
    {
        $readme = self::read('README.md');

        self::assertStringNotContainsString('each job verifying the installed PHP patch floor first', $readme, 'Workflow lint and the gate run no PHP.');
        self::assertStringContainsString('Every job that runs PHP verifies the installed PHP patch floor first', $readme);
    }

    public function testReadmeDescribesWhatTheSyntaxAndWhitespaceCommandsCheck(): void
    {
        $readme = self::read('README.md');

        $whitespace = self::read('scripts/check-whitespace.sh');

        // the script's real scope: text files only (`-I`), and `LICENSE` is excluded on both of its paths (F1090-R3)
        self::assertStringContainsString("git grep -nIE '[[:blank:]]+\$' -- . ':!LICENSE'", $whitespace);
        self::assertStringContainsString('--exclude=LICENSE', $whitespace);
        self::assertStringContainsString('| `composer lint:php`, `composer check:whitespace` | PHP syntax of the PHP files under `src`, `scripts`, `tests`, `examples` and `.php-cs-fixer.php`; trailing whitespace in the tracked text files of the package, except `LICENSE` |', $readme);
        self::assertStringNotContainsString('trailing whitespace in every tracked package file', $readme);
        self::assertStringContainsString("find src scripts tests examples .php-cs-fixer.php -name '*.php'", self::read('scripts/lint-php.sh'));
    }

    public function testThePackageReferenceMarksTheInternalHelpersOfThePdoNamespace(): void
    {
        $reference = self::read('LANGUAGE_CORE_PACKAGE_REFERENCE.md');

        self::assertStringContainsString('(`PdoStatements`, `PdoMatchedUpdate`, `LanguageRowMapper` and `LanguageDirectorySql` in `Repository\\Pdo` are `@internal`)', $reference);
        foreach (['PdoStatements', 'PdoMatchedUpdate', 'LanguageRowMapper', 'LanguageDirectorySql'] as $helper) {
            $doc = (new ReflectionClass('Maatify\\LanguageCore\\Repository\\Pdo\\' . $helper))->getDocComment();
            self::assertIsString($doc);
            self::assertStringContainsString('@internal', $doc, $helper . ' is documented as internal.');
        }
    }

    /** The moved types are named by their current namespace in the package documents (review of the Consumer API change). */
    public function testThePackageDocumentsDoNotNameTheMovedTypesByTheirOldNamespace(): void
    {
        foreach (['LANGUAGE_CORE_PACKAGE_REFERENCE.md', 'README.md', 'ARCHITECTURE.md', 'docs/guides/USAGE_GUIDE.md'] as $file) {
            $text = self::read($file);
            self::assertStringNotContainsString('`Criteria\\LanguageSearchCriteria`', $text, $file);
            self::assertStringNotContainsString('`Repository\\LanguageDirectoryReaderInterface`', $text, $file);
            self::assertStringNotContainsString('`Repository\\Pdo\\PdoLanguageDirectoryReader`', $text, $file);
        }
        self::assertStringContainsString('`Management\\Criteria\\LanguageSearchCriteria`', self::read('LANGUAGE_CORE_PACKAGE_REFERENCE.md'));
    }

    /** The package documents place the PDO implementations and name the DTO each Consumer read returns (review of the select move). */
    public function testTheDocumentsPlaceThePdoImplementationsAndNameTheDtoOfListActiveForSelect(): void
    {
        $architecture = self::read('ARCHITECTURE.md');
        self::assertStringNotContainsString('(one per contract)', $architecture);
        self::assertStringContainsString('`Consumer/Repository/Pdo/` for the Consumer API', $architecture);
        self::assertStringContainsString('`listActiveForSelect` returns a `LanguageCollectionDTO` of `LanguageDTO`', $architecture);
        self::assertStringContainsString('`listActiveForSelect` does not return it', $architecture);
        $reference = self::read('LANGUAGE_CORE_PACKAGE_REFERENCE.md');
        self::assertStringContainsString('`listActiveForSelect` returns a `LanguageCollectionDTO` of `LanguageDTO`', $reference);
        self::assertStringContainsString('`count` returns an integer and `searchPage` a `PageResultDTO<LanguageDirectoryEntryDTO>`', $reference);
        self::assertStringContainsString('`listActiveForSelect` returns', self::read('src/DTO/LanguageDirectoryEntryDTO.php'));

        $returns = (new \ReflectionMethod(\Maatify\LanguageCore\Consumer\Repository\LanguageDirectoryReaderInterface::class, 'listActiveForSelect'))->getReturnType();
        self::assertSame(\Maatify\LanguageCore\DTO\LanguageCollectionDTO::class, (string) $returns);
        self::assertFalse(property_exists(\Maatify\LanguageCore\DTO\LanguageDTO::class, 'sortOrder'));
    }

    /** ARCHITECTURE counts the Consumer reads as the contract declares them (review of the select move). */
    public function testArchitectureCountsTheConsumerReadsAsTheContractDeclaresThem(): void
    {
        $methods = array_map(static fn(\ReflectionMethod $m): string => $m->getName(), (new ReflectionClass(\Maatify\LanguageCore\Consumer\Repository\LanguageDirectoryReaderInterface::class))->getMethods());
        self::assertCount(4, $methods);
        $architecture = self::read('ARCHITECTURE.md');
        self::assertStringContainsString('the four reads are single statements', $architecture);
        self::assertStringNotContainsString('the three reads are single statements', $architecture);
    }

    public function testThePackageReferenceNamesEveryPublicRepositoryContractAndManagementType(): void
    {
        $reference = self::read('LANGUAGE_CORE_PACKAGE_REFERENCE.md');
        $directories = ['src/Repository' => 'Repository', 'src/Consumer/Repository' => 'Consumer\\Repository', 'src/Management/Service' => 'Management\\Service', 'src/Management/Command' => 'Management\\Command'];

        foreach ($directories as $directory => $namespace) {
            $files = glob(self::absolute($directory) . '/*.php');
            self::assertIsArray($files);
            foreach ($files as $file) {
                $name = basename($file, '.php');
                self::assertTrue(
                    str_contains($reference, '`' . $namespace . '\\' . $name . '`') || str_contains($reference, '`' . $name . '`'),
                    $name . ' is not in the Package Reference inventory.',
                );
            }
        }
    }

    /** @return list<string> the public (not `@internal`) classes declared in `src/Repository/Pdo` and `src/Consumer/Repository/Pdo` */
    private static function publicPdoImplementations(): array
    {
        $names = [];
        foreach (['src/Repository/Pdo' => 'Repository\\Pdo', 'src/Consumer/Repository/Pdo' => 'Consumer\\Repository\\Pdo'] as $directory => $namespace) {
            $files = glob(self::absolute($directory) . '/*.php');
            self::assertIsArray($files);
            foreach ($files as $file) {
                $name = basename($file, '.php');
                /** @var class-string $class */
                $class = 'Maatify\\LanguageCore\\' . $namespace . '\\' . $name;
                $doc = (new ReflectionClass($class))->getDocComment();
                if (!is_string($doc) || !str_contains($doc, '@internal')) {
                    $names[] = $name;
                }
            }
        }
        sort($names);

        return $names;
    }

    /** @return list<string> the public PDO implementations the text does not name in backticks */
    private static function pdoImplementationsMissingFrom(string $text): array
    {
        return array_values(array_filter(self::publicPdoImplementations(), static fn(string $name): bool => preg_match('/[`\\\\]' . $name . '`/', $text) !== 1));
    }

    public function testThePublicPdoClassesAreExactlyTheSixTheReferenceInventories(): void
    {
        self::assertSame(
            ['LanguageCoreMatchedMutations', 'PdoLanguageContextQuery', 'PdoLanguageDirectoryReader', 'PdoLanguageRepository', 'PdoLanguageSearchReader', 'PdoLanguageSettingsRepository'],
            self::publicPdoImplementations(),
            'A class was added to or removed from src/Repository/Pdo: inventory it (or mark it @internal) in the Package Reference and here.',
        );
        self::assertSame([], self::pdoImplementationsMissingFrom(self::read('LANGUAGE_CORE_PACKAGE_REFERENCE.md')));
    }

    public function testTheInventoryCheckFailsWhenAPublicPdoImplementationIsDroppedFromTheText(): void
    {
        $reference = self::read('LANGUAGE_CORE_PACKAGE_REFERENCE.md');

        foreach (self::publicPdoImplementations() as $name) {
            $without = (string) preg_replace('/([`\\\\])' . $name . '`/', '$1Removed`', $reference);
            self::assertSame([$name], self::pdoImplementationsMissingFrom($without), 'Dropping ' . $name . ' must be detected (negative control).');
        }
        self::assertSame(self::publicPdoImplementations(), self::pdoImplementationsMissingFrom(''), 'An empty text names none of them.');
    }

    public function testEveryDtoIsJsonSerializableAndTheRegisterCountsThemRight(): void
    {
        $files = glob(self::absolute('src/DTO') . '/*.php');
        self::assertIsArray($files);
        foreach ($files as $file) {
            /** @var class-string $class */
            $class = 'Maatify\\LanguageCore\\DTO\\' . basename($file, '.php');
            self::assertTrue((new ReflectionClass($class))->implementsInterface(\JsonSerializable::class), basename($file) . ' is JsonSerializable.');
        }
        self::assertCount(4, $files);

        $row = self::registerRows()[26]['line'];
        self::assertStringContainsString('The four DTOs (', $row);
        self::assertStringNotContainsString('three DTOs', $row);
    }

    public function testTheRegisterHasNoStaleStatementAboutRowsClosedOrWavesDone(): void
    {
        $register = self::read('docs/conformance/STANDARDS_CONFORMANCE_REGISTER.md');
        $rows = self::registerRows();

        self::assertSame('OK', $rows[20]['status']);
        self::assertStringNotContainsString('row 20, still open', $register);
        self::assertStringNotContainsString('(this change)', $register, 'A wave table entry says merged, not "this change".');
        self::assertStringNotContainsString('and the register closure (W6e)', $register, 'W6e closed these rows.');
        self::assertStringContainsString('`scripts/verify-per-cs-3-1.php`', $rows[37]['line'], 'Row 37 names the mechanical check of enum case names.');
        self::assertStringContainsString('`PerCs31VerifierTest`', $rows[37]['line']);
        self::assertStringContainsString('must use PascalCase', (string) file_get_contents(self::absolute('scripts/lib/PerCs31Verifier.php')), 'The verifier does check enum case names.');
    }

    /** @return array<int, array<string, string>> rows of the register by number: status and the full line */
    private static function registerRows(): array
    {
        $rows = [];
        foreach (explode("\n", self::read('docs/conformance/STANDARDS_CONFORMANCE_REGISTER.md')) as $line) {
            if (preg_match('/^\| (\d+) \| (.+?) \| (.+) \| ([A-Za-z() ]+?) \| ([^|]+) \|$/', $line, $match) === 1) {
                $rows[(int) $match[1]] = ['standard' => $match[2], 'status' => $match[4], 'wave' => $match[5], 'line' => $line];
            }
        }

        return $rows;
    }

    public function testTheRegisterRowsClosedByTheDocumentationReviewAreOk(): void
    {
        $rows = self::registerRows();
        self::assertCount(38, $rows);

        foreach ([17, 20, 21, 31, 32] as $number) {
            self::assertSame('OK', $rows[$number]['status'], 'Row ' . $number . ' is closed.');
        }
        self::assertStringNotContainsString('unassessed', $rows[21]['line'], 'Row 21: the three documents were assessed.');
        self::assertStringNotContainsString('the concrete exception classes and the Command constructors have none', $rows[31]['line']);
        self::assertStringContainsString('The Package Reference is the canonical source', $rows[32]['line']);
    }

    /** @return array<int, array{int}> */
    public static function openRows(): array
    {
        return [18 => [18], 19 => [19], 23 => [23], 38 => [38]];
    }

    /** A row that stays open says in its own text what blocks it and who or what closes it. */
    #[DataProvider('openRows')]
    public function testARegisterRowThatStaysOpenStatesItsBlocker(int $number): void
    {
        $row = self::registerRows()[$number];

        self::assertNotSame('OK', $row['status'], 'Row ' . $number . ' stays open.');
        self::assertMatchesRegularExpression('/Open because:/', $row['line'], 'Row ' . $number . ' must state why it is open.');
    }

    public function testRowTenRecordsTheMatchedTargetFixAndAcceptance(): void
    {
        $row = self::registerRows()[10];
        self::assertSame('OK', $row['status']);
        foreach (['F07', 'DEC-014', 'settled locking lookup', 'GREEN', 'MariaDB 11.8', 'MySQL 8.4', '0b21c0b'] as $evidence) {
            self::assertStringContainsString($evidence, $row['line']);
        }
        self::assertStringContainsString('F07', $row['wave']);
    }

    public function testRowThirtyFourStatesInvalidArgumentForNameAndCodeAndTheSettingsCommandBoundary(): void
    {
        $row = self::registerRows()[34]['line'];
        self::assertStringContainsString('`LanguageCoreInvalidArgumentException`', $row);
        self::assertStringContainsString('`UpdateLanguageSettingsCommand`', $row);
        self::assertStringNotContainsString('with `LanguageUpdateFailedException`', $row);
        self::assertStringNotContainsString('so it is kept rather than moved', $row);
    }

    /** Row 9 was a mandatory structural remediation decided by the standard, not an Owner decision; it is closed. */
    public function testRowNineWasAMandatoryPreStableStructuralItemNotAnOwnerDecisionAndIsClosed(): void
    {
        $row = self::registerRows()[9];

        self::assertSame('OK', $row['status']);
        self::assertStringContainsString('`listActiveForSelect`', $row['line']);
        self::assertStringContainsString('::listActiveWithContext`', $row['line']);
        self::assertStringContainsString('not an Owner decision', $row['line']);
        self::assertStringNotContainsString('no Owner decision is recorded', $row['line']);
        self::assertStringNotContainsString('Owner decision', $row['wave']);
        self::assertStringContainsString('mandatory structural remediation before the first Stable release', $row['line']);
        self::assertStringContainsString('New or Pre-Stable Packages', $row['line']);
        self::assertStringContainsString('§15', $row['line']);
        self::assertStringContainsString('](CONSUMER_API_STRUCTURAL_ANALYSIS.md)', $row['line']);
        self::assertFileExists(self::absolute('docs/conformance/CONSUMER_API_STRUCTURAL_ANALYSIS.md'));
    }

    /** The analysis must not recommend a reuse that changes `getById` for an id below 1 (the criteria throws, the reader returns null). */
    public function testTheConsumerApiAnalysisPreservesGetByIdForAnIdBelowOne(): void
    {
        $analysis = self::read('docs/conformance/CONSUMER_API_STRUCTURAL_ANALYSIS.md');

        self::assertStringContainsString('an `id` below 1 returns `null`', $analysis);
        self::assertStringContainsString('`$id < 1`', $analysis);
        self::assertStringContainsString('`LanguageCoreInvalidArgumentException`', $analysis);
        self::assertStringContainsString('`hasSettings()` false', $analysis);
        self::assertStringContainsString('`INNER JOIN`', $analysis, 'listActiveForSelect requires a settings row; it is not listActive.');

        $criteria = new \Maatify\LanguageCore\Management\Criteria\LanguageSearchCriteria();
        self::assertSame([], $criteria->ids);
        $this->expectException(\Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException::class);
        new \Maatify\LanguageCore\Management\Criteria\LanguageSearchCriteria(ids: [0]);
    }

    /** Visibility (active) and default choice (active and no fallback) are different rules; the analysis must not blur them. */
    public function testTheConsumerApiAnalysisSeparatesVisibilityFromTheDefaultChoice(): void
    {
        $analysis = self::read('docs/conformance/CONSUMER_API_STRUCTURAL_ANALYSIS.md');

        self::assertStringNotContainsString('never returned or chosen as default', $analysis);
        self::assertStringContainsString('an active language **with** a fallback is returned by `listActive` and `findActiveByCode` and excluded from `findDefaultActive`', $analysis);
        self::assertStringContainsString('an active language with a fallback is excluded from the default choice, not from reading', $analysis);
        self::assertStringNotContainsString('No existing test asserts that an active language with a fallback is **returned**', $analysis, 'The harness asserts it.');
        self::assertStringContainsString('The Consumer Verification Harness does assert it through the public API', $analysis);
        self::assertStringContainsString('adds the named cases to `LanguageDirectoryReaderIntegrationTest` at package level', $analysis);

        $harness = self::read('tests/Consumer/consumer.php');
        self::assertStringContainsString("fallbackLanguageId: \$en));", $harness);
        self::assertStringContainsString("check(\$directory->findActiveByCode('fr')?->id === \$fr,", $harness);
        self::assertStringContainsString("check(codes_of(\$directory->listActive()) === ['en', 'ar', 'de'],", $harness);
        self::assertStringContainsString("check(\$directory->findDefaultActive()?->code === 'ar',", $harness);

        $directory = self::read('src/Consumer/Repository/Pdo/PdoLanguageDirectoryReader.php');
        self::assertStringContainsString("WHERE l.code = :code AND l.is_active = 1 LIMIT 1", $directory);
        self::assertStringContainsString("WHERE l.is_active = 1 ORDER BY l.id ASC", $directory);
        self::assertStringContainsString("WHERE l.is_active = 1 AND l.fallback_language_id IS NULL ORDER BY l.id ASC LIMIT 1", $directory);
    }

    public function testRowEighteenStaysTiedToTheRehearsalRepositoryNotBeingTheExtractedOne(): void
    {
        $row = self::registerRows()[18]['line'];

        self::assertStringContainsString('private rehearsal repository', $row);
        self::assertStringContainsString('not the real extracted repository', $row);
    }

    public function testRowThirtyEightKeepsTheWrongSchemaColumnCommentOpenWithItsReason(): void
    {
        $row = self::registerRows()[38]['line'];

        self::assertStringContainsString('#1106', $row);
        self::assertStringContainsString('exactly one settings row per language', $row);
        self::assertStringContainsString('SCHEMA_COLUMN_COMMENT_ANALYSIS.md', $row);
        self::assertStringContainsString('W7', $row, 'Row 38 is deferred to W7.');
        self::assertStringContainsString('2026-11-20', $row, 'Row 38 records the date of the Owner decision.');
        self::assertStringContainsString('option B', $row, 'Row 38 records that the package-only option is rejected.');
        self::assertFileExists(self::absolute('docs/conformance/SCHEMA_COLUMN_COMMENT_ANALYSIS.md'));
    }

    public function testRowElevenRecordsTheStableFloorAndSeparateLegacyMigration(): void
    {
        $row = self::registerRows()[11]['line'];

        self::assertStringContainsString('#1017', $row);
        self::assertStringContainsString('Stable `^1.2`', $row);
        self::assertStringContainsString('DEC-014', $row);
    }

    public function testNoDocumentNamesTheRemovedUnguardedFallbackSetterOfTheRepository(): void
    {
        foreach (['LANGUAGE_CORE_PACKAGE_REFERENCE.md', 'ARCHITECTURE.md', 'README.md', 'DATABASE.md', 'docs/guides/USAGE_GUIDE.md'] as $document) {
            self::assertStringNotContainsString(
                'LanguageRepositoryInterface::setFallbackLanguage',
                self::read($document),
                $document . ' names the repository method removed in favour of `linkFallbackUnlessCycle` (the CHANGELOG records the removal).',
            );
        }
    }

    public function testThePackageReferenceNamesEveryExceptionTypeAndStatesThatStoredTextIsUntrusted(): void
    {
        $reference = self::read('LANGUAGE_CORE_PACKAGE_REFERENCE.md');
        $files = glob(self::absolute('src/Exception') . '/*Exception.php');
        self::assertIsArray($files);
        self::assertNotSame([], $files);

        foreach ($files as $file) {
            self::assertStringContainsString(basename($file, '.php'), $reference, basename($file) . ' is not named in the Package Reference.');
        }

        self::assertStringContainsString('Stored text is untrusted', $reference, 'name and icon are free text: the reference says a consumer that renders them must validate and escape them.');
        self::assertStringContainsString('not checked for its scheme', $reference);
    }

    public function test_the_reference_separates_code_comparison_and_exception_roles(): void
    {
        $reference = self::read('LANGUAGE_CORE_PACKAGE_REFERENCE.md');
        self::assertStringContainsString('SQL equality', $reference);
        self::assertStringContainsString('utf8mb4_unicode_ci', $reference);
        self::assertStringContainsString('stored casing', $reference);
        self::assertStringContainsString('opaque, exact-code identity', $reference);
        foreach (['Throwable catch marker', 'Concrete failures', 'Abstract exception bases', 'not an exception or catch-marker implementation'] as $role) {
            self::assertStringContainsString($role, $reference);
        }
        self::assertStringNotContainsString('every one implements', $reference);
    }

    /** The repository boundary refuses a literal empty name/code while keeping the empty icon and stored-row rules. */
    public function testTheEmptyNameAndCodeGuardIsDocumentedAtTheRepositoryBoundary(): void
    {
        $limits = self::read('src/Repository/LanguageColumnLimits.php');
        self::assertStringContainsString("throw new LanguageCoreInvalidArgumentException('name', 'must not be empty')", $limits);
        self::assertStringContainsString("throw new LanguageCoreInvalidArgumentException('code', 'must not be empty')", $limits);
        self::assertStringNotContainsString("throw new LanguageCoreInvalidArgumentException('icon', 'must not be empty')", $limits);

        $interface = self::read('src/Repository/LanguageRepositoryInterface.php');
        self::assertStringContainsString('An empty name or code', $interface);
        self::assertStringContainsString('An empty name, a name over 64 characters', $interface);
        self::assertStringContainsString('an empty code or over 16 characters', $interface);

        $reference = self::read('LANGUAGE_CORE_PACKAGE_REFERENCE.md');
        self::assertStringContainsString('At the repository boundary', $reference);
        self::assertStringContainsString('An empty `icon` remains allowed', $reference);
        self::assertStringContainsString('a row written outside the library with an empty name or code is still unreadable', $reference);

        $register = self::read('docs/conformance/STANDARDS_CONFORMANCE_REGISTER.md');
        self::assertStringContainsString('| H14 |', $register);
        self::assertStringContainsString('LC1139-F02', $register);
        self::assertStringContainsString('an empty stored `icon` is returned as', $register);
        self::assertStringContainsString('written directly in SQL', $register);
        self::assertStringContainsString('a count and a nonmatching lookup do not raise', $register);
    }

    public function testTheHistoricalRcTwoDecisionAndCurrentStableRangeAreDocumented(): void
    {
        $decision = self::read('docs/decisions/DEC-010-php-persistence-pinned-at-rc2.md');

        self::assertStringContainsString('71dc61548e48fd053376db69149a00bc87069b70', $decision, 'DEC-010 records the revision Composer resolved for rc.2 (source and dist) and that it is the tag.');
        self::assertStringNotContainsString('exploratory', $decision);

        $harness = self::read('tests/Consumer/Lib/ConsumerChecks.php');
        self::assertStringContainsString('(DEC-014)', $harness, 'The Stable range violation message names the decision in force.');
        self::assertStringNotContainsString('DEC-006', $harness);

        $register = self::read('docs/conformance/STANDARDS_CONFORMANCE_REGISTER.md');
        self::assertStringNotContainsString('its version is unchanged', $register, 'Row H11 does not say the persistence version is unchanged: rc.2 is the base of this change.');
    }

    private static function absolute(string $relative): string
    {
        return dirname(__DIR__, 3) . '/' . $relative;
    }

    private static function read(string $relative): string
    {
        $content = file_get_contents(self::absolute($relative));
        self::assertIsString($content, $relative . ' is unreadable');

        return $content;
    }
}
