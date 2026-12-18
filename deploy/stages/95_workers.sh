#!/usr/bin/env bash
# Stage 95 - systemd units for workers / scheduler / backups, log rotation, backup tool.
# Units guard themselves with ConditionPathExists, so they are harmless until the application ships
# bin/worker.php and bin/console.
set -Eeuo pipefail
source "$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/lib/common.sh"
stage_init "95_workers"

ensure_base_layout
export OWN_OPT OWN_ETC OWN_VAR OWN_LOG

# Stage 90 must have switched `current` off the nginx bootstrap placeholder.
_cur="$(readlink -f "${OWN_OPT}/current" 2>/dev/null || true)"
if [[ -z "${_cur}" || "${_cur}" == "${OWN_OPT}/bootstrap" ]] \
  || [[ -f "${OWN_OPT}/current/.ownswitch-placeholder" ]] \
  || [[ -f "${_cur}/.ownswitch-placeholder" ]] \
  || grep -ql 'application not deployed yet' "${OWN_OPT}/current/public/index.php" 2>/dev/null; then
  die "Application still on bootstrap placeholder (portal shows 'Ownswitch: application not deployed yet'). Deploy the app first: sudo ${DEPLOY_DIR}/install.sh --from 90"
fi
[[ -f "${OWN_OPT}/current/public/index.php" ]] \
  || die "Missing ${OWN_OPT}/current/public/index.php — run: sudo ${DEPLOY_DIR}/install.sh --from 90"

# --- backup tool (Settings → Backup SQL dumps) + optional encrypted host tool ---
install -d -m 0755 /usr/local/sbin
PORTAL_BACKUP="${TEMPLATE_DIR}/backup/ownswitch-backup.sh"
if [[ -f "$PORTAL_BACKUP" ]]; then
  if ! cmp -s "$PORTAL_BACKUP" /usr/local/sbin/ownswitch-backup 2>/dev/null; then
    install -m 0755 -o root -g root "$PORTAL_BACKUP" /usr/local/sbin/ownswitch-backup
    note_change "installed /usr/local/sbin/ownswitch-backup (Settings → Backup)"
  fi
  cat >/etc/sudoers.d/ownswitch-backup <<'EOF'
# Ownswitch portal Settings → Backup/Restore
ownswitch ALL=(root) NOPASSWD: /usr/local/sbin/ownswitch-backup
EOF
  chmod 0440 /etc/sudoers.d/ownswitch-backup
  visudo -cf /etc/sudoers.d/ownswitch-backup >/dev/null
  install -d -o ownswitch -g ownswitch -m 0750 /var/lib/ownswitch/backups
fi
# Encrypted full-host archive (manual / off-site). Not the daily Settings timer target.
if [[ -f "${DEPLOY_DIR}/bin/ownswitch-backup" ]]; then
  if ! cmp -s "${DEPLOY_DIR}/bin/ownswitch-backup" /usr/local/sbin/ownswitch-host-backup 2>/dev/null; then
    install -m 0750 -o root -g root "${DEPLOY_DIR}/bin/ownswitch-backup" /usr/local/sbin/ownswitch-host-backup
    note_change "installed /usr/local/sbin/ownswitch-host-backup"
  fi
fi
ensure_secret backup_passphrase 64 >/dev/null
if [[ ! -f "${OWN_ETC}/backup.conf" ]]; then
  cat >"${OWN_ETC}/backup.conf" <<'EOF'
# ownswitch-host-backup settings (KEY=VALUE). See docs/BACKUP.md
BACKUP_DIR=/var/backups/ownswitch
RETENTION_DAYS=14
#BACKUP_RSYNC_TARGET=backup@offsite.example.com:/srv/backups/ownswitch
#BACKUP_INCLUDE_RECORDINGS=0
EOF
  chown root:root "${OWN_ETC}/backup.conf"; chmod 0600 "${OWN_ETC}/backup.conf"
  note_change "wrote ${OWN_ETC}/backup.conf"
fi

