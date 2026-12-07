<?php

declare(strict_types=1);

/**
 * OpenSIPS exec helper: pick SIP username for a shared peer IP using dialled plan prefix.
 *
 *   php bin/dial-ip-resolve.php <source_ip> <dialed_digits>
 *
 * stdout: user=<sip_user>;reason=plan_prefix|sole|ambiguous|none;candidates=N;prefix=66
 * exit 0 always (OpenSIPS reads body; empty user = keep address context / reject later)
 */

$root = dirname(__DIR__);
require $root . '/app/bootstrap.php';

use Ownswitch\App;
use Ownswitch\Services\Dial\IpSipUserResolver;

$ip = isset($argv[1]) ? trim((string) $argv[1]) : '';
$dst = isset($argv[2]) ? trim((string) $argv[2]) : '';

$empty = 'reason=none;candidates=0';
try {
    $hit = (new IpSipUserResolver(App::db()))->resolve($ip, $dst);
} catch (\Throwable) {
    fwrite(STDOUT, $empty . "\n");
    exit(0);
}
if ($hit === null) {
    fwrite(STDOUT, $empty . "\n");
    exit(0);
}
$user = preg_replace('/[^A-Za-z0-9_.\-]/', '', (string) ($hit['user'] ?? '')) ?? '';
$reason = preg_replace('/[^A-Za-z0-9_.\-]/', '', (string) ($hit['reason'] ?? 'none')) ?? 'none';
$pfx = preg_replace('/\D+/', '', (string) ($hit['prefix'] ?? '')) ?? '';
$n = (int) ($hit['candidates'] ?? 0);
$chunks = ['reason=' . $reason, 'candidates=' . $n];
if ($user !== '') {
    array_unshift($chunks, 'user=' . $user);
}
if ($pfx !== '') {
    $chunks[] = 'prefix=' . $pfx;
}
fwrite(STDOUT, implode(';', $chunks) . "\n");
exit(0);
