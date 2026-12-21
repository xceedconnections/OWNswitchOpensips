<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\App;
use Ownswitch\Http\Request;
use Ownswitch\Integrations\OpenSIPS\OpensipsProvisioner;
use Ownswitch\Repositories\BaseRepository;
use Ownswitch\Repositories\CarrierRepository;
use Ownswitch\Services\Billing\CarrierBalanceService;
use Ownswitch\Services\Dial\CallLimitService;
use Ownswitch\Services\Routing\OpensipsRoutingSync;
use Ownswitch\Services\Sip\SipOptionsProbe;
use Ownswitch\Services\Dnc\DncService;
use Ownswitch\Support\Crypto;
use Ownswitch\Support\DelayedBye;
use Ownswitch\Support\DstFormat;
use Ownswitch\Support\SipCodecs;
use Ownswitch\Support\SipPeerOptions;

/**
 * Providers + Trunks — OpenSIPS gateway fields (no Asterisk peer junk).
 */
final class CarrierController extends CrudController
{
    public function __construct(private string $kind = 'carrier')
    {
        $trunk = $kind === 'trunk';
        $this->base = $trunk ? '/trunks' : '/providers';
        $this->singular = $trunk ? 'Trunk' : 'Provider';
        $this->plural = $trunk ? 'Trunks' : 'Providers';
        $this->emptyHint = $trunk
            ? 'No trunks. OpenSIPS: Host/port, optional digest REGISTER, strip/prefix, From rewrite, OPTIONS ping.'
            : 'No providers yet. Add the upstream carrier, then add Trunks.';
    }

    protected function repo(): BaseRepository
    {
        return $this->kind === 'trunk' ? CarrierRepository::trunks($this->db()) : CarrierRepository::carriers($this->db());
    }

    protected function filterColumns(): array
    {
        return $this->kind === 'trunk' ? ['carrier_id', 'status', 'auth_mode'] : ['status'];
    }

