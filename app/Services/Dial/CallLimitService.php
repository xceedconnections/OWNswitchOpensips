<?php

declare(strict_types=1);

namespace Ownswitch\Services\Dial;

use PDO;

/**
 * Enforce SIP-user / trunk concurrent-call and CPS limits for OpenSIPS dial helpers.
 *
 * -1 = unlimited. 0 is treated as 1 for CPS (matches portal validation).
 */
final class CallLimitService
{
    public function __construct(private PDO $portalDb, private ?PDO $opensipsDb = null)
    {
    }

    /**
     * @param bool $meter When true (default), bump live CPS counters. Pass false if noteInvite() already ran.
     * @return array{allow:bool,reason:string}
     */
    public function authorizeSipUser(string $username, bool $meter = true): array
    {
        $username = strtolower(trim($username));
        if ($username === '') {
            return ['allow' => true, 'reason' => 'skip-empty-user'];
        }

        $limits = $this->sipLimits($username);
        if ($limits === null) {
            return ['allow' => true, 'reason' => 'no-profile'];
        }

        $maxCh = (int) $limits['max_channels'];
        $maxCps = (int) $limits['max_cps'];
        if ($maxCps === 0) {
            $maxCps = 1;
        }

        // Live CPS: meter even when max_cps=-1 (unlimited). Dial Lab / SIPLIM use meter=true.
        if ($meter) {
            $cps = $this->bumpCps('sip:' . $username);
            $this->bumpCps('global');
        } else {
            $cps = $this->peekCps('sip:' . $username);
        }
        if ($maxCps >= 0 && $cps > $maxCps) {
            return ['allow' => false, 'reason' => "cps {$cps}>{$maxCps}"];
        }

        if ($maxCh >= 0) {
            // Current INVITE already has create_dialog + os_src, so count includes self.
            // Deny only when strictly over the limit (using > max).
            // Lab dialogs (Dial Lab, no trunk) also count so concurrent tests match production gates.
            $using = $this->countSipDialogs($username) + $this->countLabDialogs($username);
            if ($using > $maxCh) {
                return ['allow' => false, 'reason' => "channels {$using}>{$maxCh}"];
            }
        }

        return ['allow' => true, 'reason' => 'ok'];
    }

    /**
     * Live snapshot for dashboard / Dial Lab (does not bump CPS).
     *
     * @return array{
     *   username:string,
     *   max_channels:int,
     *   max_cps:int,
     *   using:int,
     *   using_live:int,
     *   using_lab:int,
     *   cps:int,
     *   unlimited_channels:bool,
     *   unlimited_cps:bool
     * }
     */
    public function snapshotSipUser(string $username): array
    {
        $username = strtolower(trim($username));
        $limits = $username !== '' ? $this->sipLimits($username) : null;
        $maxCh = (int) ($limits['max_channels'] ?? -1);
        $maxCps = (int) ($limits['max_cps'] ?? -1);
        if ($maxCps === 0) {
            $maxCps = 1;
        }
        $live = $username !== '' ? $this->countSipDialogs($username) : 0;
        $lab = $username !== '' ? $this->countLabDialogs($username) : 0;
        return [
            'username' => $username,
            'max_channels' => $maxCh,
            'max_cps' => $maxCps,
            'using' => $live + $lab,
            'using_live' => $live,
            'using_lab' => $lab,
            'cps' => $username !== '' ? $this->peekCpsLive('sip:' . $username) : 0,
            'unlimited_channels' => $maxCh < 0,
            'unlimited_cps' => $maxCps < 0,
        ];
    }

