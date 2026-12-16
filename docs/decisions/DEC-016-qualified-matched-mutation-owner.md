# DEC-016: One qualified bound matched-mutation owner; no matched updates inside an ordinary raw caller scope

- **Decision ID:** DEC-016
- **Status:** ACTIVE
- **Date:** 2026-12-16 (current Owner confirmation; this record does not claim an earlier formal adoption date)
- **Decision Authority:** Owner
- **Scope / Concern:** The five matched identity mutations (`setActive`, `updateName`, `updateCode`, `clearFallbackLanguage` and the fallback write of `linkFallbackUnlessCycle`) and their integration with the Host's shared PDO connection

## Context

A zero affected-row count alone can mean either a missing target or a matched no-op under changed-row semantics, and an earlier update-then-existence probe could observe a concurrent insert between its two statements and report a false success for a missing target ([#1](https://github.com/Maatify-ltd/php-language-core/issues/1)). Not every plain UPDATE or connection reports a no-op the same way as an absence. Deciding the target first and then updating needs a locking read, a bounded settlement and a clear owner of the transaction. In an arbitrary caller-owned raw transaction the ownership of settlement, cleanup and connection reuse after a failure is ambiguous. The earlier investigation is in [#3](https://github.com/Maatify-ltd/php-language-core/issues/3#issuecomment-7704414393).

## Decision

1. The five matched mutations run through one qualified, bound matched-mutation owner per connection (`LanguageCoreMatchedMutations`, over `maatify/php-persistence`). Basic use owns its own settled attempt; a Host that groups matched updates with other work within the supported root boundary retains the owner's root (Professional use).
2. The shared persistence authority, its receipts and its stop and disposal boundary decide settlement, retirement and reuse. The package neither duplicates a locking or transaction engine nor offers a raw caller-owned bypass.
3. A matched update refuses an ordinary raw caller transaction before any write.
4. This is not a ban on raw operations: raw `create`, settings `upsert` and the sort-order move may be grouped in an ordinary caller-owned scope under their own contracts.

## Rationale

- It removes the false-success hazard of a missing target under concurrency.
- A single qualified owner gives one answer to who settles, who cleans up and when a connection may be reused; a matched update inside an arbitrary raw transaction cannot give that answer.
- Reusing the shared persistence engine avoids a second locking and transaction implementation in this package.

## Consequences

- A Host must supply a qualified connection (an exact native non-persistent `PDO` or `Pdo\Mysql` with multi-statements disabled) and, to group matched updates, use the retained root and read its receipt.
- A Host that wants a raw transaction around matched updates cannot have it; it uses the retained root instead.
- The Host owns the connection, its serialized use and its disposal after an unconfirmed end.

## Canonical Contract / Current Owner

This record keeps the rationale only. The current normative contract is owned by the gate, repository and service contracts ([`LanguageCoreMatchedMutations`](../../src/Repository/Pdo/LanguageCoreMatchedMutations.php), [`LanguageRepositoryInterface`](../../src/Repository/LanguageRepositoryInterface.php), [`LanguageManagementService`](../../src/Management/Service/LanguageManagementService.php)) and the [Package Reference](../../LANGUAGE_CORE_PACKAGE_REFERENCE.md) (*Matched updates and connection qualification*); the [Usage Guide](../guides/USAGE_GUIDE.md) and the examples teach how to consume it.
