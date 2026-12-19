<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\App;
use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Repositories\BaseRepository;
use Ownswitch\Repositories\PrefixRepository;
use Ownswitch\Repositories\RatePlanRepository;
use Ownswitch\Repositories\TariffRepository;
use Ownswitch\Services\Routing\OpensipsRoutingSync;

/**
 * Magnus Tariffs / Provider Rates field set.
 * Sell: Plan, Destination, Trunk group, Sell price, Initial/Billing block, Connection charge, Status.
 * Buy: Provider, Destination, Buy price, Initial/Billing block, Status.
 */
final class TariffController extends CrudController
{
    public function __construct(private string $kind = 'customer')
    {
        $carrier = $kind === 'carrier';
        $this->base = $carrier ? '/provider-rates' : '/tariffs';
        $this->singular = $carrier ? 'Provider rate' : 'Tariff';
        $this->plural = $carrier ? 'Provider Rates' : 'Tariffs';
        $this->emptyHint = $carrier
            ? 'No provider rates. Magnus: Provider + Destination + buy price.'
            : 'No tariffs yet. Choose a plan, then a plan prefix (1 · CC), then a code such as 203.';
    }

    protected function repo(): BaseRepository
    {
        return $this->kind === 'carrier' ? TariffRepository::carrier($this->db()) : TariffRepository::customer($this->db());
    }

    protected function filterColumns(): array
    {
        return [$this->kind === 'carrier' ? 'carrier_id' : 'rate_plan_id', 'status'];
    }

    protected function fields(Request $r): array
    {
        $carrier = $this->kind === 'carrier';
        $opts = [];
        $sql = $carrier
            ? 'SELECT id, name FROM carriers ORDER BY name LIMIT 500'
            : 'SELECT id, name FROM rate_plans ORDER BY name LIMIT 500';
        foreach ($this->db()->query($sql)->fetchAll() as $x) {
            $opts[$x['id']] = $x['name'];
        }
        $fields = [
            [
                'name' => $carrier ? 'carrier_id' : 'rate_plan_id',
                'label' => $carrier ? 'Provider' : 'Plan',
                'type' => 'select',
                'required' => true,
                'options' => $opts,
                'readonly_on_edit' => true,
                'list' => true,
            ],
        ];
        if (!$carrier) {
            $planPrefixes = [];
            $planPrefixData = [];
            try {
                $pp = $this->db()->query(
                    'SELECT pp.id, pp.prefix, pp.name, pp.rate_plan_id
                     FROM plan_prefixes pp
                     ORDER BY pp.prefix, pp.name
                     LIMIT 2000'
                )->fetchAll();
                foreach ($pp as $row) {
                    $id = (string) $row['id'];
                    $planPrefixes[$id] = (string) $row['prefix'] . ' · ' . (string) $row['name'];
                    $planPrefixData[$id] = ['plan' => (string) $row['rate_plan_id']];
                }
            } catch (\Throwable) {
                $planPrefixes = [];
            }
            $fields[] = [
                'name' => 'plan_prefix_id',
                'label' => 'Plan prefix',
                'type' => 'select',
                'required' => false,
                'options' => $planPrefixes,
                'option_data' => $planPrefixData,
                'list' => true,
                'help' => $planPrefixes === []
                    ? 'Add a plan prefix first (Rates → Plan Prefixes), for example prefix 1 named CC.'
                    : 'Required on a new tariff. Pick the plan first, then one of its prefixes (1 · CC).',
            ];
        }
        // Dial code lives on the tariff row itself (CSV/NPAXX). Prefixes catalog is optional labeling only.
        $fields[] = [
                'name' => 'prefix',
                'label' => 'Prefix',
                'type' => 'prefix',
                'required' => true,
                'readonly_on_edit' => true,
                'list' => true,
                'wide' => true,
                'max' => 20,
                'help' => $carrier
                    ? 'Dial code used for buy-rate match (e.g. 121314). Not tied to Rates → Prefixes.'
                    : 'Dial code used for sell-rate match (e.g. 121314 or 21314 under plan prefix 1). Not tied to Rates → Prefixes.',
            ];
        $fields[] = [
                'name' => 'destination',
                'label' => 'Destination name',
                'type' => 'text',
                'required' => false,
                'max' => 120,
                'list' => true,
                'help' => 'Optional label shown in the rates list. On import you can map a CSV column or set one custom name for every row.',
            ];
        if (!$carrier) {
            $groups = ['' => '— use user’s Trunk Group —'];
            foreach ($this->db()->query('SELECT id, name FROM routing_plans ORDER BY name LIMIT 500')->fetchAll() as $g) {
                $groups[$g['id']] = $g['name'];
            }
            $fields[] = [
                'name' => 'routing_plan_id',
                'label' => 'Trunk groups',
                'type' => 'select',
                'options' => $groups,
                'list' => true,
                'help' => 'Trunks used to send this call. Blank = user’s Trunk Group.',
            ];
        }
        return array_merge($fields, [
            [
                'name' => 'rate',
                'label' => $carrier ? 'Buy Intra-R1' : 'Sell Intra-R1',
                'type' => 'number',
                'required' => true,
                'list' => true,
                'help' => 'Rate 1 · per minute for the initial block (e.g. first 12s of 12/6)',
            ],
            [
                'name' => 'rate_inter',
                'label' => $carrier ? 'Buy Inter-R2' : 'Sell Inter-R2',
                'type' => 'number',
                'required' => true,
                'list' => true,
                'help' => 'Rate 2 · per minute for remaining billable seconds after the initial block',
            ],
            ['name' => 'initial_increment', 'label' => 'Initial block', 'type' => 'int', 'min' => 1, 'max' => 86400, 'default' => '6', 'list' => true, 'help' => 'Seconds billed at Intra-R1'],
            ['name' => 'subsequent_increment', 'label' => 'Billing block', 'type' => 'int', 'min' => 1, 'max' => 86400, 'default' => '6', 'list' => true, 'help' => 'Seconds · subsequent blocks billed at Inter-R2'],
            [
                'name' => 'additional_time',
                'label' => 'Additional time',
                'type' => 'int',
                'min' => 0,
                'max' => 3600,
                'default' => '0',
                'list' => true,
                'help' => 'Seconds added to talk time before rounding (e.g. 1 → 5s becomes 6s, 11s becomes 12s)',
            ],
            ['name' => 'connect_fee', 'label' => 'Connection charge', 'type' => 'number', 'default' => '0'],
            ['name' => 'effective_from', 'label' => 'Effective from', 'type' => 'datetime', 'help' => 'Optional. Format YYYY-MM-DD or YYYY-MM-DD HH:MM:SS (UTC). Blank = immediate.'],
            ['name' => 'effective_to', 'label' => 'Effective to', 'type' => 'datetime', 'help' => 'Optional end of window. Blank = no end. Use for scheduled rate changes.'],
            ['name' => 'status', 'label' => 'Status', 'type' => 'select', 'required' => true, 'options' => ['active' => 'Active', 'disabled' => 'Inactive'], 'list' => true, 'default' => 'active'],
        ]);
    }

