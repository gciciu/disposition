#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
chmod +x scripts/install-dev-ubuntu.sh scripts/start-dev.sh || true
export GOOGLE_MAPS_API_KEY="${GOOGLE_MAPS_API_KEY:-}"
./scripts/install-dev-ubuntu.sh --inplace --non-interactive