    protected function fields(Request $r): array
    {
        DstFormat::ensureColumns($this->db());
        DelayedBye::ensureColumns($this->db());
        $status = [
            'name' => 'status',
            'label' => 'Status',
            'type' => 'select',
            'required' => true,
            'options' => ['active' => 'Active', 'disabled' => 'Disabled'],
            'list' => true,
            'help' => 'Active trunks can be selected by routing. Disabled trunks are skipped for new calls.',
        ];
        if ($this->kind !== 'trunk') {
            $status['section'] = 'General';
            return [
                ['name' => 'name', 'label' => 'Name', 'required' => true, 'max' => 120, 'list' => true, 'help' => 'Friendly provider name shown in trunks, CDRs, and reports.', 'section' => 'General'],
                ['name' => 'balance', 'label' => 'Balance', 'list' => true, 'list_only' => true, 'help' => 'Provider account balance (refills − buy charges). Empty balance does not stop trunks.'],
                ['name' => 'trunks', 'label' => 'Trunks', 'list' => true, 'list_only' => true, 'help' => 'Number of trunks under this provider.'],
                ['name' => 'notes', 'label' => 'Description', 'type' => 'textarea', 'max' => 2000, 'help' => 'Optional internal notes about this provider (contracts, NOC contacts, etc.).', 'section' => 'General'],
                $status,
            ];
        }
        $carriers = [];
        foreach ($this->db()->query('SELECT id, name FROM carriers ORDER BY name LIMIT 500')->fetchAll() as $c) {
            $carriers[$c['id']] = $c['name'];
        }
        $status['section'] = 'General';
        return [
            ['name' => 'carrier_id', 'label' => 'Provider', 'type' => 'select', 'required' => true, 'options' => $carriers, 'list' => true, 'help' => 'Parent provider this trunk belongs to. Used for reporting and carrier cost grouping.', 'section' => 'General'],
            ['name' => 'name', 'label' => 'Name', 'required' => true, 'max' => 120, 'list' => true, 'help' => 'Trunk label in the portal, routing simulator, and CDR trunk column.', 'section' => 'General'],
            ['name' => 'host', 'label' => 'Host', 'required' => true, 'max' => 190, 'pattern' => '/^[A-Za-z0-9.\-:\[\]]{1,190}$/', 'list' => true, 'help' => 'Vendor SIP IP or hostname OpenSIPS dials as the drouting gateway. Several trunks may use the same IP (each keeps its own gateway id, strips, CAP, and CallerID).', 'section' => 'General'],
            ['name' => 'port', 'label' => 'Port', 'type' => 'int', 'min' => 1, 'max' => 65535, 'required' => true, 'default' => '5060', 'list' => true, 'help' => 'Vendor SIP port (usually 5060 UDP/TCP, or 5061 for TLS).', 'section' => 'General'],
            ['name' => 'transport', 'label' => 'Transport', 'type' => 'select', 'required' => true, 'options' => ['udp' => 'UDP', 'tcp' => 'TCP', 'tls' => 'TLS'], 'default' => 'udp', 'help' => 'SIP transport used toward this vendor. Must match what the carrier expects.', 'section' => 'General'],
            $status,
            ['name' => 'auth_mode', 'label' => 'Auth', 'type' => 'select', 'required' => true, 'list' => true, 'default' => 'ip', 'options' => [
                'ip' => 'IP peer (vendor allowlists us)',
                'register' => 'Outbound REGISTER (user/pass)',
                'invite' => 'Invite digest only',
            ], 'list_options' => [
                'ip' => 'IP peer',
                'register' => 'REGISTER',
                'invite' => 'Invite digest',
            ], 'help' => 'OpenSIPS: IP = no auth (username/password hidden); Register = outbound REGISTER; Invite = digest on outbound only', 'section' => 'General'],
            ['name' => 'latency_ms', 'label' => 'REG/Latency', 'list' => true, 'list_only' => true, 'section' => 'General'],
            ['name' => 'auth_username', 'label' => 'Username', 'max' => 120, 'help' => 'Required for Register / Invite. Hidden when Auth is IP peer.', 'section' => 'General'],
            ['name' => 'auth_secret', 'label' => 'Password', 'type' => 'password', 'max' => 190, 'help' => 'Required for Register / Invite. Leave blank on edit to keep current. Hidden when Auth is IP peer.', 'section' => 'General'],
            ['name' => 'add_prefix', 'label' => 'Add prefix', 'max' => 32, 'help' => 'Prepended to the dialled number toward the vendor (e.g. 9 → 912138007447)', 'section' => 'Dial & CLI'],
            ['name' => 'remove_prefix', 'label' => 'Remove prefixes', 'max' => 120, 'help' => 'Comma-separated tech prefixes to strip before send (e.g. 22,011,00). First match wins. Then Add prefix is applied.', 'section' => 'Dial & CLI'],
            ['name' => 'dst_format', 'label' => 'Destination format', 'type' => 'select', 'options' => DstFormat::OPTIONS, 'default' => DstFormat::AS_IS, 'list' => true, 'help' => 'How the dialled number is sent to this vendor after strip/add prefix. Applied after the SIP user’s Destination format. Example: E.164 with + turns 12135550123 into +12135550123.', 'section' => 'Dial & CLI'],
            ['name' => 'from_user', 'label' => 'From user', 'max' => 64, 'help' => 'Forces outbound CallerID / From user when this trunk has no CallerID group. A CallerID group on this trunk replaces it, including what the customer or ViciDial sends.', 'section' => 'Dial & CLI'],
            ['name' => 'from_domain', 'label' => 'From domain', 'max' => 128, 'help' => 'Domain part of SIP From / RPID / PAI when rewriting CLI toward this vendor. Blank uses a safe default.', 'section' => 'Dial & CLI'],
            [
                'name' => 'callerid_group_id',
                'label' => 'CallerID group',
                'type' => 'select',
                'options' => $this->callerIdGroupOptions(),
                'list' => true,
                'help' => 'If set, every call on this trunk uses a number from this group. It replaces the customer CLI, the SIP user CallerID group, Display name, Force portal, and ViciDial. The same number is sent to the vendor and stored on the CDR. Leave blank to keep the SIP user / customer CallerID.',
                'section' => 'Dial & CLI',
            ],
            ['name' => 'cid_add_prefix', 'label' => 'CID add prefix', 'max' => 32, 'help' => 'Prepended to outbound CallerID digits after CID remove (OpenSIPS origination_caller_id_*).', 'section' => 'Dial & CLI'],
            ['name' => 'cid_remove_prefix', 'label' => 'CID remove prefix', 'max' => 32, 'help' => 'Strip this digit prefix from CallerID before CID add / From user.', 'section' => 'Dial & CLI'],
            ['name' => 'cid_min_len', 'label' => 'Min CallerID length (digits)', 'type' => 'number', 'min' => 0, 'max' => 32, 'help' => 'After trunk CID rewrite (and From user if set). Leave blank to disable. Too short → 484.', 'section' => 'Dial & CLI'],
            ['name' => 'cid_max_len', 'label' => 'Max CallerID length (digits)', 'type' => 'number', 'min' => 0, 'max' => 32, 'help' => 'After trunk CID rewrite. Leave blank to disable. Too long → 484.', 'section' => 'Dial & CLI'],
            ['name' => 'qualify', 'label' => 'Probe gateway', 'type' => 'select', 'options' => SipPeerOptions::YES_NO, 'default' => 'yes', 'help' => 'OpenSIPS gateway ping=30s (OPTIONS). No = ping disabled.', 'section' => 'Limits'],
            ['name' => 'max_channels', 'label' => 'Channels', 'type' => 'int', 'min' => -1, 'max' => 1000000, 'required' => true, 'default' => '100', 'list' => true, 'help' => 'Max concurrent calls on this trunk (-1 = unlimited). When exceeded, OpenSIPS tries the next trunk in the group / plan.', 'section' => 'Limits'],
            ['name' => 'max_cps', 'label' => 'CPS (calls/sec)', 'type' => 'int', 'min' => -1, 'max' => 10000, 'required' => true, 'default' => '-1', 'list' => true, 'help' => 'Max new calls per second toward this trunk. -1 = unlimited. 0 is treated as 1. When exceeded, next route in the trunk group is tried.', 'section' => 'Limits'],
            ['name' => 'max_call_duration', 'label' => 'Max call duration (s)', 'type' => 'default_or_seconds', 'min' => 60, 'max' => 604800, 'default' => '0', 'list' => true, 'system_seconds' => (new \Ownswitch\Services\Settings\MaxCallDuration($this->db()))->systemDefault(), 'help' => 'Default uses system max call duration. Custom sets OpenSIPS max call duration on this gateway. SIP user / prepaid caps still apply.', 'section' => 'Limits'],
            ['name' => 'rate_cap', 'label' => 'CAP (max buy $/min)', 'type' => 'number', 'min' => 0, 'placeholder' => '0.008', 'list' => true, 'help' => 'Compared to this provider’s buy Intra-R1 or Inter-R2 (see CAP rate type) for the dialled prefix — independent of SIP user CAP. Blank = no CAP; when exceeded, this trunk is skipped (try next).', 'section' => 'Limits'],
            [
                'name' => 'rate_cap_type',
                'label' => 'CAP rate type',
                'type' => 'select',
                'options' => [
                    '' => '—',
                    'intra' => 'Intra-R1 (initial / rate 1)',
                    'inter' => 'Inter-R2 (later / rate 2)',
                ],
                'default' => '',
                'list' => true,
                'help' => 'Which buy rate CAP compares before inviting this trunk. Only used when CAP is set.',
                'section' => 'Limits',
            ],
            [
                'name' => 'rounding_method',
                'label' => 'Rounding Method',
                'type' => 'select',
                'options' => \Ownswitch\Support\RoundingMethod::options(),
                'default' => 'exact',
                'list' => true,
                'help' => 'How this trunk’s buy cost is rounded. Exact keeps the calculated amount (e.g. 0.00065). Roundup ceilings to 4 decimals (0.00065 → 0.0007). Provider rates are unchanged.',
                'section' => 'Limits',
            ],
            ['name' => 'dnc_group_id', 'label' => 'DNC group', 'type' => 'select', 'options' => $this->dncGroupOptions(), 'list' => true, 'help' => 'Instant 403 before the vendor is INVITEd when the dialled number is on this list. Prefer also assigning the same group on the SIP user for a pre-routing block. Leave blank for no trunk DNC.', 'section' => 'Limits'],
            [
                'name' => 'delayed_bye',
                'label' => 'Delayed Bye (s)',
                'type' => 'int',
                'min' => 0,
                'max' => DelayedBye::MAX_SECONDS,
                'default' => '0',
                'list' => true,
                'help' => 'Extra seconds OpenSIPS holds BYE toward this vendor after the customer hangs up. 0 = off (unless Delayed Bye MCD is set). Customer charges stay on actual talk time.',
                'section' => 'Delayed Bye',
            ],
            [
                'name' => 'delayed_bye_mcd',
                'label' => 'Delayed Bye MCD (s)',
                'type' => 'int',
                'min' => 0,
                'max' => DelayedBye::MAX_SECONDS,
                'default' => '0',
                'list' => true,
                'help' => 'Minimum connected duration target. Example: MCD 25 with an 8s call holds ~17s so the carrier records ~25s. Hold = max(0, MCD − actual) + Delayed Bye. 0 = off unless Delayed Bye > 0.',
                'section' => 'Delayed Bye',
            ],
            [
                'name' => 'delayed_bye_count_buying',
                'label' => 'Count Delayed duration in Buying',
                'type' => 'checkbox',
                'default' => 0,
                'list' => true,
                'help' => 'When checked (and Delayed Bye/MCD is on), CDR buy uses the held connected duration, then the provider rate and I/S increments (e.g. 12/6 or 6/6). When unchecked, buy uses actual talk time only (still with provider I/S). Customer sell charge is never extended.',
                'section' => 'Delayed Bye',
            ],
            [
                'name' => 'codecs',
                'label' => 'Codecs',
                'type' => 'multiselect',
                'options' => SipCodecs::formOptions(),
                'add_label' => '+ Add codec…',
                'wide' => true,
                'default' => SipCodecs::defaultStorage($this->db()),
                'help' => 'Gateway codec preference (G729, G711/ulaw/alaw, GSM, …). Empty keeps Settings default on create. Changing codecs rewrites gateway XML only when the list actually changes.',
                'section' => 'Media',
            ],
        ];
    }

