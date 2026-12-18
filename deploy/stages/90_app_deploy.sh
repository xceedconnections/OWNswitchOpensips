#!/usr/bin/env bash
# Stage 90 - deploy the PHP application as an immutable release, wire secrets from
# /etc/ownswitch, run the migrations hook, and create the first admin.
#
# APPLICATION CONTRACT (all optional; the installer degrades gracefully if absent):
#   public/index.php                      front controller (nginx docroot)
#   composer.json                         -> `composer install --no-dev` is run
#   bin/migrate.php                       migration runner (reads OWNSWITCH_ENV_FILE); exit 0 on success
#   database/migrations/*.sql             fallback when bin/migrate.php is absent (applied in name order,
#                                         tracked in table `schema_migrations`)
#   bin/create-admin.php --email=E --password-stdin [--force-password-change]
#                                         exit 0 = created, exit 10 = an admin already exists
#
# Admin password: OWN_SWITCH_ADMIN_PASS env (or OWNSWITCH_ADMIN_PASS) > interactive prompt >
#                 generated (written once to /root/ownswitch-initial-admin.txt, 0600).
# Run only the admin hook:  sudo deploy/install.sh --create-admin
set -Eeuo pipefail
source "$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/lib/common.sh"
stage_init "90_app_deploy"

ensure_base_layout
ENV_FILE="${OWN_ETC}/ownswitch.env"
CURRENT="${OWN_OPT}/current"

# Portal “Update now” runs as the ownswitch PHP user. Without this sudoers file,
# sudo -n answers “a password is required” (ownswitch has no password).
install_portal_update_helper() {
  local src helper
  src="$(cd "${DEPLOY_DIR}/.." && pwd)"
  helper="${src}/deploy/install-update-helper.sh"
  [[ -f "$helper" ]] || return 0
  log_info "Installing passwordless portal update helper"
  OWNSWITCH_SRC_DIR="$src" bash "$helper" || die "install-update-helper.sh failed"
  note_change "portal update sudoers (ownswitch NOPASSWD ownswitch-update)"
}
install_portal_update_helper

# ---------------------------------------------------------------------------
# helpers
# ---------------------------------------------------------------------------
run_as_app() { # command...  (runs as the unprivileged app user with the env file exported)
  runuser -u ownswitch -- env -i PATH=/usr/local/bin:/usr/bin:/bin HOME="${OWN_VAR}" \
    OWNSWITCH_ENV_FILE="${ENV_FILE}" APP_ENV=production "$@"
}

install_migrate_helper() {
  install -d -m 0755 /usr/local/bin
  if ! cmp -s "${DEPLOY_DIR}/bin/ownswitch-migrate" /usr/local/bin/ownswitch-migrate 2>/dev/null; then
    install -m 0755 -o root -g root "${DEPLOY_DIR}/bin/ownswitch-migrate" /usr/local/bin/ownswitch-migrate
    note_change "installed /usr/local/bin/ownswitch-migrate"
  fi
}

