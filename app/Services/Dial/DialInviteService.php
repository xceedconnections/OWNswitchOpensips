<?php

declare(strict_types=1);

namespace Ownswitch\Services\Dial;

use Ownswitch\Services\Billing\RateResolver;
use Ownswitch\Support\DstFormat;
use Ownswitch\Support\DstPrefixMap;
use Ownswitch\Services\Dial\DialSnapshotCache;
use Ownswitch\Support\MediaPolicy;
use PDO;

/**
 * Single pre-route dial helper: profile + optional rewrite + rate + optional SIP limits + optional SIP CallerID.
 * Unused features are skipped (no extra work) but remain available when configured.
 */
final class DialInviteService
{
    public function __construct(
        private PDO $pdo,
        private RateResolver $rates,
        private CallLimitService $limits,
        private CallerIdPickerService $callerIds,
    ) {
    }

    /**
     * @return array{ok:bool,deny:?string,fields:array<string,string>}
     */
    public function prepare(string $username, string $destination, ?string $sourceIp = null): array
    {
        $user = preg_replace('/[^A-Za-z0-9_.\-]/', '', $username) ?? '';
        $dst = preg_replace('/\D+/', '', $destination) ?? '';
        $sourceIp = trim((string) $sourceIp);
        if ($sourceIp !== '' && !filter_var($sourceIp, FILTER_VALIDATE_IP)) {
            $sourceIp = '';
        }
        $fields = [
            'dncid' => '0',
            'cid_mode' => 'passthrough',
            'cid' => '',
            'media' => 'relay',
            'dtmf' => '1',
            'allow' => '1',
            'cidmin' => '0',
            'cidmax' => '0',
            'dstfmt' => 'as_is',
            'dst' => $dst,
            'route_dst' => $dst,
            'rplan' => '0',
            'rate' => '',
            'dial_prefix' => '',
            'sip_cid' => '',
            'has_dnc' => '0',
            'has_cli' => '0',
            'has_usercidg' => '0',
            'has_usercap' => '0',
            'has_siplim' => '0',
            'has_dstmap' => '0',
        ];

        if ($dst === '' || strlen($dst) < 3) {
            return ['ok' => false, 'deny' => 'empty_destination', 'fields' => $fields];
        }
        if ($user === '') {
            return ['ok' => false, 'deny' => 'no_user', 'fields' => $fields];
        }

        $acct = $this->loadAccount($user);
        if ($acct === null) {
            return ['ok' => false, 'deny' => 'no_customer', 'fields' => $fields];
        }

        // Always meter INVITE for Calls Online Live CPS (even when SIP limits are unlimited).
        $this->limits->noteInvite($user);

        $fields = array_merge($fields, $this->profileFields($acct));
        if (($fields['allow'] ?? '1') === '0') {
            $acctDeny = \Ownswitch\Support\CustomerAccountStatus::dialDeny(
                (string) ($acct['customer_status'] ?? '')
            );
            // Suspended → DENY account_suspended (ACC/CDR). Closed → DENY account_closed (no ACC).
            // Never map these to payment_required (that would write a no-funds CDR).
            return ['ok' => false, 'deny' => $acctDeny ?? 'account_closed', 'fields' => $fields];
        }

        $customerId = (int) ($acct['customer_id'] ?? 0);
        if ($customerId <= 0) {
            return ['ok' => false, 'deny' => 'no_customer', 'fields' => $fields];
        }

        $sipId = (int) ($acct['id'] ?? 0);
        $srcIp = $sourceIp !== '' ? $sourceIp : null;
        // Already in ASR cool-down → firewall + 503 (no ACC), even if wallet is empty.
        if ($this->asrCooldownDeny($user, $sipId, (int) ($acct['routing_plan_id'] ?? 0), $srcIp)) {
            return ['ok' => false, 'deny' => 'asr_cooldown', 'fields' => $fields];
        }

        // Live prepaid/postpaid wallet check (do not trust stale subscriber.allow_calls).
        // Short-TTL hot cache keeps dialer CPS from hitting balances on every INVITE.
        $billingMode = strtolower(trim((string) ($acct['billing_mode'] ?? 'prepaid')));
        if ($billingMode === '') {
            $billingMode = 'prepaid';
        }
        $creditLimit = (string) ($acct['credit_limit'] ?? '0');
        $reserveBalance = (string) ($acct['reserve_balance'] ?? '0');
        // reserve_balance=0 → same as classic wallet check. Reserve floor only blocks *new*
        // INVITEs; running calls are untouched (CDR settle may still consume into the floor).
        [$walletBal, $walletRes] = $this->walletParts($customerId);
        $rawAvail = \Ownswitch\Services\Billing\LedgerService::computeAvailable(
            $walletBal,
            $walletRes,
            $creditLimit,
            '0'
        );
        $avail = \Ownswitch\Services\Billing\LedgerService::computeAvailable(
            $walletBal,
            $walletRes,
            $creditLimit,
            $reserveBalance
        );
        DialHotCache::set('avail:' . $customerId, $avail, 2);
        if (bccomp($avail, '0', 6) <= 0) {
            $fields['allow'] = '0';
            // Still has funds above 0 but not above the reserve floor → R-R (not N-B).
            $reserveOn = bccomp($reserveBalance !== '' ? $reserveBalance : '0', '0', 6) > 0;
            $deny = ($reserveOn && bccomp($rawAvail, '0', 6) > 0) ? 'reserve_restricted' : 'no_balance';
            // Empty / reserve-restricted dialers still hit ASR cool-down: failed N-B CDRs
            // drive ASR down, then firewall-block the SIP source IP per settings.
            $rplan = (int) ($acct['routing_plan_id'] ?? 0);
            try {
                $rate = $this->rates->customer($customerId, $dst);
                if ($rate !== null && !empty($rate['routing_plan_id'])) {
                    $rplan = (int) $rate['routing_plan_id'];
                }
            } catch (\Throwable) {
                // keep SIP-user TG fallback
            }
            if ($this->asrCooldownDeny($user, $sipId, $rplan, $srcIp)) {
                return ['ok' => false, 'deny' => 'asr_cooldown', 'fields' => $fields];
            }
            return ['ok' => false, 'deny' => $deny, 'fields' => $fields];
        }

        // Feature flags first so DENY responses still tell OpenSIPS what to skip.
        $map = (string) ($acct['dst_prefix_map'] ?? '');
        $hasMap = DstPrefixMap::parse($map) !== [];
        $fields['has_dstmap'] = $hasMap ? '1' : '0';
        $gid = (int) ($acct['callerid_group_id'] ?? 0);
        $fields['has_usercidg'] = $gid > 0 ? '1' : '0';
        $cap = $acct['rate_cap'] ?? null;
        $fields['has_usercap'] = ($cap !== null && $cap !== '' && is_numeric($cap) && (float) $cap > 0) ? '1' : '0';
        $fields['has_dnc'] = ((int) ($acct['dnc_group_id'] ?? 0) > 0) ? '1' : '0';
        $fields['has_cli'] = $this->hasCliRestriction((int) ($acct['id'] ?? 0)) ? '1' : '0';
        $maxCh = (int) ($acct['max_channels'] ?? -1);
        $maxCps = (int) ($acct['max_cps'] ?? -1);
        if ($maxCps === 0) {
            $maxCps = 1;
        }
        $needsSipLim = ($maxCh >= 0) || ($maxCps >= 0);
        $fields['has_siplim'] = $needsSipLim ? '1' : '0';

        if ($hasMap) {
            $dst = DstPrefixMap::apply($map, $dst);
        }
        $fields['dst'] = $dst;

        $rate = $this->rates->customer($customerId, $dst);
        if ($rate === null) {
            return ['ok' => false, 'deny' => 'unrated', 'fields' => $fields];
        }

        // Plan-prefix / tariff trunk group wins (e.g. USAplan PP 65 → UNO TG).
        // SIP-user TG is only a fallback when the matched tariff has no TG set.
        $rplan = 0;
        if (!empty($rate['routing_plan_id'])) {
            $rplan = (int) $rate['routing_plan_id'];
        } elseif (!empty($acct['routing_plan_id'])) {
            $rplan = (int) $acct['routing_plan_id'];
        }
        $routeDst = $this->rates->destinationAfterPlanPrefix($customerId, $dst);
        if ($routeDst === '' || strlen($routeDst) < 3) {
            $routeDst = $dst;
        }
        $dialPfx = preg_replace('/\D+/', '', (string) ($rate['dial_prefix'] ?? '')) ?? '';

        $fields['rplan'] = (string) $rplan;
        $fields['route_dst'] = $routeDst;
        $fields['rate'] = (string) ($rate['rate'] ?? '');
        $fields['dial_prefix'] = $dialPfx;
        $fields['tariff'] = (string) ($rate['prefix'] ?? '');

        if ($needsSipLim) {
            // Already metered via noteInvite — enforce only (avoid double-counting CPS).
            $lim = $this->limits->authorizeSipUser($user, false);
            if (!$lim['allow']) {
                return ['ok' => false, 'deny' => 'congestion', 'fields' => $fields];
            }
        }

        if ($gid > 0) {
            $pick = $this->callerIds->pickFromGroup($gid, $routeDst !== '' ? $routeDst : $dst);
            if ($pick !== null && $pick['cli'] !== '') {
                $fields['sip_cid'] = $pick['cli'];
            }
        }

        // Low ASR cool-down on single-trunk groups (settings → System Tools → ASR Cool-down).
        // Also firewall-denies the SIP source IP for the cool-down timer (drops INVITE flood).
        if ($this->asrCooldownDeny($user, $sipId, $rplan, $srcIp)) {
            return ['ok' => false, 'deny' => 'asr_cooldown', 'fields' => $fields];
        }

        return ['ok' => true, 'deny' => null, 'fields' => $fields];
    }