    protected function extra(Request $r): array
    {
        return ['enhancedForm' => true];
    }

    /** @return array<string,string> */
    private function callerIdGroupOptions(): array
    {
        $out = ['' => '— None —'];
        try {
            (new \Ownswitch\Repositories\CallerIdGroupRepository($this->db()))->ensureTrunkColumn();
            $st = $this->db()->query("SELECT id, name, status FROM callerid_groups ORDER BY name LIMIT 500");
            foreach ($st->fetchAll() as $g) {
                $label = (string) $g['name'];
                if (($g['status'] ?? '') !== 'active') {
                    $label .= ' (disabled)';
                }
                $out[(string) $g['id']] = $label;
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    /** @return array<string,string> */
    private function dncGroupOptions(): array
    {
        try {
            return (new DncService($this->db()))->groupOptions(false);
        } catch (\Throwable) {
            return ['' => '— None —'];
        }
    }

    protected function enrichRows(Request $r, array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }
        if ($this->kind === 'carrier') {
            $ids = array_map(static fn ($row) => (int) $row['id'], $rows);
            $balances = (new CarrierBalanceService($this->db()))->balancesFor($ids);
            $trunkCounts = [];
            try {
                if ($ids !== []) {
                    $ph = implode(',', array_fill(0, count($ids), '?'));
                    $st = $this->db()->prepare(
                        "SELECT carrier_id, COUNT(*) AS n FROM carrier_trunks WHERE carrier_id IN ({$ph}) GROUP BY carrier_id"
                    );
                    $st->execute($ids);
                    foreach ($st->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $tr) {
                        $trunkCounts[(int) $tr['carrier_id']] = (int) $tr['n'];
                    }
                }
            } catch (\Throwable) {
            }
            foreach ($rows as &$row) {
                $cid = (int) $row['id'];
                $row['balance'] = $balances[$cid] ?? '0.000000';
                $n = $trunkCounts[$cid] ?? 0;
                $row['trunks'] = $n > 0 ? (string) $n : '0';
            }
            unset($row);
            return $rows;
        }
        if ($this->kind !== 'trunk') {
            return $rows;
        }
        $prov = OpensipsProvisioner::fromConfig();
        $fsOk = $prov->enabled();
        foreach ($rows as &$row) {
            if (($row['dnc_group_id'] ?? null) === null || $row['dnc_group_id'] === '') {
                $row['dnc_group_id'] = '';
            } else {
                $row['dnc_group_id'] = (string) $row['dnc_group_id'];
            }
            if (($row['callerid_group_id'] ?? null) === null || $row['callerid_group_id'] === '') {
                $row['callerid_group_id'] = '';
            } else {
                $row['callerid_group_id'] = (string) $row['callerid_group_id'];
            }
            $host = (string) ($row['host'] ?? '');
            $port = (int) ($row['port'] ?? 5060);
            $active = ($row['status'] ?? '') === 'active';
            $mode = strtolower((string) ($row['auth_mode'] ?? 'ip'));
            if (!$active || $host === '') {
                $row['latency_ms'] = '—';
                continue;
            }
            // REGISTER trunks: MI reg_list (REGED) + SIP OPTIONS RTT to provider (not gwid T1).
            if ($mode === 'register' && $fsOk) {
                $user = trim((string) ($row['auth_username'] ?? ''));
                $st = $prov->registrantStatus((int) ($row['id'] ?? 0), $host, $user);
                $online = !empty($st['online']);
                $state = strtoupper((string) ($st['state'] ?? ($online ? 'REGED' : 'UNREGED')));
                $ms = null;
                if ($online || strtolower((string) ($row['qualify'] ?? 'yes')) === 'yes') {
                    $ms = SipOptionsProbe::rttMs($host, $port, 1.5, $user !== '' ? $user : null);
                }
                $row['latency_ms'] = [
                    'online' => $online,
                    'ms' => ($ms !== null && $ms > 0) ? $ms : null,
                    'state' => $online ? 'REGED' : $state,
                ];
                $row['register_status'] = $state;
                continue;
            }
            $qualify = strtolower((string) ($row['qualify'] ?? 'yes')) === 'yes';
            if (!$qualify) {
                $row['latency_ms'] = '—';
                continue;
            }
            // IP / Invite trunks: drouting Active + OPTIONS RTT (A/AAAA or SIP SRV → real ms)
            $gw = $fsOk ? $prov->gatewayStatus((int) ($row['id'] ?? 0)) : ['online' => false, 'state' => ''];
            $gwOnline = $fsOk && !empty($gw['online']);
            $ms = SipOptionsProbe::rttMs($host, $port, 2.5);
            $online = $gwOnline || ($ms !== null && $ms > 0);
            $state = $gwOnline
                ? (string) ($gw['state'] ?? 'Active')
                : (($ms !== null && $ms > 0) ? 'Active' : 'offline');
            if ($state === '') {
                $state = $online ? 'Active' : 'offline';
            }
            $row['latency_ms'] = [
                'online' => $online,
                'ms' => ($ms !== null && $ms > 0) ? $ms : null,
                'state' => strtoupper($state),
            ];
        }
        unset($row);
        foreach ($rows as &$row) {
            if (array_key_exists('delayed_bye_count_buying', $row)) {
                $row['delayed_bye_count_buying'] = ((int) $row['delayed_bye_count_buying'] === 1) ? 'Yes' : 'No';
            }
        }
        unset($row);
        return $rows;
    }

    protected function prepare(Request $r, array $data, ?array $existing): array
    {
        if ($this->kind === 'trunk') {
            $secret = $data['auth_secret'] ?? null;
            unset($data['auth_secret']);
            if ($secret !== null && $secret !== '') {
                try {
                    $data['auth_secret_enc'] = Crypto::encrypt((string) $secret);
                } catch (\RuntimeException $e) {
                    throw new \DomainException('Cannot store the secret: ' . $e->getMessage());
                }
            }
            if ($existing === null) {
                $data['priority'] = $data['priority'] ?? 100;
                $data['connect_fee'] = $data['connect_fee'] ?? '0';
                $data['initial_increment'] = $data['initial_increment'] ?? 6;
                $data['subsequent_increment'] = $data['subsequent_increment'] ?? 6;
                $data['media_policy'] = null;
            }
            if (array_key_exists('codecs', $data)) {
                $stored = SipCodecs::toStorage($data['codecs'] ?? null);
                if ($stored === null) {
                    $data['codecs'] = $existing === null
                        ? SipCodecs::defaultStorage($this->db())
                        : ($existing['codecs'] ?? null);
                } else {
                    $data['codecs'] = $stored;
                }
            } elseif ($existing === null) {
                $data['codecs'] = SipCodecs::defaultStorage($this->db());
            }
            foreach (['add_prefix', 'from_user', 'from_domain', 'cid_add_prefix', 'cid_remove_prefix'] as $k) {
                if (array_key_exists($k, $data) && ($data[$k] === null || $data[$k] === '')) {
                    $data[$k] = null;
                }
            }
            foreach (['cid_min_len', 'cid_max_len'] as $k) {
                if (!array_key_exists($k, $data) || $data[$k] === '' || $data[$k] === null) {
                    $data[$k] = null;
                } else {
                    $data[$k] = max(0, (int) $data[$k]);
                    if ($data[$k] === 0) {
                        $data[$k] = null;
                    }
                }
            }
            if (!array_key_exists('rate_cap', $data) || $data['rate_cap'] === '' || $data['rate_cap'] === null) {
                $data['rate_cap'] = null;
            } else {
                $cap = (float) $data['rate_cap'];
                $data['rate_cap'] = $cap > 0 ? number_format($cap, 8, '.', '') : null;
            }
            // No CAP → CAP rate type blank (list shows "—"); column is NOT NULL so use ''.
            if ($data['rate_cap'] === null) {
                $data['rate_cap_type'] = '';
            } else {
                $data['rate_cap_type'] = \Ownswitch\Services\Billing\RateCapService::normalizeType($data['rate_cap_type'] ?? 'intra');
            }
            $data['rounding_method'] = \Ownswitch\Support\RoundingMethod::normalize($data['rounding_method'] ?? 'exact');
            if (array_key_exists('max_channels', $data)) {
                $ch = (int) $data['max_channels'];
                if ($ch < -1) {
                    $ch = -1;
                }
                if ($ch > 1000000) {
                    $ch = 1000000;
                }
                $data['max_channels'] = $ch;
            } elseif ($existing === null) {
                $data['max_channels'] = 100;
            }
            if (array_key_exists('max_cps', $data)) {
                $cps = (int) $data['max_cps'];
                if ($cps < -1) {
                    $cps = -1;
                }
                if ($cps > 10000) {
                    $cps = 10000;
                }
                // 0 → 1 (same as SIP user CPS); -1 = unlimited
                $data['max_cps'] = $cps === 0 ? 1 : $cps;
            } elseif ($existing === null) {
                $data['max_cps'] = -1;
            }
            if (array_key_exists('max_call_duration', $data)) {
                $mcd = (int) $data['max_call_duration'];
                if ($mcd < 0) {
                    $mcd = 0;
                }
                if ($mcd > 604800) {
                    $mcd = 604800;
                }
                if ($mcd > 0 && $mcd < 60) {
                    $mcd = 60;
                }
                $data['max_call_duration'] = $mcd;
            }
            if (array_key_exists('delayed_bye', $data)) {
                $data['delayed_bye'] = DelayedBye::clampSeconds($data['delayed_bye'] ?? 0);
            } elseif ($existing === null) {
                $data['delayed_bye'] = 0;
            }
            if (array_key_exists('delayed_bye_mcd', $data)) {
                $data['delayed_bye_mcd'] = DelayedBye::clampSeconds($data['delayed_bye_mcd'] ?? 0);
            } elseif ($existing === null) {
                $data['delayed_bye_mcd'] = 0;
            }
            if (array_key_exists('delayed_bye_count_buying', $data)) {
                $data['delayed_bye_count_buying'] = !empty($data['delayed_bye_count_buying']) ? 1 : 0;
            } elseif ($existing === null) {
                $data['delayed_bye_count_buying'] = 0;
            }
            if (array_key_exists('remove_prefix', $data)) {
                $data['remove_prefix'] = self::normalizeRemovePrefixes((string) ($data['remove_prefix'] ?? ''));
            }
            if (!array_key_exists('dnc_group_id', $data) || $data['dnc_group_id'] === '' || $data['dnc_group_id'] === null) {
                $data['dnc_group_id'] = null;
            } else {
                $data['dnc_group_id'] = (int) $data['dnc_group_id'];
                if ($data['dnc_group_id'] <= 0) {
                    $data['dnc_group_id'] = null;
                } else {
                    $opts = (new DncService($this->db()))->groupOptions(false);
                    if (!isset($opts[(string) $data['dnc_group_id']])) {
                        throw new \DomainException('Select a valid DNC group.');
                    }
                }
            }
            if (!array_key_exists('callerid_group_id', $data) || $data['callerid_group_id'] === '' || $data['callerid_group_id'] === null) {
                $data['callerid_group_id'] = null;
            } else {
                $data['callerid_group_id'] = (int) $data['callerid_group_id'];
                if ($data['callerid_group_id'] <= 0) {
                    $data['callerid_group_id'] = null;
                } elseif (!isset($this->callerIdGroupOptions()[(string) $data['callerid_group_id']])) {
                    throw new \DomainException('Select a valid CallerID group.');
                }
            }
            $data['dst_format'] = DstFormat::normalize(isset($data['dst_format']) ? (string) $data['dst_format'] : null);
            $mode = (string) ($data['auth_mode'] ?? 'ip');
            if ($mode === 'ip') {
                $data['auth_username'] = null;
                $data['auth_secret_enc'] = null;
            } elseif (in_array($mode, ['register', 'invite'], true)) {
                $user = trim((string) ($data['auth_username'] ?? ($existing['auth_username'] ?? '')));
                $hasSecret = !empty($data['auth_secret_enc']) || !empty($existing['auth_secret_enc'] ?? null);
                if ($user === '' || (!$hasSecret && $existing === null)) {
                    throw new \DomainException('Register / Invite digest modes require Username and Password.');
                }
            }
            // Host/IP may be shared across trunks; only the friendly name must be unique.
            $name = trim((string) ($data['name'] ?? ''));
            $host = trim((string) ($data['host'] ?? ''));
            if ($name !== '') {
                $dupName = $this->db()->prepare(
                    'SELECT id FROM carrier_trunks WHERE name = ? AND id <> ? LIMIT 1'
                );
                $dupName->execute([$name, (int) ($existing['id'] ?? 0)]);
                if ($dupName->fetchColumn()) {
                    throw new \DomainException('A trunk with this name already exists. Use a different name (same IP is allowed).');
                }
            }
            if ($host !== '') {
                // Explicitly allow duplicate hosts — never treat IP alone as unique.
                $data['host'] = $host;
            }
        } else {
            $data = $this->autoCode($data, $existing, 'carriers');
            $data['is_demo'] = $existing['is_demo'] ?? 0;
        }
        return $data;
    }

    protected function beforeDelete(Request $r, array $row): ?string
    {
        $pdo = $this->db();
        $id = (int) $row['id'];
        try {
            $identity = new \Ownswitch\Services\Cdr\CdrIdentityService($pdo);
            if ($this->kind === 'trunk') {
                $carrierName = null;
                $carrierId = (int) ($row['carrier_id'] ?? 0);
                if ($carrierId > 0) {
                    $cst = $pdo->prepare('SELECT name FROM carriers WHERE id = ? LIMIT 1');
                    $cst->execute([$carrierId]);
                    $found = $cst->fetchColumn();
                    $carrierName = is_string($found) ? $found : null;
                }
                $identity->rememberTrunk($id, (string) ($row['name'] ?? ''), $carrierName);
            } else {
                $identity->rememberCarrier($id, (string) ($row['name'] ?? ''));
            }
            if ($this->kind === 'trunk') {
                // Remove trunk from all trunk groups / routes first (RESTRICT FK).
                $pdo->prepare('DELETE FROM routing_rules WHERE carrier_trunk_id = ?')->execute([$id]);
                try {
                    OpensipsProvisioner::fromConfig()->removeTrunk($id);
                } catch (\Throwable) {
                }
                try {
                    (new \Ownswitch\Services\System\SipPeerFirewallService())->removeTrunk($id);
                } catch (\Throwable) {
                }
                return null;
            }
            // Provider: detach DID providers, delete rates, remove trunks (+ their route members).
            try {
                $pdo->prepare('UPDATE did_providers SET carrier_id = NULL WHERE carrier_id = ?')->execute([$id]);
            } catch (\PDOException) {
            }
            try {
                $pdo->prepare('DELETE FROM carrier_tariffs WHERE carrier_id = ?')->execute([$id]);
            } catch (\PDOException) {
            }
            $trunkIds = [];
            try {
                $st = $pdo->prepare('SELECT id FROM carrier_trunks WHERE carrier_id = ?');
                $st->execute([$id]);
                $trunkIds = array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN) ?: []);
            } catch (\PDOException) {
            }
            if ($trunkIds !== []) {
                $ph = implode(',', array_fill(0, count($trunkIds), '?'));
                try {
                    $pdo->prepare("DELETE FROM routing_rules WHERE carrier_trunk_id IN ({$ph})")->execute($trunkIds);
                } catch (\PDOException) {
                }
                try {
                    $pdo->prepare("DELETE FROM carrier_trunks WHERE carrier_id = ?")->execute([$id]);
                } catch (\PDOException $e) {
                    return 'Cannot delete Provider: could not remove trunks (' . mb_substr($e->getMessage(), 0, 120) . ').';
                }
                // Best-effort OpenSIPS cleanup for deleted trunks
                try {
                    $prov = OpensipsProvisioner::fromConfig();
                    if ($prov->enabled()) {
                        $fw = new \Ownswitch\Services\System\SipPeerFirewallService();
                        foreach ($trunkIds as $tid) {
                            $prov->removeTrunk($tid);
                            try {
                                $fw->removeTrunk($tid);
                            } catch (\Throwable) {
                            }
                        }
                        (new OpensipsRoutingSync($pdo, $prov))->syncAll();
                    }
                } catch (\Throwable) {
                }
            }
            // carrier_balances / carrier_ledger cascade via FK when present
        } catch (\Throwable $e) {
            return 'Cannot delete ' . $this->singular . ': ' . mb_substr($e->getMessage(), 0, 200);
        }
        return null;
    }

