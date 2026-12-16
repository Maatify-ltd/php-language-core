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
use ReleaseArtifactPolicy;
use ReleaseArtifactVerifier;
use ReleaseCommandRunner;
use RuntimeException;

require_once dirname(__DIR__, 3) . '/scripts/lib/PublishedArtifactVerifier.php';
require_once dirname(__DIR__, 3) . '/scripts/lib/PublishedArtifactChannel.php';

/**
 * Published Artifact Verification (CI Workflow Standard §2.6; Testing Standard §4.5): post-publication consumption of
 * the retained qualification evidence. The qualification state is produced by the real Release Artifact Verification
 * of a test-owned repository; the channel is deterministic (a fake, or a real Composer over a local `file://`
 * repository), so no live documentation, network access or release tag is used. Each case fails for its own reason.
 */
final class PublishedArtifactVerificationTest extends TestCase
{
    private const ACCEPTANCE = 'https://example.invalid/issues/1#issuecomment-1';

    private static string $root = '';
    private static string $sha = '';
    private static string $evidenceDirectory = '';

    /** @var list<string> */
    private array $cleanup = [];

    public static function setUpBeforeClass(): void
    {
        $repository = QualificationFixture::repository();
        self::$root = $repository['root'];
        self::$sha = $repository['sha'];
        self::$evidenceDirectory = ReleaseCommandRunner::makeTemporaryDirectory('maatify-qualified-');
        $evidence = (new ReleaseArtifactVerifier(QualificationFixture::policy()))->verify(self::$root, QualificationFixture::TARGET, self::$sha, self::$evidenceDirectory);
        self::assertSame('PASS', $evidence['mechanical']);
    }

