#!/usr/bin/env bash
# Rebuild assets/blend/tumble.blend in a throwaway Baku session. Needs `ba` (Baku 0.7.5) on PATH.
set -euo pipefail
cd "$(dirname "$0")/.."
S=baku-demo-tumble-build-$$
out="$PWD/assets/blend/tumble.blend"
rm -f "$out"
trap 'ba --session "$S" session.shutdown >/dev/null 2>&1 || true' EXIT
ba --session "$S" session.reset --width 1280 --height 720 --fps 30 >/dev/null
ba --session "$S" script.run --path "$PWD/scene/tumble.js" >/dev/null
ba --session "$S" rigid.solve --rigid_preset quality --solver BULLET >/dev/null
ba --session "$S" script.run --path "$PWD/scene/finish.js" >/dev/null
ba --session "$S" session.save --path "$out" --compress true