    protected function afterSave(Request $r, int $id, array $data, ?array $existing): ?string
    {
        if ($this->kind !== 'trunk') {
            if ($existing === null) {
                (new CarrierBalanceService($this->db()))->ensureBalanceRow($id);
            }
            return null;
        }
        $prov = OpensipsProvisioner::fromConfig();
        if (!$prov->enabled()) {
            return 'Trunk saved in portal only — OpenSIPS is not configured.';
        }
        try {
            $row = $this->repo()->findInternal($id);
            if ($row) {
                $prov->syncTrunk($row);
                // Allow trunk signalling IP through firewall (inbound OPTIONS / re-INVITE)
                try {
                    $fw = new \Ownswitch\Services\System\SipPeerFirewallService();
                    $host = trim((string) ($row['host'] ?? ''));
                    $port = (int) ($row['port'] ?? 5060);
                    if (($row['status'] ?? '') === 'active' && filter_var($host, FILTER_VALIDATE_IP)) {
                        $fw->syncTrunk($id, [$host], $port > 0 ? $port : 5060);
                    } else {
                        $fw->removeTrunk($id);
                    }
                    (new \Ownswitch\Services\System\SipFirewallPolicyService($this->db()))->ensure();
                } catch (\Throwable $fwEx) {
                    error_log('[ownswitch] trunk firewall: ' . $fwEx->getMessage());
                }
            }
            $sync = (new OpensipsRoutingSync($this->db(), $prov))->syncAll();
            if ($sync['warnings'] !== []) {
                App::session()->flash('warning', 'Trunk saved with warnings: ' . mb_substr(implode(' | ', $sync['warnings']), 0, 300));
            }
            $mode = strtolower((string) ((is_array($row) ? ($row['auth_mode'] ?? null) : null) ?? ($data['auth_mode'] ?? 'ip')));
            if ($mode === 'register') {
                $user = trim((string) ((is_array($row) ? ($row['auth_username'] ?? '') : '') ?: ''));
                $host = trim((string) ((is_array($row) ? ($row['host'] ?? '') : '') ?: ''));
                // Give uac_registrant a moment after reg_reload
                usleep(300000);
                $st = $prov->registrantStatus($id, $host, $user);
                return 'Trunk pushed to OpenSIPS. REGISTER state: '
                    . ($st['label'] !== '' ? $st['label'] : 'pending')
                    . ' (REGED = registered to vendor).';
            }
            return 'Trunk pushed to OpenSIPS drouting. Routes stay in the portal.';
        } catch (\Throwable $e) {
            error_log('[ownswitch] OpenSIPS trunk sync: ' . $e->getMessage());
            App::session()->flash('warning', 'Saved, but OpenSIPS sync failed: ' . mb_substr($e->getMessage(), 0, 280));
            return null;
        }
    }