# --- hardware auto-tune (CPU/RAM → FPM/MySQL/nginx/OpenSIPS/diald) ----------
install -d -m 0755 /usr/local/sbin /var/lib/ownswitch
if ! cmp -s "${DEPLOY_DIR}/bin/ownswitch-autotune" /usr/local/sbin/ownswitch-autotune 2>/dev/null; then
  install -m 0755 -o root -g root "${DEPLOY_DIR}/bin/ownswitch-autotune" /usr/local/sbin/ownswitch-autotune
  note_change "installed /usr/local/sbin/ownswitch-autotune"
fi
# Native os-dial-ask (C) for OpenSIPS exec hot path — bash fallback if no gcc
if [[ -x "${DEPLOY_DIR}/bin/install-os-dial-ask" ]]; then
  bash "${DEPLOY_DIR}/bin/install-os-dial-ask" || log_warn "install-os-dial-ask failed"
elif [[ -x "${DEPLOY_DIR}/deploy/bin/install-os-dial-ask" ]]; then
  bash "${DEPLOY_DIR}/deploy/bin/install-os-dial-ask" || log_warn "install-os-dial-ask failed"
fi

# --- systemd units ----------------------------------------------------------
units_changed=0
for u in ownswitch-worker.service ownswitch-scheduler.service ownswitch-scheduler.timer \
         ownswitch-backup.service ownswitch-backup.timer \
         ownswitch-autotune.service ownswitch-autotune-live.service ownswitch-autotune.timer \
         ownswitch-diald.service; do
  render_template "${TEMPLATE_DIR}/systemd/${u}" "/etc/systemd/system/${u}" 0644 root root
  [[ "${RENDER_CHANGED}" == "1" ]] && units_changed=1
done
(( units_changed )) && daemon_reload || true

# --- logrotate --------------------------------------------------------------
render_template "${TEMPLATE_DIR}/logrotate-ownswitch.tpl" /etc/logrotate.d/ownswitch 0644 root root

# --- enable -----------------------------------------------------------------
systemctl enable ownswitch-worker.service >/dev/null 2>&1 || true
if [[ -f "${OWN_OPT}/current/bin/worker.php" ]]; then
  svc_apply ownswitch-worker "${units_changed}"
else
  log_info "bin/worker.php not deployed yet: ownswitch-worker enabled but dormant (ConditionPathExists)"
fi
systemctl enable ownswitch-diald.service >/dev/null 2>&1 || true
if [[ -f "${OWN_OPT}/current/bin/diald.php" ]]; then
  svc_apply ownswitch-diald "${units_changed}"
else
  log_info "bin/diald.php not deployed yet: ownswitch-diald enabled but dormant (ConditionPathExists)"
fi
for t in ownswitch-scheduler.timer ownswitch-backup.timer ownswitch-autotune.timer; do
  systemctl enable "$t" >/dev/null 2>&1 || die "could not enable ${t}"
  # restart (not only start) so a re-render of the unit file takes effect immediately
  systemctl restart "$t" >/dev/null 2>&1 || systemctl start "$t" >/dev/null 2>&1 || {
    systemctl status "$t" --no-pager -l >&2 || true
    die "could not start ${t}"
  }
  if ! systemctl is-active --quiet "$t"; then
    systemctl status "$t" --no-pager -l >&2 || true
    die "${t} is still inactive after enable/start"
  fi
  log_ok "${t} enabled and active"
done
systemctl enable ownswitch-autotune.service >/dev/null 2>&1 || true
# Apply once now so a fresh install / update picks up current hardware immediately
if [[ -x /usr/local/sbin/ownswitch-autotune ]]; then
  /usr/local/sbin/ownswitch-autotune --live || log_warn "ownswitch-autotune returned non-zero"
fi

log_ok "Workers/timers installed. Backup passphrase: $(secret_path backup_passphrase) (copy it offline!)"
log_ok "Hardware auto-tune enabled (boot + hourly). Resize CPU/RAM → higher CPS/CC without portal changes."
