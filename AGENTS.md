# Repository Instructions

Before planning, execution, or review, read the [AI Collaboration Workflow](docs/php-engineering-standards/standards/ai/AI_COLLABORATION_WORKFLOW_AR.md) in full.

For the applicable standards and completed adoption state, use [STANDARDS_MANIFEST.md](docs/php-engineering-standards/STANDARDS_MANIFEST.md). Adoption, upgrade, or manifest validation must follow the locally pinned [Standards Adoption Standard](docs/php-engineering-standards/standards/STANDARDS_ADOPTION_STANDARD_AR.md).

Durable engineering decisions are discovered through the [Decision Index](docs/decisions/DECISIONS_INDEX.md); read the active decisions that apply before changing a concern they cover.

This repository develops an independent library. It must not depend on consumer application code, configuration or data. Consumer applications are external integration targets; their working copies must not be edited as part of package development. Where it does not yet conform to the standards, the [Standards Conformance Register](docs/conformance/STANDARDS_CONFORMANCE_REGISTER.md) lists the gap and the wave that closes it; do not use the current layout as a pattern for new code.

Project-specific rules or approved exceptions belong in this file.

**Consumer-neutrality rule (from DEC-012).** No consumer application name, path, link, SHA or identifier appears in this package's source, documentation, fixtures, issues or commits. Consumer applications are external integration targets; their internal identifiers do not belong in this package's record.
