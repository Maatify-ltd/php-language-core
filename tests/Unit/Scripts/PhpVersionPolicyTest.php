<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Scripts;

use Composer\Semver\Semver;
use Maatify\LanguageCore\Tests\Support\ProcessRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhpVersionPolicy;
use PhpCompatibilityPolicy;

require_once dirname(__DIR__, 3) . '/scripts/lib/PhpVersionPolicy.php';
require_once dirname(__DIR__, 3) . '/scripts/lib/PhpCompatibilityPolicy.php';

/** Tests actual-interpreter security separately from the Owner-selected Composer compatibility scope. */
final class PhpVersionPolicyTest extends TestCase
{
    /** @return array<string, array{int, bool}> version id, acceptable */
    public static function installedVersions(): array
    {
        return [
            '8.4 floor' => [80428, true],
            '8.4 above the floor' => [80431, true],
            '8.4 one below the floor' => [80427, false],
            '8.4.0' => [80400, false],
            '8.5 floor' => [80513, true],
            '8.5 above the floor' => [80520, true],
            '8.5 one below the floor' => [80512, false],
            '8.5.0' => [80500, false],
            '8.6.0 (reviewed official evidence)' => [80600, true],
            '8.3 (outside the constraint)' => [80330, false],
            '7.4' => [70433, false],
            '9.0' => [90000, false],
        ];
    }

    #[DataProvider('installedVersions')]
    public function testTheInterpreterNeedsACanonicalFloorOrReviewedBranchEvidence(int $versionId, bool $acceptable): void
    {
        $problem = PhpVersionPolicy::installedProblem($versionId, PhpVersionPolicy::format($versionId));

        self::assertSame($acceptable, $problem === null, (string) $problem);
    }

    public function testTheProblemNamesTheFloorOrTheMissingFloor(): void
    {
        self::assertSame('Installed PHP 8.4.27 is below the patch floor of its minor (8.4.28).', PhpVersionPolicy::installedProblem(80427, '8.4.27'));
        self::assertSame('PHP minor 8.7 has no declared floor; qualification requires official branch security evidence.', PhpVersionPolicy::installedProblem(80700, '8.7.0'));
    }

    /** @return array<string, array{int, string, bool}> version id, full PHP_VERSION, acceptable */
    public static function versionStrings(): array
    {
        return [
            'plain stable at the 8.4 floor' => [80428, '8.4.28', true],
            'plain stable at the 8.5 floor' => [80513, '8.5.13', true],
            'plain stable above the floor' => [80531, '8.5.31', true],
            'Debian suffix of a stable build' => [80428, '8.4.28-1+deb13u1', true],
            'Ubuntu suffix of a stable build' => [80428, '8.4.28-1ubuntu1', true],
            'a suffix that contains rc as part of a word' => [80428, '8.4.28-1~archlinux', true],
            'RC at the 8.5 floor id' => [80513, '8.5.13RC1', false],
            'RC with a dash' => [80513, '8.5.13-RC2', false],
            'RC lower case' => [80513, '8.5.13rc1', false],
            'RC of a distribution build' => [80513, '8.5.13~rc1-1', false],
            'RC at the 8.4 floor id' => [80428, '8.4.28RC1', false],
            'beta at the floor id' => [80513, '8.5.13beta1', false],
            'alpha at the floor id' => [80513, '8.5.13alpha2', false],
            'development build at the floor' => [80513, '8.5.13-dev', false],
            'nightly style build' => [80600, '8.6.0-dev', false],
            'the id of the floor with another version string' => [80428, '8.4.29', false],
            'an unreadable string' => [80428, 'abc', false],
            'an empty string' => [80428, '', false],
            'a string without a patch' => [80428, '8.4', false],
            'below the floor even when stable' => [80427, '8.4.27', false],
            'reviewed 8.6 patch without a canonical floor' => [80600, '8.6.0', true],
            'unreviewed 8.6 patch' => [80601, '8.6.1', false],
            'unknown minor' => [80700, '8.7.0', false],
        ];
    }

