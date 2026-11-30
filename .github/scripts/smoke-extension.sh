#!/bin/sh
# usage: smoke-extension.sh <package>:<version> <extension name>
#
# Installs the extension with PIE the way a user does and fails unless PIE
# downloaded a pre-built binary (it never compiled) and PHP loads it at that
# version. TS (nts or zts) is the thread-safety mode PHP must have.
# POSIX sh: the Alpine images have no bash.
set -eu

package=$1
extension=$2
version=${package##*:}
version=${version#v}
pie_version=1.6.1

if [ "$(php -r 'echo PHP_ZTS ? "zts" : "nts";')" != "$TS" ]; then
  echo "::error::This PHP is not $TS." >&2
  php -v >&2
  exit 1
fi

work=$(mktemp -d)
curl -fsSL -o "$work/pie.phar" "https://github.com/php/pie/releases/download/$pie_version/pie.phar"

if ! php "$work/pie.phar" install -n --no-build-tools-check -v "$package" > "$work/pie.log" 2>&1; then
  cat "$work/pie.log"
  echo "::error::pie install $package failed." >&2
  exit 1
fi
cat "$work/pie.log"

if ! grep -q 'Found prebuilt archive:' "$work/pie.log" \
  || ! grep -q 'Pre-packaged binary found:' "$work/pie.log" \
  || grep -Eq 'phpize complete|Configure complete|Build complete' "$work/pie.log"; then
  echo "::error::PIE did not install a pre-built binary of $package." >&2
  exit 1
fi

loaded=$(php -r "echo phpversion('$extension');")
if [ "$loaded" != "$version" ]; then
  echo "::error::PHP loads $extension '$loaded', not $version." >&2
  exit 1
fi
echo "PIE installed the pre-built $extension $loaded."
