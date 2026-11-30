#!/usr/bin/env bash
# Checks a release before anything is built, and prints `version=` and
# `sha=` (the tagged commit) for $GITHUB_OUTPUT:
#
#   TAG_PREFIX=php-oracledb-ext-v PACKAGE=packages/php-oracledb-ext \
#     [INPUT_VERSION=0.1.0] .github/scripts/release-version.sh
#
# The version comes from the pushed tag (GITHUB_REF_NAME), or from
# INPUT_VERSION on a run by hand, whose tag must exist. It fails when the
# tagged commit is not on main, when the package is a crate of another
# version, or when its changelog has no dated section for the version.
set -euo pipefail

: "${TAG_PREFIX:?}" "${PACKAGE:?}"

if [[ -n ${INPUT_VERSION:-} ]]; then
  version=${INPUT_VERSION#v}
else
  version=${GITHUB_REF_NAME#"$TAG_PREFIX"}
fi
if [[ ! $version =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
  echo "::error::'$version' is not a release version (X.Y.Z)." >&2
  exit 1
fi
tag=$TAG_PREFIX$version

if ! sha=$(git rev-parse --verify --quiet "refs/tags/$tag^{commit}"); then
  echo "::error::There is no tag $tag." >&2
  exit 1
fi
if ! git merge-base --is-ancestor "$sha" origin/main; then
  echo "::error::$tag ($sha) is not on main. Tag a commit of main." >&2
  exit 1
fi

# A run by hand checks out main: read the files as tagged.
if cargo_toml=$(git show "$sha:$PACKAGE/Cargo.toml" 2> /dev/null); then
  crate_version=$(sed -n 's/^version = "\(.*\)"$/\1/p' <<< "$cargo_toml" | head -n 1)
  if [[ $version != "$crate_version" ]]; then
    echo "::error::$tag releases $version, but the crate's version is $crate_version." >&2
    exit 1
  fi
fi

changelog=$(mktemp)
git show "$sha:$PACKAGE/CHANGELOG.md" > "$changelog"
"$(dirname "$0")/changelog-section.sh" "$changelog" "$version" "$PACKAGE/CHANGELOG.md" > /dev/null

echo "$tag at $sha" >&2
echo "version=$version"
echo "sha=$sha"