    protected function prepare(Request $r, array $data, ?array $existing): array
    {
        $prefix = preg_replace('/\D+/', '', (string) ($data['prefix'] ?? ($existing['prefix'] ?? ''))) ?? '';
        if ($prefix === '') {
            throw new \DomainException('Prefix must be digits (e.g. 121314).');
        }
        if ($existing !== null) {
            // Prefix is readonly on edit — always keep the stored dial code.
            $prefix = preg_replace('/\D+/', '', (string) ($existing['prefix'] ?? '')) ?? $prefix;
        }
        $postedDest = trim((string) ($data['destination'] ?? ''));
        $existingDest = trim((string) ($existing['destination'] ?? ''));
        $catalogDest = (new PrefixRepository($this->db()))->destinationFor($prefix);
        $dest = $postedDest !== ''
            ? $postedDest
            : ($existingDest !== ''
                ? $existingDest
                : (is_string($catalogDest) && trim($catalogDest) !== '' ? trim($catalogDest) : ('Prefix ' . $prefix)));
        $data['prefix'] = $prefix;
        $data['destination'] = mb_substr($dest, 0, 120);
        if ($this->kind === 'customer') {
            $tg = $data['routing_plan_id'] ?? null;
            $data['routing_plan_id'] = ($tg === null || $tg === '') ? null : (int) $tg;
            $planId = (int) ($data['rate_plan_id'] ?? ($existing['rate_plan_id'] ?? 0));
            $ppid = $data['plan_prefix_id'] ?? null;
            if ($ppid === null || $ppid === '') {
                if ($existing === null) {
                    throw new \DomainException('Select a plan prefix.');
                }
                $data['plan_prefix_id'] = $existing['plan_prefix_id'] ?? null;
                $ppid = $data['plan_prefix_id'];
            }
            if ($ppid === null || $ppid === '') {
                $ppid = null;
            }
            if ($ppid !== null) {
                $st = $this->db()->prepare('SELECT rate_plan_id, prefix, name, status FROM plan_prefixes WHERE id = ? LIMIT 1');
                $st->execute([(int) $ppid]);
                $pp = $st->fetch(\PDO::FETCH_ASSOC);
                if (!$pp || (int) $pp['rate_plan_id'] !== $planId) {
                    throw new \DomainException('That plan prefix does not belong to the selected plan.');
                }
                if (strtolower((string) $pp['status']) !== 'active') {
                    throw new \DomainException('That plan prefix is inactive.');
                }
                $data['plan_prefix_id'] = (int) $ppid;
            }
        }
        if (($data['initial_increment'] ?? null) === null || $data['initial_increment'] === '') {
            $data['initial_increment'] = 6;
        }
        if (($data['subsequent_increment'] ?? null) === null || $data['subsequent_increment'] === '') {
            $data['subsequent_increment'] = 6;
        }
        if (($data['additional_time'] ?? null) === null || $data['additional_time'] === '') {
            $data['additional_time'] = 0;
        }
        $data['additional_time'] = max(0, min(3600, (int) $data['additional_time']));
        if (($data['rate_inter'] ?? null) === null || $data['rate_inter'] === '') {
            $data['rate_inter'] = (string) ($data['rate'] ?? ($existing['rate'] ?? '0'));
        }
        if (($data['connect_fee'] ?? null) === null || $data['connect_fee'] === '') {
            $data['connect_fee'] = '0';
        }
        foreach (['effective_from', 'effective_to'] as $col) {
            if (($data[$col] ?? null) === '' || ($data[$col] ?? null) === null) {
                $data[$col] = null;
            }
        }
        if ($data['effective_from'] !== null && $data['effective_to'] !== null
            && (string) $data['effective_to'] < (string) $data['effective_from']) {
            throw new \DomainException('Effective to must be on or after effective from.');
        }
        return $data;
    }

