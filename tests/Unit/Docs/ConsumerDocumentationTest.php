<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Docs;

use Maatify\LanguageCore\Enum\TextDirectionEnum;
use Maatify\LanguageCore\Exception\LanguageCoreInvalidArgumentException;
use Maatify\LanguageCore\Exception\LanguageNotFoundException;
use Maatify\LanguageCore\Management\Command\UpdateLanguageSettingsCommand;
use Maatify\LanguageCore\Management\Service\LanguageManagementService;
use Maatify\LanguageCore\Repository\LanguageRepositoryInterface;
use Maatify\LanguageCore\Repository\LanguageSettingsRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Mechanical local structure, relative link/anchor and selected phrase checks; not proof of full presentation
 * standard compliance. Verifies file existence, README template shape, badge consistency, link resolution, `llms.txt`
 * shape, capability-map example coverage, License section and Author block.
 */
final class ConsumerDocumentationTest extends TestCase
{
    private const REQUIRED_FILES = [
        'README.md',
        'LANGUAGE_CORE_PACKAGE_REFERENCE.md',
        'CHANGELOG.md',
        'SECURITY.md',
        'CONTRIBUTING.md',
        'CODE_OF_CONDUCT.md',
        'LICENSE',
        'composer.json',
        'llms.txt',
        'docs/guides/USAGE_GUIDE.md',
    ];

    /** Durable consumer documents whose links must resolve. */
    private const LINKED_DOCUMENTS = [
        'README.md',
        'LANGUAGE_CORE_PACKAGE_REFERENCE.md',
        'CHANGELOG.md',
        'SECURITY.md',
        'CONTRIBUTING.md',
        'CODE_OF_CONDUCT.md',
        'docs/guides/USAGE_GUIDE.md',
    ];

    /** @return array<string, array{string}> */
    public static function requiredFiles(): array
    {
        $cases = [];
        foreach (self::REQUIRED_FILES as $file) {
            $cases[$file] = [$file];
        }

        return $cases;
    }

    #[DataProvider('requiredFiles')]
    public function testEveryReleaseFacingFileExists(string $file): void
    {
        self::assertFileExists(self::absolute($file));
    }

    public function testRootExamplesExist(): void
    {
        self::assertCount(5, self::examples(), 'The package ships five root examples.');
    }

    public function testDurableDocumentationIsWrittenInEnglish(): void
    {
        $files = [...self::REQUIRED_FILES, ...array_map(static fn(string $path): string => 'examples/' . basename($path), self::examples())];
        foreach ($files as $file) {
            if (!is_file(self::absolute($file)) || $file === 'LICENSE' || $file === 'composer.json') {
                continue;
            }
            self::assertSame(0, preg_match('/[\x{0600}-\x{06FF}]/u', self::read($file)), $file . ' contains Arabic script; durable documentation is English by default.');
        }
    }

    public function testReadmeFollowsTheHeaderTemplateAndSectionOrder(): void
    {
        $readme = self::read('README.md');

        self::assertStringStartsWith("<div align=\"center\">\n\n# LanguageCore\n", $readme);
        self::assertStringContainsString('https://www.maatify.dev/company-profile/maatify_logo_white.svg', $readme);
        self::assertStringContainsString('https://www.maatify.dev/company-profile/maatify_logo_dark.svg', $readme);
        self::assertMatchesRegularExpression('/<\/div>\n\n---\n/', $readme);

        $order = ['## Key Features', '## Requirements', '## Installation', '## Quick Usage', '## Public Runtime API', '## Documentation', '## Quality Status', '## Development', '## License', '## Author'];
        $previous = -1;
        foreach ($order as $heading) {
            $position = strpos($readme, "\n" . $heading . "\n");
            self::assertNotFalse($position, $heading . ' is missing');
            self::assertGreaterThan($previous, $position, $heading . ' is out of order');
            $previous = $position;
        }
    }

    public function testReadmeBadgeRowsFollowTheCanonicalOrder(): void
    {
        $lines = array_values(array_filter(
            explode("\n", self::read('README.md')),
            static fn(string $line): bool => str_starts_with($line, '[!['),
        ));

        self::assertCount(3, $lines, 'The README has exactly three badge rows.');
        $row1 = ['[![Status]', '[![Version]', '[![PHP]', '[![License]', '[![PHPStan Level Max]'];
        $previous = -1;
        foreach ($row1 as $badge) {
            $position = strpos($lines[0], $badge);
            self::assertNotFalse($position, $badge . ' is in row 1');
            self::assertGreaterThan($previous, $position, 'Row 1 order: Status / Version / PHP / License / PHPStan');
            $previous = $position;
        }
        self::assertStringNotContainsString('Maatify Ecosystem', $lines[0], 'Section 8.3: the ecosystem badge belongs to row 2.');
        $row2 = ['[![Packagist]', '[![Monthly Downloads]', '[![Total Downloads]', '[![Maatify Ecosystem]'];
        $previous = -1;
        foreach ($row2 as $badge) {
            $position = strpos($lines[1], $badge);
            self::assertNotFalse($position, $badge . ' is in row 2');
            self::assertGreaterThan($previous, $position, 'Row 2 order: Registry / Monthly Downloads / Total Downloads / Maatify Ecosystem');
            $previous = $position;
        }
        self::assertStringContainsString('[![Usage Guide]', $lines[2]);
        self::assertStringNotContainsString('Maatify Ecosystem', $lines[2]);
    }

