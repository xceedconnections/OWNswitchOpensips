<?php

declare(strict_types=1);

namespace Ownswitch\Services\Cdr;

use Ownswitch\Integrations\OpenSIPS\OpensipsProvisioner;
use Ownswitch\Support\CallerIp;
use PDO;

/**
 * Pull OpenSIPS acc / missed_calls into the portal CDR ingest queue so failed
 * and completed calls appear under CDRs / Failed CDRs.
 */
final class OpensipsAccImporter
{
    private static bool $stateTableReady = false;
    private static bool $attemptLegsReady = false;
    /** @var array<string, list<string>> */
    private static array $tableColumns = [];

    public function __construct(
        private PDO $portalDb,
        private OpensipsProvisioner $opensips,
    ) {
    }

    /** @return int number of rows queued */
    public function import(int $limit = 200): int
    {
        if (!$this->opensips->enabled()) {
            return 0;
        }
        $os = $this->opensips->pdo();
        if ($os === null) {
            return 0;
        }
        $this->ensureStateTable();
        $queued = 0;
        $queued += $this->importTable($os, 'acc', $limit);
        $queued += $this->importTable($os, 'missed_calls', max(50, intdiv($limit, 2)));
        return $queued;
    }

    private function ensureStateTable(): void
    {
        if (self::$stateTableReady) {
            return;
        }
        $this->portalDb->exec(
            'CREATE TABLE IF NOT EXISTS opensips_acc_import_state (
                source_table VARCHAR(64) NOT NULL PRIMARY KEY,
                last_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        self::$stateTableReady = true;
    }

    private function ensureAttemptLegsTable(): void
    {
        if (self::$attemptLegsReady) {
            return;
        }
        $this->portalDb->exec(
            'CREATE TABLE IF NOT EXISTS cdr_attempt_legs (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                sip_call_id VARCHAR(191) NOT NULL,
                cdr_id BIGINT UNSIGNED NULL,
                attempt_no SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                carrier_trunk_id BIGINT UNSIGNED NULL,
                trunk_name VARCHAR(120) NULL,
                sip_code SMALLINT UNSIGNED NULL,
                sip_reason VARCHAR(190) NULL,
                disposition VARCHAR(32) NULL,
                occurred_at DATETIME(3) NULL,
                created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                KEY ix_leg_callid (sip_call_id),
                KEY ix_leg_cdr (cdr_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        try {
            $this->portalDb->exec('ALTER TABLE cdr_attempt_legs ADD COLUMN occurred_at DATETIME(3) NULL AFTER disposition');
        } catch (\Throwable) {
            // column already exists
        }
        self::$attemptLegsReady = true;
    }

    private function lastId(string $table): int
    {
        $st = $this->portalDb->prepare('SELECT last_id FROM opensips_acc_import_state WHERE source_table = ?');
        $st->execute([$table]);
        $v = $st->fetchColumn();
        return $v === false ? 0 : (int) $v;
    }

    private function setLastId(string $table, int $id): void
    {
        $st = $this->portalDb->prepare(
            'INSERT INTO opensips_acc_import_state (source_table, last_id) VALUES (?,?)
             ON DUPLICATE KEY UPDATE last_id = VALUES(last_id)'
        );
        $st->execute([$table, $id]);
    }

    private function importTable(PDO $os, string $table, int $limit): int
    {
        $safe = str_replace('`', '', $table);
        if (!isset(self::$tableColumns[$safe])) {
            try {
                $cols = $os->query('SHOW COLUMNS FROM `' . $safe . '`')->fetchAll(PDO::FETCH_COLUMN);
                self::$tableColumns[$safe] = is_array($cols) ? array_values(array_map('strval', $cols)) : [];
            } catch (\Throwable) {
                self::$tableColumns[$safe] = [];
            }
        }
        $cols = self::$tableColumns[$safe];
        if ($cols === [] || !in_array('id', $cols, true) || !in_array('callid', $cols, true)) {
            return 0;
        }
        $last = $this->lastId($table);
        $sql = 'SELECT * FROM `' . str_replace('`', '', $table) . '` WHERE id > ? ORDER BY id ASC LIMIT ' . (int) $limit;
        try {
            $st = $os->prepare($sql);
            $st->execute([$last]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return 0;
        }
        if ($rows === []) {
            return 0;
        }

        $ins = $this->portalDb->prepare(
            'INSERT INTO cdr_ingest_queue (payload, source, status, attempts, created_at)
             VALUES (?, ?, \'pending\', 0, UTC_TIMESTAMP())'
        );
        $maxId = $last;
        $n = 0;
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            $payload = $this->mapRow($row, $table);
            if ($payload === null) {
                // Do not advance last_id past unmapped rows — retry next cycle
                error_log('[ownswitch] opensips acc skip id=' . $id . ' table=' . $table);
                break;
            }
            // Disabled SIP: consume ACC row but do not create portal CDR / reports.
            // Keep 402 No Balance / Reserve Restricted (and CAP/CLI) so Result filters can show N-B / R-R / UCAP / TCAP.
            if ($this->isDisabledSipPayload($payload)) {
                if ($id > $maxId) {
                    $maxId = $id;
                }
                continue;
            }
            try {
                $ins->execute([json_encode($payload, JSON_THROW_ON_ERROR), 'opensips_' . $table]);
                $this->recordAttemptLeg($payload);
                $n++;
                if ($id > $maxId) {
                    $maxId = $id;
                }
            } catch (\Throwable $e) {
                error_log('[ownswitch] opensips acc queue: ' . $e->getMessage());
                break;
            }
        }
        if ($maxId > $last) {
            $this->setLastId($table, $maxId);
        }
        return $n;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    private function mapRow(array $row, string $table): ?array
    {
        $callid = trim((string) ($row['callid'] ?? ''));
        if ($callid === '') {
            return null;
        }
        $method = strtoupper((string) ($row['method'] ?? 'INVITE'));
        if ($method !== '' && $method !== 'INVITE') {
            return null;
        }
        $code = (int) ($row['sip_code'] ?? $row['sip_status'] ?? 0);
        $reason = trim((string) ($row['sip_reason'] ?? ''));
        // Closed: OpenSIPS rejects without ACC; if a row still appears, never ingest it.
        if (\Ownswitch\Support\CapBlockNote::isAccountClosed($reason)
            || ($code === 403 && str_contains(strtolower($reason), 'account closed'))) {
            return null;
        }

        $sipUser = self::cleanToken((string) ($row['src_user'] ?? ''));
        if ($sipUser === '') {
            $sipUser = self::cleanToken($this->userPart((string) ($row['from_uri'] ?? $row['caller_id'] ?? $row['from_user'] ?? '')));
        }

        // Prefer ACC.cli (presented CallerID). Fall back carefully — never treat SIP username as CLI.
        $cliRaw = self::cleanToken((string) ($row['cli'] ?? ''));
        $cli = self::cleanCallerId($cliRaw);
        // Custom hybrid ACC sometimes swaps fields: src_user=phone CLI, cli=SIP username
        if (
            $sipUser !== '' && $cli !== ''
            && self::looksLikePhone($sipUser) && self::looksLikeSipUser($cli)
        ) {
            $tmp = $sipUser;
            $sipUser = $cli;
            $cli = self::cleanCallerId($tmp);
        }
        // ACC bug (pre-os_cli): cli was still SIP username after display_name From rewrite
        if ($cli === '' || ($sipUser !== '' && strcasecmp($cli, $sipUser) === 0) || self::looksLikeSipUser($cli)) {
            $fromUri = (string) ($row['from_uri'] ?? $row['caller_id'] ?? '');
            // Eyebeam-style: "12138007000" <sip:owner@host> stored in some ACC builds
            if (preg_match('/"([+0-9]{8,30})"/', $fromUri, $m)) {
                $cli = self::cleanCallerId($m[1]);
            }
            if ($cli === '' || ($sipUser !== '' && strcasecmp($cli, $sipUser) === 0) || self::looksLikeSipUser($cli)) {
                $fromCli = self::cleanCallerId($this->userPart($fromUri));
                if ($fromCli !== '' && self::looksLikePhone($fromCli) && ($sipUser === '' || strcasecmp($fromCli, $sipUser) !== 0)) {
                    $cli = $fromCli;
                }
            }
        }
        if ($cli === '' || ($sipUser !== '' && strcasecmp($cli, $sipUser) === 0)) {
            // Older ACC rows stored presented CLI in src_user — keep digits for src display
            $maybeCli = self::cleanCallerId($sipUser);
            if ($maybeCli !== '' && self::looksLikePhone($maybeCli) && !self::looksLikeSipUser($sipUser)) {
                $cli = $maybeCli;
            }
        }

        $dst = self::cleanCallerId((string) ($row['dst_user'] ?? ''));
        if ($dst === '') {
            $dst = self::cleanCallerId($this->userPart((string) ($row['to_uri'] ?? $row['callee_id'] ?? $row['to_user'] ?? $row['ruri'] ?? '')));
        }

        $sourceIp = self::cleanToken((string) ($row['src_ip'] ?? $row['ip'] ?? ''));

        // Attribution username = SIP account; src = presented CallerID (or SIP user fallback)
        $username = null;
        if ($sipUser !== '' && $cli !== '' && $sipUser !== $cli) {
            $username = $sipUser; // ACC extras: src=SIP user, cli=CallerID
        } elseif ($sipUser !== '' && !self::looksLikePhone($sipUser)) {
            $username = $sipUser;
        } elseif ($sipUser !== '' && $this->sipUsernameExists($sipUser)) {
            $username = $sipUser; // numeric SIP usernames are valid
        }
        // ViciDial / IP ACL: From=CallerID and src_user empty or phone → resolve via REGISTER contact IP
        if ($username === null || (self::looksLikePhone((string) $username) && !$this->sipUsernameExists((string) $username))) {
            $byIp = $sourceIp !== '' ? $this->opensips->usernameBySourceIp($sourceIp) : null;
            if ($byIp !== null && $byIp !== '') {
                $username = $byIp;
            }
        }
        if ($username === null) {
            $username = $this->soleActiveSipUsername();
        }

        $src = $cli !== '' ? $cli : ($sipUser !== '' ? self::cleanCallerId($sipUser) : '');
        if ($src === '') {
            $src = $sipUser !== '' ? $sipUser : 'unknown';
        }
        // If username resolved and src was wrongly the SIP user, prefer CLI digits when present
        if ($username !== null && $src === $username && $cli !== '') {
            $src = $cli;
        }
        if ($dst === '' || !preg_match('/\d/', $dst)) {
            $dst = '0000000000';
        }

        $trunkId = self::trunkIdFromGw((string) ($row['gw'] ?? ''));
        if ($trunkId === null) {
            $trunkId = $this->soleActiveTrunkId();
        }

        $setup = $row['time'] ?? $row['created'] ?? $row['setuptime'] ?? gmdate('Y-m-d H:i:s');
        // OpenSIPS CDR: duration (seconds) + ms_duration (milliseconds). Prefer ms for billing.
        $accSec = max(0, (int) ($row['duration'] ?? 0));
        $accMs = max(0, (int) ($row['ms_duration'] ?? 0));
        if ($accMs <= 0 && $accSec > 0) {
            $accMs = $accSec * 1000;
        } elseif ($accMs > 0 && $accSec <= 0) {
            $accSec = (int) ceil($accMs / 1000);
        }
        // Delayed Bye SIP hold: ACC duration includes hold; "talk" is real customer talk
        // (seconds unless a large ms-style value was written into the extra).
        $talkRaw = (int) ($row['talk'] ?? 0);
        $talkMs = 0;
        if ($talkRaw > 0) {
            $talkMs = $talkRaw > 100000 ? $talkRaw : ($talkRaw * 1000);
        }
        $talkMs = max(0, min(172800000, $talkMs));
        $accMs = max(0, min(172800000, $accMs));
        $customerMs = $accMs;
        if ($talkMs > 0 && ($accMs <= 0 || $talkMs <= $accMs)) {
            $customerMs = $talkMs;
        }
        $carrierMs = $accMs > 0 ? $accMs : $customerMs;
        $duration = \Ownswitch\Services\Billing\RatingService::connectedSecondsFromMs($customerMs);
        if ($duration <= 0 && $accSec > 0 && $customerMs <= 0) {
            $duration = max(0, min(172800, $accSec));
        }
        $duration = max(0, min(172800, $duration));
        $carrierDuration = \Ownswitch\Services\Billing\RatingService::connectedSecondsFromMs($carrierMs);
        if ($carrierDuration <= 0) {
            $carrierDuration = $duration;
        }
        $carrierDuration = max(0, min(172800, $carrierDuration));
        $talk = $talkMs > 0 ? \Ownswitch\Services\Billing\RatingService::connectedSecondsFromMs($talkMs) : 0;

        $disposition = 'FAILED';
        $isSuspended = \Ownswitch\Support\CapBlockNote::isSuspended($reason)
            || ($code === 403 && str_contains(strtolower($reason), 'account suspended'));
        if ($isSuspended) {
            $disposition = 'SUSPENDED';
            if ($reason === '' || !\Ownswitch\Support\CapBlockNote::isSuspended($reason)) {
                $reason = 'Account Suspended';
            }
        } elseif ($table === 'missed_calls') {
            $disposition = $code === 486 ? 'BUSY' : ($code === 487 ? 'CANCELLED' : 'NO_ANSWER');
            if ($code >= 500 || $code === 404 || $code === 403 || $code === 503) {
                $disposition = 'FAILED';
            }
        } elseif ($code === 200 && $duration > 0) {
            $disposition = 'ANSWERED';
        } elseif ($code === 200 && $duration === 0 && $table === 'acc') {
            // Some ACC rows land with duration 0 briefly; still mark answered if sip 200
            $disposition = 'ANSWERED';
        } elseif ($code === 486) {
            $disposition = 'BUSY';
        } elseif ($code === 487) {
            $disposition = 'CANCELLED';
        } elseif ($code === 408 || $code === 480) {
            $disposition = 'NO_ANSWER';
        }
        if (stripos($reason, 'CC-CPS') !== false) {
            $disposition = 'CC-CPS limited';
            $reason = 'CC-CPS limited';
        }

        // Web dialer signals via nginx loopback ($si=127.0.0.1). Prefer portal web_client_ip /
        // ACC src_ip already rewritten by OpenSIPS from X-Ownswitch-Client-IP.
        $webIp = $this->webClientIpForUser($username);
        $fromLoopback = CallerIp::isLocalProxy($sourceIp);
        if ($fromLoopback && $webIp !== '') {
            $sourceIp = $webIp;
        } elseif ($webIp !== '' && CallerIp::usable($sourceIp) === '') {
            $sourceIp = $webIp;
        }

        [$mediaRequested, $mediaActual] = $this->mediaPoliciesForUser($username);
        // Webphone (nginx loopback) media is bridged; do not invent "direct" just because
        // sip_accounts.web_client_ip is stale from an earlier browser session.
        if ($fromLoopback) {
            // Browser dialer is always rtpengine-bridged; keep requested policy for record/relay.
            if (!in_array($mediaActual, ['relay', 'record'], true)) {
                $mediaActual = 'relay';
            }
        }
        $mediaPolicy = $mediaActual;
        $mediaIp = self::cleanToken((string) ($row['media_ip'] ?? ''));
        if (CallerIp::usable($mediaIp) === '') {
            $mediaIp = '';
        }
        $pub = trim((string) (\Ownswitch\App::config('app.integrations.opensips.public_ip', '') ?: ''));
        // Never keep switch public IP as "media" for a web dialer call.
        if ($mediaIp !== '' && $pub !== '' && $mediaIp === $pub && ($webIp !== '' || $fromLoopback)) {
            $mediaIp = '';
        }
        if ($mediaIp === '' && $mediaPolicy === 'direct') {
            $mediaIp = CallerIp::usable($sourceIp) !== '' ? $sourceIp : $webIp;
        }
        if ($mediaIp === '' && in_array($mediaPolicy, ['relay', 'record'], true) && $pub !== '') {
            $mediaIp = $pub;
        }

        $planPrefix = preg_replace('/\D+/', '', (string) ($row['pp'] ?? '')) ?? '';
        $payload = [
            'external_cdr_key' => 'osacc:' . $table . ':' . ($row['id'] ?? $callid),
            'sip_call_id' => mb_substr($callid, 0, 190),
            'src' => $src,
            'dst' => $dst,
            'username' => $username,
            'source_ip' => $sourceIp !== '' ? $sourceIp : null,
            'media_ip' => $mediaIp !== '' ? $mediaIp : null,
            'media_policy_requested' => $mediaRequested,
            'media_policy_actual' => $mediaActual,
            'setup_at' => is_string($setup) ? $setup : gmdate('Y-m-d H:i:s'),
            'end_at' => gmdate('Y-m-d H:i:s'),
            'duration' => $disposition === 'ANSWERED' ? max(0, $duration) : 0,
            'duration_ms' => $disposition === 'ANSWERED' ? max(0, $customerMs) : 0,
            'disposition' => $disposition,
            'sip_response' => $code > 0 ? $code : null,
            'failure_reason' => $reason !== '' ? mb_substr($reason, 0, 190) : ($code > 0 ? ('SIP ' . $code) : 'opensips_acc'),
        ];
        // Informational only — Recordings menu discovers WAVs from disk (no CDR scan/link).
        if ($disposition === 'ANSWERED' && $mediaActual === 'record') {
            $payload['recording_status'] = 'pending';
        }
        if ($planPrefix !== '') {
            $payload['plan_prefix'] = mb_substr($planPrefix, 0, 32);
        }
        if ($trunkId !== null) {
            $payload['carrier_trunk_id'] = $trunkId;
        }
        $codec = \Ownswitch\Support\SipTracePresenter::normalizeCodec(
            (string) ($row['codec'] ?? $row['os_codec'] ?? '')
        );
        $hang = \Ownswitch\Support\HangupSide::normalize(
            (string) ($row['hang'] ?? $row['os_hang'] ?? $row['hangup_initiator'] ?? '')
        );
        // Pre-answer CANCEL → user side when ACC hang was not stamped yet.
        if ($hang === null && $disposition === 'CANCELLED') {
            $hang = 'user';
        }
        if ($hang !== null) {
            $payload['hangup_initiator'] = $hang;
        }
        $traceNotes = [];
        if ($codec !== null && $codec !== '') {
            $payload['codec'] = mb_substr($codec, 0, 64);
            $traceNotes[] = 'Codec: ' . $codec;
        }
        $hangLine = \Ownswitch\Support\HangupSide::traceLine($hang);
        if ($hangLine !== null) {
            $traceNotes[] = $hangLine;
        }
        // Stamp Recording once into SIP Trace when media was record (ingest may refine).
        if ($disposition === 'ANSWERED' && $mediaActual === 'record') {
            $recDst = trim((string) $dst);
            $traceNotes[] = 'Recording: yes' . ($recDst !== '' ? ' · ' . $recDst : '');
        }
        if ($traceNotes !== []) {
            $payload['sip_trace'] = implode("\n", $traceNotes);
        }
        // When SIP Delayed Bye held the carrier leg, ACC duration > talk — use it for buy rating
        if ($disposition === 'ANSWERED' && $carrierDuration > $duration && $talk > 0) {
            $payload['duration_carrier'] = $carrierDuration;
            $payload['duration_carrier_ms'] = max(0, $carrierMs);
        } elseif ($disposition === 'ANSWERED' && $carrierMs > 0) {
            $payload['duration_carrier_ms'] = max(0, $carrierMs);
        }
        return $payload;
    }

    /**
     * @return array{0:string,1:string} [requested, actual]
     * requested stays "default" when the SIP user inherits Settings; actual is resolved.
     */
    private function mediaPoliciesForUser(?string $username): array
    {
        $u = trim((string) $username);
        if ($u === '') {
            $actual = \Ownswitch\Support\MediaPolicy::resolve(null, $this->portalDb);
            return ['default', $actual];
        }
        try {
            $st = $this->portalDb->prepare('SELECT media_policy FROM sip_accounts WHERE username = ? LIMIT 1');
            $st->execute([$u]);
            $stored = $st->fetchColumn();
            $storedStr = is_string($stored) || $stored === null ? $stored : (string) $stored;
            $actual = \Ownswitch\Support\MediaPolicy::resolve(
                isset($storedStr) ? (string) $storedStr : null,
                $this->portalDb
            );
            if (\Ownswitch\Support\MediaPolicy::isDefault($storedStr !== null ? (string) $storedStr : null)) {
                return ['default', $actual];
            }
            $mp = strtolower(trim((string) $storedStr));
            if (in_array($mp, ['direct', 'relay', 'record'], true)) {
                return [$mp, $mp];
            }
            return ['default', $actual];
        } catch (\Throwable) {
        }
        $actual = \Ownswitch\Support\MediaPolicy::resolve(null, $this->portalDb);
        return ['default', $actual];
    }

    /** Last browser IP recorded when the user opened /webphone (DialerController). */
    private function webClientIpForUser(?string $username): string
    {
        $u = trim((string) $username);
        if ($u === '') {
            return '';
        }
        try {
            $st = $this->portalDb->prepare(
                'SELECT web_client_ip FROM sip_accounts WHERE username = ? AND web_client_ip IS NOT NULL LIMIT 1'
            );
            $st->execute([$u]);
            return CallerIp::usable((string) ($st->fetchColumn() ?: ''));
        } catch (\Throwable) {
            return '';
        }
    }

    /** @param array<string,mixed> $payload */
    private function recordAttemptLeg(array $payload): void
    {
        $callid = (string) ($payload['sip_call_id'] ?? '');
        if ($callid === '') {
            return;
        }
        try {
            $this->ensureAttemptLegsTable();
            $trunkId = isset($payload['carrier_trunk_id']) ? (int) $payload['carrier_trunk_id'] : null;
            $trunkName = null;
            if ($trunkId !== null) {
                $st = $this->portalDb->prepare('SELECT name FROM carrier_trunks WHERE id = ?');
                $st->execute([$trunkId]);
                $trunkName = ($v = $st->fetchColumn()) !== false ? (string) $v : null;
            }
            $sipCode = isset($payload['sip_response']) ? (int) $payload['sip_response'] : null;
            $reason = isset($payload['failure_reason']) ? mb_substr((string) $payload['failure_reason'], 0, 190) : null;
            $disp = (string) ($payload['disposition'] ?? '');
            $occurred = (string) ($payload['setup_at'] ?? '');
            if ($occurred === '' || !preg_match('/^\d{4}-\d{2}-\d{2}/', $occurred)) {
                $occurred = gmdate('Y-m-d H:i:s');
            }
            // Skip exact duplicates (ACC + missed can re-queue the same attempt).
            $dup = $this->portalDb->prepare(
                'SELECT id FROM cdr_attempt_legs
                 WHERE sip_call_id = ? AND IFNULL(carrier_trunk_id,0) = ? AND IFNULL(sip_code,0) = ?
                   AND IFNULL(disposition,\'\') = ?
                 LIMIT 1'
            );
            $dup->execute([mb_substr($callid, 0, 190), (int) ($trunkId ?? 0), (int) ($sipCode ?? 0), $disp]);
            if ($dup->fetchColumn()) {
                return;
            }
            // Prefer binding to the answered CDR for this Call-ID when it already exists.
            $cdrId = null;
            $find = $this->portalDb->prepare(
                "SELECT id FROM cdrs WHERE sip_call_id = ? AND disposition = 'ANSWERED' ORDER BY id DESC LIMIT 1"
            );
            $find->execute([mb_substr($callid, 0, 190)]);
            $found = $find->fetchColumn();
            if ($found !== false) {
                $cdrId = (int) $found;
            }
            // Chronological attempt number from SIP time (not import order).
            $cnt = $this->portalDb->prepare(
                'SELECT COUNT(*) FROM cdr_attempt_legs
                 WHERE sip_call_id = ? AND COALESCE(occurred_at, created_at) <= ?'
            );
            $cnt->execute([mb_substr($callid, 0, 190), $occurred]);
            $attemptNo = (int) $cnt->fetchColumn() + 1;
            $this->portalDb->prepare(
                'INSERT INTO cdr_attempt_legs
                    (sip_call_id, cdr_id, attempt_no, carrier_trunk_id, trunk_name, sip_code, sip_reason, disposition, occurred_at)
                 VALUES (?,?,?,?,?,?,?,?,?)'
            )->execute([
                mb_substr($callid, 0, 190),
                $cdrId,
                $attemptNo,
                $trunkId,
                $trunkName,
                $sipCode,
                $reason,
                $disp,
                $occurred,
            ]);
            // Renumber only when this Call-ID has multiple legs (failover path).
            $legCnt = $this->portalDb->prepare('SELECT COUNT(*) FROM cdr_attempt_legs WHERE sip_call_id = ?');
            $legCnt->execute([mb_substr($callid, 0, 190)]);
            if ((int) $legCnt->fetchColumn() > 1) {
                $this->renumberAttemptLegs(mb_substr($callid, 0, 190));
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] attempt leg: ' . $e->getMessage());
        }
    }

    private function renumberAttemptLegs(string $callid): void
    {
        try {
            $st = $this->portalDb->prepare(
                'SELECT id FROM cdr_attempt_legs WHERE sip_call_id = ?
                 ORDER BY COALESCE(occurred_at, created_at) ASC,
                   CASE
                     WHEN IFNULL(sip_code,0) >= 400 THEN 0
                     WHEN UPPER(IFNULL(disposition,\'\')) IN (\'FAILED\',\'NO_ANSWER\',\'BUSY\',\'CANCELLED\',\'CAP\') THEN 0
                     WHEN IFNULL(sip_code,0) = 200 OR UPPER(IFNULL(disposition,\'\')) = \'ANSWERED\' THEN 2
                     ELSE 1 END ASC,
                   id ASC'
            );
            $st->execute([$callid]);
            $ids = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
            if (count($ids) <= 1) {
                return;
            }
            $n = 0;
            $upd = $this->portalDb->prepare('UPDATE cdr_attempt_legs SET attempt_no = ? WHERE id = ?');
            foreach ($ids as $id) {
                $n++;
                $upd->execute([$n, (int) $id]);
            }
        } catch (\Throwable) {
        }
    }

    private function sipUsernameExists(string $username): bool
    {
        try {
            $st = $this->portalDb->prepare('SELECT 1 FROM sip_accounts WHERE username = ? LIMIT 1');
            $st->execute([$username]);
            return (bool) $st->fetchColumn();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param array<string,mixed> $payload */
    private function isDisabledSipPayload(array $payload): bool
    {
        $u = trim((string) ($payload['sip_username'] ?? $payload['username'] ?? ''));
        if ($u === '') {
            $u = self::userPart((string) ($payload['src'] ?? ''));
        }
        if ($u === '') {
            return false;
        }
        try {
            $st = $this->portalDb->prepare("SELECT status FROM sip_accounts WHERE username = ? LIMIT 1");
            $st->execute([$u]);
            $status = $st->fetchColumn();
            return $status !== false && strtolower((string) $status) !== 'active';
        } catch (\Throwable) {
            return false;
        }
    }

    private function soleActiveSipUsername(): ?string
    {
        try {
            $st = $this->portalDb->query("SELECT username FROM sip_accounts WHERE status = 'active' LIMIT 2");
            $rows = $st ? ($st->fetchAll(PDO::FETCH_COLUMN) ?: []) : [];
            return count($rows) === 1 ? (string) $rows[0] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function soleActiveTrunkId(): ?int
    {
        try {
            $st = $this->portalDb->query("SELECT id FROM carrier_trunks WHERE status = 'active' LIMIT 2");
            $rows = $st ? ($st->fetchAll(PDO::FETCH_COLUMN) ?: []) : [];
            return count($rows) === 1 ? (int) $rows[0] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function userPart(string $uri): string
    {
        $uri = trim($uri);
        if ($uri === '') {
            return '';
        }
        if (preg_match('#sip:([^@;>]+)@#i', $uri, $m)) {
            return $m[1];
        }
        if (preg_match('#^([^@;:\s]+)#', $uri, $m)) {
            return $m[1];
        }
        return '';
    }

    /** Strip Eyebeam-style quotes / whitespace from a SIP user or token. */
    public static function cleanToken(string $v): string
    {
        $v = trim($v);
        if ($v === '' || strcasecmp($v, 'null') === 0) {
            return '';
        }
        return trim($v, " \t\"'");
    }

    /** Digits/+ only for presented CallerID / destination. */
    public static function cleanCallerId(string $v): string
    {
        $v = self::cleanToken($v);
        if ($v === '') {
            return '';
        }
        $digits = preg_replace('/[^0-9+]/', '', $v) ?? '';
        return $digits;
    }

    public static function looksLikePhone(string $v): bool
    {
        return (bool) preg_match('/^[+]?[0-9]{8,30}$/', $v);
    }

    public static function looksLikeSipUser(string $v): bool
    {
        $v = self::cleanToken($v);
        return $v !== '' && !self::looksLikePhone($v);
    }

    /** Parse drouting gwid T{id} → trunk id. */
    public static function trunkIdFromGw(string $gw): ?int
    {
        $gw = self::cleanToken($gw);
        if ($gw === '') {
            return null;
        }
        if (preg_match('/^T(\d+)$/i', $gw, $m)) {
            return (int) $m[1];
        }
        if (ctype_digit($gw)) {
            return (int) $gw;
        }
        return null;
    }
}
