<?php

declare(strict_types=1);

namespace Ownswitch\Services\Reports;

use Ownswitch\Services\Dial\CallLimitService;
use Ownswitch\Services\Dial\LabDialogService;
use Ownswitch\Support\TenantScope;
use PDO;

/** Allowed vs live concurrent calls + CPS for a customer (ConnexCS-style CC/CPS badges). */
final class ConcurrentCallsService
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @return array{
     *   allowed:int,
     *   using:int,
     *   label:string,
     *   unlimited:bool,
     *   cps_using:int,
     *   cps_allowed:int,
     *   cps_unlimited:bool,
     *   cps_label:string
     * }
     */
    public function forCustomer(int $customerId): array
    {
        $allowed = 0;
        try {
            $st = $this->pdo->prepare('SELECT max_concurrent_calls FROM customers WHERE id = ?');
            $st->execute([$customerId]);
            $allowed = (int) ($st->fetchColumn() ?: 0);
        } catch (\Throwable) {
            $allowed = 0;
        }

        $sipUsers = [];
        $cpsAllowed = 0;
        $cpsUnlimited = false;
        try {
            $st = $this->pdo->prepare(
                "SELECT LOWER(username) AS u, max_cps
                 FROM sip_accounts WHERE customer_id = ? AND status = 'active'"
            );
            $st->execute([$customerId]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $u = strtolower(trim((string) ($row['u'] ?? '')));
                if ($u !== '') {
                    $sipUsers[] = $u;
                }
                $cps = (int) ($row['max_cps'] ?? 0);
                if ($cps < 0) {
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
        } catch (\Throwable) {
            $sipUsers = [];
        }

        $using = $this->countLive($sipUsers);
        $unlimited = $allowed < 0;
        $label = ($unlimited ? '∞' : (string) $allowed) . ' / ' . $using;

        $cpsUsing = $this->sumLiveCps($sipUsers);
        $cpsLabel = ($cpsUnlimited ? '∞' : (string) $cpsAllowed) . ' / ' . $cpsUsing;

        return [
            'allowed' => $allowed,
            'using' => $using,
            'label' => $label,
            'unlimited' => $unlimited,
            'cps_using' => $cpsUsing,
            'cps_allowed' => $cpsAllowed,
            'cps_unlimited' => $cpsUnlimited,
            'cps_label' => $cpsLabel,
            // Aliases used by live poll / ConnexCS-style UI
            'cps' => $cpsUsing,
            'cpsUsing' => $cpsUsing,
            'cpsAllowed' => $cpsAllowed,
            'cpsUnlimited' => $cpsUnlimited,
        ];
    }

    public function forScope(TenantScope $scope): array
    {
        if ($scope->customerId === null) {
            return [
                'allowed' => 0,
                'using' => 0,
                'label' => '0 / 0',
                'unlimited' => false,
                'cps_using' => 0,
                'cps_allowed' => 0,
                'cps_unlimited' => false,
                'cps_label' => '0 / 0',
                'cps' => 0,
                'cpsUsing' => 0,
                'cpsAllowed' => 0,
                'cpsUnlimited' => false,
            ];
        }
        return $this->forCustomer($scope->customerId);
    }

    /** @param list<string> $sipUsers lowercase usernames */
    private function countLive(array $sipUsers): int
    {
        if ($sipUsers === []) {
            return 0;
        }
        $set = array_fill_keys($sipUsers, true);
        $n = 0;
        $seen = [];

        // Same attribution as Dialogs tab / Calls Online (os_src + IP→user remap)
        try {
            $all = (new LiveDialogStatsService($this->pdo))->dialogs();
            foreach ($all['dialogs'] as $d) {
                if (!is_array($d)) {
                    continue;
                }
                $u = strtolower(trim((string) ($d['sip_user'] ?? $d['from_user'] ?? '')));
                if ($u === '' || !isset($set[$u])) {
                    continue;
                }
                $cid = (string) ($d['callid'] ?? '');
                $key = $cid !== '' ? $cid : ('row:' . $n);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $n++;
            }
        } catch (\Throwable) {
        }

        try {
            foreach ((new LabDialogService($this->pdo))->listNormalized() as $lab) {
                $u = strtolower((string) ($lab['sip_user'] ?? ''));
                if ($u === '' || !isset($set[$u])) {
                    continue;
                }
                $cid = (string) ($lab['callid'] ?? '');
                $key = $cid !== '' ? ('lab:' . $cid) : ('lab:' . $n);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $n++;
            }
        } catch (\Throwable) {
        }

        return $n;
    }

    /** @param list<string> $sipUsers */
    private function sumLiveCps(array $sipUsers): int
    {
        if ($sipUsers === []) {
            return 0;
        }
        $limits = new CallLimitService($this->pdo);
        $total = 0;
        foreach ($sipUsers as $u) {
            $total += $limits->peekCpsLive('sip:' . $u);
        }
        return $total;
    }
}
