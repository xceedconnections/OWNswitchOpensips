#!/usr/bin/env bash
# Install Settings → Disk Clean root helper + sudoers.
# Run as root:  sudo bash /opt/ownswitch-src/deploy/install-disk-clean-helper.sh
set -euo pipefail
[[ $EUID -eq 0 ]] || { echo "Run as root"; exit 1; }

SRC="${OWNSWITCH_SRC_DIR:-/opt/ownswitch-src}"
if [[ ! -f "$SRC/deploy/templates/diskclean/ownswitch-disk-clean.sh" ]]; then
  if [[ -f /opt/ownswitch/current/deploy/templates/diskclean/ownswitch-disk-clean.sh ]]; then
    SRC="$(readlink -f /opt/ownswitch/current)"
  fi
fi

CLEAN_SRC="$SRC/deploy/templates/diskclean/ownswitch-disk-clean.sh"
[[ -f "$CLEAN_SRC" ]] || { echo "Missing $CLEAN_SRC — pull latest main first"; exit 1; }

install -m 0755 "$CLEAN_SRC" /usr/local/sbin/ownswitch-disk-clean

cat >/etc/sudoers.d/ownswitch-disk-clean <<'EOF'
# Ownswitch portal Settings → Disk Clean
ownswitch ALL=(root) NOPASSWD: /usr/local/sbin/ownswitch-disk-clean
EOF
chmod 0440 /etc/sudoers.d/ownswitch-disk-clean
visudo -cf /etc/sudoers.d/ownswitch-disk-clean

echo "OK: /usr/local/sbin/ownswitch-disk-clean"
echo "OK: sudoers ownswitch-disk-clean"
ls -la /usr/local/sbin/ownswitch-disk-clean
echo "Test: sudo -u ownswitch sudo -n /usr/local/sbin/ownswitch-disk-clean status"
