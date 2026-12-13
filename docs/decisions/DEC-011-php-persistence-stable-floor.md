# DEC-011 — Adopt the Stable php-persistence 1.1 Floor

- **Decision ID:** `DEC-011`
- **Status:** `SUPERSEDED`
- **Date:** `2026-12-05`
- **Decision Authority:** Owner authorized the Stable upgrade in a privately retained consumer qualification record and the execution session on 2026-12-05. The caret form follows Composer Package Standard §15.3.
- **Scope / Concern:** `maatify/php-persistence` dependency in LanguageCore and the consumer application root.
- **Canonical Contract / Current Owner:** `composer.json` `require.maatify/php-persistence` in both roots.
- **Supersedes:** DEC-010
- **Superseded By:** DEC-014

## Context

The RC.2 trial pin is no longer the appropriate floor. Stable 1.0.0 left package-owned raw Ordering transactions subject to session `completion_type`; consumer qualification suspended adoption pending upstream #118. The fix is published in Stable 1.1.0 (DEC-039 upstream). GitHub tag and Composer source/dist identify `41bf988a10af522168de18a835947309b03b8376`.

## Decision

Both manifests require `^1.1`: Stable 1.1.0 is the minimum, with compatible Stable releases below 2.0.0. No RC or development version is used for acceptance. The consumer harness checks that Stable range rather than an exact trial pin. The PHP constraints of the consumer application and LanguageCore stay unchanged.

## Consequences

- Qualify the actual published distribution in a clean consumer environment; upstream release acceptance alone is insufficient.
- Preserve Ordering/Pagination contracts, original failures, Host transaction ownership and connection settings. Use canonical `SortDirectionEnum::Asc` and `Desc`; public backing strings remain unchanged.
- `maatify/persistence` and `maatify/php-i18n` remain unchanged. Their migrations are outside #1244.
- F07 and #1/#1223 remain separate work. Availability of Safe Matched Mutation does not authorize its adoption or prove that F07 is fixed.
- This decision does not authorize merge, extraction, tag, release or publication of LanguageCore.
