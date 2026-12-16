# Decision Index

## Discovery Status

Current discovery surface for the durable engineering decisions of this package. A choice gets a record only when it has a continuing effect with an independent material impact on later work (Decision Governance §2); implementation work that follows an existing standard or contract does not by itself require a Decision Record and is tracked in the [Standards Conformance Register](../conformance/STANDARDS_CONFORMANCE_REGISTER.md).

The two records below were recorded by explicit Owner authorization on 2026-12-16 as current decisions; they do not claim an earlier formal adoption date. An empty index was valid discovery before this change, not proof that no material decision exists. The earlier historical records are not restored; their history stays in Git.

## Decisions

| Decision ID | Title | Status | Scope / Concern | Decision Record | Canonical Contract / Current Owner | Supersedes | Superseded By |
|---|---|---|---|---|---|---|---|
| DEC-015 | Fallback integrity belongs to guarded library writes, with no database trigger | ACTIVE | Registry schema and fallback mutations | [DEC-015](DEC-015-fallback-integrity-in-guarded-writes.md) | [Schema](../../schema/schema.language_core.sql), [DATABASE.md](../../DATABASE.md), guarded repository and service contracts, [Package Reference](../../LANGUAGE_CORE_PACKAGE_REFERENCE.md) | — | — |
| DEC-016 | One qualified bound matched-mutation owner; no matched updates inside an ordinary raw caller scope | ACTIVE | The five matched identity mutations and shared connection integration | [DEC-016](DEC-016-qualified-matched-mutation-owner.md) | Gate, repository and service contracts, [Package Reference](../../LANGUAGE_CORE_PACKAGE_REFERENCE.md) | — | — |
