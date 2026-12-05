# Consumer API Structural Analysis (register row 9)

Analysis and plan only. No file is moved and no `src/` behaviour changes in the change that adds this document. It is the durable owner of the reasoning behind [register](STANDARDS_CONFORMANCE_REGISTER.md) row 9; the register keeps the status and the wave, this document keeps the evidence and the plan.

Evidence base: `main` at `44455c04`. Every statement about the standard cites the pinned text in [PACKAGE_BUILDING_STANDARD.md](../php-engineering-standards/standards/packages/PACKAGE_BUILDING_STANDARD.md); every statement about code names the file or a `git grep` that reproduces it.

## Outcome (the structural change)

The change that implements this analysis settled the four points of section 3 as follows. Sections 1 to 6 below stay as the record of the analysis (counts and file names are those of `main` at `44455c04`).

1. No `Consumer/Service`: the consumer reads (three in this analysis, four once `listActiveForSelect` joined them) are single statements without orchestration.
2. The Consumer contract sits in `src/Consumer/Repository/` and its PDO implementation in `src/Consumer/Repository/Pdo/` (the persistence boundary under its `Repository` responsibility and technology placement). `LanguageSearchCriteria` moved to `src/Management/Criteria/`.
3. `getById` moved to the Management side as a new single-id method, `LanguageSearchReaderInterface::getById`, with the exact semantics pinned here (the second alternative of point 3: an id below 1 is `null` without a query, an inactive language is returned, a language without settings has `hasSettings()` false). The criteria-based reuse was not chosen. The tests that pinned it moved with it and run unchanged against `PdoLanguageSearchReader::getById`.
4. The consumer contract keeps its name, `LanguageDirectoryReaderInterface`; only the namespace changed.

The three admin readers that called `getById` on the directory (`PdoLanguageLookup`, `PdoPlanTranslationQueryReader`, `PdoCurrencyQueryReader`) now call it on the search reader they already held or build; the directory is no longer injected into the two that received it. The two reads left out of scope in section 3 were then placed by the rule recorded there (active-only and consumer-shaped with a real caller): `listActiveForSelect`, called by the admin dropdown controller and by `ContainerFactory`, moved to the Consumer contract with its semantics unchanged (active languages that have a settings row, by `sort_order` then `id`; `LanguageRepositoryInterface` no longer has it); `listActiveWithContext` has no Host caller, so it stays in the `LanguageContextQueryInterface` read model (any-state context reads, `LEFT JOIN`) and does not join the Consumer contract.

## 1. What the standard decides (not an Owner decision)

| Source | Text that decides |
|---|---|
| §15, paragraph "When management and consumption are distinct" | When the two are distinct domain use cases the Package **MUST** expose a Management API and a Consumer API with separate contracts. Consumer APIs expose only records valid under the Package's domain visibility invariants; the Host **MUST NOT** be left to reproduce those invariants through generic filters. If the two uses are not meaningfully distinct, the Package **MUST NOT** create duplicate APIs to satisfy the pattern. |
| §5, "Management and Consumer Use Cases" | The split **MUST** remain inside the Capability: `Management/{Command,Criteria,DTO,Service}` and `Consumer/{Criteria,DTO,Service}`. No root `Admin/` or `Customer/`. |
| §5, "Compatibility and Legacy Placement", New or Pre-Stable Packages | A Package that has not reached its first Stable release **MUST** remediate a non-compliant `src/` topology before that release; no legacy compatibility exception may be created from a structure that was never published. |
| §5, Published Packages (both branches), Deferred Structural Obligation, Standards-Adopting Repository Exception | Not applicable: they need a published compatibility contract (or a post-trigger Owner exception). `maatify/php-language-core` is unpublished (`CHANGELOG.md` has `[Unreleased]` and the undated target `[1.0.0-rc.1]`; the repository does not exist, row 24). |
| §5, Source Topology, §15 "only when those responsibilities genuinely apply" | A Responsibility directory appears only when it owns a real responsibility; empty and ceremonial folders are forbidden. |

