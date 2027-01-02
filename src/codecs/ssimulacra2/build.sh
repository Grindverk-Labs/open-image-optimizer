#!/usr/bin/env bash
#
# Builds ssimulacra2.wasm, which is committed beside this script:
#
#   src/codecs/ssimulacra2/build.sh <work folder>
#
# Needs Rust 1.101.0 with the wasm32-unknown-unknown target. Another version
# gives another file. fast-ssim2 rounds its multiply-add once, as the C++
# original does. Plain WebAssembly SIMD has no such instruction, so it does
# that step in software, 7 times slower overall. This builds a copy that
# multiplies, then adds. Scores on photos change by 0.07 (median) and 1.3
# (most seen) points (notes/measurements/perceptual/findings.md).

set -eu

here=$(cd "$(dirname "$0")" && pwd)
mkdir -p "${1:?give a work folder}"
work=$(cd "$1" && pwd -P)
version=0.10.1
# crates.io's checksum of the package, also in Cargo.lock.
sum=$(grep -A3 'name = "fast-ssim2"' "$here/Cargo.lock" | sed -n 's/^checksum = "\(.*\)"/\1/p')

rm -rf "$work/build"
mkdir -p "$work/build"
cp -R "$here/Cargo.toml" "$here/Cargo.lock" "$here/src" "$work/build/"
cd "$work/build"
curl -fsSL -o crate.tgz "https://static.crates.io/crates/fast-ssim2/fast-ssim2-$version.crate"
echo "$sum  crate.tgz" | shasum -a 256 -c - >/dev/null
tar xzf crate.tgz
sed -i.bak 's/\.mul_add_portable(/.mul_add(/g' "fast-ssim2-$version/src/pipeline/simd.rs"
rm "fast-ssim2-$version/src/pipeline/simd.rs.bak"

# The copy is inside this folder and local paths are replaced, so the result
# doesn't depend on where it is built.
RUSTFLAGS="-C target-feature=+simd128 --remap-path-prefix=$work/build=/build --remap-path-prefix=${CARGO_HOME:-$HOME/.cargo}=/cargo" \
	CARGO_TARGET_DIR="$work/target" \
	cargo build --quiet --release --target wasm32-unknown-unknown \
	--config "patch.crates-io.fast-ssim2.path='fast-ssim2-$version'"
cp "$work/target/wasm32-unknown-unknown/release/oio_ssimulacra2.wasm" "$here/ssimulacra2.wasm"
chmod 644 "$here/ssimulacra2.wasm"
cd "$here"
shasum -a 256 ssimulacra2.wasm
