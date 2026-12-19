#!/usr/bin/env bash
# Ownswitch System Tools helper (Disk Clean + Cron schedule + binlog info).
# Installed as /usr/local/sbin/ownswitch-system-tools (root via sudoers).
# Usage:
#   ownswitch-system-tools status
#   ownswitch-system-tools disk-status
#   ownswitch-system-tools disk-clean
#   ownswitch-system-tools cron-list
#   ownswitch-system-tools cron-set-backup <HH:MM> [Asia/Karachi]
#   ownswitch-system-tools cron-set-report <minutes>
#   ownswitch-system-tools cron-set-db-retention <0|1> <acc_days> <legs_days> <HH:MM> [Timezone]
#   ownswitch-system-tools cron-set-dial-cache <0|1> <HH:MM> [Timezone]
#   ownswitch-system-tools cron-run-backup
#   ownswitch-system-tools cron-run-report
#   ownswitch-system-tools cron-run-db-retention
#   ownswitch-system-tools cron-run-dial-cache
#   ownswitch-system-tools binlog-status
#   ownswitch-system-tools binlog-prune
set -euo pipefail

CMD="${1:-status}"
ARG2="${2:-}"
ARG3="${3:-}"
ARG4="${4:-}"
ARG5="${5:-}"
ARG6="${6:-}"

BACKUP_DIR="${OWNSWITCH_BACKUP_DIR:-/var/lib/ownswitch/backups}"
LOG_DIR="${OWNSWITCH_LOG_DIR:-/var/log/ownswitch}"
REC_DIR="${OWNSWITCH_RECORDINGS_DIR:-/var/lib/ownswitch/recordings}"
TIMER_DROPIN_DIR="/etc/systemd/system/ownswitch-backup.timer.d"
TIMER_DROPIN="${TIMER_DROPIN_DIR}/schedule.conf"
REPORT_CONF="/etc/ownswitch/report-rollup.conf"
REPORT_CRON="/etc/cron.d/ownswitch-report-rollup"
DBRET_CONF="/etc/ownswitch/db-retention.conf"
DBRET_CRON="/etc/cron.d/ownswitch-db-retention"
DIALCACHE_CONF="/etc/ownswitch/dial-cache.conf"
DIALCACHE_CRON="/etc/cron.d/ownswitch-dial-cache"
PHP_BIN="/usr/bin/php"
APP_BIN="/opt/ownswitch/current/bin"

kv() { printf '%s=%s\n' "$1" "$2"; }

status() {
  kv helper 1
  kv ok 1
  kv message "System tools helper ready."
}

disk_status() {
  local root_line free_kb used_kb total_kb
  root_line="$(df -Pk / 2>/dev/null | awk 'NR==2 {print $2" "$3" "$4" "$5}')"
  total_kb="$(echo "$root_line" | awk '{print $1}')"
  used_kb="$(echo "$root_line" | awk '{print $2}')"
  free_kb="$(echo "$root_line" | awk '{print $3}')"
  local backups_bytes=0 logs_bytes=0 rec_bytes=0 tmp_bytes=0
  if [[ -d "$BACKUP_DIR" ]]; then
    backups_bytes="$(du -sb "$BACKUP_DIR" 2>/dev/null | awk '{print $1}')"
  fi
  if [[ -d "$LOG_DIR" ]]; then
    logs_bytes="$(du -sb "$LOG_DIR" 2>/dev/null | awk '{print $1}')"
  fi
  if [[ -d "$REC_DIR" ]]; then
    rec_bytes="$(du -sb "$REC_DIR" 2>/dev/null | awk '{print $1}')"
  fi
  tmp_bytes="$(du -sb /tmp/ownswitch* 2>/dev/null | awk '{s+=$1} END {print s+0}')"
  local journal_bytes=0
  journal_bytes="$(journalctl --disk-usage 2>/dev/null | grep -oE '[0-9.]+[KMGT]?' | head -1 || true)"
  kv helper 1
  kv disk_total_kb "${total_kb:-0}"
  kv disk_used_kb "${used_kb:-0}"
  kv disk_free_kb "${free_kb:-0}"
  kv backups_bytes "${backups_bytes:-0}"
  kv logs_bytes "${logs_bytes:-0}"
  kv recordings_bytes "${rec_bytes:-0}"
  kv tmp_bytes "${tmp_bytes:-0}"
  kv journal "${journal_bytes:-}"
  kv ok 1
  kv message "Disk status collected."
}

