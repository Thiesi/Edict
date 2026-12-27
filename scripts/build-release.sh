#!/bin/sh
# Builds the release bundle in .scratch/release: the tarball plus the deploy
# script. Replaces vendor/ with production dependencies, so CI runs this in a
# fresh checkout. Usage: scripts/build-release.sh <git sha>
set -eu
cd "$(dirname "$0")/.."

sha=${1:?usage: build-release.sh <git sha>}
out=.scratch/release

rm -rf "$out"
mkdir -p "$out"

npm ci --no-audit --no-fund
npm run build
node scripts/licences.js >"$out/THIRD-PARTY.txt"

composer install --no-dev --classmap-authoritative --no-interaction --no-progress --prefer-dist

printf '%s\n' "$sha" >"$out/BUILD_SHA"
# ustar: every tar reads it, unlike GNU long-name entries. A path that does not fit fails here.
tar --format=ustar -czf "$out/edict-$sha.tar.gz" \
    -C "$out" BUILD_SHA THIRD-PARTY.txt \
    -C "$PWD" LICENSE .env.example bin/edict composer.json config deploy/examples migrations public src templates vendor
rm "$out/BUILD_SHA" "$out/THIRD-PARTY.txt"

cp deploy/edict-deploy "$out/edict-deploy"
echo "$out/edict-$sha.tar.gz"