    public function testReadmeBadgesMatchThePublishedReleaseCandidateStateAndUseRepositoryLocalTruth(): void
    {
        $readme = self::read('README.md');
        $packagist = 'https://packagist.org/packages/maatify/php-language-core';

        self::assertStringContainsString('[![Status](https://img.shields.io/badge/Status-Release%20Candidate-blue)](CHANGELOG.md)', $readme, 'Section 8.1 B: an exact -rc.* is a Release Candidate');
        self::assertStringContainsString('[![Version](https://img.shields.io/badge/Version-1.0.0--rc.1-blue)](' . $packagist . ')', $readme, 'the exact published pre-release, linked to the actual registry');
        self::assertStringContainsString('[![Packagist](https://img.shields.io/badge/Packagist-maatify%2Fphp--language--core-blue)](' . $packagist . ')', $readme);
        self::assertStringContainsString('(https://img.shields.io/packagist/dm/maatify/php-language-core)', $readme, 'the authoritative registry metric, not an invented number');
        self::assertStringContainsString('(https://img.shields.io/packagist/dt/maatify/php-language-core)', $readme);
        self::assertStringContainsString('[![License](https://img.shields.io/badge/License-Proprietary-green)](LICENSE)', $readme);
        self::assertStringContainsString('[![Maatify Ecosystem](https://img.shields.io/badge/Maatify-Ecosystem-blueviolet)](https://github.com/Maatify-ltd)', $readme);
        self::assertMatchesRegularExpression('/\[!\[PHP\]\(https:\/\/img\.shields\.io\/badge\/PHP-[^)]+-8892BF\)\]\(composer\.json\)/', $readme, 'PHP is repository-local truth');

        self::assertStringNotContainsString('for-the-badge', $readme, 'The README default badge style is the small Shields style.');
        self::assertStringNotContainsString('Status%20at%20qualification', $readme, 'the Development status of the unpublished artifact is retired');
        self::assertStringNotContainsString('badge/Status-Development', $readme);
        self::assertStringNotContainsString('Latest', substr($readme, 0, (int) strpos($readme, "\n---\n")), 'the exact pre-release is never presented as the latest version');
        self::assertDoesNotMatchRegularExpression('/Status-(Stable|Pre-Release)/', $readme);
        self::assertStringNotContainsString('img.shields.io/packagist/php-v', $readme, 'no dynamic Packagist PHP badge');
        self::assertStringNotContainsString('img.shields.io/packagist/l/', $readme, 'no dynamic Packagist license badge');
    }

    public function testReadmeShowsTheExactPublishedRcAndItsExactInstallCommand(): void
    {
        $readme = self::read('README.md');

        self::assertSame(1, preg_match_all('/composer require maatify\/php-language-core\S*/', $readme, $commands), 'exactly one install command is shown');
        self::assertSame(['composer require maatify/php-language-core:1.0.0-rc.1'], $commands[0], 'the exact published version, never another version or an unversioned command');

        $installation = substr($readme, (int) strpos($readme, "\n## Installation\n"));
        $installation = substr($installation, 0, (int) strpos($installation, '```bash'));
        self::assertStringContainsString('[Packagist](https://packagist.org/packages/maatify/php-language-core)', $installation);
        self::assertStringContainsString('(https://github.com/Maatify-ltd/php-language-core/releases/tag/v1.0.0-rc.1)', $installation);
        self::assertStringContainsString('published 2026-12-16', $installation);
        self::assertStringContainsString('no Stable release line exists yet', $installation);
        self::assertStringContainsString('a release candidate is not a supported Stable line', $installation);
        self::assertStringNotContainsString('only after', $installation, 'the pre-publication condition is gone');
        self::assertStringNotContainsString('Publication State at qualification', $readme);
        self::assertStringNotContainsString('unpublished', $readme);
        self::assertStringNotContainsString('development uses this repository directly', $readme);
    }

    public function testQualityStatusSeparatesHistoricalQualificationFromPresentIntegrationAndPublishedEvidence(): void
    {
        $readme = self::read('README.md');
        $quality = substr($readme, (int) strpos($readme, '## Quality Status'));
        $quality = substr($quality, 0, (int) strpos($quality, '## Development'));
        self::assertStringContainsString('(https://github.com/Maatify-ltd/php-language-core/actions/runs/49799362741)', $quality, 'the exact historical qualification run');
        self::assertStringContainsString('commit `6c1017db754591b8f5f7e274ceefcf08ed81e151`', $quality);
        self::assertStringContainsString('the present integration of `main` is a separate run', $quality);
        self::assertStringContainsString('Published Artifact Verification were verified separately and passed', $quality);
        self::assertStringContainsString('promises no support or availability beyond it', $quality);
        self::assertStringNotContainsString('At the qualification of the artifact', $quality);

        $register = self::read('docs/conformance/STANDARDS_CONFORMANCE_REGISTER.md');
        self::assertStringContainsString('`1.0.0-rc.1` is externally published (2026-12-16)', $register);
        self::assertStringContainsString('published as the pre-release `1.0.0-rc.1`', $register);
        self::assertStringNotContainsString('(as-of statement)', $register);
        self::assertStringNotContainsString('the package is unpublished', $register);
    }

