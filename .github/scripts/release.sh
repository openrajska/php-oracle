#!/usr/bin/env bash
# usage: release.sh <repository> <version> <target> <notes> [<asset>...]
#
# Publishes the release v<version> of a split repository with gh: a draft
# targeting <target> (the split commit) with the notes file as its body, the
# assets uploaded to it, then the publication, which creates the tag
# v<version>. A failure before that leaves a draft and no tag.
#
# A run after a failed one reuses its draft: it points it at <target>,
# replaces the assets and deletes those this run does not upload. A
# published release is never touched.
set -euo pipefail

usage='usage: release.sh <repository> <version> <target> <notes> [<asset>...]'
repository=${1:?$usage}
version=${2:?$usage}
target=${3:?$usage}
notes=${4:?$usage}
shift 4
tag=v$version

fail() {
  echo "::error::$*" >&2
  exit 1
}

[[ -s $notes ]] || fail "The release notes $notes are empty."
for asset in "$@"; do
  [[ -f $asset ]] || fail "The asset $asset does not exist."
done

lookup=$(mktemp)
if is_draft=$(gh release view "$tag" -R "$repository" --json isDraft --jq .isDraft 2> "$lookup"); then
  [[ $is_draft == true ]] ||
    fail "$repository already has a published release $tag. A published release is never changed: release a new patch version."
  echo "Reusing the draft $tag of $repository."
  gh release edit "$tag" -R "$repository" --target "$target" --title "$tag" --notes-file "$notes"

  if (($# > 0)); then
    uploading=$(for asset in "$@"; do basename "$asset"; done)
    gh release view "$tag" -R "$repository" --json assets --jq '.assets[].name' |
      while read -r name; do
        grep -qxF -- "$name" <<< "$uploading" ||
          gh release delete-asset "$tag" "$name" -R "$repository" --yes
      done
  fi
elif grep -q 'release not found' "$lookup"; then
  echo "Creating the draft $tag of $repository."
  gh release create "$tag" -R "$repository" --draft --target "$target" --title "$tag" --notes-file "$notes"
else
  cat "$lookup" >&2
  fail "Could not look up the release $tag of $repository."
fi

if (($# > 0)); then
  gh release upload "$tag" -R "$repository" --clobber "$@"
fi

gh release edit "$tag" -R "$repository" --draft=false
echo "Published $tag of $repository."
