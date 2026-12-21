<?php

declare(strict_types=1);

/**
 * Persistent dial helper daemon (warm opcache + per-worker PDO).
 *
 * Prefork workers accept on one unix socket. Avoids PHP CLI bootstrap per INVITE.
 *
 * Protocol: one request line, one response line.
 *   INVITE <user> <dst>
 *   GATE <user> <dst> <trunk_id> [cidg]
 *   PROFILE <user>
 *   IPRESOLVE <source_ip> <dialed>
 *   SIPLIM <user>
 *   CIDPICK <user> <dst>
 *   CLI <user> <cli_digits>
 *   PING
 *
 * Response:
 *   OK <payload...>
 *   ERR <payload...>
 */

$root = dirname(__DIR__);
require $root . '/app/bootstrap.php';

use Ownswitch\App;
use Ownswitch\Services\Billing\RateCapService;
use Ownswitch\Services\Billing\RateResolver;
use Ownswitch\Services\Dial\CallLimitService;
use Ownswitch\Services\Dial\CallerIdPickerService;
use Ownswitch\Services\Dial\DialHotCache;
use Ownswitch\Services\Dial\DialInviteService;
use Ownswitch\Services\Dial\DialTrunkGateService;
use Ownswitch\Services\Dial\IpSipUserResolver;
use Ownswitch\Services\Settings\SettingsService;
use Ownswitch\Support\DstFormat;
use Ownswitch\Support\MediaPolicy;

$sock = getenv('OWNSWITCH_DIALD_SOCK') ?: '/run/ownswitch/diald.sock';
$envWorkers = getenv('OWNSWITCH_DIALD_WORKERS');
if ($envWorkers !== false && trim((string) $envWorkers) !== '') {
    $workers = max(1, min(16, (int) $envWorkers));
} else {
    // Auto-scale: ~2 workers per CPU (2–16). Override with OWNSWITCH_DIALD_WORKERS.
    $ncpu = (int) trim((string) (@shell_exec('nproc 2>/dev/null') ?: '1'));
    if ($ncpu < 1) {
        $ncpu = 1;
    }
    $workers = max(2, min(16, $ncpu * 2));
}
@mkdir(dirname($sock), 0775, true);
if (file_exists($sock)) {
    @unlink($sock);
}

$server = stream_socket_server('unix://' . $sock, $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "diald listen failed: {$errno} {$errstr}\n");
    exit(1);
}
@chmod($sock, 0666);
fwrite(STDERR, "diald listening on {$sock} workers={$workers}\n");

function diald_pdo_alive(\PDO $pdo): bool
{
    try {
        $pdo->query('SELECT 1');
        return true;
    } catch (\Throwable) {
        return false;
    }
}

/**
 * @return array{0:callable(string): array{0:string,1:int},1:callable(bool=): void}
 */
