<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\Access\FeatureVisibilityService;
use Ownswitch\Services\Desktop\DesktopApiGate;
use Ownswitch\Services\Sip\AdminSipService;
use Ownswitch\Services\System\DiskCleanService;
use Ownswitch\Services\System\RestartService;
use Ownswitch\Services\System\SslService;
use Ownswitch\Services\System\SystemToolsService;

final class SystemToolsController extends BaseController
{
    private const TABS = ['disk', 'restart', 'api', 'cron', 'firewall', 'wipe', 'admin-sip', 'attention', 'asr-cooldown'];

    public function index(Request $r, array $p = []): Response
    {
        $features = new FeatureVisibilityService($this->db());
        $user = $this->user($r);
        $allowedTabs = $features->allowedSystemToolsTabs($user);
        if ($allowedTabs === []) {
            return $this->forbidden('403 Forbidden — System Tools is disabled for your account.');
        }

        $tab = strtolower(trim((string) $r->query('tab', '')));
        if ($tab === '' || !in_array($tab, self::TABS, true) || !in_array($tab, $allowedTabs, true)) {
            $fallback = $allowedTabs[0];
            if ($tab !== '' && $tab !== $fallback) {
                return $this->redirect(
                    $r,
                    '/settings/system-tools?tab=' . rawurlencode($fallback),
                    'That System Tools tab is not available for your account.',
                    'warning'
                );
            }
            $tab = $fallback;
        }

        $tools = new SystemToolsService();
        $diskSvc = new DiskCleanService();
        $viewerTz = $this->userTimezone($r);
        $cron = $tools->cronStatus($viewerTz);
        $restart = (new RestartService())->status();
        $apiEnabled = (new DesktopApiGate($this->db()))->isEnabled();
        $wipeStatus = [];
        if ($tab === 'wipe') {
            try {
                $wipeStatus = (new \Ownswitch\Services\Reports\CallSummaryRollupService($this->db()))->wipeStatus();
            } catch (\Throwable) {
                $wipeStatus = [];
            }
        }
        $firewall = [];
        if ($tab === 'firewall') {
            $firewall = (new FirewallController())->tabData($r);
        }
        $adminSip = [];
        $adminSipPlain = '';
        $adminSipUserShown = '';
        $adminSipPhoneType = 'webphone';
        $adminSipHost = '';
        if ($tab === 'admin-sip') {
            $svc = new AdminSipService($this->db());
            $svc->ensureSchema();
            $adminSip = $svc->list();
            $adminSipHost = $this->adminSipHost();
            if ((string) $r->query('sip_pw', '') === '1') {
                $adminSipPlain = (string) ($_SESSION['admin_sip_plain'] ?? '');
                $adminSipUserShown = (string) ($_SESSION['admin_sip_user'] ?? '');
                $adminSipPhoneType = AdminSipService::normalizePhoneType(
                    (string) ($_SESSION['admin_sip_phone_type'] ?? 'webphone')
                );
                unset($_SESSION['admin_sip_plain'], $_SESSION['admin_sip_user'], $_SESSION['admin_sip_phone_type']);
            }
        }
        $attentionCatalog = [];
        if ($tab === 'attention') {
            $attentionCatalog = (new \Ownswitch\Services\Dashboard\AttentionAlertService($this->db()))->catalogWithState();
        }
        $asrCooldown = [];
        $asrBlocked = [];
        if ($tab === 'asr-cooldown') {
            $asrSvc = new \Ownswitch\Services\Dial\AsrCooldownService($this->db());
            $asrCooldown = $asrSvc->config();
            $asrBlocked = $asrSvc->listActiveBlocks();
        }

        return $this->view('settings/system_tools', [
            'title' => 'System Tools',
            'tab' => $tab,
            'allowedTabs' => $allowedTabs,
            'helper' => $tools->helperInstalled(),
            'diskStatus' => $diskSvc->status(),
            'diskJustCleaned' => (string) $r->query('cleaned', '') === '1',
            'diskFreed' => (string) $r->query('freed', ''),
            'cron' => $cron,
            'reportIntervals' => SystemToolsService::REPORT_INTERVALS,
            'reportIntervalMin' => (int) ($cron['report_interval_min'] ?? 5),
            'dbRetention' => is_array($cron['db_retention'] ?? null)
                ? $cron['db_retention']
                : (new \Ownswitch\Services\System\DbRetentionPurgeService($this->db()))->config(),
            'dialCache' => is_array($cron['dial_cache'] ?? null) ? $cron['dial_cache'] : $tools->dialCacheConfig(),
            'viewerTimezone' => $viewerTz,
            'restartStatus' => $restart,
            'apiEnabled' => $apiEnabled,
            'wipeStatus' => $wipeStatus,
            'wipeJustDone' => (string) $r->query('wiped', '') === '1',
            'firewall' => $firewall,
            'adminSip' => $adminSip,
            'adminSipPlain' => $adminSipPlain,
            'adminSipUserShown' => $adminSipUserShown,
            'adminSipPhoneType' => $adminSipPhoneType,
            'adminSipHost' => $adminSipHost,
            'attentionCatalog' => $attentionCatalog,
            'attentionSaved' => (string) $r->query('attention', '') === '1',
            'asrCooldown' => $asrCooldown,
            'asrBlocked' => $asrBlocked,
            'asrCooldownSaved' => (string) $r->query('asr', '') === '1',
            'asrBlocksUrl' => url('/settings/system-tools/asr-cooldown/blocks'),
            'asrUnblockUrl' => url('/settings/system-tools/asr-cooldown/unblock'),
        ]);
    }

