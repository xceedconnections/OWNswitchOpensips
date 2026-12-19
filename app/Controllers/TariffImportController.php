<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\Tariffs\ImportUploadStore;
use Ownswitch\Services\Tariffs\TariffCsvService;
use Ownswitch\Support\SpreadsheetReader;

final class TariffImportController extends BaseController
{
    public function form(Request $r): Response
    {
        $kind = $this->kind($r->query('kind', 'customer'));
        $ownerId = (int) $r->query('owner_id', '0');
        $owners = $this->owners($kind);
        if ($ownerId > 0 && !isset($owners[$ownerId])) {
            $ownerId = 0;
        }
        $planPrefixId = $this->resolvePlanPrefixId($kind, $ownerId, (int) $r->query('plan_prefix_id', '0'));
        return $this->view('tariffs/import', $this->baseVars($kind, $ownerId, $owners, $planPrefixId) + [
            'step' => 'upload',
            'flash' => null,
            'token' => null,
            'headers' => [],
            'map' => [],
            'sample' => [],
            'row_count' => 0,
            'preview' => null,
            'increment_mode' => '1/1',
            'custom_increment' => '30/1',
        ] + $this->defaultFieldModes());
    }

    public function export(Request $r): Response
    {
        $kind = $this->kind($r->query('kind', 'customer'));
        $ownerId = (int) $r->query('owner_id', '0');
        $owners = $this->owners($kind);
        $planPrefixId = $this->resolvePlanPrefixId($kind, $ownerId, (int) $r->query('plan_prefix_id', '0'));
        if ($ownerId <= 0 || !isset($owners[$ownerId])) {
            return $this->view('tariffs/import', $this->baseVars($kind, 0, $owners, 0) + [
                'step' => 'upload',
                'flash' => $kind === 'carrier'
                    ? 'Select a provider, then download CSV.'
                    : 'Select a customer plan, then download CSV.',
                'token' => null,
                'headers' => [],
                'map' => [],
                'sample' => [],
                'row_count' => 0,
                'preview' => null,
                'increment_mode' => '1/1',
                'custom_increment' => '30/1',
            ] + $this->defaultFieldModes(), 422);
        }
        $csv = (new TariffCsvService($this->db()))->exportCsv($kind, $ownerId, $planPrefixId > 0 ? $planPrefixId : null);
        $safeName = preg_replace('/[^a-zA-Z0-9_-]+/', '-', (string) $owners[$ownerId]) ?: (string) $ownerId;
        $prefix = $kind === 'carrier' ? 'provider' : 'customer-plan';
        if ($planPrefixId > 0) {
            $prefix .= '-pp' . $planPrefixId;
        }
        return new Response($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $prefix . '-' . $safeName . '-rates.csv"',
        ]);
    }

    public function upload(Request $r): Response
    {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(0);

        $kind = $this->kind($r->input('kind', 'customer'));
        $ownerId = (int) $r->input('owner_id', '0');
        $owners = $this->owners($kind);
        $planPrefixId = $this->resolvePlanPrefixId($kind, $ownerId, (int) $r->input('plan_prefix_id', '0'));
        $vars = $this->baseVars($kind, $ownerId, $owners, $planPrefixId) + [
            'preview' => null,
            'increment_mode' => '1/1',
            'custom_increment' => '30/1',
        ] + $this->defaultFieldModes();
        if ($ownerId <= 0 || !isset($owners[$ownerId])) {
            return $this->view('tariffs/import', $vars + [
                'step' => 'upload',
                'flash' => $kind === 'carrier' ? 'Select a provider before uploading.' : 'Select a customer plan before uploading.',
                'token' => null,
                'headers' => [],
                'map' => [],
                'sample' => [],
                'row_count' => 0,
            ], 422);
        }
        if ($kind === 'customer' && $planPrefixId <= 0 && $this->planPrefixesForPlan($ownerId) !== []) {
            // Allow base (NULL) import — empty selection means base plan rates.
        }
        try {
            $stored = ImportUploadStore::storeUpload($_FILES['file'] ?? []);
        } catch (\Throwable $e) {
            return $this->view('tariffs/import', $vars + [
                'step' => 'upload',
                'flash' => $e->getMessage(),
                'token' => null,
                'headers' => [],
                'map' => [],
                'sample' => [],
                'row_count' => 0,
            ], 422);
        }
        $map = SpreadsheetReader::guessMap(array_keys(TariffCsvService::IMPORT_FIELDS), $stored['headers']);
        return $this->view('tariffs/import', $vars + [
            'step' => 'map',
            'flash' => 'Map columns for ' . $owners[$ownerId] . ', set defaults, then validate.',
            'token' => $stored['token'],
            'headers' => $stored['headers'],
            'map' => $map,
            'sample' => $stored['sample'],
            'row_count' => $stored['row_count'],
        ]);
    }

    public function preview(Request $r): Response
    {
        return $this->runMapped($r, false);
    }

    public function commit(Request $r): Response
    {
        return $this->runMapped($r, true);
    }

    private function runMapped(Request $r, bool $commit): Response
    {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(0);

        $kind = $this->kind($r->input('kind', 'customer'));
        $ownerId = (int) $r->input('owner_id', '0');
        $token = (string) $r->input('token', '');
        $planPrefixId = $this->resolvePlanPrefixId($kind, $ownerId, (int) $r->input('plan_prefix_id', '0'));
        $map = $this->readMap($r);
        [$incMode, $customInc, $defaultInc, $incError] = $this->readIncrements($r);
        [$fieldModes, $fieldCustoms, $fieldDefaults, $fieldError] = $this->readFieldDefaults($r);
        $owners = $this->owners($kind);
        $vars = $this->baseVars($kind, $ownerId, $owners, $planPrefixId) + [
            'increment_mode' => $incMode,
            'custom_increment' => $customInc,
            'field_modes' => $fieldModes,
            'field_customs' => $fieldCustoms,
        ];
        if ($ownerId <= 0 || !isset($owners[$ownerId])) {
            return $this->view('tariffs/import', $vars + [
                'step' => 'upload',
                'flash' => $kind === 'carrier' ? 'Select a provider.' : 'Select a customer plan.',
                'token' => null,
                'headers' => [],
                'map' => [],
                'sample' => [],
                'row_count' => 0,
                'preview' => null,
            ], 422);
        }
        if ($incError !== null || $fieldError !== null) {
            return $this->view('tariffs/import', $vars + [
                'step' => 'map',
                'flash' => $incError ?? $fieldError,
                'token' => $token,
                'headers' => [],
                'map' => $map,
                'sample' => [],
                'row_count' => 0,
                'preview' => null,
            ], 422);
        }
        try {
            $headers = ImportUploadStore::headers($token);
            $sample = ImportUploadStore::sample($token, 5);
            $storedCount = ImportUploadStore::rowCount($token);
        } catch (\Throwable $e) {
            return $this->view('tariffs/import', $vars + [
                'step' => 'upload',
                'flash' => $e->getMessage(),
                'token' => null,
                'headers' => [],
                'map' => [],
                'sample' => [],
                'row_count' => 0,
                'preview' => null,
            ], 422);
        }
        foreach (TariffCsvService::REQUIRED as $req) {
            if (($map[$req] ?? '') === '') {
                return $this->view('tariffs/import', $vars + [
                    'step' => 'map',
                    'flash' => 'Map the required field: ' . (TariffCsvService::IMPORT_FIELDS[$req] ?? $req),
                    'token' => $token,
                    'headers' => $headers,
                    'map' => $map,
                    'sample' => $sample,
                    'row_count' => $storedCount,
                    'preview' => null,
                ], 422);
            }
        }
        try {
            // When a field is forced custom, skip CSV map for that column.
            foreach (array_keys($fieldDefaults) as $fk) {
                $map[$fk] = '';
            }
            $svc = new TariffCsvService($this->db());
            // Stream rows — a 200k+ rate file must not be json_decoded into one array.
            $preview = $svc->previewMappedStream(
                ImportUploadStore::iterate($token),
                $headers,
                $map,
                $defaultInc,
                $fieldDefaults,
                40
            );
        } catch (\Throwable $e) {
            return $this->view('tariffs/import', $vars + [
                'step' => 'map',
                'flash' => 'Preview failed: ' . $e->getMessage(),
                'token' => $token,
                'headers' => $headers,
                'map' => $map,
                'sample' => $sample,
                'row_count' => $storedCount,
                'preview' => null,
            ], 500);
        }
        $rowCount = (int) ($preview['source_rows'] ?? $storedCount);
        if ($commit) {
            if (!$preview['ok']) {
                return $this->view('tariffs/import', $vars + [
                    'step' => 'preview',
                    'flash' => 'Validation failed.',
                    'token' => $token,
                    'headers' => $headers,
                    'map' => $map,
                    'sample' => $sample,
                    'row_count' => $rowCount,
                    'preview' => $preview,
                ], 422);
            }
            try {
                $n = (new TariffCsvService($this->db()))->importMappedStream(
                    $kind,
                    $ownerId,
                    ImportUploadStore::iterate($token),
                    $headers,
                    $map,
                    (int) ($this->user($r)['id'] ?? 0),
                    $defaultInc,
                    $fieldDefaults,
                    $kind === 'customer' ? ($planPrefixId > 0 ? $planPrefixId : null) : null
                );
                ImportUploadStore::forget($token);
                \Ownswitch\Services\Dial\DialSnapshotCache::rebuildQuiet('tariff-import');
                $into = $owners[$ownerId];
                if ($kind === 'customer') {
                    $into .= $planPrefixId > 0
                        ? ' · plan prefix #' . $planPrefixId
                        : ' · base plan (no plan prefix)';
                }
                return $this->view('tariffs/import', $vars + [
                    'step' => 'upload',
                    'flash' => "Imported {$n} row(s) into {$into}.",
                    'token' => null,
                    'headers' => [],
                    'map' => [],
                    'sample' => [],
                    'row_count' => 0,
                    'preview' => null,
                ]);
            } catch (\Throwable $e) {
                return $this->view('tariffs/import', $vars + [
                    'step' => 'map',
                    'flash' => 'Import failed: ' . $e->getMessage(),
                    'token' => $token,
                    'headers' => $headers,
                    'map' => $map,
                    'sample' => $sample,
                    'row_count' => $rowCount,
                    'preview' => null,
                ], 422);
            }
        }
        $targetLabel = $owners[$ownerId];
        if ($kind === 'customer') {
            $targetLabel .= $planPrefixId > 0
                ? ' · plan prefix #' . $planPrefixId
                : ' · base plan (no plan prefix)';
        }
        $ready = (int) ($preview['row_count'] ?? count($preview['rows']));
        $flash = $preview['ok']
            ? 'Validation OK — review then commit into ' . $targetLabel . '.'
            : 'Validation failed.';
        if ($preview['ok'] && $ready > 50000) {
            $flash .= ' Large file (' . number_format($ready) . ' rows) — commit may take a few minutes.';
        }
        return $this->view('tariffs/import', $vars + [
            'step' => 'preview',
            'flash' => $flash,
            'token' => $token,
            'headers' => $headers,
            'map' => $map,
            'sample' => $sample,
            'row_count' => $rowCount,
            'preview' => $preview,
        ]);
    }

    /** @return array{field_modes:array<string,string>,field_customs:array<string,string>} */
    private function defaultFieldModes(): array
    {
        return [
            'field_modes' => [
                'destination' => 'csv',
                'additional_time' => 'csv',
                'connect_fee' => 'csv',
                'status' => 'custom',
                'effective_from' => 'csv',
                'effective_to' => 'csv',
            ],
            'field_customs' => [
                'destination' => '',
                'additional_time' => '0',
                'connect_fee' => '0',
                'status' => 'active',
                'effective_from' => '',
                'effective_to' => '',
            ],
        ];
    }

    /**
     * @return array{0:array<string,string>,1:array<string,string>,2:array<string,string>,3:?string}
     */
    private function readFieldDefaults(Request $r): array
    {
        $keys = ['destination', 'additional_time', 'connect_fee', 'status', 'effective_from', 'effective_to'];
        $modes = [];
        $customs = [];
        $forced = [];
        foreach ($keys as $k) {
            $mode = strtolower(trim((string) $r->input('mode_' . $k, 'csv')));
            if ($mode !== 'custom') {
                $mode = 'csv';
            }
            $modes[$k] = $mode;
            $val = trim((string) $r->input('custom_' . $k, ''));
            $customs[$k] = $val;
            if ($mode !== 'custom') {
                continue;
            }
            if ($k === 'destination') {
                if ($val === '') {
                    return [$modes, $customs, [], 'Custom Destination name cannot be blank.'];
                }
                if (mb_strlen($val) > 120) {
                    return [$modes, $customs, [], 'Custom Destination name must be 120 characters or less.'];
                }
                $forced[$k] = $val;
            } elseif ($k === 'additional_time') {
                if ($val === '') {
                    $val = '0';
                }
                if (!ctype_digit($val) || (int) $val > 3600) {
                    return [$modes, $customs, [], 'Custom Additional time must be 0–3600 seconds.'];
                }
                $forced[$k] = (string) (int) $val;
            } elseif ($k === 'connect_fee') {
                if ($val === '') {
                    $val = '0';
                }
                if (!is_numeric($val) || (float) $val < 0) {
                    return [$modes, $customs, [], 'Custom Connect fee must be a non-negative number.'];
                }
                $forced[$k] = $val;
            } elseif ($k === 'status') {
                $val = strtolower($val !== '' ? $val : 'active');
                if (!in_array($val, ['active', 'disabled'], true)) {
                    return [$modes, $customs, [], 'Custom Status must be active or disabled.'];
                }
                $forced[$k] = $val;
            } else {
                // effective_from / effective_to — blank means clear/empty for all rows
                if ($val === '') {
                    $forced[$k] = '';
                    continue;
                }
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
                    return [$modes, $customs, [], 'Custom ' . str_replace('_', ' ', $k) . ' must be a calendar date.'];
                }
                $forced[$k] = $val;
            }
        }
        return [$modes, $customs, $forced, null];
    }

    /**
     * @param array<int|string,string> $owners
     * @return array<string,mixed>
     */
    private function baseVars(string $kind, int $ownerId, array $owners, int $planPrefixId = 0): array
    {
        $planPrefixes = $kind === 'customer' && $ownerId > 0 ? $this->planPrefixesForPlan($ownerId) : [];
        return [
            'title' => $kind === 'carrier' ? 'Provider rate import / export' : 'Customer plan import / export',
            'kind' => $kind,
            'owner_id' => $ownerId,
            'owners' => $owners,
            'owner_name' => $owners[$ownerId] ?? '',
            'plan_prefix_id' => $planPrefixId,
            'plan_prefixes' => $planPrefixes,
            'fields' => array_keys(TariffCsvService::IMPORT_FIELDS),
            'fieldLabels' => TariffCsvService::IMPORT_FIELDS,
            'required' => TariffCsvService::REQUIRED,
            'incrementPresets' => array_keys(TariffCsvService::INCREMENT_PRESETS),
        ];
    }

    /** @return array<int,string> id => "prefix · name" */
    private function planPrefixesForPlan(int $ratePlanId): array
    {
        if ($ratePlanId <= 0) {
            return [];
        }
        try {
            $st = $this->db()->prepare(
                "SELECT id, prefix, name FROM plan_prefixes
                 WHERE rate_plan_id = ? AND status = 'active'
                 ORDER BY prefix ASC, name ASC LIMIT 500"
            );
            $st->execute([$ratePlanId]);
            $out = [];
            foreach ($st->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
                $out[(int) $row['id']] = (string) $row['prefix'] . ' · ' . (string) $row['name'];
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    private function resolvePlanPrefixId(string $kind, int $ownerId, int $raw): int
    {
        if ($kind !== 'customer' || $ownerId <= 0 || $raw <= 0) {
            return 0;
        }
        $list = $this->planPrefixesForPlan($ownerId);
        return isset($list[$raw]) ? $raw : 0;
    }

    /** Normalize kind — accept provider as alias for carrier. */
    private function kind(mixed $raw): string
    {
        $k = strtolower(trim((string) $raw));
        return in_array($k, ['carrier', 'provider', 'providers'], true) ? 'carrier' : 'customer';
    }

    /** @return array<int,string> */
    private function owners(string $kind): array
    {
        $o = [];
        if ($kind === 'carrier') {
            foreach ($this->db()->query('SELECT id, name FROM carriers ORDER BY name LIMIT 500')->fetchAll() as $c) {
                $o[(int) $c['id']] = (string) $c['name'];
            }
        } else {
            foreach ($this->db()->query('SELECT id, name FROM rate_plans ORDER BY name LIMIT 500')->fetchAll() as $c) {
                $o[(int) $c['id']] = (string) $c['name'];
            }
        }
        return $o;
    }

    /** @return array<string,string> */
    private function readMap(Request $r): array
    {
        $map = [];
        foreach (array_keys(TariffCsvService::IMPORT_FIELDS) as $f) {
            $map[$f] = trim((string) $r->input('map_' . $f, ''));
        }
        return $map;
    }

    /**
     * @return array{0:string,1:string,2:?array{initial:int,subsequent:int,force:bool},3:?string}
     */
    private function readIncrements(Request $r): array
    {
        $mode = trim((string) $r->input('increment_mode', '1/1'));
        $custom = trim((string) $r->input('custom_increment', '30/1'));
        if ($custom === '') {
            $custom = '30/1';
        }
        if ($mode === 'csv') {
            // Use mapped CSV columns / slash column; fall back to 1/1 when missing.
            return [$mode, $custom, ['initial' => 1, 'subsequent' => 1, 'force' => false], null];
        }
        if ($mode === 'custom') {
            $parsed = TariffCsvService::parseIncrementPair($custom);
            if ($parsed === null) {
                return [$mode, $custom, null, 'Custom increment must look like 30/1 (initial/subsequent seconds).'];
            }
            return [$mode, $custom, ['initial' => $parsed[0], 'subsequent' => $parsed[1], 'force' => true], null];
        }
        if (isset(TariffCsvService::INCREMENT_PRESETS[$mode])) {
            [$a, $b] = TariffCsvService::INCREMENT_PRESETS[$mode];
            return [$mode, $custom, ['initial' => $a, 'subsequent' => $b, 'force' => true], null];
        }
        return ['1/1', $custom, ['initial' => 1, 'subsequent' => 1, 'force' => true], null];
    }
}
