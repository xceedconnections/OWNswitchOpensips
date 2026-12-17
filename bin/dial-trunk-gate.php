<?php

declare(strict_types=1);

/**
 * OpenSIPS exec helper (single per-trunk fork): CAP + trunk limits + trunk CallerID pick.
 *
 *   php bin/dial-trunk-gate.php <sip_username> <destination> <trunk_id> [callerid_group_id]
 *
 * Always exit 0. stdout:
 *   ALLOW … trunk_cid=…
 *   DENY_USER …   (UCAP final — no next trunk)
 *   DENY_UCAP …   (UCAP — try next trunk when listed in Failover SIP codes)
 *   DENY_TRUNK …  (TCAP — try next trunk when listed)
 *   DENY_TCAP …   (TCAP final — no next trunk)
 *   DENY_LIMIT …
 */

$root = dirname(__DIR__);
require $root . '/app/bootstrap.php';

use Ownswitch\App;
use Ownswitch\Services\Billing\RateCapService;
use Ownswitch\Services\Billing\RateResolver;
use Ownswitch\Services\Dial\CallLimitService;
use Ownswitch\Services\Dial\CallerIdPickerService;
use Ownswitch\Services\Dial\DialTrunkGateService;
use Ownswitch\Services\Settings\SettingsService;

$user = isset($argv[1]) ? (string) $argv[1] : '';
$dst = isset($argv[2]) ? (string) $argv[2] : '';
$tid = isset($argv[3]) ? (int) preg_replace('/\D+/', '', (string) $argv[3]) : 0;
$cidg = isset($argv[4]) ? (int) preg_replace('/\D+/', '', (string) $argv[4]) : 0;

$pdo = App::db();
$settings = new SettingsService($pdo);
$rates = new RateResolver($pdo, $settings);
$svc = new DialTrunkGateService(
    $pdo,
    new RateCapService($pdo, $rates),
    new CallLimitService($pdo),
    new CallerIdPickerService($pdo),
    $settings,
);
$res = $svc->authorize($user !== '' ? $user : null, $dst, $tid, $cidg);

if (!$res['ok']) {
    $cls = (string) ($res['deny_class'] ?? 'DENY_TRUNK');
    $reason = (string) ($res['deny'] ?? $res['reason'] ?? 'deny');
    $line = $cls . ' ' . $reason;
    fwrite(STDOUT, $line . "\n");
    fwrite(STDERR, $line . "\n");
    exit(0);
}

$cid = preg_replace('/[^0-9+]/', '', (string) ($res['trunk_cid'] ?? '')) ?? '';
$reason = preg_replace('/[^A-Za-z0-9_.\-]/', '_', (string) $res['reason']) ?? 'ok';
// Omit empty trunk_cid= — OpenSIPS {param.value} logs ERROR on bare "key=".
$parts = [
    'reason=' . $reason,
    'has_trunkcap=' . (int) $res['has_trunkcap'],
    'has_trklim=' . (int) $res['has_trklim'],
    'has_trunkcidg=' . (int) $res['has_trunkcidg'],
];
if ($cid !== '') {
    $parts[] = 'trunk_cid=' . $cid;
}
fwrite(STDOUT, implode(';', $parts) . "\n");
exit(0);