    protected function afterSave(Request $r, int $id, array $data, ?array $existing): ?string
    {
        if ($this->kind === 'customer') {
            $row = $this->repo()->findInternal($id);
            if ($row) {
                (new RatePlanRepository($this->db()))->createVersion((int) $row['rate_plan_id'], (int) ($this->user($r)['id'] ?? 0) ?: null);
            }
            // Tariff trunk-group changes must land in OpenSIPS drouting automatically.
            $prevTg = (int) ($existing['routing_plan_id'] ?? 0);
            $newTg = (int) ((is_array($row) ? ($row['routing_plan_id'] ?? null) : null) ?? ($data['routing_plan_id'] ?? 0));
            if ($newTg > 0 || $prevTg !== $newTg) {
                $sync = OpensipsRoutingSync::pushNow($this->db());
                if ($sync['warnings'] !== []) {
                    App::session()->flash(
                        'warning',
                        'Tariff saved, but route sync warning: ' . mb_substr(implode(' | ', $sync['warnings']), 0, 240)
                    );
                }
            }
        }
        return null;
    }

    protected function afterDelete(Request $r, array $row): void
    {
        if ($this->kind === 'customer') {
            (new RatePlanRepository($this->db()))->createVersion((int) $row['rate_plan_id'], (int) ($this->user($r)['id'] ?? 0) ?: null);
        }
    }