disk_clean() {
  # Temp Ownswitch work dirs older than 1 day
  find /tmp -maxdepth 1 -type d -name 'ownswitch-*' -mtime +0 -print0 2>/dev/null \
    | xargs -0 -r rm -rf -- || true
  find /tmp -maxdepth 1 -type f \( -name 'ownswitch-*' -o -name 'os_up_*' \) -mtime +0 -delete 2>/dev/null || true

  # Portal logs older than 14 days
  if [[ -d "$LOG_DIR" ]]; then
    find "$LOG_DIR" -type f -name '*.log*' -mtime +14 -delete 2>/dev/null || true
  fi

  # Keep last 14 backup archives; delete older by mtime
  if [[ -d "$BACKUP_DIR" ]]; then
    mapfile -t old_bak < <(find "$BACKUP_DIR" -maxdepth 1 -type f -name 'ownswitch-backup-*.tar.gz' -printf '%T@ %p\n' 2>/dev/null | sort -nr | awk 'NR>14 {print $2}')
    for f in "${old_bak[@]:-}"; do
      [[ -n "${f:-}" && -f "$f" ]] && rm -f -- "$f" || true
    done
  fi

  # Recordings older than retention (default 7 days) if directory exists
  local ret_days=7
  if [[ -f /etc/ownswitch/ownswitch.env ]]; then
    # shellcheck disable=SC1091
    ret_days="$(grep -E '^RECORDING_RETENTION_DAYS=' /etc/ownswitch/ownswitch.env 2>/dev/null | head -1 | cut -d= -f2- | tr -d '"' || true)"
  fi
  [[ "$ret_days" =~ ^[0-9]+$ ]] || ret_days=7
  if [[ -d "$REC_DIR" && "$ret_days" -gt 0 ]]; then
    find "$REC_DIR" -type f \( -name '*.wav' -o -name '*.mp3' -o -name '*.ogg' -o -name '*.bak' -o -name '*.tmp' -o -name '*.rebuild' -o -name '*.new' \) -mtime +"$ret_days" -delete 2>/dev/null || true
    # Sidecar leftovers from failed converts / debug rebuilds
    find "$REC_DIR" -type f \( -name '*.wav.*' -o -name '*.badmix.bak' \) -mtime +0 -delete 2>/dev/null || true
  fi
  # Raw rtpengine pcap/metadata spool — only needed until WAV convert; drop finished leftovers.
  local spool="${RTPENGINE_SPOOL_DIR:-/var/spool/rtpengine}"
  if [[ -d "$spool" ]]; then
    # Keep in-progress tmp briefly; purge closed pcaps/metadata older than 1 day (WAV already built or abandoned).
    find "$spool/pcaps" "$spool/metadata" -type f -mtime +1 -delete 2>/dev/null || true
    find "$spool/tmp" -type f -mtime +1 -delete 2>/dev/null || true
  fi

  journalctl --vacuum-time=7d --vacuum-size=500M >/dev/null 2>&1 || true
  apt-get clean >/dev/null 2>&1 || true

  # Keep MySQL binlogs to ~1 day (matches backup retention); drop older files.
  binlog_prune_quiet || true

  disk_status
  kv message "Disk cleanup finished."
}

report_interval_from_conf() {
  local mins=5
  if [[ -f "$REPORT_CONF" ]]; then
    mins="$(grep -E '^INTERVAL_MIN=' "$REPORT_CONF" 2>/dev/null | head -1 | cut -d= -f2- | tr -d '[:space:]' || true)"
  fi
  case "$mins" in
    5|10|15|60|120|360|720) echo "$mins" ;;
    *) echo 5 ;;
  esac
}

cron_expr_for_minutes() {
  case "$1" in
    5) echo '*/5 * * * *' ;;
    10) echo '*/10 * * * *' ;;
    15) echo '*/15 * * * *' ;;
    60) echo '0 * * * *' ;;
    120) echo '0 */2 * * *' ;;
    360) echo '0 */6 * * *' ;;
    720) echo '0 */12 * * *' ;;
    *) echo '*/5 * * * *' ;;
  esac
}

