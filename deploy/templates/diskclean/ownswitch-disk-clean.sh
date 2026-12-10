#!/usr/bin/env bash
# Portal Settings → Disk Clean. Safe reclaim only (journal, syslog, apt, old UI releases).
#   ownswitch-disk-clean status
#   ownswitch-disk-clean clean
set -uo pipefail
[[ "$(id -u)" -eq 0 ]] || { echo "message=Run as root"; exit 1; }

RELEASES_DIR="/opt/ownswitch/releases"
CURRENT_LINK="/opt/ownswitch/current"
KEEP_RELEASES=3
JOURNAL_MAX="500M"

bytes_of() {
  local p="$1"
  if [[ -e "$p" ]]; then
    du -sb "$p" 2>/dev/null | awk '{print $1}'
  else
    echo 0
  fi
}

human() {
  local b="${1:-0}"
  if command -v numfmt >/dev/null 2>&1; then
    numfmt --to=iec --suffix=B "$b" 2>/dev/null || echo "${b}B"
  else
    echo "${b}B"
  fi
}

root_df() {
  # used_bytes avail_bytes size_bytes use_percent
  df -B1 --output=used,avail,size,pcent / 2>/dev/null | awk 'NR==2 {gsub(/%/,"",$4); print $1,$2,$3,$4}'
}

journal_bytes() {
  # Prefer on-disk journal dir; fall back to journalctl text parse.
  local b
  b="$(bytes_of /var/log/journal)"
  if [[ "$b" -gt 0 ]]; then
    echo "$b"
    return 0
  fi
  journalctl --disk-usage 2>/dev/null | tr -d '\n' | grep -oE '[0-9]+(\.[0-9]+)?[KMGT]?B' | head -1 | \
    awk '
      {
        n=$0; u=toupper(substr(n,length(n),1)); v=substr(n,1,length(n)-1)+0;
        if (u=="B") print int(v);
        else if (u=="K") print int(v*1024);
        else if (u=="M") print int(v*1024*1024);
        else if (u=="G") print int(v*1024*1024*1024);
        else if (u=="T") print int(v*1024*1024*1024*1024);
        else print 0
      }' || echo 0
}

syslog_bytes() {
  local total=0 t
  for f in /var/log/syslog /var/log/syslog.1 /var/log/syslog.*.gz; do
    [[ -e "$f" ]] || continue
    t="$(bytes_of "$f")"
    total=$((total + t))
  done
  echo "$total"
}

apt_bytes() {
  bytes_of /var/cache/apt
}

releases_bytes() {
  bytes_of "$RELEASES_DIR"
}

releases_count() {
  find "$RELEASES_DIR" -mindepth 1 -maxdepth 1 -type d -name 'ui-*' 2>/dev/null | wc -l | tr -d ' '
}

current_release() {
  if [[ -L "$CURRENT_LINK" ]]; then
    basename "$(readlink -f "$CURRENT_LINK" 2>/dev/null || true)"
  else
    echo ""
  fi
}

emit_status() {
  local used avail size pct j s a r rc cur
  read -r used avail size pct <<<"$(root_df)"
  used="${used:-0}"; avail="${avail:-0}"; size="${size:-0}"; pct="${pct:-0}"
  j="$(journal_bytes)"
  s="$(syslog_bytes)"
  a="$(apt_bytes)"
  r="$(releases_bytes)"
  rc="$(releases_count)"
  cur="$(current_release)"

  # Rough estimate: journal down to 500M + syslog reclaim + apt + old releases beyond keep-3
  local journal_target=$((500 * 1024 * 1024))
  local journal_reclaim=0
  if [[ "$j" -gt "$journal_target" ]]; then
    journal_reclaim=$((j - journal_target))
  fi
  local release_reclaim=0
  if [[ "$rc" -gt "$KEEP_RELEASES" && "$r" -gt 0 ]]; then
    # approximate proportional reclaim
    release_reclaim=$(( r * (rc - KEEP_RELEASES) / rc ))
  fi
  local estimate=$((journal_reclaim + s + a + release_reclaim))

  echo "ok=1"
  echo "root_used_bytes=${used}"
  echo "root_avail_bytes=${avail}"
  echo "root_size_bytes=${size}"
  echo "root_use_percent=${pct}"
  echo "root_used_h=$(human "$used")"
  echo "root_avail_h=$(human "$avail")"
  echo "root_size_h=$(human "$size")"
  echo "journal_bytes=${j}"
  echo "journal_h=$(human "$j")"
  echo "syslog_bytes=${s}"
  echo "syslog_h=$(human "$s")"
  echo "apt_bytes=${a}"
  echo "apt_h=$(human "$a")"
  echo "releases_bytes=${r}"
  echo "releases_h=$(human "$r")"
  echo "releases_count=${rc}"
  echo "current_release=${cur}"
  echo "estimate_bytes=${estimate}"
  echo "estimate_h=$(human "$estimate")"
  echo "message=Safe reclaim targets: journald, syslog, apt cache, old portal releases (keep current + ${KEEP_RELEASES})."
}