    #[DataProvider('versionStrings')]
    public function testOnlyAStableBuildWithQualifiedSecurityEvidencePasses(int $versionId, string $versionString, bool $acceptable): void
    {
        $problem = PhpVersionPolicy::installedProblem($versionId, $versionString);

        self::assertSame($acceptable, $problem === null, $versionString . ': ' . (string) $problem);
    }

    public function testAPrereleaseIsRefusedWithAMessageThatNamesIt(): void
    {
        self::assertSame(
            'Installed PHP 8.5.13RC1 is a prerelease (Alpha, Beta, RC or development build), not a Stable patch.',
            PhpVersionPolicy::installedProblem(80513, '8.5.13RC1'),
        );
        self::assertSame(
            'The installed PHP version "8.4.29" does not agree with PHP_VERSION_ID 80428.',
            PhpVersionPolicy::installedProblem(80428, '8.4.29'),
        );
    }

    public function testTheFloorScriptPassesTheFullVersionStringToThePolicy(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/verify-php-floor.php');

        self::assertStringContainsString('PhpVersionPolicy::installedProblem(PHP_VERSION_ID, PHP_VERSION)', $script);
        self::assertStringContainsString("'Installed PHP ' . PHP_VERSION . ' (PHP_VERSION_ID ' . PHP_VERSION_ID . ')'", $script, 'the full version is recorded');
    }

    public function testTheFloorsAreTheOnesOfThePinnedRuntimeSecurityStandard(): void
    {
        self::assertSame([80400 => 80428, 80500 => 80513], PhpVersionPolicy::FLOORS);
    }

    public function testTheFloorScriptAgreesWithThePolicyForTheInterpreterRunningTheTest(): void
    {
        $result = ProcessRunner::run([PHP_BINARY, dirname(__DIR__, 3) . '/scripts/verify-php-floor.php'], null, ['PATH' => (string) getenv('PATH')]);

        self::assertSame(PhpVersionPolicy::installedProblem(PHP_VERSION_ID, PHP_VERSION) === null ? 0 : 1, $result['status'], $result['stderr']);
        self::assertStringContainsString('Installed PHP ' . PHP_VERSION . ' (PHP_VERSION_ID ' . PHP_VERSION_ID . ')', $result['stdout'], 'the actual patch is recorded');
    }

    public function testTheTechnicalBoundariesDoNotTrackSecurityPatchFloors(): void
    {
        self::assertSame([
            ['8.3.99', false, 'below the technical minimum'],
            ['8.4.0', true, 'technical minimum'],
            ['8.4.1', true, 'compatible patch'],
            ['8.4.99', true, 'compatible 8.4 patch'],
            ['8.5.0', true, 'admitted minor'],
            ['8.5.99', true, 'compatible 8.5 patch'],
            ['8.6.0', true, 'released eligible minor'],
            ['8.7.0', true, 'forward eligible minor'],
            ['8.99.0', true, 'same-major eligibility'],
            ['9.0.0', false, 'excluded major'],
        ], PhpCompatibilityPolicy::boundaryCases());
    }

    public function testThePackagesRequirePhpConstraintPassesTheBoundaryCases(): void
    {
        $constraint = $this->declaredConstraint();

        foreach (PhpCompatibilityPolicy::evaluate($constraint, Semver::satisfies(...)) as [$version, $expected, $actual, $label]) {
            self::assertSame($expected, $actual, $label . ' (' . $version . ') against ' . $constraint);
        }
    }

