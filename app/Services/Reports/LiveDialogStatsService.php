<?php

declare(strict_types=1);

namespace Ownswitch\Services\Reports;

use Ownswitch\Integrations\OpenSIPS\OpensipsProvisioner;
use PDO;

/** Live OpenSIPS dialogs grouped by customer / trunk, plus today's ASR/ACD from CDRs. */
final class LiveDialogStatsService
{
    public function __construct(private PDO $pdo)
    {
    }

    private string $reportTz = 'UTC';

    /**
     * @return array{dialogs:list<array<string,mixed>>,error:?string}
     */
    public function dialogs(): array
    {
        $prov = OpensipsProvisioner::fromConfig();
        if (!$prov->enabled()) {
            return ['dialogs' => [], 'error' => 'OpenSIPS is not configured (DB / MI).'];
        }
        try {
            $out = [];
            foreach ($prov->listDialogs() as $d) {
                if (!is_array($d)) {
                    continue;
                }
                $n = self::normalize($d);
                if ($n['callid'] === '') {
                    continue;
                }
                // ViciDial / IP AUTH: From/os_src is often CallerID digits — map signalling IP → SIP user
                $sip = trim((string) ($n['sip_user'] ?? ''));
                if ($sip === '' || preg_match('/^[+]?[0-9]{8,30}$/', $sip)) {
                    $ip = self::callerSignallingIp($d);
                    if ($ip !== null) {
                        $byIp = $prov->usernameBySourceIp($ip);
                        if ($byIp !== null && $byIp !== '') {
                            $n['sip_user'] = $byIp;
                        }
                    }
                }
                $out[] = $n;
            }
            return ['dialogs' => $out, 'error' => null];
        } catch (\Throwable $e) {
            return ['dialogs' => [], 'error' => 'Failed to query live dialogs: ' . $e->getMessage()];
        }
    }

    /** @param array<string,mixed> $d */
    private static function callerSignallingIp(array $d): ?string
    {
        foreach ([
            'caller_contact', 'caller_bind_addr', 'contact', 'from_contact',
            'leg1_contact', 'caller_socket', 'from_sock', 'bind_addr',
        ] as $k) {
            $v = $d[$k] ?? null;
            if (!is_string($v) || $v === '') {
                continue;
            }
            if (preg_match('#(\d{1,3}(?:\.\d{1,3}){3})#', $v, $m) && filter_var($m[1], FILTER_VALIDATE_IP)) {
                return $m[1];
            }
        }
        return null;
    }

    /**
     * Per-customer live counts + today's ASR/ACD.
     *
     * @return array{rows:list<array<string,mixed>>,totals:array<string,int|string>,error:?string}
     */
    public function byCustomer(string $tz = 'UTC'): array
    {
        $this->reportTz = \Ownswitch\Support\Timezone::normalize($tz);
        return $this->byCustomerRows();
    }

    private function byCustomerRows(): array
    {
        $live = $this->dialogs();
        $sipMap = $this->sipToCustomer();
        $asrMap = $this->todayAsrByCustomer();

        /** @var array<int,array<string,mixed>> $by */
        $by = [];
        foreach ($live['dialogs'] as $d) {
            $cid = $this->customerIdForDialog($d, $sipMap);
            if ($cid === null) {
                continue;
            }
            if (!isset($by[$cid])) {
                $by[$cid] = $this->emptyLiveRow($cid);
            }
            $by[$cid]['active']++;
            $bucket = (string) ($d['bucket'] ?? 'other');
            if (isset($by[$cid][$bucket])) {
                $by[$cid][$bucket]++;
            }
            $dst = (string) ($d['to_user'] ?? '');
            if ($dst !== '') {
                $by[$cid]['_dest'][$dst] = true;
            }
        }

        // Ensure customers with traffic today still appear even with 0 live
        foreach ($asrMap as $cid => $asr) {
            if (!isset($by[$cid])) {
                $by[$cid] = $this->emptyLiveRow($cid);
            }
            $by[$cid]['asr'] = $asr['asr'];
            $by[$cid]['acd'] = $asr['acd'];
            $by[$cid]['attempts_today'] = $asr['attempts'];
            $by[$cid]['answered_today'] = $asr['answered'];
        }

        $names = $this->customerNames(array_keys($by));
        $rows = [];
        $tot = ['active' => 0, 'trying' => 0, 'ringing' => 0, 'connected' => 0, 'destinations' => 0, 'users_calling' => 0];
        foreach ($by as $cid => $row) {
            $row['name'] = $names[$cid] ?? ('#' . $cid);
            $row['destinations'] = count($row['_dest'] ?? []);
            unset($row['_dest']);
            if (($row['active'] ?? 0) > 0) {
                $tot['users_calling']++;
            }
            $tot['active'] += (int) $row['active'];
            $tot['trying'] += (int) $row['trying'];
            $tot['ringing'] += (int) $row['ringing'];
            $tot['connected'] += (int) $row['connected'];
            $tot['destinations'] += (int) $row['destinations'];
            $rows[] = $row;
        }
        usort($rows, static fn ($a, $b) => ((int) $b['active'] <=> (int) $a['active']) ?: strcasecmp((string) $a['name'], (string) $b['name']));

        return ['rows' => $rows, 'totals' => $tot, 'error' => $live['error']];
    }

