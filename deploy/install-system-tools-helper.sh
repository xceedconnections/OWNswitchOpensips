#!/usr/bin/env bash
# Install Settings → System Tools helper + sudoers.
# Run as root:  sudo bash /opt/ownswitch-src/deploy/install-system-tools-helper.sh
set -euo pipefail
[[ $EUID -eq 0 ]] || { echo "Run as root"; exit 1; }

SRC="${OWNSWITCH_SRC_DIR:-/opt/ownswitch-src}"
if [[ ! -f "$SRC/deploy/templates/system-tools/ownswitch-system-tools.sh" ]]; then
  if [[ -f /opt/ownswitch/current/deploy/templates/system-tools/ownswitch-system-tools.sh ]]; then
    SRC="$(readlink -f /opt/ownswitch/current)"
  fi
fi

HELPER_SRC="$SRC/deploy/templates/system-tools/ownswitch-system-tools.sh"
[[ -f "$HELPER_SRC" ]] || { echo "Missing $HELPER_SRC — pull latest main first"; exit 1; }

# Strip CRLF from Windows checkouts
tr -d '\r' <"$HELPER_SRC" >/usr/local/sbin/ownswitch-system-tools
chmod 0755 /usr/local/sbin/ownswitch-system-tools

cat >/etc/sudoers.d/ownswitch-system-tools <<'EOF'
# Ownswitch portal Settings → System Tools
ownswitch ALL=(root) NOPASSWD: /usr/local/sbin/ownswitch-system-tools
EOF
chmod 0440 /etc/sudoers.d/ownswitch-system-tools
visudo -cf /etc/sudoers.d/ownswitch-system-tools

echo "OK: /usr/local/sbin/ownswitch-system-tools"
echo "OK: sudoers ownswitch-system-tools"
echo "Test: sudo -u ownswitch sudo -n /usr/local/sbin/ownswitch-system-tools status"
