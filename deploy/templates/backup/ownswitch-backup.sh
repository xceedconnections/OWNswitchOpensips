#!/usr/bin/env bash
# Ownswitch Backup/Restore helper — portal + OpenSIPS MySQL dumps.
# Installed as /usr/local/sbin/ownswitch-backup (root via sudoers).
# Usage:
#   ownswitch-backup create
#   ownswitch-backup restore <filename.tar.gz>
#   ownswitch-backup delete <filename.tar.gz>
#   ownswitch-backup status
set -euo pipefail

ENV_FILE="${OWNSWITCH_ENV_FILE:-/etc/ownswitch/ownswitch.env}"
BACKUP_DIR="${OWNSWITCH_BACKUP_DIR:-/var/lib/ownswitch/backups}"
CMD="${1:-status}"
ARG="${2:-}"

load_env() {
  if [[ ! -f "$ENV_FILE" ]]; then
    echo "ok=0"
    echo "message=Missing env file: $ENV_FILE"
    exit 1
  fi
  set -a
  # shellcheck disable=SC1090
  . "$ENV_FILE"
  set +a
}

mysql_bin() {
  command -v mysql >/dev/null 2>&1 || { echo "ok=0"; echo "message=mysql client not found"; exit 1; }
  command -v mysqldump >/dev/null 2>&1 || { echo "ok=0"; echo "message=mysqldump not found"; exit 1; }
}

safe_name() {
  local n="$1"
  [[ "$n" =~ ^ownswitch-backup-[0-9]{8}-[0-9]{6}\.tar\.gz$ ]] || return 1
  return 0
}

ensure_dir() {
  install -d -o ownswitch -g ownswitch -m 0750 "$BACKUP_DIR"
}

dump_db() {
  local host="$1" port="$2" user="$3" pass="$4" db="$5" out="$6"
  MYSQL_PWD="$pass" mysqldump \
    --host="$host" --port="$port" --user="$user" \
    --single-transaction --quick --routines --triggers --events \
    --no-tablespaces \
    --default-character-set=utf8mb4 \
    --databases "$db" >"$out"
}

restore_db() {
  local host="$1" port="$2" user="$3" pass="$4" sql="$5"
  [[ -f "$sql" ]] || return 0
  MYSQL_PWD="$pass" mysql \
    --host="$host" --port="$port" --user="$user" \
    --default-character-set=utf8mb4 <"$sql"
}

status() {
  ensure_dir
  local helper=1 count=0
  count="$(find "$BACKUP_DIR" -maxdepth 1 -type f -name 'ownswitch-backup-*.tar.gz' 2>/dev/null | wc -l | tr -d ' ')"
  echo "helper=1"
  echo "backup_dir=$BACKUP_DIR"
  echo "count=${count}"
  echo "ok=1"
  echo "message=Backup helper ready (${count} archive(s) in ${BACKUP_DIR})."
}

