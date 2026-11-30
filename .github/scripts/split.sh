#!/usr/bin/env bash
# usage: split.sh <package> [<ref>]
#
# Cuts packages/<package> at the tip of SPLIT_BRANCH (default main) with
# `git subtree split` and pushes it to the same branch of the split
# repository openrajska/<package>, with SPLIT_TOKEN. Prints `sha=<split
# commit>` for $GITHUB_OUTPUT: the split of <ref> when given (a release's
# tag, which must be on SPLIT_BRANCH), else the split just pushed.
#
# SPLIT_REMOTE overrides the split repository's URL, to try it against a
# local bare repository.
set -euo pipefail

package=${1:?usage: split.sh <package> [<ref>]}
ref=${2:-}
branch=${SPLIT_BRANCH:-main}
prefix=packages/$package
remote=${SPLIT_REMOTE:-https://github.com/openrajska/$package.git}

fail() {
  echo "::error::$*" >&2
  exit 1
}

split() {
  git subtree split -q --prefix="$prefix" "$1"
}

[[ -n ${SPLIT_TOKEN:-} ]] || fail "SPLIT_TOKEN is not set (CONTRIBUTING.md, Renewing SPLIT_TOKEN)."
export SPLIT_TOKEN

if [[ -n $ref ]]; then
  git merge-base --is-ancestor "$ref" "$branch" ||
    fail "$ref is not on $branch: only a commit on $branch has a split in $package's split repository."
fi

sha=$(split "$branch")

# Hands SPLIT_TOKEN to git through the environment, so it never lands in
# .git/config or in a process's arguments, and stops git from falling back
# to other credentials or a prompt.
# shellcheck disable=SC2016 # the helper's shell expands it, not this one
GIT_TERMINAL_PROMPT=0 git \
  -c credential.helper= \
  -c credential.helper='!f() { echo username=x-access-token; echo "password=$SPLIT_TOKEN"; }; f' \
  push -q "$remote" "$sha:refs/heads/$branch" ||
  fail "Could not push to $branch of $remote (git's message is above). Either SPLIT_TOKEN is missing, expired or has no write access to it (CONTRIBUTING.md, Renewing SPLIT_TOKEN), or its $branch was changed by hand: find out who wrote to the read-only split repository before forcing anything."

# Splits are deterministic, so the split of a commit on the branch is the
# pushed split or one of its ancestors: already in the split repository.
if [[ -n $ref ]]; then
  sha=$(split "$ref")
fi
echo "sha=$sha"
