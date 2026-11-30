#!/usr/bin/env bash
# Publishes the release v<VERSION> of a split repository, with its assets,
# so that its tag exists only once the release is complete (ADR 0003):
#
#   GH_TOKEN=… .github/scripts/publish-release.sh REPOSITORY VERSION TARGET NOTES_FILE [ASSET…]
#
# It creates a draft targeting the split commit TARGET, or reuses the draft
# a failed run left, sets its notes, makes its assets exactly ASSET… (adding,
# replacing and removing), and only then publishes it, which creates the tag.
# A release already published is left alone and fails the run: releases are
# immutable, and the fix is a new patch version.
set -euo pipefail

repository=$1
version=$2
target=$3
notes_file=$4
shift 4
tag=v$version

# Drafts have no tag yet, so the tags endpoint cannot find them.
release=$(gh api --paginate "repos/$repository/releases" \
  --jq ".[] | select(.tag_name == \"$tag\") | {id, draft}" | head -n 1)

if [[ -z $release ]]; then
  id=$(gh api "repos/$repository/releases" \
    -f tag_name="$tag" -f target_commitish="$target" -f name="$tag" \
    -F body=@"$notes_file" -F draft=true --jq .id)
  echo "Created the draft $tag ($id) on $repository, targeting $target" >&2
elif [[ $(jq -r .draft <<< "$release") == true ]]; then
  id=$(jq -r .id <<< "$release")
  gh api -X PATCH "repos/$repository/releases/$id" \
    -f target_commitish="$target" -F body=@"$notes_file" > /dev/null
  echo "Reusing the draft $tag ($id) on $repository, now targeting $target" >&2
else
  echo "::error::$repository already published $tag. Published releases are immutable: release a new patch version instead." >&2
  exit 1
fi

declare -A wanted=()
for asset in "$@"; do
  wanted[$(basename "$asset")]=1
done

while IFS=$'\t' read -r asset_id name; do
  [[ -n $asset_id ]] || continue
  if [[ -z ${wanted[$name]:-} ]]; then
    echo "Removing $name, which this build did not produce" >&2
  fi
  gh api -X DELETE "repos/$repository/releases/assets/$asset_id"
done < <(gh api --paginate "repos/$repository/releases/$id/assets" --jq '.[] | [.id, .name] | @tsv')

for asset in "$@"; do
  name=$(basename "$asset")
  gh api -X POST "https://uploads.github.com/repos/$repository/releases/$id/assets?name=$name" \
    -H 'Content-Type: application/zip' --input "$asset" --jq .name > /dev/null
  echo "Uploaded $name" >&2
done

uploaded=$(gh api --paginate "repos/$repository/releases/$id/assets" --jq '.[].name' | wc -l)
if ((uploaded != $#)); then
  echo "::error::The draft $tag holds $uploaded assets, expected $#. It stays a draft; run the release again." >&2
  exit 1
fi

gh api -X PATCH "repos/$repository/releases/$id" -F draft=false -f make_latest=legacy --jq .html_url