    protected function extra(Request $r): array
    {
        $ownerKey = $this->kind === 'carrier' ? 'carrier_id' : 'rate_plan_id';
        $ownerLabel = $this->kind === 'carrier' ? 'Provider' : 'Plan';
        $opts = ['' => 'All'];
        $sql = $this->kind === 'carrier'
            ? 'SELECT id, name FROM carriers ORDER BY name LIMIT 500'
            : 'SELECT id, name FROM rate_plans ORDER BY name LIMIT 500';
        foreach ($this->db()->query($sql)->fetchAll() as $x) {
            $opts[(string) $x['id']] = (string) $x['name'];
        }
        $extra = [
            'bulkDelete' => true,
            'bulkRateUpdate' => true,
            'batchAllowDestination' => true,
            'ownerFilter' => ['name' => $ownerKey, 'label' => $ownerLabel, 'options' => $opts],
            'batchPriceLabel' => $this->kind === 'carrier' ? 'Buy Intra-R1' : 'Sell Intra-R1',
            'batchInterPriceLabel' => $this->kind === 'carrier' ? 'Buy Inter-R2' : 'Sell Inter-R2',
            'headerLinks' => $this->kind === 'carrier'
                ? [
                    ['href' => '/tariffs/import?kind=carrier', 'label' => 'Import / Export', 'icon' => 'upload', 'class' => 'btn-outline-secondary'],
                ]
                : [
                    ['href' => '/tariffs/import?kind=customer', 'label' => 'Import / Export', 'icon' => 'upload', 'class' => 'btn-outline-secondary'],
                ],
        ];
        if ($this->kind === 'customer') {
            $groups = ['' => 'Leave unchanged', '0' => 'Use user’s trunk group'];
            try {
                foreach ($this->db()->query('SELECT id, name FROM routing_plans ORDER BY name LIMIT 500')->fetchAll() as $g) {
                    $groups[(string) $g['id']] = (string) $g['name'];
                }
            } catch (\Throwable) {
            }
            $extra['batchTrunkGroups'] = $groups;
            $prefixes = ['' => 'Leave unchanged', '0' => 'No plan prefix'];
            try {
                $pp = $this->db()->query(
                    'SELECT pp.id, pp.prefix, pp.name, rp.name AS plan_name
                     FROM plan_prefixes pp
                     JOIN rate_plans rp ON rp.id = pp.rate_plan_id
                     ORDER BY rp.name, pp.prefix, pp.name
                     LIMIT 2000'
                )->fetchAll();
                foreach ($pp ?: [] as $row) {
                    $digits = trim((string) ($row['prefix'] ?? ''));
                    $prefixes[(string) $row['id']] = (string) $row['plan_name'] . ' — '
                        . ($digits === '' ? 'No prefix' : $digits) . ' · ' . (string) $row['name'];
                }
            } catch (\Throwable) {
            }
            $extra['batchPlanPrefixes'] = $prefixes;
        }
        return $extra;
    }

