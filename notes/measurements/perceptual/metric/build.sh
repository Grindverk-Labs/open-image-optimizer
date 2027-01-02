#!/usr/bin/env bash
#
# Builds the metric's WebAssembly into a folder of your choice:
#
#   notes/measurements/perceptual/metric/build.sh <work folder>
#
# Needs Rust with the wasm32-unknown-unknown target (measured with 1.101.0).
# fast-ssim2 rounds its multiply-add once, as the C++ original does. Plain
# WebAssembly SIMD has no such instruction, so it does that step in software,
# 7 times slower overall. This builds a copy that multiplies, then adds.
# Scores on photos change by 0.07 (median) and 1.3 (most seen) points.

set -eu

here=$(cd "$(dirname "$0")" && pwd)
mkdir -p "${1:?give a work folder}"
work=$(cd "$1" && pwd)
version=0.10.1
# crates.io's checksum of the package, also in Cargo.lock.
sum=$(grep -A3 'name = "fast-ssim2"' "$here/Cargo.lock" | sed -n 's/^checksum = "\(.*\)"/\1/p')

rm -rf "$work/src" "$work/fast-ssim2-$version"
mkdir -p "$work/src"
curl -fsSL -o "$work/crate.tgz" "https://static.crates.io/crates/fast-ssim2/fast-ssim2-$version.crate"
echo "$sum  $work/crate.tgz" | shasum -a 256 -c - >/dev/null
tar xzf "$work/crate.tgz" -C "$work"
sed -i.bak 's/\.mul_add_portable(/.mul_add(/g' "$work/fast-ssim2-$version/src/pipeline/simd.rs"
rm "$work/fast-ssim2-$version/src/pipeline/simd.rs.bak"

cp -R "$here/Cargo.toml" "$here/Cargo.lock" "$here/src" "$work/src/"
cd "$work/src"
RUSTFLAGS='-C target-feature=+simd128' CARGO_TARGET_DIR="$work/target" \
	cargo build --quiet --release --target wasm32-unknown-unknown \
	--config "patch.crates-io.fast-ssim2.path='$work/fast-ssim2-$version'" 2>&1 | grep -E '^error' && exit 1
cp "$work/target/wasm32-unknown-unknown/release/oio_metric.wasm" "$work/metric.wasm"
echo "$work/metric.wasm"