    /**
     * Per-trunk live counts + today's ASR/ACD.
     *
     * @return array{rows:list<array<string,mixed>>,totals:array<string,int|string>,error:?string}
     */
    public function byTrunk(string $tz = 'UTC'): array
    {
        $this->reportTz = \Ownswitch\Support\Timezone::normalize($tz);
        return $this->byTrunkRows();
    }

    private function byTrunkRows(): array
    {
        $live = $this->dialogs();
        $trunks = $this->trunkIndex();
        $asrMap = $this->todayAsrByTrunk();

        /** @var array<int,array<string,mixed>> $by */
        $by = [];
        foreach ($live['dialogs'] as $d) {
            $tid = $this->trunkIdForDialog($d, $trunks);
            if ($tid === null) {
                // Unattributed outbound still counted under 0 = Unknown
                $tid = 0;
            }
            if (!isset($by[$tid])) {
                $by[$tid] = $this->emptyLiveRow($tid);
                $by[$tid]['name'] = $tid === 0 ? 'Unattributed / early' : ($trunks['by_id'][$tid]['label'] ?? ('#' . $tid));
                $by[$tid]['carrier'] = $tid === 0 ? '—' : ($trunks['by_id'][$tid]['carrier'] ?? '—');
            }
            $by[$tid]['active']++;
            $bucket = (string) ($d['bucket'] ?? 'other');
            if (isset($by[$tid][$bucket])) {
                $by[$tid][$bucket]++;
            }
        }

        foreach ($asrMap as $tid => $asr) {
            if (!isset($by[$tid])) {
                $by[$tid] = $this->emptyLiveRow($tid);
                $by[$tid]['name'] = $trunks['by_id'][$tid]['label'] ?? ('#' . $tid);
                $by[$tid]['carrier'] = $trunks['by_id'][$tid]['carrier'] ?? '—';
            }
            $by[$tid]['asr'] = $asr['asr'];
            $by[$tid]['acd'] = $asr['acd'];
            $by[$tid]['attempts_today'] = $asr['attempts'];
            $by[$tid]['answered_today'] = $asr['answered'];
        }

        $rows = [];
        $tot = ['active' => 0, 'trying' => 0, 'ringing' => 0, 'connected' => 0];
        foreach ($by as $row) {
            unset($row['_dest']);
            $tot['active'] += (int) $row['active'];
            $tot['trying'] += (int) $row['trying'];
            $tot['ringing'] += (int) $row['ringing'];
            $tot['connected'] += (int) $row['connected'];
            $rows[] = $row;
        }
        usort($rows, static fn ($a, $b) => ((int) $b['active'] <=> (int) $a['active']) ?: strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));

