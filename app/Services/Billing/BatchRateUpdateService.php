<?php

declare(strict_types=1);

namespace Ownswitch\Services\Billing;

use Ownswitch\Support\TenantScope;
use PDO;

/**
 * Mass-edit sell (rate_plan_tariffs) or buy (carrier_tariffs) rows.
 * Blank fields are left as they are. Prefix filter is starts-with or exact.
 */
final class BatchRateUpdateService
{
    public function __construct(private PDO $pdo)
    {
    }

    public static function prefixMatches(string $rowPrefix, string $filter, string $mode): bool
    {
        $row = preg_replace('/\D+/', '', $rowPrefix) ?? '';
        $pf = preg_replace('/\D+/', '', $filter) ?? '';
        if ($pf === '') {
            return true;
        }
        if ($mode === 'exact') {
            return $row === $pf;
        }
        return str_starts_with($row, $pf);
    }

    /**
     * @param list<int> $ids
     * @param array{
     *   rate_mode?:string,
     *   rate_value?:string,
     *   rate_inter_mode?:string,
     *   rate_inter_value?:string,
     *   prefix_filter?:?string,
     *   prefix_mode?:string,
     *   routing_plan_id?:?string,
     *   plan_prefix_id?:?string,
     *   initial_increment?:?string,
     *   subsequent_increment?:?string,
     *   additional_time?:?string,
     *   destination?:?string,
     *   status?:?string,
     *   connect_fee?:?string
     * } $changes
     * @return array{updated:int}
     */
    public function apply(string $kind, TenantScope $scope, array $ids, array $changes): array
    {
        $table = $kind === 'carrier' ? 'carrier_tariffs' : 'rate_plan_tariffs';
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0)));
        if ($ids === []) {
            return ['updated' => 0];
        }

        $rateValue = trim((string) ($changes['rate_value'] ?? ''));
        $rateMode = (string) ($changes['rate_mode'] ?? 'percent');
        $changeRate = $rateValue !== '';
        if ($changeRate) {
            $this->assertRateChange($rateMode, $rateValue, 'Intra-R1');
        }

        $rateInterValue = trim((string) ($changes['rate_inter_value'] ?? ''));
        $rateInterMode = (string) ($changes['rate_inter_mode'] ?? 'percent');
        $changeInter = $rateInterValue !== '';
        if ($changeInter) {
            $this->assertRateChange($rateInterMode, $rateInterValue, 'Inter-R2');
        }

        $initial = $this->block($changes['initial_increment'] ?? null, 'Initial block');
        $subsequent = $this->block($changes['subsequent_increment'] ?? null, 'Billing block');
        $additional = $this->additionalTime($changes['additional_time'] ?? null);
        $destination = trim((string) ($changes['destination'] ?? ''));
        $destination = $destination !== '' ? mb_substr($destination, 0, 120) : null;
        $status = trim((string) ($changes['status'] ?? ''));
        if ($status !== '' && !in_array($status, ['active', 'disabled'], true)) {
            throw new \InvalidArgumentException('Status must be active or disabled');
        }
        $status = $status !== '' ? $status : null;
        $connectFee = trim((string) ($changes['connect_fee'] ?? ''));
        if ($connectFee !== '') {
            if (!preg_match('/^\d+(\.\d{1,8})?$/', $connectFee)) {
                throw new \InvalidArgumentException('Connect fee must be a non-negative decimal');
            }
            $connectFee = RatingService::round($connectFee, 8);
        } else {
            $connectFee = null;
        }

        $setTrunk = false;
        $trunkId = null;
        if ($kind !== 'carrier' && array_key_exists('routing_plan_id', $changes) && $changes['routing_plan_id'] !== null && $changes['routing_plan_id'] !== '') {
            $setTrunk = true;
            $rawTrunk = (string) $changes['routing_plan_id'];
            if ($rawTrunk === '0') {
                $trunkId = null;
            } elseif (ctype_digit($rawTrunk) && (int) $rawTrunk > 0) {
                $trunkId = (int) $rawTrunk;
            } else {
                throw new \InvalidArgumentException('Trunk group is invalid');
            }
        }

        $setPrefix = false;
        $prefixId = null;
        $prefixPlanId = 0;
        if ($kind !== 'carrier' && array_key_exists('plan_prefix_id', $changes) && $changes['plan_prefix_id'] !== null && $changes['plan_prefix_id'] !== '') {
            $setPrefix = true;
            $rawPrefix = (string) $changes['plan_prefix_id'];
            if ($rawPrefix === '0') {
                $prefixId = null;
            } elseif (ctype_digit($rawPrefix) && (int) $rawPrefix > 0) {
                $prefixId = (int) $rawPrefix;
                $chk = $this->pdo->prepare('SELECT rate_plan_id FROM plan_prefixes WHERE id = ? LIMIT 1');
                $chk->execute([$prefixId]);
                $owner = $chk->fetchColumn();
                if ($owner === false) {
                    throw new \InvalidArgumentException('Plan prefix is invalid');
                }
                $prefixPlanId = (int) $owner;
            } else {
                throw new \InvalidArgumentException('Plan prefix is invalid');
            }
        }

        if (
            !$changeRate && !$changeInter && $initial === null && $subsequent === null && $additional === null
            && !$setTrunk && !$setPrefix
            && $destination === null && $status === null && $connectFee === null
        ) {
            throw new \InvalidArgumentException('Choose at least one field to update (Intra-R1/Inter-R2, additional time, blocks, destination, status, etc.).');
        }

        $prefixFilter = trim((string) ($changes['prefix_filter'] ?? ''));
        $prefixMode = ($changes['prefix_mode'] ?? 'starts') === 'exact' ? 'exact' : 'starts';

        [$tw, $tp] = $scope->where('none');
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $cols = 'id, rate, rate_inter, prefix, destination, initial_increment, subsequent_increment, additional_time, connect_fee, status';
        if ($kind !== 'carrier') {
            $cols .= ', routing_plan_id';
            if ($setPrefix) {
                $cols .= ', rate_plan_id, plan_prefix_id';
            }
        }
        $st = $this->pdo->prepare("SELECT {$cols} FROM `{$table}` WHERE id IN ({$ph}) AND ({$tw})");
        $st->execute([...$ids, ...$tp]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($prefixFilter !== '') {
            $rows = array_values(array_filter(
                $rows,
                static fn (array $row): bool => self::prefixMatches((string) ($row['prefix'] ?? ''), $prefixFilter, $prefixMode)
            ));
        }

        $n = 0;
        foreach ($rows as $row) {
            $set = [];
            $params = [];
            if ($changeRate) {
                $this->applyRateChange($set, $params, (string) ($row['rate'] ?? '0'), $rateMode, $rateValue, 'rate');
            }
            if ($changeInter) {
                $oldInter = trim((string) ($row['rate_inter'] ?? ''));
                if ($oldInter === '') {
                    $oldInter = (string) ($row['rate'] ?? '0');
                }
                $this->applyRateChange($set, $params, $oldInter, $rateInterMode, $rateInterValue, 'rate_inter');
            }
            if ($initial !== null && (int) ($row['initial_increment'] ?? 0) !== $initial) {
                $set[] = 'initial_increment = ?';
                $params[] = $initial;
            }
            if ($subsequent !== null && (int) ($row['subsequent_increment'] ?? 0) !== $subsequent) {
                $set[] = 'subsequent_increment = ?';
                $params[] = $subsequent;
            }
            if ($additional !== null && (int) ($row['additional_time'] ?? 0) !== $additional) {
                $set[] = 'additional_time = ?';
                $params[] = $additional;
            }
            if ($destination !== null && (string) ($row['destination'] ?? '') !== $destination) {
                $set[] = 'destination = ?';
                $params[] = $destination;
            }
            if ($status !== null && (string) ($row['status'] ?? '') !== $status) {
                $set[] = 'status = ?';
                $params[] = $status;
            }
            if ($connectFee !== null && bccomp(RatingService::round((string) ($row['connect_fee'] ?? '0'), 8), $connectFee, 8) !== 0) {
                $set[] = 'connect_fee = ?';
                $params[] = $connectFee;
            }
            if ($setTrunk) {
                $current = $row['routing_plan_id'] ?? null;
                $current = ($current === null || $current === '') ? null : (int) $current;
                if ($current !== $trunkId) {
                    $set[] = 'routing_plan_id = ?';
                    $params[] = $trunkId;
                }
            }
            if ($setPrefix && ($prefixId === null || (int) ($row['rate_plan_id'] ?? 0) === $prefixPlanId)) {
                $currentPrefix = $row['plan_prefix_id'] ?? null;
                $currentPrefix = ($currentPrefix === null || $currentPrefix === '') ? null : (int) $currentPrefix;
                if ($currentPrefix !== $prefixId) {
                    $set[] = 'plan_prefix_id = ?';
                    $params[] = $prefixId;
                }
            }
            if ($set === []) {
                continue;
            }
            $params[] = (int) $row['id'];
            try {
                $upd = $this->pdo->prepare('UPDATE `' . $table . '` SET ' . implode(', ', $set) . ' WHERE id = ?');
                $upd->execute($params);
            } catch (\PDOException $e) {
                if (str_contains($e->getMessage(), '1062') || str_contains($e->getMessage(), 'Duplicate')) {
                    continue;
                }
                throw $e;
            }
            $n++;
        }
        return ['updated' => $n];
    }

    /** @param list<string> $set @param list<mixed> $params */
    private function applyRateChange(array &$set, array &$params, string $oldRaw, string $mode, string $value, string $column): void
    {
        $old = RatingService::round($oldRaw, 8);
        if ($mode === 'absolute') {
            $new = RatingService::round($value, 8);
        } else {
            $factor = bcadd('1', bcdiv($value, '100', 10), 10);
            $new = RatingService::round(bcmul($old, $factor, 10), 8);
        }
        if (bccomp($new, '0', 8) < 0) {
            $new = '0.00000000';
        }
        if (bccomp($old, $new, 8) !== 0) {
            $set[] = $column . ' = ?';
            $params[] = $new;
        }
    }

    private function assertRateChange(string $mode, string $value, string $label): void
    {
        if (!in_array($mode, ['percent', 'absolute'], true)) {
            throw new \InvalidArgumentException($label . ' price mode must be percent or absolute');
        }
        if (!preg_match('/^-?\d+(\.\d{1,8})?$/', $value)) {
            throw new \InvalidArgumentException($label . ' price must be a decimal');
        }
        if ($mode === 'absolute' && bccomp($value, '0', 8) < 0) {
            throw new \InvalidArgumentException($label . ' price cannot be negative');
        }
    }

    private function additionalTime(mixed $raw): ?int
    {
        if ($raw === null) {
            return null;
        }
        $v = trim((string) $raw);
        if ($v === '') {
            return null;
        }
        if (!preg_match('/^\d+$/', $v)) {
            throw new \InvalidArgumentException('Additional time must be a whole number of seconds');
        }
        $n = (int) $v;
        if ($n < 0 || $n > 3600) {
            throw new \InvalidArgumentException('Additional time must be between 0 and 3600 seconds');
        }
        return $n;
    }

    private function block(mixed $raw, string $label): ?int
    {
        if ($raw === null) {
            return null;
        }
        $v = trim((string) $raw);
        if ($v === '') {
            return null;
        }
        if (!preg_match('/^\d+$/', $v)) {
            throw new \InvalidArgumentException($label . ' must be a whole number of seconds');
        }
        $n = (int) $v;
        if ($n < 1 || $n > 86400) {
            throw new \InvalidArgumentException($label . ' must be between 1 and 86400 seconds');
        }
        return $n;
    }
}
