#!/usr/bin/env bash
# =============================================================================
# igor-pinned.sh — run the igor-php release pinned here, once its archive is
# checked.
#
# The Composer package igor-php/igor-php is a bootstrapper: when the release's
# binary is missing, vendor/bin/igor-php downloads it and runs it as it comes.
# This script puts the binary there first, out of the release archive whose
# SHA-256 is written below, and runs it. A binary that is not the archive's own
# is replaced, never run. The archive stays next to it, so only the first run
# needs the network.
#
# Usage, from the project's root:   bash scripts/igor-pinned.sh [igor-php arguments]
# Exit:   igor-php's own code, or 1 when there is nothing safe to run.
#
# To move to another release, change VERSION and the four sums: the release
# lists them in checksums.txt. To try one without pinning it, set IGOR_VERSION
# and IGOR_SHA256, the sum of its archive for this machine.
# =============================================================================
set -euo pipefail

VERSION='0.11.0'

note() { printf '· %s\n' "$*" >&2; }
fail() { printf '✗ %s\n' "$*" >&2; exit 1; }

case "$(uname -s) $(uname -m)" in
  'Linux x86_64')                platform='linux_amd64'  sha256='c799c02830eeb3e91cb9fcfeb6a2ec8da34ebcade27d6d55496f93253cc866c5' ;;
  'Linux aarch64'|'Linux arm64') platform='linux_arm64'  sha256='ccc6347a05ec5430a97d98c728550517bbe5ce128f7b952a12df9775e91cd8b6' ;;
  'Darwin x86_64')               platform='darwin_amd64' sha256='14debaaadddd250df478b8c8e2e70cc3b681072a6eca440e79bd00f862aa759b' ;;
  'Darwin arm64')                platform='darwin_arm64' sha256='4f174b28aa7885b15dc30f136285428ea56860df127785a242cb72a02fd697bb' ;;
  *) fail "no igor-php release is pinned for $(uname -s) $(uname -m): run it in the development container" ;;
esac

if [ "${IGOR_VERSION:-$VERSION}" != "$VERSION" ]; then
  [[ "$IGOR_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] || fail "IGOR_VERSION is not a release: $IGOR_VERSION"
  [[ "${IGOR_SHA256:-}" =~ ^[0-9a-f]{64}$ ]] || fail "igor-php $IGOR_VERSION is not the pinned release ($VERSION): set IGOR_SHA256 to its $platform sum too"
  VERSION="$IGOR_VERSION" sha256="$IGOR_SHA256"
fi

package='vendor/igor-php/igor-php'
[ -d "$package" ] || fail "$package is missing: run composer install, then this from the project's root"
folder="$package/resources/bin/${VERSION//./-}_$platform"
archive="$folder/igor-php_${VERSION}_$platform.tar.gz"

sum_of() {
  if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1"; else shasum -a 256 "$1"; fi | cut -d ' ' -f 1
}

mkdir -p "$folder"
scratch="$(mktemp -d "$folder/.scratch.XXXXXX")"
trap 'rm -rf "$scratch"' EXIT

if [ ! -f "$archive" ] || [ "$(sum_of "$archive")" != "$sha256" ]; then
  note "downloading igor-php $VERSION ($platform)"
  url="https://github.com/igor-php/igor-php/releases/download/v$VERSION/${archive##*/}"
  curl -fsSL --retry 3 -o "$scratch/archive" "$url" || fail "could not download $url"
  got="$(sum_of "$scratch/archive")"
  [ "$got" = "$sha256" ] || fail "$url has the SHA-256 $got, not the pinned $sha256: nothing was run"
  mv -f "$scratch/archive" "$archive"
fi

# Always the archive's own binary, whatever stood in its place. A rename, so an
# audit already running keeps the file it opened.
tar -xzf "$archive" -C "$scratch" igor-php
mv -f "$scratch/igor-php" "$folder/igor-php"

rm -rf "$scratch"
trap - EXIT
exec "$folder/igor-php" "$@"