    protected function afterDelete(Request $r, array $row): void
    {
        if ($this->kind !== 'trunk') {
            return;
        }
        $tid = (int) $row['id'];
        try {
            (new \Ownswitch\Services\System\SipPeerFirewallService())->removeTrunk($tid);
        } catch (\Throwable) {
        }
        $prov = OpensipsProvisioner::fromConfig();
        if ($prov->enabled()) {
            try {
                $prov->removeTrunk($tid);
                (new OpensipsRoutingSync($this->db(), $prov))->syncAll();
            } catch (\Throwable) {
                App::session()->flash('warning', 'Deleted locally, but OpenSIPS deprovisioning failed.');
            }
        }
    }

    /** Comma/space/semicolon separated digit prefixes → "22,011,00" or null. */
    public static function normalizeRemovePrefixes(string $raw): ?string
    {
        $parts = [];
        foreach (preg_split('/[\s,;|]+/', $raw) ?: [] as $p) {
            $p = preg_replace('/\D+/', '', $p) ?? '';
            if ($p === '' || in_array($p, $parts, true)) {
                continue;
            }
            $parts[] = $p;
        }
        if ($parts === []) {
            return null;
        }
        // Longest first so "011" wins over "0" when both listed
        usort($parts, static fn ($a, $b) => strlen($b) <=> strlen($a));
        return implode(',', $parts);
    }

