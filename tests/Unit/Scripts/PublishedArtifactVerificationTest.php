<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Scripts;

use Closure;
use Maatify\LanguageCore\Tests\Support\ProcessRunner;
use Maatify\LanguageCore\Tests\Support\QualificationFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PublishedArtifactChannel;
use PublishedArtifactVerifier;
use PublishedChannelFault;
use PublishedChannelProfile;
use ReleaseArtifactPolicy;
use ReleaseArtifactVerifier;
use ReleaseCommandRunner;
use RuntimeException;
use ZipArchive;

require_once dirname(__DIR__, 3) . '/scripts/lib/PublishedArtifactVerifier.php';
require_once dirname(__DIR__, 3) . '/scripts/lib/PublishedArtifactChannel.php';

/**
 * Published Artifact Verification (CI Workflow Standard §2.6; Testing Standard §4.5): post-publication consumption of
 * the retained qualification bundle. The qualification state is produced by the real Release Artifact Verification of a
 * test-owned repository for a release candidate target; the channel is deterministic (a fake, or the real Composer over
 * a local `file://` repository), so no live documentation, network access or release tag is used. Each case fails for
 * its own reason, and the cause classification is asserted only as far as it is proven.
 */
final class PublishedArtifactVerificationTest extends TestCase
{
    private const ACCEPTANCE = 'https://example.invalid/issues/1#issuecomment-1';
    private const TARGET = QualificationFixture::RC_TARGET;
    private const PRETTY = 'v1.2.3-rc.1';
    private const NORMALIZED = '1.2.3.0-RC1';

    private static string $root = '';
    private static string $sha = '';
    private static string $tree = '';
    private static string $evidenceDirectory = '';

    /** @var list<string> */
    private array $cleanup = [];

    public static function setUpBeforeClass(): void
    {
        $repository = QualificationFixture::repository([], self::TARGET);
        self::$root = $repository['root'];
        self::$sha = $repository['sha'];
        self::$tree = QualificationFixture::git(self::$root, ['rev-parse', 'HEAD^{tree}']);
        self::$evidenceDirectory = ReleaseCommandRunner::makeTemporaryDirectory('maatify-qualified-');
        $evidence = (new ReleaseArtifactVerifier(QualificationFixture::policy()))->verify(self::$root, self::TARGET, self::$sha, self::$evidenceDirectory);
        self::assertSame('PASS', $evidence['mechanical'], implode("\n", array_map(static fn(mixed $failure): string => ReleaseArtifactPolicy::text($failure), is_array($evidence['failures']) ? $evidence['failures'] : [])));
    }

