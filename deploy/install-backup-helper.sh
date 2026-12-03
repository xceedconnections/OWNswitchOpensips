#!/usr/bin/env bash
# Install Settings → Backup/Restore helper + sudoers.
# Run as root:  sudo bash /opt/ownswitch-src/deploy/install-backup-helper.sh
set -euo pipefail
[[ $EUID -eq 0 ]] || { echo "Run as root"; exit 1; }

SRC="${OWNSWITCH_SRC_DIR:-/opt/ownswitch-src}"
if [[ ! -f "$SRC/deploy/templates/backup/ownswitch-backup.sh" ]]; then
  if [[ -f /opt/ownswitch/current/deploy/templates/backup/ownswitch-backup.sh ]]; then
    SRC="$(readlink -f /opt/ownswitch/current)"
  fi
fi

HELPER_SRC="$SRC/deploy/templates/backup/ownswitch-backup.sh"
SUDOERS_SRC="$SRC/deploy/templates/backup/ownswitch-backup.sudoers"

[[ -f "$HELPER_SRC" ]] || { echo "Missing $HELPER_SRC — pull latest main first"; exit 1; }

install -m 0755 "$HELPER_SRC" /usr/local/sbin/ownswitch-backup

# Always write sudoers without CRLF (Windows checkouts break visudo).
cat >/etc/sudoers.d/ownswitch-backup <<'EOF'
# Ownswitch portal Settings → Backup/Restore
ownswitch ALL=(root) NOPASSWD: /usr/local/sbin/ownswitch-backup
EOF
chmod 0440 /etc/sudoers.d/ownswitch-backup
visudo -cf /etc/sudoers.d/ownswitch-backup

install -d -o ownswitch -g ownswitch -m 0750 /var/lib/ownswitch/backups

# Persist dir across reboot
cat >/etc/tmpfiles.d/ownswitch-backups.conf <<'EOF'
d /var/lib/ownswitch 0755 ownswitch ownswitch -
d /var/lib/ownswitch/backups 0750 ownswitch ownswitch -
EOF
systemd-tmpfiles --create /etc/tmpfiles.d/ownswitch-backups.conf >/dev/null 2>&1 || true

echo "OK: /usr/local/sbin/ownswitch-backup"
echo "OK: sudoers ownswitch-backup"
echo "OK: /var/lib/ownswitch/backups"
echo "Test: sudo -u ownswitch sudo -n /usr/local/sbin/ownswitch-backup status"
ls -la /usr/local/sbin/ownswitch-backup
