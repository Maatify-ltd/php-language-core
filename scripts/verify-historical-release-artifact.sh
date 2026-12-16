#!/usr/bin/env bash
# Historical Release Artifact Verification (CI Workflow Standard §2.5.4).
#
#   scripts/verify-historical-release-artifact.sh <checkout> <ref> <qualified-sha> <target> <evidence-dir>
#
# <checkout> is a separate checkout of the published tag (never live main). <ref>, <qualified-sha> and <target>
# are the independently recorded release reference, release-qualified commit and exact version. Every guard runs
# before the tagged verifier CLI of that checkout is invoked; any failure exits non-zero without invoking it.
set -euo pipefail

if [ "$#" -ne 5 ]; then
  echo "Usage: $0 <checkout> <ref> <qualified-sha> <target> <evidence-dir>" >&2
  exit 64
fi
checkout=$1
RAV_REF=$2
RAV_SHA=$3
target=$4
evidence=$5

unset GIT_DIR GIT_WORK_TREE GIT_COMMON_DIR GIT_INDEX_FILE
unset GIT_OBJECT_DIRECTORY GIT_ALTERNATE_OBJECT_DIRECTORIES GIT_NAMESPACE GIT_REPLACE_REF_BASE
export GIT_NO_REPLACE_OBJECTS=1

refuse() {
  echo "Refused: $1" >&2
  exit 1
}

cd "$checkout" || refuse "the historical checkout is missing"
test "$(git rev-parse --show-toplevel 2>/dev/null)" = "$(pwd -P)" || refuse "the path is not the root of its own Git checkout"
test "$RAV_REF" = "refs/tags/v${target}" || refuse "the reference is not the exact release tag of ${target}"
printf '%s' "$RAV_SHA" | grep -Eq '^[0-9a-f]{40}$' || refuse "the recorded SHA is not a full commit SHA"
test "$(git rev-parse --verify --quiet "${RAV_REF}^{commit}" || true)" = "$RAV_SHA" || refuse "the release tag is missing or does not resolve to the recorded SHA"
test "$(git rev-parse --verify --quiet 'HEAD^{commit}' || true)" = "$RAV_SHA" || refuse "the checked-out commit is not the recorded SHA"
checkout_changes="$(git status --porcelain --untracked-files=all --ignored=matching)"
test -z "$checkout_changes" || refuse "the checkout has changes or extra files"

# Compare the real bytes and modes with the qualified blobs, whatever the index flags or replacement refs say.
git ls-tree -r -z "$RAV_SHA" |
  while IFS= read -r -d '' entry; do
    metadata=${entry%%$'\t'*}
    mode=${metadata%% *}
    blob=${metadata##* }
    path=${entry#*$'\t'}
    test -f "$path" || refuse "a qualified file is missing: ${path}"
    test ! -L "$path" || refuse "a qualified file is a link: ${path}"
    test "$(git hash-object --no-filters -- "$path")" = "$blob" || refuse "a qualified file differs from its blob: ${path}"
    case "$mode" in
      100644) test ! -x "$path" || refuse "a qualified file gained the executable bit: ${path}" ;;
      100755) test -x "$path" || refuse "a qualified file lost the executable bit: ${path}" ;;
      *) refuse "an unsupported entry mode in the qualified tree: ${path}" ;;
    esac
  done

# Dispatch the tagged CLI directly from the guarded checkout: this is what the immutable Composer alias
# (verify:release-artifact => @php scripts/verify-release-artifact.php) runs, without trusting ambient Composer
# manifest selection (the COMPOSER environment variable) outside the guarded tree.
exec php scripts/verify-release-artifact.php --target="$target" --sha="$RAV_SHA" --evidence-dir="$evidence"
