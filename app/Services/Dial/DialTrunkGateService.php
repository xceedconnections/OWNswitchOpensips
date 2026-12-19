<?php

declare(strict_types=1);

namespace Ownswitch\Services\Dial;

use Ownswitch\Services\Billing\RateCapService;

use Ownswitch\Services\Settings\SettingsService;
use Ownswitch\Support\FailoverSipCodes;
use PDO;

/**
 * Single per-trunk dial helper: optional Rate CAP + optional trunk limits + optional trunk CallerID pick.
 *
 * One carrier_trunks SELECT feeds CAP + limit checks (no double trunk query on the hot path).
 * DENY_TRUNK / DENY_UCAP honour Settings → Failover SIP codes (TCAP / UCAP).
 */
final class DialTrunkGateService
{
    public function __construct(
        private PDO $pdo,
        private RateCapService $caps,
        private CallLimitService $limits,
        private CallerIdPickerService $callerIds,
        private ?SettingsService $settings = null,
    ) {
    }

    /**
     * @return array{
     *   ok:bool,
     *   deny:?string,
     *   deny_class:?string,
     *   trunk_cid:string,
     *   has_trunkcap:int,
     *   has_trklim:int,
     *   has_trunkcidg:int,
     *   reason:string
     * }
     */
    public function authorize(?string $sipUsername, string $destination, int $trunkId, int $callerIdGroupId = 0): array
    {
        $user = $sipUsername !== null ? trim($sipUsername) : '';
        $dst = preg_replace('/\D+/', '', $destination) ?? '';
        $out = [
            'ok' => true,
            'deny' => null,
            'deny_class' => null,
            'trunk_cid' => '',
            'has_trunkcap' => 0,
            'has_trklim' => 0,
            'has_trunkcidg' => $callerIdGroupId > 0 ? 1 : 0,
            'reason' => 'ok',
        ];

        if ($trunkId <= 0) {
            $out['reason'] = 'skip-empty-trunk';
            return $out;
        }

        $trunk = $this->loadTrunk($trunkId);
        if ($trunk === null) {
            $out['reason'] = 'no-trunk';
            return $out;
        }

        // Single CAP authorize; trunk row reused (no second CAP trunk SELECT).
        $cap = $this->caps->authorize($user !== '' ? $user : null, $dst, $trunkId, $trunk);
        $out['has_trunkcap'] = (($cap['user_cap'] ?? null) !== null || ($cap['trunk_cap'] ?? null) !== null) ? 1 : 0;
        if (!$cap['allow']) {
            $reason = (string) ($cap['reason'] ?? 'cap');
            $isUser = str_starts_with($reason, 'Blocked by user CAP')
                || str_starts_with($reason, 'User CAP')
                || str_contains($reason, 'SIP account has no customer')
                || str_contains($reason, 'no customer tariff');
            $fo = $this->failoverCodes();
            if ($isUser) {
                $cls = FailoverSipCodes::allowsUserCapFailover($fo) ? 'DENY_UCAP' : 'DENY_USER';
            } else {
                $cls = FailoverSipCodes::allowsTrunkCap($fo) ? 'DENY_TRUNK' : 'DENY_TCAP';
            }
            return [
                'ok' => false,
                'deny' => $reason,
                'deny_class' => $cls,
                'trunk_cid' => '',
                'has_trunkcap' => 1,
                'has_trklim' => 0,
                'has_trunkcidg' => $out['has_trunkcidg'],
                'reason' => $reason,
            ];
        }

        $maxCh = (int) ($trunk['max_channels'] ?? -1);
        $maxCps = (int) ($trunk['max_cps'] ?? -1);
        if ($maxCps === 0) {
            $maxCps = 1;
        }
        $needsLim = $maxCh >= 0 || $maxCps >= 0;
        $out['has_trklim'] = $needsLim ? 1 : 0;
        if ($needsLim) {
            $lim = $this->limits->authorizeTrunk($trunkId, [
                'max_channels' => $maxCh,
                'max_cps' => $maxCps,
            ]);
            if (!$lim['allow']) {
                $reason = (string) ($lim['reason'] ?? 'trunk-limit');
                return [
                    'ok' => false,
                    'deny' => $reason,
                    'deny_class' => 'DENY_LIMIT',
                    'trunk_cid' => '',
                    'has_trunkcap' => $out['has_trunkcap'],
                    'has_trklim' => 1,
                    'has_trunkcidg' => $out['has_trunkcidg'],
                    'reason' => $reason,
                ];
            }
        }

        if ($callerIdGroupId > 0) {
            $pick = $this->callerIds->pickFromGroup($callerIdGroupId, $dst);
            if ($pick !== null && $pick['cli'] !== '') {
                $out['trunk_cid'] = $pick['cli'];
            }
        }

        return $out;
    }

    /** @return array<string,mixed>|null */
    private function loadTrunk(int $trunkId): ?array
    {
        $snap = DialSnapshotCache::trunk($trunkId);
        if (is_array($snap)) {
            if ((string) ($snap['status'] ?? '') !== 'active') {
                return null;
            }
            return $snap;
        }
        $cacheKey = 'trunk:' . $trunkId;
        $cached = DialHotCache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        if ($cached === false) {
            return null;
        }
        try {
            $st = $this->pdo->prepare(
                "SELECT id, rate_cap, rate_cap_type, max_channels, max_cps, status
                 FROM carrier_trunks WHERE id = ? AND status = 'active' LIMIT 1"
            );
            $st->execute([$trunkId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                DialHotCache::set($cacheKey, $row, 20);
                return $row;
            }
        } catch (\Throwable) {
            try {
                $st = $this->pdo->prepare(
                    "SELECT id, rate_cap, max_channels, max_cps, status
                     FROM carrier_trunks WHERE id = ? AND status = 'active' LIMIT 1"
                );
                $st->execute([$trunkId]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                if (!is_array($row)) {
                    DialHotCache::set($cacheKey, false, 10);
                    return null;
                }
                $row['rate_cap_type'] = RateCapService::TYPE_INTRA;
                DialHotCache::set($cacheKey, $row, 20);
                return $row;
            } catch (\Throwable) {
                DialHotCache::set($cacheKey, false, 10);
                return null;
            }
        }
        DialHotCache::set($cacheKey, false, 10);
        return null;
    }

    private function failoverCodes(): string
    {
        $cacheKey = 'setting:failover_sip_codes';
        $cached = DialHotCache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $raw = FailoverSipCodes::DEFAULT;
        try {
            $svc = $this->settings ?? new SettingsService($this->pdo);
            $v = $svc->get('failover_sip_codes', FailoverSipCodes::DEFAULT);
            if (is_string($v) && trim($v) !== '') {
                $raw = $v;
            }
        } catch (\Throwable) {
        }
        $norm = FailoverSipCodes::normalize($raw) ?? FailoverSipCodes::DEFAULT;
        DialHotCache::set($cacheKey, $norm, 15);
        return $norm;
    }
}