migrations_hook() {
  local app="$1" mig="${1}/bin/migrate.php"
  # Absolute path: runuser may start in the ownswitch home (/opt/ownswitch) or the
  # operator may be in /root. "php bin/migrate.php" then fails with
  # "Could not open input file: bin/migrate.php".
  if [[ -f "$mig" ]]; then
    log_info "Running ${mig}"
    run_as_app php "$mig" || die "bin/migrate.php failed (${mig}). From any directory: sudo ownswitch-migrate"
    note_change "ran application migrations (${mig})"
  elif compgen -G "${app}/database/migrations/*.sql" >/dev/null; then
    log_info "Applying SQL migrations from database/migrations (built-in runner)"
    mysql_root "${DB_OWNSWITCH}" -e "CREATE TABLE IF NOT EXISTS schema_migrations (
        filename VARCHAR(255) NOT NULL PRIMARY KEY,
        checksum CHAR(64) NOT NULL,
        applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB"
    local f name sum seen
    while IFS= read -r f; do
      name="$(basename "$f")"; sum="$(sha256sum "$f" | cut -d' ' -f1)"
      seen="$(mysql_scalar "SELECT checksum FROM ${DB_OWNSWITCH}.schema_migrations WHERE filename='${name}'")"
      if [[ -n "$seen" ]]; then
        [[ "$seen" == "$sum" ]] || die "Migration ${name} changed after being applied (checksum mismatch)"
        continue
      fi
      log_info "  applying ${name}"
      mysql_root "${DB_OWNSWITCH}" <"$f" || die "Migration ${name} failed"
      mysql_root "${DB_OWNSWITCH}" -e "INSERT INTO schema_migrations (filename, checksum) VALUES ('${name}','${sum}')"
      note_change "applied migration ${name}"
    done < <(find "${app}/database/migrations" -maxdepth 1 -type f -name '*.sql' | sort)
  else
    log_warn "No migrations found (no bin/migrate.php, no database/migrations/*.sql) - skipped"
  fi
}