    public function saveAttention(Request $r, array $p = []): Response
    {
        $features = new FeatureVisibilityService($this->db());
        $user = $this->user($r);
        if (!in_array('attention', $features->allowedSystemToolsTabs($user), true)) {
            return $this->forbidden('403 Forbidden — Attention settings are disabled for your account.');
        }
        $posted = is_array($r->post['attention'] ?? null) ? $r->post['attention'] : [];
        (new \Ownswitch\Services\Dashboard\AttentionAlertService($this->db()))
            ->saveEnabledMap($posted, isset($user['id']) ? (int) $user['id'] : null);
        $this->audit($r, 'attention_settings_update', 'system_settings', 0, null, [
            'kinds' => array_keys(\Ownswitch\Services\Dashboard\AttentionAlertService::CATALOG),
        ]);
        return $this->redirect($r, '/settings/system-tools?tab=attention&attention=1', 'Attention alerts saved.');
    }

    /** GET /settings/system-tools/asr-cooldown → tab view (POST path is save only). */
    public function asrCooldownRedirect(Request $r, array $p = []): Response
    {
        return $this->redirect($r, '/settings/system-tools?tab=asr-cooldown');
    }

    /** Live JSON list of SIP users currently in ASR cool-down. */
    public function asrCooldownBlocks(Request $r, array $p = []): Response
    {
        $features = new FeatureVisibilityService($this->db());
        $user = $this->user($r);
        $tabs = $features->allowedSystemToolsTabs($user);
        if (!in_array('asr-cooldown', $tabs, true) && !in_array('firewall', $tabs, true)) {
            return Response::json(['ok' => false, 'error' => 'forbidden'], 403);
        }
        $svc = new \Ownswitch\Services\Dial\AsrCooldownService($this->db());
        $blocks = $svc->listActiveBlocks();
        $tzName = $this->userTimezone($r);
        try {
            $tz = new \DateTimeZone($tzName !== '' ? $tzName : 'UTC');
        } catch (\Throwable) {
            $tz = new \DateTimeZone('UTC');
            $tzName = 'UTC';
        }
        $rows = [];
        foreach ($blocks as $b) {
            $until = (int) ($b['until_unix'] ?? 0);
            $untilLocal = '';
            if ($until > 0) {
                $untilLocal = (new \DateTimeImmutable('@' . $until))->setTimezone($tz)->format('Y-m-d H:i:s T');
            }
            $rows[] = [
                'username' => (string) ($b['username'] ?? ''),
                'remaining_sec' => (int) ($b['remaining_sec'] ?? 0),
                'until_unix' => $until,
                'until_local' => $untilLocal,
                'asr_pct' => (int) ($b['asr_pct'] ?? 0),
                'attempts' => (int) ($b['attempts'] ?? 0),
                'routing_plan_id' => (int) ($b['routing_plan_id'] ?? 0),
                'blocked_ip' => $b['blocked_ip'] ?? null,
                'fw_applied' => !empty($b['fw_applied']),
                'tripped_at' => $b['tripped_at'] ?? null,
            ];
        }
        return Response::json([
            'ok' => true,
            'enabled' => !empty($svc->config()['enabled']),
            'server_unix' => time(),
            'timezone' => $tzName,
            'blocks' => $rows,
        ]);
    }

