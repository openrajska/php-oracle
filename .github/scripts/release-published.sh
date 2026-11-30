#!/usr/bin/env bash
# usage: release-published.sh <repository> <version>
#
# Prints `published=true` for $GITHUB_OUTPUT when <repository> already has a
# published release v<version>, else `published=false` (no release, or a
# draft a failed run left).
set -euo pipefail

usage='usage: release-published.sh <repository> <version>'
repository=${1:?$usage}
tag=v${2:?$usage}

lookup=$(mktemp)
if is_draft=$(gh release view "$tag" -R "$repository" --json isDraft --jq .isDraft 2> "$lookup"); then
  if [[ $is_draft == false ]]; then
    echo "::notice::$tag of $repository is already published: nothing to release." >&2
    echo published=true
    exit 0
  fi
elif ! grep -q 'release not found' "$lookup"; then
  cat "$lookup" >&2
  echo "::error::Could not look up the release $tag of $repository." >&2
  exit 1
fi
echo published=false