human_report_interval() {
  case "$1" in
    5) echo 'Every 5 minutes' ;;
    10) echo 'Every 10 minutes' ;;
    15) echo 'Every 15 minutes' ;;
    60) echo 'Every 60 minutes' ;;
    120) echo 'Every 2 hours' ;;
    360) echo 'Every 6 hours' ;;
    720) echo 'Every 12 hours' ;;
    *) echo "Every ${1} minutes" ;;
  esac
}

write_report_cron() {
  local mins="$1"
  local expr
  expr="$(cron_expr_for_minutes "$mins")"
  install -d -m 0755 /etc/ownswitch
  cat >"$REPORT_CONF" <<EOF
# Managed by Ownswitch System Tools → Cron
INTERVAL_MIN=${mins}
UPDATED_AT_UTC=$(date -u +%Y-%m-%dT%H:%M:%SZ)
EOF
  chmod 0644 "$REPORT_CONF"
  cat >"$REPORT_CRON" <<EOF
# Managed by Ownswitch System Tools → Cron (CDR → Reports rollup)
# $(human_report_interval "$mins")
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
# Match PHP-FPM: load installer DB credentials (CLI has no pool env[]).
${expr} ownswitch env OWNSWITCH_ENV_FILE=/etc/ownswitch/ownswitch.env ${PHP_BIN} ${APP_BIN}/rollup_reports.php >>/var/log/ownswitch/rollup.log 2>&1
EOF
  chmod 0644 "$REPORT_CRON"
}

