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

# Hands SPLIT_TOKEN to git through the environment, so it never lands in
# .git/config or in a process's arguments, and stops git from falling back
# to other credentials or a prompt.
# usage: push <refspec> [<option>...]
push() {
  # shellcheck disable=SC2016 # the helper's shell expands it, not this one
  GIT_TERMINAL_PROMPT=0 git \
    -c credential.helper= \
    -c credential.helper='!f() { echo username=x-access-token; echo "password=$SPLIT_TOKEN"; }; f' \
    push "${@:2}" "$remote" "$1"
}

git cat-file -e "$branch:$prefix" 2>/dev/null || fail "$branch has no $prefix: unknown package '$package'."

if [[ -z ${SPLIT_TOKEN:-} ]]; then
  fail "SPLIT_TOKEN is not set. It must be a fine-grained token with Contents: Read and write on $package's split repository (CONTRIBUTING.md, Renewing SPLIT_TOKEN)."
fi
export SPLIT_TOKEN

# A dry run asks the server for push access without sending anything; a new
# ref name keeps it from being rejected as a non-fast-forward.
if ! output=$(push "$branch:refs/heads/split-token-check" --dry-run 2>&1); then
  echo "$output" >&2
  fail "SPLIT_TOKEN cannot push to $remote: it has expired, was revoked, or lacks Contents: Read and write on that repository. Renew it (CONTRIBUTING.md, Renewing SPLIT_TOKEN)."
fi

if [[ -n $ref ]]; then
  commit=$(git rev-parse -q --verify "$ref^{commit}") || fail "$ref is not a commit of this repository."
  git merge-base --is-ancestor "$commit" "$branch" || fail "$ref is not on $branch: only a commit on $branch has a split in $package's split repository."
  git cat-file -e "$commit:$prefix" 2>/dev/null || fail "$ref has no $prefix."
fi

sha=$(split "$branch")

# The token has no `workflows` permission, and the split repositories run
# nothing: a workflow file in a package is a mistake.
if git ls-tree -r --name-only "$sha" | grep -q '^\.github/'; then
  fail "$prefix/.github would reach $package's split repository; workflows belong in the monorepo's .github."
fi

push "$sha:refs/heads/$branch" -q ||
  fail "Could not push to $branch of $remote (git's message is above). If it was rejected, that branch has commits the monorepo does not: find out who wrote to the read-only split repository before forcing anything."

# Splits are deterministic, so the split of a commit on the branch is the
# pushed split or one of its ancestors: already in the split repository.
if [[ -n $ref ]]; then
  sha=$(split "$commit")
fi
echo "sha=$sha"
