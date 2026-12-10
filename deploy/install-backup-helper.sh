#!/usr/bin/env bash
# Install Settings → Backup/Restore helper + sudoers + daily noon (Asia/Karachi) timer.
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
SVC_SRC="$SRC/deploy/templates/systemd/ownswitch-backup.service"
TIMER_SRC="$SRC/deploy/templates/systemd/ownswitch-backup.timer"
OWN_LOG="${OWN_LOG:-/var/log/ownswitch}"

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
install -d -m 0755 "$OWN_LOG"

# Persist dir across reboot
cat >/etc/tmpfiles.d/ownswitch-backups.conf <<'EOF'
d /var/lib/ownswitch 0755 ownswitch ownswitch -
d /var/lib/ownswitch/backups 0750 ownswitch ownswitch -
EOF
systemd-tmpfiles --create /etc/tmpfiles.d/ownswitch-backups.conf >/dev/null 2>&1 || true

# Daily 12:00 Asia/Karachi → same create as Settings → Backup
if [[ -f "$SVC_SRC" && -f "$TIMER_SRC" ]]; then
  # Replace @@OWN_LOG@@ the same way stage templates do.
  sed "s|@@OWN_LOG@@|${OWN_LOG}|g" "$SVC_SRC" >/etc/systemd/system/ownswitch-backup.service
  install -m 0644 "$TIMER_SRC" /etc/systemd/system/ownswitch-backup.timer
  systemctl daemon-reload
  systemctl enable --now ownswitch-backup.timer
  echo "OK: ownswitch-backup.timer (daily 12:00 Asia/Karachi)"
  systemctl list-timers ownswitch-backup.timer --no-pager || true
else
  echo "WARN: systemd unit templates missing — timer not installed"
fi

# Persist 1-day binlog expire across MySQL restarts (template default; daily purge also runs after backup).
CNF=/etc/mysql/mysql.conf.d/99-ownswitch.cnf
if [[ -f "$CNF" ]] && grep -q 'binlog_expire_logs_seconds' "$CNF"; then
  sed -i 's/^binlog_expire_logs_seconds[[:space:]]*=.*/binlog_expire_logs_seconds = 86400/' "$CNF"
  echo "OK: $CNF binlog_expire_logs_seconds=86400"
fi
mysql -e "SET GLOBAL binlog_expire_logs_seconds=86400;" >/dev/null 2>&1 || true

echo "OK: /usr/local/sbin/ownswitch-backup"
echo "OK: sudoers ownswitch-backup"
echo "OK: /var/lib/ownswitch/backups"
echo "Test: sudo -u ownswitch sudo -n /usr/local/sbin/ownswitch-backup status"
ls -la /usr/local/sbin/ownswitch-backup
