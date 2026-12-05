#!/usr/bin/env bash
# PHP syntax validation of every package-owned PHP file. Any failure fails the command.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

status=0
while IFS= read -r -d '' file; do
    php -l "$file" >/dev/null || status=1
done < <(find src scripts tests examples .php-cs-fixer.php -name '*.php' -print0)

exit "$status"