    public function saveAsrCooldown(Request $r, array $p = []): Response
    {
        $features = new FeatureVisibilityService($this->db());
        $user = $this->user($r);
        if (!in_array('asr-cooldown', $features->allowedSystemToolsTabs($user), true)) {
            return $this->forbidden('403 Forbidden — ASR Cool-down settings are disabled for your account.');
        }
        $posted = is_array($r->post['asr_cooldown'] ?? null) ? $r->post['asr_cooldown'] : [];
        $svc = new \Ownswitch\Services\Dial\AsrCooldownService($this->db());
        $svc->saveConfig($posted, isset($user['id']) ? (int) $user['id'] : null);
        $this->audit($r, 'asr_cooldown_settings_update', 'system_settings', 0, null, $svc->config());
        return $this->redirect($r, '/settings/system-tools?tab=asr-cooldown&asr=1', 'ASR Cool-down settings saved.');
    }

    /** POST /settings/system-tools/asr-cooldown/unblock — instant admin unblock (JSON or redirect). */
    public function asrCooldownUnblock(Request $r, array $p = []): Response
    {
        $features = new FeatureVisibilityService($this->db());
        $user = $this->user($r);
        $wantJson = str_contains(strtolower((string) ($r->header('Accept') ?? '')), 'application/json')
            || strtolower((string) $r->input('ajax', '')) === '1';
        if (!in_array('asr-cooldown', $features->allowedSystemToolsTabs($user), true)
            && !in_array('firewall', $features->allowedSystemToolsTabs($user), true)) {
            if ($wantJson) {
                return Response::json(['ok' => false, 'error' => 'forbidden'], 403);
            }
            return $this->forbidden('403 Forbidden — ASR Cool-down / Firewall are disabled for your account.');
        }
        $sipUser = strtolower(trim((string) $r->input('username', '')));
        if ($sipUser === '') {
            if ($wantJson) {
                return Response::json(['ok' => false, 'error' => 'username required'], 422);
            }
            return $this->redirect($r, '/settings/system-tools?tab=asr-cooldown', 'SIP username required.');
        }
        $svc = new \Ownswitch\Services\Dial\AsrCooldownService($this->db());
        $res = $svc->clearBlock($sipUser);
        $this->audit($r, 'asr_cooldown_unblock', 'sip_account', 0, null, [
            'username' => $sipUser,
            'unblocked_fw' => !empty($res['unblocked_fw']),
            'detail' => (string) ($res['detail'] ?? ''),
        ]);
        if ($wantJson) {
            return Response::json([
                'ok' => !empty($res['ok']),
                'username' => $sipUser,
                'unblocked_fw' => !empty($res['unblocked_fw']),
                'detail' => (string) ($res['detail'] ?? ''),
            ]);
        }
        $tab = strtolower(trim((string) $r->input('return_tab', 'asr-cooldown')));
        if (!in_array($tab, ['asr-cooldown', 'firewall'], true)) {
            $tab = 'asr-cooldown';
        }
        return $this->redirect(
            $r,
            '/settings/system-tools?tab=' . $tab . '&unblocked=1',
            'Unblocked ' . $sipUser . ' (cool-down + firewall).'
        );
    }

    public function adminSipCreate(Request $r, array $p = []): Response
    {
        $gate = $this->adminSipGate($r);
        if ($gate !== null) {
            return $gate;
        }
        $svc = new AdminSipService($this->db());
        $res = $svc->create(
            (string) $r->input('username', ''),
            (string) $r->input('password', ''),
            (string) $r->input('notes', ''),
            (string) $r->input('phone_type', 'webphone')
        );
        if (empty($res['ok'])) {
            return $this->redirect($r, '/settings/system-tools?tab=admin-sip', (string) ($res['error'] ?? 'Create failed'), 'danger');
        }
        $_SESSION['admin_sip_plain'] = (string) ($res['password'] ?? '');
        $_SESSION['admin_sip_user'] = (string) ($res['username'] ?? '');
        $_SESSION['admin_sip_phone_type'] = (string) ($res['phone_type'] ?? 'webphone');
        try {
            $this->audit($r, 'admin_sip_create', 'sip_accounts', (int) ($res['id'] ?? 0), null, [
                'username' => (string) ($res['username'] ?? ''),
                'phone_type' => (string) ($res['phone_type'] ?? 'webphone'),
            ]);
        } catch (\Throwable) {
        }
        \Ownswitch\Services\Dial\DialSnapshotCache::rebuildQuiet('admin-sip');
        $flash = 'Admin SIP ' . (string) ($res['username'] ?? '') . ' created.';
        $type = 'success';
        if (!empty($res['warning'])) {
            $flash .= ' ' . (string) $res['warning'];
            $type = 'warning';
        }
        return $this->redirect(
            $r,
            '/settings/system-tools?tab=admin-sip&sip_pw=1&sip_user=' . rawurlencode((string) ($res['username'] ?? '')),
            $flash,
            $type
        );
    }

