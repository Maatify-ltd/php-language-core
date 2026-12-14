# Repository Instructions

## Standards context

This repository uses a completed Selective Adoption. Its Standards, Profile Activations and pinned Operational Assets are recorded in [STANDARDS_MANIFEST.md](docs/php-engineering-standards/STANDARDS_MANIFEST.md); the pinned files live under `docs/php-engineering-standards/` and `.agents/`. Normal tasks use this local snapshot (Adoption Standard §10.1: no re-resolution, no upstream fetch, no floating `main`). The governing contract for adoption is the pinned [Standards Adoption Standard](docs/php-engineering-standards/standards/STANDARDS_ADOPTION_STANDARD_AR.md).

Durable engineering decisions are discovered through the [Decision Index](docs/decisions/DECISIONS_INDEX.md); read the active decisions that apply before changing a concern they cover. Where the repository does not yet conform to the standards, the [Standards Conformance Register](docs/conformance/STANDARDS_CONFORMANCE_REGISTER.md) lists the gap and the issue that tracks it; do not use the current layout as a pattern for new code.

## How to start a task

1. **Every planning, execution, review, resumption or remediation task** starts with `maatify-standards-context-lifecycle` (`.agents/skills/maatify-standards-context-lifecycle/SKILL.md`). It reads this file and the Manifest, applies AI Collaboration §7.1 and reconciles the applicable Standards and Decisions. Open the applicable sections of the pinned Standards by their full meaning; do not load every Standard or Skill for every task.
2. **Then the role Skill:** the Lead plans and reviews with `maatify-lead-engineering-review`; the Executor implements with `maatify-engineering-execution`.
3. **Then the concern Skills the change needs:** `maatify-impact-analysis` (what a change reaches), `maatify-contract-verification` (public interfaces and guarantees), `maatify-testing-verification` (assertions, fixtures, negative controls), `maatify-documentation-verification` (documentation and examples). Library work also uses `maatify-package-development`.
4. **Conditional boundaries**, used only when the task actually reaches them: `maatify-standards-adoption-upgrade` for a real Standards Adoption, Upgrade or Manifest Validation (Adoption §10.2, §16.6; a normal task stays on §10.1); `maatify-strict-release-acceptance` is Lead-only, used at the actual RC or Stable acceptance boundary and never as Executor self-acceptance; `maatify-release-publication` applies to the actually authorized preparation, qualification, publication or post-publication verification stage, and does not repeat strict qualification for publication or verification of already-qualified content. Neither Skill is a release authorization; a release needs its own separate Owner authorization.

## Invoking the Skills

- Canonical Skills are `.agents/skills/<name>/SKILL.md`; matching link-only adapters are `.claude/skills/<name>/SKILL.md`. The exact set and SHA-256 identities are in the Manifest's `Pinned Operational Assets Set`.
- Claude Code discovers the adapters natively (`/maatify-standards-context-lifecycle`, then the other names). Codex discovers `.agents/skills`; this repository has not tested that discovery, so rely on manual invocation there unless it is tested.
- In any other tool, or where discovery fails, invoke manually: open `.agents/skills/<name>/SKILL.md` from the repository root and follow its steps, opening the references it names when they apply.
- The helper `.agents/helpers/maatify-governance-context.php` is a mechanical aid only: `php .agents/helpers/maatify-governance-context.php --root="$(git rev-parse --show-toplevel)"`. Its result never replaces the semantic review of Adoption §16.6.
- If a required Skill, reference or Standard section cannot be opened, stop the affected step and report the gap to the Lead.

## Repository rules

This repository develops an independent library. It must not depend on consumer application code, configuration or data. Consumer applications are external integration targets; their working copies must not be edited as part of package development.

Project-specific rules or approved exceptions belong in this file.

**Consumer-neutrality rule.** No consumer application name, path, link, SHA or identifier appears in this package's source, documentation, fixtures, issues or commits. Consumer applications are external integration targets; their internal identifiers do not belong in this package's record.
