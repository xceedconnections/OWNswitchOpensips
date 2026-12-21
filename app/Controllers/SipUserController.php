<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\App;
use Ownswitch\Http\Request;
use Ownswitch\Integrations\OpenSIPS\OpensipsProvisioner;
use Ownswitch\Repositories\BaseRepository;
use Ownswitch\Repositories\SipAccountRepository;
use Ownswitch\Services\Dnc\DncService;
use Ownswitch\Services\Routing\OpensipsRoutingSync;
use Ownswitch\Services\Sip\SharedSipIpService;
use Ownswitch\Services\Sip\SipOptionsProbe;
use Ownswitch\Services\Sip\SipPresenceService;
use Ownswitch\Services\Media\RecordingService;
use Ownswitch\Services\StirShaken\StirShakenCertificateService;
use Ownswitch\Support\Crypto;
use Ownswitch\Support\DstFormat;
use Ownswitch\Support\DstPrefixMap;
use Ownswitch\Support\MediaPolicy;
use Ownswitch\Support\SipCodecs;
use Ownswitch\Support\SipHosts;
use Ownswitch\Support\SipPeerOptions;

/**
 * SIP Users — OpenSIPS subscriber auth, fixed-host port, media/record, and peer signalling params.
 */
final class SipUserController extends CrudController
{
    protected string $base = '/sip-users';
    protected string $singular = 'SIP User';
    protected string $plural = 'SIP Users';
    /** Customers may view SIP users only — staff/reseller create and edit. */
    protected array $writeRoles = ['super_admin', 'admin', 'reseller'];
    /** @var list<int>|null */
    private ?array $cliRestrictionIds = null;
    protected string $emptyHint = 'No SIP users. Create an account so a phone or PBX can register to OpenSIPS.';

    private ?string $plainPassword = null;

    protected function repo(): BaseRepository
    {
        return new SipAccountRepository($this->db());
    }

    protected function filterColumns(): array
    {
        return ['customer_id', 'status'];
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

    /**
     * Active CallerID groups the actor may assign: global groups, plus groups bound to customers in scope.
     *
     * @return array<string,string>
     */
    private function callerIdGroupOptions(Request $r): array
    {
        $out = ['' => '— None —'];
        try {
            $scope = $this->scope($r);
            if ($scope->isGlobal()) {
                $st = $this->db()->query("SELECT id, name FROM callerid_groups WHERE status = 'active' ORDER BY name LIMIT 500");
            } else {
                $st = $this->db()->prepare(
                    "SELECT g.id, g.name FROM callerid_groups g
                     LEFT JOIN customers c ON c.id = g.customer_id
                     WHERE g.status = 'active'
                       AND (g.customer_id IS NULL OR g.customer_id = ? OR c.reseller_id = ?)
                     ORDER BY g.name LIMIT 500"
                );
                $resellerId = $scope->role === 'reseller' ? ($scope->resellerId ?? 0) : 0;
                $st->execute([$scope->isCustomerRole() ? ($scope->customerId ?? 0) : 0, $resellerId]);
            }
            foreach ($st->fetchAll() as $g) {
                $out[(string) $g['id']] = (string) $g['name'];
            }
        } catch (\Throwable) {
            // table not migrated yet
        }
        return $out;
    }

    private function ensureSipDncColumn(): void
    {
        try {
            $st = $this->db()->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sip_accounts' AND COLUMN_NAME = 'dnc_group_id'"
            );
            if ((int) $st->fetchColumn() === 0) {
                $this->db()->exec(
                    'ALTER TABLE sip_accounts ADD COLUMN dnc_group_id BIGINT UNSIGNED NULL DEFAULT NULL, ADD KEY idx_sip_accounts_dnc (dnc_group_id)'
                );
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] sip dnc_group_id ensure: ' . $e->getMessage());
        }
    }

