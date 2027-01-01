#!/usr/bin/env bash
# =============================================================================
# mago-pinned.sh — run the Mago release pinned here, once its archive is checked.
#
# The Composer package carthage-software/mago is a bootstrapper: when the
# release's program is missing, vendor/bin/mago downloads it and runs it as it
# comes. This script puts the program there first, out of the release archive
# whose SHA-256 is written below, and runs it. A program that is not the
# archive's own is replaced, never run. The archive stays next to it, so only
# the first run needs the network.
#
# Usage, from the project's root:   bash scripts/mago-pinned.sh [Mago arguments]
# Exit:   Mago's own code, or 1 when there is nothing safe to run.
#
# To move to another release, change VERSION and the six sums: GitHub shows the
# digest of each archive on the release's page.
# =============================================================================
set -euo pipefail

VERSION='1.61.0'

note() { printf '· %s\n' "$*" >&2; }
fail() { printf '✗ %s\n' "$*" >&2; exit 1; }

# The build vendor/bin/mago would pick: musl on a Linux without glibc.
libc='gnu'
if ! command -v ldd >/dev/null 2>&1 || [[ "$(ldd --version 2>&1 || true)" == *musl* ]]; then libc='musl'; fi

case "$(uname -s) $(uname -m) $libc" in
  'Linux x86_64 gnu')                      platform='x86_64-unknown-linux-gnu'   sha256='4a056c18855b7e68e981cb0d959cba25787c1f78f134e9b7605fedc507aba033' ;;
  'Linux x86_64 musl')                     platform='x86_64-unknown-linux-musl'  sha256='d515d29fcca5ec7fefef51019de788336ce610c2b38b28a18b9033042106bf74' ;;
  'Linux aarch64 gnu'|'Linux arm64 gnu')   platform='aarch64-unknown-linux-gnu'  sha256='db5d9c7479edce72c45ae0f9f33cf2aa51fa826e3a7075dbdd7ed262d8969b81' ;;
  'Linux aarch64 musl'|'Linux arm64 musl') platform='aarch64-unknown-linux-musl' sha256='8bff94ca1931394df743c7b68e7ec78f711c34ac2ec118b7df2cbfa2dcda2a91' ;;
  'Darwin x86_64 '*)                       platform='x86_64-apple-darwin'        sha256='6a6e0cb05e5720db24cf2086652e53d29a926a201ee0c50d442091974b6a9ee1' ;;
  'Darwin arm64 '*)                        platform='aarch64-apple-darwin'       sha256='b8eb1797f747316d27664195645f2847883365e976c39bad863dab94242e1d0b' ;;
  *) fail "no Mago release is pinned for $(uname -s) $(uname -m): run it in the development container" ;;
esac

package='vendor/carthage-software/mago'
[ -d "$package" ] || fail "$package is missing: run composer install, then this from the project's root"
name="mago-$VERSION-$platform"
folder="$package/composer/bin/$VERSION"
archive="$folder/$name.tar.gz"
program="$folder/$name/mago"

sum_of() {
  if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1"; else shasum -a 256 "$1"; fi | cut -d ' ' -f 1
}

scratch=''
trap '[ -z "$scratch" ] || rm -rf "$scratch"' EXIT
make_scratch() { [ -n "$scratch" ] || { mkdir -p "$folder"; scratch="$(mktemp -d "$folder/.scratch.XXXXXX")"; }; }

if [ ! -f "$archive" ] || [ "$(sum_of "$archive")" != "$sha256" ]; then
  make_scratch
  note "downloading Mago $VERSION ($platform)"
  url="https://github.com/carthage-software/mago/releases/download/$VERSION/$name.tar.gz"
  curl -fsSL --retry 3 -o "$scratch/archive" "$url" || fail "could not download $url"
  got="$(sum_of "$scratch/archive")"
  [ "$got" = "$sha256" ] || fail "$url has the SHA-256 $got, not the pinned $sha256: nothing was run"
  mv -f "$scratch/archive" "$archive"
fi

# The archive's own program, or it is replaced. A rename, so a run already
# started keeps the file it opened.
if [ ! -x "$program" ] || ! tar -xzOf "$archive" "$name/mago" | cmp -s - "$program"; then
  make_scratch
  tar -xzf "$archive" -C "$scratch" "$name/mago"
  mkdir -p "${program%/*}"
  mv -f "$scratch/$name/mago" "$program"
fi

[ -z "$scratch" ] || rm -rf "$scratch"
trap - EXIT
exec "$program" "$@"