    public function testSecurityLabelsTheReleaseCandidateLifecycleSeparatelyFromTheSupportLines(): void
    {
        $security = self::read('SECURITY.md');
        $support = substr($security, (int) strpos($security, "\n## Supported versions\n"));
        $support = substr($support, 0, (int) strpos($support, "\n## Release artifact lifecycle\n"));
        $lifecycle = substr($security, (int) strpos($security, "\n## Release artifact lifecycle\n"));
        $lifecycle = substr($lifecycle, 0, (int) strpos($lifecycle, "\n## Reporting a vulnerability\n"));

        self::assertNotSame('', trim($support));
        self::assertStringContainsString('no supported Stable release line', $support);
        self::assertStringContainsString('A release candidate is never a supported Stable line', $support);
        self::assertStringNotContainsString('1.0.0-rc.1', $support, 'the supported lines never name the release candidate');
        self::assertStringNotContainsString('as of this artifact', strtolower($support));
        self::assertStringContainsString('`1.0.0-rc.1`', $lifecycle);
        self::assertStringContainsString('has been published (2026-12-16;', $lifecycle);
        self::assertStringContainsString('(https://github.com/Maatify-ltd/php-language-core/releases/tag/v1.0.0-rc.1)', $lifecycle);
        self::assertStringContainsString('did not create a supported Stable line', $lifecycle);
        self::assertStringContainsString('no support guarantee for it', $lifecycle);
        self::assertStringNotContainsString('unpublished', $lifecycle);
        self::assertStringNotContainsString('prepared release candidate', $lifecycle);
    }

    /** @return array<string, array{string, string}> */
    public static function schemaInstallDocuments(): array
    {
        return [
            'README' => ['README.md', 'DATABASE.md'],
            'Usage Guide' => ['docs/guides/USAGE_GUIDE.md', '../../DATABASE.md'],
        ];
    }

    #[DataProvider('schemaInstallDocuments')]
    public function testEverySchemaInstallCommandHasAnAdjacentPrecedingDestructiveWarning(string $document, string $databaseLink): void
    {
        $text = self::read($document);
        $count = preg_match_all('/mysql[^\n]*<\s*schema\/schema\.language_core\.sql/', $text, $commands, PREG_OFFSET_CAPTURE);
        self::assertIsInt($count);
        self::assertGreaterThan(0, $count, $document . ' must retain its installation command');
        foreach ($commands[0] as [$command, $offset]) {
            // Inspect the paragraph immediately before the command's code fence, not an unrelated warning elsewhere.
            $before = (string) preg_replace('/```(?:bash|sh)?\s*$/', '', rtrim(substr($text, 0, $offset)));
            $paragraphs = preg_split('/\n\s*\n/', trim($before));
            self::assertIsArray($paragraphs);
            $warning = end($paragraphs);
            self::assertIsString($warning);
            self::assertMatchesRegularExpression('/fresh database only/i', $warning, $document . ': ' . $command);
            self::assertMatchesRegularExpression('/destructive/i', $warning);
            self::assertStringContainsString('DROP TABLE IF EXISTS', $warning);
            self::assertMatchesRegularExpression('/(removes|deletes|destroys)[^\n]*data/i', $warning);
            self::assertMatchesRegularExpression('/not a migration or upgrade/i', $warning);
            self::assertMatchesRegularExpression('/existing Host[^\n]*own migration/i', $warning);
            self::assertStringContainsString('](' . $databaseLink . ')', $warning);
        }
    }