    protected function formView(Request $r, ?array $existing): string
    {
        if ($this->kind === 'carrier' && $existing !== null) {
            return 'providers/edit';
        }
        return parent::formView($r, $existing);
    }

    /**
     * Prefill trunk create from ?carrier_id=&auth_mode=.
     *
     * @param array<string,mixed>|null $existing
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    protected function formValues(Request $r, ?array $existing, array $values): array
    {
        $values = parent::formValues($r, $existing, $values);
        if ($this->kind !== 'trunk' || $existing !== null) {
            return $values;
        }
        $qCid = $r->query('carrier_id');
        if ((!isset($values['carrier_id']) || (string) $values['carrier_id'] === '')
            && $qCid !== null && (string) $qCid !== '') {
            $values['carrier_id'] = (string) $qCid;
        }
        $qMode = strtolower(trim((string) $r->query('auth_mode', '')));
        if ((!isset($values['auth_mode']) || (string) $values['auth_mode'] === '')
            && in_array($qMode, ['ip', 'register', 'invite'], true)) {
            $values['auth_mode'] = $qMode;
        }
        return $values;
    }

    /**
     * Related panels for ConnexCS-style provider edit.
     *
     * @return array<string,mixed>
     */
    protected function formExtra(Request $r, ?array $existing): array
    {
        if ($this->kind !== 'carrier' || $existing === null) {
            return [];
        }
        $cid = (int) ($existing['id'] ?? 0);
        if ($cid <= 0) {
            return [];
        }
        $pdo = $this->db();
        $balSvc = new CarrierBalanceService($pdo);
        $balance = $balSvc->balance($cid);
        $currency = 'USD';
        try {
            $st = $pdo->prepare('SELECT currency FROM carrier_balances WHERE carrier_id = ? LIMIT 1');
            $st->execute([$cid]);
            $cur = $st->fetchColumn();
            if (is_string($cur) && $cur !== '') {
                $currency = $cur;
            }
        } catch (\Throwable) {
        }

        $trunks = [];
        try {
            // `qualify` is a MySQL reserved word — must be quoted.
            $st = $pdo->prepare(
                "SELECT id, name, host, port, transport, status, auth_mode, auth_username,
                        max_channels, max_cps, `qualify`, rate_cap, rate_cap_type, rounding_method,
                        add_prefix, remove_prefix, media_policy
                 FROM carrier_trunks WHERE carrier_id = ? ORDER BY name ASC LIMIT 200"
            );
            $st->execute([$cid]);
            $trunks = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
            if ($trunks !== []) {
                $trunks = $this->enrichTrunkPresence($trunks);
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] provider trunks: ' . $e->getMessage());
            // Fallback without optional columns if schema is older.
            try {
                $st = $pdo->prepare(
                    "SELECT id, name, host, port, transport, status, auth_mode, auth_username,
                            max_channels, max_cps, `qualify`
                     FROM carrier_trunks WHERE carrier_id = ? ORDER BY name ASC LIMIT 200"
                );
                $st->execute([$cid]);
                $trunks = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
                if ($trunks !== []) {
                    $trunks = $this->enrichTrunkPresence($trunks);
                }
            } catch (\Throwable $e2) {
                error_log('[ownswitch] provider trunks fallback: ' . $e2->getMessage());
            }
        }

        $trunkNameById = [];
        $trunkIdSet = [];
        foreach ($trunks as $tr) {
            $tid = (int) ($tr['id'] ?? 0);
            if ($tid > 0) {
                $trunkIdSet[$tid] = true;
                $trunkNameById[$tid] = (string) ($tr['name'] ?? ('#' . $tid));
            }
        }

        $rates = [];
        try {
            $st = $pdo->prepare(
                "SELECT id, prefix, destination, rate, rate_inter,
                        initial_increment, subsequent_increment, status
                 FROM carrier_tariffs
                 WHERE carrier_id = ? AND status = 'active'
                 ORDER BY LENGTH(prefix) DESC, prefix ASC
                 LIMIT 5000"
            );
            $st->execute([$cid]);
            $rates = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            error_log('[ownswitch] provider rates: ' . $e->getMessage());
        }

        // Provider refills only (not per-call buy charges).
        $payments = [];
        try {
            $st = $pdo->prepare(
                "SELECT id, created_at, entry_type, amount, currency, description, external_ref
                 FROM carrier_ledger_entries
                 WHERE carrier_id = ?
                   AND entry_type IN ('topup','adjustment','refund')
                 ORDER BY created_at DESC, id DESC
                 LIMIT 40"
            );
            $st->execute([$cid]);
            $payments = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
        }

        // Per-trunk live concurrent / CPS for Auth table + header aggregates.
        try {
            $limits = new CallLimitService($pdo);
            foreach ($trunks as &$tr) {
                $tid = (int) ($tr['id'] ?? 0);
                $snap = $tid > 0
                    ? $limits->snapshotTrunk($tid)
                    : [
                        'using' => 0,
                        'cps' => 0,
                        'unlimited_channels' => ((int) ($tr['max_channels'] ?? 0)) < 0,
                        'unlimited_cps' => ((int) ($tr['max_cps'] ?? 0)) < 0,
                    ];
                $tr['_live_cc'] = (int) ($snap['using'] ?? 0);
                $tr['_live_cps'] = (int) ($snap['cps'] ?? 0);
                $tr['_unlimited_cc'] = !empty($snap['unlimited_channels']);
                $tr['_unlimited_cps'] = !empty($snap['unlimited_cps']);
            }
            unset($tr);
        } catch (\Throwable $e) {
            error_log('[ownswitch] provider trunk limits: ' . $e->getMessage());
            foreach ($trunks as &$tr) {
                $tr['_live_cc'] = 0;
                $tr['_live_cps'] = 0;
                $tr['_unlimited_cc'] = ((int) ($tr['max_channels'] ?? 0)) < 0;
                $tr['_unlimited_cps'] = ((int) ($tr['max_cps'] ?? 0)) < 0;
            }
            unset($tr);
        }

        $capSummary = $this->providerCapPrefixSummary($trunks);
        $limitSummary = $this->providerLimitSummary($trunks);

        $latestTrunkId = (int) ($r->query('trunk_id') ?? 0);
        $latestDisposition = strtoupper(trim((string) ($r->query('disposition') ?? '')));
        $allowedDisp = ['ANSWERED', 'FAILED', 'BUSY', 'NO_ANSWER', 'CANCELLED'];
        if (!in_array($latestDisposition, $allowedDisp, true)) {
            $latestDisposition = '';
        }
        if ($latestTrunkId > 0 && !isset($trunkIdSet[$latestTrunkId])) {
            $latestTrunkId = 0;
        }

        $cdrs = [];
        try {
            (new \Ownswitch\Services\Cdr\CdrIdentityService($pdo))->ensureColumns();
            $sql = "SELECT c.id, c.setup_at, c.src, c.dst_raw, c.dst_normalized, c.disposition,
                           c.duration_billable_carrier, c.duration_actual, c.carrier_cost, c.currency,
                           c.sip_trace, c.carrier_trunk_id, c.sip_account_id,
                           COALESCE(NULLIF(t.name, ''), NULLIF(c.trunk_name, ''), '') AS trunk_name,
                           COALESCE(NULLIF(s.username, ''), NULLIF(c.sip_username, ''), '') AS sip_username
                    FROM cdrs c
                    LEFT JOIN carrier_trunks t ON t.id = c.carrier_trunk_id
                    LEFT JOIN sip_accounts s ON s.id = c.sip_account_id
                    WHERE c.carrier_id = ?";
            $params = [$cid];
            if ($latestTrunkId > 0) {
                $sql .= ' AND c.carrier_trunk_id = ?';
                $params[] = $latestTrunkId;
            }
            if ($latestDisposition !== '') {
                $sql .= ' AND UPPER(c.disposition) = ?';
                $params[] = $latestDisposition;
            }
            $sql .= ' ORDER BY c.setup_at DESC, c.id DESC LIMIT 40';
            $st = $pdo->prepare($sql);
            $st->execute($params);
            foreach ($st->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
                $trace = trim((string) ($row['sip_trace'] ?? ''));
                $row['has_sip_trace'] = $trace !== '';
                $cdrs[] = $row;
            }
        } catch (\Throwable) {
        }

        $dialogs = [];
        $dialogsError = null;
        $liveCalls = 0;
        try {
            $live = new \Ownswitch\Services\Reports\LiveDialogStatsService($pdo);
            $all = $live->dialogs();
            $dialogsError = $all['error'] ?? null;
            foreach ($all['dialogs'] ?? [] as $d) {
                $tid = (int) ($d['trunk_id'] ?? 0);
                if ($tid <= 0 || !isset($trunkIdSet[$tid])) {
                    continue;
                }
                $d['trunk_name'] = $trunkNameById[$tid] ?? ('#' . $tid);
                $dialogs[] = $d;
            }
            $liveCalls = count($dialogs);
        } catch (\Throwable $e) {
            $dialogsError = $e->getMessage();
        }

        $window = (int) ($r->query('window') ?? 60);
        if (!in_array($window, [5, 15, 30, 60], true)) {
            $window = 60;
        }
        $trunkStats = $this->providerTrunkStats($cid, $window, $trunks);

        return [
            'providerBalance' => $balance,
            'providerCurrency' => $currency,
            'providerTrunks' => $trunks,
            'providerRates' => $rates,
            'providerPayments' => $payments,
            'providerCdrs' => $cdrs,
            'providerLatestTrunkId' => $latestTrunkId,
            'providerLatestDisposition' => $latestDisposition,
            'providerDialogs' => $dialogs,
            'providerDialogsError' => $dialogsError,
            'providerLiveCalls' => $liveCalls,
            'providerTrunkStats' => $trunkStats,
            'providerStatsWindow' => $window,
            'providerCapActive' => $capSummary['cap_active'],
            'providerCapLabel' => $capSummary['cap_label'],
            'providerAddPrefix' => $capSummary['add_prefix'],
            'providerAddPrefixLabel' => $capSummary['add_prefix_label'],
            'providerCcUsing' => $limitSummary['cc_using'],
            'providerCcAllowed' => $limitSummary['cc_allowed'],
            'providerCcUnlimited' => $limitSummary['cc_unlimited'],
            'providerCpsUsing' => $limitSummary['cps_using'],
            'providerCpsAllowed' => $limitSummary['cps_allowed'],
            'providerCpsUnlimited' => $limitSummary['cps_unlimited'],
        ];
    }

