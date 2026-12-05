<?php

declare(strict_types=1);

namespace Maatify\LanguageCore\Tests\Unit\Scripts;

use Composer\Semver\Semver;
use Maatify\LanguageCore\Tests\Support\ProcessRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PhpVersionPolicy;

require_once dirname(__DIR__, 3) . '/scripts/lib/PhpVersionPolicy.php';

/**
 * The patch-floor policy behind `scripts/verify-php-floor.php` and `scripts/verify-php-constraint.php`
 * (CI Workflow Standard §7.1): the installed-interpreter check and the `require.php` boundary check, with versions
 * simulated (no interpreter below a floor is run). The root is the package root in the monorepo and in the extracted
 * repository alike.
 */
final class PhpVersionPolicyTest extends TestCase
{
    /** @return array<string, array{int, bool}> version id, acceptable */
    public static function installedVersions(): array
    {
        return [
            '8.4 floor' => [80427, true],
            '8.4 above the floor' => [80431, true],
            '8.4 one below the floor' => [80426, false],
            '8.4.0' => [80400, false],
            '8.5 floor' => [80512, true],
            '8.5 above the floor' => [80520, true],
            '8.5 one below the floor' => [80511, false],
            '8.5.0' => [80500, false],
            '8.6.0 (no declared floor)' => [80600, false],
            '8.3 (outside the constraint)' => [80330, false],
            '7.4' => [70433, false],
            '9.0' => [90000, false],
        ];
    }

    #[DataProvider('installedVersions')]
    public function testTheInstalledInterpreterIsCheckedAgainstTheFloorOfItsMinor(int $versionId, bool $acceptable): void
    {
        $problem = PhpVersionPolicy::installedProblem($versionId, PhpVersionPolicy::format($versionId));

        self::assertSame($acceptable, $problem === null, (string) $problem);
    }

    public function testTheProblemNamesTheFloorOrTheMissingFloor(): void
    {
        self::assertSame('Installed PHP 8.4.26 is below the patch floor of its minor (8.4.27).', PhpVersionPolicy::installedProblem(80426, '8.4.26'));
        self::assertSame('PHP minor 8.6 has no declared floor and is outside the supported constraint.', PhpVersionPolicy::installedProblem(80600, '8.6.0'));
    }

    /** @return array<string, array{int, string, bool}> version id, full PHP_VERSION, acceptable */
    public static function versionStrings(): array
    {
        return [
            'plain stable at the 8.4 floor' => [80427, '8.4.27', true],
            'plain stable at the 8.5 floor' => [80512, '8.5.12', true],
            'plain stable above the floor' => [80531, '8.5.31', true],
            'Debian suffix of a stable build' => [80427, '8.4.27-1+deb13u1', true],
            'Ubuntu suffix of a stable build' => [80427, '8.4.27-1ubuntu1', true],
            'a suffix that contains rc as part of a word' => [80427, '8.4.27-1~archlinux', true],
            'RC at the 8.5 floor id' => [80512, '8.5.12RC1', false],
            'RC with a dash' => [80512, '8.5.12-RC2', false],
            'RC lower case' => [80512, '8.5.12rc1', false],
            'RC of a distribution build' => [80512, '8.5.12~rc1-1', false],
            'RC at the 8.4 floor id' => [80427, '8.4.27RC1', false],
            'beta at the floor id' => [80512, '8.5.12beta1', false],
            'alpha at the floor id' => [80512, '8.5.12alpha2', false],
            'development build above the floor' => [80513, '8.5.13-dev', false],
            'nightly style build' => [80600, '8.6.0-dev', false],
            'the id of the floor with another version string' => [80427, '8.4.28', false],
            'an unreadable string' => [80427, 'abc', false],
            'an empty string' => [80427, '', false],
            'a string without a patch' => [80427, '8.4', false],
            'below the floor even when stable' => [80426, '8.4.26', false],
            'a minor without a floor' => [80600, '8.6.0', false],
        ];
    }

    #[DataProvider('versionStrings')]
    public function testOnlyAStableBuildAtOrAboveTheFloorQualifiesAMinor(int $versionId, string $versionString, bool $acceptable): void
    {
        $problem = PhpVersionPolicy::installedProblem($versionId, $versionString);

        self::assertSame($acceptable, $problem === null, $versionString . ': ' . (string) $problem);
    }