Consequence: the question the register called an "Owner decision" is settled by the standard. Row 9 is a **mandatory structural remediation before the first Stable release**, provided the two uses are distinct (section 2). Whether the Directory and Search readers "are" the Consumer API is not open: they are not, because only part of them is consumer-visible and the rest is management (section 2).

## 2. Are the two uses distinct? Yes, by the code

The visibility invariant of the domain is "a language is available to consumers when it is **active**; the default is the active language with no fallback" (`LanguageDirectoryReaderInterface` DocBlocks; `PdoLanguageDirectoryReader`).

| Contract | Method | Visibility | Use |
|---|---|---|---|
| `LanguageDirectoryReaderInterface` | `findActiveByCode`, `listActive` | Active languages (`l.is_active = 1`); an active language **with** a fallback is returned; `listActive` orders by id | Consumer |
| `LanguageDirectoryReaderInterface` | `findDefaultActive` | Active **and** `fallback_language_id IS NULL`, smallest id; an active language with a fallback is excluded from the default choice, not from reading | Consumer |
| `LanguageDirectoryReaderInterface` | `getById` | **Any** state (`WHERE l.id = :id`, no active condition) | Management |
| `LanguageSearchReaderInterface` | `search`, `count` | Any state; `isActive`, `direction`, `requireSettings`, `ids`, free text are caller filters | Management |
| `LanguageContextQueryInterface` | `getByIdWithContext`, `getByCodeWithContext`, `listAllWithContext` | Any state | Management |
| `LanguageContextQueryInterface` | `listActiveWithContext` | Active languages, with or without a settings row (languages without settings last) | Consumer-shaped, no Host caller |
| `LanguageRepositoryInterface` | `listActiveForSelect` | Active languages **that have a settings row**, by `sort_order` then id | Consumer-shaped (select list), see below |
| `LanguageRepositoryInterface`, `LanguageSettingsRepositoryInterface`, `LanguageManagementService` | writes, `getById*`, `listAll` | Any | Management (persistence and mutation) |

The Host confirms the split. Reproduce with the commands in section 6.

- Active-only calls come from storefront and runtime code: `app/Application/Cart/ReadModel/ProjectAwareCartDisplayReader.php` (`findActiveByCode`), `app/Application/ShippingChargeRules/Service/PdoShippingChargeRuleSnapshotTranslationEnricher.php` (`listActive`, `findDefaultActive`), `app/Infrastructure/Shipping/Repository/PdoShippingMethodNameSnapshotReader.php` (`listActive`), `Modules/ExamplePlatform/Website/Plan/Infrastructure/Service/PdoPlanSnapshotTranslationEnricher.php` (`findDefaultActive`, `listActive`). `app/Application/Bootstrap/ContainerFactory.php` builds the runtime language configuration from `LanguageRepositoryInterface::getById` and `listActiveForSelect`, so a consumer-facing path currently depends on the management persistence contract.
- `getById` calls come from admin code only: `Modules/ExampleKernel/Infrastructure/Repository/I18n/Languages/PdoLanguageLookup.php`, `Modules/ExamplePlatform/Admin/Plan/Infrastructure/Repository/PdoPlanTranslationQueryReader.php`, `Modules/currency/src/Infrastructure/Repository/PdoCurrencyQueryReader.php` (the lookup has no active condition, and these callers resolve a language by a stored id, so they rely on the any-state semantics).
- Search and Context are used, in the files that `git grep` finds, by admin controllers, admin infrastructure and translation-matrix readers; the currency query reader is a module reader outside an `Admin` path that calls the search reader for the same kind of list. Nine Host files reproduce the visibility invariant through the generic filter `new LanguageSearchCriteria(isActive: true)` (the four `Modules/ExamplePlatform/Admin/*/PdoXTranslationQueryReader.php`, `PdoCurrencyQueryReader`, `PaymentMethodTranslationMatrixQueryService`, the two Shipping matrix readers and the ShippingChargeRules matrix reader; `git grep -l`). That is the very pattern §15 forbids for a Consumer API; it is acceptable only because those are Management reads.

