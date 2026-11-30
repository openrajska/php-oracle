#!/usr/bin/env bash
# Prints the PIE assets in DIR that the release of VERSION publishes, one
# path per line:
#
#   .github/scripts/release-assets.sh VERSION DIR NOTES_FILE
#
# Every target of build-extension.yml must be there, in NTS and ZTS, except
# musl arm64, which spec #81 lets a release go without. Its two assets ship
# together or not at all, since a published release can never gain the
# missing one; without them, a line saying so is added to NOTES_FILE.
set -euo pipefail

version=$1
dir=$2
notes_file=$3

asset() {
  echo "$dir/php_oracledb-v${version}_php8.4-$1.zip"
}

required=()
for target in x86_64-linux-glibc arm64-linux-glibc x86_64-linux-musl arm64-darwin-bsdlibc; do
  required+=("$(asset "$target")" "$(asset "$target-zts")")
done
optional=("$(asset arm64-linux-musl)" "$(asset arm64-linux-musl-zts)")

for path in "${required[@]}"; do
  if [[ ! -f $path ]]; then
    echo "::error::The build produced no $(basename "$path")." >&2
    exit 1
  fi
done

present=0
for path in "${optional[@]}"; do
  [[ -f $path ]] && present=$((present + 1))
done

expected=("${required[@]}")
if ((present == ${#optional[@]})); then
  expected+=("${optional[@]}")
else
  echo "::warning::This release has no musl arm64 binaries: $present of their ${#optional[@]} builds succeeded." >&2
  printf '\n### Not in this release\n\n- No musl arm64 binaries: their build failed. Use an earlier or later release on that platform.\n' >> "$notes_file"
fi

for path in "$dir"/*.zip; do
  if [[ ! " ${expected[*]} " == *" $path "* && ! " ${optional[*]} " == *" $path "* ]]; then
    echo "::error::The build produced $(basename "$path"), which is not a target of this release." >&2
    exit 1
  fi
done

printf '%s\n' "${expected[@]}"
