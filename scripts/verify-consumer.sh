#!/usr/bin/env bash
# Consumer Verification Harness for maatify/php-language-core (Testing Standard section 3.4).
#
# Builds a clean consumer project OUTSIDE the repository, installs the package artifact root through Composer (path
# repository, copied, production dependencies only, authoritative classmap), and runs a realistic workflow through the
# public API against the real database. It never requires src/ directly and never uses the package's autoload-dev or
# test bootstrap. Each run has its own Composer home and cache, and a scrubbed environment: only the Integration
# variables, PATH and the temporary directory reach the consumer.
#
# Expects the LANGUAGE_CORE_INTEGRATION_DB_* variables from scripts/with-integration-db.sh.
#
# Environment (all optional; the negative controls of tests/Integration/ConsumerHarnessProtectionTest.php use them):
#   CONSUMER_VERIFY_PACKAGE_ROOT   the package root to turn into the artifact (default: this package)
#   CONSUMER_VERIFY_PLANT_REQUIRE  an extra package the consumer requires, to prove an undeclared dependency is caught
#   CONSUMER_VERIFY_DROP_SCHEMA    1 removes the schema from the artifact, to prove a missing schema is caught
#   CONSUMER_VERIFY_MUTATION       a named behaviour change of the ARTIFACT copy (never of the working tree), to prove the
#                                  workflow's data distinguishes the documented contract from a plausible wrong behaviour:
#                                  list-active-by-sort (listActive ordered by sort position instead of id),
#                                  default-without-fallback-filter (findDefaultActive without `fallback_language_id IS NULL`)
#   CONSUMER_VERIFY_DROP_CODE_UNIQUE 1 removes the unique key of the language code from the artifact schema, to prove
#                                  the same-code race scenario detects a registry that no longer rejects duplicates
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

