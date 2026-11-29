#!/usr/bin/env bash
# Prints the versions the smoke test installs, as `extension=`, `core=` and
# `skip=` lines for $GITHUB_OUTPUT.
#
# Run by hand (EVENT_NAME other than workflow_run): EXTENSION_VERSION and
# CORE_VERSION, each defaulting to the latest on Packagist.
#
# After a release (EVENT_NAME=workflow_run): the version RELEASED_WORKFLOW
# just released, read from its tag RELEASED_REF (a re-run by hand runs on a
# branch: then the split repository's latest release), against the latest
# published version of the other package. The new version reaches Packagist
# a few minutes after its tag, so this waits for it, up to PACKAGIST_WAIT
# seconds. With nothing published for the other package yet, skip=true.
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

latest() {
  published "$1" | tail -n 1
}

is_published() {
  published "$1" | grep -qxF "$2"
}

wait_until_published() {
  local package=$1 version=$2 deadline=$((SECONDS + ${PACKAGIST_WAIT:-900}))
  until is_published "$package" "$version"; do
    if ((SECONDS >= deadline)); then
      echo "::error::$package $version is not on Packagist after ${PACKAGIST_WAIT:-900} s." >&2
      exit 1
    fi
    echo "Waiting for $package $version on Packagist…" >&2
    sleep 30
  done
}

released_version() {
  local package=$1 tag_prefix=$2
  if [[ ${RELEASED_REF:-} == "$tag_prefix"* ]]; then
    echo "${RELEASED_REF#"$tag_prefix"}"
  else
    gh api "repos/$package/releases/latest" --jq '.tag_name | ltrimstr("v")'
  fi
}

requested() {
  local package=$1 version=${2#v}
  if [[ -z $version ]]; then
    version=$(latest "$package")
    if [[ -z $version ]]; then
      echo "::error::$package has no published version yet." >&2
      exit 1
    fi
  elif ! is_published "$package" "$version"; then
    echo "::error::$package $version is not on Packagist." >&2
    exit 1
  fi
  echo "$version"
}

skip=false
if [[ $EVENT_NAME == workflow_run ]]; then
  case ${RELEASED_WORKFLOW:-} in
    "Release Extension")
      extension=$(released_version "$extension_package" php-oracledb-ext-v)
      wait_until_published "$extension_package" "$extension"
      core=$(latest "$core_package")
      other=$core_package
      ;;
    "Release Core")
      core=$(released_version "$core_package" php-oracledb-v)
      wait_until_published "$core_package" "$core"
      extension=$(latest "$extension_package")
      other=$extension_package
      ;;
    *)
      echo "::error::Unknown release workflow '${RELEASED_WORKFLOW:-}'." >&2
      exit 1
      ;;
  esac
  if [[ -z $extension || -z $core ]]; then
    echo "::notice::$other has no published version yet: nothing to test the release against." >&2
    skip=true
  fi
else
  extension=$(requested "$extension_package" "${EXTENSION_VERSION:-}")
  core=$(requested "$core_package" "${CORE_VERSION:-}")
fi

echo "Extension ${extension:-none}, Core ${core:-none}" >&2
echo "extension=$extension"
echo "core=$core"
echo "skip=$skip"