        return ['rows' => $rows, 'totals' => $tot, 'error' => $live['error']];
    }

    /** @return array{id:int,active:int,trying:int,ringing:int,connected:int,other:int,_dest:array<string,bool>,asr:string,acd:string,attempts_today:int,answered_today:int} */
    private function emptyLiveRow(int $id): array
    {
        return [
            'id' => $id,
            'active' => 0,
            'trying' => 0,
            'ringing' => 0,
            'connected' => 0,
            'other' => 0,
            '_dest' => [],
            'asr' => '0.00',
            'acd' => '0.0',
            'attempts_today' => 0,
            'answered_today' => 0,
        ];
    }

    /** @return array<string,int> lowercase sip username => customer_id */
    private function sipToCustomer(): array
    {
        try {
            $st = $this->pdo->query("SELECT LOWER(username) AS u, customer_id FROM sip_accounts WHERE status = 'active'");
            $map = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $map[(string) $r['u']] = (int) $r['customer_id'];
            }
            return $map;
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param array<string,int> $sipMap */
    private function customerIdForDialog(array $d, array $sipMap): ?int
    {
        // Prefer dlg_val(os_src) — From/os_cli is often CallerID digits (ViciDial), not the SIP user.
        foreach ([
            (string) ($d['sip_user'] ?? ''),
            (string) ($d['from_user'] ?? ''),
            (string) ($d['to_user'] ?? ''),
        ] as $u) {
            $u = strtolower(trim($u));
            if ($u !== '' && isset($sipMap[$u])) {
                return $sipMap[$u];
            }
        }
        return null;
    }

    /**
     * @return array{by_id:array<int,array{label:string,carrier:string,hosts:list<string>}>,by_host:array<string,int>}
     */
    private function trunkIndex(): array
    {
        $byId = [];
        $byHost = [];
        try {
            $rows = $this->pdo->query(
                "SELECT t.id, t.name, t.host, t.port, c.name AS carrier_name
                 FROM carrier_trunks t
                 LEFT JOIN carriers c ON c.id = t.carrier_id
                 WHERE t.status = 'active'
                 LIMIT 2000"
            )->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as $r) {
                $id = (int) $r['id'];
                $hosts = [];
                $h = strtolower(trim((string) ($r['host'] ?? '')));
                if ($h !== '' && $h !== 'dynamic') {
                    $bare = explode(':', $h, 2)[0];
                    $hosts[] = $bare;
                    $byHost[$bare] = $id;
                    $byHost[$h] = $id;
                    $port = (int) ($r['port'] ?? 5060);
                    if ($port > 0) {
                        $byHost[$bare . ':' . $port] = $id;
                    }
                }
                $byId[$id] = [
                    'label' => (string) ($r['name'] ?? ('Trunk #' . $id)),
                    'carrier' => (string) ($r['carrier_name'] ?? '—'),
                    'hosts' => $hosts,
                ];
            }
        } catch (\Throwable) {
        }
        return ['by_id' => $byId, 'by_host' => $byHost];
    }

    /** @param array{by_id:array,by_host:array<string,int>} $trunks */
    private function trunkIdForDialog(array $d, array $trunks): ?int
    {
        // Prefer dlg_val(tid) set at trunk gate — callee_contact is often still our local IP on early/ringing.
        $tid = (int) ($d['trunk_id'] ?? 0);
        if ($tid > 0 && isset($trunks['by_id'][$tid])) {
            return $tid;
        }
        foreach (['callee_host', 'caller_host', 'to_host'] as $k) {
            $h = strtolower((string) ($d[$k] ?? ''));
            if ($h === '') {
                continue;
            }
            if (isset($trunks['by_host'][$h])) {
                return $trunks['by_host'][$h];
            }
            $bare = explode(':', $h, 2)[0];
            if ($bare !== $h && isset($trunks['by_host'][$bare])) {
                return $trunks['by_host'][$bare];
            }
        }
        return null;
    }

    /** @return array<int,array{attempts:int,answered:int,asr:string,acd:string}> */
    private function todayAsrByCustomer(): array
    {
        [$from, $to] = \Ownswitch\Support\Timezone::localDayRangeToUtc(
            \Ownswitch\Support\Timezone::today($this->reportTz),
            \Ownswitch\Support\Timezone::today($this->reportTz),
            $this->reportTz
        );
        try {
            $st = $this->pdo->prepare(
                "SELECT customer_id,
                        COUNT(*) AS attempts,
                        SUM(CASE WHEN disposition = 'ANSWERED' AND duration_actual > 0 THEN 1 ELSE 0 END) AS answered,
                        COALESCE(SUM(CASE WHEN disposition = 'ANSWERED' AND duration_actual > 0 THEN duration_actual ELSE 0 END),0) AS seconds
                 FROM cdrs
                 WHERE customer_id IS NOT NULL AND setup_at >= ? AND setup_at < ?
                 GROUP BY customer_id"
            );
            $st->execute([$from, $to]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $cid = (int) $r['customer_id'];
                $c = AsrAcdService::compute((int) $r['attempts'], (int) $r['answered'], (int) $r['seconds']);
                $out[$cid] = $c;
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array<int,array{attempts:int,answered:int,asr:string,acd:string}> */
    private function todayAsrByTrunk(): array
    {
        [$from, $to] = \Ownswitch\Support\Timezone::localDayRangeToUtc(
            \Ownswitch\Support\Timezone::today($this->reportTz),
            \Ownswitch\Support\Timezone::today($this->reportTz),
            $this->reportTz
        );
        try {
            $st = $this->pdo->prepare(
                "SELECT carrier_trunk_id,
                        COUNT(*) AS attempts,
                        SUM(CASE WHEN disposition = 'ANSWERED' AND duration_actual > 0 THEN 1 ELSE 0 END) AS answered,
                        COALESCE(SUM(CASE WHEN disposition = 'ANSWERED' AND duration_actual > 0 THEN duration_actual ELSE 0 END),0) AS seconds
                 FROM cdrs
                 WHERE carrier_trunk_id IS NOT NULL AND setup_at >= ? AND setup_at < ?
                 GROUP BY carrier_trunk_id"
            );
            $st->execute([$from, $to]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $tid = (int) $r['carrier_trunk_id'];
                $out[$tid] = AsrAcdService::compute((int) $r['attempts'], (int) $r['answered'], (int) $r['seconds']);
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param list<int> $ids @return array<int,string> */
    private function customerNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        try {
            $st = $this->pdo->prepare("SELECT id, name FROM customers WHERE id IN ({$ph})");
            $st->execute($ids);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $out[(int) $r['id']] = (string) $r['name'];
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param array<string,mixed> $d */
    public static function normalize(array $d): array
    {
        $from = (string) ($d['from_uri'] ?? $d['caller'] ?? $d['From'] ?? $d['from'] ?? $d['caller_uri'] ?? '');
        $to = (string) ($d['to_uri'] ?? $d['callee'] ?? $d['To'] ?? $d['to'] ?? $d['callee_uri'] ?? '');
        $stateRaw = $d['state'] ?? $d['State'] ?? $d['dialog_state'] ?? $d['dlg_state'] ?? $d['status'] ?? '';
        $start = (int) ($d['start_time'] ?? $d['timestart'] ?? $d['start'] ?? $d['start_ts'] ?? 0);
        $dur = (int) ($d['duration'] ?? $d['calltime'] ?? $d['Duration'] ?? 0);
        if ($dur <= 0 && $start > 0) {
            $dur = $start > 1_000_000_000 ? max(0, time() - $start) : max(0, $start);
        }
        [$bucket, $stateLabel] = self::classifyState($stateRaw, $dur);
        $fromUser = self::userPart($from);
        $toUser = self::userPart($to);
        $osSrc = self::dlgVal($d, 'os_src');
        $osDst = self::dlgVal($d, 'os_dst');
        if ($osDst === '') {
            $osDst = self::dlgVal($d, 'os_dst_raw');
        }
        $sipUser = $osSrc !== '' ? $osSrc : $fromUser;
        $trunkId = 0;
        foreach (['tid', 'os_tid'] as $tk) {
            $rawTid = self::dlgVal($d, $tk);
            if ($rawTid !== '' && ctype_digit($rawTid)) {
                $trunkId = (int) $rawTid;
                break;
            }
        }
        $calleeContact = (string) ($d['callee_contact'] ?? $d['to_contact'] ?? $d['callee'] ?? '');
        if ($calleeContact === '' && isset($d['CALLEES']) && is_array($d['CALLEES'])) {
            foreach ($d['CALLEES'] as $leg) {
                if (!is_array($leg)) {
                    continue;
                }
                $c = (string) ($leg['callee_contact'] ?? $leg['contact'] ?? $leg['uri'] ?? '');
                if ($c !== '') {
                    $calleeContact = $c;
                    break;
                }
            }
        }
        $callerContact = (string) ($d['caller_contact'] ?? $d['from_contact'] ?? '');
        $dstUser = $osDst !== '' ? $osDst : $toUser;
        return [
            'from' => $from !== '' ? $from : $fromUser,
            'to' => $to !== '' ? $to : $toUser,
            'from_user' => $fromUser,
            'to_user' => $dstUser !== '' ? $dstUser : $toUser,
            'sip_user' => $sipUser,
            'trunk_id' => $trunkId,
            'state' => $stateLabel,
            'bucket' => $bucket,
            'duration' => $dur,
            'callid' => (string) ($d['callid'] ?? $d['Call-ID'] ?? $d['call_id'] ?? $d['CallId'] ?? $d['ci'] ?? ''),
            'callee_host' => self::hostPart($calleeContact !== '' ? $calleeContact : $to),
            'caller_host' => self::hostPart($callerContact !== '' ? $callerContact : $from),
            'to_host' => self::hostPart($to),
        ];
    }

    /**
     * Read dlg_list_ctx values (os_src / os_dst / tid).
     * OpenSIPS 3.x: context.values = [{"tid":"4"},{"os_src":"test2"}, ...]
     */
    private static function dlgVal(array $d, string $key): string
    {
        $bags = [];
        foreach (['values', 'Values', 'dlg_vals', 'context', 'vars'] as $bag) {
            if (!isset($d[$bag]) || !is_array($d[$bag])) {
                continue;
            }
            $bags[] = $d[$bag];
            if ($bag === 'context') {
                foreach (['values', 'Values'] as $inner) {
                    if (isset($d[$bag][$inner]) && is_array($d[$bag][$inner])) {
                        $bags[] = $d[$bag][$inner];
                    }
                }
            }
        }
        foreach ($bags as $vals) {
            if (isset($vals[$key]) && (is_string($vals[$key]) || is_numeric($vals[$key]))) {
                return trim((string) $vals[$key]);
            }
            if (!array_is_list($vals)) {
                continue;
            }
            foreach ($vals as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $n = (string) ($row['name'] ?? $row['Name'] ?? $row['key'] ?? '');
                if ($n === $key) {
                    return trim((string) ($row['value'] ?? $row['Value'] ?? ''));
                }
                if (array_key_exists($key, $row) && (is_string($row[$key]) || is_numeric($row[$key]))) {
                    return trim((string) $row[$key]);
                }
            }
        }
        if (isset($d[$key]) && (is_string($d[$key]) || is_numeric($d[$key]))) {
            return trim((string) $d[$key]);
        }
        return '';
    }

    /** @return array{0:string,1:string} */
    private static function classifyState(mixed $stateRaw, int $dur): array
    {
        if (is_int($stateRaw) || (is_string($stateRaw) && ctype_digit($stateRaw))) {
            $n = (int) $stateRaw;
            return match (true) {
                $n === 1 => ['trying', 'Trying'],
                $n === 2 => ['ringing', 'Ringing'],
                $n === 3, $n === 4 => ['connected', 'Connected'],
                $n === 5 => ['other', 'Ending'],
                default => ['other', 'State ' . $n],
            };
        }
        $s = strtoupper(trim((string) $stateRaw));
        if ($s === '') {
            return $dur >= 2 ? ['connected', 'Connected'] : ['trying', 'Trying'];
        }
        if (str_contains($s, 'CONFIRM') || str_contains($s, 'CONNECT') || $s === 'INCALL' || $s === 'ANSWERED' || $s === '4' || $s === '3') {
            return ['connected', 'Connected'];
        }
        if (str_contains($s, 'EARLY') || str_contains($s, 'RING') || str_contains($s, 'PROGRESS') || str_contains($s, '183') || str_contains($s, '180') || $s === '2') {
            return ['ringing', 'Ringing'];
        }
        if (str_contains($s, 'TRY') || str_contains($s, 'UNCONFIRM') || str_contains($s, '100') || str_contains($s, 'INIT') || $s === '1') {
            return ['trying', 'Trying'];
        }
        return ['other', $s !== '' ? $s : 'Connected'];
    }

    private static function userPart(string $uri): string
    {
        if (preg_match('/sip:([^@;>]+)/i', $uri, $m)) {
            return $m[1];
        }
        return $uri;
    }

    private static function hostPart(string $uri): string
    {
        if (preg_match('/@([^;>\s]+)/', $uri, $m)) {
            $h = strtolower($m[1]);
            return explode(':', $h, 2)[0];
        }
        if (preg_match('#sip:([^@;>\s]+)#i', $uri, $m) && str_contains($m[1], '.')) {
            return strtolower(explode(':', $m[1], 2)[0]);
        }
        return '';
    }
}
