# DEC-012 — Independent Development and Public Repository Boundary

- **Decision ID:** `DEC-012`
- **Status:** `ACTIVE`
- **Date:** `2026-12-05`
- **Decision Authority:** Owner explicitly requested public independent development and removal of consuming-application names.
- **Scope / Concern:** Development ownership, public content and consumer upgrade sequencing
- **Canonical Contract / Current Owner:** `AGENTS.md`, repository metadata and the conformance register
- **Supersedes:** None
- **Superseded By:** None

## Decision

This repository owns all further package development, review, standards upgrades and release qualification. Consumer applications keep their existing embedded snapshot until an accepted release candidate is published and a separately verified Composer integration replaces it. No automatic consumer upgrade or database change is part of package development.

Public source, documentation, fixtures, issues and commit messages use generic consumer identifiers. Required package/dependency identities and the publisher identity remain explicit. Source provenance and private integration evidence are retained privately. Historical external work-item labels in inherited engineering records are evidence labels, not issue numbers in this repository. Generic fixture identifiers are illustrative and do not identify a consumer application. Pinned standards remain exact upstream copies.

## Current release boundary

The package is unpublished. Closed: matched-mutation correction ([#1](https://github.com/Maatify-ltd/php-language-core/issues/1)) merged as `0b21c0b` (PR #9); pinned-standards upgrade ([#2](https://github.com/Maatify-ltd/php-language-core/issues/2)) closed by PR #7; PHP/CI reconciliation ([#6](https://github.com/Maatify-ltd/php-language-core/issues/6)) closed by PR #8. Open: first-RC qualification ([#3](https://github.com/Maatify-ltd/php-language-core/issues/3)) and schema-comment/migration sequencing ([#4](https://github.com/Maatify-ltd/php-language-core/issues/4)). Existing material contracts remain binding until an approved supersession. Repository creation does not close those concerns or authorize a tag, release or consumer deployment.