    public function testAPrereleaseIsRefusedWithAMessageThatNamesIt(): void
    {
        self::assertSame(
            'Installed PHP 8.5.12RC1 is a prerelease (Alpha, Beta, RC or development build), not a Stable patch.',
            PhpVersionPolicy::installedProblem(80512, '8.5.12RC1'),
        );
        self::assertSame(
            'The installed PHP version "8.4.28" does not agree with PHP_VERSION_ID 80427.',
            PhpVersionPolicy::installedProblem(80427, '8.4.28'),
        );
    }

    public function testTheFloorScriptPassesTheFullVersionStringToThePolicy(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/verify-php-floor.php');

        self::assertStringContainsString('PhpVersionPolicy::installedProblem(PHP_VERSION_ID, PHP_VERSION)', $script);
        self::assertStringContainsString("'Installed PHP ' . PHP_VERSION . ' (PHP_VERSION_ID ' . PHP_VERSION_ID . ')'", $script, 'the full version is recorded');
    }

    public function testTheFloorsAreTheOnesOfTheComposerPackageStandard(): void
    {
        self::assertSame([80400 => 80427, 80500 => 80512], PhpVersionPolicy::FLOORS);
    }

    public function testTheBoundaryCasesAcceptEachFloorAndRejectTheBelowAndTheNextMinor(): void
    {
        self::assertSame([
            ['8.4.27', true, 'floor of 8.4'],
            ['8.4.26', false, 'patch below the floor of 8.4'],
            ['8.5.12', true, 'floor of 8.5'],
            ['8.5.11', false, 'patch below the floor of 8.5'],
            ['8.6.0', false, 'first patch of the next minor without a floor'],
        ], PhpVersionPolicy::boundaryCases());
    }

    public function testThePackagesRequirePhpConstraintPassesTheBoundaryCases(): void
    {
        $constraint = $this->declaredConstraint();

        foreach (PhpVersionPolicy::evaluate($constraint, Semver::satisfies(...)) as [$version, $expected, $actual, $label]) {
            self::assertSame($expected, $actual, $label . ' (' . $version . ') against ' . $constraint);
        }
    }

    /** @return array<string, array{string, string}> constraint, the case it must get wrong */
    public static function wrongConstraints(): array
    {
        return [
            'accepts the patch below the 8.4 floor' => ['>=8.4.26 <8.5.0 || >=8.5.12 <8.6.0', 'patch below the floor of 8.4'],
            'accepts all of 8.4' => ['>=8.4.0 <8.5.0 || >=8.5.12 <8.6.0', 'patch below the floor of 8.4'],
            'accepts the patch below the 8.5 floor' => ['>=8.4.27 <8.5.0 || >=8.5.0 <8.6.0', 'patch below the floor of 8.5'],
            'rejects the 8.4 floor' => ['>=8.4.28 <8.5.0 || >=8.5.12 <8.6.0', 'floor of 8.4'],
            'rejects the 8.5 floor' => ['>=8.4.27 <8.5.0 || >=8.5.13 <8.6.0', 'floor of 8.5'],
            'admits the next minor (forward eligibility not decided)' => ['>=8.4.27 <8.5.0 || >=8.5.12 <9.0.0', 'first patch of the next minor without a floor'],
            'a caret range' => ['^8.4', 'patch below the floor of 8.4'],
        ];
    }

    #[DataProvider('wrongConstraints')]
    public function testAConstraintThatDoesNotMatchTheFloorsIsCaught(string $constraint, string $caughtCase): void
    {
        $wrong = [];
        foreach (PhpVersionPolicy::evaluate($constraint, Semver::satisfies(...)) as [, $expected, $actual, $label]) {
            if ($expected !== $actual) {
                $wrong[] = $label;
            }
        }

        self::assertContains($caughtCase, $wrong);
    }

    public function testTheFloorScriptAgreesWithThePolicyForTheInterpreterRunningTheTest(): void
    {
        $result = ProcessRunner::run([PHP_BINARY, dirname(__DIR__, 3) . '/scripts/verify-php-floor.php'], null, ['PATH' => (string) getenv('PATH')]);

        self::assertSame(PhpVersionPolicy::installedProblem(PHP_VERSION_ID, PHP_VERSION) === null ? 0 : 1, $result['status'], $result['stderr']);
        self::assertStringContainsString('Installed PHP ' . PHP_VERSION . ' (PHP_VERSION_ID ' . PHP_VERSION_ID . ')', $result['stdout'], 'the actual patch is recorded');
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
