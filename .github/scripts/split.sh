#!/usr/bin/env bash
# Cuts each package folder out of the monorepo commit REF with
# `git subtree split` and brings its split repository's `main` up to it
# (ADR 0003). Prints `extension=<sha>` and `core=<sha>`, the split commits,
# for $GITHUB_OUTPUT:
#
#   SPLIT_TOKEN=… .github/scripts/split.sh [REF]
#
# REF defaults to HEAD and needs the full history (fetch-depth: 0).
#
# `main` only ever moves forward. A split that `main` already contains (a
# release of an older commit, or a push run overtaken by a newer one) pushes
# nothing; a split that is neither ahead of `main` nor contained in it fails,
# since that means someone rewrote one of the two histories.
#
# SPLIT_URL_BASE (default https://github.com/openrajska) is where the split
# repositories live; a local directory of bare repositories tries the script
# without the token.
set -euo pipefail

ref=${1:-HEAD}
url_base=${SPLIT_URL_BASE:-https://github.com/openrajska}

declare -A packages=(
  [extension]=php-oracledb-ext
  [core]=php-oracledb
)

remote_url() {
  if [[ $url_base == https://github.com/* ]]; then
    echo "https://x-access-token:${SPLIT_TOKEN}@${url_base#https://}/$1.git"
  else
    echo "$url_base/$1.git"
  fi
}

# A fine-grained token reports its expiry in a header on every API call.
check_token() {
  if [[ -z ${SPLIT_TOKEN:-} ]]; then
    echo "::error::The SPLIT_TOKEN secret is not set. It must be a fine-grained token with contents write access to the split repositories (CONTRIBUTING.md, Releasing)." >&2
    exit 1
  fi
  local headers code expiry repository
  headers=$(mktemp)
  for repository in "${packages[@]}"; do
    code=$(curl -sS -o /dev/null -D "$headers" -w '%{http_code}' \
      -H "Authorization: Bearer $SPLIT_TOKEN" \
      "https://api.github.com/repos/openrajska/$repository")
    case $code in
      200) ;;
      401)
        echo "::error::GitHub refused SPLIT_TOKEN (401): it has expired or was revoked. Create a new one and update the secret (CONTRIBUTING.md, Releasing)." >&2
        exit 1
        ;;
      *)
        echo "::error::SPLIT_TOKEN cannot read openrajska/$repository (HTTP $code). Check that it is granted both split repositories." >&2
        exit 1
        ;;
    esac
  done
  expiry=$(sed -n 's/^github-authentication-token-expiration: *//Ip' "$headers" | tr -d '\r')
  if [[ -n $expiry ]]; then
    local days=$((($(date -d "$expiry" +%s) - $(date +%s)) / 86400))
    if ((days < 14)); then
      echo "::warning::SPLIT_TOKEN expires in $days days ($expiry). Renew it before splits and releases stop." >&2
    fi
  fi
}

push_split() {
  local repository=$1 split=$2 url remote_main
  url=$(remote_url "$repository")
  for attempt in 1 2 3; do
    remote_main=$(git ls-remote "$url" refs/heads/main | cut -f 1)
    if [[ -n $remote_main ]]; then
      git fetch --quiet --no-tags "$url" "$remote_main"
      if git merge-base --is-ancestor "$split" "$remote_main"; then
        echo "$repository: main already contains $split" >&2
        return
      fi
      if ! git merge-base --is-ancestor "$remote_main" "$split"; then
        echo "::error::$repository's main ($remote_main) and the split ($split) have diverged. Nothing in a split repository is edited by hand; find out what rewrote it." >&2
        exit 1
      fi
    fi
    if git push --quiet "$url" "$split:refs/heads/main" >&2; then
      echo "$repository: main moved to $split" >&2
      return
    fi
    echo "$repository: push $attempt rejected, looking at main again" >&2
  done
  echo "::error::Could not push $split to $repository's main." >&2
  exit 1
}

if [[ $url_base == https://github.com/* ]]; then
  check_token
fi

commit=$(git rev-parse --verify "$ref^{commit}")
for key in "${!packages[@]}"; do
  repository=${packages[$key]}
  split=$(git subtree split --quiet --prefix="packages/$repository" "$commit")
  if git cat-file -e "$split:.github/workflows" 2> /dev/null; then
    echo "::error::packages/$repository contains workflow files; none may reach $repository." >&2
    exit 1
  fi
  push_split "$repository" "$split"
  echo "$key=$split"
done
