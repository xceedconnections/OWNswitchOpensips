<?php

declare(strict_types=1);

namespace Ownswitch\Services\Sip;

use Ownswitch\App;
use Ownswitch\Integrations\OpenSIPS\OpensipsProvisioner;
use Ownswitch\Support\SipHosts;

/**
 * Live presence + SIP OPTIONS RTT for portal SIP Users.
 * Dynamic peers: OpenSIPS usrloc. IP peers: REGISTER match when present, else OPTIONS to the allowed IP.
 *
 * OPTIONS probes are budgeted so a dead multi-IP peer cannot exhaust PHP-FPM and cause nginx 504s.
 */
final class SipPresenceService
{
    /** @var array<string, array{online:bool,ms:?int,state:string,at:float}> */
    private static array $sticky = [];

    /** Wall-clock budget for all OPTIONS probes in one HTTP request (seconds). */
    private const PROBE_BUDGET_SEC = 1.2;

    /** Reuse last-good Live without re-probing for this long (seconds). */
    private const STICKY_FRESH_SEC = 45.0;

    /** Keep offline sticky briefly so we do not flip-flop. */
    private const STICKY_HOLD_SEC = 90.0;

    /** Hard cap on peers probed per account (remaining peers use sticky / offline). */
    private const MAX_PEERS_PROBED = 8;

    private float $deadline = 0.0;