    public static function tearDownAfterClass(): void
    {
        ReleaseCommandRunner::removeTree(self::$root);
        ReleaseCommandRunner::removeTree(self::$evidenceDirectory);
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            ReleaseCommandRunner::removeTree($path);
        }
        $this->cleanup = [];
    }

    public function testTheQualifiedPublishedArtifactPassesAndTheExpectedRepresentationIsFixedBeforeInstallation(): void
    {
        $result = $this->verify();

        self::assertSame('PASS', $result['result'], implode("\n", $this->failures($result)));
        self::assertSame([], $result['failures']);
        self::assertSame('none', $result['causeDisposition']);
        self::assertSame(['evidence-validated', 'representation-fixed', 'metadata-read', 'installed', 'compared', 'cleanup'], $result['sequence']);
        $representation = $result['expectedRepresentation'];
        self::assertIsArray($representation);
        self::assertSame('git-archive', $representation['name']);
        self::assertSame(self::ACCEPTANCE, $result['leadAcceptanceReference']);
        self::assertStringContainsString('neither establishes Publication State', ReleaseArtifactPolicy::text($result['meaning']));
        $installation = $result['installation'];
        self::assertIsArray($installation);
        self::assertSame('dist', $installation['observedMode']);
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
        return [
            'another package' => [static fn(array $e): array => [...$e, 'package' => 'example/other'], 'another package'],
            'another target' => [static fn(array $e): array => [...$e, 'target' => '1.2.2'], 'another target'],
            'another commit' => [static fn(array $e): array => [...$e, 'sha' => str_repeat('c', 40)], 'another commit'],
            'a failed mechanical result' => [static fn(array $e): array => [...$e, 'mechanical' => 'FAIL'], 'not PASS'],
            'another schema' => [static fn(array $e): array => [...$e, 'schema' => 99], 'supported schema'],
            'no git archive hashes' => [static fn(array $e): array => self::withArchive($e, 'git', ['files' => []]), 'git archive'],
            'no composer archive hash' => [static fn(array $e): array => self::withArchive($e, 'composer', ['sha256' => null]), 'archive hash for the composer archive'],
            'no required files' => [static fn(array $e): array => [...$e, 'requiredFiles' => []], 'no required files'],
            'a required file without a hash in an archive' => [static fn(array $e): array => self::withoutFile($e, 'composer', 'LICENSE'), 'no hash in one of the archives: LICENSE'],
            'the archives disagreeing on a release-facing file' => [static fn(array $e): array => self::withFileHash($e, 'composer', 'README.md', str_repeat('d', 64)), 'disagree between the archives and the tree: README.md'],
            'a release-facing hash that does not match the archives' => [static fn(array $e): array => self::withReleaseFacing($e, 'README.md', str_repeat('e', 64)), 'disagree between the archives and the tree: README.md'],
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
    }

    /** @return array<string, array{string}> */
    public static function missingAcceptanceReferences(): array
    {
        return ['empty' => [''], 'blank' => ['   '], 'several words' => ['accepted by the lead']];
    }

    #[DataProvider('missingAcceptanceReferences')]
    public function testTheReferenceToTheRecordedLeadAcceptanceIsRequired(string $reference): void
    {
        $result = $this->verify(acceptance: $reference);

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'evidence', 'Lead acceptance');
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

    public function testAnotherVersionInTheMetadataIsNotTheExactVersion(): void
    {
        $result = $this->verify(metadata: fn(): array => [$this->entry(version: '1.2.2'), $this->entry(version: '1.2.4')]);

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'channel', 'exposes no exact version 1.2.3');
    }

    /** @return array<string, array{Closure, string}> */
    public static function wrongMetadata(): array
    {
        return [
            'no dist at all (a source-only delivery has no Decision)' => [static fn(array $e): array => [...$e, 'dist' => null], 'exposes no dist'],
            'a dist without a URL' => [static fn(array $e): array => [...$e, 'dist' => ['type' => 'zip', 'reference' => str_repeat('a', 40)]], 'exposes no dist'],
            'a dist of another commit' => [static fn(array $e): array => [...$e, 'dist' => [...self::arrayOf($e['dist'] ?? null), 'reference' => str_repeat('f', 40)]], 'dist reference is not the release-qualified SHA'],
            'a source of another commit' => [static fn(array $e): array => [...$e, 'source' => ['type' => 'git', 'url' => 'https://example.invalid/x.git', 'reference' => str_repeat('f', 40)]], 'source reference is not the release-qualified SHA'],
            'another package name' => [static fn(array $e): array => [...$e, 'name' => 'example/other'], 'another package'],
        ];
    }

    /** @param Closure(array<string, mixed>): array<string, mixed> $mutate */
    #[DataProvider('wrongMetadata')]
    public function testMetadataThatDoesNotMatchTheQualifiedCommitFailsBeforeAnyInstallation(Closure $mutate, string $expected): void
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
            'another version' => [['version' => '1.2.2'], 'not the exact version 1.2.3'],
            'a dist of another commit' => [['dist' => ['type' => 'zip', 'url' => 'https://api.github.com/repos/example/example-package/zipball/x', 'reference' => 'abc']], 'installed dist reference is not the release-qualified SHA'],
            'no dist recorded' => [['dist' => null], 'installed dist reference is not the release-qualified SHA'],
            'a dist URL that differs from the metadata' => [['dist' => ['type' => 'zip', 'url' => 'https://mirror.invalid/x.zip', 'reference' => 'SHA']], 'differs from the repository metadata'],
            'a source of another commit' => [['source' => ['type' => 'git', 'url' => 'https://example.invalid/x.git', 'reference' => 'abc']], 'installed source reference'],
        ];
    }

    /** @param array<string, mixed> $package */
    #[DataProvider('wrongInstalledIdentity')]
    public function testTheInstalledPackageMustCarryTheExactVersionAndTheQualifiedReferences(array $package, string $expected): void
    {
        if (isset($package['dist']) && is_array($package['dist']) && ($package['dist']['reference'] ?? null) === 'SHA') {
            $package['dist']['reference'] = self::$sha;
        }

        $result = $this->verify(package: $package);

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
    public function testInstalledContentThatDiffersFromTheQualifiedRepresentationIsAContentFault(Closure $tamper, string $expected): void
    {
        $result = $this->verify(tamper: $tamper);

        self::assertSame('NOT PASS', $result['result']);
        self::assertFailure($result, 'content', $expected);
        self::assertStringStartsWith('content-fault', ReleaseArtifactPolicy::text($result['causeDisposition']), 'an immutable-content fault needs a new exact version, never a retag');
        self::assertStringContainsString('new exact release', ReleaseArtifactPolicy::text($result['causeDisposition']));
    }

    public function testTheQualifiedRepresentationIsFixedFromTheChannelNotChosenByWhicheverArchiveMatches(): void
    {
        // The channel serves the git archive (GitHub tag archive); it holds a file the composer archive lacks. The expected
        // set is that of the git archive, fixed before the installation, so the installed content cannot pick what matches.
        $withExtra = self::withFileHash($this->evidence(), 'git', 'tests/Extra.php', str_repeat('1', 64));

        $result = $this->verify(evidenceMutator: static fn(array $e): array => $withExtra);

        self::assertSame('NOT PASS', $result['result'], 'the installed content lacks tests/Extra.php that the qualified (git) representation holds');
        self::assertFailure($result, 'content', 'missing from the installed package: tests/Extra.php');
        self::assertSame('git-archive', QualificationFixture::map($result['expectedRepresentation'] ?? null)['name'] ?? null);
        self::assertSame(['evidence-validated', 'representation-fixed', 'metadata-read', 'installed', 'compared', 'cleanup'], $result['sequence'], 'the representation is fixed before the channel is asked');
    }

    public function testACleanupThatCannotBeConfirmedIsNotPass(): void
    {
        $result = $this->verify(installer: function (string $work, string $package, string $version): array {
            $installation = $this->fakeInstall($work, $package, $version);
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
        foreach ($this->cleanup as $path) {
            @chmod($path, 0700);
        }
    }

    // ----- the real Composer, over a local file:// repository ---------------------------------------------------

    public function testTheRealEntryPointInstallsFromARepositoryAndProvesTheDistMode(): void
    {
        $repository = $this->composerRepository(self::$sha);

        $run = $this->runEntryPoint($repository);

        self::assertSame(0, $run['status'], $run['stdout'] . $run['stderr']);
        $result = $this->retainedResult($run['directory']);
        self::assertSame('PASS', $result['result']);
        $installation = $result['installation'];
        self::assertIsArray($installation);
        self::assertSame('dist', $installation['observedMode']);
        self::assertStringContainsString('Composer version', ReleaseArtifactPolicy::text($installation['composerVersion']));
        self::assertStringContainsString('preferred-install', ReleaseArtifactPolicy::text($installation['effectiveConfig']));
    }

    public function testTheRealEntryPointFailsClosedWhenTheDistCannotBeUsedAndComposerFallsBackToSource(): void
    {
        $repository = $this->composerRepository(self::$sha, brokenDist: true, sourceUrl: self::$root);

        $run = $this->runEntryPoint($repository);

        self::assertSame(1, $run['status'], $run['stdout'] . $run['stderr']);
        $result = $this->retainedResult($run['directory']);
        self::assertSame('NOT PASS', $result['result']);
        $failures = implode("\n", $this->failures($result));
        self::assertMatchesRegularExpression('/channel: (The observed installation mode is "source"|The installation from the channel failed)/', $failures, 'a source fallback or a failed download is never a pass');
    }

    public function testTheRealEntryPointRejectsAnInstalledContentThatDiffersFromTheQualifiedOne(): void
    {
        $repository = $this->composerRepository(self::$sha, tamperedReadme: true);

        $run = $this->runEntryPoint($repository);

        self::assertSame(1, $run['status'], $run['stdout'] . $run['stderr']);
        $result = $this->retainedResult($run['directory']);
        self::assertFailure($result, 'content', 'differs from the qualified representation: README.md');
        self::assertStringStartsWith('content-fault', ReleaseArtifactPolicy::text($result['causeDisposition']));
    }

    public function testTheRealEntryPointRefusesIncompleteArguments(): void
    {
        $script = dirname(__DIR__, 3) . '/scripts/verify-published-artifact.php';

        $run = ProcessRunner::run([PHP_BINARY, $script, '--target=1.0.0-rc.1'], null, ['PATH' => (string) getenv('PATH'), 'HOME' => sys_get_temp_dir()]);

        self::assertSame(64, $run['status']);
        self::assertStringContainsString('Usage:', $run['stderr']);
    }

    public function testTheRepositoryMetadataIsExpandedFromComposersMinifiedForm(): void
    {
        $directory = ReleaseCommandRunner::makeTemporaryDirectory('maatify-metadata-');
        $this->cleanup[] = $directory;
        mkdir($directory . '/p2/example', 0777, true);
        file_put_contents($directory . '/p2/example/example-package.json', (string) json_encode(['minified' => 'composer/2.0', 'packages' => [QualificationFixture::PACKAGE => [
            ['name' => QualificationFixture::PACKAGE, 'version' => '1.2.3', 'dist' => ['type' => 'zip', 'url' => 'u', 'reference' => 'r'], 'description' => 'kept'],
            ['version' => '1.2.2', 'description' => '__unset'],
        ]]]));

        $entries = PublishedArtifactChannel::fetchMetadata('file://' . $directory, QualificationFixture::PACKAGE);

        self::assertCount(2, $entries);
        self::assertSame('1.2.2', $entries[1]['version']);
        self::assertSame(QualificationFixture::PACKAGE, $entries[1]['name'], 'an omitted field is inherited from the previous entry');
        self::assertArrayNotHasKey('description', $entries[1], '"__unset" removes the inherited field');
        self::assertSame(['type' => 'zip', 'url' => 'u', 'reference' => 'r'], $entries[1]['dist']);
    }

    // ----- helpers ------------------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function evidence(): array
    {
        $decoded = json_decode((string) file_get_contents(self::$evidenceDirectory . '/release-artifact-evidence.json'), true);
        self::assertIsArray($decoded);
        $typed = [];
        foreach ($decoded as $key => $value) {
            $typed[ReleaseArtifactPolicy::text($key)] = $value;
        }

        return $typed;
    }

    /**
     * @param (Closure(array<string, mixed>): array<string, mixed>)|null $evidenceMutator
     * @param (Closure(): list<array<string, mixed>>)|null $metadata
     * @param (Closure(string, string, string): array{composerVersion: string, effectiveConfig: string, commands: list<array{command: string, status: int}>, installedPackage: array<string, mixed>, packagePath: string})|null $installer
     * @param array<string, mixed> $package overrides of the installed package record
     * @param (Closure(string): void)|null $tamper alters the installed files before they are compared
     * @return array<string, mixed>
     */
    private function verify(?Closure $evidenceMutator = null, ?Closure $metadata = null, ?Closure $installer = null, array $package = [], ?Closure $tamper = null, ?string $evidencePath = null, string $acceptance = self::ACCEPTANCE): array
    {
        if ($evidencePath === null) {
            $evidencePath = self::$evidenceDirectory . '/release-artifact-evidence.json';
            if ($evidenceMutator !== null) {
                $directory = ReleaseCommandRunner::makeTemporaryDirectory('maatify-evidence-copy-');
                $this->cleanup[] = $directory;
                $evidencePath = $directory . '/evidence.json';
                file_put_contents($evidencePath, json_encode($evidenceMutator($this->evidence()), JSON_THROW_ON_ERROR));
            }
        }
        $verifier = new PublishedArtifactVerifier(
            QualificationFixture::policy(),
            $metadata ?? fn(): array => [$this->entry(version: '1.2.2'), $this->entry()],
            $installer ?? fn(string $work, string $name, string $version): array => $this->fakeInstall($work, $name, $version, $package, $tamper),
        );

        return $verifier->verify($evidencePath, QualificationFixture::TARGET, self::$sha, $acceptance);
    }

    /** @return array<string, mixed> */
    private function entry(string $version = QualificationFixture::TARGET): array
    {
        $reference = $version === QualificationFixture::TARGET ? self::$sha : str_repeat('9', 40);

        return [
            'name' => QualificationFixture::PACKAGE,
            'version' => $version,
            'dist' => ['type' => 'zip', 'url' => 'https://api.github.com/repos/example/example-package/zipball/' . $reference, 'reference' => $reference],
            'source' => ['type' => 'git', 'url' => 'https://github.com/example/example-package.git', 'reference' => $reference],
        ];
    }

    /**
     * Materialises the qualified git archive as the "installed" package, then applies the test's alteration.
     *
     * @param array<string, mixed> $package
     * @param (Closure(string): void)|null $tamper
     * @return array{composerVersion: string, effectiveConfig: string, commands: list<array{command: string, status: int}>, installedPackage: array<string, mixed>, packagePath: string}
     */
    private function fakeInstall(string $work, string $name, string $version, array $package = [], ?Closure $tamper = null): array
    {
        $path = $work . '/project/vendor/' . $name;
        mkdir($path, 0777, true);
        $extract = ReleaseCommandRunner::run(['tar', '-xf', self::$evidenceDirectory . '/git-archive.tar', '-C', $path]);
        self::assertSame(0, $extract['status'], $extract['stderr']);
        if ($tamper !== null) {
            $tamper($path);
        }
        $entry = $this->entry($version);

        return [
            'composerVersion' => 'Composer version test',
            'effectiveConfig' => '[preferred-install] dist',
            'commands' => [['command' => 'composer update', 'status' => 0]],
            'installedPackage' => array_merge(['name' => $name, 'version' => $version, 'installation-source' => 'dist', 'dist' => $entry['dist'], 'source' => $entry['source']], $package),
            'packagePath' => $path,
        ];
    }

    /**
     * A local Composer repository (`file://`) serving the qualified archive as a `dist` for the fixture package.
     *
     * @return string the repository directory
     */
    private function composerRepository(string $sha, bool $brokenDist = false, ?string $sourceUrl = null, bool $tamperedReadme = false): string
    {
        $directory = ReleaseCommandRunner::makeTemporaryDirectory('maatify-channel-');
        $this->cleanup[] = $directory;
        mkdir($directory . '/p2/example', 0777, true);
        $archive = $directory . '/dist.tar';
        copy(self::$evidenceDirectory . '/git-archive.tar', $archive);
        if ($tamperedReadme) {
            $phar = new \PharData($archive);
            $phar->addFromString('README.md', "altered\n");
            unset($phar);
        }
        $entry = [
            'name' => QualificationFixture::PACKAGE,
            'version' => QualificationFixture::TARGET,
            'version_normalized' => '1.2.3.0',
            'type' => 'library',
            'license' => ['proprietary'],
            'dist' => ['type' => 'tar', 'url' => 'file://' . ($brokenDist ? $directory . '/missing.tar' : $archive), 'reference' => $sha],
            'source' => ['type' => 'git', 'url' => $sourceUrl ?? 'https://example.invalid/example-package.git', 'reference' => $sha],
        ];
        file_put_contents($directory . '/p2/example/example-package.json', (string) json_encode(['minified' => 'composer/2.0', 'packages' => [QualificationFixture::PACKAGE => [$entry]]], JSON_UNESCAPED_SLASHES));
        file_put_contents($directory . '/packages.json', (string) json_encode(['metadata-url' => 'file://' . $directory . '/p2/%package%.json', 'available-packages' => [QualificationFixture::PACKAGE]], JSON_UNESCAPED_SLASHES));

        return $directory;
    }

    /** @return array{status: int, stdout: string, stderr: string, directory: string} */
    private function runEntryPoint(string $repository): array
    {
        $directory = ReleaseCommandRunner::makeTemporaryDirectory('maatify-pav-out-');
        $this->cleanup[] = $directory;
        $evidenceDirectory = $directory . '/evidence';
        $script = dirname(__DIR__, 3) . '/scripts/verify-published-artifact.php';
        $command = [PHP_BINARY, $script, '--target=' . QualificationFixture::TARGET, '--sha=' . self::$sha, '--evidence=' . self::$evidenceDirectory . '/release-artifact-evidence.json', '--acceptance-reference=' . self::ACCEPTANCE, '--evidence-dir=' . $evidenceDirectory, '--repository-url=file://' . $repository, '--package=' . QualificationFixture::PACKAGE];
        $run = ReleaseCommandRunner::run($command, null, ['PATH' => (string) getenv('PATH'), 'HOME' => $directory]);

        return [...$run, 'directory' => $evidenceDirectory];
    }

    /** @return array<string, mixed> */
    private function retainedResult(string $directory): array
    {
        $file = $directory . '/' . PublishedArtifactVerifier::EVIDENCE_FILE;
        self::assertFileExists($file, 'PAV evidence is retained even for NOT PASS');
        $decoded = json_decode((string) file_get_contents($file), true);
        self::assertIsArray($decoded);
        $typed = [];
        foreach ($decoded as $key => $value) {
            $typed[ReleaseArtifactPolicy::text($key)] = $value;
        }

        return $typed;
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
}