    public static function tearDownAfterClass(): void
    {
        ReleaseCommandRunner::removeTree(self::$root);
        ReleaseCommandRunner::removeTree(self::$evidenceDirectory);
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            @chmod($path, 0700);
            ReleaseCommandRunner::removeTree($path);
        }
        $this->cleanup = [];
    }

    public function testTheQualifiedPublishedReleaseCandidatePassesAndTheExpectedRepresentationIsFixedBeforeInstallation(): void
    {
        $result = $this->verify();

        self::assertSame('PASS', $result['result'], implode("\n", $this->failures($result)));
        self::assertSame([], $result['failures']);
        self::assertSame('none', $result['causeDisposition']);
        self::assertSame(['evidence-validated', 'representation-fixed', 'metadata-read', 'installed', 'compared', 'cleanup'], $result['sequence']);
        self::assertSame('fixture-channel', $result['channel']);
        self::assertSame(self::TARGET, $result['target']);
        self::assertSame(self::$tree, $result['tree']);
        $representation = QualificationFixture::map($result['expectedRepresentation'] ?? null);
        self::assertSame('git-archive', $representation['name'] ?? null);
        self::assertSame(['reference' => self::ACCEPTANCE, 'acceptedEvidenceSha256' => $this->evidenceDigest()], $result['acceptance']);
        self::assertStringContainsString('neither establishes Publication State', ReleaseArtifactPolicy::text($result['meaning']));
        self::assertNull($result['publishedContent'], 'the direct read of the published dist is only needed to classify a content mismatch');
    }

    public function testTheRetainedInstallationEvidenceHoldsTheActualIdentityPathAndContentHashes(): void
    {
        $result = $this->verify();

        $installation = QualificationFixture::map($result['installation'] ?? null);
        self::assertSame('dist', $installation['observedMode']);
        self::assertSame(true, $installation['pathInsideInstallationRoot']);
        self::assertStringContainsString('/project/vendor/', ReleaseArtifactPolicy::text($installation['path']));
        $identity = QualificationFixture::map($installation['packageIdentity'] ?? null);
        self::assertSame(QualificationFixture::PACKAGE, $identity['name']);
        self::assertSame(self::PRETTY, $identity['version']);
        self::assertSame(self::NORMALIZED, $identity['version_normalized']);
        $hashes = QualificationFixture::map($installation['contentHashes'] ?? null);
        self::assertSame($this->qualifiedMap(), $hashes, 'the actual content hashes are retained, not only a verdict');
        self::assertSame(count($hashes), $installation['fileCount']);
        self::assertIsArray($installation['commands']);
        self::assertGreaterThanOrEqual(3, count($installation['commands']));
    }

    // ----- the retained qualification input ---------------------------------------------------------------------

    public function testAMissingOrUnreadableReleaseArtifactEvidenceIsNotPass(): void
    {
        $result = $this->verify(evidencePath: '/nonexistent/release-artifact-evidence.json');

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'evidence', 'missing or not valid JSON');
        self::assertSame(['evidence-validated'], $result['sequence'], 'nothing is installed without qualified input');
        self::assertStringStartsWith('input-fault', ReleaseArtifactPolicy::text($result['causeDisposition']));
    }

    /** @return array<string, array{Closure, string}> */
    public static function inconsistentEvidence(): array
    {
        $other = str_repeat('d', 64);

        return [
            'another package' => [static fn(array $e): array => [...$e, 'package' => 'example/other'], 'another package'],
            'another target' => [static fn(array $e): array => [...$e, 'target' => '1.2.2'], 'another target'],
            'another commit' => [static fn(array $e): array => [...$e, 'sha' => str_repeat('c', 40)], 'another commit'],
            'no tree' => [static function (array $e): array {
                unset($e['tree']);

                return $e;
            }, 'no tree, or another tree'],
            'another tree' => [static fn(array $e): array => [...$e, 'tree' => str_repeat('b', 40)], 'no tree, or another tree'],
            'a failed mechanical result' => [static fn(array $e): array => [...$e, 'mechanical' => 'FAIL'], 'not PASS'],
            'a PASS summary that lists failures' => [static fn(array $e): array => [...$e, 'failures' => ['RP-FILES: a required file is missing']], 'PASS summary is not consistent'],
            'no failures statement' => [static function (array $e): array {
                unset($e['failures']);

                return $e;
            }, 'PASS summary is not consistent'],
            'a component that failed under a PASS summary' => [static fn(array $e): array => self::withComponent($e, 'RP-FILES', ['mechanical' => 'FAIL', 'failures' => ['x']]), 'component RP-FILES'],
            'a component without a mechanical PASS' => [static fn(array $e): array => self::withComponent($e, 'RP-DIST', ['mechanical' => 'NOT-APPLICABLE']), 'mechanical result "NOT-APPLICABLE", expected PASS'],
            'a missing component' => [static fn(array $e): array => self::withoutComponent($e, 'RP-INSTALL'), 'no result for the component RP-INSTALL'],
            'a semantic component claiming a mechanical result' => [static fn(array $e): array => self::withComponent($e, 'RP-CL-SEMANTIC', ['mechanical' => 'PASS']), 'expected NOT-APPLICABLE'],
            'another schema' => [static fn(array $e): array => [...$e, 'schema' => 99], 'supported schema'],
            'no git archive hashes' => [static fn(array $e): array => self::withArchive($e, 'git', ['files' => []]), 'git archive'],
            'an archive hash that is not a hash' => [static fn(array $e): array => self::withArchive($e, 'composer', ['sha256' => null]), 'archive hash for the composer archive'],
            'a valid-looking archive hash that is not the retained archive' => [static fn(array $e): array => self::withArchive($e, 'git', ['sha256' => $other]), 'retained git archive does not have the hash the record states'],
            'a valid-looking composer archive hash' => [static fn(array $e): array => self::withArchive($e, 'composer', ['sha256' => $other]), 'retained composer archive does not have the hash'],
            'no retained file name' => [static fn(array $e): array => self::withArchive($e, 'git', ['file' => '../git-archive.tar']), 'names no retained file'],
            'a record that lists no required files' => [static fn(array $e): array => [...$e, 'requiredFiles' => []], 'shorter than the applicable required set'],
            'a file hash that is not the retained file' => [static fn(array $e): array => self::withFileHash($e, 'composer', 'README.md', $other), 'differ from the retained archive: README.md'],
            'a required file without a hash in an archive' => [static fn(array $e): array => self::withoutFile($e, 'composer', 'LICENSE'), 'differ from the retained archive: LICENSE'],
            'a release-facing hash that does not match the archives' => [static fn(array $e): array => self::withReleaseFacing($e, 'README.md', str_repeat('e', 64)), 'disagree between the archives and the tree: README.md'],
            'release-facing hashes outside the required set' => [static fn(array $e): array => self::withReleaseFacing($e, 'unrelated.txt', $other), 'outside the applicable required set'],
            'a repeated required file' => [static fn(array $e): array => [...$e, 'requiredFiles' => [...self::strings($e['requiredFiles'] ?? null), 'LICENSE']], 'repeats a file'],
            'a required set with a file the policy does not require' => [static fn(array $e): array => [...$e, 'requiredFiles' => [...self::strings($e['requiredFiles'] ?? null), 'extra.txt']], 'not in the applicable required set: extra.txt'],
        ];
    }

    /** @param Closure(array<string, mixed>): array<string, mixed> $mutate */
    #[DataProvider('inconsistentEvidence')]
    public function testMissingOrInconsistentQualificationEvidenceIsNotPassAndNeverReachesTheChannel(Closure $mutate, string $expected): void
    {
        $channelReached = false;
        $result = $this->verify(
            evidenceMutator: $mutate,
            metadata: static function () use (&$channelReached): array {
                $channelReached = true;

                return [];
            },
        );

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'evidence', $expected);
        self::assertFalse($channelReached, 'a PAV without valid qualified input never asks the channel');
        self::assertSame(['evidence-validated'], $result['sequence']);
    }

    public function testARequiredSetThatWasShrunkInTheRecordAndEverywhereItIsRepeatedIsStillRejected(): void
    {
        // LICENSE is removed from the required list, the release-facing hashes and BOTH archive file maps. The remaining subset is
        // self-consistent, but the retained archives still hold LICENSE and the policy still requires it.
        $mutate = static function (array $e): array {
            $e = [...$e, 'requiredFiles' => array_values(array_diff(self::strings($e['requiredFiles'] ?? null), ['LICENSE']))];
            $facing = self::arrayOf($e['releaseFacing'] ?? null);
            unset($facing['LICENSE']);
            $e = self::arrayOf([...$e, 'releaseFacing' => $facing]);
            $e = self::withoutFile($e, 'git', 'LICENSE');

            return self::withoutFile($e, 'composer', 'LICENSE');
        };

        $result = $this->verify(evidenceMutator: $mutate);

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'evidence', 'differ from the retained archive: LICENSE');
    }

    public function testAShrunkenRequiredSetWithArchivesRebuiltWithoutTheFileIsRejectedByThePolicy(): void
    {
        // A complete, internally consistent bundle for a package that lost LICENSE: the retained archives are real, the record agrees
        // with them, and only the policy knows that LICENSE is required.
        $repository = QualificationFixture::repository(['LICENSE' => null], self::TARGET);
        $directory = ReleaseCommandRunner::makeTemporaryDirectory('maatify-shrunken-');
        $this->cleanup[] = $directory;
        $this->cleanup[] = $repository['root'];
        $lenient = new \ReleaseArtifactPolicy(QualificationFixture::PACKAGE, array_values(array_diff(QualificationFixture::policy()->requiredFiles, ['LICENSE'])), ['src/'], ['DEPRECATIONS.md'], ['.dev/', 'DEV.md'], 'example/example-package');
        $evidence = (new ReleaseArtifactVerifier($lenient))->verify($repository['root'], self::TARGET, $repository['sha'], $directory);
        self::assertSame('PASS', $evidence['mechanical'], 'the shrunken bundle is a consistent mechanical PASS of the lenient policy');

        $result = $this->verifier()->verify($directory . '/release-artifact-evidence.json', self::TARGET, $repository['sha'], QualificationFixture::git($repository['root'], ['rev-parse', 'HEAD^{tree}']), self::ACCEPTANCE, (string) hash_file('sha256', $directory . '/release-artifact-evidence.json'));

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'evidence', 'shorter than the applicable required set: LICENSE');
    }

    public function testARetainedArchiveThatIsAbsentBesideTheRecordIsNotPass(): void
    {
        $directory = $this->copyBundle();
        unlink($directory . '/git-archive.tar');

        $result = $this->verifier()->verify($directory . '/release-artifact-evidence.json', self::TARGET, self::$sha, self::$tree, self::ACCEPTANCE, (string) hash_file('sha256', $directory . '/release-artifact-evidence.json'));

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'evidence', 'retained git archive is absent beside the evidence record');
    }

    public function testARetainedArchiveWhoseBytesWereReplacedIsNotPass(): void
    {
        $directory = $this->copyBundle();
        file_put_contents($directory . '/composer-archive.tar', 'not the archive that was qualified');

        $result = $this->verifier()->verify($directory . '/release-artifact-evidence.json', self::TARGET, self::$sha, self::$tree, self::ACCEPTANCE, (string) hash_file('sha256', $directory . '/release-artifact-evidence.json'));

        self::assertFailure($result, 'evidence', 'retained composer archive does not have the hash the record states');
    }

    /** @return array<string, array{Closure(string): void, string}> */
    public static function alteredListings(): array
    {
        return [
            'a deleted listing' => [static function (string $file): void {
                unlink($file);
            }, 'listing is absent beside the evidence record'],
            'a truncated listing' => [static function (string $file): void {
                file_put_contents($file, implode("\n", array_slice(explode("\n", trim((string) file_get_contents($file))), 0, 3)) . "\n");
            }, 'is not the listing of the retained archive'],
            'an emptied listing' => [static function (string $file): void {
                file_put_contents($file, '');
            }, 'is not the listing of the retained archive'],
            'a listing with an entry the archive does not hold' => [static function (string $file): void {
                file_put_contents($file, (string) file_get_contents($file) . "extra.txt\n");
            }, 'is not the listing of the retained archive'],
            'a listing with an entry renamed' => [static function (string $file): void {
                file_put_contents($file, str_replace('README.md', 'README.txt', (string) file_get_contents($file)));
            }, 'is not the listing of the retained archive'],
        ];
    }

    /** @param Closure(string): void $alter */
    #[DataProvider('alteredListings')]
    public function testADeletedTruncatedOrAlteredRetainedListingIsRejectedBeforeTheChannelIsAsked(Closure $alter, string $expected): void
    {
        foreach (['git', 'composer'] as $name) {
            $directory = $this->copyBundle();
            $alter($directory . '/' . $name . '-archive.listing');
            $channelReached = false;

            $result = $this->verifier(metadata: static function () use (&$channelReached): array {
                $channelReached = true;

                return [];
            })->verify($directory . '/release-artifact-evidence.json', self::TARGET, self::$sha, self::$tree, self::ACCEPTANCE, (string) hash_file('sha256', $directory . '/release-artifact-evidence.json'));

            self::assertSame('NOT PASS', $result['result'], $name);
            self::assertFailure($result, 'evidence', $expected);
            self::assertFalse($channelReached, 'a bundle whose ' . $name . ' listing is not verifiable never reaches the channel');
        }
    }

    public function testAnEntryCountThatIsNotTheCountOfTheRetainedArchiveIsRejectedBeforeTheChannel(): void
    {
        $directory = $this->copyBundle();
        $record = self::arrayOf(json_decode((string) file_get_contents($directory . '/release-artifact-evidence.json'), true));
        $record = self::withArchive($record, 'git', ['entryCount' => 3]);
        file_put_contents($directory . '/release-artifact-evidence.json', json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $result = $this->verifier()->verify($directory . '/release-artifact-evidence.json', self::TARGET, self::$sha, self::$tree, self::ACCEPTANCE, (string) hash_file('sha256', $directory . '/release-artifact-evidence.json'));

        self::assertFailure($result, 'evidence', 'entry count of the git archive');
    }

    public function testTheRetainedRecordCarriesTheRequiredTreeInventoryThatRavProved(): void
    {
        self::assertSame(['src/Example.php'], self::strings($this->evidence()['requiredTreeFiles'] ?? null));
    }

    /** A bundle for a package with a second runtime file, optionally rebuilt without that file in the composer archive. */
    private function bundleWithRuntimeFileMissingFromComposerArchive(): string
    {
        $repository = QualificationFixture::repository(['src/Other.php' => "<?php\n\nnamespace Example;\n\nfinal class Other {}\n"], self::TARGET);
        $directory = ReleaseCommandRunner::makeTemporaryDirectory('maatify-tree-');
        $this->cleanup[] = $directory;
        $this->cleanup[] = $repository['root'];
        $evidence = (new ReleaseArtifactVerifier(QualificationFixture::policy()))->verify($repository['root'], self::TARGET, $repository['sha'], $directory);
        self::assertSame('PASS', $evidence['mechanical']);
        self::assertSame(['src/Example.php', 'src/Other.php'], self::strings($evidence['requiredTreeFiles'] ?? null));
        $this->bundleSha = $repository['sha'];
        $this->bundleTree = QualificationFixture::git($repository['root'], ['rev-parse', 'HEAD^{tree}']);

        // The composer archive is rebuilt without src/Other.php and the record, listing and hashes are rewritten to agree with it: a
        // consistent bundle that only the required-tree inventory can show to be incomplete.
        $phar = new \PharData($directory . '/composer-archive.tar');
        $phar->delete('src/Other.php');
        unset($phar);
        $record = self::arrayOf(json_decode((string) file_get_contents($directory . '/release-artifact-evidence.json'), true));
        $files = self::arrayOf(self::arrayOf(self::arrayOf($record['archives'] ?? null)['composer'] ?? null)['files'] ?? null);
        unset($files['src/Other.php']);
        $listing = ReleaseArtifactVerifier::normalizeListing(ReleaseCommandRunner::run(['tar', '-tf', $directory . '/composer-archive.tar'])['stdout'], 'composer');
        file_put_contents($directory . '/composer-archive.listing', ReleaseArtifactVerifier::listingText($listing));
        $record = self::withArchive($record, 'composer', ['files' => $files, 'sha256' => hash_file('sha256', $directory . '/composer-archive.tar'), 'entryCount' => count($listing)]);
        file_put_contents($directory . '/release-artifact-evidence.json', json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $directory;
    }

    private string $bundleSha = '';
    private string $bundleTree = '';

    public function testARuntimeFileUnderARequiredTreeMissingFromOneArchiveIsRejectedWhileOtherFilesRemain(): void
    {
        $directory = $this->bundleWithRuntimeFileMissingFromComposerArchive();

        $result = $this->verifier()->verify($directory . '/release-artifact-evidence.json', self::TARGET, $this->bundleSha, $this->bundleTree, self::ACCEPTANCE, (string) hash_file('sha256', $directory . '/release-artifact-evidence.json'));

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'evidence', 'A file under a required tree is missing from the composer archive: src/Other.php');
    }

    public function testARecordWhoseRequiredTreeInventoryWasShrunkIsRejected(): void
    {
        $directory = $this->copyBundle();
        $record = self::arrayOf(json_decode((string) file_get_contents($directory . '/release-artifact-evidence.json'), true));
        $record['requiredTreeFiles'] = [];
        file_put_contents($directory . '/release-artifact-evidence.json', json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $result = $this->verifier()->verify($directory . '/release-artifact-evidence.json', self::TARGET, self::$sha, self::$tree, self::ACCEPTANCE, (string) hash_file('sha256', $directory . '/release-artifact-evidence.json'));

        self::assertFailure($result, 'evidence', 'required-tree inventory is not the set of files of the qualified archive');
    }

    public function testARecordWithNoRequiredTreeInventoryIsRejected(): void
    {
        $directory = $this->copyBundle();
        $record = self::arrayOf(json_decode((string) file_get_contents($directory . '/release-artifact-evidence.json'), true));
        unset($record['requiredTreeFiles']);
        file_put_contents($directory . '/release-artifact-evidence.json', json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $result = $this->verifier()->verify($directory . '/release-artifact-evidence.json', self::TARGET, self::$sha, self::$tree, self::ACCEPTANCE, (string) hash_file('sha256', $directory . '/release-artifact-evidence.json'));

        self::assertFailure($result, 'evidence', 'carries no required-tree inventory');
    }

    /** @return array<string, array{mixed}> */
    public static function malformedSources(): array
    {
        return ['a string' => ['git'], 'null' => [null], 'a number' => [7], 'a boolean' => [true], 'an empty list' => [[]]];
    }

    #[DataProvider('malformedSources')]
    public function testAMetadataSourceThatIsExposedButNotAnObjectIsAmbiguousAndRejected(mixed $source): void
    {
        $installed = false;
        $result = $this->verify(
            metadata: fn(): array => [[...$this->entry(), 'source' => $source]],
            installer: function (string $work, string $name) use (&$installed): array {
                $installed = true;

                return $this->fakeInstall($work, $name);
            },
        );

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'channel', 'not an object');
        self::assertFalse($installed, 'an ambiguous source reference is never installed');
    }

    public function testAnAbsentMetadataSourceIsOptionalAndIsNotAFailureByItself(): void
    {
        $entry = $this->entry();
        unset($entry['source']);
        $result = $this->verify(metadata: static fn(): array => [$entry], package: ['source' => null]);

        $reasons = implode("\n", $this->failures($result));
        self::assertStringNotContainsString('The metadata', $reasons, 'the metadata without a source is accepted');
        self::assertStringContainsString('installed record exposes a source that is not an object', $reasons, 'a null source exposed by the installed record is not an absent one');
    }

    #[DataProvider('malformedSources')]
    public function testAnInstalledSourceThatIsExposedButNotAnObjectIsRejected(mixed $source): void
    {
        $result = $this->verify(package: ['source' => $source]);

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'channel', 'installed record exposes a source that is not an object');
    }

    /** @return array<string, array{string}> */
    public static function malformedVersions(): array
    {
        return [
            'an empty build metadata' => ['v1.2.3-rc.1+'],
            'a trailing dot' => ['v1.2.3-rc.1.'],
            'a double v' => ['vv1.2.3-rc.1'],
            'a missing number' => ['v1.2.-rc.1'],
        ];
    }

    #[DataProvider('malformedVersions')]
    public function testAMalformedVersionIsNeverTheExactReleaseCandidate(string $malformed): void
    {
        self::assertNull(ReleaseArtifactPolicy::normalizeVersion($malformed), 'Composer rejects ' . $malformed);
        $result = $this->verify(metadata: fn(): array => [[...$this->entry($malformed, null)]]);

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'channel', 'exposes no exact version');
    }

    public function testTheVersionSemanticsAreComposersOwnParserNotACopyOfIt(): void
    {
        $parser = new \Composer\Semver\VersionParser();
        foreach (['1.2.3-rc.1', 'v1.2.3-rc.1', '1.2.3-RC1', '1.2.3-rc.10', '1.2.3-rc.1+build.5', 'v1.2.3', '1.2.3-beta.2', '1.2.3-p1', '1.2.3-patch.1', '1.2.3-dev', 'dev-main'] as $version) {
            self::assertSame($parser->normalize($version), ReleaseArtifactPolicy::normalizeVersion($version), $version);
        }
        self::assertNotSame(ReleaseArtifactPolicy::normalizeVersion('1.2.3-rc.1'), ReleaseArtifactPolicy::normalizeVersion('1.2.3-rc.10'));
    }

    public function testAVendorDirectoryThatIsItselfALinkOutOfTheFreshRootDoesNotBoundThePackagePath(): void
    {
        $external = ReleaseCommandRunner::makeTemporaryDirectory('maatify-external-vendor-');
        $this->cleanup[] = $external;
        $result = $this->verify(installer: function (string $work, string $name) use ($external): array {
            mkdir($work . '/project', 0777, true);
            symlink($external, $work . '/project/vendor');

            return $this->fakeInstall($work, $name);
        });

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'channel', 'installed package path is not inside the fresh external installation root');
    }

    public function testAnEvidenceDirectoryInsideTheGovernedRepositoryAndAnAliasedParentAreRefused(): void
    {
        $repository = dirname(__DIR__, 3);
        $inside = $repository . '/pav-evidence-' . bin2hex(random_bytes(4));
        $alias = ReleaseCommandRunner::makeTemporaryDirectory('maatify-alias-') . '/to-repo';
        $this->cleanup[] = dirname($alias);
        symlink($repository, $alias);

        foreach ([$inside, $alias . '/pav-evidence-' . bin2hex(random_bytes(4))] as $directory) {
            $result = $this->runCommandLine($this->commandLineArguments($directory));
            self::assertSame(64, $result['status'], $result['stderr']);
            self::assertStringContainsString('outside the repository', $result['stderr']);
            self::assertDirectoryDoesNotExist($directory, 'nothing is written into the governed checkout');
        }
    }

    public function testATemporaryRootInsideTheGovernedRepositoryIsRefusedByBothVerifications(): void
    {
        $repository = dirname(__DIR__, 3);
        $outside = ReleaseCommandRunner::makeTemporaryDirectory('maatify-tmpdir-');
        $this->cleanup[] = $outside;
        $before = scandir($repository) ?: [];
        foreach (['verify-published-artifact.php' => $this->commandLineArguments(), 'verify-release-artifact.php' => ['--target=1.0.0-rc.1', '--sha=' . str_repeat('a', 40), '--evidence-dir=' . $outside . '/e']] as $script => $arguments) {
            $result = ProcessRunner::run([PHP_BINARY, $repository . '/scripts/' . $script, ...$arguments], null, ['PATH' => (string) getenv('PATH'), 'HOME' => $outside, 'TMPDIR' => $repository]);
            self::assertSame(1, $result['status'], $script . ': ' . $result['stderr']);
            self::assertStringContainsString('inside the governed repository', $result['stderr']);
        }
        self::assertSame($before, scandir($repository) ?: [], 'no write into the governed checkout');
    }

    public function testTheCommandLineDoesNotClaimRetentionWhenTheResultCannotBeRetained(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/verify-published-artifact.php');
        self::assertMatchesRegularExpression("/\\\$retained \\? 'Evidence retained in '/", $script);
        self::assertStringContainsString('NOT retained', $script);
    }

    /** @return array<string, array{Closure(array<string, mixed>): array<string, mixed>}> */
    public static function unprovenDirectReads(): array
    {
        return [
            'a final status that is not 200' => [static fn(array $r): array => [...$r, 'finalStatus' => 302]],
            'no final status' => [static function (array $r): array {
                unset($r['finalStatus']);

                return $r;
            }],
            'no archive hash' => [static fn(array $r): array => [...$r, 'archiveSha256' => '']],
            'an archive hash that is not a hash' => [static fn(array $r): array => [...$r, 'archiveSha256' => 'zzz']],
            'a file count that is not the fingerprinted count' => [static fn(array $r): array => [...$r, 'fileCount' => 99]],
        ];
    }

    /** @param Closure(array<string, mixed>): array<string, mixed> $weaken */
    #[DataProvider('unprovenDirectReads')]
    public function testADirectReadWhoseResponseIdentityIsNotCompleteIsNeverProofOfAnImmutableFault(Closure $weaken): void
    {
        $altered = [...$this->qualifiedMap(), 'README.md' => str_repeat('0', 64)];
        $result = $this->verify(
            tamper: static fn(string $path) => file_put_contents($path . '/README.md', "altered\n"),
            published: fn(): array => ['files' => $altered, 'response' => $weaken(self::completeResponse(count($altered)))],
        );

        self::assertFailure($result, 'content', 'differs from the qualified representation: README.md');
        $disposition = ReleaseArtifactPolicy::text($result['causeDisposition']);
        self::assertStringStartsWith('undetermined', $disposition);
        self::assertStringNotContainsString('new exact release is required', $disposition);
        self::assertSame('unavailable', QualificationFixture::map($result['publishedContent'] ?? null)['observed'] ?? null);
    }

    public function testARedirectToAnUnboundTagArchiveNeverBecomesAProvenContentFault(): void
    {
        $origin = PublishedChannelProfile::approved(QualificationFixture::policy())->archiveOrigin;
        self::assertNotNull($origin);
        $tag = 'https://codeload.github.com/example/example-package/zip/refs/tags/v9.9.9';
        $result = $this->verify(
            tamper: static fn(string $path) => file_put_contents($path . '/README.md', "altered\n"),
            published: static function () use ($origin, $tag): array {
                // The direct read follows the production origin rule: a hop that does not name the qualified commit is a fault.
                if (!$origin($tag, self::$sha)) {
                    throw new PublishedChannelFault('The published dist is not served from an origin approved for this repository and commit: ' . $tag);
                }

                return ['files' => ['README.md' => str_repeat('0', 64)], 'response' => self::completeResponse(1)];
            },
        );

        $disposition = ReleaseArtifactPolicy::text($result['causeDisposition']);
        self::assertStringStartsWith('undetermined', $disposition);
        self::assertStringNotContainsString('new exact release is required', $disposition);
        self::assertSame('unavailable', QualificationFixture::map($result['publishedContent'] ?? null)['observed'] ?? null);
    }

    public function testAProvenContentFaultRetainsTheDirectResponseIdentityAndEveryFileHash(): void
    {
        $altered = [...$this->qualifiedMap(), 'README.md' => str_repeat('0', 64)];
        $result = $this->verify(
            tamper: static fn(string $path) => file_put_contents($path . '/README.md', "altered\n"),
            published: fn(): array => ['files' => $altered, 'response' => self::completeResponse(count($altered))],
        );

        $observed = QualificationFixture::map($result['publishedContent'] ?? null);
        self::assertSame('differs', $observed['observed'] ?? null);
        self::assertSame(200, QualificationFixture::map($observed['response'] ?? null)['finalStatus'] ?? null);
        self::assertSame(str_repeat('d', 64), QualificationFixture::map($observed['response'] ?? null)['archiveSha256'] ?? null);
        self::assertSame($altered, self::stringMap($observed['contentHashes'] ?? null));
        self::assertStringStartsWith('content-fault (proven)', ReleaseArtifactPolicy::text($result['causeDisposition']));
    }

    /** @return array<string, array{string, bool}> */
    public static function archiveOrigins(): array
    {
        $sha = str_repeat('a', 40);

        return [
            'the zipball endpoint of the exact commit' => ['https://api.github.com/repos/example/example-package/zipball/' . $sha, true],
            'the zipball endpoint, any letter case of the repository' => ['https://api.github.com/repos/Example/Example-Package/zipball/' . $sha, true],
            'the codeload archive of the repository and commit' => ['https://codeload.github.com/example/example-package/legacy.zip/' . $sha, true],
            'the zip codeload path of the exact commit' => ['https://codeload.github.com/example/example-package/zip/' . $sha, true],
            'a same-repository tag path (the target tag)' => ['https://codeload.github.com/example/example-package/zip/refs/tags/v1.2.3-rc.1', false],
            'a same-repository tag path (an unrelated tag)' => ['https://codeload.github.com/example/example-package/zip/refs/tags/v9.9.9', false],
            'a same-repository legacy tag path (an unrelated tag)' => ['https://codeload.github.com/example/example-package/legacy.zip/refs/tags/v9.9.9', false],
            'a same-repository legacy tag path (the target tag)' => ['https://codeload.github.com/example/example-package/legacy.zip/refs/tags/v1.2.3-rc.1', false],
            'a same-repository branch path' => ['https://codeload.github.com/example/example-package/zip/refs/heads/main', false],
            'a tar codeload path of the exact commit' => ['https://codeload.github.com/example/example-package/legacy.tar.gz/' . $sha, false],
            'the zipball of another commit' => ['https://api.github.com/repos/example/example-package/zipball/' . str_repeat('b', 40), false],
            'the zipball of another repository' => ['https://api.github.com/repos/someone-else/example-package/zipball/' . $sha, false],
            'a codeload archive of another repository' => ['https://codeload.github.com/someone-else/example-package/legacy.zip/' . $sha, false],
            'a codeload archive of another commit' => ['https://codeload.github.com/example/example-package/legacy.zip/' . str_repeat('b', 40), false],
            'another host' => ['https://mirror.invalid/example/example-package/legacy.zip/' . $sha, false],
            'plain http' => ['http://api.github.com/repos/example/example-package/zipball/' . $sha, false],
            'credentials in the URL' => ['https://user:pass@api.github.com/repos/example/example-package/zipball/' . $sha, false],
            'a port' => ['https://api.github.com:8443/repos/example/example-package/zipball/' . $sha, false],
            'a query' => ['https://api.github.com/repos/example/example-package/zipball/' . $sha . '?redirect=https://evil.invalid', false],
            'a look-alike host' => ['https://api.github.com.evil.invalid/repos/example/example-package/zipball/' . $sha, false],
        ];
    }

    #[DataProvider('archiveOrigins')]
    public function testOnlyTheApprovedGitHubArchiveOriginsOfTheExactRepositoryAndCommitAreAcceptedForTheDirectRead(string $url, bool $approved): void
    {
        $origin = PublishedChannelProfile::approved(QualificationFixture::policy())->archiveOrigin;
        self::assertNotNull($origin);
        self::assertSame($approved, $origin($url, str_repeat('a', 40)));
    }

    public function testTheApprovedChannelRefusesADistOutsideTheApprovedOriginsWithoutAnyNetworkAccess(): void
    {
        $channel = new PublishedArtifactChannel(PublishedChannelProfile::approved(QualificationFixture::policy()));
        $work = ReleaseCommandRunner::makeTemporaryDirectory('maatify-direct-');
        $this->cleanup[] = $work;

        foreach (['https://mirror.invalid/archive.zip', 'http://api.github.com/repos/example/example-package/zipball/' . str_repeat('a', 40), 'file:///etc/hosts'] as $url) {
            try {
                $channel->fetchPublishedContent(['url' => $url, 'type' => 'zip', 'reference' => str_repeat('a', 40)], $work);
                self::fail('A dist outside the approved origins must be refused: ' . $url);
            } catch (PublishedChannelFault $fault) {
                self::assertMatchesRegularExpression('/not (served from an origin approved|readable by the approved channel)/', $fault->getMessage());
            }
        }
    }

    /**
     * A local HTTP server (127.0.0.1) that answers with the given redirects, statuses and archive: it exercises the real
     * redirect, status and fingerprint contract of the direct read without any network.
     *
     * @return array{port: int, process: resource}
     */
    private function httpServer(string $directory): array
    {
        $archive = new \PharData($directory . '/dist.tar');
        $archive->addFromString('root/a.txt', "a\n");
        $archive->addFromString('root/src/b.txt', "b\n");
        unset($archive);
        file_put_contents($directory . '/router.php', <<<'PHP'
            <?php
            $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
            $dist = __DIR__ . '/dist.tar';
            switch ($path) {
                case '/ok': header('Content-Type: application/x-tar'); readfile($dist); break;
                case '/redirect': header('Location: /ok', true, 302); break;
                case '/redirect-twice': header('Location: /redirect', true, 301); break;
                case '/redirect-away': header('Location: http://example.invalid/x', true, 302); break;
                case '/redirect-loop': header('Location: /redirect-loop', true, 302); break;
                case '/redirect-without-location': http_response_code(302); break;
                case '/missing': http_response_code(404); echo 'not found'; break;
                case '/error': http_response_code(503); echo 'unavailable'; break;
                case '/accepted': http_response_code(202); readfile($dist); break;
                case '/empty': header('Content-Type: application/x-tar'); break;
                case '/garbage': echo 'this is not an archive'; break;
                default: http_response_code(404);
            }
            PHP);
        $probe = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        self::assertNotFalse($probe);
        $port = (int) substr((string) stream_socket_get_name($probe, false), strrpos((string) stream_socket_get_name($probe, false), ':') + 1);
        fclose($probe);
        $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $directory . '/router.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($process);
        for ($attempt = 0; $attempt < 50; ++$attempt) {
            $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
            if ($connection !== false) {
                fclose($connection);

                return ['port' => $port, 'process' => $process];
            }
            usleep(100_000);
        }
        proc_terminate($process);
        self::fail('The local test server did not start.');
    }

    /** @return array<string, array{string, string}> a path of the local server and the fragment of the fault it must raise ('' = accepted) */
    public static function directReads(): array
    {
        return [
            'a plain 200' => ['/ok', ''],
            'a legitimate redirect to the approved archive' => ['/redirect', ''],
            'two redirects' => ['/redirect-twice', ''],
            'a redirect to an unapproved endpoint' => ['/redirect-away', 'not served from an origin approved'],
            'a redirect loop' => ['/redirect-loop', 'redirected more than three times'],
            'a redirect with no location' => ['/redirect-without-location', 'did not answer exactly HTTP 200 (answered 302)'],
            'a 404' => ['/missing', 'did not answer exactly HTTP 200 (answered 404)'],
            'a 503' => ['/error', 'did not answer exactly HTTP 200 (answered 503)'],
            'a 202 that carries a body' => ['/accepted', 'did not answer exactly HTTP 200 (answered 202)'],
            'a 200 with no body' => ['/empty', 'no content'],
            'a 200 that is not an archive' => ['/garbage', 'cannot be extracted'],
        ];
    }

    #[DataProvider('directReads')]
    public function testTheDirectReadAcceptsOnlyAPositivelyEstablishedApprovedResponseAndRetainsItsIdentity(string $path, string $fault): void
    {
        $directory = ReleaseCommandRunner::makeTemporaryDirectory('maatify-http-');
        $this->cleanup[] = $directory;
        $server = $this->httpServer($directory);
        try {
            $base = 'http://127.0.0.1:' . $server['port'];
            $profile = new PublishedChannelProfile('local-fixture-channel', 'file://' . $directory, 'tar', static fn(): string => $base . '/ok', null, true, static fn(string $url): bool => str_starts_with($url, $base . '/'));
            $work = ReleaseCommandRunner::makeTemporaryDirectory('maatify-direct-');
            $this->cleanup[] = $work;
            try {
                $read = (new PublishedArtifactChannel($profile))->fetchPublishedContent(['url' => $base . $path, 'type' => 'tar', 'reference' => str_repeat('a', 40)], $work);
                self::assertSame('', $fault, 'the read was accepted');
                self::assertSame(['a.txt', 'src/b.txt'], array_keys($read['files']), 'the single archive root is removed');
                self::assertSame(200, $read['response']['finalStatus']);
                self::assertSame($base . '/ok', $read['response']['finalUrl']);
                self::assertSame(64, strlen(ReleaseArtifactPolicy::text($read['response']['archiveSha256'])));
                self::assertSame(2, $read['response']['fileCount']);
            } catch (PublishedChannelFault $exception) {
                self::assertNotSame('', $fault, 'the read was refused: ' . $exception->getMessage());
                self::assertStringContainsString($fault, $exception->getMessage());
            }
        } finally {
            proc_terminate($server['process']);
            proc_close($server['process']);
        }
    }

    public function testAnArchiveThatHoldsNoFileAndOneThatCannotBeFingerprintedAreFaultsNotAnEmptyMap(): void
    {
        $directory = ReleaseCommandRunner::makeTemporaryDirectory('maatify-empty-');
        $this->cleanup[] = $directory;
        $empty = new \PharData($directory . '/empty.tar');
        $empty->addEmptyDir('root');
        unset($empty);
        $profile = new PublishedChannelProfile('local-fixture-channel', 'file://' . $directory, 'tar', static fn(): string => 'file://' . $directory . '/empty.tar', null, true);
        $work = ReleaseCommandRunner::makeTemporaryDirectory('maatify-direct-');
        $this->cleanup[] = $work;

        $this->expectException(PublishedChannelFault::class);
        $this->expectExceptionMessage('holds no file');
        (new PublishedArtifactChannel($profile))->fetchPublishedContent(['url' => 'file://' . $directory . '/empty.tar', 'type' => 'tar', 'reference' => str_repeat('a', 40)], $work);
    }

    /** @return array<string, array{string}> */
    public static function missingAcceptanceReferences(): array
    {
        return ['empty' => [''], 'blank' => ['   '], 'several words' => ['accepted by the lead'], 'a plain token' => ['accepted'], 'plain http' => ['http://example.invalid/issues/1#issuecomment-1'], 'a file URL' => ['file:///etc/passwd']];
    }

    #[DataProvider('missingAcceptanceReferences')]
    public function testTheReferenceToTheRecordedLeadAcceptanceMustBeTheHttpsUrlOfThatRecord(string $reference): void
    {
        $channelReached = false;
        $result = $this->verify(acceptance: $reference, metadata: static function () use (&$channelReached): array {
            $channelReached = true;

            return [];
        });

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'evidence', 'Lead acceptance');
        self::assertFalse($channelReached);
    }

    /** @return array<string, array{string}> */
    public static function mismatchedAcceptedDigests(): array
    {
        return ['another valid-looking digest' => [str_repeat('a', 64)], 'not a digest' => ['accepted'], 'empty' => [''], 'uppercase of the right digest shape but wrong' => [str_repeat('F', 64)]];
    }

    #[DataProvider('mismatchedAcceptedDigests')]
    public function testAnAcceptanceThatNamesAnotherEvidenceRecordIsRejectedBeforeTheChannelIsAsked(string $digest): void
    {
        $channelReached = false;
        $result = $this->verify(digest: $digest, metadata: static function () use (&$channelReached): array {
            $channelReached = true;

            return [];
        });

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'evidence', 'was not given for this evidence');
        self::assertFalse($channelReached, 'the acceptance is bound to the qualifying evidence before the channel is used');
    }

    public function testAnEvidenceRecordChangedAfterTheAcceptanceWasRecordedIsRejected(): void
    {
        $original = $this->evidenceDigest();
        $result = $this->verify(evidenceMutator: static fn(array $e): array => [...$e, 'generatedAt' => '2000-01-01T00:00:00+00:00'], digest: $original);

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'evidence', 'was not given for this evidence');
    }

    // ----- the channel's authoritative metadata -----------------------------------------------------------------

    public function testAnUnavailableMetadataSourceIsAChannelFaultWithUndeterminedContent(): void
    {
        $result = $this->verify(metadata: static function (): array {
            throw new PublishedChannelFault('HTTP 503');
        });

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'channel', 'metadata is unavailable', 'HTTP 503');
        self::assertStringStartsWith('undetermined', ReleaseArtifactPolicy::text($result['causeDisposition']), 'with no installed content compared, the cause is not established');
    }

    /** @return array<string, array{list<array{string, string|null, bool}>}> pretty/normalized forms of the exact release candidate (the bool marks the target entry) */
    public static function exactVersionForms(): array
    {
        return [
            'v-prefixed pretty with its normalized form' => [[['v1.2.3-rc.1', '1.2.3.0-RC1', true]]],
            'unprefixed pretty with its normalized form' => [[['1.2.3-rc.1', '1.2.3.0-RC1', true]]],
            'the upper-case stability form' => [[['1.2.3-RC1', '1.2.3.0-RC1', true]]],
            'no normalized form stated' => [[['v1.2.3-rc.1', null, true]]],
            'among adjacent versions' => [[['v1.2.3-beta.2', '1.2.3.0-beta2', false], ['v1.2.3-rc.1', '1.2.3.0-RC1', true], ['v1.2.3-rc.2', '1.2.3.0-RC2', false], ['v1.2.3-rc.10', '1.2.3.0-RC10', false], ['v1.2.3', '1.2.3.0', false]]],
        ];
    }

    /** @param list<array{string, string|null, bool}> $forms */
    #[DataProvider('exactVersionForms')]
    public function testTheExactReleaseCandidateIsFoundInEveryPrettyAndNormalizedFormByComposerVersionSemantics(array $forms): void
    {
        $result = $this->verify(metadata: fn(): array => array_map(fn(array $form): array => $this->entry($form[0], $form[1], $form[2] ? self::$sha : str_repeat('9', 40)), $forms));

        self::assertSame('PASS', $result['result'], implode("\n", $this->failures($result)));
    }

    /** @return array<string, array{list<array{string, string}>, string}> */
    public static function otherVersions(): array
    {
        return [
            'the next release candidate' => [[['v1.2.3-rc.2', '1.2.3.0-RC2']], 'exposes no exact version'],
            'a release candidate whose number only starts like the target' => [[['v1.2.3-rc.10', '1.2.3.0-RC10'], ['v1.2.3-rc.11', '1.2.3.0-RC11']], 'exposes no exact version'],
            'the previous beta' => [[['v1.2.3-beta.1', '1.2.3.0-beta1']], 'exposes no exact version'],
            'the stable version of the target' => [[['v1.2.3', '1.2.3.0']], 'exposes no exact version'],
            'an unrelated stable version' => [[['1.2.2', '1.2.2.0'], ['1.2.4', '1.2.4.0']], 'exposes no exact version'],
            'no versions at all' => [[], 'exposes no exact version'],
        ];
    }

    /** @param list<array{string, string}> $forms */
    #[DataProvider('otherVersions')]
    public function testAnAdjacentOrDifferentVersionIsNotTheExactReleaseCandidate(array $forms, string $expected): void
    {
        $result = $this->verify(metadata: fn(): array => array_map(fn(array $form): array => $this->entry($form[0], $form[1], str_repeat('9', 40)), $forms));

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'channel', $expected);
        self::assertSame(['evidence-validated', 'representation-fixed', 'metadata-read'], $result['sequence']);
    }

    public function testDuplicateEntriesForTheTargetAreAmbiguousAndNoneIsTrusted(): void
    {
        $result = $this->verify(metadata: fn(): array => [$this->entry('v1.2.3-rc.1', self::NORMALIZED), $this->entry('1.2.3-rc.1', self::NORMALIZED)]);

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'channel', '2 entries for ' . self::TARGET, 'duplicate or ambiguous');
    }

    public function testAnEntryWhosePrettyAndNormalizedVersionsDisagreeIsSelfContradictory(): void
    {
        $result = $this->verify(metadata: fn(): array => [$this->entry('v1.2.3-rc.1', '1.2.3.0-RC2')]);

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'channel', 'self-contradictory');
    }

    /** @return array<string, array{Closure, string}> */
    public static function wrongMetadata(): array
    {
        $sha = static fn(array $e): string => ReleaseArtifactPolicy::text(self::arrayOf($e['dist'] ?? null)['reference'] ?? '');

        return [
            'no dist at all (a source-only delivery has no Decision)' => [static fn(array $e): array => [...$e, 'dist' => null], 'exposes no dist'],
            'a dist without a URL' => [static fn(array $e): array => [...$e, 'dist' => ['type' => 'zip', 'reference' => str_repeat('a', 40)]], 'exposes no dist'],
            'a dist of another commit' => [static fn(array $e): array => [...$e, 'dist' => [...self::arrayOf($e['dist'] ?? null), 'reference' => str_repeat('f', 40)]], 'dist reference is not the release-qualified SHA'],
            'a dist URL of another commit' => [static fn(array $e): array => [...$e, 'dist' => [...self::arrayOf($e['dist'] ?? null), 'url' => 'https://api.github.com/repos/example/example-package/zipball/' . str_repeat('f', 40)]], 'dist URL is not the approved channel\'s archive'],
            'a dist from another host (an alternate channel)' => [static fn(array $e): array => [...$e, 'dist' => [...self::arrayOf($e['dist'] ?? null), 'url' => 'https://mirror.invalid/example-package.zip']], 'dist URL is not the approved channel\'s archive'],
            'a dist from another GitHub repository' => [static fn(array $e): array => [...$e, 'dist' => [...self::arrayOf($e['dist'] ?? null), 'url' => 'https://api.github.com/repos/someone-else/example-package/zipball/' . $sha($e)]], 'dist URL is not the approved channel\'s archive'],
            'a dist of another archive type' => [static fn(array $e): array => [...$e, 'dist' => [...self::arrayOf($e['dist'] ?? null), 'type' => 'tar']], 'dist type is not the approved channel\'s'],
            'a source of another commit' => [static fn(array $e): array => [...$e, 'source' => ['type' => 'git', 'url' => 'https://github.com/example/example-package.git', 'reference' => str_repeat('f', 40)]], 'source reference is not the release-qualified SHA'],
            'a source from another repository' => [static fn(array $e): array => [...$e, 'source' => ['type' => 'git', 'url' => 'https://github.com/someone-else/example-package.git', 'reference' => $sha($e)]], 'source is not the approved repository'],
            'another package name' => [static fn(array $e): array => [...$e, 'name' => 'example/other'], 'another package'],
        ];
    }

    /** @param Closure(array<string, mixed>): array<string, mixed> $mutate */
    #[DataProvider('wrongMetadata')]
    public function testMetadataThatDoesNotMatchTheQualifiedCommitAndChannelFailsBeforeAnyInstallation(Closure $mutate, string $expected): void
    {
        $installed = false;
        $result = $this->verify(
            metadata: fn(): array => [$mutate($this->entry())],
            installer: static function () use (&$installed): array {
                $installed = true;
                throw new RuntimeException('must not run');
            },
        );

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'channel', $expected);
        self::assertFalse($installed, 'a metadata mismatch stops before installation');
    }

    public function testTheGitHubRepositoryPathIsMatchedWithoutRegardToCase(): void
    {
        $dist = ['type' => 'zip', 'url' => 'https://api.github.com/repos/Example/Example-Package/zipball/' . self::$sha, 'reference' => self::$sha];
        $result = $this->verify(metadata: fn(): array => [[...$this->entry(), 'dist' => $dist]], package: ['dist' => $dist]);

        self::assertSame('PASS', $result['result'], implode("\n", $this->failures($result)));
    }

    public function testTheApprovedChannelIsPublicPackagistWithTheGitHubArchiveOfThePackagesOwnRepository(): void
    {
        $profile = PublishedChannelProfile::approved(ReleaseArtifactPolicy::forThisPackage());

        self::assertSame(PublishedChannelProfile::APPROVED, $profile->name);
        self::assertSame('https://repo.packagist.org', $profile->repositoryUrl);
        self::assertSame('zip', $profile->distType);
        self::assertSame('https://api.github.com/repos/Maatify-ltd/php-language-core/zipball/' . self::$sha, ($profile->distUrl)(self::$sha));
        self::assertNotNull($profile->sourceUrl);
        self::assertSame('https://github.com/Maatify-ltd/php-language-core.git', ($profile->sourceUrl)());
        self::assertFalse($profile->local);
    }

    public function testOnlyAHttpsRepositoryCanBeAnApprovedChannelAndAFileRepositoryIsOnlyForATestProfile(): void
    {
        $url = static fn(string $sha): string => $sha;
        try {
            new PublishedChannelProfile('x', 'file:///tmp/repository', 'zip', $url, null);
            self::fail('A file:// repository must not be accepted as a channel unless it is flagged local.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('https://', $exception->getMessage());
        }
        self::assertTrue((new PublishedChannelProfile('x', 'file:///tmp/repository', 'zip', $url, null, true))->local);
        $this->expectException(\InvalidArgumentException::class);
        new PublishedChannelProfile('x', 'http://repo.packagist.org', 'zip', $url, null, true);
    }

    // ----- the installation ---------------------------------------------------------------------------------------

    public function testASourceInstallationIsNotAPassEvenWhenItsContentIsTheQualifiedContent(): void
    {
        $result = $this->verify(package: ['installation-source' => 'source']);

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'channel', 'observed installation mode is "source"');
        self::assertStringStartsWith('channel-fault with the qualified content intact', ReleaseArtifactPolicy::text($result['causeDisposition']), 'content is intact, so the channel is corrected and PAV repeated without a new release');
    }

    public function testTheInstallationModeComesFromComposerMetadataNotFromAFlag(): void
    {
        $result = $this->verify(package: ['installation-source' => null]);

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'channel', 'observed installation mode is "unknown"');
    }

    public function testAFailedDownloadIsNotPassAndItsCauseStaysUndetermined(): void
    {
        $result = $this->verify(installer: static function (): array {
            throw new PublishedChannelFault('dist download failed');
        });

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'channel', 'installation from the channel failed', 'dist download failed');
        self::assertStringStartsWith('undetermined', ReleaseArtifactPolicy::text($result['causeDisposition']));
        $sequence = $result['sequence'];
        self::assertIsArray($sequence);
        self::assertSame('cleanup', end($sequence), 'the temporary root is removed even when the installation fails');
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function wrongInstalledIdentity(): array
    {
        return [
            'another package installed' => [['name' => 'example/other'], 'installed package is not example/example-package'],
            'the next release candidate' => [['version' => 'v1.2.3-rc.2', 'version_normalized' => '1.2.3.0-RC2'], 'not the exact version ' . self::TARGET],
            'the stable version' => [['version' => 'v1.2.3', 'version_normalized' => '1.2.3.0'], 'not the exact version ' . self::TARGET],
            'a version that contradicts its normalized form' => [['version' => 'v1.2.3-rc.1', 'version_normalized' => '1.2.3.0-RC2'], 'not the exact version ' . self::TARGET],
            'no version' => [['version' => null], 'not the exact version ' . self::TARGET],
            'a dist of another commit' => [['dist' => ['type' => 'zip', 'url' => 'https://api.github.com/repos/example/example-package/zipball/x', 'reference' => 'abc']], 'installed dist reference is not the release-qualified SHA'],
            'no dist recorded' => [['dist' => null], 'installed dist reference is not the release-qualified SHA'],
            'a dist URL that differs from the metadata' => [['dist' => ['type' => 'zip', 'url' => 'https://mirror.invalid/x.zip', 'reference' => 'SHA']], 'differs from the repository metadata'],
            'a source of another commit' => [['source' => ['type' => 'git', 'url' => 'https://github.com/example/example-package.git', 'reference' => 'abc']], 'installed source reference'],
            'a source of another repository' => [['source' => ['type' => 'git', 'url' => 'https://github.com/someone-else/example-package.git', 'reference' => 'SHA']], 'installed source is not the approved repository'],
        ];
    }

    /** @param array<string, mixed> $package */
    #[DataProvider('wrongInstalledIdentity')]
    public function testTheInstalledPackageMustCarryTheExactIdentityAndTheQualifiedReferences(array $package, string $expected): void
    {
        foreach (['dist', 'source'] as $key) {
            if (isset($package[$key]) && is_array($package[$key]) && ($package[$key]['reference'] ?? null) === 'SHA') {
                $package[$key]['reference'] = self::$sha;
            }
        }

        $result = $this->verify(package: $package);

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'channel', $expected);
    }

    public function testAnInstalledPathOutsideTheFreshExternalInstallationRootIsNotInspectedOrTrusted(): void
    {
        $outside = ReleaseCommandRunner::makeTemporaryDirectory('maatify-outside-');
        $this->cleanup[] = $outside;
        ReleaseCommandRunner::run(['tar', '-xf', self::$evidenceDirectory . '/git-archive.tar', '-C', $outside]);

        $result = $this->verify(installer: function (string $work, string $name, string $version) use ($outside): array {
            return [...$this->fakeInstall($work, $name), 'packagePath' => $outside];
        });

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'channel', 'not inside the fresh external installation root');
        $installation = QualificationFixture::map($result['installation'] ?? null);
        self::assertNull($installation['contentHashes'], 'content outside the root is not read');
    }

    public function testAnInstalledPathThatEscapesTheRootThroughASymbolicLinkIsRejected(): void
    {
        $outside = ReleaseCommandRunner::makeTemporaryDirectory('maatify-outside-');
        $this->cleanup[] = $outside;
        ReleaseCommandRunner::run(['tar', '-xf', self::$evidenceDirectory . '/git-archive.tar', '-C', $outside]);

        $result = $this->verify(installer: function (string $work, string $name, string $version) use ($outside): array {
            $installation = $this->fakeInstall($work, $name);
            symlink($outside, $work . '/project/vendor/escape');

            return [...$installation, 'packagePath' => $work . '/project/vendor/escape'];
        });

        self::assertFailure($result, 'channel', 'not inside the fresh external installation root');
    }

    /** @return array<string, array{Closure, string}> */
    public static function wrongInstallationEvidence(): array
    {
        return [
            'a failed composer --version' => [static fn(array $i): array => [...$i, 'commands' => [['command' => 'composer --version', 'status' => 1], ['command' => 'composer update', 'status' => 0], ['command' => 'composer config --list', 'status' => 0]]], 'did not succeed (status 1): composer --version'],
            'a failed composer config' => [static fn(array $i): array => [...$i, 'commands' => [['command' => 'composer --version', 'status' => 0], ['command' => 'composer update', 'status' => 0], ['command' => 'composer config --list', 'status' => 3]]], 'did not succeed (status 3): composer config --list'],
            'no recorded update command' => [static fn(array $i): array => [...$i, 'commands' => [['command' => 'composer --version', 'status' => 0], ['command' => 'composer config --list', 'status' => 0]]], 'no successful `composer update` command'],
            'no recorded commands' => [static fn(array $i): array => [...$i, 'commands' => []], 'no successful `composer --version` command'],
            'no observed Composer version' => [static fn(array $i): array => [...$i, 'composerVersion' => ''], 'Composer version of the installation was not observed'],
            'no observed Composer configuration' => [static fn(array $i): array => [...$i, 'effectiveConfig' => "  \n"], 'effective Composer configuration'],
        ];
    }

    /** @param Closure(array<string, mixed>): array<string, mixed> $mutate */
    #[DataProvider('wrongInstallationEvidence')]
    public function testTheInstallationMustBeBackedByObservedComposerCommandsAndOutput(Closure $mutate, string $expected): void
    {
        $result = $this->verify(installer: function (string $work, string $name, string $version) use ($mutate): array {
            /** @var array{composerVersion: string, effectiveConfig: string, commands: list<array{command: string, status: int}>, installedPackage: array<string, mixed>, packagePath: string} $mutated */
            $mutated = $mutate($this->fakeInstall($work, $name));

            return $mutated;
        });

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'channel', $expected);
    }

    // ----- the installed content ------------------------------------------------------------------------------

    /** @return array<string, array{Closure, string}> */
    public static function tamperedContent(): array
    {
        return [
            'a required file removed' => [static fn(string $path) => unlink($path . '/LICENSE'), 'required file is missing from the installed package: LICENSE'],
            'a release-facing file altered' => [static fn(string $path) => file_put_contents($path . '/README.md', "altered\n"), 'differs from the qualified representation: README.md'],
            'a source file altered' => [static fn(string $path) => file_put_contents($path . '/src/Example.php', "<?php // altered\n"), 'differs from the qualified representation: src/Example.php'],
            'an extra file' => [static fn(string $path) => file_put_contents($path . '/extra.php', "<?php\n"), 'not part of the qualified representation: extra.php'],
            'a prohibited file added' => [static fn(string $path) => file_put_contents($path . '/.env', "SECRET=1\n"), 'not part of the qualified representation: .env'],
            'another required file removed' => [static fn(string $path) => unlink($path . '/llms.txt'), 'required file is missing from the installed package: llms.txt'],
        ];
    }

    /** @param Closure(string): void $tamper */
    #[DataProvider('tamperedContent')]
    public function testInstalledContentThatDiffersIsNotPassAndItIsProvenImmutableOnlyWhenThePublishedDistReadDirectlyDiffersToo(Closure $tamper, string $expected): void
    {
        // The installation differs and the published dist, read directly from the approved channel, differs in the same way.
        $result = $this->verify(tamper: $tamper, published: fn(): array => $this->tamperedQualifiedMap($tamper));

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'content', $expected);
        self::assertStringStartsWith('content-fault (proven)', ReleaseArtifactPolicy::text($result['causeDisposition']));
        self::assertStringContainsString('new exact release is required', ReleaseArtifactPolicy::text($result['causeDisposition']));
        self::assertStringContainsString('Never retag', ReleaseArtifactPolicy::text($result['causeDisposition']));
        self::assertSame('differs', QualificationFixture::map($result['publishedContent'] ?? null)['observed'] ?? null);
    }

    /** @param Closure(string): void $tamper */
    #[DataProvider('tamperedContent')]
    public function testInstalledContentThatDiffersWhileThePublishedDistIsIntactIsAChannelFaultAndNoNewReleaseIsPrescribed(Closure $tamper, string $expected): void
    {
        $result = $this->verify(tamper: $tamper);

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'content', $expected);
        self::assertStringStartsWith('channel-fault with the qualified content intact', ReleaseArtifactPolicy::text($result['causeDisposition']));
        self::assertStringNotContainsString('new exact release', ReleaseArtifactPolicy::text($result['causeDisposition']));
        self::assertSame('matches', QualificationFixture::map($result['publishedContent'] ?? null)['observed'] ?? null);
    }

    public function testAnInstalledContentMismatchWithoutAnIndependentReadOfThePublishedDistIsUndetermined(): void
    {
        $result = $this->verify(
            tamper: static fn(string $path) => file_put_contents($path . '/README.md', "altered\n"),
            published: static function (): array {
                throw new PublishedChannelFault('the dist host answered HTTP 503');
            },
        );

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'content', 'differs from the qualified representation: README.md');
        $disposition = ReleaseArtifactPolicy::text($result['causeDisposition']);
        self::assertStringStartsWith('undetermined', $disposition);
        self::assertStringContainsString('no new release is prescribed', $disposition);
        $observed = QualificationFixture::map($result['publishedContent'] ?? null);
        self::assertSame('unavailable', $observed['observed'] ?? null);
        self::assertStringContainsString('HTTP 503', ReleaseArtifactPolicy::text($observed['reason'] ?? ''), 'the observation is retained');
    }

    /** @return array<string, array{'matches'|'differs'|'unavailable', non-empty-string}> */
    public static function unreadableInstalledPath(): array
    {
        return [
            'the published dist is intact' => ['matches', 'channel-fault with the qualified content intact'],
            'the published dist is itself defective' => ['differs', 'content-fault (proven)'],
            'the published dist cannot be read' => ['unavailable', 'undetermined'],
        ];
    }

    /** @param 'matches'|'differs'|'unavailable' $published
     * @param non-empty-string $disposition
     */
    #[DataProvider('unreadableInstalledPath')]
    public function testAnUnreadableInstalledPathIsNeverByItselfAConfirmedImmutableContentFault(string $published, string $disposition): void
    {
        $result = $this->verify(
            installer: function (string $work, string $name, string $version): array {
                $installation = $this->fakeInstall($work, $name);
                ReleaseCommandRunner::removeTree($installation['packagePath']);
                file_put_contents($installation['packagePath'], 'not a directory: the installed package cannot be inspected');

                return $installation;
            },
            published: match ($published) {
                'matches' => fn(): array => $this->qualifiedMap(),
                'differs' => fn(): array => [...$this->qualifiedMap(), 'README.md' => str_repeat('0', 64)],
                'unavailable' => static function (): array {
                    throw new PublishedChannelFault('offline');
                },
            },
        );

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'content', 'installed package path cannot be inspected');
        self::assertStringStartsWith($disposition, ReleaseArtifactPolicy::text($result['causeDisposition']));
        if ($published !== 'differs') {
            self::assertStringNotContainsString('new exact release is required', ReleaseArtifactPolicy::text($result['causeDisposition']));
        }
    }

    public function testThePublishedDistIsNotReadWhenTheInstalledContentIsTheQualifiedContent(): void
    {
        $read = false;
        $result = $this->verify(published: function () use (&$read): array {
            $read = true;

            return [];
        });

        self::assertSame('PASS', $result['result']);
        self::assertFalse($read);
    }

    public function testTheQualifiedRepresentationIsTheGitArchiveEvenWhenTheComposerArchiveOmitsAFile(): void
    {
        // The channel serves the git archive (the GitHub archive of the tag); `composer archive` honours archive.exclude and omits
        // tests/Extra.php. The expected set is the git archive's, fixed before the installation, so an installation that lacks
        // tests/Extra.php does not match, whichever archive it happens to agree with.
        $manifest = json_decode(QualificationFixture::files(self::TARGET)['composer.json'], true);
        self::assertIsArray($manifest);
        $manifest['archive'] = ['exclude' => ['/tests/Extra.php']];
        $repository = QualificationFixture::repository(['tests/Extra.php' => "<?php\n", 'composer.json' => json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"], self::TARGET);
        $this->cleanup[] = $repository['root'];
        $directory = ReleaseCommandRunner::makeTemporaryDirectory('maatify-extra-');
        $this->cleanup[] = $directory;
        $evidence = (new ReleaseArtifactVerifier(QualificationFixture::policy()))->verify($repository['root'], self::TARGET, $repository['sha'], $directory);
        self::assertSame('PASS', $evidence['mechanical'], implode("\n", array_map(static fn(mixed $failure): string => ReleaseArtifactPolicy::text($failure), is_array($evidence['failures']) ? $evidence['failures'] : [])));
        $record = self::arrayOf(json_decode((string) file_get_contents($directory . '/release-artifact-evidence.json'), true));
        self::assertArrayHasKey('tests/Extra.php', self::arrayOf(self::arrayOf(self::arrayOf($record['archives'] ?? null)['git'] ?? null)['files'] ?? null));
        self::assertArrayNotHasKey('tests/Extra.php', self::arrayOf(self::arrayOf(self::arrayOf($record['archives'] ?? null)['composer'] ?? null)['files'] ?? null));

        $entry = $this->entry(reference: $repository['sha']);
        $result = $this->verifier(metadata: static fn(): array => [$entry], package: ['dist' => $entry['dist'], 'source' => $entry['source']], installer: function (string $work, string $name) use ($directory): array {
            $installation = $this->fakeInstall($work, $name);
            ReleaseCommandRunner::removeTree($installation['packagePath']);
            mkdir($installation['packagePath'], 0777, true);
            ReleaseCommandRunner::run(['tar', '-xf', $directory . '/composer-archive.tar', '-C', $installation['packagePath']]);

            return $installation;
        }, published: fn(): array => $this->qualifiedMap())->verify($directory . '/release-artifact-evidence.json', self::TARGET, $repository['sha'], QualificationFixture::git($repository['root'], ['rev-parse', 'HEAD^{tree}']), self::ACCEPTANCE, (string) hash_file('sha256', $directory . '/release-artifact-evidence.json'));

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'content', 'missing from the installed package: tests/Extra.php');
        self::assertSame('git-archive', QualificationFixture::map($result['expectedRepresentation'] ?? null)['name'] ?? null);
    }

    public function testACleanupThatCannotBeConfirmedIsNotPassAndItsDispositionImpliesNoRelease(): void
    {
        $result = $this->verify(installer: function (string $work, string $package, string $version): array {
            $installation = $this->fakeInstall($work, $package);
            // A directory the verifier cannot remove: it stays behind and is reported.
            mkdir($work . '/locked/inner', 0777, true);
            file_put_contents($work . '/locked/inner/file', 'x');
            chmod($work . '/locked', 0500);
            $this->cleanup[] = $work . '/locked';

            return $installation;
        });

        if (posix_geteuid() === 0) {
            self::markTestSkipped('A superuser can remove a read-only directory, so cleanup failure cannot be provoked.');
        }
        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'cleanup', 'was not removed');
        self::assertStringStartsWith('cleanup-fault', ReleaseArtifactPolicy::text($result['causeDisposition']));
        self::assertStringContainsString('No release is implied', ReleaseArtifactPolicy::text($result['causeDisposition']));
    }

    public function testAResultThatCannotBeRetainedIsAnErrorNotASilentPass(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('A superuser can write into a read-only directory.');
        }
        $directory = ReleaseCommandRunner::makeTemporaryDirectory('maatify-retain-');
        $this->cleanup[] = $directory;
        $result = $this->verify();
        PublishedArtifactVerifier::retain($directory, $result);
        self::assertFileExists($directory . '/' . PublishedArtifactVerifier::EVIDENCE_FILE);
        unlink($directory . '/' . PublishedArtifactVerifier::EVIDENCE_FILE);
        chmod($directory, 0500);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cannot be retained completely');
        PublishedArtifactVerifier::retain($directory, $result);
    }

    // ----- the real Composer, over a local file:// repository (a test channel profile; never the approved one) ---------

    public function testTheRealComposerInstallsAReleaseCandidateFromATarDistAndTheDistModeIsProvenFromInstalledJson(): void
    {
        $repository = $this->composerRepository(self::$sha);

        $result = $this->runReal($repository);

        self::assertSame('PASS', $result['result'], implode("\n", $this->failures($result)));
        self::assertSame('local-fixture-channel', $result['channel']);
        self::assertNotSame(PublishedChannelProfile::APPROVED, $result['channel'], 'an unrelated local archive can never be reported as the approved channel');
        $installation = QualificationFixture::map($result['installation'] ?? null);
        self::assertSame('dist', $installation['observedMode']);
        self::assertStringContainsString('Composer version', ReleaseArtifactPolicy::text($installation['composerVersion']));
        self::assertStringContainsString('preferred-install', ReleaseArtifactPolicy::text($installation['effectiveConfig']));
        $identity = QualificationFixture::map($installation['packageIdentity'] ?? null);
        self::assertSame(QualificationFixture::PACKAGE, $identity['name']);
        self::assertSame(self::PRETTY, $identity['version'], 'the pretty version of a v-prefixed tag');
        self::assertSame(self::NORMALIZED, $identity['version_normalized']);
        self::assertSame($this->qualifiedMap(), QualificationFixture::map($installation['contentHashes'] ?? null));
        self::assertTrue(str_contains(ReleaseArtifactPolicy::text($installation['path']), '/project/vendor/'));
    }

    public function testTheRealComposerResolvesTheExactReleaseCandidateAmongAdjacentOnes(): void
    {
        $repository = $this->composerRepository(self::$sha, adjacent: true);

        $result = $this->runReal($repository);

        self::assertSame('PASS', $result['result'], implode("\n", $this->failures($result)));
        $metadata = QualificationFixture::map($result['metadata'] ?? null);
        self::assertSame(self::PRETTY, $metadata['version']);
    }

    public function testARealZipDistWithAGitHubStyleArchiveRootIsInstalledAndComparedWithoutItsRoot(): void
    {
        if (!class_exists(ZipArchive::class)) {
            self::markTestSkipped('The zip extension is required to build a zip dist.');
        }
        $repository = $this->composerRepository(self::$sha, zipWithRoot: true);

        $result = $this->runReal($repository, 'zip');

        self::assertSame('PASS', $result['result'], implode("\n", $this->failures($result)));
        $installation = QualificationFixture::map($result['installation'] ?? null);
        self::assertSame('dist', $installation['observedMode']);
        self::assertSame($this->qualifiedMap(), QualificationFixture::map($installation['contentHashes'] ?? null), 'the archive root directory is not part of the package');
    }

    public function testTheRealComposerFailsClosedWhenTheDistCannotBeUsedAndFallsBackToSource(): void
    {
        $repository = $this->composerRepository(self::$sha, brokenDist: true, sourceUrl: self::$root);

        $result = $this->runReal($repository, 'tar', 'missing');

        self::assertSame('NOT PASS', $result['result']);
        $failures = implode("\n", $this->failures($result));
        self::assertMatchesRegularExpression('/channel: (The observed installation mode is "source"|The installation from the channel failed)/', $failures, 'a source fallback or a failed download is never a pass');
    }

    public function testTheRealComposerRejectsAPublishedDistThatDiffersFromTheQualifiedOneAsAProvenContentFault(): void
    {
        $repository = $this->composerRepository(self::$sha, tamperedReadme: true);

        $result = $this->runReal($repository);

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'content', 'differs from the qualified representation: README.md');
        self::assertStringStartsWith('content-fault (proven)', ReleaseArtifactPolicy::text($result['causeDisposition']), 'the dist read directly differs as well as the installation');
        $published = QualificationFixture::map($result['publishedContent'] ?? null);
        self::assertSame('differs', $published['observed'] ?? null);
        self::assertContains('README.md', is_array($published['differences'] ?? null) ? $published['differences'] : []);
    }

    // ----- the metadata document -----------------------------------------------------------------------------------

    public function testTheRepositoryMetadataIsExpandedFromComposersMinifiedFormOnlyWhenItDeclaresIt(): void
    {
        $directory = $this->metadataDirectory(['minified' => 'composer/2.0', 'packages' => [QualificationFixture::PACKAGE => [
            ['name' => QualificationFixture::PACKAGE, 'version' => '1.2.3', 'dist' => ['type' => 'zip', 'url' => 'u', 'reference' => 'r'], 'description' => 'kept'],
            ['version' => '1.2.2', 'description' => '__unset'],
        ]]]);

        $entries = (new PublishedArtifactChannel($this->localProfile($directory, 'zip')))->fetchMetadata(QualificationFixture::PACKAGE);

        self::assertCount(2, $entries);
        self::assertSame('1.2.2', $entries[1]['version']);
        self::assertSame(QualificationFixture::PACKAGE, $entries[1]['name'], 'an omitted field is inherited from the previous entry');
        self::assertArrayNotHasKey('description', $entries[1], '"__unset" removes the inherited field');
        self::assertSame(['type' => 'zip', 'url' => 'u', 'reference' => 'r'], $entries[1]['dist']);
    }

    public function testCompleteMetadataThatDoesNotDeclareMinificationIsNotExpandedFromItsNeighbours(): void
    {
        $directory = $this->metadataDirectory(['packages' => [QualificationFixture::PACKAGE => [
            ['name' => QualificationFixture::PACKAGE, 'version' => '1.2.3', 'dist' => ['type' => 'zip', 'url' => 'u', 'reference' => 'r']],
            ['version' => '1.2.2'],
        ]]]);

        $entries = (new PublishedArtifactChannel($this->localProfile($directory, 'zip')))->fetchMetadata(QualificationFixture::PACKAGE);

        self::assertCount(2, $entries);
        self::assertArrayNotHasKey('name', $entries[1], 'a complete document is read as it is: nothing is inherited, so no entry borrows another one\'s dist');
        self::assertArrayNotHasKey('dist', $entries[1]);
    }

    public function testMetadataDeclaringAnUnsupportedMinificationIsRefused(): void
    {
        $directory = $this->metadataDirectory(['minified' => 'composer/3.0', 'packages' => [QualificationFixture::PACKAGE => [['version' => '1.2.3']]]]);

        $this->expectException(PublishedChannelFault::class);
        $this->expectExceptionMessage('unsupported minification');
        (new PublishedArtifactChannel($this->localProfile($directory, 'zip')))->fetchMetadata(QualificationFixture::PACKAGE);
    }

    public function testMetadataThatHoldsNoEntryForThePackageIsRefused(): void
    {
        $directory = $this->metadataDirectory(['minified' => 'composer/2.0', 'packages' => ['example/other' => [['version' => '1.2.3']]]]);

        $this->expectException(PublishedChannelFault::class);
        $this->expectExceptionMessage('has no entry for ' . QualificationFixture::PACKAGE);
        (new PublishedArtifactChannel($this->localProfile($directory, 'zip')))->fetchMetadata(QualificationFixture::PACKAGE);
    }

    public function testVersionNormalizationAgreesWithComposersOwnParser(): void
    {
        $parserClass = 'Composer\Semver\VersionParser';
        if (!class_exists($parserClass)) {
            self::markTestSkipped('composer/semver is not installed to compare with.');
        }
        $parser = new $parserClass();
        foreach (['1.0.0-rc.1', 'v1.0.0-rc.1', '1.0.0-RC1', '1.0.0-rc.10', '1.0.0', 'v1.2.3-beta.2', '1.0', '2.1.0-alpha.3', '1.0.0-patch1', '1.0.0-dev'] as $version) {
            self::assertSame($parser->normalize($version), ReleaseArtifactPolicy::normalizeVersion($version), $version);
        }
        self::assertNull(ReleaseArtifactPolicy::normalizeVersion('latest'));
    }

    // ----- the command line ---------------------------------------------------------------------------------------

    public function testTheCommandLineEntryPointRefusesIncompleteArguments(): void
    {
        $run = $this->runCommandLine(['--target=1.0.0-rc.1']);

        self::assertSame(64, $run['status']);
        self::assertStringContainsString('Usage:', $run['stderr']);
    }

    /** @return array<string, array{string}> */
    public static function channelOptions(): array
    {
        return ['a repository URL' => ['--repository-url=https://repository.invalid'], 'a package' => ['--package=example/example-package']];
    }

    #[DataProvider('channelOptions')]
    public function testTheProductionEntryPointHasNoOptionToChooseAnotherPackageOrChannel(string $option): void
    {
        $run = $this->runCommandLine([...$this->commandLineArguments(), $option]);

        self::assertSame(64, $run['status'], $run['stdout'] . $run['stderr']);
        self::assertStringContainsString('fixed', $run['stderr']);
    }

    public function testTheProductionEntryPointRejectsEvidenceOfAnotherPackageBeforeAnyChannelAccessAndRetainsTheResult(): void
    {
        $directory = ReleaseCommandRunner::makeTemporaryDirectory('maatify-pav-out-');
        $this->cleanup[] = $directory;

        $run = $this->runCommandLine($this->commandLineArguments($directory . '/evidence'));

        self::assertSame(1, $run['status'], $run['stdout'] . $run['stderr']);
        $result = json_decode((string) file_get_contents($directory . '/evidence/' . PublishedArtifactVerifier::EVIDENCE_FILE), true);
        self::assertIsArray($result);
        self::assertSame('NOT PASS', $result['result']);
        self::assertSame(PublishedChannelProfile::APPROVED, $result['channel']);
        self::assertSame(['evidence-validated'], $result['sequence'], 'the fixed channel was not asked: the input is for another package');
        self::assertStringContainsString('evidence: The evidence is for another package', $run['stdout']);
    }

    // ----- helpers ------------------------------------------------------------------------------------------------

    /** @return list<string> */
    private function commandLineArguments(?string $evidenceDirectory = null): array
    {
        $directory = $evidenceDirectory ?? ReleaseCommandRunner::makeTemporaryDirectory('maatify-pav-args-') . '/evidence';

        return ['--target=' . self::TARGET, '--sha=' . self::$sha, '--tree=' . self::$tree, '--evidence=' . self::$evidenceDirectory . '/release-artifact-evidence.json', '--acceptance-reference=' . self::ACCEPTANCE, '--accepted-evidence-sha256=' . $this->evidenceDigest(), '--evidence-dir=' . $directory];
    }

    /**
     * @param list<string> $arguments
     * @return array{status: int, stdout: string, stderr: string}
     */
    private function runCommandLine(array $arguments): array
    {
        $script = dirname(__DIR__, 3) . '/scripts/verify-published-artifact.php';

        return ProcessRunner::run([PHP_BINARY, $script, ...$arguments], null, ['PATH' => (string) getenv('PATH'), 'HOME' => sys_get_temp_dir()]);
    }

    private function evidenceDigest(): string
    {
        return (string) hash_file('sha256', self::$evidenceDirectory . '/release-artifact-evidence.json');
    }

    /** @return array<string, mixed> */
    private function evidence(): array
    {
        $decoded = json_decode((string) file_get_contents(self::$evidenceDirectory . '/release-artifact-evidence.json'), true);
        self::assertIsArray($decoded);

        return self::arrayOf($decoded);
    }

    /** @return array<string, string> the qualified (git archive) file hashes */
    private function qualifiedMap(): array
    {
        $files = self::arrayOf(self::arrayOf(self::arrayOf($this->evidence()['archives'] ?? null)['git'] ?? null)['files'] ?? null);
        $map = [];
        foreach ($files as $path => $hash) {
            $map[$path] = ReleaseArtifactPolicy::text($hash);
        }

        return $map;
    }

    /**
     * The qualified content as an installation that was altered by the given function would hold it.
     *
     * @param Closure(string): mixed $tamper
     * @return array<string, string>
     */
    private function tamperedQualifiedMap(Closure $tamper): array
    {
        $directory = ReleaseCommandRunner::makeTemporaryDirectory('maatify-tampered-');
        $this->cleanup[] = $directory;
        ReleaseCommandRunner::run(['tar', '-xf', self::$evidenceDirectory . '/git-archive.tar', '-C', $directory]);
        $tamper($directory);
        $files = [];
        $base = (string) realpath($directory);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $info) {
            if ($info instanceof \SplFileInfo && $info->isFile()) {
                $files[substr($info->getPathname(), strlen($base) + 1)] = (string) hash_file('sha256', $info->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    /** A copy of the retained bundle (record and both archives) that a test may alter. */
    private function copyBundle(): string
    {
        $directory = ReleaseCommandRunner::makeTemporaryDirectory('maatify-bundle-copy-');
        $this->cleanup[] = $directory;
        foreach (['release-artifact-evidence.json', 'git-archive.tar', 'composer-archive.tar', 'git-archive.listing', 'composer-archive.listing'] as $file) {
            copy(self::$evidenceDirectory . '/' . $file, $directory . '/' . $file);
        }

        return $directory;
    }

    private function profile(): PublishedChannelProfile
    {
        return new PublishedChannelProfile(
            'fixture-channel',
            'https://repository.invalid',
            'zip',
            static fn(string $sha): string => 'https://api.github.com/repos/example/example-package/zipball/' . $sha,
            static fn(): string => 'https://github.com/example/example-package.git',
        );
    }

    /**
     * @param (Closure(): list<array<string, mixed>>)|null $metadata
     * @param (Closure(string, string, string): array{composerVersion: string, effectiveConfig: string, commands: list<array{command: string, status: int}>, installedPackage: array<string, mixed>, packagePath: string})|null $installer
     * @param (Closure(array<array-key, mixed>, string): array<string, mixed>)|null $published
     * @param array<string, mixed> $package overrides of the installed package record
     * @param (Closure(string): mixed)|null $tamper alters the installed files before they are compared
     */
    private function verifier(?Closure $metadata = null, ?Closure $installer = null, ?Closure $published = null, array $package = [], ?Closure $tamper = null): PublishedArtifactVerifier
    {
        return new PublishedArtifactVerifier(
            QualificationFixture::policy(),
            $this->profile(),
            $metadata ?? fn(): array => [$this->entry('v1.2.3-beta.2', '1.2.3.0-beta2', str_repeat('9', 40)), $this->entry()],
            $installer ?? fn(string $work, string $name, string $version): array => $this->fakeInstall($work, $name, $package, $tamper),
            function (array $dist, string $work) use ($published): array {
                $read = $published === null ? $this->qualifiedMap() : $published($dist, $work);

                if (array_key_exists('response', $read) && is_array($read['files'] ?? null)) {
                    return ['files' => self::stringMap($read['files']), 'response' => self::arrayOf($read['response'])];
                }

                return ['files' => self::stringMap($read), 'response' => self::completeResponse(count($read))];
            },
        );
    }

    /**
     * @param (Closure(array<string, mixed>): array<string, mixed>)|null $evidenceMutator
     * @param (Closure(): list<array<string, mixed>>)|null $metadata
     * @param (Closure(string, string, string): array{composerVersion: string, effectiveConfig: string, commands: list<array{command: string, status: int}>, installedPackage: array<string, mixed>, packagePath: string})|null $installer
     * @param (Closure(array<array-key, mixed>, string): array<string, mixed>)|null $published
     * @param array<string, mixed> $package overrides of the installed package record
     * @param (Closure(string): mixed)|null $tamper alters the installed files before they are compared
     * @param string|null $digest the evidence digest the recorded acceptance names (default: that of the evidence verified)
     * @return array<string, mixed>
     */
    private function verify(?Closure $evidenceMutator = null, ?Closure $metadata = null, ?Closure $installer = null, ?Closure $published = null, array $package = [], ?Closure $tamper = null, ?string $evidencePath = null, string $acceptance = self::ACCEPTANCE, ?string $digest = null): array
    {
        if ($evidencePath === null) {
            $directory = $this->copyBundle();
            $evidencePath = $directory . '/release-artifact-evidence.json';
            if ($evidenceMutator !== null) {
                file_put_contents($evidencePath, json_encode($evidenceMutator($this->evidence()), JSON_THROW_ON_ERROR));
            }
        }
        $digest ??= is_file($evidencePath) ? (string) hash_file('sha256', $evidencePath) : str_repeat('0', 64);

        return $this->verifier($metadata, $installer, $published, $package, $tamper)->verify($evidencePath, self::TARGET, self::$sha, self::$tree, $acceptance, $digest);
    }

    /** @return array<string, mixed> a Packagist-like metadata entry */
    private function entry(string $version = self::PRETTY, ?string $normalized = self::NORMALIZED, ?string $reference = null): array
    {
        $reference ??= self::$sha;
        $entry = [
            'name' => QualificationFixture::PACKAGE,
            'version' => $version,
            'dist' => ['type' => 'zip', 'url' => 'https://api.github.com/repos/example/example-package/zipball/' . $reference, 'reference' => $reference],
            'source' => ['type' => 'git', 'url' => 'https://github.com/example/example-package.git', 'reference' => $reference],
        ];
        if ($normalized !== null) {
            $entry['version_normalized'] = $normalized;
        }

        return $entry;
    }

    /**
     * Materialises the qualified git archive as the "installed" package, then applies the test's alteration.
     *
     * @param array<string, mixed> $package
     * @param (Closure(string): mixed)|null $tamper
     * @return array{composerVersion: string, effectiveConfig: string, commands: list<array{command: string, status: int}>, installedPackage: array<string, mixed>, packagePath: string}
     */
    private function fakeInstall(string $work, string $name, array $package = [], ?Closure $tamper = null): array
    {
        $path = $work . '/project/vendor/' . $name;
        mkdir($path, 0777, true);
        $extract = ReleaseCommandRunner::run(['tar', '-xf', self::$evidenceDirectory . '/git-archive.tar', '-C', $path]);
        self::assertSame(0, $extract['status'], $extract['stderr']);
        if ($tamper !== null) {
            $tamper($path);
        }
        $entry = $this->entry();

        return [
            'composerVersion' => 'Composer version test',
            'effectiveConfig' => '[preferred-install] dist',
            'commands' => [['command' => 'composer --version --no-ansi', 'status' => 0], ['command' => 'composer update --no-dev', 'status' => 0], ['command' => 'composer config --list', 'status' => 0]],
            'installedPackage' => array_merge(['name' => $name, 'version' => self::PRETTY, 'version_normalized' => self::NORMALIZED, 'installation-source' => 'dist', 'dist' => $entry['dist'], 'source' => $entry['source'], 'install-path' => '../' . $name], $package),
            'packagePath' => $path,
        ];
    }

    private function localProfile(string $repository, string $distType, string $distName = 'dist'): PublishedChannelProfile
    {
        $archive = $repository . '/' . $distName . '.' . $distType;

        return new PublishedChannelProfile('local-fixture-channel', 'file://' . $repository, $distType, static fn(): string => 'file://' . $archive, null, true);
    }

    /**
     * A local Composer repository (`file://`) serving the qualified archive as the `dist` of the fixture release
     * candidate, in Composer's minified `composer/2.0` form and with the pretty version of a v-prefixed tag.
     *
     * @return string the repository directory
     */
    private function composerRepository(string $sha, bool $brokenDist = false, ?string $sourceUrl = null, bool $tamperedReadme = false, bool $adjacent = false, bool $zipWithRoot = false): string
    {
        $directory = ReleaseCommandRunner::makeTemporaryDirectory('maatify-channel-');
        $this->cleanup[] = $directory;
        mkdir($directory . '/p2/example', 0777, true);
        $type = $zipWithRoot ? 'zip' : 'tar';
        $archive = $directory . '/dist.' . $type;
        if ($zipWithRoot) {
            $content = ReleaseCommandRunner::makeTemporaryDirectory('maatify-zip-content-');
            $this->cleanup[] = $content;
            ReleaseCommandRunner::run(['tar', '-xf', self::$evidenceDirectory . '/git-archive.tar', '-C', $content]);
            $zip = new ZipArchive();
            $zip->open($archive, ZipArchive::CREATE);
            $root = 'example-example-package-' . substr($sha, 0, 7) . '/';
            $zip->addEmptyDir($root);
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($content, \FilesystemIterator::SKIP_DOTS)) as $info) {
                if ($info instanceof \SplFileInfo && $info->isFile()) {
                    $zip->addFile($info->getPathname(), $root . substr($info->getPathname(), strlen($content) + 1));
                }
            }
            $zip->close();
        } else {
            copy(self::$evidenceDirectory . '/git-archive.tar', $archive);
        }
        if ($tamperedReadme) {
            $phar = new \PharData($archive);
            $phar->addFromString('README.md', "altered\n");
            unset($phar);
        }
        $entry = [
            'name' => QualificationFixture::PACKAGE,
            'version' => self::PRETTY,
            'version_normalized' => self::NORMALIZED,
            'type' => 'library',
            'license' => ['proprietary'],
            'dist' => ['type' => $type, 'url' => 'file://' . ($brokenDist ? $directory . '/missing.' . $type : $archive), 'reference' => $sha],
            'source' => ['type' => 'git', 'url' => $sourceUrl ?? 'https://example.invalid/example-package.git', 'reference' => $sha],
        ];
        $entries = [$entry];
        if ($adjacent) {
            $entries = [
                ['version' => 'v1.2.3-rc.2', 'version_normalized' => '1.2.3.0-RC2', 'dist' => ['type' => $type, 'url' => 'file://' . $directory . '/other.' . $type, 'reference' => str_repeat('9', 40)], 'source' => ['type' => 'git', 'url' => 'https://example.invalid/x.git', 'reference' => str_repeat('9', 40)]],
                $entry,
                ['version' => 'v1.2.3-rc.10', 'version_normalized' => '1.2.3.0-RC10', 'dist' => ['type' => $type, 'url' => 'file://' . $directory . '/other.' . $type, 'reference' => str_repeat('8', 40)], 'source' => ['type' => 'git', 'url' => 'https://example.invalid/x.git', 'reference' => str_repeat('8', 40)]],
            ];
        }
        file_put_contents($directory . '/p2/example/example-package.json', (string) json_encode(['minified' => 'composer/2.0', 'packages' => [QualificationFixture::PACKAGE => $entries]], JSON_UNESCAPED_SLASHES));
        file_put_contents($directory . '/packages.json', (string) json_encode(['metadata-url' => 'file://' . $directory . '/p2/%package%.json', 'available-packages' => [QualificationFixture::PACKAGE]], JSON_UNESCAPED_SLASHES));

        return $directory;
    }

    /**
     * Runs the real channel (metadata, Composer installation, direct read of the dist) against a local repository.
     *
     * @return array<string, mixed>
     */
    private function runReal(string $repository, string $distType = 'tar', string $distName = 'dist'): array
    {
        $profile = $this->localProfile($repository, $distType, $distName);
        $channel = new PublishedArtifactChannel($profile);
        $verifier = new PublishedArtifactVerifier(
            QualificationFixture::policy(),
            $profile,
            static fn(string $package): array => $channel->fetchMetadata($package),
            static fn(string $work, string $package, string $version): array => $channel->installIsolated($work, $package, $version),
            static fn(array $dist, string $work): array => $channel->fetchPublishedContent($dist, $work),
        );

        return $verifier->verify(self::$evidenceDirectory . '/release-artifact-evidence.json', self::TARGET, self::$sha, self::$tree, self::ACCEPTANCE, $this->evidenceDigest());
    }

    /** @param array<string, mixed> $document */
    private function metadataDirectory(array $document): string
    {
        $directory = ReleaseCommandRunner::makeTemporaryDirectory('maatify-metadata-');
        $this->cleanup[] = $directory;
        mkdir($directory . '/p2/example', 0777, true);
        file_put_contents($directory . '/p2/example/example-package.json', (string) json_encode($document));

        return $directory;
    }

    /**
     * @param array<string, mixed> $result
     * @return list<string>
     */
    private function failures(array $result): array
    {
        $failures = $result['failures'] ?? [];
        self::assertIsArray($failures);

        return array_values(array_map(static fn(mixed $failure): string => ReleaseArtifactPolicy::text($failure), $failures));
    }

    /** @param array<string, mixed> $result */
    private static function assertFailure(array $result, string $kind, string ...$fragments): void
    {
        $failures = $result['failures'] ?? [];
        self::assertIsArray($failures);
        foreach ($failures as $failure) {
            $text = ReleaseArtifactPolicy::text($failure);
            $all = str_starts_with($text, $kind . ': ');
            foreach ($fragments as $fragment) {
                $all = $all && str_contains($text, $fragment);
            }
            if ($all) {
                return;
            }
        }

        self::fail('Expected a ' . $kind . ' failure containing [' . implode('] [', $fragments) . "], got:\n" . implode("\n", array_map(static fn(mixed $failure): string => ReleaseArtifactPolicy::text($failure), $failures)));
    }

    /**
     * @return array<string, mixed>
     */
    private static function arrayOf(mixed $value): array
    {
        $typed = [];
        foreach (is_array($value) ? $value : [] as $key => $item) {
            $typed[ReleaseArtifactPolicy::text($key)] = $item;
        }

        return $typed;
    }

    /** @return array<string, string> */
    private static function stringMap(mixed $value): array
    {
        $map = [];
        foreach (is_array($value) ? $value : [] as $key => $item) {
            $map[(string) $key] = ReleaseArtifactPolicy::text($item);
        }

        return $map;
    }

    /** @return array<string, mixed> a positively established direct read of the approved archive */
    private static function completeResponse(int $files): array
    {
        return ['requestedUrl' => 'https://api.github.com/repos/example/example-package/zipball/' . str_repeat('a', 40), 'finalUrl' => 'https://codeload.github.com/example/example-package/legacy.zip/' . str_repeat('a', 40), 'finalStatus' => 200, 'hops' => [['url' => 'https://api.github.com/repos/example/example-package/zipball/' . str_repeat('a', 40), 'status' => 302], ['url' => 'https://codeload.github.com/example/example-package/legacy.zip/' . str_repeat('a', 40), 'status' => 200]], 'archiveType' => 'zip', 'archiveBytes' => 1000, 'archiveSha256' => str_repeat('d', 64), 'fileCount' => $files];
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        return array_values(array_map(static fn(mixed $item): string => ReleaseArtifactPolicy::text($item), is_array($value) ? $value : []));
    }

    /**
     * @param array<array-key, mixed> $evidence
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private static function withArchive(array $evidence, string $name, array $changes): array
    {
        $archives = self::arrayOf($evidence['archives'] ?? null);
        $archives[$name] = [...self::arrayOf($archives[$name] ?? null), ...$changes];

        return self::arrayOf([...$evidence, 'archives' => $archives]);
    }

    /**
     * @param array<array-key, mixed> $evidence
     * @return array<string, mixed>
     */
    private static function withFileHash(array $evidence, string $archive, string $file, string $hash): array
    {
        $files = self::arrayOf(self::arrayOf(self::arrayOf($evidence['archives'] ?? null)[$archive] ?? null)['files'] ?? null);
        $files[$file] = $hash;

        return self::withArchive($evidence, $archive, ['files' => $files]);
    }

    /**
     * @param array<array-key, mixed> $evidence
     * @return array<string, mixed>
     */
    private static function withoutFile(array $evidence, string $archive, string $file): array
    {
        $files = self::arrayOf(self::arrayOf(self::arrayOf($evidence['archives'] ?? null)[$archive] ?? null)['files'] ?? null);
        unset($files[$file]);

        return self::withArchive($evidence, $archive, ['files' => $files]);
    }

    /**
     * @param array<array-key, mixed> $evidence
     * @return array<string, mixed>
     */
    private static function withReleaseFacing(array $evidence, string $file, string $hash): array
    {
        $facing = self::arrayOf($evidence['releaseFacing'] ?? null);
        $facing[$file] = $hash;

        return self::arrayOf([...$evidence, 'releaseFacing' => $facing]);
    }

    /**
     * @param array<array-key, mixed> $evidence
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private static function withComponent(array $evidence, string $id, array $changes): array
    {
        $components = [];
        foreach (is_array($evidence['components'] ?? null) ? $evidence['components'] : [] as $component) {
            $row = self::arrayOf($component);
            $components[] = ($row['id'] ?? null) === $id ? [...$row, ...$changes] : $row;
        }

        return self::arrayOf([...$evidence, 'components' => $components]);
    }

    /**
     * @param array<array-key, mixed> $evidence
     * @return array<string, mixed>
     */
    private static function withoutComponent(array $evidence, string $id): array
    {
        $components = [];
        foreach (is_array($evidence['components'] ?? null) ? $evidence['components'] : [] as $component) {
            if ((self::arrayOf($component)['id'] ?? null) !== $id) {
                $components[] = $component;
            }
        }

        return self::arrayOf([...$evidence, 'components' => $components]);
    }
}
