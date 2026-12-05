# DEC-009 — The Registry Has No Declared Maximum; Every Read Is Complete or Paginated

- **Decision ID:** `DEC-009`
- **Title:** The Registry Has No Declared Maximum; Every Read Is Complete or Paginated
- **Status:** `ACTIVE`
- **Date:** `2026-11-23`
- **Decision Authority / Deciders:** Owner (decided in the working session of 2026-11-23; the Owner's verbatim wording is not reproduced here)
- **Scope / Concern:** Registry size contract, list and search reads, the Consumer and Management read APIs
- **Canonical Contract / Current Owner:** the list/search read contracts and the Package Reference "Registry size" paragraph (`LanguageRegistryLimits`, the former owner of the maximum, was removed in stage S2 of #1148); the implementation is tracked in `private integration record` (wave W8 of the Standards Conformance Register)
- **Supersedes:** The Owner decision of 2026-11-17 recorded in the Standards Conformance Register, row 27 (a declared registry maximum of 100 languages, no pagination, a result refused above the maximum)
- **Superseded By:** None

---

## Context

Row 27 declared the registry a small set with a stated maximum (`LanguageRegistryLimits::MAX_LANGUAGES` = 100): every whole-registry read selects at most one row more than the maximum and raises `LanguageRegistryLimitExceededException` when it gets it, `createLanguage` refuses a language into a full registry, and the reads have no pagination, on the reasoning that a bounded set needs none.

The package is a general, reusable library. A cap chosen to avoid pagination is a limit the package imposes on every consumer, and a consumer must be able to use the package with any number of languages.

---

## Decision

The registry has **no declared maximum**. The package does not refuse a language because the registry is "full", and no read refuses a result because it is "too large". The cap and its refusal are removed.

Reads that can return an unbounded set follow the Package Building Standard §11: a list or search collection that has no clearly bounded small maximum **provides pagination from the start**, through the shared `Maatify\PhpPersistence\Pagination` capability (no package-local paginator), and a consumer does not load an unbounded result and page it afterwards. `listActiveForSelect` (the language selector) is **not paginated**: the Owner decided on 2026-11-23 that it stays a whole-set read, without a cap and without a page. The same holds for any read whose purpose is a selector over the whole set; the contract says so explicitly.

The pagination mechanics come from `maatify/php-persistence` (`Maatify\PhpPersistence\Pagination`: `PdoPaginator`, `PageRequest`, `PageResultDTO`, `SortWhitelist`), as Package Building §11 requires; the package keeps only the domain-owned parts (filters, JOINs, count/data alignment, row mapping) and a thin adapter where an existing return shape must be kept. The release that provides it is the current `maatify/php-persistence` candidate: `1.0.0-rc.1` has the Pagination capability and `1.0.0-rc.2` (published 2026-11-18) is the newer candidate that fixes the Ordering defect behind `DEC-006`. Which pin W8 uses, and the verification that moving it needs (`DEC-006`, `private integration record`), was decided in the first stage (S1) of `private integration record`: the pin is exactly `1.0.0-rc.2`, recorded in [DEC-010](DEC-010-php-persistence-pinned-at-rc2.md) (which supersedes `DEC-006`); its source of truth is `require.maatify/php-persistence` in the package `composer.json` and in the root `composer.json`, which carry the same constraint.

---

## Rationale

- A general library must not impose a size ceiling that no consumer asked for.
- The standard already requires pagination for collections without a clearly bounded small maximum; the 2026-11-17 decision against pagination was possible only because of the cap, and falls with it.

---

## Consequences

- The conformance register row 27 and the documents that describe the maximum (`LanguageRegistryLimits`, `LanguageRegistryLimitExceededException` for a full registry or an oversize result, `createUnlessFull`'s maximum, the Package Reference "Registry size" paragraph, the Consumer Verification Harness checks) describe behaviour that this decision supersedes. They are changed by the implementation work, not by this record. Stage S2 of `private integration record` removed the cap, its exception and error code, `createUnlessFull` and the cap of 100 ids; stage S3 added the paginated search (`searchPage`, through `PdoPaginator`) and stage S4 moved the Host languages list onto it; stage S5 closed row 27.
- The change touches public contracts (list/search signatures and the removal of an exception's use) and the Host read call sites: it is designed and landed in the stages of the tracking issue, each with its own review, not in one change.
- `LanguageRepositoryInterface::create` keeps its documented meaning; `createUnlessFull` (the guarded variant) was removed in stage S2, so `create` is the only insert.

---

## Boundaries & Non-Goals

This decision does not choose the pagination API shape, the page-size defaults, the `maatify/php-persistence` pin or the order of the stages; the tracking issue and its reviews do.
