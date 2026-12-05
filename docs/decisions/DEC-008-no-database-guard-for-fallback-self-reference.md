# DEC-008 — No Database-Level Guard for a Language That Is Its Own Fallback; the Guarantee Lives in the Library

- **Decision ID:** `DEC-008`
- **Title:** No Database-Level Guard for a Language That Is Its Own Fallback; the Guarantee Lives in the Library
- **Status:** `ACTIVE`
- **Date:** `2026-11-23`
- **Decision Authority / Deciders:** Owner (approved in the working session of 2026-11-23, after the study in `private integration record` and the engineering-lead assessment; the Owner's verbatim wording is not reproduced here)
- **Scope / Concern:** Fallback-link invariants (self-reference and cycles) and the canonical schema
- **Canonical Contract / Current Owner:** `LanguageRepositoryInterface::linkFallbackUnlessCycle` and `LanguageManagementService::setFallbackLanguage` (Package Reference, fallback links); `schema/schema.language_core.sql`
- **Supersedes:** None
- **Superseded By:** None

---

## Context

A language must not be its own fallback and the fallback links must not form a cycle. The library enforces both in `linkFallbackUnlessCycle` (a connection-scoped named lock plus locking reads), the only public way to change the link of an existing language. Whether the database should also refuse a self-referencing row was studied in `private integration record` (measured on MySQL 8.4.13 and MariaDB 11.8.9):

- A `CHECK (fallback_language_id <> id)` is not possible on either engine: the column has `ON DELETE SET NULL` (MySQL error 3823, MariaDB error 1901).
- A trigger can refuse a self-referencing insert or update on both engines, but a trigger on that row does not stop a cycle of two or more languages, and creating it fails on a default MySQL 8.4 server for an application user that has the `TRIGGER` privilege (error 1419: no `SUPER` while binary logging is enabled, which is the 8.4 default).

---

## Decision

The canonical schema gets **no trigger** for the fallback link. The guarantees about fallback links hold for writes that go through the library's guarded interfaces. A writer that issues SQL against the tables directly does not receive them automatically and owns the invariant. No optional trigger script is provided until a real use case asks for one.

---

## Rationale

- The library already covers the stronger case (cycles of any length, concurrent writers); a trigger would add only the length-1 case, for out-of-band writers only.
- A trigger makes installing the schema depend on a privilege the library does not otherwise need, and it would be duplicated in every Host DDL copy with its migration, rollback and drift test.
- In the the consumer application Host the permanent guard `HostLanguageCoreTableAccessGuardTest` already forbids SQL on the package tables, so every Host write goes through the library.

---

## Consequences

- `DATABASE.md` and the Package Reference state the precondition (the guarantee depends on the writes passing through the guarded interfaces).
- A consumer that follows stored fallback links bounds its walk (already documented); a stored cycle written outside the library is not repaired.

**Re-examine when:** a real out-of-band writer on the tables appears, a consumer asks for a database-level guard, or `ON DELETE SET NULL` is dropped from the foreign key (which would make a `CHECK` possible).

---

## Boundaries & Non-Goals

This decision does not change the foreign key, the delete behaviour or any runtime contract. It does not decide whether a link may point to an inactive language (the Package Reference records that separately).
