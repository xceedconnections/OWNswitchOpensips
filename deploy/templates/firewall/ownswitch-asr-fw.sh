#!/usr/bin/env bash
# Temporary SIP IP denies for ASR cool-down (drop INVITE flood before OpenSIPS).
# Usage:
#   ownswitch-asr-fw block <username> <ip>
#   ownswitch-asr-fw unblock <username>
#   ownswitch-asr-fw unblock-ip <ip>
#   ownswitch-asr-fw list
set -euo pipefail

STATE_DIR=/var/lib/ownswitch/asr-fw
SIP_LISTEN="${SIP_PORT:-5060}"

die() { echo "ERR:$1" >&2; exit 1; }

safe_user() {
  local u="${1:-}"
  [[ "$u" =~ ^[A-Za-z0-9._-]{1,64}$ ]] || die "invalid username"
  echo "$u"
}

safe_ip() {
  local ip="${1:-}"
  [[ "$ip" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || [[ "$ip" =~ ^[0-9a-fA-F:]+$ ]] || die "invalid ip"
  echo "$ip"
}

mkdir -p "$STATE_DIR"
chmod 0750 "$STATE_DIR" 2>/dev/null || true

state_file() { echo "$STATE_DIR/$(safe_user "$1").env"; }

backend() {
  if command -v firewall-cmd >/dev/null 2>&1 && systemctl is-active --quiet firewalld 2>/dev/null; then
    echo firewalld
  elif command -v ufw >/dev/null 2>&1; then
    echo ufw
  else
    echo none
  fi
}

ufw_delete_comment() {
  local comment="$1"
  local nums n
  mapfile -t nums < <(ufw status numbered 2>/dev/null | grep -F "$comment" | sed -n 's/^\[\s*\([0-9]\+\)\].*/\1/p' | sort -rn || true)
  for n in "${nums[@]:-}"; do
    [[ -n "$n" ]] || continue
    yes | ufw delete "$n" >/dev/null 2>&1 || true
  done
}

fw_drop_rule() {
  local ip="$1" port="$2" proto="$3"
  local rule fam
  if [[ "$ip" == *:* ]]; then fam=ipv6; else fam=ipv4; fi
  rule="rule family=\"${fam}\" source address=\"${ip}\" port port=\"${port}\" protocol=\"${proto}\" drop"
  firewall-cmd --permanent --remove-rich-rule="${rule}" >/dev/null 2>&1 || true
}

fw_add_drop() {
  local ip="$1" port="$2" proto="$3"
  local rule fam
  if [[ "$ip" == *:* ]]; then fam=ipv6; else fam=ipv4; fi
  rule="rule family=\"${fam}\" source address=\"${ip}\" port port=\"${port}\" protocol=\"${proto}\" drop"
  firewall-cmd --permanent --add-rich-rule="${rule}" >/dev/null 2>&1 || true
}

block_ufw() {
  local user="$1" ip="$2"
  local comment="ownswitch-asr:${user}"
  ufw_delete_comment "$comment"
  # Insert at top so DENY wins over peer/world ALLOW.
  ufw insert 1 deny from "$ip" to any port "$SIP_LISTEN" proto udp comment "$comment" >/dev/null
  ufw insert 1 deny from "$ip" to any port "$SIP_LISTEN" proto tcp comment "$comment" >/dev/null
}

unblock_ufw_user() {
  local user="$1"
  ufw_delete_comment "ownswitch-asr:${user}"
}

block_fw() {
  local user="$1" ip="$2"
  fw_drop_rule "$ip" "$SIP_LISTEN" udp
  fw_drop_rule "$ip" "$SIP_LISTEN" tcp
  fw_add_drop "$ip" "$SIP_LISTEN" udp
  fw_add_drop "$ip" "$SIP_LISTEN" tcp
  firewall-cmd --reload >/dev/null 2>&1 || true
}

unblock_fw_ip() {
  local ip="$1"
  fw_drop_rule "$ip" "$SIP_LISTEN" udp
  fw_drop_rule "$ip" "$SIP_LISTEN" tcp
  firewall-cmd --reload >/dev/null 2>&1 || true
}

cmd_block() {
  local user ip be
  user="$(safe_user "${1:-}")"
  ip="$(safe_ip "${2:-}")"
  be="$(backend)"
  case "$be" in
    ufw) block_ufw "$user" "$ip" ;;
    firewalld) block_fw "$user" "$ip" ;;
    *) die "no firewall backend" ;;
  esac
  cat >"$(state_file "$user")" <<EOF
USER=${user}
IP=${ip}
PORT=${SIP_LISTEN}
EOF
  chmod 0640 "$(state_file "$user")" 2>/dev/null || true
  echo "OK blocked user=${user} ip=${ip} backend=${be}"
}

cmd_unblock() {
  local user ip be f
  user="$(safe_user "${1:-}")"
  be="$(backend)"
  f="$(state_file "$user")"
  ip=""
  if [[ -f "$f" ]]; then
    # shellcheck disable=SC1090
    source "$f"
    ip="${IP:-}"
  fi
  case "$be" in
    ufw) unblock_ufw_user "$user" ;;
    firewalld)
      if [[ -n "${ip:-}" ]]; then unblock_fw_ip "$ip"; fi
      ;;
    *) die "no firewall backend" ;;
  esac
  rm -f "$f" 2>/dev/null || true
  echo "OK unblocked user=${user} ip=${ip:-} backend=${be}"
}

cmd_unblock_ip() {
  local ip be
  ip="$(safe_ip "${1:-}")"
  be="$(backend)"
  case "$be" in
    ufw)
      # Remove any asr comments that match this IP in the rule line.
      local nums n
      mapfile -t nums < <(ufw status numbered 2>/dev/null | grep -F "$ip" | grep -F 'ownswitch-asr:' | sed -n 's/^\[\s*\([0-9]\+\)\].*/\1/p' | sort -rn || true)
      for n in "${nums[@]:-}"; do
        [[ -n "$n" ]] || continue
        yes | ufw delete "$n" >/dev/null 2>&1 || true
      done
      ;;
    firewalld) unblock_fw_ip "$ip" ;;
    *) die "no firewall backend" ;;
  esac
  # Clear state files pointing at this IP.
  local f
  for f in "$STATE_DIR"/*.env; do
    [[ -f "$f" ]] || continue
    # shellcheck disable=SC1090
    source "$f"
    if [[ "${IP:-}" == "$ip" ]]; then
      rm -f "$f" 2>/dev/null || true
    fi
  done
  echo "OK unblocked ip=${ip} backend=${be}"
}

cmd_list() {
  local f
  for f in "$STATE_DIR"/*.env; do
    [[ -f "$f" ]] || continue
    # shellcheck disable=SC1090
    source "$f"
    echo "user=${USER:-} ip=${IP:-} port=${PORT:-$SIP_LISTEN}"
  done
  echo "OK backend=$(backend)"
}

case "${1:-}" in
  block) shift; cmd_block "${1:-}" "${2:-}" ;;
  unblock) shift; cmd_unblock "${1:-}" ;;
  unblock-ip) shift; cmd_unblock_ip "${1:-}" ;;
  list) cmd_list ;;
  *)
    echo "usage: ownswitch-asr-fw block|unblock|unblock-ip|list ..." >&2
    exit 2
    ;;
esac
