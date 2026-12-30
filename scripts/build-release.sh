#!/usr/bin/env bash
# Builds the files of a GitHub release into dist/: bigwide.zip and SHA256SUMS.
# Usage: scripts/build-release.sh [v0.3.1]      (with a tag: it must match the version in bigwide/bigwide.php)
# .github/workflows/release.yml runs it.
set -euo pipefail
cd "$(dirname "$0")/.."

header=$(sed -nE 's/^ \* Version: (.*)$/\1/p' bigwide/bigwide.php)
const=$(sed -nE "s/^const VERSION = '(.*)';.*/\1/p" bigwide/bigwide.php)
[ -n "$header" ] && [ "$header" = "$const" ] || { echo "The versions in bigwide.php differ: header '$header', VERSION '$const'" >&2; exit 1; }
[ "${1:-v$header}" = "v$header" ] || { echo "The tag $1 doesn't match version $header" >&2; exit 1; }

rm -rf dist
mkdir dist
scripts/make-zip.sh
mv bigwide.zip dist/
cd dist
if command -v sha256sum >/dev/null; then sha256sum bigwide.zip; else shasum -a 256 bigwide.zip; fi > SHA256SUMS
echo "Built version $header in dist/:"
cat SHA256SUMS
