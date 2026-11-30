#!/usr/bin/env bash
# Prints the versions the smoke test installs, as `extension=`, `core=` and
# `skip=` lines for $GITHUB_OUTPUT.
#
# EXTENSION_VERSION and CORE_VERSION each default to the latest version on
# Packagist. A given version reaches Packagist a few minutes after its
# release, so this waits for it, up to PACKAGIST_WAIT seconds. With nothing
# published for a defaulted package yet, skip=true.
set -euo pipefail

extension_package=openrajska/php-oracledb-ext
core_package=openrajska/php-oracledb

# Tagged versions only, without the `v`, oldest first; nothing for a package
# Packagist does not know.
published() {
  local package=$1 metadata code
  metadata=$(mktemp)
  code=$(curl -sS -o "$metadata" -w '%{http_code}' "https://repo.packagist.org/p2/$package.json")
  case $code in
    200) jq -r --arg package "$package" '.packages[$package][].version | ltrimstr("v") | select(test("^[0-9]+\\.[0-9]+\\.[0-9]+$"))' "$metadata" | sort -V ;;
    404) ;;
    *)
      echo "::error::Packagist answered $code for $package." >&2
      exit 1
      ;;
  esac
}

wait_until_published() {
  local package=$1 version=$2 deadline=$((SECONDS + ${PACKAGIST_WAIT:-900}))
  until published "$package" | grep -qxF "$version"; do
    if ((SECONDS >= deadline)); then
      echo "::error::$package $version is not on Packagist after ${PACKAGIST_WAIT:-900} s." >&2
      exit 1
    fi
    echo "Waiting for $package $version on Packagist…" >&2
    sleep 30
  done
}

# usage: version <package> [<version>]
version() {
  local package=$1 version=${2#v}
  if [[ -n $version ]]; then
    wait_until_published "$package" "$version"
    echo "$version"
  else
    published "$package" | tail -n 1
  fi
}

extension=$(version "$extension_package" "${EXTENSION_VERSION:-}")
core=$(version "$core_package" "${CORE_VERSION:-}")

skip=false
[[ -n $extension ]] || unpublished=$extension_package
[[ -n $core ]] || unpublished=$core_package
if [[ -n ${unpublished:-} ]]; then
  echo "::notice::$unpublished has no published version yet: nothing to test against." >&2
  skip=true
fi

echo "Extension ${extension:-none}, Core ${core:-none}" >&2
echo "extension=$extension"
echo "core=$core"
echo "skip=$skip"
