#!/usr/bin/env bash
# Regression tests for the AI provider and the Unlimited-SVG adapter.
# No WordPress, GPU or real model needed: WordPress functions are stubbed and the
# model endpoints are replayed by mock-ai.mjs / mock-svg.mjs (dev-only; they convert nothing).
# Requires: php (dom, gd, curl), node 18+.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
plugin="$(cd "$here/../.." && pwd)"
tmp="$(mktemp -d)"
node "$here/mock-ai.mjs" 4545 >"$tmp/ai.log" 2>&1 & ai=$!
node "$here/mock-svg.mjs" 4546 >"$tmp/svg.log" 2>&1 & svg=$!
trap 'kill $ai $svg 2>/dev/null || true; rm -rf "$tmp"' EXIT
sleep 1
echo "### AI provider"
PLUGIN_DIR="$plugin" php "$here/ai-harness.php"
echo
echo "### Unlimited-SVG adapter"
PLUGIN_DIR="$plugin" UPLOAD_DIR="$tmp/uploads" HOSTILE_FILE="$here/fixtures/hostile.svg" OUT_SVG="$tmp/character.svg" \
  php -d memory_limit=1G "$here/svg-harness.php"
