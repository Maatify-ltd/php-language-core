<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

// The formatting baseline is php-cs-fixer's supported, non-risky `@PER-CS3x0` preset with no rule disabled or
// overridden. `composer format` applies it and `composer format:check` is its non-mutating dry run, both over this same
// configuration. The preset is the reference formatter, not a claim of full PER Coding Style 3.1 conformance.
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