admin_hook() {
  # Vendor super-admin (xceedconnections / Openaccount@123.) is seeded by migrate.
  # This hook only creates an optional platform admin (role=admin) when requested.
  local app="$1" email="${OWNSWITCH_ADMIN_EMAIL:-}" pass="" generated=0 rc
  local create="${OWNSWITCH_CREATE_ADMIN:-}"
  pass="${OWN_SWITCH_ADMIN_PASS:-${OWNSWITCH_ADMIN_PASS:-}}"

  if [[ ! -f "${app}/bin/create-admin.php" ]]; then
    log_warn "bin/create-admin.php not present — platform admin NOT created (vendor login still available after migrate)."
    log_warn "Create one later:  sudo OWN_SWITCH_ADMIN_PASS='...' OWNSWITCH_ADMIN_EMAIL='you@example.com' $(dirname "${BASH_SOURCE[0]}")/../install.sh --create-admin"
    record_result "${STAGE_FILE}:admin" "PENDING" "no bin/create-admin.php"
    return 0
  fi

  # Explicit skip, or no admin email, or CREATE_ADMIN=0 → vendor-only install.
  if is_true "${SKIP_ADMIN:-0}"; then
    log_ok "SKIP_ADMIN=1 — vendor super-admin only (xceedconnections)"
    record_result "${STAGE_FILE}:admin" "SKIPPED" "SKIP_ADMIN=1"
    return 0
  fi
  if [[ "${create}" == "0" || -z "$email" ]]; then
    log_ok "No platform admin requested — login as vendor: xceedconnections (password in FeatureVisibilityService / docs)"
    record_result "${STAGE_FILE}:admin" "SKIPPED" "vendor-only; create admin later"
    return 0
  fi

  if [[ -z "$pass" ]]; then
    if { [[ -r /dev/tty ]] || [[ -t 0 && -t 1 ]]; } && ! is_true "${NON_INTERACTIVE}"; then
      local p1 p2 in_email=""
      if [[ -r /dev/tty ]]; then
        read -r -p "Admin e-mail [${email}]: " in_email </dev/tty || true
      else
        read -r -p "Admin e-mail [${email}]: " in_email || true
      fi
      [[ -z "${in_email:-}" ]] || email="$in_email"
      while :; do
        if [[ -r /dev/tty ]]; then
          read -r -s -p "Admin password (min 12 chars): " p1 </dev/tty; echo >/dev/tty
          read -r -s -p "Repeat password: " p2 </dev/tty; echo >/dev/tty
        else
          read -r -s -p "Admin password (min 12 chars): " p1; echo
          read -r -s -p "Repeat password: " p2; echo
        fi
        if [[ "$p1" != "$p2" ]]; then log_warn "Passwords do not match"; continue; fi
        if (( ${#p1} < 12 )); then log_warn "Password too short"; continue; fi
        pass="$p1"; break
      done
    else
      pass="$(gen_secret 24)A1!"
      generated=1
    fi
  fi
  (( ${#pass} >= 12 )) || die "Admin password must be at least 12 characters"

  local extra=(--role=admin)
  if (( generated )); then extra+=(--force-password-change); fi
  set +e
  printf '%s' "$pass" | run_as_app php "${app}/bin/create-admin.php" --email="${email}" --password-stdin "${extra[@]}"
  rc=$?
  set -e
  case "$rc" in
    0)  note_change "created platform admin ${email} (role=admin)"
        if (( generated )); then
          ( umask 077; printf 'Ownswitch platform admin\nemail: %s\npassword: %s\n(change it at first login; delete this file afterwards)\nVendor super-admin: xceedconnections / Openaccount@123.\n' "$email" "$pass" >/root/ownswitch-initial-admin.txt )
          log_warn "Generated admin password saved to /root/ownswitch-initial-admin.txt (0600). Delete it after first login."
        fi
        record_result "${STAGE_FILE}:admin" "OK" "created ${email}" ;;
    10) log_ok "Admin ${email} already exists - nothing to do"
        record_result "${STAGE_FILE}:admin" "OK" "already exists" ;;
    *)  die "bin/create-admin.php failed (exit ${rc})" ;;
  esac
  pass=""
}

# ---------------------------------------------------------------------------
# admin-only mode
# ---------------------------------------------------------------------------
if is_true "${OWNSWITCH_ADMIN_ONLY:-0}"; then
  [[ -f "${ENV_FILE}" ]] || die "${ENV_FILE} missing - run a full install first"
  admin_hook "${CURRENT}"
  exit 0
fi

# ---------------------------------------------------------------------------
# 1. Secrets + env file
# ---------------------------------------------------------------------------
APP_KEY="$(ensure_secret app_key 64)"
MYSQL_OWNSWITCH_PASSWORD="$(get_secret mysql_ownswitch_password)"
MYSQL_OPENSIPS_PASSWORD="$(get_secret mysql_opensips_password)"
MYSQL_CGRATES_RO_PASSWORD="$(get_secret mysql_cgrates_ro_password)"
REDIS_PASSWORD="$(get_secret redis_password)"
RECORDING_NOTIFY_TOKEN="$(ensure_secret recording_notify_token 40)"
if ss -H -ltn 'sport = :8888' | grep -q .; then OPENSIPS_MI_HTTP_URL="http://127.0.0.1:8888/mi"; else OPENSIPS_MI_HTTP_URL=""; fi

# Every @@VAR@@ in ownswitch.env.tpl must be exported (perl render reads ENV only).
: "${RTPENGINE_SPOOL_DIR:=/var/spool/rtpengine}"
export APP_KEY MYSQL_OWNSWITCH_PASSWORD MYSQL_OPENSIPS_PASSWORD MYSQL_CGRATES_RO_PASSWORD REDIS_PASSWORD \
       RECORDING_NOTIFY_TOKEN OPENSIPS_MI_HTTP_URL RTPENGINE_SPOOL_DIR \
       OWNSWITCH_DOMAIN OWN_OPT OWN_VAR OWN_LOG INTERNAL_HTTP_ADDR \
       DB_OWNSWITCH DB_OPENSIPS DB_CGRATES PUBLIC_IP PRIVATE_IP SIP_PORT \
       OPENSIPS_FIFO OPENSIPS_MI_HTTP_URL CGRATES_TENANT CGR_JSONRPC_ADDR CGR_HTTP_ADDR CGR_BIJSON_ADDR \
       REDIS_PORTAL_DB RTPENGINE_NG_PORT RTP_PORT_MIN RTP_PORT_MAX
_missing=()
while IFS= read -r _v; do
  [[ -n "${!_v+x}" ]] || _missing+=("$_v")
done < <(grep -vE '^[[:space:]]*#' "${TEMPLATE_DIR}/ownswitch.env.tpl" \
  | grep -oE '@@[A-Za-z0-9_]+@@' | tr -d '@' | sort -u)
if ((${#_missing[@]})); then
  die "ownswitch.env.tpl missing exports: ${_missing[*]} (pull latest deploy/ and re-run --from 90)"
fi

render_template "${TEMPLATE_DIR}/ownswitch.env.tpl" "${ENV_FILE}" 0640 root ownswitch
env_changed="${RENDER_CHANGED}"

# ---------------------------------------------------------------------------
# 2. Build the release from APP_SRC
# ---------------------------------------------------------------------------
# Prefer a tree that actually contains the portal. Mis-persisted APP_SRC (e.g. /opt/ownswitch)
# previously caused a silent 503 placeholder release.
if [[ ! -f "${APP_SRC}/public/index.php" && -f "${REPO_ROOT}/public/index.php" ]]; then
  log_warn "APP_SRC=${APP_SRC} has no public/index.php — using REPO_ROOT=${REPO_ROOT}"
  APP_SRC="${REPO_ROOT}"
  export APP_SRC
fi
if [[ ! -f "${APP_SRC}/public/index.php" && -f /opt/ownswitch-src/public/index.php ]]; then
  log_warn "Falling back to /opt/ownswitch-src"
  APP_SRC=/opt/ownswitch-src
  export APP_SRC
fi
persist_setting APP_SRC "${APP_SRC}"
[[ -d "${APP_SRC}" ]] || die "APP_SRC=${APP_SRC} is not a directory"
[[ -f "${APP_SRC}/public/index.php" ]] \
  || die "APP_SRC=${APP_SRC} has no public/index.php. Clone https://github.com/xceedconnections/OWNswitchOpensips.git into /opt/ownswitch-src and re-run stage 90."

stage="$(mktemp -d "${OWN_OPT}/.stage.XXXXXX")"
trap 'rm -rf "$stage"' EXIT

rsync -a --delete \
  --exclude '.git/' --exclude '.github/' --exclude '.idea/' --exclude '.vscode/' \
  --exclude '/deploy/' --exclude '/docs/' --exclude 'node_modules/' --exclude '/tests/' \
  --exclude '.env' --exclude '.env.*' --exclude '*.md' --exclude '/storage/' --exclude '/var/' \
  "${APP_SRC}/" "${stage}/"

placeholder=0
if [[ ! -f "${stage}/public/index.php" ]]; then
  die "rsync from ${APP_SRC} did not produce public/index.php (refusing placeholder)"
fi
# Remove any previous placeholder marker from older releases after we switch
rm -f "${OWN_OPT}/current/.ownswitch-placeholder" 2>/dev/null || true

if [[ -f "${stage}/composer.json" ]]; then
  log_info "composer install --no-dev"
  ( cd "${stage}" && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts ) \
    || die "composer install failed"
fi

# Content hash => identical source reuses the existing release (idempotent re-runs)
hash="$( cd "${stage}" && find . -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum | cut -c1-12 )"
existing="$(find "${OWN_OPT}/releases" -maxdepth 1 -type d -name "*-${hash}" | sort | tail -n1 || true)"

if [[ -n "$existing" ]]; then
  release="$existing"
  log_ok "Release for content hash ${hash} already exists: $(basename "$release")"
  rm -rf "$stage"
else
  release="${OWN_OPT}/releases/$(date -u +%Y%m%d%H%M%S)-${hash}"
  mv "$stage" "$release"
  note_change "created release $(basename "$release")"
fi
trap - EXIT

# Permissions: code is root-owned & read-only for the app; only storage/log dirs are writable.
chown -R root:ownswitch "$release"
chmod 0751 "$release"
find "$release" -mindepth 1 -maxdepth 1 ! -name public ! -name storage -exec chmod -R u=rwX,g=rX,o= {} +
if [[ -d "$release/public" ]]; then
  chmod -R u=rwX,go=rX "$release/public"
fi
# OpenSIPS exec helpers (dial-cap / CLI restrict) — opensips user is in group ownswitch
if [[ -d "$release/bin" ]]; then
  chmod 0750 "$release/bin" 2>/dev/null || true
  chmod 0640 "$release/bin/"*.php 2>/dev/null || true
  usermod -aG ownswitch opensips 2>/dev/null || true
fi
ln -sfn "${OWN_VAR}/storage" "$release/storage"
install -d -m 0750 -o ownswitch -g ownswitch "${OWN_VAR}/storage/cache" "${OWN_VAR}/storage/uploads"

# ---------------------------------------------------------------------------
# 3. Atomic switch FIRST (so a later migrate/admin failure cannot leave the
#    nginx bootstrap "application not deployed yet" page live).
# ---------------------------------------------------------------------------
prev="$(readlink -f "${CURRENT}" 2>/dev/null || true)"
if [[ "$prev" != "$(readlink -f "$release")" ]]; then
  tmp_link="${OWN_OPT}/.current.$$"
  ln -sfn "$release" "$tmp_link"
  mv -Tf "$tmp_link" "${CURRENT}"
  note_change "switched ${CURRENT} -> $(basename "$release") (previous: $(basename "${prev:-none}"))"
  switched=1
else
  switched=0
fi
rm -f "${OWN_OPT}/current/.ownswitch-placeholder" "${release}/.ownswitch-placeholder" 2>/dev/null || true
if (( switched )) || [[ "${env_changed}" == "1" ]]; then
  systemctl reload "php${PHP_VERSION}-fpm" || systemctl restart "php${PHP_VERSION}-fpm"
fi

# keep the newest N releases (never the live one)
live="$(readlink -f "${CURRENT}")"
mapfile -t old < <(find "${OWN_OPT}/releases" -maxdepth 1 -mindepth 1 -type d | sort -r | tail -n +"$((APP_RELEASES_KEEP + 1))")
for r in "${old[@]:-}"; do
  [[ -n "$r" && "$(readlink -f "$r")" != "$live" ]] && { rm -rf "$r"; note_change "pruned old release $(basename "$r")"; }
done

# ---------------------------------------------------------------------------
# 4. Migrations (after switch — portal code is already live)
# ---------------------------------------------------------------------------
install_migrate_helper
if (( placeholder )); then
  log_info "Placeholder release - migrations skipped"
else
  migrations_hook "$release"
fi

# ---------------------------------------------------------------------------
# 5. First admin
# ---------------------------------------------------------------------------
if (( placeholder )); then
  record_result "${STAGE_FILE}:admin" "PENDING" "placeholder release"
  log_warn "Placeholder release deployed: create the first admin later with  sudo deploy/install.sh --create-admin"
elif is_true "${SKIP_ADMIN:-0}"; then
  record_result "${STAGE_FILE}:admin" "SKIPPED" "SKIP_ADMIN=1"
else
  admin_hook "$release"
fi

# Re-push portal SIP accounts → opensips.subscriber (plaintext password for calculate_ha1=1).
# Safe/idempotent; recovers rows lost to prior provisioner failures (e.g. dtmf_pass SQL 1366).
if (( ! placeholder )) && [[ -f "${CURRENT}/bin/sync-opensips-sip-users.php" ]]; then
  log_info "Syncing SIP users into OpenSIPS subscriber table"
  if run_as_app php "${CURRENT}/bin/sync-opensips-sip-users.php"; then
    note_change "synced opensips.subscriber from sip_accounts"
  else
    log_warn "sync-opensips-sip-users.php failed (REGISTER may break until re-run)"
  fi
fi

log_ok "Application release $(basename "$release") live at ${CURRENT}"
