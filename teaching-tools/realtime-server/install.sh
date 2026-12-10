#!/usr/bin/env bash
set -Eeuo pipefail
PLUGIN="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CORE="$PLUGIN/common-server"
if [ ! -f "$CORE/install.sh" ]; then CORE="$PLUGIN/../_shared/oj-realtime-hub"; fi
if [ ! -f "$CORE/install.sh" ]; then echo "OJ Realtime Hub module runtime is missing; install the complete Teaching Tools ZIP." >&2; exit 1; fi
printf 'OJ Realtime Hub | module: teaching-tools\n'
exec bash "$CORE/install.sh" "$PLUGIN" "$@"
