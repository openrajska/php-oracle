#!/usr/bin/env bash
# Prints the release notes of VERSION: the body of its
# `## [VERSION] - YYYY-MM-DD` section in a Keep a Changelog file, without
# the link definitions at the end of the file.
#
#   .github/scripts/changelog-section.sh packages/php-oracledb/CHANGELOG.md 0.1.0 [NAME]
#
# NAME stands for the file in the messages (default: its path).
#
# Fails when the section is missing, still `Unreleased`, or empty: the
# release procedure dates the section before tagging (CONTRIBUTING.md).
set -euo pipefail

changelog=$1
version=$2
name=${3:-$changelog}

heading=$(grep -m 1 -F "## [$version]" "$changelog" || true)
if [[ -z $heading ]]; then
  echo "::error::$name has no section for $version (## [$version] - YYYY-MM-DD)." >&2
  exit 1
fi
if [[ ! $heading =~ ^"## [$version] - "[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]]; then
  echo "::error::Date the $version section of $name before releasing it: '$heading' should read '## [$version] - YYYY-MM-DD'." >&2
  exit 1
fi

notes=$(awk -v heading="$heading" '
  $0 == heading { inside = 1; next }
  inside && /^## / { exit }
  inside && /^\[[^]]+\]: / { next }
  inside { print }
' "$changelog" | sed '/./,$!d')

if [[ -z $notes ]]; then
  echo "::error::The $version section of $name is empty." >&2
  exit 1
fi
printf '%s\n' "$notes"