cap_journald() {
  mkdir -p /etc/systemd/journald.conf.d
  cat >/etc/systemd/journald.conf.d/ownswitch-size.conf <<EOF
[Journal]
SystemMaxUse=${JOURNAL_MAX}
SystemMaxFileSize=100M
MaxRetentionSec=7day
EOF
  systemctl restart systemd-journald >/dev/null 2>&1 || true
}

clean_journal() {
  journalctl --vacuum-size="$JOURNAL_MAX" >/dev/null 2>&1 || true
  cap_journald
}

clean_syslog() {
  # Drop rotated / compressed copies, then truncate the active file (rsyslog keeps writing).
  rm -f /var/log/syslog.1 /var/log/syslog.[2-9] /var/log/syslog.[2-9].gz 2>/dev/null || true
  if [[ -f /var/log/syslog ]]; then
    truncate -s 0 /var/log/syslog 2>/dev/null || : >/var/log/syslog
  fi
}

clean_apt() {
  if command -v apt-get >/dev/null 2>&1; then
    apt-get clean >/dev/null 2>&1 || true
  fi
  rm -f /var/cache/apt/archives/*.deb /var/cache/apt/archives/partial/* 2>/dev/null || true
}

clean_releases() {
  [[ -d "$RELEASES_DIR" ]] || return 0
  local current=""
  current="$(readlink -f "$CURRENT_LINK" 2>/dev/null || true)"
  # Newest first by directory mtime
  mapfile -t dirs < <(find "$RELEASES_DIR" -mindepth 1 -maxdepth 1 -type d -name 'ui-*' -printf '%T@ %p\n' 2>/dev/null | sort -nr | awk '{print $2}')
  local kept=0
  local d
  for d in "${dirs[@]}"; do
    [[ -n "$d" ]] || continue
    if [[ -n "$current" && "$d" == "$current" ]]; then
      continue
    fi
    if [[ "$kept" -lt "$KEEP_RELEASES" ]]; then
      kept=$((kept + 1))
      continue
    fi
    rm -rf "$d" 2>/dev/null || true
  done
  # Never delete the live current target even if naming differs
  :
}

do_clean() {
  local before after freed
  read -r before _ _ _ <<<"$(root_df)"
  before="${before:-0}"

  clean_journal
  clean_syslog
  clean_apt
  clean_releases

  sync || true
  read -r after avail _ pct <<<"$(root_df)"
  after="${after:-0}"; avail="${avail:-0}"; pct="${pct:-0}"
  freed=$(( before > after ? before - after : 0 ))

  echo "ok=1"
  echo "freed_bytes=${freed}"
  echo "freed_h=$(human "$freed")"
  echo "root_used_bytes=${after}"
  echo "root_used_h=$(human "$after")"
  echo "root_avail_bytes=${avail}"
  echo "root_avail_h=$(human "$avail")"
  echo "root_use_percent=${pct}"
  echo "message=Safe disk clean finished. Freed $(human "$freed"). Root now $(human "$after") used / $(human "$avail") free (${pct}%)."
}

cmd="${1:-status}"
case "$cmd" in
  status) emit_status ;;
  clean) do_clean ;;
  *)
    echo "message=Unknown command (use status or clean)"
    exit 1
    ;;
esac
exit 0
