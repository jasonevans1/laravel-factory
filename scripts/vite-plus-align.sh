#!/usr/bin/env bash
# Usage: vite-plus-align.sh   (run in the app directory)
# Dependabot bumps vite-plus but never the npm: alias for its core (`vite` in
# dependencies and overrides), so `vp build` fails. Each vite-plus release names
# the core it needs in its own dependencies.vite; copy that into package.json.
# Its version is NOT the vite-plus version (1.10.0 -> 8.4.2000).
# Prints the new core version if package.json changed; prints nothing otherwise
# (no vite-plus, already aligned, or the lookup failed).
set -euo pipefail

v=$(jq -r '.packages["node_modules/vite-plus"].version // empty' package-lock.json 2>/dev/null || true)
[[ -n "$v" ]] || exit 0
want=$(npm view "vite-plus@$v" dependencies.vite 2>/dev/null || true)
if [[ "$want" != npm:@voidzero-dev/vite-plus-core@* ]]; then
  echo "vite-plus-align: no core alias found for vite-plus@$v; leaving package.json" >&2
  exit 0
fi

before=$(cat package.json)
sed -i.bak -E "s#npm:@voidzero-dev/vite-plus-core@[^\"]+#${want}#g" package.json
rm -f package.json.bak
[[ "$(cat package.json)" == "$before" ]] || echo "${want##*@}"