# A caller may supply a lock resolved from this exact consumer manifest.
resolve_lock=""
if [ "${1:-}" = "--resolve-lock" ] && [ "$#" -eq 2 ] && [[ $2 == /* ]]; then
    resolve_lock="$2"
elif [ "$#" -ne 0 ]; then
    echo "Usage: $0 [--resolve-lock /absolute/output.lock]" >&2
    exit 64
fi
package_root="${CONSUMER_VERIFY_PACKAGE_ROOT:-$root}"
plant="${CONSUMER_VERIFY_PLANT_REQUIRE:-}"
drop_schema="${CONSUMER_VERIFY_DROP_SCHEMA:-0}"
drop_code_unique="${CONSUMER_VERIFY_DROP_CODE_UNIQUE:-0}"
mutation="${CONSUMER_VERIFY_MUTATION:-}"

for variable in LANGUAGE_CORE_INTEGRATION_DB_DSN LANGUAGE_CORE_INTEGRATION_DB_USER LANGUAGE_CORE_INTEGRATION_DB_PASSWORD LANGUAGE_CORE_INTEGRATION_RUN_TOKEN; do
    if [ -z "$resolve_lock" ] && [ -z "${!variable:-}" ]; then
        echo "Refusing to run the consumer harness: $variable is not set (run it through scripts/with-integration-db.sh)." >&2
        exit 64
    fi
done

composer_bin="$(command -v composer || true)"
php_bin="$(command -v php || true)"
if [ -z "$composer_bin" ] || [ -z "$php_bin" ]; then
    echo "Missing prerequisite: composer and php must be on PATH." >&2
    exit 69
fi

consumer_run() {
    local work="$1"

    # Artifact copy: package content only (no vendor, lock, caches), never a symlink to the working tree.
    mkdir "$work/artifact" "$work/consumer" "$work/composer-home" "$work/composer-cache"
    (cd "$package_root" && tar --exclude=./vendor --exclude=./composer.lock --exclude=./.phpunit.cache --exclude=./.php-cs-fixer.cache -cf - .) \
        | (cd "$work/artifact" && tar -xf -)
    if [ "$drop_schema" = "1" ]; then
        rm -f "$work/artifact/schema/schema.language_core.sql"
    fi

    if [ "$drop_code_unique" = "1" ]; then
        grep -v 'UNIQUE KEY uq_maa_language_core_languages_code' "$work/artifact/schema/schema.language_core.sql" > "$work/schema.mutated"
        mv "$work/schema.mutated" "$work/artifact/schema/schema.language_core.sql"
    fi

    if [ -n "$mutation" ]; then
        local reader="$work/artifact/src/Consumer/Repository/Pdo/PdoLanguageDirectoryReader.php"
        case "$mutation" in
            list-active-by-sort)
                sed -i.orig 's/WHERE l.is_active = 1 ORDER BY l.id ASC/WHERE l.is_active = 1 ORDER BY s.sort_order ASC/' "$reader" ;;
            default-without-fallback-filter)
                sed -i.orig 's/ AND l.fallback_language_id IS NULL ORDER BY/ ORDER BY/' "$reader" ;;
            throw-after-update)
                # An unexpected throw after a matched update (pending row locks): the harness must fail closed.
                reader="$work/artifact/src/Repository/Pdo/PdoLanguageRepository.php"
                sed -i.orig "s/return \$this->updateLanguage(\$id, \['is_active' => \$isActive ? 1 : 0\]);/\$done = \$this->updateLanguage(\$id, ['is_active' => \$isActive ? 1 : 0]); throw LanguageStorageException::statementFailed('injected after the update');/" "$reader" ;;
            throw-in-root)
                # An unexpected throw inside the retained Professional root, after its matched update (pending row locks).
                reader="$work/artifact/src/Management/Service/LanguageManagementService.php"
                sed -i.orig 's/if (!\$this->languageRepository->setActive(\$languageId, \$isActive)) {/$matched = $this->languageRepository->setActive($languageId, $isActive); if ($this->trustedWork !== null) { throw \\Maatify\\LanguageCore\\Exception\\LanguageStorageException::statementFailed("injected in the retained root"); } if (!$matched) {/' "$reader" ;;
            *)
                echo "Unknown CONSUMER_VERIFY_MUTATION: $mutation" >&2
                exit 64 ;;
        esac
        if cmp -s "$reader" "$reader.orig"; then
            echo "The mutation '$mutation' changed nothing: the artifact source no longer matches it." >&2
            exit 65
        fi
        rm -f "$reader.orig"
    fi

    local extra=""
    if [ -n "$plant" ]; then
        extra=", \"$plant\": \"*\""
    fi

    cat > "$work/consumer/composer.json" <<JSON
{
    "name": "example/language-core-consumer",
    "type": "project",
    "repositories": [
        { "type": "path", "url": "../artifact", "options": { "symlink": false } }
    ],
    "require": { "maatify/php-language-core": "*@dev"$extra },
    "minimum-stability": "dev",
    "prefer-stable": true,
    "config": { "classmap-authoritative": true, "allow-plugins": false }
}
JSON
    cp "$root/tests/Consumer/consumer.php" "$work/consumer/consumer.php"
    cp -R "$root/tests/Consumer/Lib" "$work/consumer/Lib"

    # Scrubbed environment: nothing of the Host or of the developer shell, its own Composer home and cache.
    local -a scrubbed=(
        env -i
        "PATH=$PATH"
        "HOME=$work/composer-home"
        "TMPDIR=$work"
        "COMPOSER_HOME=$work/composer-home"
        "COMPOSER_CACHE_DIR=$work/composer-cache"
        "COMPOSER_NO_INTERACTION=1"
        "LANGUAGE_CORE_INTEGRATION_DB_DSN=${LANGUAGE_CORE_INTEGRATION_DB_DSN:-}"
        "LANGUAGE_CORE_INTEGRATION_DB_USER=${LANGUAGE_CORE_INTEGRATION_DB_USER:-}"
        "LANGUAGE_CORE_INTEGRATION_DB_PASSWORD=${LANGUAGE_CORE_INTEGRATION_DB_PASSWORD:-}"
        "LANGUAGE_CORE_INTEGRATION_RUN_TOKEN=${LANGUAGE_CORE_INTEGRATION_RUN_TOKEN:-}"
    )

    cd "$work/consumer"
    if [ -n "$resolve_lock" ]; then
        "${scrubbed[@]}" "$composer_bin" update --no-dev --no-install --no-scripts --no-interaction --no-progress
        cp composer.lock "$resolve_lock"
        return
    fi
    if [ -n "${LANGUAGE_CORE_CONSUMER_LOCK_DIR:-}" ]; then
        local lock_name=consumer.lock
        if [ "$plant" = "psr/log" ]; then
            lock_name=consumer-psr-log.lock
        fi
        cp "$LANGUAGE_CORE_CONSUMER_LOCK_DIR/$lock_name" composer.lock
        "${scrubbed[@]}" "$composer_bin" validate --check-lock --no-check-publish
    fi
    "${scrubbed[@]}" "$composer_bin" install --no-dev --no-interaction --no-progress --prefer-dist
    "${scrubbed[@]}" "$composer_bin" check-platform-reqs --no-dev
    "${scrubbed[@]}" "$php_bin" consumer.php
}

run_once() {
    local work
    work="$(mktemp -d "${TMPDIR:-/tmp}/maatify-php-language-core-consumer.XXXXXX")"
    # Each run starts from its own clean, independent consumer project.
    (
        trap 'rm -rf "$work"' EXIT
        consumer_run "$work"
    )
}

# Repeatability (TESTING_STANDARD section 3.4): two runs, each from its own clean state.
run_once
if [ -n "$resolve_lock" ]; then
    exit 0
fi
run_once
echo "Consumer harness repeated from two independent clean states."
