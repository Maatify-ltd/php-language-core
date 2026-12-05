# DEC-002 — The Package Owns the Language Registry That Host Tables Reference

- **Decision ID:** `DEC-002`
- **Title:** The Package Owns the Language Registry That Host Tables Reference
- **Status:** `ACTIVE`
- **Date:** `2026-11-16`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Package boundary / persistence ownership
- **Canonical Contract / Current Owner:** Package Reference (created in W1)
- **Supersedes:** None
- **Superseded By:** None

## Context

Host tables (currencies, AR platform, content documents, geo and others) hold foreign keys to `maa_language_core_languages(id)` (the table was named `languages` when this decision was taken on 2026-11-16; renamed in W3, 2026-11-17). The standard forbids foreign keys and JOINs from a package to Host tables; it is silent on Host tables referencing a package table.

## Decision

`LanguageCore` keeps owning the language registry and Host tables may reference it. The package never references Host tables.

The Owner confirmed this in an interactive question in the working session of 2026-11-16.

## Consequences

Host foreign keys to the registry survive the table rename (W3). Host code reads registry data through package contracts (W4).
