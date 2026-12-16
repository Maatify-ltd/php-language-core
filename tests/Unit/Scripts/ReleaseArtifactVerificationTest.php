<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Scripts;

use InvalidArgumentException;
use Maatify\LanguageCore\Tests\Support\ProcessRunner;
use Maatify\LanguageCore\Tests\Support\QualificationFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReleaseArtifactPolicy;
use ReleaseArtifactVerifier;
use ReleaseCommandRunner;
use ReleaseVerificationRefused;

require_once dirname(__DIR__, 3) . '/scripts/lib/ReleaseArtifactVerifier.php';

/**
 * Release Artifact Verification, mechanical component A (CI Workflow Standard §2.5; Testing Standard §4.5).
 *
 * Every case builds its own qualification state in a throw-away repository (no live documents, no network, no local
 * release tag), runs the real verifier with a real `git archive` and a real `composer archive`, and asserts
 * completeness and correspondence of the evidence: never a reviewer's judgement.
 */
final class ReleaseArtifactVerificationTest extends TestCase
{
    /** @var list<string> */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            ReleaseCommandRunner::removeTree($path);
        }
        $this->cleanup = [];
    }

    public function testAQualifiedCandidateIsMechanicallyVerifiedAndItsEvidenceBindsEveryArchive(): void
    {
        $evidence = $this->verify();

        self::assertSame('PASS', $evidence['mechanical'], implode("\n", $this->failures($evidence)));
        self::assertSame([], $evidence['failures']);
        self::assertSame(QualificationFixture::TARGET, $evidence['target']);
        self::assertSame($this->sha, $evidence['sha']);
        self::assertSame(QualificationFixture::git($this->root, ['rev-parse', 'HEAD^{tree}']), $evidence['tree']);

        $directory = $this->evidenceDirectory;
        $archives = $evidence['archives'];
        self::assertIsArray($archives);
        foreach (['git', 'composer'] as $name) {
            $archive = $archives[$name];
            self::assertIsArray($archive);
            self::assertSame(hash_file('sha256', $directory . '/' . $name . '-archive.tar'), $archive['sha256'], $name . ' archive hash is the retained archive');
            self::assertFileExists($directory . '/' . $name . '-archive.listing');
            $files = $archive['files'];
            self::assertIsArray($files);
            foreach (QualificationFixture::policy()->requiredFiles as $required) {
                self::assertSame(hash('sha256', QualificationFixture::files()[$required]), $files[$required] ?? null, $name . ' ' . $required);
            }
        }
        self::assertSame(hash('sha256', QualificationFixture::files()['README.md']), QualificationFixture::map($evidence['releaseFacing'] ?? null)['README.md'] ?? null);
        self::assertSame($evidence, json_decode((string) file_get_contents($directory . '/release-artifact-evidence.json'), true));
        self::assertStringContainsString('NOT a Release Artifact Verification PASS', ReleaseArtifactPolicy::text($evidence['status']));
    }

    public function testEveryComponentIsReportedAndTheSemanticOnesAreLeftToTheLead(): void
    {
        $evidence = $this->verify();

        $byId = [];
        foreach ($this->components($evidence) as $component) {
            $byId[ReleaseArtifactPolicy::text($component['id'])] = $component;
        }
        self::assertSame(['RP-MANIFEST', 'RP-FILES', 'RP-DIST', 'RP-CL-STRUCT', 'RP-ID-TARGET', 'RP-INSTALL', 'RP-SEC-LIFECYCLE', 'RP-NO-FALSE-PUB', 'RP-TIME-SCOPE', 'RP-CL-SEMANTIC'], array_keys($byId));
        foreach (['RP-MANIFEST', 'RP-FILES', 'RP-DIST', 'RP-CL-STRUCT'] as $id) {
            self::assertSame(['A', 'PASS', 'NOT-REQUIRED'], [$byId[$id]['proof'], $byId[$id]['mechanical'], $byId[$id]['semantic']], $id);
        }
        foreach (['RP-ID-TARGET', 'RP-INSTALL', 'RP-SEC-LIFECYCLE'] as $id) {
            self::assertSame('A+B', $byId[$id]['proof'], $id);
            self::assertSame('PASS', $byId[$id]['mechanical'], $id);
            self::assertStringStartsWith('LEAD-REQUIRED', ReleaseArtifactPolicy::text($byId[$id]['semantic']), $id);
        }
        foreach (['RP-NO-FALSE-PUB', 'RP-TIME-SCOPE', 'RP-CL-SEMANTIC'] as $id) {
            self::assertSame(['B', 'NOT-APPLICABLE'], [$byId[$id]['proof'], $byId[$id]['mechanical']], $id);
        }
    }

    public function testAFalsePublicationClaimIsNotDecidedByTheToolBecauseThatIsSemantic(): void
    {
        $readme = (string) QualificationFixture::files()['README.md'] . "\nVersion 1.2.3 is published, latest and officially supported.\n";

        $evidence = $this->verify(['README.md' => $readme]);

        self::assertSame('PASS', $evidence['mechanical'], 'No regex decides RP-NO-FALSE-PUB: the Lead does.');
        foreach ($this->components($evidence) as $component) {
            if ($component['id'] === 'RP-NO-FALSE-PUB') {
                self::assertSame('LEAD-REQUIRED (not evaluated by this tool)', $component['semantic']);
            }
        }
    }

    public function testACodeExampleThatLooksLikeAHeadingIsNeverReadAsChangelogStructure(): void
    {
        $changelog = "# Changelog\n\n## [Unreleased]\n\n## [1.2.3]\n\n- Change.\n\n```markdown\n## [9.9.9] - 2030-01-01\n## [1.2.3] - 2030-01-01\n```\n";

        $evidence = $this->verify(['CHANGELOG.md' => $changelog]);

        self::assertSame('PASS', $evidence['mechanical'], implode("\n", $this->failures($evidence)));
    }

    // ----- required and prohibited files, per archive -----------------------------------------------------------

    public function testARequiredFileMissingFromOnlyTheComposerArchiveIsReportedForThatArchive(): void
    {
        $manifest = (string) json_encode(['name' => QualificationFixture::PACKAGE, 'type' => 'library', 'archive' => ['exclude' => ['/LICENSE']]], JSON_UNESCAPED_SLASHES);

        $evidence = $this->verify(['composer.json' => $manifest]);

        self::assertSame('FAIL', $evidence['mechanical']);
        self::assertFailure($evidence, 'RP-FILES', 'composer archive', 'LICENSE');
        self::assertNoFailure($evidence, 'git archive');
        self::assertSame(['/LICENSE'], QualificationFixture::map(QualificationFixture::map($evidence['archiveRules'] ?? null)['composerArchiveKey'] ?? null)['exclude'] ?? null, 'the archive rule that caused it is retained as evidence');
    }

    public function testAnExportRuleThatRemovesARequiredFileFailsBothArchives(): void
    {
        $evidence = $this->verify(['.gitattributes' => "LICENSE export-ignore\n"]);

        self::assertSame('FAIL', $evidence['mechanical']);
        self::assertFailure($evidence, 'RP-FILES', 'git archive', 'LICENSE');
        self::assertFailure($evidence, 'RP-FILES', 'composer archive', 'LICENSE');
        self::assertSame(['LICENSE export-ignore'], QualificationFixture::map($evidence['archiveRules'] ?? null)['gitattributes'] ?? null);
    }

    public function testAFileOfARequiredDirectoryRemovedByAnExclusionRuleFails(): void
    {
        $evidence = $this->verify(['src/Internal.php' => "<?php\n", '.gitattributes' => "src/Internal.php export-ignore\n"]);

        self::assertSame('FAIL', $evidence['mechanical']);
        self::assertFailure($evidence, 'RP-FILES', 'required directory', 'src/Internal.php');
    }

    public function testARequiredFileAbsentFromTheCommitTreeFails(): void
    {
        $evidence = $this->verify(['LICENSE' => null]);

        self::assertSame('FAIL', $evidence['mechanical']);
        self::assertFailure($evidence, 'RP-FILES', 'absent from the commit tree', 'LICENSE');
    }

    public function testAConditionalFileIsRequiredWhenTheTreeHasItAndAnExclusionRemovesIt(): void
    {
        $evidence = $this->verify(['DEPRECATIONS.md' => "# Deprecations\n", '.gitattributes' => "DEPRECATIONS.md export-ignore\n"]);

        self::assertSame('FAIL', $evidence['mechanical']);
        self::assertFailure($evidence, 'RP-FILES', 'DEPRECATIONS.md');
    }

    /** @return array<string, array{string, string}> */
    public static function prohibitedPaths(): array
    {
        // One representative per kind of archive-visible path; the complete pattern list is covered without a build below.
        return [
            'vendor directory' => ['vendor/autoload.php', "x\n"],
            'lock file' => ['composer.lock', '{}'],
            'environment file' => ['.env', "x\n"],
            'private key' => ['keys/server.pem', "x\n"],
        ];
    }

    /** @return array<string, array{string, bool}> */
    public static function pathClassification(): array
    {
        return [
            'vendor' => ['vendor/autoload.php', true],
            'nested vendor' => ['packages/vendor/x.php', true],
            'lock' => ['composer.lock', true],
            'env' => ['.env', true],
            'env variant' => ['config/.env.production', true],
            'pem' => ['keys/server.PEM', true],
            'key' => ['a/b.key', true],
            'ssh key' => ['id_rsa', true],
            'ssh public key' => ['.ssh/id_ed25519.pub', true],
            'credentials' => ['credentials.json', true],
            'secrets' => ['config/secrets.yml', true],
            'idea' => ['.idea/workspace.xml', true],
            'vscode' => ['.vscode/settings.json', true],
            'ds store' => ['docs/.DS_Store', true],
            'cs cache' => ['.php-cs-fixer.cache', true],
            'phpunit cache' => ['.phpunit.cache/test-results', true],
            'local task artifact' => ['.claude/settings.local.json', true],
            'swap file' => ['src/A.php.swp', true],
            'backup file' => ['README.md~', true],
            'git metadata' => ['.git/config', true],
            'a source file' => ['src/Management/Service/LanguageManagementService.php', false],
            'a word that only contains vendor' => ['docs/vendoring.md', false],
            'a class named Vendor' => ['src/Vendor/Thing.php', false],
            'the manifest' => ['composer.json', false],
            'the env example' => ['docs/environment.md', false],
            'a test' => ['tests/Unit/CredentialsTest.php', false],
        ];
    }

    #[DataProvider('pathClassification')]
    public function testTheProhibitedPathPatternsClassifyEveryKindOfPath(string $path, bool $prohibited): void
    {
        self::assertSame($prohibited, \ReleaseArtifactPolicy::isProhibited($path), $path);
    }

    #[DataProvider('prohibitedPaths')]
    public function testAProhibitedPathIsRejectedInTheTreeAndInBothArchives(string $path, string $content): void
    {
        $evidence = $this->verify([$path => $content]);

        self::assertSame('FAIL', $evidence['mechanical']);
        self::assertFailure($evidence, 'RP-FILES', 'commit tree tracks a prohibited path', $path);
        self::assertFailure($evidence, 'RP-FILES', 'prohibited path is part of the git archive', $path);
        self::assertFailure($evidence, 'RP-FILES', 'prohibited path is part of the composer archive', $path);
    }

    public function testAProhibitedFileIntroducedIntoOnlyTheGitArchiveIsAttributedToIt(): void
    {
        $evidence = $this->verify([], gitTamper: 'add:.env');

        self::assertSame('FAIL', $evidence['mechanical']);
        self::assertFailure($evidence, 'RP-FILES', 'prohibited path is part of the git archive', '.env');
        self::assertFailure($evidence, 'RP-DIST', 'git archive', 'not in the commit tree');
        self::assertNoFailure($evidence, 'composer archive');
    }

    public function testARequiredFileRemovedFromOnlyTheGitArchiveIsAttributedToIt(): void
    {
        $evidence = $this->verify([], gitTamper: 'remove:LICENSE');

        self::assertSame('FAIL', $evidence['mechanical']);
        self::assertFailure($evidence, 'RP-FILES', 'missing from the git archive', 'LICENSE');
        self::assertNoFailure($evidence, 'composer archive');
    }

    public function testCorruptedBytesInOnlyTheComposerArchiveAreDetectedAgainstTheTree(): void
    {
        $evidence = $this->verify([], composerTamper: 'corrupt:README.md');

        self::assertSame('FAIL', $evidence['mechanical']);
        self::assertFailure($evidence, 'RP-DIST', 'composer archive', 'bytes differ from the commit tree: README.md');
        self::assertFailure($evidence, 'RP-DIST', 'different bytes', 'README.md');
        self::assertNoFailure($evidence, 'git archive:');
    }

    public function testAnArchivedFileThatIsNotInTheCommitIsRejected(): void
    {
        $evidence = $this->verify([], composerTamper: 'add:injected.txt');

        self::assertSame('FAIL', $evidence['mechanical']);
        self::assertFailure($evidence, 'RP-DIST', 'composer archive', 'not in the commit tree: injected.txt');
    }

    public function testDevelopmentOnlyPathsExcludedFromBothArchivesPass(): void
    {
        $evidence = $this->verify(['.dev/notes.md' => "# Notes\n", 'DEV.md' => "# Dev\n", '.gitattributes' => "/.dev/ export-ignore\n/DEV.md export-ignore\n"]);

        self::assertSame('PASS', $evidence['mechanical'], implode("\n", $this->failures($evidence)));
        $archives = QualificationFixture::map($evidence['archives'] ?? null);
        foreach (['git', 'composer'] as $name) {
            $files = QualificationFixture::map(QualificationFixture::map($archives[$name] ?? null)['files'] ?? null);
            self::assertArrayNotHasKey('.dev/notes.md', $files, $name);
            self::assertArrayNotHasKey('DEV.md', $files, $name);
            self::assertArrayHasKey('LICENSE', $files, 'the exclusion keeps every required file: ' . $name);
        }
    }

    public function testDevelopmentOnlyPathsThatEnterAnArchiveAreRejectedPerArchive(): void
    {
        $both = $this->verify(['.dev/notes.md' => "# Notes\n", 'DEV.md' => "# Dev\n"]);
        self::assertSame('FAIL', $both['mechanical']);
        foreach (['git', 'composer'] as $name) {
            self::assertFailure($both, 'RP-FILES', 'repository-development path is part of the ' . $name . ' archive', '.dev');
            self::assertFailure($both, 'RP-FILES', 'repository-development path is part of the ' . $name . ' archive', 'DEV.md');
        }

        $gitOnly = $this->verify([], gitTamper: 'add:DEV.md');
        self::assertFailure($gitOnly, 'RP-FILES', 'development path is part of the git archive', 'DEV.md');
        self::assertNoFailure($gitOnly, 'development path is part of the composer archive');
    }

    public function testALinkIntoAnExcludedDevelopmentPathBreaksTheDistributedDocumentation(): void
    {
        $evidence = $this->verify([
            'README.md' => (string) QualificationFixture::files()['README.md'] . "\nSee the [rules](DEV.md).\n",
            'DEV.md' => "# Dev\n",
            '.gitattributes' => "/DEV.md export-ignore\n",
        ]);

        self::assertSame('FAIL', $evidence['mechanical']);
        self::assertFailure($evidence, 'RP-FILES', 'git archive', 'README.md', 'DEV.md');
        self::assertFailure($evidence, 'RP-FILES', 'composer archive', 'README.md', 'DEV.md');
    }

    public function testEveryDistributedDocumentIsLinkCheckedNotOnlyTheMainOnes(): void
    {
        $evidence = $this->verify(['docs/notes.md' => "[gone](../missing.md)\n"]);

        self::assertSame('FAIL', $evidence['mechanical']);
        self::assertFailure($evidence, 'RP-FILES', 'docs/notes.md', '../missing.md');
    }

    public function testARelativeLinkThatDoesNotResolveInsideTheArchivesIsRejected(): void
    {
        $readme = (string) QualificationFixture::files()['README.md'] . "\nSee [missing](docs/MISSING.md) and [outside](../escape.md).\n";

        $evidence = $this->verify(['README.md' => $readme]);

        self::assertSame('FAIL', $evidence['mechanical']);
        self::assertFailure($evidence, 'RP-FILES', 'git archive', 'docs/MISSING.md');
        self::assertFailure($evidence, 'RP-FILES', 'composer archive', '../escape.md');
    }

    // ----- manifest, changelog, identity, install, security ----------------------------------------------------

    public function testTheManifestMustNameThePackageAndNotHardCodeAVersion(): void
    {
        $other = $this->verify(['composer.json' => (string) json_encode(['name' => 'example/other', 'type' => 'library'])]);
        self::assertFailure($other, 'RP-MANIFEST', 'example/other');

        $versioned = $this->verify(['composer.json' => (string) json_encode(['name' => QualificationFixture::PACKAGE, 'version' => '1.2.2'])]);
        self::assertFailure($versioned, 'RP-MANIFEST', 'must not hard-code a "version"');

        $broken = $this->verify(['composer.json' => '{not json']);
        self::assertFailure($broken, 'RP-MANIFEST', 'not a valid JSON');
        self::assertFailure($broken, 'RP-DIST', 'composer archive could not be produced');
    }

    /** @return array<string, array{string, string}> */
    public static function changelogs(): array
    {
        return [
            'dated target' => ["# Changelog\n\n## [Unreleased]\n\n## [1.2.3] - 2030-01-01\n\n- A.\n", 'not undated'],
            'duplicated target' => ["# Changelog\n\n## [Unreleased]\n\n## [1.2.3]\n\n- A.\n\n## [1.2.3]\n", 'found 2'],
            'missing target' => ["# Changelog\n\n## [Unreleased]\n\n- A.\n", 'found 0'],
            'target only inside a code example' => ["# Changelog\n\n## [Unreleased]\n\n```markdown\n## [1.2.3]\n```\n", 'found 0'],
            'an older release above the target' => ["# Changelog\n\n## [Unreleased]\n\n## [1.2.2]\n\n## [1.2.3]\n", 'newest release section'],
            'unreleased below the target' => ["# Changelog\n\n## [1.2.3]\n\n## [Unreleased]\n", 'precede'],
        ];
    }

    #[DataProvider('changelogs')]
    public function testTheChangelogMustCarryTheExactUndatedTargetSectionOnceAtTheTop(string $changelog, string $expected): void
    {
        $evidence = $this->verify(['CHANGELOG.md' => $changelog]);

        self::assertSame('FAIL', $evidence['mechanical']);
        self::assertFailure($evidence, 'RP-CL-STRUCT', $expected);
    }

    public function testTheChangelogMayOmitAnEmptyUnreleasedSection(): void
    {
        $evidence = $this->verify(['CHANGELOG.md' => "# Changelog\n\n## [1.2.3]\n\n- A.\n"]);

        self::assertSame('PASS', $evidence['mechanical'], implode("\n", $this->failures($evidence)));
    }

    /** @return array<string, array{string, string}> */
    public static function readmes(): array
    {
        return [
            'no install command' => ["# Example Package v1.2.3\n", 'does not show the exact installation command'],
            'previous release as the install command' => ["# Example Package v1.2.3\n\n`composer require example/example-package:1.2.2`\n", 'not the target'],
            'an unversioned install command beside the exact one' => ["# Example Package v1.2.3\n\n`composer require example/example-package:1.2.3` or `composer require example/example-package`\n", 'no exact version'],
        ];
    }

    #[DataProvider('readmes')]
    public function testTheReadmeMustShowOnlyTheExactInstallationTarget(string $readme, string $expected): void
    {
        $evidence = $this->verify(['README.md' => $readme]);

        self::assertSame('FAIL', $evidence['mechanical']);
        self::assertFailure($evidence, 'RP-INSTALL', $expected);
    }

    public function testEveryIdentityDocumentMustNameTheExactTarget(): void
    {
        $evidence = $this->verify(['llms.txt' => "# Example Package\n\n> Not published yet.\n"]);

        self::assertSame('FAIL', $evidence['mechanical']);
        self::assertFailure($evidence, 'RP-ID-TARGET', 'llms.txt', '1.2.3');
    }

    /** @return array<string, array{string, string}> */
    public static function securityPolicies(): array
    {
        return [
            'no lifecycle section' => ["# Security Policy\n\n## Supported versions\n\nNone.\n", 'Release artifact lifecycle'],
            'lifecycle section without the target' => ["# Security Policy\n\n## Supported versions\n\nNone. 1.2.3 is a target.\n\n## Release artifact lifecycle\n\nA release candidate is being prepared.\n", 'does not name the exact target'],
            'no supported versions section' => ["# Security Policy\n\n## Release artifact lifecycle\n\n1.2.3 target.\n", 'Supported versions'],
        ];
    }

    #[DataProvider('securityPolicies')]
    public function testSecurityMustLabelTheArtifactLifecycleSeparatelyFromTheSupportLines(string $security, string $expected): void
    {
        $evidence = $this->verify(['SECURITY.md' => $security]);

        self::assertSame('FAIL', $evidence['mechanical']);
        self::assertFailure($evidence, 'RP-SEC-LIFECYCLE', $expected);
    }

    /** @return array<string, array{string, string}> a text that names only ANOTHER version, and the target it must not satisfy */
    public static function adjacentVersions(): array
    {
        return [
            'a longer last number' => ['1.2.30', '1.2.3'],
            'a longer first number' => ['11.2.3', '1.2.3'],
            'a fourth component' => ['1.2.3.4', '1.2.3'],
            'the same release candidate of the stable target' => ['1.2.3-rc.1', '1.2.3'],
            'a build suffix glued to the target' => ['1.2.3x', '1.2.3'],
            'a longer pre-release number' => ['1.2.3-rc.10', '1.2.3-rc.1'],
            'a longer pre-release number with v' => ['v1.2.3-rc.10', '1.2.3-rc.1'],
            'a terminal substring of another target' => ['21.2.3-rc.1', '1.2.3-rc.1'],
            'a pre-release continuation' => ['1.2.3-rc.1.5', '1.2.3-rc.1'],
            'a dev suffix' => ['1.2.3-rc.1-dev', '1.2.3-rc.1'],
        ];
    }

    #[DataProvider('adjacentVersions')]
    public function testTheExactTargetIsRecognisedAsAWholeVersionNotAsASubstringOfAnotherVersion(string $other, string $target): void
    {
        self::assertFalse(ReleaseArtifactPolicy::namesTarget('Status: ' . $other . ' is a release target.', $target), $other);
        self::assertFalse(ReleaseArtifactPolicy::namesTarget($other, $target));
    }

    /** @return array<string, array{string}> */
    public static function legitimateNamings(): array
    {
        return ['a sentence period' => ['Status: 1.2.3. Next.'], 'a v prefix' => ['the tag v1.2.3 was prepared'], 'code' => ['`1.2.3`'], 'bold' => ['**1.2.3**'], 'a link' => ['[1.2.3](CHANGELOG.md)'], 'a comma' => ['versions 1.2.2, 1.2.3, 1.2.4'], 'a parenthesis' => ['target (1.2.3)'], 'the end of the text' => ['target 1.2.3']];
    }

    #[DataProvider('legitimateNamings')]
    public function testTheExactTargetIsStillRecognisedWhenItIsNamedInProse(string $text): void
    {
        self::assertTrue(ReleaseArtifactPolicy::namesTarget($text, '1.2.3'), $text);
    }

    public function testSecurityAndIdentityDocumentsThatNameOnlyAnAdjacentReleaseCandidateFailTheMechanicalChecks(): void
    {
        $target = QualificationFixture::RC_TARGET;
        $adjacent = str_replace('rc.1', 'rc.10', $target);
        $files = QualificationFixture::files($target);
        $this->prepare();
        $repository = QualificationFixture::repository(['SECURITY.md' => str_replace($target, $adjacent, $files['SECURITY.md']), 'llms.txt' => str_replace($target, $adjacent, $files['llms.txt'])], $target);
        $this->root = $repository['root'];
        $this->sha = $repository['sha'];
        $this->cleanup[] = $this->root;

        $evidence = (new ReleaseArtifactVerifier(QualificationFixture::policy()))->verify($this->root, $target, $this->sha, $this->evidenceDirectory);

        self::assertSame('FAIL', $evidence['mechanical']);
        self::assertFailure($evidence, 'RP-SEC-LIFECYCLE', 'does not name the exact target ' . $target);
        self::assertFailure($evidence, 'RP-ID-TARGET', 'llms.txt does not name the exact target ' . $target);
        $install = array_filter($this->failures($evidence), static fn(string $failure): bool => str_starts_with($failure, 'RP-INSTALL'));
        self::assertSame([], array_values($install), 'the README install command and changelog stay correct, so only the two documents are rejected');
    }

    public function testTheRecordCarriesTheRequiredTreeInventoryAndEveryListingIsTheListingOfItsArchive(): void
    {
        $evidence = $this->verify(['src/Other.php' => "<?php\n\nnamespace Example;\n\nfinal class Other {}\n"]);

        self::assertSame('PASS', $evidence['mechanical']);
        self::assertSame(['src/Example.php', 'src/Other.php'], $evidence['requiredTreeFiles']);
        $archives = $evidence['archives'];
        self::assertIsArray($archives);
        foreach (['git', 'composer'] as $name) {
            $archive = $archives[$name];
            self::assertIsArray($archive);
            $listing = ReleaseArtifactVerifier::normalizeListing(ReleaseCommandRunner::run(['tar', '-tf', $this->evidenceDirectory . '/' . $name . '-archive.tar'])['stdout'], $name);
            self::assertSame(ReleaseArtifactVerifier::listingText($listing), file_get_contents($this->evidenceDirectory . '/' . $name . '-archive.listing'));
            self::assertSame(count($listing), $archive['entryCount']);
        }
        self::assertSame(json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", file_get_contents($this->evidenceDirectory . '/release-artifact-evidence.json'), 'the retained record is exactly the record generated');
    }

    public function testAListingIsTheSortedUnprefixedEntriesAndAnUnsafeEntryIsRefused(): void
    {
        self::assertSame(['a', 'a/b.txt', 'c'], ReleaseArtifactVerifier::normalizeListing("./c\n./a/\n./a/b.txt\n", 'git'));
        $this->expectException(ReleaseVerificationRefused::class);
        ReleaseArtifactVerifier::normalizeListing("a\n../escape\n", 'git');
    }

    // ----- preconditions ------------------------------------------------------------------------------------------

    public function testAnotherCommitThanTheExpectedOneIsRefusedBeforeAnythingIsBuilt(): void
    {
        $this->prepare();

        $this->expectException(ReleaseVerificationRefused::class);
        $this->expectExceptionMessage('HEAD is ' . $this->sha . ' but the expected commit is ' . str_repeat('a', 40));
        (new ReleaseArtifactVerifier(QualificationFixture::policy()))->verify($this->root, QualificationFixture::TARGET, str_repeat('a', 40), $this->evidenceDirectory);
    }

    public function testAModifiedTrackedFileOrAnUntrackedFileMakesTheCheckoutNotExact(): void
    {
        $this->prepare();
        file_put_contents($this->root . '/README.md', "changed after the commit\n");
        try {
            (new ReleaseArtifactVerifier(QualificationFixture::policy()))->verify($this->root, QualificationFixture::TARGET, $this->sha, $this->evidenceDirectory);
            self::fail('A modified tracked file must be refused.');
        } catch (ReleaseVerificationRefused $exception) {
            self::assertStringContainsString('not clean', $exception->getMessage());
        }

        QualificationFixture::git($this->root, ['checkout', '--', 'README.md']);
        file_put_contents($this->root . '/untracked.txt', "x\n");
        $this->expectException(ReleaseVerificationRefused::class);
        $this->expectExceptionMessage('not clean');
        (new ReleaseArtifactVerifier(QualificationFixture::policy()))->verify($this->root, QualificationFixture::TARGET, $this->sha, $this->evidenceDirectory);
    }

    public function testAChangedManifestInTheCheckoutIsNotVerifiedAsTheCommit(): void
    {
        $this->prepare();
        file_put_contents($this->root . '/composer.json', (string) json_encode(['name' => QualificationFixture::PACKAGE, 'config' => ['platform' => ['php' => '8.4.0']]]));

        $this->expectException(ReleaseVerificationRefused::class);
        (new ReleaseArtifactVerifier(QualificationFixture::policy()))->verify($this->root, QualificationFixture::TARGET, $this->sha, $this->evidenceDirectory);
    }

    /** @return array<string, array{string, string}> */
    public static function malformedInputs(): array
    {
        return [
            'not a SemVer target' => ['v1.2', str_repeat('a', 40)],
            'abbreviated commit' => ['1.2.3', 'abc1234'],
            'uppercase commit' => ['1.2.3', str_repeat('A', 40)],
        ];
    }

    #[DataProvider('malformedInputs')]
    public function testMalformedTargetOrCommitIsRejected(string $target, string $sha): void
    {
        $this->prepare();

        $this->expectException(InvalidArgumentException::class);
        (new ReleaseArtifactVerifier(QualificationFixture::policy()))->verify($this->root, $target, $sha, $this->evidenceDirectory);
    }

    public function testTheEvidenceDirectoryMustBeAbsoluteNewAndOutsideTheRepository(): void
    {
        $this->prepare();
        $verifier = new ReleaseArtifactVerifier(QualificationFixture::policy());

        foreach (['relative/evidence', $this->root . '/evidence', $this->root] as $directory) {
            try {
                $verifier->verify($this->root, QualificationFixture::TARGET, $this->sha, $directory);
                self::fail('Evidence inside or relative to the repository must be refused: ' . $directory);
            } catch (InvalidArgumentException) {
                self::assertDirectoryDoesNotExist($this->root . '/evidence');
            }
        }

        file_put_contents($this->evidenceDirectory . '/leftover', 'x');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('new or empty');
        $verifier->verify($this->root, QualificationFixture::TARGET, $this->sha, $this->evidenceDirectory);
    }

    public function testTheCommandLineEntryPointRefusesIncompleteArgumentsAndAWrongCommit(): void
    {
        $script = dirname(__DIR__, 3) . '/scripts/verify-release-artifact.php';
        $environment = ['PATH' => (string) getenv('PATH'), 'HOME' => sys_get_temp_dir()];

        $usage = ProcessRunner::run([PHP_BINARY, $script, '--target=1.0.0-rc.1'], null, $environment);
        self::assertSame(64, $usage['status']);
        self::assertStringContainsString('Usage:', $usage['stderr']);

        $this->prepare();
        $wrong = ProcessRunner::run([PHP_BINARY, $script, '--target=1.0.0-rc.1', '--sha=' . str_repeat('b', 40), '--evidence-dir=' . $this->evidenceDirectory], null, $environment);
        self::assertSame(1, $wrong['status']);
        self::assertStringContainsString('Refused: HEAD is', $wrong['stderr']);
        self::assertFileExists($this->evidenceDirectory . '/release-artifact-refusal.txt', 'the refusal diagnostics are preserved');

        $bad = ProcessRunner::run([PHP_BINARY, $script, '--target=latest', '--sha=' . $this->sha, '--evidence-dir=' . $this->evidenceDirectory . '-2'], null, $environment);
        self::assertSame(64, $bad['status']);

        $root = ProcessRunner::run([PHP_BINARY, $script, '--root=' . $this->root, '--target=1.0.0-rc.1', '--sha=' . $this->sha, '--evidence-dir=' . $this->evidenceDirectory . '-3'], null, $environment);
        self::assertSame(64, $root['status'], 'the verifier verifies the checkout it executes from: another root is not accepted');
    }

    // ----- the executing checkout is bound to the commit (Lead R1 F31-R1-03) --------------------------------------

    public function testAnAssumeUnchangedTrackedFileThatWasModifiedIsRefusedEvenThoughGitStatusIsEmpty(): void
    {
        $this->prepare();
        QualificationFixture::git($this->root, ['update-index', '--assume-unchanged', 'README.md']);
        file_put_contents($this->root . '/README.md', "changed behind git's back\n");
        self::assertSame('', QualificationFixture::git($this->root, ['status', '--porcelain']), 'the witness: git reports a clean tree');

        $this->expectException(ReleaseVerificationRefused::class);
        $this->expectExceptionMessage('assume-unchanged or skip-worktree');
        (new ReleaseArtifactVerifier(QualificationFixture::policy()))->verify($this->root, QualificationFixture::TARGET, $this->sha, $this->evidenceDirectory);
    }

    public function testASkipWorktreeTrackedFileIsRefused(): void
    {
        $this->prepare();
        QualificationFixture::git($this->root, ['update-index', '--skip-worktree', 'LICENSE']);

        $this->expectException(ReleaseVerificationRefused::class);
        $this->expectExceptionMessage('assume-unchanged or skip-worktree');
        (new ReleaseArtifactVerifier(QualificationFixture::policy()))->verify($this->root, QualificationFixture::TARGET, $this->sha, $this->evidenceDirectory);
    }

    public function testAChangedExecutableBitHiddenByCoreFileModeIsRefusedFromTheActualBytesAndModes(): void
    {
        $this->prepare();
        QualificationFixture::git($this->root, ['config', 'core.fileMode', 'false']);
        chmod($this->root . '/LICENSE', 0755);
        self::assertSame('', QualificationFixture::git($this->root, ['status', '--porcelain']), 'the witness: core.fileMode=false hides the mode change');

        $this->expectException(ReleaseVerificationRefused::class);
        $this->expectExceptionMessage('LICENSE (mode differs from the commit)');
        (new ReleaseArtifactVerifier(QualificationFixture::policy()))->verify($this->root, QualificationFixture::TARGET, $this->sha, $this->evidenceDirectory);
    }

    public function testAReplacementRefThatCouldMakeTheCommitReadAsOtherContentIsRefused(): void
    {
        $this->prepare();
        $blob = QualificationFixture::git($this->root, ['rev-parse', 'HEAD:README.md']);
        $other = trim((string) shell_exec('printf other | git -C ' . escapeshellarg($this->root) . ' hash-object -w --stdin'));
        QualificationFixture::git($this->root, ['replace', $blob, $other]);

        $this->expectException(ReleaseVerificationRefused::class);
        $this->expectExceptionMessage('replacement refs');
        (new ReleaseArtifactVerifier(QualificationFixture::policy()))->verify($this->root, QualificationFixture::TARGET, $this->sha, $this->evidenceDirectory);
    }

    public function testAmbientGitVariablesNeverReachTheVerification(): void
    {
        $this->prepare();
        $decoy = ReleaseCommandRunner::makeTemporaryDirectory('maatify-decoy-');
        $this->cleanup[] = $decoy;
        putenv('GIT_DIR=' . $decoy);
        putenv('GIT_INDEX_FILE=' . $decoy . '/index');
        try {
            $evidence = (new ReleaseArtifactVerifier(QualificationFixture::policy()))->verify($this->root, QualificationFixture::TARGET, $this->sha, $this->evidenceDirectory);
        } finally {
            putenv('GIT_DIR');
            putenv('GIT_INDEX_FILE');
        }

        self::assertSame('PASS', $evidence['mechanical'], 'the inherited repository variables were not used: ' . implode("\n", $this->failures($evidence)));
    }

    public function testAnEvidenceDirectoryThatIsASymbolicLinkIntoTheRepositoryIsRefused(): void
    {
        $this->prepare();
        mkdir($this->root . '/inside', 0777);
        $link = dirname($this->evidenceDirectory) . '/rav-alias-' . bin2hex(random_bytes(4));
        symlink($this->root . '/inside', $link);
        $this->cleanup[] = $link;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('symbolic link');
        (new ReleaseArtifactVerifier(QualificationFixture::policy()))->verify($this->root, QualificationFixture::TARGET, $this->sha, $link);
    }

    public function testAnEvidenceDirectoryReachedThroughAnAliasedParentIsStillOutsideTheRepository(): void
    {
        $this->prepare();
        $alias = dirname($this->evidenceDirectory) . '/rav-parent-' . bin2hex(random_bytes(4));
        symlink($this->root, $alias);
        $this->cleanup[] = $alias;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('outside the repository');
        (new ReleaseArtifactVerifier(QualificationFixture::policy()))->verify($this->root, QualificationFixture::TARGET, $this->sha, $alias . '/evidence');
    }

    public function testEvidenceThatCannotBeWrittenFailsClosedInsteadOfPassingWithoutARetainedBundle(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('A superuser can write into a read-only directory.');
        }
        $this->prepare();
        chmod($this->evidenceDirectory, 0500);

        $refused = false;
        try {
            (new ReleaseArtifactVerifier(QualificationFixture::policy()))->verify($this->root, QualificationFixture::TARGET, $this->sha, $this->evidenceDirectory);
        } catch (ReleaseVerificationRefused) {
            $refused = true;
        } finally {
            chmod($this->evidenceDirectory, 0700);
        }
        self::assertTrue($refused, 'a verification that cannot retain its evidence does not succeed');
        self::assertFileDoesNotExist($this->evidenceDirectory . '/release-artifact-evidence.json');
    }

    public function testARetainedBundleIsReadBackAndMatchesTheRecord(): void
    {
        $evidence = $this->verify();

        self::assertSame('PASS', $evidence['mechanical']);
        $record = json_decode((string) file_get_contents($this->evidenceDirectory . '/release-artifact-evidence.json'), true);
        self::assertIsArray($record);
        $archives = QualificationFixture::map($record['archives'] ?? null);
        foreach (['git', 'composer'] as $name) {
            $archive = QualificationFixture::map($archives[$name] ?? null);
            self::assertSame(hash_file('sha256', $this->evidenceDirectory . '/' . ReleaseArtifactPolicy::text($archive['file'] ?? '')), $archive['sha256'] ?? null, $name);
            self::assertFileExists($this->evidenceDirectory . '/' . ReleaseArtifactPolicy::text($archive['listing'] ?? ''));
        }
    }

    // ----- helpers ------------------------------------------------------------------------------------------------

    private string $root = '';
    private string $sha = '';
    private string $evidenceDirectory = '';

    /** @param array<string, string|null> $changes */
    private function prepare(array $changes = []): void
    {
        $repository = QualificationFixture::repository($changes);
        $this->root = $repository['root'];
        $this->sha = $repository['sha'];
        $this->evidenceDirectory = ReleaseCommandRunner::makeTemporaryDirectory('maatify-evidence-');
        $this->cleanup[] = $this->root;
        $this->cleanup[] = $this->evidenceDirectory;
    }

    /**
     * @param array<string, string|null> $changes
     * @return array<string, mixed>
     */
    private function verify(array $changes = [], ?string $gitTamper = null, ?string $composerTamper = null): array
    {
        $this->prepare($changes);
        $wrapper = dirname(__DIR__, 2) . '/Support/archive-tamper.php';
        $verifier = new ReleaseArtifactVerifier(
            QualificationFixture::policy(),
            $gitTamper === null ? ['git'] : [PHP_BINARY, $wrapper, 'git', $gitTamper],
            $composerTamper === null ? ['composer'] : [PHP_BINARY, $wrapper, 'composer', $composerTamper],
        );

        return $verifier->verify($this->root, QualificationFixture::TARGET, $this->sha, $this->evidenceDirectory);
    }

    /**
     * @param array<string, mixed> $evidence
     * @return list<string>
     */
    private function failures(array $evidence): array
    {
        $failures = $evidence['failures'] ?? [];
        self::assertIsArray($failures);

        return array_values(array_map(static fn(mixed $failure): string => ReleaseArtifactPolicy::text($failure), $failures));
    }

    /**
     * @param array<string, mixed> $evidence
     * @return list<array<string, mixed>>
     */
    private function components(array $evidence): array
    {
        $components = $evidence['components'] ?? [];
        self::assertIsArray($components);
        $typed = [];
        foreach ($components as $component) {
            self::assertIsArray($component);
            $row = [];
            foreach ($component as $key => $value) {
                $row[ReleaseArtifactPolicy::text($key)] = $value;
            }
            $typed[] = $row;
        }

        return $typed;
    }

    /** @param array<string, mixed> $evidence */
    private static function assertFailure(array $evidence, string $id, string ...$fragments): void
    {
        $failures = $evidence['failures'] ?? [];
        self::assertIsArray($failures);
        foreach ($failures as $failure) {
            $text = ReleaseArtifactPolicy::text($failure);
            if (str_starts_with($text, $id . ': ')) {
                $all = true;
                foreach ($fragments as $fragment) {
                    $all = $all && str_contains($text, $fragment);
                }
                if ($all) {
                    return;
                }
            }
        }

        self::fail('Expected a ' . $id . ' failure containing [' . implode('] [', $fragments) . "], got:\n" . implode("\n", array_map(static fn(mixed $failure): string => ReleaseArtifactPolicy::text($failure), $failures)));
    }

    /** @param array<string, mixed> $evidence */
    private static function assertNoFailure(array $evidence, string $fragment): void
    {
        $failures = $evidence['failures'] ?? [];
        self::assertIsArray($failures);
        foreach ($failures as $failure) {
            self::assertStringNotContainsString($fragment, ReleaseArtifactPolicy::text($failure));
        }
    }
}