    /**
     * Evaluate ASR cool-down (may trip + apply iptables DENY). Never throws into dial path.
     */
    private function asrCooldownDeny(string $user, int $sipId, int $rplan, ?string $sourceIp): bool
    {
        try {
            $cool = new AsrCooldownService($this->pdo);
            return $cool->shouldDeny($user, $sipId, $rplan, $sourceIp);
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<string,mixed>|null */
    private function loadAccount(string $user): ?array
    {
        $cacheKey = 'acct:' . strtolower($user);
        if (DialSnapshotCache::ensureReady($this->pdo)) {
            $snap = DialSnapshotCache::sipByUsername($user);
            if (!is_array($snap) || (string) ($snap['status'] ?? '') !== 'active') {
                return null;
            }
            unset($snap['username']);
            return $snap;
        }
        $cached = DialHotCache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        if ($cached === false) {
            return null;
        }
        try {
            $st = $this->pdo->prepare(
                "SELECT s.id, s.customer_id, s.routing_plan_id, s.dnc_group_id, s.caller_id_mode, s.caller_id,
                        s.media_policy, s.dtmf_pass, s.cid_min_len, s.cid_max_len, s.dst_format, s.dst_prefix_map,
                        s.callerid_group_id, s.max_channels, s.max_cps, s.rate_cap, s.status,
                        c.status AS customer_status, c.billing_mode, c.credit_limit, c.reserve_balance,
                        b.balance AS wallet_balance, b.reserved AS wallet_reserved
                 FROM sip_accounts s
                 LEFT JOIN customers c ON c.id = s.customer_id
                 LEFT JOIN balances b ON b.customer_id = s.customer_id
                 WHERE s.username = ? LIMIT 1"
            );
            $st->execute([$user]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            // Pre-migration fallback (no customers.reserve_balance yet).
            try {
                $st = $this->pdo->prepare(
                    "SELECT s.id, s.customer_id, s.routing_plan_id, s.dnc_group_id, s.caller_id_mode, s.caller_id,
                            s.media_policy, s.dtmf_pass, s.cid_min_len, s.cid_max_len, s.dst_format, s.dst_prefix_map,
                            s.callerid_group_id, s.max_channels, s.max_cps, s.rate_cap, s.status,
                            c.status AS customer_status, c.billing_mode, c.credit_limit,
                            b.balance AS wallet_balance, b.reserved AS wallet_reserved
                     FROM sip_accounts s
                     LEFT JOIN customers c ON c.id = s.customer_id
                     LEFT JOIN balances b ON b.customer_id = s.customer_id
                     WHERE s.username = ? LIMIT 1"
                );
                $st->execute([$user]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                if (is_array($row)) {
                    $row['reserve_balance'] = '0';
                }
            } catch (\Throwable) {
                // Do not cache a miss — likely MySQL gone-away / transient blip.
                // diald reconnects and retries; caching false would block the SIP user.
                return null;
            }
        }
        if (!is_array($row) || ($row['status'] ?? '') !== 'active') {
            DialHotCache::set($cacheKey, false, 10);
            return null;
        }
        // Seed short-lived wallet cache from this JOIN; never keep balance in the 20s account cache.
        $cid = (int) ($row['customer_id'] ?? 0);
        if ($cid > 0) {
            $mode = strtolower(trim((string) ($row['billing_mode'] ?? 'prepaid')));
            if ($mode === '') {
                $mode = 'prepaid';
            }
            $avail = \Ownswitch\Services\Billing\LedgerService::computeAvailable(
                (string) ($row['wallet_balance'] ?? '0'),
                (string) ($row['wallet_reserved'] ?? '0'),
                (string) ($row['credit_limit'] ?? '0'),
                (string) ($row['reserve_balance'] ?? '0')
            );
            DialHotCache::set('avail:' . $cid, $avail, 2);
        }
        unset($row['wallet_balance'], $row['wallet_reserved']);
        DialHotCache::set($cacheKey, $row, 20);
        return $row;
    }

    /**
     * Latest balance/reserved for a customer (short-lived; dialer CPS).
     *
     * @return array{0:string,1:string} [balance, reserved]
     */
    private function walletParts(int $customerId): array
    {
        $key = 'wallet:' . $customerId;
        $cached = DialHotCache::get($key);
        if (is_array($cached) && isset($cached[0], $cached[1])) {
            return [(string) $cached[0], (string) $cached[1]];
        }
        try {
            $st = $this->pdo->prepare('SELECT balance, reserved FROM balances WHERE customer_id = ? LIMIT 1');
            $st->execute([$customerId]);
            $row = $st->fetch(PDO::FETCH_ASSOC) ?: ['balance' => '0', 'reserved' => '0'];
            $parts = [(string) ($row['balance'] ?? '0'), (string) ($row['reserved'] ?? '0')];
        } catch (\Throwable) {
            $parts = ['0', '0'];
        }
        DialHotCache::set($key, $parts, 2);
        return $parts;
    }

    /**
     * @param array<string,mixed> $acct
     * @return array<string,string>
     */
    private function profileFields(array $acct): array
    {
        $allow = \Ownswitch\Support\CustomerAccountStatus::allowsDialing(
            (string) ($acct['customer_status'] ?? '')
        ) ? 1 : 0;
        $mode = strtolower(trim((string) ($acct['caller_id_mode'] ?? '')));
        $cid = trim((string) ($acct['caller_id'] ?? ''));
        if ($mode === '' || $mode === 'auto') {
            $mode = $cid !== '' ? 'fixed' : 'passthrough';
        }
        if (!in_array($mode, ['passthrough', 'fixed', 'display_name'], true)) {
            $mode = 'passthrough';
        }
        try {
            $media = MediaPolicy::resolve(
                isset($acct['media_policy']) ? (string) $acct['media_policy'] : null,
                $this->pdo
            );
        } catch (\Throwable) {
            $media = 'relay';
        }
        if (!in_array($media, ['direct', 'relay', 'record'], true)) {
            $media = 'relay';
        }
        $dtmf = strtolower(trim((string) ($acct['dtmf_pass'] ?? 'yes')));
        $dtmfBit = in_array($dtmf, ['0', 'no', 'false', 'off'], true) ? 0 : 1;
        $cidDigits = preg_replace('/[^0-9+]/', '', $cid) ?? '';

        return [
            'dncid' => (string) max(0, (int) ($acct['dnc_group_id'] ?? 0)),
            'cid_mode' => $mode,
            // Wire as fixcid (not cid) — OpenSIPS param.value,cid prefix-matches cid_mode/cidmin.
            'fixcid' => $cidDigits,
            'media' => $media,
            'dtmf' => (string) $dtmfBit,
            'allow' => (string) $allow,
            'cidmin' => (string) max(0, (int) ($acct['cid_min_len'] ?? 0)),
            'cidmax' => (string) max(0, (int) ($acct['cid_max_len'] ?? 0)),
            'dstfmt' => DstFormat::wireCode((string) ($acct['dst_format'] ?? 'as_is')),
        ];
    }

    private function hasCliRestriction(int $sipId): bool
    {
        if ($sipId <= 0) {
            return false;
        }
        $snapCli = DialSnapshotCache::hasCliRestriction($sipId);
        if ($snapCli !== null) {
            return $snapCli;
        }
        $cacheKey = 'cli:' . $sipId;
        $cached = DialHotCache::get($cacheKey);
        if ($cached === 0 || $cached === 1) {
            return $cached === 1;
        }
        try {
            $st = $this->pdo->prepare(
                'SELECT 1 FROM sip_account_cli_restrictions a
                 INNER JOIN cli_restrictions g ON g.id = a.cli_restriction_id AND g.status = \'active\'
                 WHERE a.sip_account_id = ? LIMIT 1'
            );
            $st->execute([$sipId]);
            $hit = (bool) $st->fetchColumn();
        } catch (\Throwable) {
            return false;
        }
        DialHotCache::set($cacheKey, $hit ? 1 : 0, 30);
        return $hit;
    }
}