    /**
     * Live trunk snapshot for dashboard attention (does not bump CPS).
     *
     * @return array{
     *   trunk_id:int,
     *   max_channels:int,
     *   max_cps:int,
     *   using:int,
     *   cps:int,
     *   unlimited_channels:bool,
     *   unlimited_cps:bool
     * }
     */
    public function snapshotTrunk(int $trunkId): array
    {
        $limits = $trunkId > 0 ? $this->trunkLimits($trunkId) : null;
        $maxCh = (int) ($limits['max_channels'] ?? -1);
        $maxCps = (int) ($limits['max_cps'] ?? -1);
        if ($maxCps === 0) {
            $maxCps = 1;
        }
        $using = $trunkId > 0 ? $this->countTrunkDialogs($trunkId) : 0;
        return [
            'trunk_id' => $trunkId,
            'max_channels' => $maxCh,
            'max_cps' => $maxCps,
            'using' => $using,
            'cps' => $trunkId > 0 ? $this->peekCpsLive('trunk:' . $trunkId) : 0,
            'unlimited_channels' => $maxCh < 0,
            'unlimited_cps' => $maxCps < 0,
        ];
    }

    /**
     * Count one outbound INVITE for live CPS meters (always, even when limits are unlimited).
     * Safe to call once per dial-invite prepare.
     */
    public function noteInvite(string $username): int
    {
        $username = strtolower(trim($username));
        if ($username !== '') {
            $this->bumpCps('sip:' . $username);
        }
        return $this->bumpCps('global');
    }

    /**
     * Fire N authorize attempts as fast as possible (CPS stress). Does bump CPS buckets.
     *
     * @return array{attempts:int,allowed:int,denied:int,first_deny:?string,samples:list<array{allow:bool,reason:string}>}
     */
    public function burstSipUser(string $username, int $attempts): array
    {
        $attempts = max(1, min(200, $attempts));
        $allowed = 0;
        $denied = 0;
        $firstDeny = null;
        $samples = [];
        for ($i = 0; $i < $attempts; $i++) {
            $res = $this->authorizeSipUser($username);
            if ($res['allow']) {
                $allowed++;
            } else {
                $denied++;
                $firstDeny ??= $res['reason'];
            }
            if ($i < 20 || !$res['allow']) {
                $samples[] = $res;
            }
        }
        return [
            'attempts' => $attempts,
            'allowed' => $allowed,
            'denied' => $denied,
            'first_deny' => $firstDeny,
            'samples' => $samples,
        ];
    }

    /**
     * @param array{max_channels?:int,max_cps?:int}|null $preloaded Optional limits from a prior trunk SELECT
     * @return array{allow:bool,reason:string}
     */
    public function authorizeTrunk(int $trunkId, ?array $preloaded = null): array
    {
        if ($trunkId <= 0) {
            return ['allow' => true, 'reason' => 'skip-empty-trunk'];
        }

        $limits = $preloaded;
        if ($limits === null) {
            $limits = $this->trunkLimits($trunkId);
        }
        if ($limits === null) {
            return ['allow' => true, 'reason' => 'no-trunk'];
        }

        $maxCh = (int) ($limits['max_channels'] ?? -1);
        $maxCps = (int) ($limits['max_cps'] ?? -1);
        if ($maxCps === 0) {
            $maxCps = 1;
        }

        if ($maxCps >= 0) {
            $cps = $this->bumpCps('trunk:' . $trunkId);
            if ($cps > $maxCps) {
                return ['allow' => false, 'reason' => "cps {$cps}>{$maxCps}"];
            }
        }

        if ($maxCh >= 0) {
            // tid dlg_val may already be set for this dialog — treat as inclusive of self.
            $using = $this->countTrunkDialogs($trunkId);
            if ($using > $maxCh) {
                return ['allow' => false, 'reason' => "channels {$using}>{$maxCh}"];
            }
        }

        return ['allow' => true, 'reason' => 'ok'];
    }