Conclusion: management (any state, caller filters, inactive languages visible) and consumption (active languages, and the default language chosen among them) are meaningfully distinct, so §15 applies and the duplicate-API exception does not. The current `LanguageDirectoryReaderInterface` **mixes** one management method with three consumer methods in one contract; that mixing is the actual non-conformance.

## 3. Target shape

Inside the single capability (`Source Topology: Single Capability`, so `Management/` and `Consumer/` sit directly under `src/`, as `Management/` already does, row 6):

| Artifact | Today | Target | Why |
|---|---|---|---|
| Active-only reader contract (`findActiveByCode`, `listActive`, `findDefaultActive`) | `Repository/LanguageDirectoryReaderInterface` | `Consumer/` placement | The Consumer API. |
| Its PDO implementation | `Repository/Pdo/PdoLanguageDirectoryReader` | Technology placement under the same responsibility (`Capability → Responsibility → Technology`) | §5 Technology Placement. |
| `getById` (any state) | on the directory reader | Management side | Not visibility-constrained. |
| `LanguageSearchCriteria` | `Criteria/` | `Management/Criteria/` | Admin filters; no consumer criteria exists. |
| `LanguageSearchReaderInterface`, `LanguageContextQueryInterface` and their PDO classes | `Repository/` | stay | Persistence and query boundaries owned by `Repository/` (§5 Interface Placement); they are the Management read side and are reused, not duplicated (§15, "reused when they can clearly carry the capability"). |
| `LanguageDirectoryEntryDTO`, `LanguageDTO`, `LanguageCollectionDTO` | `DTO/` | stay | Shared by both uses; moving a shared type under one side would create a cross dependency. |
| `LanguageDirectorySql`, `LanguageRowMapper`, `PdoStatements` | `Repository/`, `Repository/Pdo/` | stay | Shared persistence internals. |

