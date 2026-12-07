<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Repositories\BaseRepository;
use Ownswitch\Repositories\PlanPrefixRepository;

/** Dial prefix on a plan (digits + name). Each one has its own tariff codes. */
final class PlanPrefixController extends CrudController
{
    protected string $base = '/plan-prefixes';
    protected string $singular = 'Plan prefix';
    protected string $plural = 'Plan Prefixes';
    protected string $emptyHint = 'No plan prefixes yet. Add dial digits and a name on a plan (1 = CC, 2 = Convo route). Tariffs then pick that prefix and a code such as 203.';
    protected string $defaultSort = 'prefix';

    protected function repo(): BaseRepository
    {
        return new PlanPrefixRepository($this->db());
    }

    protected function filterColumns(): array
    {
        return ['rate_plan_id', 'status'];
    }

    protected function fields(Request $r): array
    {
        $plans = [];
        foreach ($this->db()->query('SELECT id, name FROM rate_plans ORDER BY name LIMIT 500')->fetchAll() as $x) {
            $plans[$x['id']] = $x['name'];
        }
        return [
            [
                'name' => 'rate_plan_id',
                'label' => 'Plan',
                'type' => 'select',
                'required' => true,
                'options' => $plans,
                'list' => true,
                'help' => 'Rate plan this dial prefix belongs to. You can move a prefix to another plan; linked tariffs move with it.',
            ],
            [
                'name' => 'prefix',
                'label' => 'Prefix',
                'type' => 'prefix',
                'required' => false,
                'default_empty' => '',
                'list' => true,
                'help' => 'Optional. Digits the customer dials before the tariff code (e.g. 65 or 66). Leave blank for no prefix. Editable any time; must be unique within the plan.',
            ],
            [
                'name' => 'name',
                'label' => 'Name',
                'required' => true,
                'max' => 120,
                'list' => true,
                'help' => 'Shown with the prefix. Example: CC, Convo route.',
            ],
            [
                'name' => 'status',
                'label' => 'Status',
                'type' => 'select',
                'required' => true,
                'options' => ['active' => 'Active', 'disabled' => 'Inactive'],
                'list' => true,
                'default' => 'active',
            ],
        ];
    }

    protected function prepare(Request $r, array $data, ?array $existing): array
    {
        $data['name'] = trim((string) ($data['name'] ?? ''));
        if ($data['name'] === '') {
            throw new \DomainException('Name is required.');
        }
        $prefix = preg_replace('/\D+/', '', (string) ($data['prefix'] ?? '')) ?? '';
        $data['prefix'] = $prefix;
        $planId = (int) ($data['rate_plan_id'] ?? ($existing['rate_plan_id'] ?? 0));
        if ($planId <= 0) {
            throw new \DomainException('Select a rate plan.');
        }
        $st = $this->db()->prepare('SELECT id FROM rate_plans WHERE id = ? LIMIT 1');
        $st->execute([$planId]);
        if (!$st->fetchColumn()) {
            throw new \DomainException('Select a valid rate plan.');
        }
        $data['rate_plan_id'] = $planId;

        // Unique (rate_plan_id, prefix) — give a clear message before the DB error.
        $dup = $this->db()->prepare(
            'SELECT id FROM plan_prefixes WHERE rate_plan_id = ? AND prefix = ? AND id <> ? LIMIT 1'
        );
        $dup->execute([$planId, $prefix, (int) ($existing['id'] ?? 0)]);
        if ($dup->fetchColumn()) {
            $label = $prefix === '' ? '(no prefix)' : $prefix;
            throw new \DomainException(
                'Plan already has prefix ' . $label . '. Change the digits or pick another plan.'
            );
        }
        return $data;
    }

    protected function afterSave(Request $r, int $id, array $data, ?array $existing): ?string
    {
        // Keep tariff rows aligned when an admin moves a plan prefix to another rate plan.
        $newPlan = (int) ($data['rate_plan_id'] ?? 0);
        $oldPlan = (int) ($existing['rate_plan_id'] ?? 0);
        if ($existing !== null && $newPlan > 0 && $oldPlan > 0 && $newPlan !== $oldPlan) {
            try {
                $this->db()->prepare(
                    'UPDATE rate_plan_tariffs SET rate_plan_id = ? WHERE plan_prefix_id = ?'
                )->execute([$newPlan, $id]);
            } catch (\Throwable $e) {
                throw new \DomainException(
                    'Prefix saved, but linked tariffs could not move to the new plan: '
                    . mb_substr($e->getMessage(), 0, 160)
                );
            }
        }
        return null;
    }

    protected function enrichRows(Request $r, array $rows): array
    {
        foreach ($rows as &$row) {
            if (trim((string) ($row['prefix'] ?? '')) === '') {
                $row['prefix'] = 'No prefix';
            }
        }
        unset($row);
        return $rows;
    }

    protected function beforeDelete(Request $r, array $row): ?string
    {
        $st = $this->db()->prepare('SELECT COUNT(*) FROM rate_plan_tariffs WHERE plan_prefix_id = ?');
        $st->execute([(int) $row['id']]);
        $n = (int) $st->fetchColumn();
        if ($n > 0) {
            return 'This plan prefix is used by ' . $n . ' tariff' . ($n === 1 ? '' : 's') . '. Move or delete those tariffs first.';
        }
        return null;
    }

    protected function extra(Request $r): array
    {
        $opts = ['' => 'All plans'];
        foreach ($this->db()->query('SELECT id, name FROM rate_plans ORDER BY name LIMIT 500')->fetchAll() as $x) {
            $opts[(string) $x['id']] = (string) $x['name'];
        }
        return [
            'ownerFilter' => ['name' => 'rate_plan_id', 'label' => 'Plan', 'options' => $opts],
        ];
    }
}
