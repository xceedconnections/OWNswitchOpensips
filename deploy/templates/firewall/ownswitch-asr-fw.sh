#!/usr/bin/env bash
# Temporary SIP IP DROP for ASR cool-down (before UFW chains → OpenSIPS never sees INVITEs).
# Uses iptables/ip6tables INSERT on INPUT (UFW "insert deny" is unreliable with peer ALLOW rules).
#
# Usage:
#   ownswitch-asr-fw block <username> <ip>
#   ownswitch-asr-fw unblock <username>
#   ownswitch-asr-fw unblock-ip <ip>
#   ownswitch-asr-fw list
#   ownswitch-asr-fw reapply   # re-insert DROPs from state files (after ufw reload)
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

is_v6() { [[ "${1:-}" == *:* ]]; }

ipt_bin() {
  if is_v6 "$1"; then echo ip6tables; else echo iptables; fi
}

# Remove any existing DROP rules for this comment (idempotent).
ipt_delete_comment() {
  local comment="$1" bin="${2:-iptables}"
  local spec
  while true; do
    spec="$("$bin" -S INPUT 2>/dev/null | grep -F "comment \"${comment}\"" | head -1 || true)"
    [[ -n "$spec" ]] || break
    # shellcheck disable=SC2086
    eval "$bin -D ${spec#-A }" >/dev/null 2>&1 || break
  done
}

ipt_add_drop() {
  local user="$1" ip="$2"
  local comment="ownswitch-asr:${user}"
  local bin proto
  bin="$(ipt_bin "$ip")"
  ipt_delete_comment "$comment" "$bin"
  for proto in udp tcp; do
    "$bin" -I INPUT 1 -s "$ip" -p "$proto" --dport "$SIP_LISTEN" \
      -m comment --comment "$comment" -j DROP
  done
}

ipt_remove_user() {
  local user="$1" ip="${2:-}"
  local comment="ownswitch-asr:${user}"
  ipt_delete_comment "$comment" iptables
  ipt_delete_comment "$comment" ip6tables
  if [[ -n "$ip" ]]; then
    local bin
    bin="$(ipt_bin "$ip")"
    "$bin" -D INPUT -s "$ip" -p udp --dport "$SIP_LISTEN" -m comment --comment "$comment" -j DROP >/dev/null 2>&1 || true
    "$bin" -D INPUT -s "$ip" -p tcp --dport "$SIP_LISTEN" -m comment --comment "$comment" -j DROP >/dev/null 2>&1 || true
  fi
}

cmd_block() {
  local user ip
  user="$(safe_user "${1:-}")"
  ip="$(safe_ip "${2:-}")"
  ipt_add_drop "$user" "$ip"
  cat >"$(state_file "$user")" <<EOF
USER=${user}
IP=${ip}
PORT=${SIP_LISTEN}
EOF
  chmod 0640 "$(state_file "$user")" 2>/dev/null || true
  echo "OK blocked user=${user} ip=${ip} backend=iptables"
}

cmd_unblock() {
  local user ip f
  user="$(safe_user "${1:-}")"
  f="$(state_file "$user")"
  ip=""
  if [[ -f "$f" ]]; then
    # shellcheck disable=SC1090
    source "$f"
    ip="${IP:-}"
  fi
  ipt_remove_user "$user" "$ip"
  rm -f "$f" 2>/dev/null || true
  echo "OK unblocked user=${user} ip=${ip:-} backend=iptables"
}

cmd_unblock_ip() {
  local ip f user
  ip="$(safe_ip "${1:-}")"
  for f in "$STATE_DIR"/*.env; do
    [[ -f "$f" ]] || continue
    # shellcheck disable=SC1090
    source "$f"
    if [[ "${IP:-}" == "$ip" ]]; then
      user="${USER:-}"
      if [[ -n "$user" ]]; then
        ipt_remove_user "$user" "$ip"
        rm -f "$f" 2>/dev/null || true
      fi
    fi
  done
  # Also sweep any leftover comments mentioning this IP (best-effort).
  local line
  while read -r line; do
    [[ -n "$line" ]] || continue
    eval "iptables -D ${line#-A }" >/dev/null 2>&1 || true
  done < <(iptables -S INPUT 2>/dev/null | grep -F "$ip" | grep -F 'ownswitch-asr:' || true)
  echo "OK unblocked ip=${ip} backend=iptables"
}

cmd_list() {
  local f
  for f in "$STATE_DIR"/*.env; do
    [[ -f "$f" ]] || continue
    # shellcheck disable=SC1090
    source "$f"
    echo "user=${USER:-} ip=${IP:-} port=${PORT:-$SIP_LISTEN}"
  done
  echo "OK backend=iptables"
}

cmd_reapply() {
  local f user ip
  for f in "$STATE_DIR"/*.env; do
    [[ -f "$f" ]] || continue
    # shellcheck disable=SC1090
    source "$f"
    user="${USER:-}"
    ip="${IP:-}"
    [[ -n "$user" && -n "$ip" ]] || continue
    ipt_add_drop "$user" "$ip"
    echo "reapplied user=${user} ip=${ip}"
  done
  echo "OK reapply done"
}

case "${1:-}" in
  block) shift; cmd_block "${1:-}" "${2:-}" ;;
  unblock) shift; cmd_unblock "${1:-}" ;;
  unblock-ip) shift; cmd_unblock_ip "${1:-}" ;;
  list) cmd_list ;;
  reapply) cmd_reapply ;;
  *)
    echo "usage: ownswitch-asr-fw block|unblock|unblock-ip|list|reapply ..." >&2
    exit 2
    ;;
esac
