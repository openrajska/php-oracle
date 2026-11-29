#!/bin/sh
# Installs what build-extension.sh needs inside an official PHP image
# (php:8.4-*-bookworm or php:8.4-*-alpine): a C toolchain, libclang for
# ext-php-rs's bindgen, zip, and Rust $RUST_TOOLCHAIN through rustup.
# Then run `. "$HOME/.cargo/env"` in the same shell.
set -eu

: "${RUST_TOOLCHAIN:?set RUST_TOOLCHAIN, e.g. 1.100.0}"

if command -v apk > /dev/null; then
  apk add --no-cache build-base clang clang-libclang curl zip
else
  apt-get update -qq
  apt-get install -y -qq --no-install-recommends build-essential libclang-dev curl ca-certificates zip > /dev/null
fi

curl -sSf https://sh.rustup.rs | sh -s -- -y -q --profile minimal --default-toolchain "$RUST_TOOLCHAIN"
