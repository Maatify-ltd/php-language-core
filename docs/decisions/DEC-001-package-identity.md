# DEC-001 — Package Identity: maatify/php-language-core, Namespace Stays Maatify\LanguageCore

- **Decision ID:** `DEC-001`
- **Title:** Package Identity: maatify/php-language-core, Namespace Stays Maatify\LanguageCore
- **Status:** `ACTIVE`
- **Date:** `2026-11-16`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Package, repository, namespace and table naming
- **Canonical Contract / Current Owner:** `composer.json` (created in W1)
- **Supersedes:** None
- **Superseded By:** None

## Context

The standard fixes the patterns `maatify/php-{domain}`, `php-{domain}`, `Maatify\{PackageName}\` and `maa_{package_short_name}_`, but not the domain word. Names are hard to change after publication.

## Decision

Domain slug `language-core`: Composer package `maatify/php-language-core`, repository `php-language-core`, namespace `Maatify\LanguageCore\` (unchanged), table short name `language_core` (tables `maa_language_core_*`).

The Owner chose this option over `php-language` in an interactive question in the working session of 2026-11-16.

## Consequences

The namespace is kept, so consumer imports do not change. The table rename reaches Host DDL, foreign keys and raw SQL and is closed in W3.
