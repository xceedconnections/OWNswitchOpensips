<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\Reports\ConcurrentCallsService;
use Ownswitch\Services\Reports\LiveDialStatsService;
use Ownswitch\Services\Sip\SipPresenceService;
use Ownswitch\Services\System\HostMetricsService;

/** JSON endpoints for realtime dashboard widgets (10s poll). */
final class LiveMetricsController extends BaseController
{
    /** Release PHP session lock so polls do not serialize the whole portal UI. */
    private function releaseSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    public function host(Request $r, array $p = []): Response
    {
        if (!$this->scope($r)->isStaff()) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        $this->releaseSession();
        return Response::json((new HostMetricsService())->snapshot());
    }

    public function concurrent(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        $cid = $scope->customerId;
        if ($cid === null && $scope->isStaff()) {
            $q = $r->query('customer_id');
            $cid = is_string($q) && ctype_digit($q) ? (int) $q : null;
        }
        if ($cid === null) {
            return Response::json(['error' => 'no customer'], 400);
        }
        if ($scope->isCustomerRole() && (int) $scope->customerId !== (int) $cid) {
            return Response::json(['error' => 'forbidden'], 403);
        }
        $this->releaseSession();
        return Response::json((new ConcurrentCallsService($this->db()))->forCustomer((int) $cid));
    }

    /** Live concurrent + CPS meters (Calls Online / Dial Lab). */
    public function dialStats(Request $r, array $p = []): Response
    {
        $sip = trim((string) $r->query('sip', ''));
        if ($sip !== '' && !preg_match('/^[A-Za-z0-9_.\-]+$/', $sip)) {
            return Response::json(['error' => 'bad sip'], 400);
        }
        $this->releaseSession();
        return Response::json((new LiveDialStatsService($this->db()))->snapshot($sip !== '' ? strtolower($sip) : null));
    }

    /**
     * Realtime SIP Live column: OPTIONS RTT from this switch to each peer IP (IP AUTH)
     * or usrloc latency for dynamic REGISTER peers.
     *
     * Query: id=123 (optional single account) or ids=1,2,3
     */
    public function sipPresence(Request $r, array $p = []): Response
    {
        $scope = $this->scope($r);
        $this->releaseSession();
        $idQ = trim((string) $r->query('id', ''));
        $idsQ = trim((string) $r->query('ids', ''));
        $ids = [];
        if ($idQ !== '' && ctype_digit($idQ)) {
            $ids[] = (int) $idQ;
        }
        if ($idsQ !== '') {
            foreach (explode(',', $idsQ) as $part) {
                $part = trim($part);
                if (ctype_digit($part)) {
                    $ids[] = (int) $part;
                }
            }
        }
        $ids = array_values(array_unique(array_filter($ids, static fn (int $i): bool => $i > 0)));

        $sql = 'SELECT * FROM sip_accounts WHERE status = \'active\'';
        $params = [];
        if ($ids !== []) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $sql .= " AND id IN ({$in})";
            $params = $ids;
        } else {
            $sql .= ' ORDER BY id DESC LIMIT 100';
        }
        if ($scope->isCustomerRole()) {
            $cid = (int) ($scope->customerId ?? 0);
            $sql .= ' AND customer_id = ?';
            $params[] = $cid;
        } elseif ($scope->role === 'reseller') {
            $sql .= ' AND customer_id IN (SELECT id FROM customers WHERE reseller_id = ?)';
            $params[] = (int) ($scope->resellerId ?? 0);
        }

        $st = $this->db()->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        $items = (new SipPresenceService())->forAccounts($rows);
        // ASR cool-down firewall DENY → do not show stale/failing latency (OPTIONS can't reach).
        try {
            $asrMap = (new \Ownswitch\Services\Dial\AsrCooldownService($this->db()))->activeBlocksByUsername();
            foreach ($items as &$it) {
                $u = strtolower(trim((string) ($it['username'] ?? '')));
                $block = ($u !== '' && isset($asrMap[$u])) ? $asrMap[$u] : null;
                if ($block === null || empty($block['fw_applied'])) {
                    continue;
                }
                $bip = trim((string) ($block['blocked_ip'] ?? ''));
                $it['ms'] = null;
                $it['asr_fw_blocked'] = true;
                $it['state'] = 'ASR blocked';
                $peers = is_array($it['peers'] ?? null) ? $it['peers'] : [];
                foreach ($peers as &$peer) {
                    $pip = trim((string) ($peer['ip'] ?? ''));
                    if ($bip === '' || $pip === $bip) {
                        $peer['ms'] = null;
                        $peer['asr_fw_blocked'] = true;
                        $peer['state'] = 'ASR blocked';
                    }
                }
                unset($peer);
                $it['peers'] = $peers;
            }
            unset($it);
        } catch (\Throwable) {
            // presence still returns
        }
        return Response::json([
            'ts' => time(),
            'items' => $items,
        ]);
    }
}