cron_list() {
  kv helper 1
  # Backup timer
  local next="" last="" calendar="" tz="UTC"
  if systemctl list-timers ownswitch-backup.timer --no-pager >/dev/null 2>&1; then
    next="$(systemctl show ownswitch-backup.timer -p NextElapseUSecRealtime --value 2>/dev/null || true)"
    last="$(systemctl show ownswitch-backup.timer -p LastTriggerUSec --value 2>/dev/null || true)"
    calendar="$(systemctl show ownswitch-backup.timer -p TimersCalendar --value 2>/dev/null || true)"
  fi
  if [[ -f "$TIMER_DROPIN" ]]; then
    local line
    line="$(grep -E '^OnCalendar=' "$TIMER_DROPIN" | grep -v '^OnCalendar=$' | tail -1 | cut -d= -f2- || true)"
    [[ -n "$line" ]] && calendar="$line"
    tz="$(grep -E '^Timezone=' "$TIMER_DROPIN" | tail -1 | cut -d= -f2- || true)"
  elif [[ -f /etc/systemd/system/ownswitch-backup.timer ]]; then
    calendar="$(grep -E '^OnCalendar=' /etc/systemd/system/ownswitch-backup.timer | grep -v '^OnCalendar=$' | tail -1 | cut -d= -f2- || true)"
  elif [[ -f /lib/systemd/system/ownswitch-backup.timer ]]; then
    calendar="$(grep -E '^OnCalendar=' /lib/systemd/system/ownswitch-backup.timer | grep -v '^OnCalendar=$' | tail -1 | cut -d= -f2- || true)"
  fi
  if [[ -z "${tz:-}" || "$tz" == "UTC" ]]; then
    if [[ "$calendar" =~ ([A-Za-z]+/[A-Za-z_]+) ]]; then
      tz="${BASH_REMATCH[1]}"
    elif [[ "$calendar" =~ [[:space:]](UTC)$ ]]; then
      tz="UTC"
    else
      tz="${tz:-Asia/Karachi}"
    fi
  fi
  [[ -z "$tz" ]] && tz="Asia/Karachi"
  kv backup_timer_active "$(systemctl is-active ownswitch-backup.timer 2>/dev/null || echo unknown)"
  kv backup_timer_enabled "$(systemctl is-enabled ownswitch-backup.timer 2>/dev/null || echo unknown)"
  kv backup_on_calendar "${calendar:-}"
  kv backup_timezone "${tz:-UTC}"
  kv backup_next "${next:-}"
  kv backup_last "${last:-}"

  # Report rollup
  local report_mins
  report_mins="$(report_interval_from_conf)"
  # Bootstrap cron file if missing so Status shows active after Update
  if [[ ! -f "$REPORT_CRON" ]]; then
    write_report_cron "$report_mins" || true
  fi
  kv report_interval_min "$report_mins"
  kv report_schedule "$(human_report_interval "$report_mins")"
  kv report_cron_active "$([[ -f "$REPORT_CRON" ]] && echo active || echo missing)"
  local report_last="" report_mtime=""
  if [[ -f /var/log/ownswitch/rollup.log ]]; then
    report_last="$(tail -n 80 /var/log/ownswitch/rollup.log 2>/dev/null | grep -E 'CDR report summaries|report:rollup' | tail -1 || true)"
    report_mtime="$(stat -c %Y /var/log/ownswitch/rollup.log 2>/dev/null || true)"
  fi
  kv report_last_line "${report_last}"
  kv report_log_mtime "${report_mtime}"
  # Next */N wall-clock slot (UTC epoch)
  local now_epoch next_epoch
  now_epoch="$(date -u +%s)"
  next_epoch=$(( (now_epoch / (report_mins * 60) + 1) * report_mins * 60 ))
  kv report_next_epoch "${next_epoch}"
  kv report_next_utc "$(date -u -d "@${next_epoch}" '+%Y-%m-%d %H:%M:%S UTC' 2>/dev/null || true)"

  # DB retention (ACC / unlinked legs)
  local dbret_enabled="1" dbret_acc="3" dbret_legs="3" dbret_hm="03:30" dbret_tz="Asia/Karachi"
  if [[ -f "$DBRET_CONF" ]]; then
    dbret_enabled="$(grep -E '^ENABLED=' "$DBRET_CONF" | tail -1 | cut -d= -f2- || echo 1)"
    dbret_acc="$(grep -E '^ACC_DAYS=' "$DBRET_CONF" | tail -1 | cut -d= -f2- || echo 3)"
    dbret_legs="$(grep -E '^LEGS_DAYS=' "$DBRET_CONF" | tail -1 | cut -d= -f2- || echo 3)"
    dbret_hm="$(grep -E '^TIME_HM=' "$DBRET_CONF" | tail -1 | cut -d= -f2- || echo 03:30)"
    dbret_tz="$(grep -E '^TIMEZONE=' "$DBRET_CONF" | tail -1 | cut -d= -f2- || echo Asia/Karachi)"
  fi
  # Bootstrap cron when enabled and missing
  if [[ "$dbret_enabled" == "1" && ! -f "$DBRET_CRON" ]]; then
    write_db_retention_cron "$dbret_enabled" "$dbret_acc" "$dbret_legs" "$dbret_hm" "$dbret_tz" || true
  fi
  kv db_retention_enabled "${dbret_enabled}"
  kv db_retention_acc_days "${dbret_acc}"
  kv db_retention_legs_days "${dbret_legs}"
  kv db_retention_time_hm "${dbret_hm}"
  kv db_retention_timezone "${dbret_tz}"
  if [[ "$dbret_enabled" != "1" ]]; then
    kv db_retention_cron_active "disabled"
  elif [[ -f "$DBRET_CRON" ]]; then
    kv db_retention_cron_active "active"
  else
    kv db_retention_cron_active "missing"
  fi
  local dbret_last=""
  if [[ -f /var/log/ownswitch/db-retention.log ]]; then
    dbret_last="$(tail -n 40 /var/log/ownswitch/db-retention.log 2>/dev/null | grep -E 'DB retention purge' | tail -1 || true)"
  fi
  kv db_retention_last_line "${dbret_last}"

  # Dial cache clear + rebuild
  local dc_enabled="1" dc_hm="04:15" dc_tz="Asia/Karachi"
  if [[ -f "$DIALCACHE_CONF" ]]; then
    dc_enabled="$(grep -E '^ENABLED=' "$DIALCACHE_CONF" | tail -1 | cut -d= -f2- || echo 1)"
    dc_hm="$(grep -E '^TIME_HM=' "$DIALCACHE_CONF" | tail -1 | cut -d= -f2- || echo 04:15)"
    dc_tz="$(grep -E '^TIMEZONE=' "$DIALCACHE_CONF" | tail -1 | cut -d= -f2- || echo Asia/Karachi)"
  fi
  kv dial_cache_enabled "${dc_enabled}"
  kv dial_cache_time_hm "${dc_hm}"
  kv dial_cache_timezone "${dc_tz}"
  if [[ "$dc_enabled" != "1" ]]; then
    kv dial_cache_cron_active "disabled"
  elif [[ -f "$DIALCACHE_CRON" ]]; then
    kv dial_cache_cron_active "active"
  else
    kv dial_cache_cron_active "missing"
  fi
  local dc_last=""
  if [[ -f /var/log/ownswitch/dial-cache.log ]]; then
    dc_last="$(tail -n 20 /var/log/ownswitch/dial-cache.log 2>/dev/null | grep -E 'Dial cache' | tail -1 || true)"
  fi
  kv dial_cache_last_line "${dc_last}"

  # Scheduler + autotune
  kv scheduler_active "$(systemctl is-active ownswitch-scheduler.timer 2>/dev/null || echo unknown)"
  kv scheduler_next "$(systemctl show ownswitch-scheduler.timer -p NextElapseUSecRealtime --value 2>/dev/null || true)"
  kv autotune_active "$(systemctl is-active ownswitch-autotune.timer 2>/dev/null || echo unknown)"

  # cron.d snippets
  local cron_files=""
  for f in /etc/cron.d/ownswitch-*; do
    [[ -f "$f" ]] || continue
    cron_files="${cron_files}${cron_files:+,}$(basename "$f")"
  done
  kv cron_d_files "${cron_files}"

  kv ok 1
  kv message "Cron / timer status collected."
}

