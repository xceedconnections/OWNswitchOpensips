#!/usr/bin/env bash
# =============================================================================
# Ownswitch — one-command installer for a NEW Hetzner Cloud (or any) Ubuntu
# Server 24.04 LTS (amd64) host.
#
# This script installs EVERYTHING for a working VoIP billing switch:
#   MySQL 8.4 · Redis · CGRateS · RTPengine · OpenSIPS 3.6 (SIP edge)
#   PHP 8.3-FPM · Nginx · portal · workers · firewall
#
# Usage (on a clean Ubuntu 24.04 server as root):
#
#   # Interactive (asks domain, email, hostname, optional admin) — preferred:
#   curl -fsSL https://raw.githubusercontent.com/xceedconnections/OWNswitchOpensips/main/install-server.sh \
#     | sudo bash
#
#   # Or non-interactive with flags:
#   curl -fsSL https://raw.githubusercontent.com/xceedconnections/OWNswitchOpensips/main/install-server.sh \
#     | sudo bash -s -- --domain voip.example.com --email ops@example.com \
#         --hostname voip1 --admin-email admin@example.com --password 'ChooseALongPassword1!'
#
# Or after cloning:
#
#   sudo bash install-server.sh
#
# Options:
#   --domain FQDN          Portal / SIP realm / webphone host (A/AAAA → this server)
#   --email EMAIL          Contact + Let's Encrypt email
#   --hostname NAME        OS hostname shown on the dashboard
#   --admin-email EMAIL    Optional platform admin (role=admin); omit to create later
#   --password PASS        Platform admin password (min 12); required with --admin-email
#   --repo URL             Git clone URL (default: xceedconnections/OWNswitchOpensips)
#   --branch BRANCH        Git branch (default: main)
#   --no-letsencrypt       Self-signed TLS only
#   --sip-allow CIDRS      Comma-separated CIDRs allowed to reach SIP (optional)
#   --force                Override soft hardware checks
#   -y | --yes             Non-interactive (require --domain; no TTY prompts)
#   -h | --help
#
# Default vendor super-admin (always seeded by migrate):
#   username: xceedconnections
#   password: Openaccount@123.   (trailing period included)
#
# Environment overrides (same names as deploy/install.sh) are also accepted.
# =============================================================================
set -Eeuo pipefail

REPO_URL="${OWNSWITCH_REPO_URL:-https://github.com/xceedconnections/OWNswitchOpensips.git}"
BRANCH="${OWNSWITCH_BRANCH:-main}"
SRC_DIR="${OWNSWITCH_SRC_DIR:-/opt/ownswitch-src}"
DOMAIN="${OWNSWITCH_DOMAIN:-}"
CONTACT_EMAIL="${OWNSWITCH_CONTACT_EMAIL:-${LETSENCRYPT_EMAIL:-}}"
HOSTNAME_REQ="${OWNSWITCH_HOSTNAME:-}"
ADMIN_EMAIL="${OWNSWITCH_ADMIN_EMAIL:-}"
ADMIN_PASS="${OWN_SWITCH_ADMIN_PASS:-${OWNSWITCH_ADMIN_PASS:-}}"
CREATE_ADMIN="${OWNSWITCH_CREATE_ADMIN:-}"
LETSENCRYPT=1
SIP_ALLOW_CIDRS="${SIP_ALLOW_CIDRS:-}"
FORCE="${FORCE:-0}"
ASSUME_YES=0

RED=$'\033[31m'; GRN=$'\033[32m'; YLW=$'\033[33m'; CYN=$'\033[36m'; BLD=$'\033[1m'; RST=$'\033[0m'
log()  { printf '%s[%s]%s %s\n' "$CYN" "$(date -u +%H:%M:%S)" "$RST" "$*"; }
ok()   { printf '%s[ OK ]%s %s\n' "$GRN" "$RST" "$*"; }
warn() { printf '%s[WARN]%s %s\n' "$YLW" "$RST" "$*"; }
die()  { printf '%s[FAIL]%s %s\n' "$RED" "$RST" "$*" >&2; exit 1; }

usage() { sed -n '2,55p' "$0" | sed 's/^# \{0,1\}//'; }