    /** Mass-edit rates: percent/absolute Intra+Inter, additional time, blocks on selected or filter-matched rows. */
    public function bulkRateUpdate(Request $r, array $p = []): Response
    {
        if (!$this->canWrite($r)) {
            return $this->forbidden();
        }
        /** @var TariffRepository $repo */
        $repo = $this->repo();
        $scope = $this->scope($r);
        $selectionMode = (string) $r->input('selection_mode', 'selected');
        $mode = (string) $r->input('rate_mode', 'percent');
        $value = trim((string) $r->input('rate_value', ''));
        $interMode = (string) $r->input('rate_inter_mode', 'percent');
        $interValue = trim((string) $r->input('rate_inter_value', ''));
        $prefix = trim((string) $r->input('prefix_filter', ''));
        $prefixMode = (string) $r->input('prefix_mode', 'starts');
        $initial = trim((string) $r->input('initial_increment', ''));
        $subsequent = trim((string) $r->input('subsequent_increment', ''));
        $additional = trim((string) $r->input('additional_time', ''));
        $destination = trim((string) $r->input('destination', ''));
        $status = trim((string) $r->input('status', ''));
        $connectFee = trim((string) $r->input('connect_fee', ''));
        $trunkRaw = $r->input('routing_plan_id', null);
        $trunk = is_string($trunkRaw) ? $trunkRaw : null;
        $planPrefixRaw = $r->input('plan_prefix_id', null);
        $planPrefix = is_string($planPrefixRaw) ? $planPrefixRaw : null;
        $filters = [];
        foreach ($this->filterColumns() as $c) {
            $v = $r->input($c);
            if (!is_string($v) || $v === '') {
                $v = $r->query($c);
            }
            if (is_string($v) && $v !== '') {
                $filters[$c] = $v;
            }
        }
        $qRaw = $r->input('q');
        if (!is_string($qRaw) || $qRaw === '') {
            $qRaw = $r->query('q');
        }
        $q = is_string($qRaw) ? trim($qRaw) : '';

        // Prefix box only applies in "prefix" mode (avoids accidentally narrowing checked rows).
        if ($selectionMode !== 'prefix') {
            $prefix = '';
        }
        $changes = [
            'rate_mode' => $mode,
            'rate_value' => $value,
            'rate_inter_mode' => $interMode,
            'rate_inter_value' => $interValue,
            'prefix_filter' => $prefix !== '' ? $prefix : null,
            'prefix_mode' => $prefixMode === 'exact' ? 'exact' : 'starts',
            'routing_plan_id' => $trunk,
            'plan_prefix_id' => $planPrefix,
            'initial_increment' => $initial !== '' ? $initial : null,
            'subsequent_increment' => $subsequent !== '' ? $subsequent : null,
            'additional_time' => $additional !== '' ? $additional : null,
            'destination' => $destination !== '' ? $destination : null,
            'status' => $status !== '' ? $status : null,
            'connect_fee' => $connectFee !== '' ? $connectFee : null,
        ];

        $svc = new \Ownswitch\Services\Billing\BatchRateUpdateService($this->db());
        $idList = [];
        try {
            if ($selectionMode === 'prefix') {
                if ($prefix === '') {
                    return $this->redirect($r, $this->base, 'Enter a prefix to match (e.g. 1 or 1213), or tick rows instead.', 'warning');
                }
                // Full set-based update — no 50k ID cap.
                $res = $svc->applyMatching($this->kind, $scope, $filters, null, $changes);
            } elseif ($selectionMode === 'filtered') {
                $hasFilter = false;
                foreach ($filters as $v) {
                    if ($v !== null && $v !== '') {
                        $hasFilter = true;
                        break;
                    }
                }
                if (!$hasFilter && $q === '') {
                    return $this->redirect($r, $this->base, 'Search or filter the list first, or use “Prefix match” / checked rows.', 'warning');
                }
                $res = $svc->applyMatching($this->kind, $scope, $filters, $q !== '' ? $q : null, $changes);
            } else {
                $raw = $r->input('ids', []);
                $ids = [];
                if (is_array($raw)) {
                    $ids = $raw;
                } elseif (is_string($raw)) {
                    $ids = preg_split('/[\s,]+/', $raw) ?: [];
                }
                $idList = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0)));
                if ($idList === []) {
                    return $this->redirect($r, $this->base, 'Tick at least one row, or choose Prefix match / current search.', 'warning');
                }
                $res = $svc->apply($this->kind, $scope, $idList, $changes);
            }
        } catch (\InvalidArgumentException $e) {
            return $this->redirect($r, $this->base, $e->getMessage(), 'danger');
        } catch (\PDOException $e) {
            error_log('[ownswitch] bulk rate update: ' . $e->getMessage());
            $hint = str_contains($e->getMessage(), 'destination')
                ? 'Destination column missing — run migrations, then try again.'
                : 'Database error while updating rates. Check logs / run migrate.php.';
            return $this->redirect($r, $this->base, $hint, 'danger');
        }

        if ($this->kind === 'customer' && ($res['updated'] ?? 0) > 0 && $idList !== []) {
            $planIds = $this->planIdsForTariffIds($idList);
            $ver = new RatePlanRepository($this->db());
            $uid = (int) ($this->user($r)['id'] ?? 0) ?: null;
            foreach (array_unique($planIds) as $pid) {
                if ($pid > 0) {
                    $ver->createVersion($pid, $uid);
                }
            }
        }
        $updated = (int) ($res['updated'] ?? 0);
        $skipped = (int) ($res['skipped'] ?? 0);
        $matched = (int) ($res['matched'] ?? 0);
        $this->audit($r, 'tariff_bulk_rate_update', $this->kind === 'carrier' ? 'carrier_tariffs' : 'rate_plan_tariffs', null, null, [
            'selection_mode' => $selectionMode,
            'mode' => $mode, 'value' => $value,
            'rate_inter_mode' => $interMode, 'rate_inter_value' => $interValue,
            'prefix_filter' => $prefix, 'prefix_mode' => $prefixMode,
            'routing_plan_id' => $trunk, 'plan_prefix_id' => $planPrefix,
            'initial_increment' => $initial, 'subsequent_increment' => $subsequent,
            'additional_time' => $additional,
            'destination' => $destination !== '' ? $destination : null,
            'status' => $status !== '' ? $status : null,
            'ids_count' => count($idList), 'updated' => $updated, 'skipped' => $skipped, 'matched' => $matched,
        ]);
        if ($updated > 0) {
            \Ownswitch\Services\Dial\DialSnapshotCache::rebuildQuiet('tariff-bulk-update');
        }
        $qs = http_build_query(array_filter($filters + ($q !== '' ? ['q' => $q] : []), static fn ($v) => $v !== null && $v !== ''));
        if ($updated > 0 && $skipped > 0) {
            $msg = "Updated {$updated} " . strtolower($this->plural) . " ({$skipped} already had these values).";
        } elseif ($updated > 0) {
            $msg = "Updated {$updated} " . strtolower($this->plural) . '.';
        } elseif ($matched > 0) {
            $msg = "No changes needed — all {$matched} matching " . strtolower($this->plural) . ' already have these values.';
        } else {
            $msg = 'No matching rows found. Check your prefix / search, or tick rows on this page.';
        }
        return $this->redirect(
            $r,
            $this->base . ($qs !== '' ? '?' . $qs : ''),
            $msg,
            $updated > 0 ? 'success' : 'warning'
        );
    }

    /** Delete selected rows or all rows matching current search/filters. */
    public function bulkDestroy(Request $r, array $p = []): Response
    {
        if (!$this->canWrite($r)) {
            return $this->forbidden();
        }
        /** @var TariffRepository $repo */
        $repo = $this->repo();
        $scope = $this->scope($r);
        $mode = (string) $r->input('mode', 'selected');
        $filters = [];
        foreach ($this->filterColumns() as $c) {
            $v = $r->input($c);
            if (!is_string($v) || $v === '') {
                $v = $r->query($c);
            }
            if (is_string($v) && $v !== '') {
                $filters[$c] = $v;
            }
        }
        $qRaw = $r->input('q');
        if (!is_string($qRaw) || $qRaw === '') {
            $qRaw = $r->query('q');
        }
        $q = is_string($qRaw) ? trim($qRaw) : '';
        $n = 0;
        $planIds = [];

        if ($mode === 'selected') {
            $raw = $r->input('ids', []);
            $ids = [];
            if (is_array($raw)) {
                $ids = $raw;
            } elseif (is_string($raw)) {
                $ids = preg_split('/[\s,]+/', $raw) ?: [];
            }
            $idList = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0)));
            if ($this->kind === 'customer' && $idList !== []) {
                $planIds = $this->planIdsForTariffIds($idList);
            }
            $n = $repo->deleteByIds($scope, $idList);
        } elseif ($mode === 'filtered') {
            if ($this->kind === 'customer') {
                $rows = $repo->findIdsFiltered($scope, $filters, $q !== '' ? $q : null);
                $idList = array_map(static fn ($row) => (int) $row['id'], $rows);
                $planIds = $this->planIdsForTariffIds($idList);
            }
            $n = $repo->deleteFiltered($scope, $filters, $q !== '' ? $q : null);
        }

        if ($this->kind === 'customer' && $planIds !== []) {
            $ver = new RatePlanRepository($this->db());
            $uid = (int) ($this->user($r)['id'] ?? 0) ?: null;
            foreach (array_unique($planIds) as $pid) {
                if ($pid > 0) {
                    $ver->createVersion($pid, $uid);
                }
            }
        }
        $this->audit($r, 'tariff_bulk_delete', $this->kind === 'carrier' ? 'carrier_tariffs' : 'rate_plan_tariffs', null, null, [
            'mode' => $mode, 'count' => $n, 'filters' => $filters, 'q' => $q,
        ]);
        if ($n > 0) {
            \Ownswitch\Services\Dial\DialSnapshotCache::rebuildQuiet('tariff-bulk-delete');
        }
        $qs = http_build_query(array_filter($filters + ($q !== '' ? ['q' => $q] : []), static fn ($v) => $v !== null && $v !== ''));
        return $this->redirect(
            $r,
            $this->base . ($qs !== '' ? '?' . $qs : ''),
            "Deleted {$n} " . strtolower($this->plural) . '.',
            $n > 0 ? 'success' : 'warning'
        );
    }

    /** @param list<int> $ids @return list<int> */
    private function planIdsForTariffIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $this->db()->prepare("SELECT DISTINCT rate_plan_id FROM rate_plan_tariffs WHERE id IN ({$ph})");
        $st->execute($ids);
        return array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN) ?: []);
    }

    /**
     * Prefill create form from ?carrier_id= / ?rate_plan_id=.
     *
     * @param array<string,mixed>|null $existing
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    protected function formValues(Request $r, ?array $existing, array $values): array
    {
        $values = parent::formValues($r, $existing, $values);
        if ($existing !== null) {
            return $values;
        }
        if ($this->kind === 'carrier') {
            $q = $r->query('carrier_id');
            if ((!isset($values['carrier_id']) || (string) $values['carrier_id'] === '')
                && $q !== null && (string) $q !== '') {
                $values['carrier_id'] = (string) $q;
            }
        } else {
            $q = $r->query('rate_plan_id');
            if ((!isset($values['rate_plan_id']) || (string) $values['rate_plan_id'] === '')
                && $q !== null && (string) $q !== '') {
                $values['rate_plan_id'] = (string) $q;
            }
        }
        return $values;
    }
}