write_db_retention_cron() {
  local enabled="${1:-1}"
  local acc_days="${2:-3}"
  local legs_days="${3:-3}"
  local hm="${4:-03:30}"
  local tz="${5:-Asia/Karachi}"
  local hh mm
  hh="$(printf '%02d' "$(echo "$hm" | cut -d: -f1)")"
  mm="$(printf '%02d' "$(echo "$hm" | cut -d: -f2)")"
  install -d -m 0755 /etc/ownswitch /var/log/ownswitch
  cat >"$DBRET_CONF" <<EOF
# Managed by Ownswitch System Tools → Cron (DB retention)
ENABLED=${enabled}
ACC_DAYS=${acc_days}
LEGS_DAYS=${legs_days}
TIME_HM=${hh}:${mm}
TIMEZONE=${tz}
UPDATED_AT_UTC=$(date -u +%Y-%m-%dT%H:%M:%SZ)
EOF
  chmod 0644 "$DBRET_CONF"
  if [[ "$enabled" != "1" ]]; then
    rm -f "$DBRET_CRON"
    return 0
  fi
  cat >"$DBRET_CRON" <<EOF
# Managed by Ownswitch System Tools → Cron (DB retention: ACC/missed + unlinked legs)
# Daily at ${hh}:${mm} ${tz} — keep ACC ${acc_days}d, unlinked legs ${legs_days}d
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
CRON_TZ=${tz}
${mm} ${hh} * * * ownswitch env OWNSWITCH_ENV_FILE=/etc/ownswitch/ownswitch.env ${PHP_BIN} ${APP_BIN}/purge_db_retention.php >>/var/log/ownswitch/db-retention.log 2>&1
EOF
  chmod 0644 "$DBRET_CRON"
}

write_dial_cache_cron() {
  local enabled="$1"
  local hm="$2"
  local tz="$3"
  local hh mm
  hh="$(printf '%02d' "$(echo "$hm" | cut -d: -f1)")"
  mm="$(printf '%02d' "$(echo "$hm" | cut -d: -f2)")"
  install -d -m 0755 /etc/ownswitch /var/log/ownswitch
  cat >"$DIALCACHE_CONF" <<EOF
# Managed by Ownswitch System Tools → Cron
ENABLED=${enabled}
TIME_HM=${hh}:${mm}
TIMEZONE=${tz}
UPDATED_AT_UTC=$(date -u +%Y-%m-%dT%H:%M:%SZ)
EOF
  chmod 0644 "$DIALCACHE_CONF"
  if [[ "$enabled" != "1" ]]; then
    rm -f "$DIALCACHE_CRON"
    return 0
  fi
  cat >"$DIALCACHE_CRON" <<EOF
# Managed by Ownswitch System Tools → Cron (clear and rebuild dial cache)
# Daily at ${hh}:${mm} ${tz}
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
CRON_TZ=${tz}
${mm} ${hh} * * * ownswitch env OWNSWITCH_ENV_FILE=/etc/ownswitch/ownswitch.env ${PHP_BIN} ${APP_BIN}/dial_cache.php --clear --rebuild >>/var/log/ownswitch/dial-cache.log 2>&1
EOF
  chmod 0644 "$DIALCACHE_CRON"
}