    /**
     * Header pills: whether any active trunk has CAP / add-prefix applied.
     *
     * @param list<array<string,mixed>> $trunks
     * @return array{cap_active:bool,cap_label:string,add_prefix:bool,add_prefix_label:string}
     */
    private function providerCapPrefixSummary(array $trunks): array
    {
        $caps = [];
        $prefixes = [];
        foreach ($trunks as $tr) {
            if (($tr['status'] ?? '') !== 'active') {
                continue;
            }
            $cap = trim((string) ($tr['rate_cap'] ?? ''));
            if ($cap !== '' && is_numeric($cap) && (float) $cap > 0) {
                $name = (string) ($tr['name'] ?? 'trunk');
                $fmt = rtrim(rtrim(number_format((float) $cap, 8, '.', ''), '0'), '.');
                $type = strtolower(trim((string) ($tr['rate_cap_type'] ?? '')));
                $typeLbl = $type === 'inter' ? 'Inter' : ($type === 'intra' ? 'Intra' : '');
                $caps[] = $name . ' @ ' . $fmt . ($typeLbl !== '' ? ' ' . $typeLbl : '');
            }
            $ap = trim((string) ($tr['add_prefix'] ?? ''));
            if ($ap !== '') {
                $name = (string) ($tr['name'] ?? 'trunk');
                $prefixes[] = $name . ' +' . $ap;
            }
        }
        return [
            'cap_active' => $caps !== [],
            'cap_label' => $caps === [] ? '' : implode(' · ', array_slice($caps, 0, 3))
                . (count($caps) > 3 ? ' +' . (count($caps) - 3) : ''),
            'add_prefix' => $prefixes !== [],
            'add_prefix_label' => $prefixes === [] ? '' : implode(' · ', array_slice($prefixes, 0, 3))
                . (count($prefixes) > 3 ? ' +' . (count($prefixes) - 3) : ''),
        ];
    }

