#!/usr/bin/env bash
# usage: smoke-asset.sh <repository> <version> <asset>
#
# Prints `present=true` or `present=false` for $GITHUB_OUTPUT: whether the
# release v<version> of <repository> ships <asset>. A release may leave out
# the musl arm64 binaries (spec #81), and the smoke test skips them then,
# with a warning. Fails when the release cannot be read.
set -euo pipefail

usage='usage: smoke-asset.sh <repository> <version> <asset>'
repository=${1:?$usage}
version=${2:?$usage}
asset=${3:?$usage}

if ! assets=$(gh release view "v$version" -R "$repository" --json assets --jq '.assets[].name'); then
  echo "::error::Could not read the assets of the release v$version of $repository." >&2
  exit 1
fi

if grep -qxF -- "$asset" <<< "$assets"; then
  echo "present=true"
else
  echo "::warning::The release v$version of $repository has no $asset: skipping this target." >&2
  echo "present=false"
fi
