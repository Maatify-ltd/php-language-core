# DEC-005 — Repository Organization: Maatify-ltd

- **Decision ID:** `DEC-005`
- **Status:** `ACTIVE`
- **Date:** `2026-11-18`
- **Decision Authority:** Owner
- **Scope / Concern:** Repository identity and public metadata
- **Canonical Contract / Current Owner:** `composer.json` `homepage` and `support`
- **Supersedes:** None
- **Superseded By:** None

## Context

The repository organization had to be selected before publication. Private consumer-integration evidence is retained separately; it is not a public package dependency or reference surface.

## Decision

The repository is `https://github.com/Maatify-ltd/php-language-core`. Composer identity remains `maatify/php-language-core`; the PHP namespace remains `Maatify\LanguageCore\` (DEC-001).

## Implementation status

The Owner authorized creation as a public independent development repository on 2026-12-05. The repository exists and Composer metadata points to it. No release candidate or Stable release is published. This decision does not waive release qualification.