    /** @return array<string, array{string, string}> constraint, the case it must get wrong */
    public static function wrongConstraints(): array
    {
        return [
            'admits an older minor' => ['>=8.3.0 <8.6.0', 'below the technical minimum'],
            'raises the minimum patch' => ['>=8.4.1 <8.6.0', 'technical minimum'],
            'retains obsolete security bounds' => ['>=8.4.27 <8.5.0 || >=8.5.12 <8.6.0', 'technical minimum'],
            'drops 8.5' => ['>=8.4.0 <8.5.0', 'admitted minor'],
            'artificially caps released minor' => ['>=8.4.0 <8.6.0', 'released eligible minor'],
            'artificially caps future minor' => ['>=8.4.0 <8.7.0', 'forward eligible minor'],
            'admits the next major' => ['>=8.4.0', 'excluded major'],
        ];
    }

    #[DataProvider('wrongConstraints')]
    public function testAConstraintThatDoesNotMatchTheDeclaredScopeIsCaught(string $constraint, string $caughtCase): void
    {
        $wrong = [];
        foreach (PhpCompatibilityPolicy::evaluate($constraint, Semver::satisfies(...)) as [, $expected, $actual, $label]) {
            if ($expected !== $actual) {
                $wrong[] = $label;
            }
        }

        self::assertContains($caughtCase, $wrong);
    }

    public function testTheSupersededSecurityFloorsCannotQualify(): void
    {
        self::assertNotNull(PhpVersionPolicy::installedProblem(80427, '8.4.27'));
        self::assertNotNull(PhpVersionPolicy::installedProblem(80512, '8.5.12'));
    }

    public function testSecurityEvidenceBindsTheActualPinnedSource(): void
    {
        $root = dirname(__DIR__, 3) . '/docs/php-engineering-standards';
        $manifest = (string) file_get_contents($root . '/STANDARDS_MANIFEST.md');
        $standard = (string) file_get_contents($root . '/standards/php/PHP_RUNTIME_SECURITY_STANDARD.md');
        $evidence = PhpVersionPolicy::securityEvidence($manifest, $standard);

        self::assertStringContainsString('14505abd4e3790a02c0e0830aa3bd273ebbc0e70', $evidence);
        self::assertStringContainsString('std-php-runtime-security 1.0.0', $evidence);
        self::assertStringContainsString(hash('sha256', $standard), $evidence);
    }

    /** @return array<string, array{string}> */
    public static function invalidPolicySources(): array
    {
        return ['missing manifest' => ['manifest'], 'missing standard' => ['standard'], 'changed floor' => ['floor']];
    }

    #[DataProvider('invalidPolicySources')]
    public function testMissingOrInconsistentSecurityEvidenceCannotQualify(string $broken): void
    {
        $root = dirname(__DIR__, 3) . '/docs/php-engineering-standards';
        $manifest = (string) file_get_contents($root . '/STANDARDS_MANIFEST.md');
        $standard = (string) file_get_contents($root . '/standards/php/PHP_RUNTIME_SECURITY_STANDARD.md');
        if ($broken === 'manifest') {
            $manifest = '';
        } elseif ($broken === 'standard') {
            $standard = '';
        } else {
            $standard = str_replace('| 8.4 | 8.4.28 |', '| 8.4 | 8.4.29 |', $standard);
        }

        $this->expectException(\RuntimeException::class);
        PhpVersionPolicy::securityEvidence($manifest, $standard);
    }

    public function testComposerEligibilityDoesNotEstablishSecurityQualification(): void
    {
        self::assertTrue(Semver::satisfies('8.4.27', $this->declaredConstraint()));
        self::assertNotNull(PhpVersionPolicy::installedProblem(80427, '8.4.27'));
        self::assertTrue(Semver::satisfies('8.5.12', $this->declaredConstraint()));
        self::assertNotNull(PhpVersionPolicy::installedProblem(80512, '8.5.12'));
    }