cron_set_dial_cache() {
  local enabled="${ARG2:-1}"
  local hm="${ARG3:-04:15}"
  local tz="${ARG4:-Asia/Karachi}"
  case "$enabled" in
    0|1) ;;
    *)
      kv ok 0
      kv message "Invalid enabled flag. Use 0 or 1."
      exit 1
      ;;
  esac
  if [[ ! "$hm" =~ ^([01]?[0-9]|2[0-3]):([0-5][0-9])$ ]]; then
    kv ok 0
    kv message "Invalid time. Use HH:MM (24-hour)."
    exit 1
  fi
  if [[ ! -f "/usr/share/zoneinfo/$tz" && "$tz" != "UTC" ]]; then
    kv ok 0
    kv message "Unknown timezone: $tz"
    exit 1
  fi
  write_dial_cache_cron "$enabled" "$hm" "$tz"
  cron_list
  if [[ "$enabled" == "1" ]]; then
    kv message "Dial cache schedule saved: daily ${hm} ${tz}."
  else
    kv message "Dial cache daily rebuild disabled."
  fi
}

cron_run_dial_cache() {
  local script="${APP_BIN}/dial_cache.php"
  if [[ ! -f "$script" ]]; then
    kv ok 0
    kv message "dial_cache.php not found at $script"
    exit 1
  fi
  install -d -m 0755 /var/log/ownswitch
  local out
  if ! out="$(OWNSWITCH_ENV_FILE=/etc/ownswitch/ownswitch.env $PHP_BIN "$script" --clear --rebuild 2>&1)"; then
    kv ok 0
    kv message "Dial cache rebuild failed: $(echo "$out" | tr '\n' ' ' | cut -c1-300)"
    echo "$out" >>/var/log/ownswitch/dial-cache.log || true
    exit 1
  fi
  echo "$out" >>/var/log/ownswitch/dial-cache.log || true
  kv ok 1
  kv message "$(echo "$out" | tr '\n' ' ' | cut -c1-280)"
}

cron_set_backup() {
  local hm="$ARG2"
  local tz="${ARG3:-Asia/Karachi}"
  if [[ ! "$hm" =~ ^([01]?[0-9]|2[0-3]):([0-5][0-9])$ ]]; then
    kv ok 0
    kv message "Invalid time. Use HH:MM (24-hour)."
    exit 1
  fi
  local hh mm
  hh="$(printf '%02d' "$(echo "$hm" | cut -d: -f1)")"
  mm="$(printf '%02d' "$(echo "$hm" | cut -d: -f2)")"
  if [[ ! -f "/usr/share/zoneinfo/$tz" && "$tz" != "UTC" ]]; then
    kv ok 0
    kv message "Unknown timezone: $tz"
    exit 1
  fi
  install -d -m 0755 "$TIMER_DROPIN_DIR"
  cat >"$TIMER_DROPIN" <<EOF
# Managed by Ownswitch System Tools → Cron
[Timer]
OnCalendar=
OnCalendar=*-*-* ${hh}:${mm}:00 ${tz}
Persistent=true
EOF
  systemctl daemon-reload
  systemctl enable --now ownswitch-backup.timer >/dev/null 2>&1 || true
  systemctl restart ownswitch-backup.timer >/dev/null 2>&1 || true
  cron_list
  kv message "Backup schedule saved: every day at ${hh}:${mm} ${tz}."
}

cron_set_report() {
  local mins="${ARG2:-5}"
  case "$mins" in
    5|10|15|60|120|360|720) ;;
    *)
      kv ok 0
      kv message "Invalid interval. Use 5, 10, 15, 60, 120, 360, or 720 minutes."
      exit 1
      ;;
  esac
  write_report_cron "$mins"
  cron_list
  kv message "Report rollup schedule saved: $(human_report_interval "$mins")."
}