    public function adminSipSetType(Request $r, array $p = []): Response
    {
        $gate = $this->adminSipGate($r);
        if ($gate !== null) {
            return $gate;
        }
        $id = (int) $r->input('id', 0);
        $svc = new AdminSipService($this->db());
        $res = $svc->setPhoneType($id, (string) $r->input('phone_type', 'webphone'));
        if (empty($res['ok'])) {
            return $this->redirect($r, '/settings/system-tools?tab=admin-sip', (string) ($res['error'] ?? 'Update failed'), 'danger');
        }
        $label = ($res['phone_type'] ?? '') === 'udp' ? 'UDP softphone' : 'WebRTC webphone';
        \Ownswitch\Services\Dial\DialSnapshotCache::rebuildQuiet('admin-sip');
        return $this->redirect($r, '/settings/system-tools?tab=admin-sip', 'Phone type set to ' . $label . '.', 'success');
    }

    public function adminSipReset(Request $r, array $p = []): Response
    {
        $gate = $this->adminSipGate($r);
        if ($gate !== null) {
            return $gate;
        }
        $id = (int) $r->input('id', 0);
        $svc = new AdminSipService($this->db());
        $row = $svc->find($id);
        $res = $svc->resetPassword($id, (string) $r->input('password', ''));
        if (empty($res['ok'])) {
            return $this->redirect($r, '/settings/system-tools?tab=admin-sip', (string) ($res['error'] ?? 'Reset failed'), 'danger');
        }
        $user = (string) ($row['username'] ?? '');
        $_SESSION['admin_sip_plain'] = (string) ($res['password'] ?? '');
        $_SESSION['admin_sip_user'] = $user;
        $_SESSION['admin_sip_phone_type'] = AdminSipService::normalizePhoneType(
            (string) ($row['admin_phone_type'] ?? 'webphone')
        );
        try {
            $this->audit($r, 'admin_sip_reset', 'sip_accounts', $id, null, ['username' => $user]);
        } catch (\Throwable) {
        }
        \Ownswitch\Services\Dial\DialSnapshotCache::rebuildQuiet('admin-sip');
        $flash = 'Password reset for ' . $user . '.';
        $type = 'success';
        if (!empty($res['warning'])) {
            $flash .= ' ' . (string) $res['warning'];
            $type = 'warning';
        }
        return $this->redirect(
            $r,
            '/settings/system-tools?tab=admin-sip&sip_pw=1&sip_user=' . rawurlencode($user),
            $flash,
            $type
        );
    }

    public function adminSipDelete(Request $r, array $p = []): Response
    {
        $gate = $this->adminSipGate($r);
        if ($gate !== null) {
            return $gate;
        }
        $id = (int) $r->input('id', 0);
        $svc = new AdminSipService($this->db());
        $row = $svc->find($id);
        $res = $svc->delete($id);
        if (empty($res['ok'])) {
            return $this->redirect($r, '/settings/system-tools?tab=admin-sip', (string) ($res['error'] ?? 'Delete failed'), 'danger');
        }
        try {
            $this->audit($r, 'admin_sip_delete', 'sip_accounts', $id, null, [
                'username' => (string) ($row['username'] ?? ''),
            ]);
        } catch (\Throwable) {
        }
        \Ownswitch\Services\Dial\DialSnapshotCache::rebuildQuiet('admin-sip');
        return $this->redirect($r, '/settings/system-tools?tab=admin-sip', 'Admin SIP deleted.', 'success');
    }

