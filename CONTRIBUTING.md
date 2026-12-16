# Contributing to maatify/php-language-core

`maatify/php-language-core` owns the language registry: which languages exist, their presentation settings (direction, icon, sort position) and their fallback links, stored in MySQL/MariaDB through PDO. Translations, locale negotiation, authorization, request handling and the Host's own data belong elsewhere. See the [Package Reference](LANGUAGE_CORE_PACKAGE_REFERENCE.md) and the [Decision Index](docs/decisions/DECISIONS_INDEX.md).

Contribute reproducible bug reports, documentation corrections, test coverage, or changes within the package's approved scope. Discuss changes to architecture, public contracts, schema guarantees, or package boundaries before implementation and follow the decision process in [AGENTS.md](https://github.com/Maatify-ltd/php-language-core/blob/main/AGENTS.md) in the repository (a development file, not part of the distributed package). Where the package does not yet conform to the standards, the [Standards Conformance Register](docs/conformance/STANDARDS_CONFORMANCE_REGISTER.md) lists the gap; do not use the current layout as a pattern for new code.

## Local verification

The PHP security evidence is pinned in `docs/verification/php-8.6-security.json`; the CI workflow verifies it on every run. At release time, confirm that branch evidence is still current against the official PHP branch before tagging.

Run from the package root with an actual Stable interpreter that passes the pinned/official PHP security basis and development extensions (the standalone workflow uses `pdo`, `pdo_mysql`, `mbstring`, `xml`, `dom`, `xmlwriter`, `tokenizer`, `phar`, `openssl` and `curl`). Bash, curl, tar, OpenSSL, a SHA-256 utility (`sha256sum` or `shasum`), and Docker with the Compose plugin are needed for the relevant tooling and database gates. PHP runs on the selected local runtime; Compose provisions the disposable database. Unit and static checks need no database.