cron_set_db_retention() {
  local enabled="${ARG2:-1}"
  local acc_days="${ARG3:-3}"
  local legs_days="${ARG4:-3}"
  local hm="${ARG5:-03:30}"
  local tz="${ARG6:-Asia/Karachi}"
  case "$enabled" in
    0|1) ;;
    *)
      kv ok 0
      kv message "Invalid enabled flag. Use 0 or 1."
      exit 1
      ;;
  esac
  if [[ ! "$acc_days" =~ ^[0-9]+$ || "$acc_days" -lt 1 || "$acc_days" -gt 30 ]]; then
    kv ok 0
    kv message "ACC keep days must be 1–30."
    exit 1
  fi
  if [[ ! "$legs_days" =~ ^[0-9]+$ || "$legs_days" -lt 1 || "$legs_days" -gt 30 ]]; then
    kv ok 0
    kv message "Unlinked legs keep days must be 1–30."
    exit 1
  fi
  if [[ ! "$hm" =~ ^([01]?[0-9]|2[0-3]):([0-5][0-9])$ ]]; then
    kv ok 0
    kv message "Invalid time. Use HH:MM (24-hour)."
    exit 1
  fi
  if [[ ! -f "/usr/share/zoneinfo/$tz" && "$tz" != "UTC" ]]; then
    kv ok 0
    kv message "Unknown timezone: $tz"
    exit 1
  fi
  write_db_retention_cron "$enabled" "$acc_days" "$legs_days" "$hm" "$tz"
  cron_list
  if [[ "$enabled" == "1" ]]; then
    kv message "DB retention saved: daily ${hm} ${tz}; keep ACC ${acc_days}d, unlinked legs ${legs_days}d."
  else
    kv message "DB retention disabled (cron removed)."
  fi
}

cron_run_backup() {
  if [[ ! -x /usr/local/sbin/ownswitch-backup ]]; then
    kv ok 0
    kv message "Backup helper missing. Install via Settings → Update."
    exit 1
  fi
  # Stream helper kv lines, then mark run
  /usr/local/sbin/ownswitch-backup create
}

cron_run_report() {
  local script="${APP_BIN}/rollup_reports.php"
  if [[ ! -f "$script" ]]; then
    kv ok 0
    kv message "rollup_reports.php not found at $script"
    exit 1
  fi
  install -d -m 0755 /var/log/ownswitch
  local out
  # Same env file PHP-FPM uses — without it CLI falls back to MySQL root and fails (1698).
  if ! out="$(OWNSWITCH_ENV_FILE=/etc/ownswitch/ownswitch.env $PHP_BIN "$script" 2>&1)"; then
    kv ok 0
    kv message "Report rollup failed: $(echo "$out" | tr '\n' ' ' | cut -c1-300)"
    echo "$out" >>/var/log/ownswitch/rollup.log || true
    exit 1
  fi
  echo "$out" >>/var/log/ownswitch/rollup.log || true
  kv ok 1
  kv message "Report rollup finished. $(echo "$out" | tr '\n' ' ' | cut -c1-240)"
}

cron_run_db_retention() {
  local script="${APP_BIN}/purge_db_retention.php"
  if [[ ! -f "$script" ]]; then
    kv ok 0
    kv message "purge_db_retention.php not found at $script"
    exit 1
  fi
  install -d -m 0755 /var/log/ownswitch
  local out
  if ! out="$(OWNSWITCH_ENV_FILE=/etc/ownswitch/ownswitch.env $PHP_BIN "$script" --force 2>&1)"; then
    kv ok 0
    kv message "DB retention purge failed: $(echo "$out" | tr '\n' ' ' | cut -c1-300)"
    echo "$out" >>/var/log/ownswitch/db-retention.log || true
    exit 1
  fi
  echo "$out" >>/var/log/ownswitch/db-retention.log || true
  kv ok 1
  kv message "$(echo "$out" | tr '\n' ' ' | cut -c1-280)"
}

binlog_prune_quiet() {
  command -v mysql >/dev/null 2>&1 || return 0
  # Enforce ~1 day retention (same window as daily backup).
  mysql -e "SET GLOBAL binlog_expire_logs_seconds = 86400" >/dev/null 2>&1 || true
  mysql -e "PURGE BINARY LOGS BEFORE DATE_SUB(NOW(), INTERVAL 1 DAY)" >/dev/null 2>&1 || true
}

