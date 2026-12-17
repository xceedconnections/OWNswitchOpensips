#!/usr/bin/env bash
# Temporary SIP IP DROP for ASR cool-down (before UFW chains → OpenSIPS never sees INVITEs).
# Uses iptables/ip6tables INSERT on INPUT (UFW "insert deny" is unreliable with peer ALLOW rules).
# Supports one or many IPs per SIP username (comma-separated).
#
# Usage:
#   ownswitch-asr-fw block <username> <ip>[,ip2,...]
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

# Split comma/space list → validated unique IPs on stdout (one per line).
parse_ips() {
  local raw="${1:-}" part ip
  local -A seen=()
  IFS=',' read -ra parts <<< "${raw// /}"
  for part in "${parts[@]}"; do
    part="${part// /}"
    [[ -n "$part" ]] || continue
    ip="$(safe_ip "$part")"
    [[ -z "${seen[$ip]+x}" ]] || continue
    seen[$ip]=1
    echo "$ip"
  done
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

ipt_add_drop_one() {
  local user="$1" ip="$2"
  local comment="ownswitch-asr:${user}"
  local bin proto
  bin="$(ipt_bin "$ip")"
  for proto in udp tcp; do
    "$bin" -I INPUT 1 -s "$ip" -p "$proto" --dport "$SIP_LISTEN" \
      -m comment --comment "$comment" -j DROP
  done
}

ipt_remove_user() {
  local user="$1"
  local comment="ownswitch-asr:${user}"
  ipt_delete_comment "$comment" iptables
  ipt_delete_comment "$comment" ip6tables
}

cmd_block() {
  local user ips_csv ip first=""
  local -a ips=()
  user="$(safe_user "${1:-}")"
  mapfile -t ips < <(parse_ips "${2:-}")
  [[ ${#ips[@]} -gt 0 ]] || die "invalid ip"
  ipt_remove_user "$user"
  for ip in "${ips[@]}"; do
    ipt_add_drop_one "$user" "$ip"
    [[ -n "$first" ]] || first="$ip"
  done
  ips_csv="$(IFS=','; echo "${ips[*]}")"
  cat >"$(state_file "$user")" <<EOF
USER=${user}
IP=${first}
IPS=${ips_csv}
PORT=${SIP_LISTEN}
EOF
  chmod 0640 "$(state_file "$user")" 2>/dev/null || true
  echo "OK blocked user=${user} ip=${ips_csv} backend=iptables"
}

cmd_unblock() {
  local user f ips_csv
  user="$(safe_user "${1:-}")"
  f="$(state_file "$user")"
  ips_csv=""
  if [[ -f "$f" ]]; then
    # shellcheck disable=SC1090
    source "$f"
    ips_csv="${IPS:-${IP:-}}"
  fi
  ipt_remove_user "$user"
  rm -f "$f" 2>/dev/null || true
  echo "OK unblocked user=${user} ip=${ips_csv:-} backend=iptables"
}

cmd_unblock_ip() {
  local ip f user ips_csv keep_csv=""
  local -a keep=()
  ip="$(safe_ip "${1:-}")"
  for f in "$STATE_DIR"/*.env; do
    [[ -f "$f" ]] || continue
    # shellcheck disable=SC1090
    source "$f"
    user="${USER:-}"
    ips_csv="${IPS:-${IP:-}}"
    [[ -n "$user" && -n "$ips_csv" ]] || continue
    keep=()
    keep_csv=""
    while IFS= read -r one; do
      [[ -n "$one" ]] || continue
      if [[ "$one" == "$ip" ]]; then
        continue
      fi
      keep+=("$one")
    done < <(parse_ips "$ips_csv" || true)
    if [[ ${#keep[@]} -eq 0 ]]; then
      ipt_remove_user "$user"
      rm -f "$f" 2>/dev/null || true
    else
      # Rebuild rules without this IP.
      ipt_remove_user "$user"
      for one in "${keep[@]}"; do
        ipt_add_drop_one "$user" "$one"
      done
      keep_csv="$(IFS=','; echo "${keep[*]}")"
      cat >"$f" <<EOF
USER=${user}
IP=${keep[0]}
IPS=${keep_csv}
PORT=${SIP_LISTEN}
EOF
      chmod 0640 "$f" 2>/dev/null || true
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
    echo "user=${USER:-} ip=${IPS:-${IP:-}} port=${PORT:-$SIP_LISTEN}"
  done
  echo "OK backend=iptables"
}

cmd_reapply() {
  local f user ips_csv ip
  for f in "$STATE_DIR"/*.env; do
    [[ -f "$f" ]] || continue
    # shellcheck disable=SC1090
    source "$f"
    user="${USER:-}"
    ips_csv="${IPS:-${IP:-}}"
    [[ -n "$user" && -n "$ips_csv" ]] || continue
    ipt_remove_user "$user"
    while IFS= read -r ip; do
      [[ -n "$ip" ]] || continue
      ipt_add_drop_one "$user" "$ip"
      echo "reapplied user=${user} ip=${ip}"
    done < <(parse_ips "$ips_csv")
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
