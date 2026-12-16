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
     * @param (Closure(array<array-key, mixed>, string): array<string, string>)|null $published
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
            $published ?? fn(): array => $this->qualifiedMap(),
        );
    }

    /**
     * @param (Closure(array<string, mixed>): array<string, mixed>)|null $evidenceMutator
     * @param (Closure(): list<array<string, mixed>>)|null $metadata
     * @param (Closure(string, string, string): array{composerVersion: string, effectiveConfig: string, commands: list<array{command: string, status: int}>, installedPackage: array<string, mixed>, packagePath: string})|null $installer
     * @param (Closure(array<array-key, mixed>, string): array<string, string>)|null $published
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