    /** @return array{max_channels:int,max_cps:int}|null */
    private function sipLimits(string $username): ?array
    {
        $snap = DialSnapshotCache::sipByUsername($username);
        if (is_array($snap) && (string) ($snap['status'] ?? '') === 'active') {
            return [
                'max_channels' => (int) ($snap['max_channels'] ?? -1),
                'max_cps' => (int) ($snap['max_cps'] ?? -1),
            ];
        }
        try {
            $st = $this->portalDb->prepare(
                "SELECT max_channels, max_cps FROM sip_accounts
                 WHERE LOWER(username) = ? AND status = 'active' LIMIT 1"
            );
            $st->execute([$username]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return [
                    'max_channels' => (int) ($row['max_channels'] ?? -1),
                    'max_cps' => (int) ($row['max_cps'] ?? -1),
                ];
            }
        } catch (\Throwable) {
        }

        $os = $this->opensips();
        if ($os === null) {
            return null;
        }
        try {
            $st = $os->prepare(
                'SELECT max_channels, max_cps FROM ownswitch_sip WHERE LOWER(username) = ? LIMIT 1'
            );
            $st->execute([$username]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return null;
            }
            return [
                'max_channels' => (int) ($row['max_channels'] ?? -1),
                'max_cps' => (int) ($row['max_cps'] ?? -1),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{max_channels:int,max_cps:int}|null */
    private function trunkLimits(int $trunkId): ?array
    {
        $snap = DialSnapshotCache::trunk($trunkId);
        if (is_array($snap) && (string) ($snap['status'] ?? '') === 'active') {
            return [
                'max_channels' => (int) ($snap['max_channels'] ?? -1),
                'max_cps' => (int) ($snap['max_cps'] ?? -1),
            ];
        }
        try {
            $st = $this->portalDb->prepare(
                "SELECT max_channels, max_cps FROM carrier_trunks WHERE id = ? AND status = 'active' LIMIT 1"
            );
            $st->execute([$trunkId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return null;
            }
            return [
                'max_channels' => (int) ($row['max_channels'] ?? -1),
                'max_cps' => (int) ($row['max_cps'] ?? -1),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    private function countSipDialogs(string $username): int
    {
        $username = strtolower(trim($username));
        if ($username === '') {
            return 0;
        }
        // Live dialogs live in OpenSIPS memory. This install stores dlg vars on the
        // dialog row and has no dialog_vars table, so a SQL count always returned 0
        // and concurrent-call limits never fired. Count os_src from MI instead.
        $live = $this->countSipDialogsMi($username);
        if ($live !== null) {
            return $live;
        }
        return $this->countSipDialogsDb($username);
    }

    private function countSipDialogsMi(string $username): ?int
    {
        try {
            // INVITE path must stay short. The shared MI helper waits at least 2s.
            $reply = $this->miDlgListCtx();
            if ($reply === null || isset($reply['error'])) {
                return null;
            }
            $dialogs = $this->extractMiDialogs($reply);
            if ($dialogs === null) {
                return null;
            }
            $n = 0;
            foreach ($dialogs as $dialog) {
                if (!is_array($dialog)) {
                    continue;
                }
                $state = (int) ($dialog['state'] ?? $dialog['State'] ?? 0);
                if ($state === 5) {
                    continue;
                }
                if ($this->dialogSipUser($dialog) === $username) {
                    $n++;
                }
            }
            return $n;
        } catch (\Throwable $e) {
            error_log('[ownswitch] sip dialog MI count: ' . $e->getMessage());
            return null;
        }
    }

    /** @return array<string,mixed>|null */
    private function miDlgListCtx(): ?array
    {
        $cfg = (array) \Ownswitch\App::config('app.integrations.opensips', []);
        $urls = [];
        $mi = trim((string) ($cfg['mi_url'] ?? ''));
        if ($mi !== '') {
            $urls[] = $mi;
        }
        foreach (['http://127.0.0.1:8888/mi', 'http://127.0.0.1:8888/'] as $fallback) {
            if (!in_array($fallback, $urls, true)) {
                $urls[] = $fallback;
            }
        }
        $payload = json_encode(['jsonrpc' => '2.0', 'method' => 'dlg_list_ctx', 'id' => 1], JSON_THROW_ON_ERROR);
        foreach ($urls as $url) {
            $ctx = stream_context_create(['http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'timeout' => 0.35,
                'ignore_errors' => true,
                'content' => $payload,
            ]]);
            $raw = @file_get_contents($url, false, $ctx);
            if (!is_string($raw) || $raw === '') {
                continue;
            }
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return null;
    }

    /**
     * @param array<string,mixed> $reply
     * @return list<array<string,mixed>>|null null when the payload is not a dialog list
     */
    private function extractMiDialogs(array $reply): ?array
    {
        $result = $reply['result'] ?? $reply['Result'] ?? $reply;
        if ($result === '' || $result === []) {
            return [];
        }
        if (!is_array($result)) {
            return null;
        }
        foreach (['Dialogs', 'dialogs', 'Dialog', 'dialog'] as $key) {
            if (!array_key_exists($key, $result)) {
                continue;
            }
            $list = $result[$key];
            if ($list === [] || $list === null) {
                return [];
            }
            if (!is_array($list)) {
                return null;
            }
            if (isset($list['callid']) || isset($list['Call-ID']) || isset($list['state'])) {
                return [$list];
            }
            $out = [];
            foreach ($list as $row) {
                if (is_array($row)) {
                    $out[] = $row;
                }
            }
            return $out;
        }
        if (isset($result[0]) && is_array($result[0])) {
            $out = [];
            foreach ($result as $row) {
                if (is_array($row)) {
                    $out[] = $row;
                }
            }
            return $out;
        }
        return null;
    }

    /** @param array<string,mixed> $dialog */
    private function dialogSipUser(array $dialog): string
    {
        $bags = [];
        if (isset($dialog['context']) && is_array($dialog['context'])) {
            $bags[] = $dialog['context'];
            if (isset($dialog['context']['values']) && is_array($dialog['context']['values'])) {
                $bags[] = $dialog['context']['values'];
            }
        }
        foreach (['values', 'vals', 'vars'] as $key) {
            if (isset($dialog[$key]) && is_array($dialog[$key])) {
                $bags[] = $dialog[$key];
            }
        }
        foreach ($bags as $vals) {
            if (isset($vals['os_src']) && (is_string($vals['os_src']) || is_numeric($vals['os_src']))) {
                return strtolower(trim((string) $vals['os_src']));
            }
            if (!is_array($vals)) {
                continue;
            }
            foreach ($vals as $row) {
                if (!is_array($row)) {
                    continue;
                }
                if (isset($row['os_src']) && (is_string($row['os_src']) || is_numeric($row['os_src']))) {
                    return strtolower(trim((string) $row['os_src']));
                }
                $name = (string) ($row['name'] ?? $row['key'] ?? '');
                if ($name === 'os_src') {
                    return strtolower(trim((string) ($row['value'] ?? '')));
                }
            }
        }
        return '';
    }

    private function countSipDialogsDb(string $username): int
    {
        $os = $this->opensips();
        if ($os === null || !$this->opensipsHasTable('dialog')) {
            return 0;
        }
        try {
            if ($this->opensipsHasTable('dialog_vars')) {
                $st = $os->prepare(
                    "SELECT COUNT(DISTINCT CONCAT(dialog.hash_entry, ':', dialog.hash_id))
                     FROM dialog
                     INNER JOIN dialog_vars ON dialog_vars.hash_entry = dialog.hash_entry
                       AND dialog_vars.hash_id = dialog.hash_id
                     WHERE dialog_vars.dialog_key = 'os_src'
                       AND LOWER(dialog_vars.dialog_value) = ?"
                );
                $st->execute([$username]);
                return max(0, (int) $st->fetchColumn());
            }
            $cols = [];
            foreach ($os->query('SHOW COLUMNS FROM dialog') ?: [] as $col) {
                $cols[] = (string) ($col['Field'] ?? '');
            }
            if (in_array('vars', $cols, true)) {
                $st = $os->prepare(
                    "SELECT COUNT(*) FROM dialog
                     WHERE state < 5 AND LOWER(CAST(vars AS CHAR)) LIKE ?"
                );
                $st->execute(['%os_src%' . $username . '%']);
                return max(0, (int) $st->fetchColumn());
            }
        } catch (\Throwable) {
        }
        return 0;
    }

    private function countTrunkDialogs(int $trunkId): int
    {
        $os = $this->opensips();
        if ($os === null || !$this->opensipsHasTable('dialog_vars')) {
            return 0;
        }
        try {
            $st = $os->prepare(
                "SELECT COUNT(DISTINCT CONCAT(dialog.hash_entry, ':', dialog.hash_id))
                 FROM dialog
                 INNER JOIN dialog_vars ON dialog_vars.hash_entry = dialog.hash_entry
                   AND dialog_vars.hash_id = dialog.hash_id
                 WHERE dialog_vars.dialog_key = 'tid'
                   AND dialog_vars.dialog_value = ?"
            );
            $st->execute([(string) $trunkId]);
            return max(0, (int) $st->fetchColumn());
        } catch (\Throwable) {
            return 0;
        }
    }

    private function countLabDialogs(string $username): int
    {
        try {
            return (new LabDialogService($this->portalDb))->countForSip($username);
        } catch (\Throwable) {
            return 0;
        }
    }

    /** Read current-second CPS without incrementing. */
    public function peekCps(string $key): int
    {
        return $this->peekCpsAt($key, time());
    }

    /**
     * Live meter: max(current second, previous second) so 2s UI polls rarely flash 0 at the boundary.
     */
    public function peekCpsLive(string $key): int
    {
        $now = time();
        return max($this->peekCpsAt($key, $now), $this->peekCpsAt($key, $now - 1));
    }

    private function peekCpsAt(string $key, int $epoch): int
    {
        $bucket = $key . ':' . $epoch;
        $fromRedis = null;
        $redis = $this->redis();
        if ($redis !== null) {
            try {
                $n = $redis->get('ownswitch:cps:' . $bucket);
                // false = key missing — fall through to file (diald may meter on disk
                // when its Redis connect failed once and cached null for the worker life).
                if ($n !== false && $n !== null) {
                    $fromRedis = max(0, (int) $n);
                }
            } catch (\Throwable) {
            }
        }
        $fromFile = 0;
        $file = $this->cpsFile($bucket);
        if ($file !== null && is_file($file)) {
            $raw = @file_get_contents($file);
            $fromFile = max(0, (int) trim((string) $raw));
        }
        if ($fromRedis === null) {
            return $fromFile;
        }
        return max($fromRedis, $fromFile);
    }

    /** Increment 1-second CPS bucket; returns count in current second. */
    private function bumpCps(string $key): int
    {
        $bucket = $key . ':' . time();
        $redis = $this->redis();
        if ($redis !== null) {
            try {
                $n = (int) $redis->incr('ownswitch:cps:' . $bucket);
                if ($n === 1) {
                    $redis->expire('ownswitch:cps:' . $bucket, 3);
                }
                return $n;
            } catch (\Throwable) {
            }
        }

        // File fallback — prefer /run/ownswitch (writable by diald + php-fpm ownswitch).
        $file = $this->cpsFile($bucket, true);
        if ($file === null) {
            return 1;
        }
        $fp = @fopen($file, 'c+');
        if ($fp === false) {
            return 1;
        }
        try {
            flock($fp, LOCK_EX);
            $raw = stream_get_contents($fp);
            $n = max(0, (int) trim((string) $raw)) + 1;
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) $n);
            flock($fp, LOCK_UN);
            @chmod($file, 0660);
            $this->gcCpsFiles();
            return $n;
        } finally {
            fclose($fp);
        }
    }

    /** Drop stale per-second CPS files so /run tmpfs cannot fill (breaks sudo / Update). */
    private function gcCpsFiles(): void
    {
        static $last = 0;
        $now = time();
        if ($now - $last < 5) {
            return;
        }
        $last = $now;
        $dir = $this->cpsDir(false);
        if ($dir === null) {
            return;
        }
        $dh = @opendir($dir);
        if ($dh === false) {
            return;
        }
        $cutoff = $now - 5;
        $n = 0;
        while (($name = readdir($dh)) !== false) {
            if ($name === '.' || $name === '..' || !str_ends_with($name, '.cnt')) {
                continue;
            }
            $path = $dir . '/' . $name;
            $mt = @filemtime($path);
            if ($mt !== false && $mt < $cutoff) {
                @unlink($path);
            }
            // Bound work per call under heavy traffic.
            if (++$n >= 400) {
                break;
            }
        }
        closedir($dh);
    }

    /** Shared CPS counter directory for diald + portal (same user ownswitch). */
    private function cpsDir(bool $create = false): ?string
    {
        foreach (['/run/ownswitch/cps', '/var/lib/ownswitch/cps', '/dev/shm/ownswitch-cps', sys_get_temp_dir() . '/ownswitch-cps'] as $dir) {
            if (is_dir($dir)) {
                // Skip opensips-owned 750 dirs — portal (ownswitch) cannot peek those meters.
                if ($this->cpsDirUsable($dir)) {
                    return $dir;
                }
                continue;
            }
            if ($create && @mkdir($dir, 0770, true)) {
                @chmod($dir, 0770);
                return $dir;
            }
        }
        return null;
    }

    private function cpsDirUsable(string $dir): bool
    {
        if (!is_writable($dir)) {
            return false;
        }
        $dh = @opendir($dir);
        if ($dh === false) {
            return false;
        }
        closedir($dh);
        return true;
    }

    private function cpsFile(string $bucket, bool $createDir = false): ?string
    {
        $dir = $this->cpsDir($createDir);
        if ($dir === null) {
            return null;
        }
        return $dir . '/' . preg_replace('/[^A-Za-z0-9_.:-]/', '_', $bucket) . '.cnt';
    }

    private function opensips(): ?PDO
    {
        if ($this->opensipsDb instanceof PDO) {
            return $this->opensipsDb;
        }
        try {
            $prov = \Ownswitch\Integrations\OpenSIPS\OpensipsProvisioner::fromConfig();
            $this->opensipsDb = $prov->pdo();
            return $this->opensipsDb;
        } catch (\Throwable) {
            return null;
        }
    }

    private function opensipsHasTable(string $table): bool
    {
        $os = $this->opensips();
        if ($os === null) {
            return false;
        }
        try {
            $st = $os->query(
                "SELECT 1 FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = " . $os->quote($table) . " LIMIT 1"
            );
            return (bool) $st?->fetchColumn();
        } catch (\Throwable) {
            return false;
        }
    }

    private static ?\Redis $redis = null;
    private static int $redisNextTryAt = 0;

    private function redis(): ?\Redis
    {
        if (self::$redis instanceof \Redis) {
            return self::$redis;
        }
        // diald workers are long-lived — retry Redis after a miss (was permanently cached null).
        if (time() < self::$redisNextTryAt) {
            return null;
        }
        self::$redisNextTryAt = time() + 5;
        if (!class_exists(\Redis::class)) {
            return null;
        }
        try {
            $host = (string) \Ownswitch\App::config('app.redis.host', '127.0.0.1');
            $port = (int) \Ownswitch\App::config('app.redis.port', 6379);
            $pass = (string) \Ownswitch\App::config('app.redis.password', '');
            $r = new \Redis();
            if (!$r->connect($host, $port, 0.2)) {
                return null;
            }
            if ($pass !== '') {
                if ($r->auth($pass) === false) {
                    return null;
                }
            }
            // CPS/hot-cache DB (diald + portal). Fail closed so bump/peek use files instead
            // of a connected-but-unauthed client that always returns empty.
            if ($r->select(2) === false) {
                return null;
            }
            self::$redis = $r;
            return self::$redis;
        } catch (\Throwable) {
            self::$redis = null;
            return null;
        }
    }
}
