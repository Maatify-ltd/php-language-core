#!/usr/bin/env bash
# Installs the pinned Composer release with an integrity check (CI Workflow Standard §5.1, §12): the version and the
# sha256 of its phar are fixed here, so local runs and CI use the same Composer. The dependency-policy gate needs the
# policy model of Composer 2.10 or newer; this is the latest stable release at the time of writing.
#
#   scripts/install-composer.sh <directory>      installs <directory>/composer (executable)
#
# Re-resolve both values together when moving to a newer Composer: the checksum is published at
# https://getcomposer.org/download/<version>/composer.phar.sha256sum and must equal the one of the GitHub release asset.
set -euo pipefail

version="2.11.2"
sha256="dd158c0afd41d15fac89e1b4e47b5d42911fe316c3687cd5edac98319b25d028"

if [ "$#" -ne 1 ]; then
    echo "usage: $0 <directory>" >&2
    exit 64
fi

target="$1"
mkdir -p "$target"
phar="$target/composer.phar.download"
trap 'rm -f "$phar"' EXIT

curl -fsSL --connect-timeout 20 --max-time 300 --retry 3 --retry-delay 2 -o "$phar" "https://getcomposer.org/download/${version}/composer.phar"

if command -v sha256sum >/dev/null 2>&1; then
    actual="$(sha256sum "$phar" | cut -d' ' -f1)"
elif command -v shasum >/dev/null 2>&1; then
    actual="$(shasum -a 256 "$phar" | cut -d' ' -f1)"
else
    echo "Neither sha256sum nor shasum is available to verify the download" >&2
    exit 1
fi

if [ "$actual" != "$sha256" ]; then
    echo "Checksum mismatch for composer.phar ${version}: expected ${sha256}, got ${actual}" >&2
    exit 1
fi

install -m 0755 "$phar" "$target/composer"
"$target/composer" --version