create() {
  load_env
  mysql_bin
  ensure_dir

  local stamp work archive
  stamp="$(date -u +%Y%m%d-%H%M%S)"
  work="$(mktemp -d /tmp/ownswitch-backup.XXXXXX)"
  archive="$BACKUP_DIR/ownswitch-backup-${stamp}.tar.gz"

  local phost pport puser ppass pdb
  phost="${DB_HOST:-127.0.0.1}"
  pport="${DB_PORT:-3306}"
  puser="${DB_USERNAME:-${DB_USER:-}}"
  ppass="${DB_PASSWORD:-}"
  pdb="${DB_DATABASE:-${DB_NAME:-ownswitch}}"

  if [[ -z "$puser" || -z "$pdb" ]]; then
    echo "ok=0"
    echo "message=Portal DB credentials missing in $ENV_FILE"
    rm -rf "$work"
    exit 1
  fi

  dump_db "$phost" "$pport" "$puser" "$ppass" "$pdb" "$work/portal.sql"

  local ohost oport ouser opass odb
  ohost="${OPENSIPS_DB_HOST:-127.0.0.1}"
  oport="${OPENSIPS_DB_PORT:-3306}"
  ouser="${OPENSIPS_DB_USERNAME:-${OPENSIPS_DB_USER:-}}"
  opass="${OPENSIPS_DB_PASSWORD:-}"
  odb="${OPENSIPS_DB_DATABASE:-${OPENSIPS_DB_NAME:-opensips}}"
  local has_opensips=0
  if [[ -n "$ouser" && -n "$opass" && -n "$odb" ]]; then
    dump_db "$ohost" "$oport" "$ouser" "$opass" "$odb" "$work/opensips.sql"
    has_opensips=1
  fi

  # Capture portal env + full admin switch settings so a new host restores cleanly.
  if [[ -f "$ENV_FILE" ]]; then
    cp -a "$ENV_FILE" "$work/ownswitch.env"
  fi

  mkdir -p "$work/files"
  # /etc/ownswitch (settings, secrets, feature flags, SSL refs, backup schedule conf)
  if [[ -d /etc/ownswitch ]]; then
    tar -C / -cf "$work/files/etc-ownswitch.tar" etc/ownswitch 2>/dev/null || true
  fi
  # OpenSIPS runtime config (admin routing/media/failover changes live here after sync)
  if [[ -f /etc/opensips/opensips.cfg ]]; then
    mkdir -p "$work/files/opensips"
    cp -a /etc/opensips/opensips.cfg "$work/files/opensips/opensips.cfg"
    [[ -d /etc/opensips/opensips.cfg.d ]] && cp -a /etc/opensips/opensips.cfg.d "$work/files/opensips/" || true
  fi
  # Nginx portal vhost (domain / SSL paths)
  for ng in /etc/nginx/sites-available/ownswitch /etc/nginx/conf.d/ownswitch.conf; do
    if [[ -f "$ng" ]]; then
      mkdir -p "$work/files/nginx"
      cp -a "$ng" "$work/files/nginx/$(basename "$ng")"
    fi
  done
  # Backup timer schedule drop-in (System Tools → Cron)
  if [[ -f /etc/systemd/system/ownswitch-backup.timer.d/schedule.conf ]]; then
    mkdir -p "$work/files/systemd"
    cp -a /etc/systemd/system/ownswitch-backup.timer.d/schedule.conf "$work/files/systemd/ownswitch-backup.timer.schedule.conf"
  fi
  # RTPEngine + fail2ban snippets when present
  [[ -f /etc/rtpengine/rtpengine.conf ]] && mkdir -p "$work/files/rtpengine" && cp -a /etc/rtpengine/rtpengine.conf "$work/files/rtpengine/" || true
  [[ -f /etc/fail2ban/jail.d/ownswitch.conf ]] && mkdir -p "$work/files/fail2ban" && cp -a /etc/fail2ban/jail.d/ownswitch.conf "$work/files/fail2ban/" || true

  local has_files=0
  [[ -d "$work/files" ]] && [[ -n "$(find "$work/files" -type f 2>/dev/null | head -1)" ]] && has_files=1

  cat >"$work/manifest.json" <<EOF
{
  "created_at_utc": "$(date -u +%Y-%m-%dT%H:%M:%SZ)",
  "hostname": "$(hostname -f 2>/dev/null || hostname)",
  "portal_db": "$pdb",
  "opensips_db": "$([[ $has_opensips -eq 1 ]] && echo "$odb" || echo "")",
  "has_opensips": $has_opensips,
  "has_env": $([[ -f $work/ownswitch.env ]] && echo true || echo false),
  "has_admin_settings_files": $([[ $has_files -eq 1 ]] && echo true || echo false),
  "includes": ["portal.sql","opensips.sql","ownswitch.env","etc/ownswitch","opensips.cfg","nginx","systemd timers","rtpengine","fail2ban"],
  "format": 2
}
EOF

  tar -C "$work" -czf "$archive" .
  chown ownswitch:ownswitch "$archive"
  chmod 0640 "$archive"
  rm -rf "$work"

  # Keep last N days of dated archives (daily noon Asia/Karachi + manual).
  local keep_days="${OWNSWITCH_BACKUP_RETENTION_DAYS:-14}"
  find "$BACKUP_DIR" -maxdepth 1 -type f -name 'ownswitch-backup-*.tar.gz' -mtime +"${keep_days}" -delete 2>/dev/null || true

  # After a good dump, drop MySQL binlogs older than 1 day (PITR not used; reclaim disk).
  # MySQL also enforces binlog_expire_logs_seconds=86400; this makes reclaim immediate each day.
  local binlog_purge_msg=""
  if mysql -N -e "SET GLOBAL binlog_expire_logs_seconds=86400; PURGE BINARY LOGS BEFORE NOW() - INTERVAL 1 DAY;" >/dev/null 2>&1; then
    binlog_purge_msg=" Binlogs older than 1 day purged."
  else
    binlog_purge_msg=" (binlog purge skipped — mysql root socket unavailable)."
  fi

  local bytes
  bytes="$(stat -c %s "$archive" 2>/dev/null || wc -c <"$archive")"
  echo "ok=1"
  echo "file=$(basename "$archive")"
  echo "path=$archive"
  echo "bytes=$bytes"
  echo "message=Backup created: $(basename "$archive") (${bytes} bytes).${binlog_purge_msg}"
}

