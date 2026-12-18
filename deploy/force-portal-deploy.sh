#!/usr/bin/env bash
# Force a real portal release over the nginx bootstrap placeholder.
# Use when stage 90 failed and https://… still shows "Ownswitch: application not deployed yet".
#
#   sudo bash /opt/ownswitch-src/deploy/force-portal-deploy.sh
set -Eeuo pipefail
SRC="${OWNSWITCH_SRC_DIR:-/opt/ownswitch-src}"
[[ -f "${SRC}/deploy/install.sh" ]] || SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$SRC"
if [[ -d .git ]]; then
  echo "Pulling latest main…"
  git fetch --depth 1 origin main
  git reset --hard FETCH_HEAD
fi
export OWNSWITCH_SELF_UPDATE=0
exec bash "${SRC}/deploy/install.sh" --from 90 --yes --non-interactive