    /**
     * @param array<string,mixed> $row sip_accounts row
     * @param array<string, array<string,mixed>>|null $regs preloaded usrloc map
     * @return array{online:bool,ms:?int,state:string,contact:string,received:string,peers:list<array{ip:string,port:int,online:bool,ms:?int,state:string}>}
     */
    public function forAccount(array $row, ?array $regs = null): array
    {
        if ($this->deadline <= 0.0) {
            $this->deadline = microtime(true) + self::PROBE_BUDGET_SEC;
        }

        $user = strtolower(trim((string) ($row['username'] ?? '')));
        $qualify = strtolower((string) ($row['qualify'] ?? 'yes')) === 'yes';
        $hostRaw = (string) ($row['sip_host'] ?? 'dynamic');
        $peerIps = SipHosts::parse($hostRaw);
        $port = (int) ($row['sip_port'] ?? 5060);
        if ($port <= 0) {
            $port = 5060;
        }
        $isDynamic = $peerIps === [];
        $accountId = (int) ($row['id'] ?? 0);
        $stickyKey = $accountId > 0 ? 'acct:' . $accountId : ('user:' . $user . ':' . $hostRaw);
        $now = microtime(true);

        if ($regs === null) {
            $prov = OpensipsProvisioner::fromConfig();
            $regs = $prov->enabled() ? $prov->registeredContacts() : [];
        }

        $reg = $this->findRegistration($user, $regs);
        if ($reg !== null) {
            $exp = (int) ($reg['expires'] ?? 0);
            if ($exp > 0 && $exp <= time()) {
                $reg = null;
            }
        }

        $online = false;
        $ms = null;
        $state = '';
        $peers = [];

        if ($reg !== null) {
            $state = strtoupper(trim((string) ($reg['state'] ?? 'REGED')));
            if ($state === '') {
                $state = 'REGED';
            }
            $reachable = !isset($reg['reachable']) || !empty($reg['reachable']);
            $ipOk = $isDynamic;
            if (!$isDynamic) {
                foreach ($peerIps as $pip) {
                    if ($this->registrationMatchesIp($reg, $pip)) {
                        $ipOk = true;
                        break;
                    }
                }
            }
            if (!$reachable || !$ipOk || $state === 'UNREACHABLE' || $state === 'UNREGISTERED') {
                $online = false;
                $ms = null;
                $state = !$ipOk && $reachable ? 'offline' : ($state !== '' ? $state : 'UNREACHABLE');
            } else {
                $online = true;
                $fromFs = (int) ($reg['latency_ms'] ?? 0);
                if ($fromFs > 0) {
                    $ms = $fromFs;
                }
            }
        }

        // Dynamic / REGISTER: one OPTIONS probe only when usrloc has no latency.
        if ($online && $qualify && ($ms === null || $ms <= 0) && $user !== '' && is_array($reg)) {
            if (!$this->stickyFresh($stickyKey, $now)) {
                $ms = $this->probeRegisteredContact($reg, $user);
            } else {
                $prev = self::$sticky[$stickyKey];
                $ms = isset($prev['ms']) && is_numeric($prev['ms']) ? (int) $prev['ms'] : null;
                $state = (string) ($prev['state'] ?? $state);
            }
        }

        if (!$isDynamic) {
            $probed = 0;
            foreach ($peerIps as $pip) {
                $peerKey = $stickyKey . ':ip:' . $pip;
                $pOnline = false;
                $pMs = null;
                $pState = 'offline';

                if ($reg !== null && $this->registrationMatchesIp($reg, $pip)) {
                    $reachable = !isset($reg['reachable']) || !empty($reg['reachable']);
                    $st = strtoupper(trim((string) ($reg['state'] ?? 'REGED')));
                    if ($st === '') {
                        $st = 'REGED';
                    }
                    if ($reachable && $st !== 'UNREACHABLE' && $st !== 'UNREGISTERED') {
                        $pOnline = true;
                        $pState = $st;
                        $fromFs = (int) ($reg['latency_ms'] ?? 0);
                        if ($fromFs > 0) {
                            $pMs = $fromFs;
                        }
                    } else {
                        $pState = $st !== '' ? $st : 'UNREACHABLE';
                    }
                }

                // Prefer fresh sticky over another OPTIONS round-trip.
                if ((!$pOnline || $pMs === null || $pMs <= 0) && $this->stickyFresh($peerKey, $now)) {
                    $prev = self::$sticky[$peerKey];
                    $pOnline = !empty($prev['online']);
                    $pMs = isset($prev['ms']) && is_numeric($prev['ms']) ? (int) $prev['ms'] : null;
                    $pState = (string) ($prev['state'] ?? ($pOnline ? 'IP AUTH' : 'offline'));
                } elseif (!$pOnline && $qualify && $probed < self::MAX_PEERS_PROBED && $this->budgetLeft() > 0.15) {
                    $probed++;
                    $probe = SipOptionsProbe::rttMs($pip, $port, min(0.7, $this->budgetLeft()), $user !== '' ? $user : null);
                    if ($probe !== null && $probe > 0) {
                        $pOnline = true;
                        $pMs = $probe;
                        $pState = 'IP AUTH';
                    }
                }

                if ($pOnline && $pMs !== null && $pMs > 0) {
                    self::$sticky[$peerKey] = [
                        'online' => true,
                        'ms' => $pMs,
                        'state' => $pState,
                        'at' => $now,
                    ];
                } elseif (!$pOnline && isset(self::$sticky[$peerKey])) {
                    $prev = self::$sticky[$peerKey];
                    if (!empty($prev['online']) && ($now - (float) $prev['at']) < self::STICKY_HOLD_SEC) {
                        $pOnline = true;
                        $pMs = isset($prev['ms']) && is_numeric($prev['ms']) ? (int) $prev['ms'] : null;
                        $pState = (string) ($prev['state'] ?? 'IP AUTH');
                    }
                }

                $peers[] = [
                    'ip' => $pip,
                    'port' => $port,
                    'online' => $pOnline,
                    'ms' => ($pMs !== null && $pMs > 0) ? $pMs : null,
                    'state' => $pState,
                ];
            }

            // Account-level Live = best online peer (lowest ms).
            if ($peers !== []) {
                $best = null;
                foreach ($peers as $p) {
                    if (empty($p['online'])) {
                        continue;
                    }
                    if ($best === null) {
                        $best = $p;
                        continue;
                    }
                    $a = $p['ms'] ?? PHP_INT_MAX;
                    $b = $best['ms'] ?? PHP_INT_MAX;
                    if ($a < $b) {
                        $best = $p;
                    }
                }
                if ($best !== null) {
                    $online = true;
                    $ms = $best['ms'] ?? null;
                    $state = (string) ($best['state'] ?? 'IP AUTH');
                } elseif (!$online) {
                    $state = 'offline';
                }
            }
        } elseif (!$online) {
            $state = $state !== '' ? $state : 'offline';
        }

        if ($online && $ms !== null && $ms > 0) {
            self::$sticky[$stickyKey] = [
                'online' => true,
                'ms' => $ms,
                'state' => $state !== '' ? $state : 'IP AUTH',
                'at' => $now,
            ];
        } elseif (!$online && isset(self::$sticky[$stickyKey])) {
            $prev = self::$sticky[$stickyKey];
            if (!empty($prev['online']) && ($now - (float) $prev['at']) < self::STICKY_HOLD_SEC) {
                $online = true;
                $ms = isset($prev['ms']) && is_numeric($prev['ms']) ? (int) $prev['ms'] : null;
                $state = (string) ($prev['state'] ?? 'IP AUTH');
            }
        }

        return [
            'online' => $online,
            'ms' => ($ms !== null && $ms > 0) ? $ms : null,
            'state' => $state !== '' ? $state : ($online ? 'REGED' : 'offline'),
            'contact' => (string) ($reg['contact'] ?? ''),
            'received' => (string) ($reg['received'] ?? ''),
            'peers' => $peers,
        ];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return list<array{id:int,username:string,online:bool,ms:?int,state:string,peers:list<array{ip:string,port:int,online:bool,ms:?int,state:string}>}>
     */
    public function forAccounts(array $rows): array
    {
        $this->deadline = microtime(true) + self::PROBE_BUDGET_SEC;
        $prov = OpensipsProvisioner::fromConfig();
        $regs = $prov->enabled() ? $prov->registeredContacts() : [];
        $out = [];
        foreach ($rows as $row) {
            $info = $this->forAccount($row, $regs);
            $out[] = [
                'id' => (int) ($row['id'] ?? 0),
                'username' => (string) ($row['username'] ?? ''),
                'online' => $info['online'],
                'ms' => $info['ms'],
                'state' => $info['state'],
                'peers' => $info['peers'],
            ];
        }
        return $out;
    }

    private function budgetLeft(): float
    {
        if ($this->deadline <= 0.0) {
            return self::PROBE_BUDGET_SEC;
        }
        return max(0.0, $this->deadline - microtime(true));
    }

    private function stickyFresh(string $key, float $now): bool
    {
        if (!isset(self::$sticky[$key])) {
            return false;
        }
        $prev = self::$sticky[$key];
        return !empty($prev['online'])
            && isset($prev['ms'])
            && is_numeric($prev['ms'])
            && (int) $prev['ms'] > 0
            && ($now - (float) $prev['at']) < self::STICKY_FRESH_SEC;
    }

    /**
     * @param array<string,mixed> $reg
     */
    private function probeRegisteredContact(array $reg, string $user): ?int
    {
        if ($this->budgetLeft() < 0.15) {
            return null;
        }
        $timeout = min(0.8, $this->budgetLeft());
        $probeHost = trim((string) App::config('app.integrations.opensips.public_ip', ''));
        if ($probeHost === '') {
            $probeHost = trim((string) App::config('app.integrations.opensips.sip_domain', ''));
        }
        $probePort = (int) App::config('app.integrations.opensips.sip_port', 5060);
        if ($probePort <= 0) {
            $probePort = 5060;
        }
        $ms = null;
        if ($probeHost !== '') {
            $ms = SipOptionsProbe::rttMs($probeHost, $probePort, $timeout, $user);
        }
        if ($ms !== null && $ms > 0) {
            return $ms;
        }
        foreach (['received', 'contact'] as $uriKey) {
            if ($this->budgetLeft() < 0.15) {
                break;
            }
            $uri = trim((string) ($reg[$uriKey] ?? ''));
            if ($uri === '') {
                continue;
            }
            $ep = SipOptionsProbe::endpointFromUri($uri);
            if ($ep === null || $ep['host'] === '') {
                continue;
            }
            $ms = SipOptionsProbe::rttMs(
                $ep['host'],
                $ep['port'],
                min(0.6, $this->budgetLeft()),
                $user !== '' ? $user : ($ep['user'] ?: null)
            );
            if ($ms !== null && $ms > 0) {
                return $ms;
            }
        }
        return null;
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

    /** @param array<string,mixed> $reg */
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
}