function diald_build_handler(): array
{
    // Mutable worker state so we can rebuild PDO after MySQL gone-away.
    $state = new \stdClass();
    $rebuild = static function () use ($state): void {
        App::setDb(null);
        DialHotCache::clearLocal();
        $state->pdo = App::db();
        $settings = new SettingsService($state->pdo);
        $rates = new RateResolver($state->pdo, $settings);
        $state->limits = new CallLimitService($state->pdo);
        $cids = new CallerIdPickerService($state->pdo);
        $state->invite = new DialInviteService($state->pdo, $rates, $state->limits, $cids);
        $state->gate = new DialTrunkGateService(
            $state->pdo,
            new RateCapService($state->pdo, $rates),
            $state->limits,
            $cids,
            $settings
        );
    };
    $rebuild();
    $state->dbOkAt = time();

    // Ping keeps the idle link inside MySQL wait_timeout. A dead link is replaced
    // before the next dial command uses it.
    $ensureDb = static function (bool $force = false) use ($state, $rebuild): void {
        if (!$force && (time() - (int) ($state->dbOkAt ?? 0)) < 5) {
            return;
        }
        if (isset($state->pdo) && $state->pdo instanceof \PDO && diald_pdo_alive($state->pdo)) {
            $state->dbOkAt = time();
            return;
        }
        try {
            $rebuild();
            $state->dbOkAt = time();
            fwrite(STDERR, "diald mysql reconnected\n");
        } catch (\Throwable $e) {
            fwrite(STDERR, 'diald mysql reconnect failed: ' . substr($e->getMessage(), 0, 160) . "\n");
        }
    };

    $handle = static function (string $line) use ($state, $rebuild, $ensureDb): array {
        $ensureDb();
        $line = trim($line);
        if ($line === '' || str_starts_with($line, 'PING')) {
            return ['PONG', 1];
        }
        $parts = preg_split('/\s+/', $line) ?: [];
        $cmd = strtoupper((string) ($parts[0] ?? ''));

        if ($cmd === 'INVITE') {
            $user = (string) ($parts[1] ?? '');
            $dst = (string) ($parts[2] ?? '');
            $srcIp = (string) ($parts[3] ?? '');
            $res = $state->invite->prepare($user, $dst, $srcIp !== '' ? $srcIp : null);
            // Stale PDO can surface as no_customer, or as a failed wallet read.
            // A failed wallet read must reconnect and retry. It is not a zero balance.
            $deny = (string) ($res['deny'] ?? '');
            if (!$res['ok'] && in_array($deny, ['no_customer', 'no_user', 'wallet_unavailable'], true)) {
                $acctKey = 'acct:' . strtolower($user);
                DialHotCache::forget($acctKey);
                if ($deny === 'wallet_unavailable' || !diald_pdo_alive($state->pdo)) {
                    $rebuild();
                }
                $res = $state->invite->prepare($user, $dst, $srcIp !== '' ? $srcIp : null);
            }
            $f = $res['fields'];
            $partsOut = [];
            foreach ($f as $k => $v) {
                $v = (string) $v;
                if ($v === '' || str_contains($v, ';') || str_contains($v, ' ')) {
                    continue;
                }
                $partsOut[] = $k . '=' . $v;
            }
            $payload = implode(';', $partsOut);
            if (!$res['ok']) {
                // Keep a single DENY token (no "DENY reason key=val" soup) so OpenSIPS
                // failure matching stays reliable if exec exit-code is ignored.
                $deny = preg_replace('/[^A-Za-z0-9_.\-]/', '_', (string) ($res['deny'] ?? 'deny')) ?: 'deny';
                return ['DENY ' . $deny, 0];
            }
            return [$payload, 1];
        }

        if ($cmd === 'IPRESOLVE') {
            $ip = trim((string) ($parts[1] ?? ''));
            $dst = trim((string) ($parts[2] ?? ''));
            // Never emit empty name= values — OpenSIPS param.value parse fails on "prefix=" / "user=".
            $empty = 'reason=none;candidates=0';
            try {
                $hit = (new IpSipUserResolver($state->pdo))->resolve($ip, $dst);
            } catch (\Throwable) {
                if (!diald_pdo_alive($state->pdo)) {
                    $rebuild();
                    try {
                        $hit = (new IpSipUserResolver($state->pdo))->resolve($ip, $dst);
                    } catch (\Throwable) {
                        return [$empty, 1];
                    }
                } else {
                    return [$empty, 1];
                }
            }
            if ($hit === null) {
                return [$empty, 1];
            }
            $user = preg_replace('/[^A-Za-z0-9_.\-]/', '', (string) ($hit['user'] ?? '')) ?? '';
            $reason = preg_replace('/[^A-Za-z0-9_.\-]/', '', (string) ($hit['reason'] ?? 'none')) ?? 'none';
            $pfx = preg_replace('/\D+/', '', (string) ($hit['prefix'] ?? '')) ?? '';
            $chunks = [
                'reason=' . $reason,
                'candidates=' . (int) ($hit['candidates'] ?? 0),
            ];
            if ($user !== '') {
                array_unshift($chunks, 'user=' . $user);
            }
            if ($pfx !== '') {
                $chunks[] = 'prefix=' . $pfx;
            }
            return [implode(';', $chunks), 1];
        }

        if ($cmd === 'GATE') {
            $user = (string) ($parts[1] ?? '');
            $dst = (string) ($parts[2] ?? '');
            $tid = (int) preg_replace('/\D+/', '', (string) ($parts[3] ?? '0'));
            $cidg = (int) preg_replace('/\D+/', '', (string) ($parts[4] ?? '0'));
            $res = $state->gate->authorize($user !== '' ? $user : null, $dst, $tid, $cidg);
            if (!$res['ok']) {
                $cls = (string) ($res['deny_class'] ?? 'DENY_TRUNK');
                $reason = (string) ($res['deny'] ?? $res['reason'] ?? 'deny');
                return [$cls . ' ' . $reason, 1];
            }
            $cid = preg_replace('/[^0-9+]/', '', (string) ($res['trunk_cid'] ?? '')) ?? '';
            $reason = preg_replace('/[^A-Za-z0-9_.\-]/', '_', (string) $res['reason']) ?? 'ok';
            // Never emit empty trunk_cid= — OpenSIPS {param.value} errors and floods logs.
            $gateParts = [
                'reason=' . $reason,
                'has_trunkcap=' . (int) $res['has_trunkcap'],
                'has_trklim=' . (int) $res['has_trklim'],
                'has_trunkcidg=' . (int) $res['has_trunkcidg'],
            ];
            if ($cid !== '') {
                $gateParts[] = 'trunk_cid=' . $cid;
            }
            return [implode(';', $gateParts), 1];
        }

        if ($cmd === 'PROFILE') {
            $user = preg_replace('/[^A-Za-z0-9_.\-]/', '', (string) ($parts[1] ?? '')) ?? '';
            // Omit empty cid= (OpenSIPS param parser treats "cid=" as a hard ERROR).
            $empty = 'dncid=0;cid_mode=passthrough;media=relay;dtmf=1;allow=1;cidmin=0;cidmax=0;dstfmt=as_is';
            if ($user === '') {
                return [$empty, 1];
            }
            $cacheKey = 'prof:' . strtolower($user);
            $row = \Ownswitch\Services\Dial\DialSnapshotCache::sipByUsername($user);
            $fromSnap = is_array($row);
            if (!$fromSnap) {
                $cached = DialHotCache::get($cacheKey);
                if (is_string($cached) && $cached !== '' && !str_contains($cached, 'cid=;') && !str_ends_with($cached, 'cid=')) {
                    return [$cached, 1];
                }
                try {
                    $st = $state->pdo->prepare(
                        "SELECT s.dnc_group_id, s.caller_id_mode, s.caller_id, s.media_policy, s.dtmf_pass,
                                s.cid_min_len, s.cid_max_len, s.dst_format, s.status, s.customer_id,
                                c.status AS customer_status
                         FROM sip_accounts s
                         LEFT JOIN customers c ON c.id = s.customer_id
                         WHERE s.username = ? LIMIT 1"
                    );
                    $st->execute([$user]);
                    $row = $st->fetch(\PDO::FETCH_ASSOC);
                } catch (\Throwable) {
                    return [$empty, 1];
                }
            }
            if (!is_array($row) || ($row['status'] ?? '') !== 'active') {
                $out = 'dncid=0;cid_mode=passthrough;media=relay;dtmf=1;allow=0;cidmin=0;cidmax=0;dstfmt=as_is';
                if (!$fromSnap) {
                    DialHotCache::set($cacheKey, $out, 15);
                }
                return [$out, 1];
            }
            $allow = \Ownswitch\Support\CustomerAccountStatus::allowsDialing(
                (string) ($row['customer_status'] ?? '')
            ) ? 1 : 0;
            $dncid = max(0, (int) ($row['dnc_group_id'] ?? 0));
            $mode = strtolower(trim((string) ($row['caller_id_mode'] ?? '')));
            $cid = trim((string) ($row['caller_id'] ?? ''));
            if ($mode === '' || $mode === 'auto') {
                $mode = $cid !== '' ? 'fixed' : 'passthrough';
            }
            if (!in_array($mode, ['passthrough', 'fixed', 'display_name'], true)) {
                $mode = 'passthrough';
            }
            try {
                $media = MediaPolicy::resolve(
                    isset($row['media_policy']) ? (string) $row['media_policy'] : null,
                    $state->pdo
                );
            } catch (\Throwable) {
                $media = 'relay';
            }
            if (!in_array($media, ['direct', 'relay', 'record'], true)) {
                $media = 'relay';
            }
            $dtmf = strtolower(trim((string) ($row['dtmf_pass'] ?? 'yes')));
            $dtmfBit = in_array($dtmf, ['0', 'no', 'false', 'off'], true) ? 0 : 1;
            $cidmin = max(0, (int) ($row['cid_min_len'] ?? 0));
            $cidmax = max(0, (int) ($row['cid_max_len'] ?? 0));
            $dstfmt = DstFormat::wireCode((string) ($row['dst_format'] ?? 'as_is'));
            $cidDigits = preg_replace('/[^0-9+]/', '', $cid) ?? '';
            $profParts = [
                'dncid=' . $dncid,
                'cid_mode=' . $mode,
                'media=' . $media,
                'dtmf=' . $dtmfBit,
                'allow=' . $allow,
                'cidmin=' . $cidmin,
                'cidmax=' . $cidmax,
                'dstfmt=' . $dstfmt,
            ];
            if ($cidDigits !== '') {
                $profParts[] = 'cid=' . $cidDigits;
            }
            $out = implode(';', $profParts);
            if (!$fromSnap) {
                DialHotCache::set($cacheKey, $out, 20);
            }
            return [$out, 1];
        }

        if ($cmd === 'SIPLIM') {
            $user = (string) ($parts[1] ?? '');
            // INVITE prepare already called noteInvite(); enforce only.
            $res = $state->limits->authorizeSipUser($user, false);
            return [$res['allow'] ? 'ALLOW' : ('DENY ' . $res['reason']), $res['allow'] ? 1 : 0];
        }

        if ($cmd === 'CIDPICK') {
            $user = (string) ($parts[1] ?? '');
            $dst = (string) ($parts[2] ?? '');
            $prep = $state->invite->prepare($user, $dst !== '' ? $dst : '000');
            $sipCid = (string) ($prep['fields']['sip_cid'] ?? '');
            return [$sipCid !== '' ? $sipCid : '', 1];
        }

        if ($cmd === 'CLI') {
            $user = preg_replace('/[^A-Za-z0-9_.\-]/', '', (string) ($parts[1] ?? '')) ?? '';
            $cli = preg_replace('/\D+/', '', (string) ($parts[2] ?? '')) ?? '';
            if ($user === '' || $cli === '' || strlen($cli) < 3) {
                return ['ALLOW skip', 1];
            }
            $snapSip = \Ownswitch\Services\Dial\DialSnapshotCache::sipByUsername($user);
            if (is_array($snapSip)) {
                $sipId = (int) ($snapSip['id'] ?? 0);
                if ($sipId <= 0) {
                    return ['ALLOW no-sip', 1];
                }
                $hit = \Ownswitch\Services\Dial\DialSnapshotCache::cliRestricted($sipId, $cli);
                if ($hit === true) {
                    return ['DENY CLI restricted', 0];
                }
                if ($hit === false) {
                    return ['ALLOW ok', 1];
                }
            }
            $cacheKey = 'cli:' . strtolower($user) . ':' . $cli;
            $cached = DialHotCache::get($cacheKey);
            if ($cached === 'ALLOW') {
                return ['ALLOW ok', 1];
            }
            if ($cached === 'DENY') {
                return ['DENY CLI restricted', 0];
            }
            try {
                $st = $state->pdo->prepare('SELECT id FROM sip_accounts WHERE username = ? LIMIT 1');
                $st->execute([$user]);
                $sipId = (int) ($st->fetchColumn() ?: 0);
                if ($sipId <= 0) {
                    DialHotCache::set($cacheKey, 'ALLOW', 30);
                    return ['ALLOW no-sip', 1];
                }
                $st = $state->pdo->prepare(
                    'SELECT 1
                     FROM sip_account_cli_restrictions a
                     INNER JOIN cli_restriction_numbers n ON n.cli_restriction_id = a.cli_restriction_id
                     INNER JOIN cli_restrictions g ON g.id = a.cli_restriction_id AND g.status = \'active\'
                     WHERE a.sip_account_id = ?
                       AND n.cli_digits = ?
                     LIMIT 1'
                );
                $st->execute([$sipId, $cli]);
                if ($st->fetchColumn()) {
                    DialHotCache::set($cacheKey, 'DENY', 15);
                    return ['DENY CLI restricted', 0];
                }
            } catch (\Throwable) {
                // Fail open (same as empty lists) so dial path stays available.
                return ['ALLOW err', 1];
            }
            DialHotCache::set($cacheKey, 'ALLOW', 30);
            return ['ALLOW ok', 1];
        }

        return ['ERR unknown_cmd', 0];
    };

    return [$handle, $ensureDb];
}