binlog_status() {
  kv helper 1
  local expire="" size="" files="" total_bytes="" oldest="" newest="" pruned="0" log_bin="OFF"
  if command -v mysql >/dev/null 2>&1; then
    log_bin="$(mysql -N -e "SHOW VARIABLES LIKE 'log_bin'" 2>/dev/null | awk '{print $2}' || true)"
    if [[ "${log_bin}" == "ON" ]]; then
      # Drop anything older than the 1-day retention before reporting.
      before="$(mysql -N -e 'SHOW BINARY LOGS' 2>/dev/null | wc -l | tr -d ' ' || true)"
      binlog_prune_quiet || true
      after="$(mysql -N -e 'SHOW BINARY LOGS' 2>/dev/null | wc -l | tr -d ' ' || true)"
      if [[ "${before:-0}" =~ ^[0-9]+$ && "${after:-0}" =~ ^[0-9]+$ && "$before" -gt "$after" ]]; then
        pruned="$((before - after))"
      fi
      expire="$(mysql -N -e "SHOW VARIABLES LIKE 'binlog_expire_logs_seconds'" 2>/dev/null | awk '{print $2}' || true)"
      size="$(mysql -N -e "SHOW VARIABLES LIKE 'max_binlog_size'" 2>/dev/null | awk '{print $2}' || true)"
      files="$(mysql -N -e 'SHOW BINARY LOGS' 2>/dev/null | wc -l | tr -d ' ' || true)"
      total_bytes="$(mysql -N -e 'SHOW BINARY LOGS' 2>/dev/null | awk '{s+=$2} END{print s+0}' || true)"
      oldest="$(mysql -N -e 'SHOW BINARY LOGS' 2>/dev/null | head -1 | awk '{print $1}' || true)"
      newest="$(mysql -N -e 'SHOW BINARY LOGS' 2>/dev/null | tail -1 | awk '{print $1}' || true)"
    fi
  fi
  kv log_bin "${log_bin:-OFF}"
  kv binlog_expire_seconds "${expire:-}"
  kv binlog_max_size "${size:-}"
  kv binlog_file_count "${files:-0}"
  kv binlog_total_bytes "${total_bytes:-0}"
  kv binlog_oldest "${oldest:-}"
  kv binlog_newest "${newest:-}"
  kv binlog_pruned "${pruned}"
  if [[ -n "$expire" && "$expire" =~ ^[0-9]+$ ]]; then
    kv binlog_expire_days "$(awk -v s="$expire" 'BEGIN{printf "%.1f", s/86400}')"
  else
    kv binlog_expire_days ""
  fi
  kv ok 1
  if [[ "${log_bin}" == "ON" ]]; then
    kv message "Binlog status collected (retention ~1 day; ${pruned} old file(s) pruned)."
  else
    kv message "Binary log disabled (skip-log-bin) — daily SQL backups are the recovery path."
  fi
}

binlog_prune() {
  binlog_prune_quiet
  binlog_status
  kv message "Binlog pruned to ~1 day retention."
}

case "$CMD" in
  status) status ;;
  disk-status) disk_status ;;
  disk-clean) disk_clean ;;
  cron-list) cron_list ;;
  cron-set-backup)
    [[ -n "$ARG2" ]] || { kv ok 0; kv message "Usage: cron-set-backup HH:MM [Timezone]"; exit 1; }
    cron_set_backup
    ;;
  cron-set-report)
    [[ -n "$ARG2" ]] || { kv ok 0; kv message "Usage: cron-set-report MINUTES"; exit 1; }
    cron_set_report
    ;;
  cron-set-db-retention)
    [[ -n "$ARG2" && -n "$ARG3" && -n "$ARG4" && -n "$ARG5" ]] || {
      kv ok 0
      kv message "Usage: cron-set-db-retention 0|1 ACC_DAYS LEGS_DAYS HH:MM [Timezone]"
      exit 1
    }
    cron_set_db_retention
    ;;
  cron-set-dial-cache)
    [[ -n "$ARG2" && -n "$ARG3" ]] || {
      kv ok 0
      kv message "Usage: cron-set-dial-cache 0|1 HH:MM [Timezone]"
      exit 1
    }
    cron_set_dial_cache
    ;;
  cron-run-backup) cron_run_backup ;;
  cron-run-report) cron_run_report ;;
  cron-run-db-retention) cron_run_db_retention ;;
  cron-run-dial-cache) cron_run_dial_cache ;;
  binlog-status) binlog_status ;;
  binlog-prune) binlog_prune ;;
  *)
    kv ok 0
    kv message "Unknown command: $CMD"
    exit 1
    ;;
esac
