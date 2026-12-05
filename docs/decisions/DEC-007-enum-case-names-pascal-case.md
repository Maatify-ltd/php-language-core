# DEC-007 — Enum Case Names Are PascalCase, With the Strict Acronym Reading, and the Public Names Are Renamed Now

- **Decision ID:** `DEC-007`
- **Title:** Enum Case Names Are PascalCase, With the Strict Acronym Reading, and the Public Names Are Renamed Now
- **Status:** `ACTIVE`
- **Date:** `2026-11-19`
- **Decision Authority / Deciders:** Owner
- **Scope / Concern:** Public enum case names of the package (`LanguageCoreErrorCodeEnum`, `TextDirectionEnum`)
- **Canonical Contract / Current Owner:** `src/Enum/`; [PHP_CODING_STYLE_STANDARD.md](../php-engineering-standards/standards/php/PHP_CODING_STYLE_STANDARD.md) (PHP-FIG PER Coding Style 3.1 §9)
- **Supersedes:** None
- **Superseded By:** None

---

## Context

PER Coding Style 3.1 §9 requires enum case declarations to use PascalCase. Two public enums of the package did not: `LanguageCoreErrorCodeEnum` (seven cases in UPPER_SNAKE, for example `LANGUAGE_NOT_FOUND`) and `TextDirectionEnum` (`LTR`, `RTL`). The text of PER gives no rule for acronyms, so a mechanical verifier could read PascalCase leniently (an all-capitals word such as `LTR` accepted) or strictly (every word has lower-case letters after its capital). Renaming a public case is a breaking change of the public API; the package is unpublished (no release candidate exists).

---

## Decision

1. **Rename now.** The cases become PascalCase. No allowlist and no deviation record: the package gate (`composer check:static`) must pass because the code conforms.

   | Enum | Old case | New case | String value (unchanged) |
   |---|---|---|---|
   | `LanguageCoreErrorCodeEnum` | `LANGUAGE_ALREADY_EXISTS` | `LanguageAlreadyExists` | `LANGUAGE_ALREADY_EXISTS` |
   | | `LANGUAGE_NOT_FOUND` | `LanguageNotFound` | `LANGUAGE_NOT_FOUND` |
   | | `INVALID_LANGUAGE_FALLBACK` | `InvalidLanguageFallback` | `INVALID_LANGUAGE_FALLBACK` |
   | | `LANGUAGE_REGISTRY_LIMIT_EXCEEDED` | `LanguageRegistryLimitExceeded` | `LANGUAGE_REGISTRY_LIMIT_EXCEEDED` |
   | | `LANGUAGE_CREATE_FAILED` | `LanguageCreateFailed` | `LANGUAGE_CREATE_FAILED` |
   | | `LANGUAGE_UPDATE_FAILED` | `LanguageUpdateFailed` | `LANGUAGE_UPDATE_FAILED` |
   | | `LANGUAGE_STORAGE_FAILED` | `LanguageStorageFailed` | `LANGUAGE_STORAGE_FAILED` |
   | `TextDirectionEnum` | `LTR` | `Ltr` | `ltr` |
   | | `RTL` | `Rtl` | `rtl` |

   *Historical note: the `LanguageRegistryLimitExceeded` case in this table was removed with the registry maximum by `DEC-009` (stage S2 of #1148); the rest of the decision stands.*

2. **Strict reading of PascalCase.** An acronym is not allowed as an all-capitals case name (`Ltr`, not `LTR`). The mechanical verifier rule that will enforce §9 is to be the strict one, with no exception list; that rule does not exist in the change that records this decision (see Consequences).
3. **The string values never change.** They are the column values and the error codes that `maatify/exceptions` and the Host API read; a package Unit test pins every case name to its string value.
4. **Host migration.** The Host files that used the old case names are updated in the same change (names only; no behavior difference).

The Owner decided this in the working session of 2026-11-19; the decision was relayed to the executing session by the lead session of the extraction umbrella (#971, #972). The relayed wording: "Option A: RENAME the 7 cases of LanguageCoreErrorCodeEnum to PascalCase now (breaking public-API change in an UNPUBLISHED package); no DEC deviation, no allowlist" and "STRICTER reading of PascalCase: acronyms are not allowed as all-caps case names: `TextDirectionEnum::LTR/RTL` must be renamed too (Ltr, Rtl), with the Host migration ... the verifier rule is the strict one and the package gate must end up green WITHOUT any exception list". The Owner's own wording was not relayed beyond this.

---

## Rationale

Evidence: `PHP_CODING_STYLE_STANDARD.md` §4 (every applicable file MUST conform to PER Coding Style 3.1) and PER 3.1 §9. Where the Owner stated no further reason, none is supplied.

---

## Consequences

- A breaking change of the public API of an unpublished package: consumers that used `LanguageCoreErrorCodeEnum::LANGUAGE_*` or `TextDirectionEnum::LTR` / `::RTL` must use the new names; there is no alias. Nothing outside the package used the error-code enum cases; the Host used `TextDirectionEnum::LTR` / `::RTL`.
- The wire and stored values are unchanged (`ltr`, `rtl`, and the seven error code strings), so no data migration and no change of any API response.
- This change (W6d-0) renames the cases and pins their string values with Unit tests; it adds **no** mechanical enforcement: the repository has no verifier of §9 at this point (the package's own PER Coding Style 3.1 verifier does not exist in it yet; register row 20 is still open). The mechanical rule (strict reading, no exception list) comes with the W6d coding-style change, after this one is merged.

---

## Boundaries & Non-Goals

This decision is confined to the concern named in its scope. It does not decide release publication or version numbers, and it does not change a runtime value.