    /**
     * Header Concurrent/CPS: live sum across trunks; allowed = sum of channel limits
     * (∞ if any unlimited) and highest CPS limit (∞ if any unlimited).
     *
     * @param list<array<string,mixed>> $trunks
     * @return array{
     *   cc_using:int,cc_allowed:int,cc_unlimited:bool,
     *   cps_using:int,cps_allowed:int,cps_unlimited:bool
     * }
     */
    private function providerLimitSummary(array $trunks): array
    {
        $ccUsing = 0;
        $ccAllowed = 0;
        $ccUnlimited = false;
        $cpsUsing = 0;
        $cpsAllowed = 0;
        $cpsUnlimited = false;
        foreach ($trunks as $tr) {
            if (($tr['status'] ?? '') !== 'active') {
                continue;
            }
            $ccUsing += (int) ($tr['_live_cc'] ?? 0);
            $cpsUsing += (int) ($tr['_live_cps'] ?? 0);
            $ch = (int) ($tr['max_channels'] ?? 0);
            if ($ch < 0 || !empty($tr['_unlimited_cc'])) {
                $ccUnlimited = true;
            } else {
                $ccAllowed += $ch;
            }
            $cps = (int) ($tr['max_cps'] ?? 0);
            if ($cps < 0 || !empty($tr['_unlimited_cps'])) {
                $cpsUnlimited = true;
            } elseif ($cps === 0) {
                $cps = 1;
                if ($cps > $cpsAllowed) {
                    $cpsAllowed = $cps;
                }
            } elseif ($cps > $cpsAllowed) {
                $cpsAllowed = $cps;
            }
        }
        return [
            'cc_using' => $ccUsing,
            'cc_allowed' => $ccAllowed,
            'cc_unlimited' => $ccUnlimited,
            'cps_using' => $cpsUsing,
            'cps_allowed' => $cpsAllowed,
            'cps_unlimited' => $cpsUnlimited,
        ];
    }

    /**
     * @param list<array<string,mixed>> $trunks
     * @return list<array<string,mixed>>
     */
    private function enrichTrunkPresence(array $trunks): array
    {
        $prov = OpensipsProvisioner::fromConfig();
        $fsOk = $prov->enabled();
        foreach ($trunks as &$row) {
            $host = (string) ($row['host'] ?? '');
            $port = (int) ($row['port'] ?? 5060);
            $active = ($row['status'] ?? '') === 'active';
            $mode = strtolower((string) ($row['auth_mode'] ?? 'ip'));
            if (!$active || $host === '') {
                $row['latency_ms'] = '—';
                continue;
            }
            if ($mode === 'register' && $fsOk) {
                $user = trim((string) ($row['auth_username'] ?? ''));
                $st = $prov->registrantStatus((int) ($row['id'] ?? 0), $host, $user);
                $online = !empty($st['online']);
                $state = strtoupper((string) ($st['state'] ?? ($online ? 'REGED' : 'UNREGED')));
                $ms = null;
                if ($online || strtolower((string) ($row['qualify'] ?? 'yes')) === 'yes') {
                    $ms = SipOptionsProbe::rttMs($host, $port, 1.5, $user !== '' ? $user : null);
                }
                $row['latency_ms'] = [
                    'online' => $online,
                    'ms' => ($ms !== null && $ms > 0) ? $ms : null,
                    'state' => $online ? 'REGED' : $state,
                ];
                continue;
            }
            $qualify = strtolower((string) ($row['qualify'] ?? 'yes')) === 'yes';
            if (!$qualify) {
                $row['latency_ms'] = '—';
                continue;
            }
            $gw = $fsOk ? $prov->gatewayStatus((int) ($row['id'] ?? 0)) : ['online' => false, 'state' => ''];
            $gwOnline = $fsOk && !empty($gw['online']);
            $ms = SipOptionsProbe::rttMs($host, $port, 2.5);
            $online = $gwOnline || ($ms !== null && $ms > 0);
            $state = $gwOnline
                ? (string) ($gw['state'] ?? 'Active')
                : (($ms !== null && $ms > 0) ? 'Active' : 'offline');
            $row['latency_ms'] = [
                'online' => $online,
                'ms' => ($ms !== null && $ms > 0) ? $ms : null,
                'state' => strtoupper($state !== '' ? $state : ($online ? 'Active' : 'offline')),
            ];
        }
        unset($row);
        return $trunks;
    }

    /**
     * @param list<array<string,mixed>> $trunks
     * @return list<array<string,mixed>>
     */
    private function providerTrunkStats(int $carrierId, int $windowMin, array $trunks): array
    {
        $since = gmdate('Y-m-d H:i:s', time() - max(1, $windowMin) * 60);
        $byTid = [];
        try {
            $st = $this->db()->prepare(
                "SELECT c.carrier_trunk_id AS trunk_id,
                        COUNT(*) AS attempts,
                        SUM(CASE WHEN c.disposition = 'ANSWERED' THEN 1 ELSE 0 END) AS answered,
                        AVG(CASE WHEN c.disposition = 'ANSWERED' AND c.duration_actual > 0
                                 THEN c.duration_actual ELSE NULL END) AS acd,
                        COALESCE(SUM(c.carrier_cost), 0) AS cost
                 FROM cdrs c
                 WHERE c.carrier_id = ? AND c.setup_at >= ?
                   AND c.carrier_trunk_id IS NOT NULL
                 GROUP BY c.carrier_trunk_id"
            );
            $st->execute([$carrierId, $since]);
            foreach ($st->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
                $tid = (int) ($row['trunk_id'] ?? 0);
                if ($tid <= 0) {
                    continue;
                }
                $attempts = (int) ($row['attempts'] ?? 0);
                $answered = (int) ($row['answered'] ?? 0);
                $byTid[$tid] = [
                    'trunk_id' => $tid,
                    'attempts' => $attempts,
                    'answered' => $answered,
                    'asr' => $attempts > 0 ? round(100.0 * $answered / $attempts, 2) : 0.0,
                    'acd' => (float) ($row['acd'] ?? 0),
                    'cost' => (string) ($row['cost'] ?? '0'),
                ];
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] provider trunk stats: ' . $e->getMessage());
        }

        $out = [];
        foreach ($trunks as $tr) {
            $tid = (int) ($tr['id'] ?? 0);
            if ($tid <= 0) {
                continue;
            }
            $base = $byTid[$tid] ?? [
                'trunk_id' => $tid,
                'attempts' => 0,
                'answered' => 0,
                'asr' => 0.0,
                'acd' => 0.0,
                'cost' => '0',
            ];
            $base['trunk_name'] = (string) ($tr['name'] ?? ('#' . $tid));
            $base['auth_mode'] = (string) ($tr['auth_mode'] ?? 'ip');
            $base['status'] = (string) ($tr['status'] ?? '');
            // Only show trunks with traffic, or all active trunks if none have traffic
            $out[] = $base;
        }
        usort($out, static function ($a, $b) {
            return ((int) ($b['attempts'] ?? 0)) <=> ((int) ($a['attempts'] ?? 0));
        });
        $withTraffic = array_values(array_filter($out, static fn ($r) => (int) ($r['attempts'] ?? 0) > 0));
        return $withTraffic !== [] ? $withTraffic : $out;
    }
}