# Read from operator TTY even when stdin is the curl pipe.
read_tty() {
  local __var="$1" __prompt="$2" __def="${3:-}" __ans=""
  if [[ -r /dev/tty ]]; then
    if [[ -n "$__def" ]]; then
      read -r -p "${__prompt} [${__def}]: " __ans </dev/tty || true
    else
      read -r -p "${__prompt}: " __ans </dev/tty || true
    fi
  elif [[ -t 0 ]]; then
    if [[ -n "$__def" ]]; then
      read -r -p "${__prompt} [${__def}]: " __ans || true
    else
      read -r -p "${__prompt}: " __ans || true
    fi
  else
    __ans="$__def"
  fi
  printf -v "$__var" '%s' "${__ans:-$__def}"
}

read_tty_secret() {
  local __var="$1" __prompt="$2" __ans=""
  if [[ -r /dev/tty ]]; then
    read -r -s -p "${__prompt}: " __ans </dev/tty || true
    echo >/dev/tty
  elif [[ -t 0 ]]; then
    read -r -s -p "${__prompt}: " __ans || true
    echo
  fi
  printf -v "$__var" '%s' "$__ans"
}

while (($#)); do
  case "$1" in
    --domain) DOMAIN="$2"; shift 2 ;;
    --email) CONTACT_EMAIL="$2"; shift 2 ;;
    --hostname) HOSTNAME_REQ="$2"; shift 2 ;;
    --admin-email) ADMIN_EMAIL="$2"; CREATE_ADMIN=1; shift 2 ;;
    --password) ADMIN_PASS="$2"; shift 2 ;;
    --repo) REPO_URL="$2"; shift 2 ;;
    --branch) BRANCH="$2"; shift 2 ;;
    --no-freeswitch) shift ;; # ignored (OpenSIPS-only build)
    --no-letsencrypt) LETSENCRYPT=0; shift ;;
    --sip-allow) SIP_ALLOW_CIDRS="$2"; shift 2 ;;
    --force) FORCE=1; shift ;;
    -y|--yes) ASSUME_YES=1; shift ;;
    -h|--help) usage; exit 0 ;;
    *) die "Unknown option: $1 (see --help)" ;;
  esac
done

# Piped curl|bash without -y: still allow TTY prompts via /dev/tty
if [[ ! -t 0 && "$ASSUME_YES" != "1" && ! -r /dev/tty ]]; then
  ASSUME_YES=1
fi

[[ "$(id -u)" -eq 0 ]] || die "Run as root (sudo)."

# --- OS gate -----------------------------------------------------------------
. /etc/os-release 2>/dev/null || die "Cannot read /etc/os-release"
[[ "${ID:-}" == "ubuntu" && "${VERSION_ID:-}" == "24.04" ]] \
  || die "Ubuntu Server 24.04 LTS (amd64) required (got ${PRETTY_NAME:-unknown})"
[[ "$(uname -m)" == "x86_64" ]] || die "amd64/x86_64 required (ARM not supported)"