$running = true;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
}

$workerMain = static function ($server) use (&$running): void {
    [$handle, $ensureDb] = diald_build_handler();
    $lastPing = time();
    while ($running) {
        $read = [$server];
        $write = null;
        $except = null;
        $n = @stream_select($read, $write, $except, 1);
        // MySQL wait_timeout on this server is hours. A 60s ping keeps the link open while idle.
        if ((time() - $lastPing) >= 60) {
            $ensureDb(true);
            $lastPing = time();
        }
        if ($n === false || $n === 0) {
            continue;
        }
        $conn = @stream_socket_accept($server, 0);
        if ($conn === false) {
            continue;
        }
        stream_set_timeout($conn, 2);
        $req = fgets($conn, 4096);
        if ($req === false) {
            fclose($conn);
            continue;
        }
        try {
            [$payload, $ok] = $handle($req);
        } catch (\Throwable $e) {
            $payload = 'ERR ' . substr($e->getMessage(), 0, 120);
            $ok = 0;
        }
        $prefix = $ok ? 'OK ' : 'ERR ';
        fwrite($conn, $prefix . str_replace(["\r", "\n"], ['', ''], $payload) . "\n");
        fclose($conn);
    }
};

if (!function_exists('pcntl_fork') || $workers <= 1) {
    $workerMain($server);
} else {
    $pids = [];
    for ($i = 0; $i < $workers; $i++) {
        $pid = pcntl_fork();
        if ($pid === -1) {
            fwrite(STDERR, "diald fork failed\n");
            continue;
        }
        if ($pid === 0) {
            if (function_exists('pcntl_signal')) {
                pcntl_signal(SIGTERM, static function () use (&$running): void {
                    $running = false;
                });
                pcntl_signal(SIGINT, static function () use (&$running): void {
                    $running = false;
                });
            }
            $workerMain($server);
            exit(0);
        }
        $pids[] = $pid;
    }
    if (function_exists('pcntl_signal')) {
        pcntl_signal(SIGTERM, static function () use (&$running, $pids): void {
            $running = false;
            foreach ($pids as $p) {
                @posix_kill($p, SIGTERM);
            }
        });
        pcntl_signal(SIGINT, static function () use (&$running, $pids): void {
            $running = false;
            foreach ($pids as $p) {
                @posix_kill($p, SIGTERM);
            }
        });
    }
    while ($running) {
        $exited = pcntl_wait($status);
        if ($exited > 0 && $running) {
            // restart one worker
            $pid = pcntl_fork();
            if ($pid === 0) {
                $workerMain($server);
                exit(0);
            }
            if ($pid > 0) {
                $pids[] = $pid;
            }
        }
        usleep(100000);
    }
    foreach ($pids as $p) {
        @posix_kill($p, SIGTERM);
    }
}

@fclose($server);
@unlink($sock);
fwrite(STDERR, "diald stopped\n");
exit(0);