Points the standard decides, and points it leaves to the implementing change (to be settled by evidence in that change's plan and confirmed by the reviewer, not by an Owner decision):

1. **Is a `Consumer/Service` required?** No. `Service/` is "business or application orchestration" and appears only when it genuinely applies (§5, §15). The three consumer methods are single-statement reads with no orchestration, so a Service would be a pass-through folder of the kind §5 forbids. If the implementing change finds real orchestration (for example default resolution with a fallback chain that the Hosts all repeat), a Service is then justified; the Host call sites reviewed in section 2 do not show one.
2. **Where the Consumer contract sits.** §5 shows `Consumer/{Criteria,DTO,Service}` and does not list a query-boundary responsibility there, while Interface Placement says an interface lives with the responsibility it describes. The target is a `Consumer/` placement that keeps the persistence boundary under its `Repository` responsibility and technology placement; the implementing change states the exact path and the reviewer confirms it against §5. This is a reading of the pinned text, recorded here so it is not rediscovered.
3. **Where `getById` goes.** The contract to preserve is the current one (`PdoLanguageDirectoryReader::getById`): an `id` below 1 returns `null` without a query and without an exception; a positive id that does not exist returns `null`; an inactive language is returned (no active condition); an active language without a settings row is returned with `hasSettings()` false. Reuse of `LanguageSearchReaderInterface::search(new LanguageSearchCriteria(ids: [$id]))` (§15: reuse an existing contract that can clearly carry the capability) is acceptable only if it keeps that contract, and it does not do so by itself: `LanguageSearchCriteria` throws `LanguageCoreInvalidArgumentException` for any id below 1 (its constructor, `ids` must be positive integers), so a literal replacement would turn `getById(0)` from `null` into an exception. The reuse path therefore needs a guard that returns `null` for `$id < 1` before the criteria is built, and the first element (or `null`) of the result for a positive id. If that guard makes the reuse unclear as a contract, the alternative is a new single-id method on the Management side that keeps the exact semantics above. The implementing change decides between the two with the evidence of the tests in section 5, and the reviewer confirms.
4. **Names.** The consumer contract may keep the name `LanguageDirectoryReaderInterface` (its DocBlock already describes active languages and the default); the namespace changes, the type does not need renaming. Renaming adds Host churn without a standard reason.

Out of scope here: any behavioural change, new methods on the Consumer side (`listActiveWithContext` has no Host caller; `listActiveForSelect` is called by the admin dropdown controller and by `ContainerFactory` through `LanguageRepositoryInterface`. Neither is a duplicate of `listActive`, so neither may be replaced by it: `listActiveForSelect` returns only active languages that **have a settings row** (`INNER JOIN`), ordered by `sort_order` then id, as `LanguageDTO`; `listActiveWithContext` keeps languages without settings (`LEFT JOIN`) and orders those last; `listActive` ignores settings and orders by id, as `LanguageDirectoryEntryDTO`. Whether they join the Consumer contract is decided in the implementing change by the same rule, active-only and consumer-shaped with a real caller, and if they do, they move with their own semantics unchanged. The registry has no declared maximum since DEC-009, which is not a reason to merge them), and pagination (decided by DEC-009 and tracked in #1148).

## 4. Impact on the Host (`git grep`, `main` `44455c04`)

Counted for the types whose FQCN changes under the target above.

| Set | Package files (non-standards) | Host code | Host tests | Host docs |
|---|---|---|---|---|
| `LanguageDirectoryReaderInterface` + `PdoLanguageDirectoryReader` (namespace change) | `src` 2 (+3 referencing), tests 3, examples 3, `scripts/verify-consumer.sh`, `tests/Consumer`, docs 6 | 13 | 11 | 4 (three module docs and `docs/user/flow/cart-preview-flow.md`) |
| `LanguageSearchCriteria` (if it moves to `Management/Criteria`) | `src` 4, tests 3, examples 1, docs 6 | 15 code files (ExampleKernel 3, ExamplePlatform 4, ContentDocumentsSlim 1, GeoSlim 2, PaymentMethodSlim 1, ShippingChargeRulesSlim 1, ShippingSlim 2, currency 1; the count also includes `LanguageSearchOrderEnum`, which would stay) | 6 | 0 |

Host code touched by the Directory move (13): `Modules/ExampleKernel/Infrastructure/Repository/I18n/Languages/PdoLanguageLookup.php`, `Modules/ExamplePlatform/Admin/Bootstrap/ExamplePlatformAdminBindings.php`, `.../Admin/Plan/Infrastructure/Repository/PdoPlanTranslationQueryReader.php`, `Modules/ExamplePlatform/Website/Bootstrap/ExamplePlatformWebsiteBindings.php`, `.../Website/Plan/Infrastructure/Service/PdoPlanSnapshotTranslationEnricher.php`, `Modules/ExampleAdapter/src/Bootstrap/ExampleAdapterBindings.php`, `Modules/currency/src/Bootstrap/CurrenciesBindings.php`, `Modules/currency/src/DTO/CurrencyTranslationDTO.php`, `Modules/currency/src/Infrastructure/Repository/PdoCurrencyQueryReader.php`, `app/Application/Bootstrap/ContainerFactory.php`, `app/Application/Cart/ReadModel/ProjectAwareCartDisplayReader.php`, `app/Application/ShippingChargeRules/Service/PdoShippingChargeRuleSnapshotTranslationEnricher.php`, `app/Infrastructure/Shipping/Repository/PdoShippingMethodNameSnapshotReader.php`. Host tests (11): the two `tests/admin/Unit/LanguageCore` guards, four `tests/admin/Integration` files, and five `tests/user/Integration` files (the list is the output of the command in section 6).

- **Protected files.** `PdoLanguageLookup.php` is under `Modules/ExampleKernel/`, protected by the umbrella rule (register preamble): the implementing change needs the Owner's per-file authorization for it, and for `PdoLanguageQueryReader.php` and `PdoLanguageWithSettingsListReader.php` if the criteria move.
- **Published contracts.** No published contract is broken: the package is unpublished and has no tag. The Host's dependence on the current FQCNs is the Host's own coupling, updated in the same change; there is no deprecation alias to keep and none may be created (§5: no compatibility exception from an unpublished structure).
- **Composer, autoload, DI.** `composer.json` maps the prefix `Maatify\LanguageCore\` to `Modules/LanguageCore/src` (PSR-4), and the package's own `composer.json` does the same, so a new subdirectory needs no autoload change. `scripts/verify-package-boundary.php` already allows a top-level `Consumer` directory. `Modules/ExampleAdapter/src/Bootstrap/ExampleAdapterBindings.php` changes the key and the `new` of the directory reader (two FQCNs), and the container keys in the five Host binding files above change with it; `ExampleAdapterBindingsTest` pins them.
- **Package inventories that a move must update in the same change.** `DocumentationConsistencyTest` inventories `src/Repository` and `Repository/Pdo` (lines around 237 to 290); `LANGUAGE_CORE_PACKAGE_REFERENCE.md` (the `src/` description and the Operational Read section), `ARCHITECTURE.md`, `README.md`, `CHANGELOG.md` (`[Unreleased]`), `USAGE_GUIDE.md`, three examples, `verify-consumer.sh` and `tests/Consumer/consumer.php` name the FQCN. The Consumer Verification Harness (row 17) builds from the installed package, so it proves the move through the public API, but its recorded rehearsal runs (rows 17, 18, 20) describe the old tree and must be re-run on the real extracted repository anyway (W7).

## 5. Timing recommendation

**Do it now, in its own pull request, before the separation: not in W7.**

Reasons from the text, then from the state of the work:

1. §5 Pre-Stable: the topology **MUST** be remediated before the first Stable release and no exception can be built from an unpublished structure. Nothing in the standard allows carrying it to a published line; the only later route is the Deferred Structural Obligation, which requires a published compatibility boundary that does not exist.
2. Cost only grows. Every new Host reader added on the current FQCN increases the move, and after the extraction the same change becomes a two-repository change (package release candidate plus a Host constraint bump) instead of one atomic change in this repository.
3. W7 is the extraction proof: its rehearsal and real-repository runs (rows 17, 18, 20) must describe the final tree. A structural move after them invalidates that evidence, so it belongs before W7, not inside it.

Size and risk (an estimate from the counts above, not a measurement): Directory move only, about 8 package source and test files, 6 package docs and examples, 13 Host code files, 11 Host tests and 4 Host docs; with `Management/Criteria` about 15 more Host code files and 6 tests. Mostly mechanical `use` and binding changes. The risk is not logic (no behaviour change is intended) but a missed call site, a container key that no longer resolves at runtime, and the `getById` relocation (three admin callers whose "inactive language still resolves" semantics must be kept). Recommended split: one pull request for the Consumer contract extraction and `getById`; the Criteria move can ride in it or follow as a second, purely mechanical one if the Owner prefers a smaller first change (Host protected-file authorizations are needed in either).

Verification the implementing change must show (RED then GREEN where a behaviour is pinned):

- Regression tests that pin `getById` before any replacement and must pass unchanged after it (against whichever contract carries it): `id = 0` and `id = -1` return `null` with no exception; a positive id that does not exist returns `null`; an inactive language is returned by id; an active language without a settings row is returned with `hasSettings()` false. What already exists: `LanguageDirectoryReaderIntegrationTest::test_an_inactive_language_is_still_found_by_id_and_an_unknown_or_impossible_id_is_null` covers the inactive language, the unknown id (`BASE + 999`), `0` and `-1`; `test_get_by_id_of_a_language_without_settings_has_no_settings_fields` covers an active language without settings and `hasSettings()` false. Those two tests exercise `PdoLanguageDirectoryReader::getById` only (`PdoLanguageRepositoryIntegrationTest` also asserts `null` for `0` and `-1`, but on `LanguageRepositoryInterface::getById`, a different contract). A `grep` of `tests/` (Unit, Integration, Consumer) finds no test of a search-based replacement of `getById`, so if the reuse path is chosen the same four cases must be re-asserted against it (the Unit test `LanguageSearchCriteriaTest` already pins that the criteria itself refuses `0` and negative ids, which is exactly why the guard is needed).
- Package: `composer check:static`, `composer test:unit`, the Integration suite on MariaDB and MySQL, `composer verify:consumer` and `composer verify:examples`, plus the updated inventory tests. Integration tests that pin the visibility and default rules of the Consumer contract, per language state:
  - an inactive language is excluded from `listActive`, `findActiveByCode` and `findDefaultActive`;
  - an active language **with** a fallback is returned by `listActive` and `findActiveByCode` and excluded from `findDefaultActive`, and its presence does not change which language is the default;
  - an active language **without** a fallback appears in all three and is the one eligible as default (the smallest id).
  Existing coverage, read from `LanguageDirectoryReaderIntegrationTest`: `test_find_active_by_code_returns_only_an_active_language` and `test_list_active_returns_the_active_languages_ordered_by_id` cover inactive exclusion with languages that have no fallback; `test_the_default_language_is_the_smallest_active_one_without_a_fallback` and `test_there_is_no_default_language_when_no_active_language_is_a_root` cover the default choice with an active child present. `LanguageDirectoryReaderIntegrationTest` (the package file, and the Host copy `tests/admin/Integration/I18n/LanguageDirectoryReaderIntegrationTest.php`) has no assertion that an active language with a fallback is **returned** by `listActive` or `findActiveByCode`. The Consumer Verification Harness does assert it through the public API: `tests/Consumer/consumer.php` creates `fr` with `fallbackLanguageId: $en` (line 194), activates it and finds it by code (lines 219 to 220); and after `setFallbackLanguage($en, $ar)` it asserts that `listActive()` still lists `en`, that `findDefaultActive()` is `ar`, and that after `clearFallbackLanguage($en)` the default is `en` again (lines 246 to 252). The implementing change keeps the harness coverage and adds the named cases to `LanguageDirectoryReaderIntegrationTest` at package level, the layer closest to the contract and repeatable without the harness.
- Host: `HostLanguageCoreTableAccessGuardTest`, `ExampleAdapterBindingsTest`, the eleven Host tests above, a `git grep` that no old FQCN remains outside `CHANGELOG.md`, and `composer check:all` at the published head with Host CI result reported as observed.

## 6. How to reproduce the evidence

```bash
# Who calls which directory method outside the package
git grep -nE "(getById|findActiveByCode|listActive|findDefaultActive)\(" -- app Modules ':!Modules/LanguageCore' ':!*.md' | grep -i "language"
# Files naming the directory contract or implementation
git grep -lE 'LanguageDirectoryReaderInterface|PdoLanguageDirectoryReader' -- app Modules public scripts tests config bin ':!Modules/LanguageCore'
# The generic active filter reproduced in admin readers
git grep -n "LanguageSearchCriteria(isActive: true)" -- app Modules ':!Modules/LanguageCore'
# Criteria users
git grep -lE 'LanguageSearchCriteria|LanguageSearchOrderEnum' -- app Modules public scripts tests ':!Modules/LanguageCore' ':!*.md'
```

Limits of this evidence: counts are of files naming a type, not of call sites, and were taken at `44455c04`; the implementing change recounts at its own base. The target path in section 3, point 2, and the `getById` choice are the two readings the implementing change must settle against the pinned text.