    public function testOfficialBranchEvidenceHasNoMatchingPublishedAdvisory(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/verification/php-8.6-security.json');
        $evidence = json_decode($source, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($evidence);
        self::assertSame('8.6.0', $evidence['php_version']);
        self::assertIsArray($evidence['advisories']);
        self::assertSame($evidence['advisory_count'], count($evidence['advisories']));
        $rangeCount = 0;
        foreach ($evidence['advisories'] as $advisory) {
            self::assertIsArray($advisory);
            self::assertIsArray($advisory['ranges']);
            self::assertIsString($advisory['ghsa_id']);
            foreach ($advisory['ranges'] as $range) {
                self::assertIsString($range);
                self::assertFalse(Semver::satisfies('8.6.0', $range), $advisory['ghsa_id'] . ': ' . $range);
                ++$rangeCount;
            }
        }
        self::assertSame($evidence['range_count'], $rangeCount);
        self::assertArrayNotHasKey(80600, PhpVersionPolicy::FLOORS, 'Official branch evidence is not a canonical floor.');
        self::assertNull(PhpVersionPolicy::installedProblem(80600, '8.6.0'));
        self::assertNotNull(PhpVersionPolicy::installedProblem(80601, '8.6.1'), 'A higher unreviewed patch does not inherit qualification.');
        self::assertTrue(Semver::satisfies('8.7.0', $this->declaredConstraint()), 'Future eligibility is independent.');
        self::assertNotNull(PhpVersionPolicy::installedProblem(80700, '8.7.0'));
    }

    /** @return array<string, array{string}> */
    public static function inconsistentBranchEvidence(): array
    {
        return [
            'unreviewed version' => ['version'],
            'untrusted advisory source' => ['source'],
            'empty advisory snapshot' => ['empty'],
            'incomplete range snapshot' => ['ranges'],
            'counter-consistent truncated snapshot' => ['truncated'],
            'changed matching range' => ['matching'],
        ];
    }

    #[DataProvider('inconsistentBranchEvidence')]
    public function testIncompleteBranchEvidenceFailsBeforeQualification(string $fault): void
    {
        $root = dirname(__DIR__, 3);
        $branch = json_decode((string) file_get_contents($root . '/docs/verification/php-8.6-security.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($branch);
        if ($fault === 'version') {
            $branch['php_version'] = '8.6.1';
        } elseif ($fault === 'source') {
            $branch['advisories_source'] = 'https://example.invalid/advisories';
        } elseif ($fault === 'empty') {
            $branch['advisories'] = [];
            $branch['advisory_count'] = 0;
        } elseif ($fault === 'truncated') {
            self::assertIsArray($branch['advisories']);
            $remaining = [];
            $ranges = 0;
            foreach ($branch['advisories'] as $advisory) {
                self::assertIsArray($advisory);
                if ($advisory['ghsa_id'] !== 'GHSA-54hq-v5wp-fqgv') {
                    self::assertIsArray($advisory['ranges']);
                    $remaining[] = $advisory;
                    $ranges += count($advisory['ranges']);
                }
            }
            $branch['advisories'] = $remaining;
            $branch['advisory_count'] = count($remaining);
            $branch['range_count'] = $ranges;
        } elseif ($fault === 'matching') {
            self::assertIsArray($branch['advisories']);
            self::assertIsArray($branch['advisories'][0]);
            self::assertIsArray($branch['advisories'][0]['ranges']);
            $branch['advisories'][0]['ranges'][0] = '>=8.6.0 <8.6.1';
        } else {
            $branch['range_count'] = -1;
        }

        $this->expectException(\RuntimeException::class);
        PhpVersionPolicy::securityEvidence(
            (string) file_get_contents($root . '/docs/php-engineering-standards/STANDARDS_MANIFEST.md'),
            (string) file_get_contents($root . '/docs/php-engineering-standards/standards/php/PHP_RUNTIME_SECURITY_STANDARD.md'),
            json_encode($branch, JSON_THROW_ON_ERROR),
        );
    }

    private function declaredConstraint(): string
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        $require = $composer['require'] ?? null;
        self::assertIsArray($require);
        $constraint = $require['php'] ?? null;
        self::assertIsString($constraint);

        return $constraint;
    }
}
