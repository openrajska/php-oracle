#!/usr/bin/env bash
# Prints the oldest Extension Core works with: its `ext-oracledb`
# constraint (`^0.1` → 0.1.0).
set -euo pipefail

root=$(git rev-parse --show-toplevel)
constraint=$(jq -r '.require["ext-oracledb"] // empty' "$root/packages/php-oracledb/composer.json")
if [[ ! $constraint =~ ^\^([0-9]+)\.([0-9]+)(\.([0-9]+))?$ ]]; then
  echo "::error::Core's ext-oracledb constraint must be ^X.Y or ^X.Y.Z, got '$constraint'" >&2
  exit 1
fi
echo "${BASH_REMATCH[1]}.${BASH_REMATCH[2]}.${BASH_REMATCH[4]:-0}"
