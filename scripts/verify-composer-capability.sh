#!/usr/bin/env bash
# The dependency-policy gate (config.policy: advisories, malware, abandoned)
# needs a Composer release with the 2.10 policy model; an older Composer would
# ignore the policy silently. Fail closed instead (CI_WORKFLOW_STANDARD 5.1).
set -euo pipefail

composer_version="$(composer --version | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -1)"
echo "Composer ${composer_version}"

if [ "$(printf '%s\n' 2.10.0 "$composer_version" | sort -V | head -1)" != "2.10.0" ]; then
    echo "Composer 2.10 or newer is required for the dependency-policy gate" >&2
    exit 1
fi
