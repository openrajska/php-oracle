#!/usr/bin/env bash
# usage: release-check.sh <package> <version> [<notes>]
#
# Checks, before anything is built, that <package> can be released as
# <version> (`0.1.0`, `v0.1.0` or the tag `<package>-v0.1.0`): its monorepo
# tag `<package>-v<version>` exists and is on main (origin/main, or
# RELEASE_BRANCH), the crate at that tag has that version (the Extension; Core
# declares none), and the changelog at that tag has the version's section.
# Writes that section to <notes> when given. Prints `version=` and `commit=`
# (the tag's commit) for $GITHUB_OUTPUT.
set -euo pipefail

usage='usage: release-check.sh <package> <version> [<notes>]'
package=${1:?$usage}
version=${2:?$usage}
notes=${3:-}
branch=${RELEASE_BRANCH:-origin/main}
scripts=$(dirname "$0")

fail() {
  echo "::error::$*" >&2
  exit 1
}

version=${version#"$package-v"}
version=${version#v}
[[ $version =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$ ]] || fail "'$2' is not a version of $package, such as 0.1.0."
tag=$package-v$version

commit=$(git rev-parse -q --verify "refs/tags/$tag^{commit}") ||
  fail "There is no tag $tag. Push it first: a release is built from its tag."
git merge-base --is-ancestor "$commit" "$branch" ||
  fail "$tag is not on $branch: a split repository only has commits from main."

if git cat-file -e "$commit:packages/$package/Cargo.toml" 2>/dev/null; then
  crate_version=$(git show "$commit:packages/$package/Cargo.toml" | sed -n 's/^version = "\(.*\)"$/\1/p' | head -n 1)
  [[ $crate_version == "$version" ]] ||
    fail "$tag releases $version, but the crate's version at that tag is $crate_version. Set it in packages/$package/Cargo.toml, then tag again."
fi

changelog=$(mktemp)
git show "$commit:packages/$package/CHANGELOG.md" > "$changelog" ||
  fail "$tag has no packages/$package/CHANGELOG.md."
"$scripts/changelog-section.sh" "$changelog" "$version" > "${notes:-/dev/null}"
rm -f "$changelog"

echo "version=$version"
echo "commit=$commit"
