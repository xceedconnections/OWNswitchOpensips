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
     * @param array<string,mixed> $changes
     * @return array{updated:int,skipped:int,matched:int}
     */
    public function apply(string $kind, TenantScope $scope, array $ids, array $changes): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0)));
        if ($ids === []) {
            return ['updated' => 0, 'skipped' => 0, 'matched' => 0];
        }
        $parsed = $this->parseChanges($kind, $changes);
        $prefixFilter = trim((string) ($changes['prefix_filter'] ?? ''));
        $prefixMode = ($changes['prefix_mode'] ?? 'starts') === 'exact' ? 'exact' : 'starts';

        // Set-based path when rates are not percent/absolute math that needs per-row old value.
        if (!$parsed['changeRate'] && !$parsed['changeInter'] && !$parsed['setTrunk'] && !$parsed['setPrefix']) {
            return $this->applySetByIds($kind, $scope, $ids, $parsed, $prefixFilter, $prefixMode);
        }

        return $this->applyRowByRow($kind, $scope, $ids, $parsed, $prefixFilter, $prefixMode);
    }

    /**
     * Update every row matching list filters / search / optional prefix (no 50k ID cap).
     *
     * @param array<string,mixed> $filters
     * @param array<string,mixed> $changes
     * @return array{updated:int,skipped:int,matched:int}
     */
    public function applyMatching(string $kind, TenantScope $scope, array $filters, ?string $search, array $changes): array
    {
        $table = $kind === 'carrier' ? 'carrier_tariffs' : 'rate_plan_tariffs';
        $parsed = $this->parseChanges($kind, $changes);
        $prefixFilter = preg_replace('/\D+/', '', trim((string) ($changes['prefix_filter'] ?? ''))) ?? '';
        $prefixMode = ($changes['prefix_mode'] ?? 'starts') === 'exact' ? 'exact' : 'starts';

        [$tw, $tp] = $scope->where('none');
        $parts = ["({$tw})"];
        $params = $tp;
        foreach ($filters as $col => $val) {
            if (!is_string($col) || $val === null || $val === '') {
                continue;
            }
            if (!preg_match('/^[a-z_]+$/', $col)) {
                continue;
            }
            $parts[] = "`{$col}` = ?";
            $params[] = (str_ends_with($col, '_id') || $col === 'id') && ctype_digit((string) $val)
                ? (int) $val
                : (string) $val;
        }
        if ($search !== null && $search !== '') {
            $like = '%' . \Ownswitch\Support\Sql::likeEscape($search) . '%';
            $parts[] = '(`prefix` LIKE ? OR `destination` LIKE ?)';
            $params[] = $like;
            $params[] = $like;
        }
        if ($prefixFilter !== '') {
            if ($prefixMode === 'exact') {
                $parts[] = "REPLACE(REPLACE(REPLACE(`prefix`, ' ', ''), '-', ''), '+', '') = ?";
                $params[] = $prefixFilter;
            } else {
                $parts[] = '`prefix` LIKE ?';
                $params[] = $prefixFilter . '%';
            }
        }
        $where = implode(' AND ', $parts);

        if (!$parsed['changeRate'] && !$parsed['changeInter'] && !$parsed['setTrunk'] && !$parsed['setPrefix']) {
            return $this->applySetWhere($table, $where, $params, $parsed);
        }

        $st = $this->pdo->prepare("SELECT id FROM `{$table}` WHERE {$where}");
        $st->execute($params);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
        return $this->applyRowByRow($kind, $scope, $ids, $parsed, '', 'starts');
    }

    /**
     * @param array<string,mixed> $changes
     * @return array{
     *   changeRate:bool,rateMode:string,rateValue:string,
     *   changeInter:bool,rateInterMode:string,rateInterValue:string,
     *   initial:?int,subsequent:?int,additional:?int,
     *   destination:?string,status:?string,connectFee:?string,
     *   setTrunk:bool,trunkId:?int,setPrefix:bool,prefixId:?int,prefixPlanId:int
     * }
     */
    private function parseChanges(string $kind, array $changes): array
    {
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
            throw new \InvalidArgumentException('Fill at least one field to change (destination, price, status, blocks…).');
        }

        return [
            'changeRate' => $changeRate,
            'rateMode' => $rateMode,
            'rateValue' => $rateValue,
            'changeInter' => $changeInter,
            'rateInterMode' => $rateInterMode,
            'rateInterValue' => $rateInterValue,
            'initial' => $initial,
            'subsequent' => $subsequent,
            'additional' => $additional,
            'destination' => $destination,
            'status' => $status,
            'connectFee' => $connectFee,
            'setTrunk' => $setTrunk,
            'trunkId' => $trunkId,
            'setPrefix' => $setPrefix,
            'prefixId' => $prefixId,
            'prefixPlanId' => $prefixPlanId,
        ];
    }

    /**
     * @param list<int> $ids
     * @param array<string,mixed> $parsed
     * @return array{updated:int,skipped:int,matched:int}
     */
    private function applySetByIds(string $kind, TenantScope $scope, array $ids, array $parsed, string $prefixFilter, string $prefixMode): array
    {
        $table = $kind === 'carrier' ? 'carrier_tariffs' : 'rate_plan_tariffs';
        [$tw, $tp] = $scope->where('none');
        $updated = 0;
        $matched = 0;
        foreach (array_chunk($ids, 800) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $where = "id IN ({$ph}) AND ({$tw})";
            $params = [...$chunk, ...$tp];
            $pf = preg_replace('/\D+/', '', $prefixFilter) ?? '';
            if ($pf !== '') {
                if ($prefixMode === 'exact') {
                    $where .= " AND REPLACE(REPLACE(REPLACE(`prefix`, ' ', ''), '-', ''), '+', '') = ?";
                    $params[] = $pf;
                } else {
                    $where .= ' AND `prefix` LIKE ?';
                    $params[] = $pf . '%';
                }
            }
            $cnt = $this->pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE {$where}");
            $cnt->execute($params);
            $matched += (int) $cnt->fetchColumn();
            $res = $this->applySetWhere($table, $where, $params, $parsed);
            $updated += $res['updated'];
        }
        return [
            'updated' => $updated,
            'skipped' => max(0, $matched - $updated),
            'matched' => $matched,
        ];
    }

    /**
     * @param list<mixed> $params
     * @param array<string,mixed> $parsed
     * @return array{updated:int,skipped:int,matched:int}
     */
    private function applySetWhere(string $table, string $where, array $params, array $parsed): array
    {
        $cnt = $this->pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE {$where}");
        $cnt->execute($params);
        $matched = (int) $cnt->fetchColumn();
        if ($matched === 0) {
            return ['updated' => 0, 'skipped' => 0, 'matched' => 0];
        }

        $set = [];
        $setParams = [];
        $changeParts = [];
        $changeParams = [];
        if ($parsed['destination'] !== null) {
            $set[] = 'destination = ?';
            $setParams[] = $parsed['destination'];
            $changeParts[] = '(destination IS NULL OR destination <> ?)';
            $changeParams[] = $parsed['destination'];
        }
        if ($parsed['status'] !== null) {
            $set[] = 'status = ?';
            $setParams[] = $parsed['status'];
            $changeParts[] = '(status IS NULL OR status <> ?)';
            $changeParams[] = $parsed['status'];
        }
        if ($parsed['connectFee'] !== null) {
            $set[] = 'connect_fee = ?';
            $setParams[] = $parsed['connectFee'];
            $changeParts[] = '(connect_fee IS NULL OR connect_fee <> ?)';
            $changeParams[] = $parsed['connectFee'];
        }
        if ($parsed['initial'] !== null) {
            $set[] = 'initial_increment = ?';
            $setParams[] = $parsed['initial'];
            $changeParts[] = '(initial_increment IS NULL OR initial_increment <> ?)';
            $changeParams[] = $parsed['initial'];
        }
        if ($parsed['subsequent'] !== null) {
            $set[] = 'subsequent_increment = ?';
            $setParams[] = $parsed['subsequent'];
            $changeParts[] = '(subsequent_increment IS NULL OR subsequent_increment <> ?)';
            $changeParams[] = $parsed['subsequent'];
        }
        if ($parsed['additional'] !== null) {
            $set[] = 'additional_time = ?';
            $setParams[] = $parsed['additional'];
            $changeParts[] = '(additional_time IS NULL OR additional_time <> ?)';
            $changeParams[] = $parsed['additional'];
        }
        if ($set === []) {
            return ['updated' => 0, 'skipped' => $matched, 'matched' => $matched];
        }

        $sql = 'UPDATE `' . $table . '` SET ' . implode(', ', $set) . ' WHERE ' . $where;
        if ($changeParts !== []) {
            $sql .= ' AND (' . implode(' OR ', $changeParts) . ')';
        }
        $upd = $this->pdo->prepare($sql);
        $upd->execute([...$setParams, ...$params, ...$changeParams]);
        $updated = $upd->rowCount();
        return [
            'updated' => $updated,
            'skipped' => max(0, $matched - $updated),
            'matched' => $matched,
        ];
    }

    /**
     * @param list<int> $ids
     * @param array<string,mixed> $parsed
     * @return array{updated:int,skipped:int,matched:int}
     */
    private function applyRowByRow(string $kind, TenantScope $scope, array $ids, array $parsed, string $prefixFilter, string $prefixMode): array
    {
        $table = $kind === 'carrier' ? 'carrier_tariffs' : 'rate_plan_tariffs';
        if ($ids === []) {
            return ['updated' => 0, 'skipped' => 0, 'matched' => 0];
        }
        [$tw, $tp] = $scope->where('none');
        $n = 0;
        $matched = 0;
        foreach (array_chunk($ids, 800) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $cols = 'id, rate, rate_inter, prefix, destination, initial_increment, subsequent_increment, additional_time, connect_fee, status';
            if ($kind !== 'carrier') {
                $cols .= ', routing_plan_id, rate_plan_id, plan_prefix_id';
            }
            $st = $this->pdo->prepare("SELECT {$cols} FROM `{$table}` WHERE id IN ({$ph}) AND ({$tw})");
            $st->execute([...$chunk, ...$tp]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            if ($prefixFilter !== '') {
                $rows = array_values(array_filter(
                    $rows,
                    static fn (array $row): bool => self::prefixMatches((string) ($row['prefix'] ?? ''), $prefixFilter, $prefixMode)
                ));
            }
            $matched += count($rows);
            foreach ($rows as $row) {
                $set = [];
                $params = [];
                if ($parsed['changeRate']) {
                    $this->applyRateChange($set, $params, (string) ($row['rate'] ?? '0'), $parsed['rateMode'], $parsed['rateValue'], 'rate');
                }
                if ($parsed['changeInter']) {
                    $oldInter = trim((string) ($row['rate_inter'] ?? ''));
                    if ($oldInter === '') {
                        $oldInter = (string) ($row['rate'] ?? '0');
                    }
                    $this->applyRateChange($set, $params, $oldInter, $parsed['rateInterMode'], $parsed['rateInterValue'], 'rate_inter');
                }
                if ($parsed['initial'] !== null && (int) ($row['initial_increment'] ?? 0) !== $parsed['initial']) {
                    $set[] = 'initial_increment = ?';
                    $params[] = $parsed['initial'];
                }
                if ($parsed['subsequent'] !== null && (int) ($row['subsequent_increment'] ?? 0) !== $parsed['subsequent']) {
                    $set[] = 'subsequent_increment = ?';
                    $params[] = $parsed['subsequent'];
                }
                if ($parsed['additional'] !== null && (int) ($row['additional_time'] ?? 0) !== $parsed['additional']) {
                    $set[] = 'additional_time = ?';
                    $params[] = $parsed['additional'];
                }
                if ($parsed['destination'] !== null && (string) ($row['destination'] ?? '') !== $parsed['destination']) {
                    $set[] = 'destination = ?';
                    $params[] = $parsed['destination'];
                }
                if ($parsed['status'] !== null && (string) ($row['status'] ?? '') !== $parsed['status']) {
                    $set[] = 'status = ?';
                    $params[] = $parsed['status'];
                }
                if ($parsed['connectFee'] !== null && bccomp(RatingService::round((string) ($row['connect_fee'] ?? '0'), 8), $parsed['connectFee'], 8) !== 0) {
                    $set[] = 'connect_fee = ?';
                    $params[] = $parsed['connectFee'];
                }
                if ($parsed['setTrunk']) {
                    $current = $row['routing_plan_id'] ?? null;
                    $current = ($current === null || $current === '') ? null : (int) $current;
                    if ($current !== $parsed['trunkId']) {
                        $set[] = 'routing_plan_id = ?';
                        $params[] = $parsed['trunkId'];
                    }
                }
                if ($parsed['setPrefix'] && ($parsed['prefixId'] === null || (int) ($row['rate_plan_id'] ?? 0) === $parsed['prefixPlanId'])) {
                    $currentPrefix = $row['plan_prefix_id'] ?? null;
                    $currentPrefix = ($currentPrefix === null || $currentPrefix === '') ? null : (int) $currentPrefix;
                    if ($currentPrefix !== $parsed['prefixId']) {
                        $set[] = 'plan_prefix_id = ?';
                        $params[] = $parsed['prefixId'];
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
        }
        return [
            'updated' => $n,
            'skipped' => max(0, $matched - $n),
            'matched' => $matched,
        ];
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