    protected function fields(Request $r): array
    {
        DstFormat::ensureColumns($this->db());
        $this->ensureSipDncColumn();
        (new StirShakenCertificateService($this->db()))->ensureSipColumns();
        $f = [];
        if (!$this->scope($r)->isCustomerRole()) {
            $f[] = [
                'name' => 'customer_id',
                'label' => 'User',
                'type' => 'select',
                'required' => true,
                'options' => $this->customerOptions($r),
                'readonly_on_edit' => true,
                'list' => true,
                'help' => 'Billing customer this SIP account belongs to. Balance, tariffs, and CDRs follow this user.',
                'section' => 'Account',
            ];
        }
        $routes = ['' => '— use Tariff trunk group —'];
        try {
            foreach ($this->db()->query('SELECT id, name FROM routing_plans ORDER BY name LIMIT 500')->fetchAll() as $p) {
                $routes[$p['id']] = $p['name'];
            }
        } catch (\Throwable) {
        }

        array_push($f,
            [
                'name' => 'username',
                'label' => 'SIP user',
                'required' => true,
                'max' => 64,
                'pattern' => '/^[A-Za-z0-9._-]{3,64}$/',
                'readonly_on_edit' => true,
                'list' => true,
                'help' => 'SIP Authorization username (AOR). Used by OpenSIPS subscriber auth and shown on CDRs.',
                'section' => 'Account',
            ],
            [
                'name' => 'connection_mode',
                'label' => 'Type',
                'type' => 'select',
                'options' => SipPeerOptions::CONNECTION_MODE,
                'default' => 'dynamic',
                'help' => 'Username/password = Dynamic REGISTER. IP based = one or more fixed IPs and no password. Do not put the same IP on more than one IP-based user.',
                'section' => 'Account',
            ],
            [
                'name' => 'password',
                'label' => 'SIP password',
                'type' => 'password',
                'max' => 128,
                'help' => 'Required for username/password (Dynamic). Blank = auto-generate (create) or keep current (edit). Hidden for IP based.',
                'section' => 'Account',
            ],
            [
                'name' => 'sip_host',
                'label' => 'Allowed IP(s)',
                'type' => 'textarea',
                'rows' => 4,
                'max' => 1000,
                'default' => 'dynamic',
                'wide' => true,
                'help' => 'IP based only: one IPv4/IPv6 per line. Username/password mode always uses dynamic (IPs are cleared).',
                'placeholder' => "192.0.2.10\n203.0.113.20",
                'section' => 'Account',
            ],
            [
                'name' => 'sip_port',
                'label' => 'SIP port',
                'type' => 'int',
                'min' => 0,
                'max' => 65535,
                'default' => '5060',
                'help' => 'IP based: peer signalling port (e.g. 7777 for ViciDial). Opened on the firewall for that IP. 0 = any port.',
                'section' => 'Account',
            ],
            [
                'name' => 'qualify',
                'label' => 'Qualify',
                'type' => 'select',
                'options' => SipPeerOptions::YES_NO,
                'default' => 'yes',
                'help' => 'Dynamic users: Live status from OpenSIPS REGISTER. IP peers: Yes enables OPTIONS RTT on the list page.',
                'section' => 'Account',
            ],
            [
                'name' => 'status',
                'label' => 'Status',
                'type' => 'select',
                'required' => true,
                'options' => ['active' => 'Active', 'disabled' => 'Inactive'],
                'list' => true,
                'default' => 'active',
                'help' => 'Inactive SIP users cannot register or place calls. Active users follow balance and routing rules.',
                'section' => 'Account',
            ],
            [
                'name' => 'caller_id',
                'label' => 'CallerID number',
                'max' => 32,
                'pattern' => '/^\+?[0-9]{3,30}$/',
                'help' => 'Used when mode is Portal forced. This number is sent as the caller ID on every call. Trunk From user still wins if set.',
                'section' => 'CLI and dial format',
            ],
            [
                'name' => 'caller_id_mode',
                'label' => 'CallerID mode',
                'type' => 'select',
                'options' => SipPeerOptions::CALLER_ID_MODE,
                'default' => 'passthrough',
                'help' => 'Web dialer: any mode works — the CallerID field is sent as X-Ownswitch-Cli and applied by OpenSIPS. Softphone/ViciDial: Passthrough = From user; Softphone Display Name = digits in From display; Portal forced = CallerID number saved on this SIP user.',
                'section' => 'CLI and dial format',
            ],
            [
                'name' => 'callerid_group_id',
                'label' => 'CallerID group',
                'type' => 'select',
                'options' => $this->callerIdGroupOptions($r),
                'help' => 'Optional. Picks the outbound CLI from the group by dialled prefix (see Clients → CallerID). Leave empty to use the CallerID mode above.',
                'section' => 'CLI and dial format',
            ],
            [
                'name' => 'cli_restriction_ids',
                'label' => 'CLI restrictions',
                'type' => 'multiselect',
                'options' => $this->cliRestrictionOptions(),
                'add_label' => '+ Add CLI restriction…',
                'wide' => true,
                'help' => 'Select one or more lists. If this SIP user presents a caller ID from any selected list, the call is blocked (SIP 403, CDR: CLI restricted). Lists are created under Settings → CLI Restriction.',
                'section' => 'CLI and dial format',
            ],
            [
                'name' => 'cid_min_len',
                'label' => 'Min CallerID length (digits)',
                'type' => 'number',
                'min' => 0,
                'max' => 32,
                'help' => 'Leave blank to disable. Shorter CLI → 484 Wrong CallerID Length.',
                'section' => 'CLI and dial format',
            ],
            [
                'name' => 'cid_max_len',
                'label' => 'Max CallerID length (digits)',
                'type' => 'number',
                'min' => 0,
                'max' => 32,
                'help' => 'Leave blank to disable. Longer CLI → 484 Wrong CallerID Length.',
                'section' => 'CLI and dial format',
            ],
            [
                'name' => 'dst_format',
                'label' => 'Destination format',
                'type' => 'select',
                'options' => \Ownswitch\Support\DstFormat::OPTIONS,
                'default' => \Ownswitch\Support\DstFormat::AS_IS,
                'list' => true,
                'help' => 'Rewrite the dialled number before the trunk. E.164 with + : 12135550123 → +12135550123. Trunk Destination format is applied after this.',
                'section' => 'CLI and dial format',
            ],
            [
                'name' => 'dst_prefix_map',
                'label' => 'Destination prefix replace',
                'type' => 'textarea',
                'rows' => 4,
                'wide' => true,
                'help' => 'One rule per line: FROM=TO. Applied before tariff check, CDR, and vendor. Example: 2=12 turns 2138007447 into 12138007447 (matches plan tariff code 1). Do NOT add 3=13, 4=14, … for every digit — that forces a leading 1 on all dials so every call matches tariff 1. Leave empty to require the customer to dial a number that already matches the plan tariff (e.g. starts with 1). Longest FROM wins.',
                'section' => 'CLI and dial format',
            ],
            [
                'name' => 'stir_certificate_id',
                'label' => 'Stir Shaken Certificate',
                'type' => 'select',
                'options' => (new StirShakenCertificateService($this->db()))->options(true),
                'help' => 'Certificate from Settings → STIR/SHAKEN. Required with attestation to sign outbound Identity toward vendors. Leave empty to leave the current outbound flow unchanged.',
                'section' => 'StirShaken',
            ],
            [
                'name' => 'stir_attestation',
                'label' => 'Stir Shaken Attestation',
                'type' => 'select',
                'options' => [
                    '' => '— Off —',
                    'A' => 'A (Full attestation)',
                    'B' => 'B (Partial attestation)',
                    'C' => 'C (Gateway attestation)',
                ],
                'default' => '',
                'help' => 'SHAKEN attestation level placed in the PASSporT. Both certificate and A/B/C must be set for Identity headers to be added.',
                'section' => 'StirShaken',
            ],
            [
                'name' => 'notes',
                'label' => 'Description',
                'max' => 255,
                'section' => 'Account',
            ],

            [
                'name' => 'routing_plan_id',
                'label' => 'Trunk group',
                'type' => 'select',
                'options' => $routes,
                'list' => true,
                'help' => 'Fallback only when the matched tariff / plan prefix has no trunk group. Plan-prefix tariffs win (e.g. PP 65 → UNO TG).',
                'section' => 'Routing & media',
            ],
            [
                'name' => 'dnc_group_id',
                'label' => 'DNC group',
                'type' => 'select',
                'options' => $this->dncGroupOptions(),
                'list' => true,
                'help' => 'Block destinations in this Do Not Call list before any trunk/vendor is contacted (403). Trunk DNC is an extra check after routing.',
                'section' => 'Routing & media',
            ],
            [
                'name' => 'media_policy',
                'label' => 'Media / record',
                'type' => 'select',
                'options' => [
                    '' => 'Default (' . MediaPolicy::defaultLabel($this->db()) . ' — Settings)',
                    'direct' => 'Direct (direct media — peer RTP)',
                    'relay' => 'Relay (media via OpenSIPS / RTPengine)',
                    'record' => 'Record (relay + recording)',
                ],
                'list_options' => [
                    '' => 'Default (' . MediaPolicy::defaultLabel($this->db()) . ')',
                    'direct' => 'Direct',
                    'relay' => 'Relay',
                    'record' => 'Record',
                ],
                'default' => '',
                'list' => true,
                'help' => 'Default follows Settings → Default media policy (currently '
                    . MediaPolicy::defaultLabel($this->db())
                    . '). Direct = peer RTP. Relay = RTP via OpenSIPS/RTPengine. Record = Relay + WAV under recordings/.',
                'section' => 'Routing & media',
            ],
            [
                'name' => 'codecs',
                'label' => 'Codecs',
                'type' => 'multiselect',
                'options' => SipCodecs::formOptions(),
                'add_label' => '+ Add codec…',
                'wide' => true,
                'default' => SipCodecs::defaultStorage($this->db()),
                'help' => 'Offer order for OpenSIPS codec preference (G729, G711/ulaw/alaw, GSM, Opus, …). Blank on save keeps Settings → Default codecs. Does not affect REGISTER.',
                'section' => 'Routing & media',
            ],
            [
                'name' => 'max_channels',
                'label' => 'Call limit (CC)',
                'type' => 'int',
                'min' => -1,
                'max' => 10000,
                'required' => true,
                'default' => '2',
                'help' => 'Max concurrent calls for this SIP user. -1 = unlimited. Extra INVITEs are rejected and saved as CC-CPS limited.',
                'section' => 'Routing & media',
            ],
            [
                'name' => 'max_cps',
                'label' => 'CPS (calls/sec)',
                'type' => 'int',
                'min' => -1,
                'max' => 1000,
                'required' => true,
                'default' => '1',
                'help' => 'Max new calls per second for this SIP user. -1 = unlimited. Typical dialer: 10–50. 0 is treated as 1. Extra INVITEs are saved as CC-CPS limited.',
                'section' => 'Routing & media',
            ],
            [
                'name' => 'max_call_duration',
                'label' => 'Max call duration (s)',
                'type' => 'default_or_seconds',
                'min' => 60,
                'max' => 604800,
                'default' => '0',
                'system_seconds' => (new \Ownswitch\Services\Settings\MaxCallDuration($this->db()))->systemDefault(),
                'help' => 'Default uses Settings → Prepaid hard max call duration. Custom sets a max in seconds for this SIP user (dialog timeout).',
                'section' => 'Routing & media',
            ],
            [
                'name' => 'rate_cap',
                'label' => 'CAP (max tariff $/min)',
                'type' => 'number',
                'min' => 0,
                'placeholder' => '0.006',
                'help' => 'Compared to this customer’s sell Intra-R1 or Inter-R2 (see CAP rate type) for the dialled prefix — independent of trunk CAP. Blank = no CAP.',
                'section' => 'Routing & media',
            ],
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
                'help' => 'Which sell rate CAP compares before the call is connected. Only used when CAP is set. Leave as — when CAP is blank.',
                'section' => 'Routing & media',
            ],
            [
                'name' => 'rounding_method',
                'label' => 'Rounding Method',
                'type' => 'select',
                'options' => \Ownswitch\Support\RoundingMethod::options(),
                'default' => 'exact',
                'list' => true,
                'help' => 'How this SIP user’s sell charge is rounded. Exact keeps the calculated amount (e.g. 0.00065). Roundup ceilings to 4 decimals (0.00065 → 0.0007). Tariff rates are unchanged.',
                'section' => 'Routing & media',
            ],
            [
                'name' => 'dtmfmode',
                'label' => 'DTMF mode',
                'type' => 'select',
                'options' => SipPeerOptions::DTMF,
                'default' => 'RFC2833',
                'help' => 'OpenSIPS DTMF mode: RFC2833 = telephone-event (recommended), INFO = SIP INFO, Inband = audio tones (+ start_dtmf), Auto = OpenSIPS default.',
                'section' => 'Routing & media',
            ],
            [
                'name' => 'dtmf_pass',
                'label' => 'Allow DTMF (press 1)',
                'type' => 'select',
                'options' => SipPeerOptions::DTMF_PASS,
                'default' => 'yes',
                'help' => 'No = OpenSIPS block DTMF (keypad digits are not passed to the vendor/B-leg). Yes = pass through.',
                'section' => 'Routing & media',
            ],

            // Single list column: green/red dot + latency ms
            ['name' => 'presence', 'label' => 'Live', 'list' => true, 'list_only' => true, 'section' => 'Account'],
        );
        return $f;
    }

    protected function extra(Request $r): array
    {
        $shared = [];
        try {
            $shared = (new SharedSipIpService($this->db()))->findShared($this->scope($r), 40);
        } catch (\Throwable) {
            $shared = [];
        }
        return [
            'hideIdColumn' => true,
            'enhancedForm' => true,
            'sipLivePollUrl' => url('/api/live/sip-presence'),
            'listTopPartial' => $shared !== [] ? 'sip_users/shared_ip_alert' : null,
            'sharedSipIps' => $shared,
        ];
    }

    /**
     * Per-IP Live status for the edit/view IPs tab (IP-based peers only).
     * Prefer a live REGISTER match; otherwise OPTIONS RTT to the peer IP (ViciDial / IP AUTH).
     *
     * @return array{peerIpLatency: list<array{ip:string,port:int,online:bool,ms:?int,state:string}>, sipLivePollUrl:?string, sipLiveId:?int}
     */
    protected function formExtra(Request $r, ?array $existing): array
    {
        if ($existing === null) {
            return [
                'peerIpLatency' => [],
                'sipLivePollUrl' => null,
                'sipLiveId' => null,
                'sharedSipIps' => [],
                'asrCooldownBlock' => null,
            ];
        }
        $asrBlock = null;
        try {
            $u = strtolower(trim((string) ($existing['username'] ?? '')));
            if ($u !== '') {
                $map = (new \Ownswitch\Services\Dial\AsrCooldownService($this->db()))->activeBlocksByUsername();
                $asrBlock = $map[$u] ?? null;
            }
        } catch (\Throwable) {
            $asrBlock = null;
        }
        $sharedForForm = [];
        try {
            $sid = (int) ($existing['id'] ?? 0);
            foreach ((new SharedSipIpService($this->db()))->findShared($this->scope($r), 40) as $g) {
                if (in_array($sid, $g['ids'], true)) {
                    $sharedForForm[] = $g;
                }
            }
        } catch (\Throwable) {
            $sharedForForm = [];
        }
        $mode = $this->resolveConnectionMode($existing);
        $ips = SipHosts::parse((string) ($existing['sip_host'] ?? ''));
        if ($mode !== 'ip' || $ips === []) {
            return [
                'peerIpLatency' => [],
                'sipLivePollUrl' => null,
                'sipLiveId' => null,
                'sharedSipIps' => $sharedForForm,
                'listTopPartial' => $sharedForForm !== [] ? 'sip_users/shared_ip_alert' : null,
                'asrCooldownBlock' => $asrBlock,
            ];
        }
        // Do not OPTIONS-probe during HTML render — that blocked FPM and caused nginx 504s.
        // JS polls /api/live/sip-presence (budgeted) to paint Live ms.
        $port = (int) ($existing['sip_port'] ?? 5060);
        if ($port <= 0) {
            $port = 5060;
        }
        $peers = [];
        foreach ($ips as $ip) {
            $peers[] = [
                'ip' => $ip,
                'port' => $port,
                'online' => false,
                'ms' => null,
                'state' => '…',
            ];
        }
        return [
            'peerIpLatency' => $peers,
            'sipLivePollUrl' => url('/api/live/sip-presence'),
            'sipLiveId' => (int) ($existing['id'] ?? 0),
            'sharedSipIps' => $sharedForForm,
            'listTopPartial' => $sharedForForm !== [] ? 'sip_users/shared_ip_alert' : null,
            'asrCooldownBlock' => $asrBlock,
        ];
    }

    protected function enrichRows(Request $r, array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }
        $prov = OpensipsProvisioner::fromConfig();
        if (!$prov->enabled()) {
            App::session()->flash(
                'warning',
                'Cannot read OpenSIPS registrations: '
                . ($prov->initError() !== '' ? $prov->initError() : 'OPENSIPS_DB_* / OPENSIPS_ENABLED missing in ownswitch.env')
            );
        }
        // List HTML must stay fast — OPTIONS probes run only via /api/live/sip-presence (JS poll).
        $regs = $prov->enabled() ? $prov->registeredContacts() : [];
        $presence = new SipPresenceService();
        $sharedMap = [];
        try {
            $ids = array_map(static fn (array $r): int => (int) ($r['id'] ?? 0), $rows);
            $sharedMap = (new SharedSipIpService($this->db()))->sharedIpsForAccounts($this->scope($r), $ids);
        } catch (\Throwable) {
            $sharedMap = [];
        }
        foreach ($rows as &$row) {
            $hostRaw = (string) ($row['sip_host'] ?? 'dynamic');
            $peerIps = SipHosts::parse($hostRaw);
            // List column: show first IP or +N more
            if ($peerIps !== []) {
                $row['sip_host'] = $peerIps[0] . (count($peerIps) > 1 ? ' +' . (count($peerIps) - 1) : '');
            }
            $sid = (int) ($row['id'] ?? 0);
            $row['shared_ips'] = $sharedMap[$sid] ?? [];

            // Temporarily disable qualify so list render never blocks on UDP OPTIONS.
            $probeRow = $row;
            $probeRow['qualify'] = 'no';
            $info = $presence->forAccount($probeRow, $regs);
            $peers = is_array($info['peers'] ?? null) ? $info['peers'] : [];
            $row['presence'] = [
                'online' => $info['online'],
                'ms' => $info['ms'],
                'state' => $info['state'],
                'contact' => $info['contact'],
                'received' => $info['received'],
                'peers' => $peers,
            ];
            $row['reg_status'] = $info['online'] ? 'registered' : 'offline';
            $row['latency_ms'] = [
                'online' => $info['online'],
                'ms' => $info['ms'],
                'state' => $info['state'],
                'peers' => $peers,
            ];
        }
        unset($row);
        // Hide latency while ASR cool-down firewall DENY is active for that SIP user.
        try {
            $asrMap = (new \Ownswitch\Services\Dial\AsrCooldownService($this->db()))->activeBlocksByUsername();
            foreach ($rows as &$row) {
                $u = strtolower(trim((string) ($row['username'] ?? '')));
                $block = ($u !== '' && isset($asrMap[$u])) ? $asrMap[$u] : null;
                if ($block === null || empty($block['fw_applied'])) {
                    continue;
                }
                if (is_array($row['presence'] ?? null)) {
                    $row['presence']['ms'] = null;
                    $row['presence']['state'] = 'ASR blocked';
                    $row['presence']['asr_fw_blocked'] = true;
                }
                if (is_array($row['latency_ms'] ?? null)) {
                    $row['latency_ms']['ms'] = null;
                    $row['latency_ms']['state'] = 'ASR blocked';
                    $row['latency_ms']['asr_fw_blocked'] = true;
                }
            }
            unset($row);
        } catch (\Throwable) {
            // ignore
        }
        return $rows;
    }

    protected function prepare(Request $r, array $data, ?array $existing): array
    {
        $domain = (string) App::config('app.integrations.opensips.sip_domain', 'sip.example.test');
        $this->plainPassword = null;
        $pw = $data['password'] ?? null;
        unset($data['password']);

        $prevMode = $this->resolveConnectionMode($existing ?? []);
        $mode = strtolower(trim((string) ($data['connection_mode'] ?? '')));
        if (!isset(SipPeerOptions::CONNECTION_MODE[$mode])) {
            $hostGuess = trim((string) ($data['sip_host'] ?? ($existing['sip_host'] ?? 'dynamic')));
            $mode = SipHosts::parse($hostGuess) !== [] ? 'ip' : 'dynamic';
        }
        $data['connection_mode'] = $mode;

        if (array_key_exists('sip_port', $data)) {
            $p = (int) $data['sip_port'];
            $data['sip_port'] = ($p < 0 || $p > 65535) ? 5060 : $p;
        }

        if ($mode === 'ip') {
            $ips = SipHosts::parse(isset($data['sip_host']) ? (string) $data['sip_host'] : '');
            if ($ips === []) {
                throw new \DomainException(
                    'IP based Type requires at least one valid IP on Account → Allowed IP(s) (one per line).'
                );
            }
            $data['sip_host'] = implode(',', $ips);
            $port = (int) ($data['sip_port'] ?? ($existing['sip_port'] ?? 5060));
            if ($port < 0 || $port > 65535) {
                throw new \DomainException('SIP port must be 0–65535 (0 = any port).');
            }
            $data['sip_port'] = $port;
            // IP peers: clear digest secrets from portal + OpenSIPS
            $data['password_enc'] = null;
            $data['ha1'] = str_repeat('0', 32);
            $data['ha1b'] = str_repeat('0', 32);
            $data['password_changed_at'] = gmdate('Y-m-d H:i:s');
            $data['_clear_sip_secret'] = true;
            $pw = null; // ignore any posted password in IP mode
        } else {
            $data['sip_host'] = 'dynamic';
            $switchingFromIp = $existing !== null && $prevMode === 'ip';
            if ($switchingFromIp && ($pw === null || $pw === '')) {
                throw new \DomainException('Switching to Dynamic mode requires a new SIP password.');
            }
            if ($existing === null) {
                $data['domain'] = $domain;
                $pw = ($pw === null || $pw === '') ? self::generatePassword() : $pw;
                $username = (string) $data['username'];
            } else {
                $username = (string) $existing['username'];
                if ($pw !== null && $pw !== '') {
                    $data['domain'] = $domain;
                } else {
                    $domain = (string) $existing['domain'];
                }
            }
            if ($pw !== null && $pw !== '') {
                [$ha1, $ha1b] = OpensipsProvisioner::ha1($username, $domain, (string) $pw);
                $data['ha1'] = $ha1;
                $data['ha1b'] = $ha1b;
                $data['password_changed_at'] = gmdate('Y-m-d H:i:s');
                $this->plainPassword = (string) $pw;
                try {
                    $data['password_enc'] = Crypto::encrypt((string) $pw);
                } catch (\Throwable $e) {
                    throw new \DomainException('Could not store SIP password: ' . $e->getMessage());
                }
            }
        }

        if ($mode === 'ip') {
            if ($existing === null) {
                $data['domain'] = $domain;
            } else {
                $data['domain'] = (string) ($existing['domain'] ?? $domain);
            }
        }

        if (array_key_exists('media_policy', $data)) {
            $data['media_policy'] = MediaPolicy::normalizeStored(
                isset($data['media_policy']) ? (string) $data['media_policy'] : null
            );
        }
        if (array_key_exists('codecs', $data)) {
            $stored = SipCodecs::toStorage($data['codecs'] ?? null);
            if ($stored === null) {
                // Create → Settings default. Edit with blank chips → keep previous (avoid gateway/XML churn).
                $data['codecs'] = $existing === null
                    ? SipCodecs::defaultStorage($this->db())
                    : ($existing['codecs'] ?? null);
            } else {
                $data['codecs'] = $stored;
            }
        } elseif ($existing === null) {
            $data['codecs'] = SipCodecs::defaultStorage($this->db());
        }
        $data['dst_format'] = DstFormat::normalize(
            isset($data['dst_format']) ? (string) $data['dst_format'] : null
        );
        DstPrefixMap::ensureColumn($this->db());
        if (array_key_exists('dst_prefix_map', $data)) {
            $data['dst_prefix_map'] = DstPrefixMap::normalize(
                isset($data['dst_prefix_map']) ? (string) $data['dst_prefix_map'] : null
            );
            if ($data['dst_prefix_map'] === '') {
                $data['dst_prefix_map'] = null;
            }
        }
        $tg = $data['routing_plan_id'] ?? null;
        $data['routing_plan_id'] = ($tg === null || $tg === '') ? null : (int) $tg;
        if (!array_key_exists('dnc_group_id', $data) || $data['dnc_group_id'] === '' || $data['dnc_group_id'] === null) {
            $data['dnc_group_id'] = null;
        } else {
            $data['dnc_group_id'] = (int) $data['dnc_group_id'];
            if ($data['dnc_group_id'] <= 0) {
                $data['dnc_group_id'] = null;
            } else {
                $opts = $this->dncGroupOptions();
                if (!isset($opts[(string) $data['dnc_group_id']])) {
                    throw new \DomainException('Select a valid DNC group.');
                }
            }
        }

        $gid = $data['callerid_group_id'] ?? null;
        if ($gid === null || $gid === '' || (int) $gid <= 0) {
            $data['callerid_group_id'] = null;
        } else {
            $data['callerid_group_id'] = (int) $gid;
            if (!isset($this->callerIdGroupOptions($r)[(string) $data['callerid_group_id']])) {
                throw new \DomainException('Select a valid CallerID group.');
            }
            $gst = $this->db()->prepare('SELECT customer_id FROM callerid_groups WHERE id = ?');
            $gst->execute([$data['callerid_group_id']]);
            $groupCustomer = $gst->fetchColumn();
            $ownerCustomer = (int) ($data['customer_id'] ?? ($existing['customer_id'] ?? 0));
            if ($groupCustomer !== false && $groupCustomer !== null && (int) $groupCustomer !== $ownerCustomer) {
                throw new \DomainException('This CallerID group belongs to a different customer.');
            }
        }

        $stirCert = $data['stir_certificate_id'] ?? null;
        if ($stirCert === null || $stirCert === '' || (int) $stirCert <= 0) {
            $data['stir_certificate_id'] = null;
        } else {
            $data['stir_certificate_id'] = (int) $stirCert;
            $stirOpts = (new StirShakenCertificateService($this->db()))->options(true);
            if (!isset($stirOpts[(string) $data['stir_certificate_id']])) {
                throw new \DomainException('Select a valid STIR/SHAKEN certificate.');
            }
        }
        $attest = strtoupper(trim((string) ($data['stir_attestation'] ?? '')));
        $data['stir_attestation'] = in_array($attest, ['A', 'B', 'C'], true) ? $attest : null;
        if ($data['stir_attestation'] !== null && $data['stir_certificate_id'] === null) {
            throw new \DomainException('Choose a STIR/SHAKEN certificate when attestation is set.');
        }

        $cid = trim((string) ($data['caller_id'] ?? ''));
        $data['caller_id'] = $cid !== '' ? $cid : null;
        $cidMode = strtolower(trim((string) ($data['caller_id_mode'] ?? 'passthrough')));
        if (!isset(SipPeerOptions::CALLER_ID_MODE[$cidMode])) {
            $cidMode = $cid !== '' ? 'fixed' : 'passthrough';
        }
        // Fixed mode with empty number → treat as passthrough so ViciDial CLI is kept
        if ($cidMode === 'fixed' && $cid === '') {
            $cidMode = 'passthrough';
        }
        $data['caller_id_mode'] = $cidMode;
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
        $dp = strtolower(trim((string) ($data['dtmf_pass'] ?? 'yes')));
        $data['dtmf_pass'] = $dp === 'no' ? 'no' : 'yes';
        $dtmf = (string) ($data['dtmfmode'] ?? 'RFC2833');
        if (!isset(SipPeerOptions::DTMF[$dtmf])) {
            $dtmf = 'RFC2833';
        }
        $data['dtmfmode'] = $dtmf;
        if (array_key_exists('max_cps', $data)) {
            $cps = (int) $data['max_cps'];
            if ($cps < -1) {
                $cps = -1;
            }
            if ($cps > 1000) {
                $cps = 1000;
            }
            // 0 is meaningless for rate limit → treat as 1
            $data['max_cps'] = $cps === 0 ? 1 : $cps;
        }
        if (array_key_exists('max_call_duration', $data)) {
            $mcd = (int) $data['max_call_duration'];
            if ($mcd < 0) {
                $mcd = 0;
            }
            if ($mcd > 604800) {
                $mcd = 604800;
            }
            // 1–59 → treat as mis-entry; bump to 60 when non-zero
            if ($mcd > 0 && $mcd < 60) {
                $mcd = 60;
            }
            $data['max_call_duration'] = $mcd;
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
        $rawLists = $data['cli_restriction_ids'] ?? null;
        unset($data['cli_restriction_ids']);
        $ids = [];
        if (is_array($rawLists)) {
            $parts = $rawLists;
        } else {
            $parts = preg_split('/[\s,]+/', (string) $rawLists) ?: [];
        }
        foreach ($parts as $part) {
            $n = (int) $part;
            if ($n > 0) {
                $ids[] = $n;
            }
        }
        $this->cliRestrictionIds = array_values(array_unique($ids));
        return $data;
    }

    protected function afterSave(Request $r, int $id, array $data, ?array $existing): ?string
    {
        if ($this->cliRestrictionIds !== null) {
            $this->syncCliRestrictions($id, $this->cliRestrictionIds);
        }
        $row = $this->repo()->findInternal($id);
        $prov = OpensipsProvisioner::fromConfig();
        $fw = new \Ownswitch\Services\System\SipPeerFirewallService();
        $connMode = $this->resolveConnectionMode($row ?? $data);
        if ($row) {
            if (!$prov->enabled()) {
                App::session()->flash('warning', 'Saved in portal, but OpenSIPS is not available: '
                    . ($prov->initError() !== '' ? $prov->initError() : 'OpenSIPS credentials missing'));
            } else {
                try {
                    if ($row['status'] === 'active') {
                        $effective = MediaPolicy::resolve(
                            isset($row['media_policy']) ? (string) $row['media_policy'] : null,
                            $this->db()
                        );
                        // Do not stamp $effective onto OpenSIPS media_policy when user is Default.
                        unset($row['_effective_media']);
                        if ($connMode === 'ip') {
                            $row['_clear_sip_secret'] = true;
                            $row['connection_mode'] = 'ip';
                        } elseif ($this->plainPassword !== null) {
                            $row['_plain_password'] = $this->plainPassword;
                        }
                        $prov->upsertSubscriber(
                            (string) $row['username'],
                            (string) $row['domain'],
                            (string) $row['ha1'],
                            (string) $row['ha1b'],
                            $row
                        );
                        $prov->syncSipPeerProfile(
                            (string) $row['username'],
                            $effective === 'record' ? 'record' : $effective,
                            (int) ($row['max_channels'] ?? 2),
                            $row
                        );
                        $prov->reloadAddresses();
                    } else {
                        $prov->removeSubscriber((string) $row['username'], (string) $row['domain']);
                        $prov->removeSipPeerProfile((string) $row['username']);
                        $prov->reloadAddresses();
                    }
                } catch (\Throwable $e) {
                    error_log('[ownswitch] OpenSIPS provision SIP user: ' . $e->getMessage());
                    App::session()->flash('warning', 'Saved, but OpenSIPS provisioning failed: ' . mb_substr($e->getMessage(), 0, 240));
                }
            }

            // Firewall: IP peers get allow rules; dynamic (password) opens 5060 world-wide;
            // IP-only installs lock 5060 to allow-listed peers/trunks + fail2ban.
            try {
                if ($row['status'] === 'active' && $connMode === 'ip') {
                    $peerPort = (int) ($row['sip_port'] ?? 5060);
                    $res = $fw->syncMany(
                        (string) $row['username'],
                        SipHosts::parse((string) ($row['sip_host'] ?? '')),
                        $peerPort
                    );
                    if (!$res['ok']) {
                        App::session()->flash('warning', 'SIP saved, but firewall sync failed: ' . mb_substr($res['detail'], 0, 200));
                    }
                } else {
                    $fw->remove((string) $row['username']);
                }
                $pol = (new \Ownswitch\Services\System\SipFirewallPolicyService($this->db()))->ensure();
                if (!$pol['ok']) {
                    App::session()->flash('warning', 'SIP firewall mode (' . $pol['mode'] . ') failed: ' . mb_substr($pol['detail'], 0, 160));
                }
            } catch (\Throwable $e) {
                error_log('[ownswitch] SIP peer firewall: ' . $e->getMessage());
                App::session()->flash('warning', 'SIP saved, but firewall update failed.');
            }

            // Keep OpenSIPS drouting in sync whenever trunk group is set/changed on a SIP user.
            $prevTg = (int) ($existing['routing_plan_id'] ?? 0);
            $newTg = (int) ($row['routing_plan_id'] ?? 0);
            if ($newTg > 0 || $prevTg !== $newTg) {
                $sync = OpensipsRoutingSync::pushNow($this->db(), $prov->enabled() ? $prov : null);
                if ($sync['warnings'] !== []) {
                    App::session()->flash(
                        'warning',
                        'SIP saved, but route sync warning: ' . mb_substr(implode(' | ', $sync['warnings']), 0, 240)
                    );
                }
            }

            // Record → Direct/Relay: OpenSIPS stops recording; pick up WAVs into Recordings menu.
            if (is_array($existing)) {
                try {
                    $prevMedia = MediaPolicy::resolve(
                        isset($existing['media_policy']) ? (string) $existing['media_policy'] : null,
                        $this->db()
                    );
                    $newMedia = MediaPolicy::resolve(
                        isset($row['media_policy']) ? (string) $row['media_policy'] : null,
                        $this->db()
                    );
                    if ($prevMedia === 'record' && $newMedia !== 'record') {
                        (new RecordingService($this->db()))->refreshRecordingsMenu(200);
                    }
                } catch (\Throwable $e) {
                    error_log('[ownswitch] recording discover after media change: ' . $e->getMessage());
                }
            }
        }
        if ($this->plainPassword !== null && $row && $connMode === 'dynamic') {
            $realm = (string) App::config('app.integrations.opensips.sip_domain', (string) $row['domain']);
            $proxy = trim((string) App::config('app.integrations.opensips.public_ip', ''));
            if ($proxy === '') {
                $proxy = $realm;
            }
            $port = (int) ($row['sip_port'] ?? 5060);
            if ($port <= 0) {
                $port = 5060;
            }
            return "SIP user saved. Softphone (no Proxy): User={$row['username']}  Pass={$this->plainPassword}  "
                . "Domain={$proxy} OR {$realm} OR any FQDN→{$proxy}  Port={$port} UDP. "
                . "Magnus-style: username+password+IP/FQDN — leave Outbound Proxy blank.";
        }
        if ($row && $connMode === 'ip' && $row['status'] === 'active') {
            $ips = SipHosts::parse((string) ($row['sip_host'] ?? ''));
            $peerPort = (int) ($row['sip_port'] ?? 5060);
            return 'IP based SIP peer saved. Allowed IPs=' . implode(', ', $ips)
                . " port={$peerPort}. Firewall updated for each IP.";
        }
        if ($row && $connMode === 'dynamic' && empty($row['password_enc'])) {
            App::session()->flash(
                'warning',
                'Re-save this SIP user with a password once so OpenSIPS can accept Domain=FQDN and Domain=IP.'
            );
        }
        return null;
    }

    protected function beforeDelete(Request $r, array $row): ?string
    {
        $customerName = null;
        $customerId = (int) ($row['customer_id'] ?? 0);
        if ($customerId > 0) {
            $st = $this->db()->prepare('SELECT name FROM customers WHERE id = ? LIMIT 1');
            $st->execute([$customerId]);
            $found = $st->fetchColumn();
            $customerName = is_string($found) ? $found : null;
        }
        (new \Ownswitch\Services\Cdr\CdrIdentityService($this->db()))->rememberSipAccount(
            (int) ($row['id'] ?? 0),
            (string) ($row['username'] ?? ''),
            $customerId > 0 ? $customerId : null,
            $customerName
        );
        return null;
    }

    protected function afterDelete(Request $r, array $row): void
    {
        $prov = OpensipsProvisioner::fromConfig();
        if ($prov->enabled()) {
            try {
                $prov->removeSubscriber((string) $row['username'], (string) $row['domain']);
                $prov->removeSipPeerProfile((string) $row['username']);
                $prov->reloadAddresses();
            } catch (\Throwable) {
                App::session()->flash('warning', 'Deleted locally, but OpenSIPS deprovisioning failed.');
            }
        }
        try {
            (new \Ownswitch\Services\System\SipPeerFirewallService())->remove((string) $row['username']);
            (new \Ownswitch\Services\System\SipFirewallPolicyService($this->db()))->ensure();
        } catch (\Throwable) {
        }
    }

    protected function formValues(Request $r, ?array $existing, array $values): array
    {
        if ($existing === null) {
            $qCid = $r->query('customer_id');
            if ((!isset($values['customer_id']) || (string) $values['customer_id'] === '')
                && is_string($qCid) && ctype_digit($qCid)) {
                $values['customer_id'] = $qCid;
            }
            $qMode = strtolower(trim((string) $r->query('connection_mode', '')));
            if ((!isset($values['connection_mode']) || (string) $values['connection_mode'] === '')
                && in_array($qMode, ['dynamic', 'ip'], true)) {
                $values['connection_mode'] = $qMode;
            }
        }
        if (MediaPolicy::isDefault(isset($values['media_policy']) ? (string) $values['media_policy'] : null)) {
            $values['media_policy'] = '';
        }
        $values['connection_mode'] = $this->resolveConnectionMode($values + ($existing ?? []));
        if (($values['connection_mode'] ?? '') === 'dynamic') {
            $values['sip_host'] = 'dynamic';
        } else {
            $values['sip_host'] = SipHosts::forForm((string) ($values['sip_host'] ?? ''));
        }
        if (!isset($values['max_cps']) || $values['max_cps'] === '' || $values['max_cps'] === null) {
            $values['max_cps'] = $existing['max_cps'] ?? '1';
        }
        if ($existing === null && (trim((string) ($values['codecs'] ?? '')) === '')) {
            $values['codecs'] = SipCodecs::defaultStorage($this->db());
        }
        if ($existing !== null && !array_key_exists('cli_restriction_ids', $values)) {
            try {
                $st = $this->db()->prepare('SELECT cli_restriction_id FROM sip_account_cli_restrictions WHERE sip_account_id = ? ORDER BY cli_restriction_id');
                $st->execute([(int) $existing['id']]);
                $ids = array_map('strval', $st->fetchAll(\PDO::FETCH_COLUMN) ?: []);
                $values['cli_restriction_ids'] = implode(',', $ids);
            } catch (\Throwable) {
                $values['cli_restriction_ids'] = '';
            }
        }
        return $values;
    }

    /** @return array<string,string> */
    private function cliRestrictionOptions(): array
    {
        $out = [];
        try {
            $rows = $this->db()->query("SELECT id, name FROM cli_restrictions WHERE status = 'active' ORDER BY name LIMIT 500")->fetchAll();
            foreach ($rows ?: [] as $row) {
                $out[(string) $row['id']] = (string) $row['name'];
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    /** @param list<int> $ids */
    private function syncCliRestrictions(int $sipId, array $ids): void
    {
        try {
            $this->db()->prepare('DELETE FROM sip_account_cli_restrictions WHERE sip_account_id = ?')->execute([$sipId]);
            if ($ids === []) {
                return;
            }
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $st = $this->db()->prepare("SELECT id FROM cli_restrictions WHERE id IN ({$ph})");
            $st->execute($ids);
            $valid = array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN) ?: []);
            $ins = $this->db()->prepare('INSERT INTO sip_account_cli_restrictions (sip_account_id, cli_restriction_id) VALUES (?,?)');
            foreach ($valid as $listId) {
                $ins->execute([$sipId, $listId]);
            }
        } catch (\Throwable $e) {
            error_log('[ownswitch] cli restriction assign: ' . $e->getMessage());
        }
    }

    /** @param array<string,mixed> $row */
    private function resolveConnectionMode(array $row): string
    {
        $mode = strtolower(trim((string) ($row['connection_mode'] ?? '')));
        if (isset(SipPeerOptions::CONNECTION_MODE[$mode])) {
            return $mode;
        }
        return SipHosts::parse((string) ($row['sip_host'] ?? '')) !== [] ? 'ip' : 'dynamic';
    }

    /**
     * @param array<string, array<string,mixed>> $regs
     * @return array<string,mixed>|null
     */
    private function findRegistration(string $user, array $regs): ?array
    {
        $user = strtolower(trim($user));
        if ($user === '') {
            return null;
        }
        if (isset($regs[$user]) && is_array($regs[$user])) {
            return $regs[$user];
        }
        foreach ($regs as $k => $info) {
            if (!is_array($info)) {
                continue;
            }
            $k = strtolower((string) $k);
            if ($k === $user || str_starts_with($k, $user . '@') || str_ends_with($k, '@' . $user)) {
                return $info;
            }
            $c = strtolower((string) ($info['contact'] ?? ''));
            if ($c !== '' && str_contains($c, 'sip:' . $user . '@')) {
                return $info;
            }
        }
        return null;
    }

    /** True when usrloc contact/received host equals the allowed peer IP. */
    private function registrationMatchesIp(array $reg, string $ip): bool
    {
        $ip = strtolower(trim($ip));
        if ($ip === '') {
            return false;
        }
        if (str_starts_with($ip, '[') && str_ends_with($ip, ']')) {
            $ip = substr($ip, 1, -1);
        }
        foreach (['received', 'contact'] as $uriKey) {
            $uri = trim((string) ($reg[$uriKey] ?? ''));
            if ($uri === '') {
                continue;
            }
            $ep = SipOptionsProbe::endpointFromUri($uri);
            if ($ep === null) {
                continue;
            }
            $host = strtolower(trim($ep['host']));
            if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
                $host = substr($host, 1, -1);
            }
            if ($host === $ip) {
                return true;
            }
        }
        return false;
    }

    public static function generatePassword(int $bytes = 15): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', 'Ab'), '=') . '7';
    }
}
