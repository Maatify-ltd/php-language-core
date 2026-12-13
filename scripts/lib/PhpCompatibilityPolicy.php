<?php

declare(strict_types=1);

/**
 * Non-executing Composer boundary checks for the Owner-approved DEC-013 compatibility scope.
 * These declared boundaries are not interpreter security floors. Changing them requires
 * reconciliation of DEC-013; the security policy cannot silently widen or narrow eligibility.
 */
final class PhpCompatibilityPolicy
{
    private function __construct() {}

    /** @return list<array{string, bool, string}> version, expected acceptance, label */
    public static function boundaryCases(): array
    {
        return [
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
        ];
    }

    /**
     * Evaluates every boundary case against a `require.php` constraint with Composer's own semantics.
     *
     * @param callable(string, string): bool $satisfies (version, constraint) => whether the constraint accepts it
     * @return list<array{string, bool, bool, string}> version, expected, actual, label
     */
    public static function evaluate(string $constraint, callable $satisfies): array
    {
        $results = [];
        foreach (self::boundaryCases() as [$version, $expected, $label]) {
            $results[] = [$version, $expected, $satisfies($version, $constraint), $label];
        }

        return $results;
    }
}
