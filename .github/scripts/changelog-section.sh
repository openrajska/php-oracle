#!/usr/bin/env bash
# usage: changelog-section.sh <changelog> <version>
#
# Prints the section of a Keep a Changelog file for <version>, the release
# notes: what follows its `## [<version>]` heading, whatever the heading
# carries after it (a date, or "Unreleased"), up to the next `## [` heading
# or the link references. Fails when the section is missing or empty.
set -euo pipefail

changelog=${1:?usage: changelog-section.sh <changelog> <version>}
version=${2:?usage: changelog-section.sh <changelog> <version>}

[[ -f $changelog ]] || { echo "::error::$changelog does not exist." >&2; exit 1; }

# index() == 1 compares a literal prefix: no regex dots, and the closing
# bracket keeps 0.1.1 from matching 0.1.10.
notes=$(awk -v heading="## [$version]" '
  /^## \[/ { if (found) exit; if (index($0, heading) == 1) { found = 1; next } }
  /^\[[^]]+\]: / { if (found) exit }
  found { print }
' "$changelog" | sed '/./,$!d')

if [[ -z ${notes//[[:space:]]/} ]]; then
  echo "::error::$changelog has no '## [$version]' section, or it is empty: the release notes come from it." >&2
  exit 1
fi
printf '%s\n' "$notes"