The source of the commands and supported combinations is [the standalone workflow](.github/workflows/ci.yml); the README [Development/CI section](README.md#ci) describes its matrix. Use a separate clean package checkout for each dependency strategy, without an existing generated `vendor/` or `composer.lock`. Do not commit `composer.lock`. Repeat with the PHP version and engine of the leg being verified: latest dependencies cover Stable PHP 8.4, 8.5 and 8.6 on both engines; the lowest leg is PHP 8.4 with MariaDB 11.8.

### Runtime and Composer prerequisites

Use the repository's pinned, checksum-verified Composer installer, as the workflow does. The capability check requires Composer 2.10 or newer for the dependency-policy gate; the PHP check records and enforces the canonical floor or reviewed absent-minor branch basis, independently of Composer eligibility.

```bash
composer_bin="$(mktemp -d)"
scripts/install-composer.sh "$composer_bin"
export PATH="$composer_bin:$PATH"
export COMPOSER_NO_INTERACTION=1
php scripts/verify-php-floor.php
scripts/verify-composer-capability.sh
```

### Latest compatible dependencies

In the disposable latest checkout, remove platform emulation so resolution uses the actual interpreter:

```bash
composer validate --strict
composer config --unset platform.php
composer update --prefer-dist --no-progress
composer check-platform-reqs
composer show maatify/php-persistence
```

### Lowest supported dependencies

In the separate disposable lowest checkout, retain `config.platform.php: 8.4.0`. The approved PHPUnit constraint `^12.5 || ^13.4` allows an eligible lowest graph while retaining PHPUnit 13 for latest resolution:

```bash
composer validate --strict
composer update --prefer-lowest --prefer-stable --prefer-dist --no-progress
composer check-platform-reqs
composer show maatify/php-persistence
```

### Quality gates after either resolution

```bash
composer audit --abandoned=fail
composer check:static
composer lint:workflows
```

`check:static` includes strict validation, the simulated PHP constraint boundary, syntax, whitespace, package boundary, PHPStan max and the php-cs-fixer formatting check. Workflow lint uses the repository's pinned, checksum-verified actionlint installer. These are the same verification contracts as Quality and Workflow lint in the standalone workflow.

### Complete suite (Tests legs)

For latest dependencies, run both engine commands on each supported PHP minor. The lowest Tests leg runs only the MariaDB command on PHP 8.4.

```bash
LANGUAGE_CORE_INTEGRATION_DB_IMAGE=mariadb:11.8 composer test
LANGUAGE_CORE_INTEGRATION_DB_IMAGE=mysql:8.4 composer test
```

### Consumer and example gates

The standalone workflow runs these gates with latest dependencies on two pairs: PHP 8.4 with MariaDB 11.8, and PHP 8.6 with MySQL 8.4. Use the corresponding runtime and latest setup above, then the matching block.

PHP 8.4:

```bash
LANGUAGE_CORE_INTEGRATION_DB_IMAGE=mariadb:11.8 composer verify:consumer
LANGUAGE_CORE_INTEGRATION_DB_IMAGE=mariadb:11.8 composer verify:examples
```

PHP 8.6:

```bash
LANGUAGE_CORE_INTEGRATION_DB_IMAGE=mysql:8.4 composer verify:consumer
LANGUAGE_CORE_INTEGRATION_DB_IMAGE=mysql:8.4 composer verify:examples
```

`composer test` runs Unit and Integration through their focused entry points. For focused development, `composer test:unit` and `composer test:integration` remain available; the aggregate uses the same `test:integration` orchestration, not another database lifecycle.

Integration runs twice and checks for residue. Each production consumer install is followed by `composer check-platform-reqs --no-dev` in that independent root before the workflow; a failed check stops execution. The Consumer Verification Harness runs twice from clean consumer states, and the examples run on a freshly installed schema. All database-dependent commands share `compose.integration.yaml` and `scripts/with-integration-db.sh`: temporary credentials and a guarded disposable database, service health checks, and teardown including volumes on success and failure. No manual database setup is needed.

These local sequences provide evidence for the state and combination actually run. Release qualification is subject to the [conformance register](docs/conformance/STANDARDS_CONFORMANCE_REGISTER.md).

Cover behavior changes through the relevant public entry point. Use the real database for changes to SQL, constraints, collation or transactions. Capture a failing test before correcting a reproducible defect and a passing result after it.

## Release verification

Release Artifact Verification checks the exact commit that is a release candidate, with the exact target, before qualification (a future target is verified on its own candidate `main` commit; the published `1.0.0-rc.1` has the separate historical check below). Run it from a clean checkout of that commit (no tracked change and no untracked file); it needs `git`, `composer` and `tar` and writes its evidence to a new, absolute directory outside the repository:

```bash
# Template: replace the quoted placeholder with the exact candidate SemVer.
target="<exact SemVer>"
composer verify:release-artifact -- --target="$target" --sha="$(git rev-parse HEAD)" --evidence-dir="$(mktemp -d)/evidence"
```

`.gitattributes` removes the repository-development files (`.agents/`, `.claude/`, `docs/php-engineering-standards/`, `AGENTS.md`) from both archives; the verification fails if any of them is distributed, if a required file is lost or if a distributed document links into an excluded path. It builds a `git archive` and a `composer archive` from a fresh clone pinned to that commit and reports, for every release presentation obligation, its mechanical result (component `A`) and leaves the semantic component (`B`) to the Lead. It checks, in each archive, the required files (the runtime source, the manifest, the release-facing documents, the examples, the schema and the files they link to), the prohibited paths (`vendor`, `composer.lock`, environment files, keys, IDE metadata, caches), byte correspondence to the commit tree and that the path of every relative link of every distributed document resolves (heading anchors are not validated inside the archives; the repository's documentation test validates them in the source tree). The retained evidence holds both archives and their listings, the hash of every file in each, the inventory of every file under a required tree that both archives carry, the release-facing file hashes and the commands that ran; it is read back after writing and must be exactly what was generated, with each listing the listing of its archive. The exact target is recognised as a whole version (`1.0.0-rc.1` is not named by `1.0.0-rc.10`). The evidence directory and the temporary root must be outside the repository. A mechanical pass is not a Release Artifact Verification pass: that also needs the Lead's review of the raw files and this evidence.

**Historical check of the published `1.0.0-rc.1`.** The archive check of the published version is retained as a historical check (CI Workflow Standard §2.5.4); it is not run on the live `main` tree, whose CHANGELOG is dated and which is not the qualified artifact. It uses a separate checkout of the existing tag, the independently recorded qualified commit and the tagged verifier CLI of that checkout, run directly (the equivalent of its Composer alias, independent of any ambient Composer manifest selection). `scripts/verify-historical-release-artifact.sh` fails before invoking the verifier when the tag is missing or spelled differently, the tag or the checked-out commit is not the recorded commit, or any tracked file differs from its qualified blob in bytes or executable mode (including a change hidden by index flags or replacement refs). It needs `git`, `composer`, `tar` and PHP; run it from the package root of any checkout with the script, in a new directory:

```bash
historical="$(mktemp -d)/historical-release"
git clone --no-checkout https://github.com/Maatify-ltd/php-language-core.git "$historical"
git -C "$historical" checkout --detach refs/tags/v1.0.0-rc.1
bash scripts/verify-historical-release-artifact.sh "$historical" refs/tags/v1.0.0-rc.1 6c1017db754591b8f5f7e274ceefcf08ed81e151 1.0.0-rc.1 "$(mktemp -d)/evidence"
```

The `historical-release-artifact` job runs the same script in CI and retains the evidence as a workflow artifact named by the qualified commit. This check is neither a new qualification nor a substitute for the current tree's integration checks, Published Artifact Verification or a candidate's own Release Artifact Verification; the integration jobs run on the actual tested commit.

After the exact version has been published, Published Artifact Verification installs it from Packagist into a fresh isolated Composer root and compares what was installed with the qualified archive. It is fixed to this package on public Packagist with the GitHub archive of its own repository: there is no option to choose another package or repository. Before the channel is asked it checks the retained bundle (the evidence record with both archives beside it): the exact package, target, commit and tree, the policy's required set (a record cannot shrink it) and the inventory of required-tree files (each present in both archives), each archive and every file hash recomputed from the retained bytes and each listing checked against its archive, the mechanical result of every component, and that the supplied digest is the digest of the retained evidence record. The acceptance URL and digest are taken from the Lead's own acceptance record, never generated from the candidate's own JSON; the command checks the digest against the retained bytes but does not fetch or authenticate the URL or establish that the record contains that digest, so that correspondence is read by the Lead. It needs the network, a development install (`composer install`, for the `composer/semver` parser, which is never a runtime dependency and never in an archive), `tar` and PHP's zip extension (the real GitHub dist is a ZIP), and is not run by CI here (it ran once for `1.0.0-rc.1`, with its accepted record in [issue #3](https://github.com/Maatify-ltd/php-language-core/issues/3)):

```bash
composer verify:published-artifact -- --target=<exact SemVer> --sha=<release-qualified commit> --tree=<its tree> --evidence=<path>/release-artifact-evidence.json --acceptance-reference=<https URL of the recorded Lead acceptance> --accepted-evidence-sha256=<digest of the evidence record that acceptance names> --evidence-dir="$(mktemp -d)/evidence"
```

It fails when the metadata exposes no `dist` or any `dist` or `source` that is not the approved channel's archive of the qualified commit, when the exact version (by Composer's version semantics, so `v1.0.0-rc.1` is `1.0.0-rc.1` and `1.0.0-rc.10` is not) is absent, duplicated or self-contradictory, when Composer fell back to `source` (proven from the installed metadata, not from a flag), when the installed package is another one or lies outside the fresh installation root, when a Composer command failed, or when any installed file differs from the qualified `git archive`. It retains the installed identity, path and every content hash. A content mismatch is classified only as far as it is proven: the published `dist` is also read directly, outside Composer and its cache, and only a positively established read counts (every redirect hop an approved GitHub origin for this repository and commit, a final HTTP 200, the archive and every file fingerprinted, and the response identity and hashes retained). Only if such a read differs too is it a content fault that needs a new exact release (never a retag); a matching read makes it a channel fault with the qualified content intact; a redirect to another endpoint, another status, an unreadable archive or a failed fingerprint leaves the cause undetermined and prescribes nothing. The verification also refuses a checkout whose tracked bytes or modes differ from the commit even when Git's index flags hide it, and every retained file is written and read back. The tests for both commands use test-owned fixtures and run without the network, live documents or a release tag.

## Pull requests

Explain the change, its scope, and the verification you ran. Include relevant tests and update any public contract, guide or example affected by the change. Follow the repository workflow and wait for applicable checks and review before requesting integration.

Send vulnerabilities through the private route in [SECURITY.md](SECURITY.md). Follow the [Code of Conduct](CODE_OF_CONDUCT.md) in project discussions.