# --- Interactive prompts (fresh install) ------------------------------------
if [[ "$ASSUME_YES" != "1" ]]; then
  echo
  echo "${BLD}=== Ownswitch fresh install ===${RST}"
  echo "Domain = portal HTTPS + SIP realm + webphone (WSS)."
  echo "Hostname = OS name on the dashboard."
  echo "Vendor super-admin is always: ${BLD}xceedconnections${RST} / ${BLD}Openaccount@123.${RST}"
  echo

  if [[ -z "$DOMAIN" || "$DOMAIN" != *.* ]]; then
    while :; do
      read_tty DOMAIN "Domain (FQDN, e.g. voip.example.com)" "$DOMAIN"
      [[ "$DOMAIN" == *.* && "$DOMAIN" != *" "* ]] && break
      echo "Enter a valid FQDN (must contain a dot)."
    done
  fi

  if [[ -z "$CONTACT_EMAIL" ]]; then
    while :; do
      read_tty CONTACT_EMAIL "Contact / Let's Encrypt email" ""
      [[ "$CONTACT_EMAIL" == *@*.* ]] && break
      echo "Enter a valid email address."
    done
  fi

  if [[ -z "$HOSTNAME_REQ" ]]; then
    def_hn="${DOMAIN%%.*}"
    [[ -n "$def_hn" ]] || def_hn="$(hostname -s 2>/dev/null || echo ownswitch)"
    read_tty HOSTNAME_REQ "Host name (dashboard)" "$def_hn"
  fi

  if [[ -z "$CREATE_ADMIN" ]]; then
    read_tty _create "Create a platform admin account now? (y/N)" "N"
    if [[ "${_create,,}" =~ ^y ]]; then
      CREATE_ADMIN=1
      while :; do
        read_tty ADMIN_EMAIL "Admin email" "${ADMIN_EMAIL}"
        [[ "$ADMIN_EMAIL" == *@*.* ]] && break
        echo "Enter a valid admin email."
      done
      if [[ -z "$ADMIN_PASS" ]]; then
        while :; do
          read_tty_secret _p1 "Admin password (min 12 chars)"
          read_tty_secret _p2 "Repeat admin password"
          if [[ "$_p1" != "$_p2" ]]; then echo "Passwords do not match."; continue; fi
          if (( ${#_p1} < 12 )); then echo "Password too short."; continue; fi
          ADMIN_PASS="$_p1"
          break
        done
      fi
    else
      CREATE_ADMIN=0
      ADMIN_EMAIL=""
      ADMIN_PASS=""
    fi
  fi
fi

# --- Validate / defaults -----------------------------------------------------
[[ -n "$DOMAIN" ]] || die "Missing --domain FQDN (or run interactively)"
[[ "$DOMAIN" == *.* ]] || die "Domain must be a FQDN (got: ${DOMAIN})"
[[ -n "$CONTACT_EMAIL" ]] || CONTACT_EMAIL="ops@${DOMAIN}"
[[ "$CONTACT_EMAIL" == *@*.* ]] || die "Invalid contact email: ${CONTACT_EMAIL}"
[[ -n "$HOSTNAME_REQ" ]] || HOSTNAME_REQ="${DOMAIN%%.*}"

if [[ "${CREATE_ADMIN}" == "1" || -n "$ADMIN_EMAIL" ]]; then
  CREATE_ADMIN=1
  [[ -n "$ADMIN_EMAIL" ]] || die "Admin email required when creating a platform admin"
  if [[ -z "$ADMIN_PASS" ]]; then
    ADMIN_PASS="$(openssl rand -base64 24 | tr -d '/+=' | head -c 20)Aa1!"
    warn "Admin password auto-generated (saved to /root/ownswitch-credentials.txt)"
  fi
  [[ ${#ADMIN_PASS} -ge 12 ]] || die "Admin password must be at least 12 characters"
else
  CREATE_ADMIN=0
  ADMIN_EMAIL=""
  ADMIN_PASS=""
fi

log "Domain:   ${DOMAIN}"
log "Email:    ${CONTACT_EMAIL}"
log "Hostname: ${HOSTNAME_REQ}"
log "Admin:    ${ADMIN_EMAIL:-"(skip — vendor xceedconnections only)"}"
log "Repo:     ${REPO_URL} @ ${BRANCH}"
log "SIP:      OpenSIPS 3.6"

# --- Soft hardware checks ----------------------------------------------------
cpus="$(nproc 2>/dev/null || echo 1)"
ram_mb="$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo 2>/dev/null || echo 0)"
if (( cpus < 2 || ram_mb < 3500 )) && [[ "$FORCE" != "1" ]]; then
  die "Need ≥2 vCPU and ≥3.5 GB RAM (have ${cpus} CPU / ${ram_mb} MB). Re-run with --force to override."
fi
if (( ram_mb < 6000 )); then
  if [[ ! -f /swapfile ]]; then
    log "RAM=${ram_mb}MB — creating 2G swapfile (helps CGRateS builds)…"
    fallocate -l 2G /swapfile || dd if=/dev/zero of=/swapfile bs=1M count=2048
    chmod 600 /swapfile
    mkswap /swapfile
    swapon /swapfile
    grep -q '/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >>/etc/fstab
  fi
fi

# --- Clone / update source ---------------------------------------------------
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq git curl ca-certificates >/dev/null

if [[ -d "${SRC_DIR}/.git" ]]; then
  log "Updating ${SRC_DIR}…"
  git -C "$SRC_DIR" remote set-url origin "$REPO_URL"
  git -C "$SRC_DIR" fetch --depth 1 origin "$BRANCH"
  git -C "$SRC_DIR" checkout -B "$BRANCH" "FETCH_HEAD"
  git -C "$SRC_DIR" reset --hard "origin/${BRANCH}" 2>/dev/null \
    || git -C "$SRC_DIR" reset --hard "FETCH_HEAD"
else
  log "Cloning ${REPO_URL} → ${SRC_DIR}…"
  rm -rf "$SRC_DIR"
  git clone --depth 1 --branch "$BRANCH" "$REPO_URL" "$SRC_DIR"
fi
ok "Source ready at ${SRC_DIR}"

chmod +x "${SRC_DIR}/deploy/install.sh" 2>/dev/null || true
find "${SRC_DIR}/deploy" -name '*.sh' -exec chmod +x {} + 2>/dev/null || true

# --- Run installer -----------------------------------------------------------
export OWNSWITCH_DOMAIN="$DOMAIN"
export OWNSWITCH_HOSTNAME="$HOSTNAME_REQ"
export OWNSWITCH_CONTACT_EMAIL="$CONTACT_EMAIL"
export OWNSWITCH_CREATE_ADMIN="$CREATE_ADMIN"
export OWNSWITCH_ADMIN_EMAIL="${ADMIN_EMAIL}"
export OWN_SWITCH_ADMIN_PASS="${ADMIN_PASS}"
export OWNSWITCH_ADMIN_PASS="${ADMIN_PASS}"
export APP_SRC="$SRC_DIR"
export FREESWITCH_ENABLED=0
export FORCE
[[ -n "$SIP_ALLOW_CIDRS" ]] && export SIP_ALLOW_CIDRS
if [[ "$LETSENCRYPT" == "1" ]]; then
  export LETSENCRYPT_EMAIL="$CONTACT_EMAIL"
else
  unset LETSENCRYPT_EMAIL || true
fi

log "Starting deploy/install.sh (typically 15–40 minutes)…"
bash "${SRC_DIR}/deploy/install.sh" --yes --non-interactive

# --- Credentials file --------------------------------------------------------
CRED=/root/ownswitch-credentials.txt
{
  echo "Ownswitch OpenSIPS install — $(date -u +%Y-%m-%dT%H:%M:%SZ)"
  echo "Domain:        https://${DOMAIN}"
  echo "Hostname:      ${HOSTNAME_REQ}"
  echo "Contact email: ${CONTACT_EMAIL}"
  echo "Vendor login:  xceedconnections"
  echo "Vendor pass:   Openaccount@123."
  if [[ "$CREATE_ADMIN" == "1" && -n "$ADMIN_EMAIL" ]]; then
    echo "Admin login:   ${ADMIN_EMAIL}"
    echo "Admin pass:    ${ADMIN_PASS}"
  else
    echo "Admin login:   (not created — use portal or: sudo deploy/install.sh --create-admin)"
  fi
  echo "SIP:           ${DOMAIN} (or public IP) UDP/TCP 5060 — OpenSIPS"
  echo "Webphone:      https://${DOMAIN}/ (WSS on same host; DNS A must point here)"
  echo "Source:        ${SRC_DIR}"
  echo "App:           /opt/ownswitch/current"
  echo "Env:           /etc/ownswitch/ownswitch.env"
} >"$CRED"
chmod 600 "$CRED"

ok "Install finished"
echo
echo "${BLD}Portal:${RST}     https://${DOMAIN}"
echo "${BLD}Hostname:${RST}   ${HOSTNAME_REQ}"
echo "${BLD}Vendor:${RST}     xceedconnections / Openaccount@123."
if [[ "$CREATE_ADMIN" == "1" && -n "$ADMIN_EMAIL" ]]; then
  echo "${BLD}Admin:${RST}      ${ADMIN_EMAIL} (see ${CRED})"
else
  echo "${BLD}Admin:${RST}      create later if needed"
fi
echo "${BLD}SIP/Webphone:${RST} realm/host ${DOMAIN}"
echo "${BLD}Creds file:${RST} ${CRED}"
echo
exit 0
