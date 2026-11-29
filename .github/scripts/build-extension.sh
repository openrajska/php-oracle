#!/bin/sh
# Builds the Extension for the PHP on PATH and zips it as the PIE asset for
# this target into dist/, as .github/workflows/build-extension.yml does on
# every target:
#
#   TS=nts|zts [VERSION=0.1.0] .github/scripts/build-extension.sh
#
# VERSION defaults to the crate's version and must match it. The build fails
# if the PHP is not the requested thread-safety mode, if a glibc build needs
# a glibc newer than 2.36 (ADR 0002), or if the extension does not load.
set -eu

: "${TS:?set TS to nts or zts}"
glibc_ceiling=2.36

cd "$(dirname "$0")/../.."
root=$PWD
crate_dir=$root/packages/php-oracledb-ext

crate_version=$(sed -n 's/^version = "\(.*\)"$/\1/p' "$crate_dir/Cargo.toml" | head -n 1)
version=${VERSION:-$crate_version}
if [ "$version" != "$crate_version" ]; then
  echo "::error::Asked to build $version, but the crate's version is $crate_version." >&2
  exit 1
fi

php -v
actual_ts=$(php -r 'echo PHP_ZTS ? "zts" : "nts";')
if [ "$actual_ts" != "$TS" ]; then
  echo "::error::Asked for a $TS build, but this PHP is $actual_ts." >&2
  exit 1
fi

# The asset name PIE looks for (php/pie, src/Platform/PrePackagedBinaryAssetName.php),
# with the libc detected as PIE's LibcFlavour does.
php_version=$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')
os=$(uname -s | tr '[:upper:]' '[:lower:]')
case $(uname -m) in
  x86_64 | amd64) arch=x86_64 ;;
  aarch64 | arm64) arch=arm64 ;;
  *) echo "::error::Unsupported architecture $(uname -m)." >&2; exit 1 ;;
esac
if command -v otool > /dev/null; then
  libc=bsdlibc
elif ldd "$(command -v ls)" 2>&1 | grep -q musl; then
  libc=musl
else
  libc=glibc
fi
ts_suffix=
[ "$TS" = zts ] && ts_suffix=-zts
asset=php_oracledb-v${version}_php${php_version}-${arch}-${os}-${libc}${ts_suffix}.zip

(cd "$crate_dir" && cargo build --release --locked)

target_dir=${CARGO_TARGET_DIR:-$crate_dir/target}
library=$target_dir/release/libphp_oracledb.so
[ -f "$library" ] || library=$target_dir/release/libphp_oracledb.dylib
stage=$(mktemp -d)
cp "$library" "$stage/oracledb.so"

if [ "$libc" = glibc ]; then
  glibc_required=$(objdump -T "$stage/oracledb.so" | grep -o 'GLIBC_[0-9.]*' | sed 's/^GLIBC_//' | sort -Vu | tail -n 1)
  echo "glibc required by $asset: $glibc_required (ceiling $glibc_ceiling)"
  if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
    echo "\`$asset\` needs glibc $glibc_required" >> "$GITHUB_STEP_SUMMARY"
  fi
  if [ "$(printf '%s\n' "$glibc_required" "$glibc_ceiling" | sort -V | tail -n 1)" != "$glibc_ceiling" ]; then
    echo "::error::$asset needs glibc $glibc_required, above the $glibc_ceiling ceiling." >&2
    exit 1
  fi
fi

loaded_version=$(php -n -d extension="$stage/oracledb.so" -r 'echo phpversion("oracledb");')
if [ "$loaded_version" != "$version" ]; then
  echo "::error::The extension did not load as oracledb $version (got '$loaded_version')." >&2
  exit 1
fi
php -n -d extension="$stage/oracledb.so" --ri oracledb

mkdir -p "$root/dist"
rm -f "$root/dist/$asset"
zip -j "$root/dist/$asset" "$stage/oracledb.so"
rm -rf "$stage"
echo "Built dist/$asset"
