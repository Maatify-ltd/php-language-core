<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

// The normative baseline is PHP-FIG PER Coding Style 3.1. php-cs-fixer ships no 3.1 rule set yet, so the baseline is
// verified by two programs together (`composer format:check`): this configuration enforces @PER-CS3x0 (PER Coding
// Style 3.0) with no rule disabled or overridden, and scripts/verify-per-cs-3-1.php verifies the 3.1 differences.
//
// Known limit: a compound attribute on an anonymous class (#[A, B] class {}): the verifier accepts
// the §8 compound form, but php-cs-fixer 3.95 rewrites declaration indentation incompatibly (adds
// parentheses, repositions indentation). Use separate #[A] #[B] attribute groups to avoid the rewrite.
//
$finder = Finder::create()
    ->in([__DIR__ . '/src', __DIR__ . '/scripts', __DIR__ . '/tests', __DIR__ . '/examples'])
    ->append([__FILE__])
    ->name('*.php');

return (new Config())
    ->setRiskyAllowed(false)
    ->setRules([
        '@PER-CS3x0' => true,
    ])
    ->setFinder($finder);
