# DEC-015: Fallback integrity belongs to guarded library writes, with no database trigger

- **Decision ID:** DEC-015
- **Status:** ACTIVE
- **Date:** 2026-12-16 (current Owner confirmation; this record does not claim an earlier formal adoption date)
- **Decision Authority:** Owner
- **Scope / Concern:** Registry schema and fallback mutations (`fallback_language_id` of `maa_language_core_languages`)

## Context

A language may point at another language as its fallback. A self-fallback or a cycle of any length makes the stored links unusable to a Host that follows them. The schema stores the link as a self-referencing foreign key with `ON DELETE SET NULL`. The option of guarding the invariant inside the database was investigated in [#3](https://github.com/Maatify-ltd/php-language-core/issues/3#issuecomment-7704414393).

## Decision

1. Retain the foreign key with `ON DELETE SET NULL` and add no database-level guard: no trigger and no new schema constraint.
2. The no-self-fallback and no-cycle guarantee is a property of the supported guarded write path (`LanguageRepositoryInterface::linkFallbackUnlessCycle`, reached through `LanguageManagementService::setFallbackLanguage`), together with its lock and release boundary. It is not a global database invariant.
3. A writer that issues SQL against the tables, or implements the repository contract itself, owns the invariant for those writes. The package does not repair stored cycles and prescribes no recursive consumer policy.

## Rationale

- A `CHECK` constraint cannot be combined with a referential action such as `ON DELETE SET NULL` on the same column, so the schema cannot express the rule declaratively.
- A trigger would add deployment privileges and operational requirements for every Host that installs the schema, and a trigger that forbids only a self-link would not solve the general cycle problem.
- The guarded path already serializes fallback changes with its named lock and locking reads, so two concurrent changes cannot close a cycle between them.

## Consequences

- The schema stays portable and installs without extra privileges.
- Raw SQL writers and alternate repository implementations are responsible for the invariant on their own writes.
- A Host that follows fallback links bounds its own walk; the package does not apply or prescribe fallback resolution.

## Canonical Contract / Current Owner

This record keeps the rationale only. The current normative contract is owned by [`schema/schema.language_core.sql`](../../schema/schema.language_core.sql), [`DATABASE.md`](../../DATABASE.md), the guarded repository and service contracts (`LanguageRepositoryInterface`, `LanguageManagementService`) and the [Package Reference](../../LANGUAGE_CORE_PACKAGE_REFERENCE.md).