    public function testReadmePhpRequirementAndBadgeEqualTheComposerConstraint(): void
    {
        $composer = json_decode(self::read('composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        $require = $composer['require'] ?? null;
        self::assertIsArray($require);
        $php = $require['php'] ?? null;
        self::assertIsString($php);

        foreach (['README.md', 'docs/guides/USAGE_GUIDE.md'] as $file) {
            self::assertStringContainsString('`' . $php . '`', self::read($file), $file . ' states the PHP constraint of composer.json');
        }
        self::assertStringContainsString(rawurlencode($php), self::read('README.md'), 'The PHP badge shows the PHP constraint of composer.json');
    }

    public function testTheDocumentedPersistenceStableRangeMatchesComposer(): void
    {
        $composer = json_decode(self::read('composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        $require = $composer['require'] ?? null;
        self::assertIsArray($require);

        self::assertSame('^1.2', $require['maatify/php-persistence'] ?? null);
        self::assertStringContainsString('Stable 1.2.0 or later within 1.x', self::read('README.md'));
        self::assertStringContainsString('Stable 1.2.0 or later within 1.x', self::read('docs/guides/USAGE_GUIDE.md'));
    }

    public function testReadmeLicenseSectionStatesEveryElementTheStandardRequires(): void
    {
        $readme = self::read('README.md');
        $license = substr($readme, (int) strpos($readme, "\n## License\n"));
        $license = substr($license, 0, (int) strpos($license, "\n## Author\n"));

        $normalized = (string) preg_replace('/\s+/', ' ', $license);

        self::assertStringContainsString('This package is proprietary. Obtain written authorization before use by requesting a free license from [support@maatify.dev](mailto:support@maatify.dev).', $normalized, 'authorization required, free of charge, contact');
        self::assertStringContainsString('Include your organization name, if applicable, and an email address for the person who should receive security advisories and critical update notices.', $normalized, 'which details to provide');
        self::assertStringContainsString('Maatify Ltd. uses those details to administer licenses and send those notices.', $normalized, 'why');
        self::assertStringContainsString('See [LICENSE](LICENSE) for the terms.', $normalized);
        self::assertStringContainsString('[![License](https://img.shields.io/badge/License-Proprietary-green)](LICENSE)', $readme);

        $terms = (string) preg_replace('/\s+/', ' ', self::read('LICENSE'));
        self::assertStringContainsString('issues licenses for this software at no charge', $terms, 'LICENSE agrees: free of charge');
        self::assertStringContainsString('To request a license, contact support@maatify.dev', $terms, 'LICENSE agrees: the contact');
        self::assertStringContainsString('uses their designated contact details to administer licenses and send security advisories and critical update notices', $terms, 'LICENSE agrees: what the details are used for');
        self::assertStringNotContainsString('OWNER (register row 5)', $readme);
    }

    public function testReadmeEndsWithTheCanonicalAuthorBlockVerbatimAndTheCanonicalFooter(): void
    {
        $readme = self::read('README.md');

        self::assertStringContainsString("## Author\n\nEngineered by **Mohamed Abdulalim** ([@megyptm](https://github.com/megyptm))<br>\nBackend Lead & Technical Architect<br>\n[https://www.maatify.dev](https://www.maatify.dev)\n", $readme, 'Library Presentation Standard section 17, unaltered');
        self::assertStringNotContainsString('OWNER (register row 33)', $readme);
        self::assertStringEndsWith("---\n\n<div align=\"center\">\n\n[Built with ❤️ by Maatify.dev — Unified Ecosystem for Modern PHP Libraries](https://www.maatify.dev)\n\n</div>\n", $readme);
    }

    /** @return array<string, array{string, string}> */
    public static function governanceFiles(): array
    {
        return [
            'SECURITY.md' => ['SECURITY.md', '# Security Policy'],
            'CODE_OF_CONDUCT.md' => ['CODE_OF_CONDUCT.md', '# Code of Conduct — maatify/php-language-core'],
        ];
    }

    #[DataProvider('governanceFiles')]
    public function testGovernanceFilesStartWithTheTwoIdentityBadges(string $file, string $heading): void
    {
        $expected = $heading . "\n\n"
            . "[![Maatify PHP Language Core](https://img.shields.io/badge/Maatify-PHP_Language_Core-blue?style=for-the-badge)](https://github.com/Maatify-ltd/php-language-core)\n"
            . "[![Maatify Ecosystem](https://img.shields.io/badge/Maatify-Ecosystem-9C27B0?style=for-the-badge)](https://github.com/Maatify-ltd)\n";

        self::assertStringStartsWith($expected, self::read($file));
        self::assertSame(2, substr_count(self::read($file), 'img.shields.io'), 'No third badge without a documented decision.');
    }

    public function testSecurityPolicyDescribesTheReleaseCandidateStateWithoutClaimingASupportedLine(): void
    {
        $security = self::read('SECURITY.md');

        self::assertStringContainsString('no supported Stable release line', $security);
        self::assertStringContainsString('mailto:support@maatify.dev', $security);
        self::assertStringNotContainsString('actively supported release line', $security);
    }

    public function testChangelogDatesThePublishedTargetAndLinksTheActualReleaseWithoutANewVersion(): void
    {
        $changelog = self::read('CHANGELOG.md');

        self::assertMatchesRegularExpression('/^## \[Unreleased\]$/m', $changelog);
        self::assertMatchesRegularExpression('/^## \[1\.0\.0-rc\.1\] - 2026-12-16$/m', $changelog, 'the actual publication date');
        self::assertDoesNotMatchRegularExpression('/^## \[1\.0\.0-rc\.1\]$/m', $changelog);
        self::assertSame(2, preg_match_all('/^## \[/m', $changelog), 'no other version section was added');
        self::assertLessThan((int) strpos($changelog, '## [1.0.0-rc.1]'), (int) strpos($changelog, '## [Unreleased]'), 'Unreleased comes first.');
        self::assertStringContainsString("\n[Unreleased]: https://github.com/Maatify-ltd/php-language-core/compare/v1.0.0-rc.1...HEAD\n", $changelog, 'compare from the actual tag');
        self::assertStringContainsString("\n[1.0.0-rc.1]: https://github.com/Maatify-ltd/php-language-core/releases/tag/v1.0.0-rc.1\n", $changelog, 'the actual Release');
        self::assertStringContainsString('not a supported Stable line', $changelog);
        self::assertStringNotContainsString('carries no date', $changelog);
        self::assertStringContainsString('keepachangelog.com', $changelog);
    }

    public function testLlmsTxtFollowsTheRequiredStructure(): void
    {
        $llms = self::read('llms.txt');
        $lines = explode("\n", rtrim($llms, "\n"));

        self::assertMatchesRegularExpression('/^# .+/', $lines[0]);
        self::assertSame(1, preg_match_all('/^# /m', $llms), 'Exactly one H1.');
        self::assertMatchesRegularExpression('/^> .+/m', $llms);
        self::assertStringContainsString('Visible in repository != supported consumer contract', $llms);
        self::assertLessThan(60, count($lines), 'llms.txt is a map, not the territory.');

        $firstSection = strpos($llms, "\n## ");
        self::assertNotFalse($firstSection);
        self::assertStringNotContainsString("\n### ", substr($llms, 0, $firstSection), 'No headings before the link sections.');

        foreach (['README.md', 'LANGUAGE_CORE_PACKAGE_REFERENCE.md', 'docs/guides/USAGE_GUIDE.md', 'examples/'] as $primary) {
            self::assertStringContainsString('](' . $primary . ')', $llms, $primary . ' must be linked.');
        }
        foreach (['AGENTS.md', '](src/', '](tests/', 'php-engineering-standards', 'docs/decisions', 'docs/conformance'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $llms, $forbidden . ' is not consumer documentation.');
        }
        foreach (explode("\n", $llms) as $line) {
            if (str_starts_with($line, '- ')) {
                self::assertMatchesRegularExpression('/^- \[[^\]]+\]\([^)]+\): .+/', $line, 'Every list item is a described Markdown link.');
            }
        }
    }

    /** @return array<string, array{string}> */
    public static function linkedDocuments(): array
    {
        $cases = [];
        foreach ([...self::LINKED_DOCUMENTS, 'llms.txt'] as $file) {
            $cases[$file] = [$file];
        }

        return $cases;
    }

    #[DataProvider('linkedDocuments')]
    public function testEveryRelativeLinkAndAnchorResolves(string $file): void
    {
        $content = self::read($file);
        self::assertNotSame('', $content, $file . ' is empty');
        $directory = dirname(self::absolute($file));

        preg_match_all('/\]\(([^)\s]+)\)/', $content, $matches);
        foreach ($matches[1] as $link) {
            if (preg_match('/^(https?:|mailto:)/', $link) === 1) {
                continue;
            }
            $path = $link;
            $anchor = null;
            if (str_contains($link, '#')) {
                [$path, $anchor] = explode('#', $link, 2);
            }
            $target = $path === '' ? self::absolute($file) : $directory . '/' . $path;
            self::assertFileExists($target, $file . ' links to a missing path: ' . $link);

            if ($anchor !== null && is_file($target) && str_ends_with($target, '.md')) {
                self::assertContains($anchor, self::anchors((string) file_get_contents($target)), $file . ' links to a missing anchor: ' . $link);
            }
        }
    }

    public function testUsageGuideExplainsFitAndMapsEveryCapabilityToAWalkthroughAndAnExample(): void
    {
        $guide = self::read('docs/guides/USAGE_GUIDE.md');

        foreach (['## When to use this package', '## Requirements', '## Non-goals', '## Capability map'] as $heading) {
            self::assertStringContainsString("\n" . $heading . "\n", $guide, $heading);
        }
        self::assertStringContainsString('Input → Public Call → Result → Boundary', $guide);

        $map = substr($guide, (int) strpos($guide, "\n## Capability map\n"));
        $rows = array_filter(explode("\n", $map), static fn(string $line): bool => str_starts_with($line, '| ') && !str_contains($line, '---') && !str_contains($line, 'Capability |'));
        self::assertGreaterThanOrEqual(5, count($rows), 'The map must cover every material capability.');

        foreach ($rows as $row) {
            self::assertMatchesRegularExpression('/\]\(#[a-z0-9-]+\)/', $row, 'Each capability links to a walkthrough: ' . $row);
            self::assertMatchesRegularExpression('/\]\(\.\.\/\.\.\/examples\/[0-9]{2}-[a-z0-9-]+\.php\)/', $row, 'Each capability links to an example: ' . $row);
        }
        foreach (self::examples() as $example) {
            self::assertStringContainsString('examples/' . basename($example), $guide, basename($example) . ' is not reachable from the guide.');
        }
        self::assertSame(6, preg_match_all('/^- \*\*Input:\*\*/m', $guide), 'Every walkthrough has the four labelled parts.');
        self::assertSame(6, preg_match_all('/^- \*\*Boundary:\*\*/m', $guide));
    }

    public function testLargeIdListDocumentationDistinguishesRepresentationBudgetFromInputCapacity(): void
    {
        $reference = self::read('LANGUAGE_CORE_PACKAGE_REFERENCE.md');
        foreach (['no declared count cap', '65535', 'two reserved LIMIT/OFFSET parameters', 'JSON_TABLE', 'text` consumes two', 'max_allowed_packet', 'never changes the caller\'s prepare mode'] as $contract) {
            self::assertStringContainsString($contract, $reference);
        }
        $criteriaDoc = (new \ReflectionClass(\Maatify\LanguageCore\Management\Criteria\LanguageSearchCriteria::class))->getDocComment();
        self::assertIsString($criteriaDoc);
        self::assertStringContainsString('positive PHP ints', $criteriaDoc);
        self::assertStringContainsString('Server packet and resource limits still apply', $criteriaDoc);
    }

    public function testInitialSettingsContractDocumentsImplementersAndTheRemovedFailureStage(): void
    {
        $method = new \ReflectionMethod(LanguageSettingsRepositoryInterface::class, 'upsert');
        self::assertSame(3, $method->getNumberOfRequiredParameters());
        self::assertCount(4, $method->getParameters());
        $initial = $method->getParameters()[3];
        self::assertSame('initialSortOrder', $initial->getName());
        self::assertNull($initial->getDefaultValue());
        foreach (['LANGUAGE_CORE_PACKAGE_REFERENCE.md', 'docs/guides/USAGE_GUIDE.md'] as $file) {
            $text = self::read($file);
            self::assertStringContainsString('?int $initialSortOrder = null', $text);
            self::assertMatchesRegularExpression('/implementers/i', $text);
            self::assertStringNotContainsString('upsert or the new row\'s sort-position update returns', $text);
        }
        $reference = self::read('LANGUAGE_CORE_PACKAGE_REFERENCE.md');
        self::assertStringContainsString('There is no subsequent sort-position write', $reference);
        self::assertStringContainsString('a failure at the settings upsert leaves no committed identity through `fromPdo` when its rollback is confirmed', $reference);
    }

    public function testTheGuideDistinguishesTheServiceIdFailureFromTheSettingsCommandFailure(): void
    {
        $guide = self::read('docs/guides/USAGE_GUIDE.md');
        $section = substr($guide, (int) strpos($guide, '## Change a language'));
        $section = substr($section, 0, (int) strpos($section, "\n## ", 5));

        self::assertStringContainsString('a service method that takes a language id raises `LanguageNotFoundException` for an id below 1', $section);
        self::assertStringContainsString('`UpdateLanguageSettingsCommand` instead raises `LanguageCoreInvalidArgumentException` when it is built with an id below 1', $section);
        self::assertStringNotContainsString('Boundary:** an id below 1, an unknown language', $section, 'The id contract is not one sentence for every operation.');

        // The behaviour the guide states, pinned here as well as in the command and service unit tests.
        try {
            new UpdateLanguageSettingsCommand(0, TextDirectionEnum::Ltr, null);
            self::fail('The command must reject an id below 1 when it is built.');
        } catch (LanguageCoreInvalidArgumentException) {
            self::addToAssertionCount(1);
        }
        $service = new LanguageManagementService($this->createStub(LanguageRepositoryInterface::class), $this->createStub(LanguageSettingsRepositoryInterface::class));
        $this->expectException(LanguageNotFoundException::class);
        $service->setLanguageActive(0, true);
    }

    public function testFailureDocumentationSeparatesDuplicateConversionFromSharedValidationCodes(): void
    {
        $guide = self::read('docs/guides/USAGE_GUIDE.md');
        $reference = self::read('LANGUAGE_CORE_PACKAGE_REFERENCE.md');
        $serviceDoc = (new \ReflectionClass(LanguageManagementService::class))->getDocComment();
        self::assertIsString($serviceDoc);
        foreach ([$guide, $serviceDoc] as $text) {
            self::assertStringContainsString('1062', $text);
            self::assertStringContainsString('`LanguageAlreadyExistsException`', $text);
            self::assertStringContainsString('all three PDO error modes', $text);
            self::assertStringContainsString('Host warning handler', $text);
            self::assertStringContainsString('Stable Persistence cleanup', $text);
        }
        foreach ([$guide, $reference] as $text) {
            self::assertStringContainsString('`getErrorCode()->getValue()`', $text);
            self::assertStringContainsString('`INVALID_ARGUMENT`', $text);
            self::assertStringContainsString('shared `Maatify\\Exceptions\\Enum\\ErrorCodeEnum`', $text);
            self::assertStringContainsString('declares no error-code methods', $text);
        }
        self::assertStringNotContainsString('`getErrorCode()` returns the package error code (`LanguageCoreErrorCodeEnum`', $guide);
    }

    public function testUsageSuccessAndValidationNotesKeepNoOpAndStorageBoundaries(): void
    {
        $guide = self::read('docs/guides/USAGE_GUIDE.md');
        if (preg_match('/## Change a language\n([\s\S]*?)\n## /', $guide, $match) !== 1) {
            self::fail('The Change a language section must exist before checking its contract');
        }
        $change = $match[1];
        self::assertStringContainsString('`void` on successful completion', $change);
        self::assertStringContainsString('a no-op is a valid success', $change);
        self::assertStringContainsString('does not guarantee a changed row or a later-read snapshot', $change);
        self::assertStringContainsString('F07', $change);
        self::assertStringContainsString('https://github.com/Maatify-ltd/php-language-core/issues/1', $change);
        self::assertStringNotContainsString('the stored language changed and a later read returns it', $change);
        self::assertStringContainsString('an empty icon is normalized to `null`', $guide);

        $reference = self::read('LANGUAGE_CORE_PACKAGE_REFERENCE.md');
        self::assertStringContainsString('raw repositories reject only the literal empty name', $reference);
        self::assertStringContainsString('Commands and the service additionally reject blank names', $reference);
        self::assertStringNotContainsString('A failed query never looks like an empty result, subject to', $reference);
    }

    public function testThePackageReferenceDescribesNoRegistryLockNorMaximum(): void
    {
        $reference = self::read('LANGUAGE_CORE_PACKAGE_REFERENCE.md');

        foreach (['registry lock', 'createUnlessFull', 'LanguageRegistryLimit', 'LANGUAGE_REGISTRY_LIMIT_EXCEEDED'] as $removed) {
            self::assertStringNotContainsString($removed, $reference, 'The Package Reference must not describe the removed ' . $removed . '.');
        }

        $changelog = self::read('CHANGELOG.md');
        self::assertStringNotContainsString('createUnlessFull` still', $changelog, 'The Changelog must not say the removed createUnlessFull still exists.');
    }

    public function testTheSearchPageIsDocumentedAsAContractApartReturningThePersistencePageNotAPackageCopy(): void
    {
        $reference = self::read('LANGUAGE_CORE_PACKAGE_REFERENCE.md');
        $guide = self::read('docs/guides/USAGE_GUIDE.md');

        self::assertStringContainsString('`Repository\\LanguageSearchPageReaderInterface`', $reference);
        self::assertStringContainsString('returns the paginator\'s own `PageResultDTO` (no package copy)', $reference);
        self::assertStringContainsString('`LanguageSearchCriteria::$order` does not apply to a page', $reference);
        self::assertStringContainsString('`searchPage` returns `maatify/php-persistence`\'s `PageResultDTO`', $guide);
        foreach (['LANGUAGE_CORE_PACKAGE_REFERENCE.md' => $reference, 'docs/guides/USAGE_GUIDE.md' => $guide] as $file => $text) {
            self::assertStringNotContainsString('pagination of the search (tracked', $text, $file . ' must not call the paged search future work.');
            self::assertStringNotContainsString('Pagination of the search is tracked', $text, $file . ' must not call the paged search future work.');
        }
    }

    public function testThePageOrderIsDescribedAsTheRealOneAndTheWholeSetContractPointsToThePagedRead(): void
    {
        $pageContract = self::read('src/Repository/LanguageSearchPageReaderInterface.php');
        $wholeSetContract = self::read('src/Repository/LanguageSearchReaderInterface.php');
        $guide = self::read('docs/guides/USAGE_GUIDE.md');
        $test = self::read('tests/Integration/LanguageSearchPageIntegrationTest.php');

        // PdoPaginator drops a tie-breaker equal to the primary key: a sort by `id` is `id` in the chosen direction only.
        self::assertStringNotContainsString('every order ends with `id` ascending', $pageContract);
        self::assertStringContainsString('a sort by `id` follows the chosen direction alone', $pageContract);
        self::assertStringNotContainsString('every order ends with `id`, and', $guide);
        self::assertStringContainsString('a sort by `id` follows the chosen direction alone', $guide);

        self::assertStringNotContainsString('tracked in private integration record', $wholeSetContract, 'The paged read exists: the whole-set contract points to it.');
        self::assertStringContainsString('`LanguageSearchPageReaderInterface::searchPage`', $wholeSetContract);

        self::assertStringNotContainsString('`LanguageSearchReaderInterface::searchPage`', $test, 'searchPage belongs to LanguageSearchPageReaderInterface.');
    }

    public function testTheSearchPageContractStatesTheIndependentNormalizationTheFailureCauseAndTheLimitOfRepeatability(): void
    {
        $pageContract = self::read('src/Repository/LanguageSearchPageReaderInterface.php');
        $reference = self::read('LANGUAGE_CORE_PACKAGE_REFERENCE.md');
        $guide = self::read('docs/guides/USAGE_GUIDE.md');

        foreach (['the sort key and the sort direction fall back independently' => [$pageContract, $reference, $guide]] as $phrase => $texts) {
            foreach ($texts as $text) {
                self::assertStringContainsString($phrase, $text);
            }
        }
        self::assertStringNotContainsString('so a page is repeatable', $pageContract, 'A deterministic order does not make pages consistent under concurrent writes.');
        self::assertStringContainsString('rows written between two page reads can move between pages', $pageContract);
        self::assertStringNotContainsString('(anything else falls back to `sort_order` ascending)', $guide);

        self::assertStringContainsString('`PaginationExecutionException` directly (no package wrapper', $pageContract);

        self::assertMatchesRegularExpression('/\| `searchPage`[^\n]*no package wrapper/', $reference, 'The searchPage table row must state direct propagation with no package wrapper.');
        self::assertStringContainsString('`PaginationExecutionException`', $reference);

        self::assertMatchesRegularExpression('/\| A read that ends with an error code instead[^\n]*`searchPage`[^\n]*`PaginationExecutionException`/', $reference, 'The fetch row must say what searchPage keeps as the cause.');

        $storage = self::read('src/Exception/LanguageStorageException.php');
        self::assertStringContainsString('Actual `maatify/php-persistence` execution failures during pagination and sort-order operations', $storage);
        $register = self::read('docs/conformance/STANDARDS_CONFORMANCE_REGISTER.md');
        self::assertMatchesRegularExpression('/\| 25 \|[^\n]*`searchPage`[^\n]*`PaginationExecutionException`/', $register);

        foreach ([$pageContract, $reference] as $text) {
            self::assertStringContainsString('When sorted by `sort_order`, a language without a settings row sorts as the database sorts NULL', $text);
        }
        self::assertStringContainsString('The package guarantees no snapshot', $pageContract);
        self::assertStringContainsString('a transaction at a suitable isolation level', $pageContract);
        self::assertStringContainsString('The package guarantees no snapshot', $reference);
    }

    public function testTheGuideStatesThatTheRegistryHasNoMaximumAndTheTransactionNonGoalPrecisely(): void
    {
        $guide = self::read('docs/guides/USAGE_GUIDE.md');

        self::assertStringContainsString('`listActive` returns every active language, never a truncated list', $guide);
        self::assertStringContainsString('The registry has no declared maximum: a language is never refused because the registry already holds many.', $guide);
        self::assertStringContainsString('There is no declared maximum: `search` and `listAllWithContext` return every row they select, and `count` is only a number.', $guide);
        self::assertStringNotContainsString('LanguageRegistryLimit', $guide, 'The cap and its exception are gone.');
        self::assertStringNotContainsString('above 100 languages', $guide);
        self::assertStringNotContainsString('more than 100', $guide);

        self::assertStringContainsString('`createLanguage` runs in one transaction through `LanguageManagementService::fromPdo($pdo)`', $guide);
        self::assertStringContainsString('The sort-order move joins an open transaction (with a savepoint) and opens its own only when none is open', $guide);
        self::assertStringNotContainsString('- No transaction of its own:', $guide, 'The non-goal is not absolute: the sort-order move may open one.');
    }

    public function testLocalParityGuideDocumentsResolutionsAndRequiredGateCommands(): void
    {
        $guide = self::read('CONTRIBUTING.md');
        foreach ([
            'composer validate --strict',
            'composer update --prefer-dist --no-progress',
            'composer update --prefer-lowest --prefer-stable --prefer-dist --no-progress',
            'composer check-platform-reqs',
            'composer audit --abandoned=fail',
            'php scripts/verify-php-floor.php',
            'scripts/verify-composer-capability.sh',
            'composer check:static',
            'composer lint:workflows',
        ] as $command) {
            self::assertStringContainsString($command, $guide);
        }
        foreach (['mariadb:11.8', 'mysql:8.4'] as $image) {
            foreach (['test', 'verify:consumer', 'verify:examples'] as $command) {
                self::assertStringContainsString('LANGUAGE_CORE_INTEGRATION_DB_IMAGE=' . $image . ' composer ' . $command, $guide);
            }
        }
        $readme = self::read('README.md');
        self::assertStringContainsString('(CONTRIBUTING.md#local-verification)', $readme);
        if (preg_match('/^\| `composer test` \| (.+)$/m', $readme, $suiteRow) !== 1) {
            self::fail('The README must document the complete-suite command.');
        }
        foreach (['Unit', 'Integration'] as $suite) {
            self::assertStringContainsString($suite, $suiteRow[1]);
        }
        if (preg_match('/^\| `composer verify:package-boundary` \| (.+)$/m', $readme, $boundaryRow) !== 1) {
            self::fail('The README must document the package-boundary command.');
        }
        foreach (['Host', '`src/`', '`tests/`', '`examples/`'] as $scope) {
            self::assertStringContainsString($scope, $boundaryRow[1]);
        }
    }

    public function testReadmeDevelopmentTableListsEveryComposerScriptTheWorkflowCalls(): void
    {
        $readme = self::read('README.md');
        $development = substr($readme, (int) strpos($readme, "\n## Development\n"));
        $development = substr($development, 0, (int) strpos($development, "\n## License\n"));

        $composer = json_decode(self::read('composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        $scripts = $composer['scripts'] ?? null;
        self::assertIsArray($scripts);
        foreach (array_keys($scripts) as $name) {
            self::assertStringContainsString('composer ' . $name, $development, 'The Development table must list `composer ' . $name . '`.');
        }
        self::assertStringContainsString('composer validate --strict', $development);
    }

    public function testExamplesUseTheProductionAutoloadAndThePublicApiOnly(): void
    {
        foreach (self::examples() as $example) {
            $code = (string) file_get_contents($example);
            $name = basename($example);

            self::assertStringContainsString("require __DIR__ . '/../vendor/autoload.php';", $code, $name . ' must use the Composer autoloader.');
            self::assertStringNotContainsString('Maatify\\LanguageCore\\Tests\\', $code, $name);
            self::assertDoesNotMatchRegularExpression('/require(_once)?\s+[^;]*src\//', $code, $name . ' must not include source files directly.');
        }
    }

    /** @return array<string, array{string}> */
    public static function exampleFiles(): array
    {
        return [
            '01' => ['examples/01-create-and-read.php'],
            '02' => ['examples/02-manage-languages.php'],
            '03' => ['examples/03-search-and-context.php'],
            '04' => ['examples/04-handle-failures.php'],
            '05' => ['examples/05-caller-owned-transaction.php'],
        ];
    }

    #[DataProvider('exampleFiles')]
    public function testEveryExampleRequiresAnEmptyRegistryAndNeverReplacesRows(string $example): void
    {
        $source = self::read($example);

        self::assertStringContainsString('requires an empty language registry', $source);
        self::assertStringContainsString('maa_language_core_languages', $source, 'The guard reads the identity table.');
        self::assertStringContainsString('maa_language_core_language_settings', $source, 'The guard reads the settings table.');
        self::assertStringNotContainsString('REPLACE INTO', $source, 'REPLACE deletes and re-creates an existing row.');
        self::assertStringNotContainsString('DELETE FROM', $source);
        self::assertStringNotContainsString('DROP TABLE', $source, 'Only the example runner drops tables, and only on the disposable database.');
        self::assertStringContainsString('LANGUAGE_CORE_EXAMPLE_DSN', $source);
    }

    public function testPackageReferenceStatesTheRealPublicationStatusAndShipsNoContainerAssumption(): void
    {
        $reference = self::read('LANGUAGE_CORE_PACKAGE_REFERENCE.md');

        self::assertStringNotContainsString('$container->get', $reference, 'The package ships no container; examples must not assume one.');
        self::assertStringContainsString('The package contains no DI wiring and no HTTP controller.', $reference);
    }

    /** @return list<string> absolute paths of the root examples */
    private static function examples(): array
    {
        $files = glob(self::absolute('examples') . '/[0-9][0-9]-*.php');

        return $files === false ? [] : $files;
    }

    /** @return list<string> GitHub-style heading anchors of a Markdown document */
    private static function anchors(string $markdown): array
    {
        $anchors = [];
        foreach (explode("\n", $markdown) as $line) {
            if (preg_match('/^#{1,6}\s+(.+?)\s*$/', $line, $match) === 1) {
                $slug = strtolower((string) preg_replace('/[^\p{L}\p{N}\s-]/u', '', $match[1]));
                $anchors[] = (string) preg_replace('/\s+/', '-', trim($slug));
            }
        }

        return $anchors;
    }

    private static function absolute(string $relative): string
    {
        return dirname(__DIR__, 3) . '/' . $relative;
    }

    private static function read(string $relative): string
    {
        $content = file_get_contents(self::absolute($relative));
        if ($content === false) {
            self::fail('Cannot read ' . $relative);
        }

        return $content;
    }
}