    private function adminSipHost(): string
    {
        try {
            $ssl = (new SslService())->status();
            $domain = strtolower(trim((string) ($ssl['domain'] ?? '')));
            if ($domain !== '' && preg_match('/^[a-z0-9.-]+$/', $domain)) {
                return $domain;
            }
        } catch (\Throwable) {
        }
        $cfg = (string) \Ownswitch\App::config('app.integrations.opensips.sip_domain', '');
        $cfg = strtolower(trim($cfg));
        if ($cfg !== '' && preg_match('/^[a-z0-9.-]+$/', $cfg)) {
            return $cfg;
        }
        return '';
    }

    private function adminSipGate(Request $r): ?Response
    {
        $role = (string) ($this->user($r)['role'] ?? '');
        if (!in_array($role, ['super_admin', 'admin'], true)) {
            return $this->forbidden();
        }
        $features = new FeatureVisibilityService($this->db());
        if (!$features->pathAllowed($this->user($r), '/settings/system-tools', ['tab' => 'admin-sip'])) {
            return $this->forbidden('403 Forbidden — Admin SIP is disabled for your account.');
        }
        return null;
    }

    public function wipeReports(Request $r, array $p = []): Response
    {
        $confirm = trim((string) $r->input('confirm', ''));
        if (strtoupper($confirm) !== 'WIPE') {
            return $this->redirect(
                $r,
                '/settings/system-tools?tab=wipe',
                'Type WIPE in the confirmation box to clear report summaries.',
                'danger'
            );
        }
        try {
            @set_time_limit(0);
            $res = (new \Ownswitch\Services\Reports\CallSummaryRollupService($this->db()))->wipeAllReports();
            try {
                $this->audit($r, 'system_tools_wipe_reports', 'cdr_summary', null, null, $res['cleared'] ?? []);
            } catch (\Throwable) {
            }
            return $this->redirect(
                $r,
                '/settings/system-tools?tab=wipe&wiped=1',
                $res['detail'],
                'success'
            );
        } catch (\Throwable $e) {
            error_log('[ownswitch] wipe reports: ' . $e->getMessage());
            return $this->redirect(
                $r,
                '/settings/system-tools?tab=wipe',
                'Wipe failed: ' . mb_substr($e->getMessage(), 0, 300),
                'danger'
            );
        }
    }

    public function diskClean(Request $r, array $p = []): Response
    {
        try {
            $res = (new DiskCleanService())->clean();
            try {
                $this->audit($r, 'system_tools_disk_clean', 'system', null, null, [
                    'ok' => $res['ok'],
                    'freed_h' => $res['freed_h'] ?? '',
                ]);
            } catch (\Throwable) {
            }
            if ($res['ok']) {
                $freed = rawurlencode((string) ($res['freed_h'] ?? ''));
                return $this->redirect(
                    $r,
                    '/settings/system-tools?tab=disk&cleaned=1&freed=' . $freed,
                    $res['detail'],
                    'success'
                );
            }
            return $this->redirect($r, '/settings/system-tools?tab=disk', $res['detail'], 'danger');
        } catch (\Throwable $e) {
            error_log('[ownswitch] system tools disk clean: ' . $e->getMessage());
            return $this->redirect(
                $r,
                '/settings/system-tools?tab=disk',
                'Disk clean failed: ' . mb_substr($e->getMessage(), 0, 300),
                'danger'
            );
        }
    }