restore() {
  load_env
  mysql_bin
  ensure_dir

  local name="$ARG"
  if ! safe_name "$name"; then
    echo "ok=0"
    echo "message=Invalid backup filename."
    exit 1
  fi
  local archive="$BACKUP_DIR/$name"
  if [[ ! -f "$archive" ]]; then
    echo "ok=0"
    echo "message=Backup not found: $name"
    exit 1
  fi

  local work
  work="$(mktemp -d /tmp/ownswitch-restore.XXXXXX)"
  tar -C "$work" -xzf "$archive"

  local phost pport puser ppass
  phost="${DB_HOST:-127.0.0.1}"
  pport="${DB_PORT:-3306}"
  puser="${DB_USERNAME:-${DB_USER:-}}"
  ppass="${DB_PASSWORD:-}"
  if [[ -z "$puser" ]]; then
    echo "ok=0"
    echo "message=Portal DB credentials missing in $ENV_FILE"
    rm -rf "$work"
    exit 1
  fi
  if [[ ! -f "$work/portal.sql" ]]; then
    echo "ok=0"
    echo "message=Archive missing portal.sql"
    rm -rf "$work"
    exit 1
  fi
  restore_db "$phost" "$pport" "$puser" "$ppass" "$work/portal.sql"

  local ohost oport ouser opass
  ohost="${OPENSIPS_DB_HOST:-127.0.0.1}"
  oport="${OPENSIPS_DB_PORT:-3306}"
  ouser="${OPENSIPS_DB_USERNAME:-${OPENSIPS_DB_USER:-}}"
  opass="${OPENSIPS_DB_PASSWORD:-}"
  if [[ -f "$work/opensips.sql" && -n "$ouser" && -n "$opass" ]]; then
    restore_db "$ohost" "$oport" "$ouser" "$opass" "$work/opensips.sql"
  fi

  # Restore env only when present; keep current file as .bak first.
  if [[ -f "$work/ownswitch.env" ]]; then
    if [[ -f "$ENV_FILE" ]]; then
      cp -a "$ENV_FILE" "${ENV_FILE}.bak.$(date -u +%Y%m%d%H%M%S)"
    fi
    install -m 0640 -o root -g ownswitch "$work/ownswitch.env" "$ENV_FILE"
  fi

  # Restore admin settings files (format ≥2). Edit hostnames/IPs after restore if the host changed.
  if [[ -f "$work/files/etc-ownswitch.tar" ]]; then
    if [[ -d /etc/ownswitch ]]; then
      tar -C / -cf "/tmp/ownswitch-etc-bak.$(date -u +%Y%m%d%H%M%S).tar" etc/ownswitch 2>/dev/null || true
    fi
    tar -C / -xf "$work/files/etc-ownswitch.tar" 2>/dev/null || true
  fi
  if [[ -f "$work/files/opensips/opensips.cfg" ]]; then
    install -d -m 0755 /etc/opensips
    [[ -f /etc/opensips/opensips.cfg ]] && cp -a /etc/opensips/opensips.cfg "/etc/opensips/opensips.cfg.bak.$(date -u +%Y%m%d%H%M%S)" || true
    cp -a "$work/files/opensips/opensips.cfg" /etc/opensips/opensips.cfg
    if [[ -d "$work/files/opensips/opensips.cfg.d" ]]; then
      rm -rf /etc/opensips/opensips.cfg.d
      cp -a "$work/files/opensips/opensips.cfg.d" /etc/opensips/opensips.cfg.d
    fi
  fi
  if [[ -d "$work/files/nginx" ]]; then
    install -d -m 0755 /etc/nginx/sites-available /etc/nginx/conf.d
    [[ -f "$work/files/nginx/ownswitch" ]] && cp -a "$work/files/nginx/ownswitch" /etc/nginx/sites-available/ownswitch || true
    [[ -f "$work/files/nginx/ownswitch.conf" ]] && cp -a "$work/files/nginx/ownswitch.conf" /etc/nginx/conf.d/ownswitch.conf || true
  fi
  if [[ -f "$work/files/systemd/ownswitch-backup.timer.schedule.conf" ]]; then
    install -d -m 0755 /etc/systemd/system/ownswitch-backup.timer.d
    cp -a "$work/files/systemd/ownswitch-backup.timer.schedule.conf" /etc/systemd/system/ownswitch-backup.timer.d/schedule.conf
    systemctl daemon-reload >/dev/null 2>&1 || true
    systemctl restart ownswitch-backup.timer >/dev/null 2>&1 || true
  fi
  [[ -f "$work/files/rtpengine/rtpengine.conf" ]] && install -d -m 0755 /etc/rtpengine && cp -a "$work/files/rtpengine/rtpengine.conf" /etc/rtpengine/rtpengine.conf || true
  [[ -f "$work/files/fail2ban/ownswitch.conf" ]] && install -d -m 0755 /etc/fail2ban/jail.d && cp -a "$work/files/fail2ban/ownswitch.conf" /etc/fail2ban/jail.d/ownswitch.conf || true

  rm -rf "$work"
  echo "ok=1"
  echo "file=$name"
  echo "message=Restore completed from $name (DB + admin settings files). Verify host IPs in ownswitch.env, then reload php-fpm / OpenSIPS / nginx."
}

delete() {
  ensure_dir
  local name="$ARG"
  if ! safe_name "$name"; then
    echo "ok=0"
    echo "message=Invalid backup filename."
    exit 1
  fi
  local archive="$BACKUP_DIR/$name"
  if [[ ! -f "$archive" ]]; then
    echo "ok=0"
    echo "message=Backup not found: $name"
    exit 1
  fi
  rm -f "$archive"
  echo "ok=1"
  echo "file=$name"
  echo "message=Deleted $name."
}

case "$CMD" in
  status) status ;;
  create) create ;;
  restore)
    [[ -n "$ARG" ]] || { echo "ok=0"; echo "message=Usage: restore <file.tar.gz>"; exit 1; }
    restore
    ;;
  delete)
    [[ -n "$ARG" ]] || { echo "ok=0"; echo "message=Usage: delete <file.tar.gz>"; exit 1; }
    delete
    ;;
  *)
    echo "ok=0"
    echo "message=Unknown command: $CMD"
    exit 1
    ;;
esac