    public function saveCron(Request $r, array $p = []): Response
    {
        $job = strtolower(trim((string) $r->input('job', 'backup')));
        $tools = new SystemToolsService();
        if ($job === 'report' || $job === 'report_rollup') {
            $mins = (int) $r->input('report_interval_min', 5);
            $res = $tools->setReportSchedule($mins);
            try {
                $this->audit($r, 'system_tools_cron_save', 'system', null, null, [
                    'job' => 'report',
                    'ok' => $res['ok'],
                    'interval_min' => $mins,
                ]);
            } catch (\Throwable) {
            }
            return $this->redirect(
                $r,
                '/settings/system-tools?tab=cron',
                $res['detail'],
                $res['ok'] ? 'success' : 'danger'
            );
        }
        if ($job === 'dial_cache') {
            $tz = trim((string) $r->input('dial_cache_timezone', ''));
            if ($tz === '') {
                $tz = $this->userTimezone($r);
            }
            $res = $tools->setDialCacheSchedule([
                'enabled' => (string) $r->input('dial_cache_enabled', '0') === '1',
                'time_hm' => trim((string) $r->input('dial_cache_time', '04:15')),
                'timezone' => $tz,
            ]);
            try {
                $this->audit($r, 'system_tools_cron_save', 'system', null, null, [
                    'job' => 'dial_cache',
                    'ok' => $res['ok'],
                ]);
            } catch (\Throwable) {
            }
            return $this->redirect(
                $r,
                '/settings/system-tools?tab=cron',
                $res['detail'],
                $res['ok'] ? 'success' : 'danger'
            );
        }
        if ($job === 'db_retention' || $job === 'retention') {
            $tz = trim((string) $r->input('db_retention_timezone', ''));
            if ($tz === '') {
                $tz = $this->userTimezone($r);
            }
            $res = $tools->setDbRetentionSchedule([
                'enabled' => (string) $r->input('db_retention_enabled', '0') === '1',
                'acc_days' => (int) $r->input('db_retention_acc_days', 3),
                'legs_days' => (int) $r->input('db_retention_legs_days', 3),
                'time_hm' => trim((string) $r->input('db_retention_time', '03:30')),
                'timezone' => $tz,
            ]);
            try {
                $this->audit($r, 'system_tools_cron_save', 'system', null, null, [
                    'job' => 'db_retention',
                    'ok' => $res['ok'],
                ]);
            } catch (\Throwable) {
            }
            return $this->redirect(
                $r,
                '/settings/system-tools?tab=cron',
                $res['detail'],
                $res['ok'] ? 'success' : 'danger'
            );
        }

        $hm = trim((string) $r->input('backup_time', ''));
        // Prefer posted TZ; otherwise the admin's profile timezone (Karachi / London / US…).
        $tz = trim((string) $r->input('backup_timezone', ''));
        if ($tz === '') {
            $tz = $this->userTimezone($r);
        }
        $res = $tools->setBackupSchedule($hm, $tz);
        try {
            $this->audit($r, 'system_tools_cron_save', 'system', null, null, [
                'job' => 'backup',
                'ok' => $res['ok'],
                'time' => $hm,
                'timezone' => $tz,
            ]);
        } catch (\Throwable) {
        }
        return $this->redirect(
            $r,
            '/settings/system-tools?tab=cron',
            $res['detail'],
            $res['ok'] ? 'success' : 'danger'
        );
    }

    public function runCron(Request $r, array $p = []): Response
    {
        $job = strtolower(trim((string) $r->input('job', '')));
        $tools = new SystemToolsService();
        if ($job === 'backup') {
            $res = $tools->runBackupNow();
            try {
                $this->audit($r, 'system_tools_cron_run', 'system', null, null, [
                    'job' => 'backup',
                    'ok' => $res['ok'],
                ]);
            } catch (\Throwable) {
            }
            return $this->redirect(
                $r,
                '/settings/system-tools?tab=cron',
                $res['detail'],
                $res['ok'] ? 'success' : 'danger'
            );
        }
        if ($job === 'report' || $job === 'report_rollup') {
            $res = $tools->runReportNow();
            try {
                $this->audit($r, 'system_tools_cron_run', 'system', null, null, [
                    'job' => 'report',
                    'ok' => $res['ok'],
                ]);
            } catch (\Throwable) {
            }
            return $this->redirect(
                $r,
                '/settings/system-tools?tab=cron',
                $res['detail'],
                $res['ok'] ? 'success' : 'danger'
            );
        }
        if ($job === 'dial_cache') {
            $res = $tools->runDialCacheNow();
            try {
                $this->audit($r, 'system_tools_cron_run', 'system', null, null, [
                    'job' => 'dial_cache',
                    'ok' => $res['ok'],
                ]);
            } catch (\Throwable) {
            }
            return $this->redirect(
                $r,
                '/settings/system-tools?tab=cron',
                $res['detail'],
                $res['ok'] ? 'success' : 'danger'
            );
        }
        if ($job === 'db_retention' || $job === 'retention') {
            $res = $tools->runDbRetentionNow();
            try {
                $this->audit($r, 'system_tools_cron_run', 'system', null, null, [
                    'job' => 'db_retention',
                    'ok' => $res['ok'],
                ]);
            } catch (\Throwable) {
            }
            return $this->redirect(
                $r,
                '/settings/system-tools?tab=cron',
                $res['detail'],
                $res['ok'] ? 'success' : 'danger'
            );
        }
        return $this->redirect($r, '/settings/system-tools?tab=cron', 'Unknown cron job.', 'danger');
    }
}
