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
        return $this->view('tariffs/import', $this->baseVars($kind, $ownerId, $owners) + [
            'step' => 'upload',
            'flash' => null,
            'token' => null,
            'headers' => [],
            'map' => [],
            'sample' => [],
            'row_count' => 0,
            'preview' => null,
        ]);
    }

    public function export(Request $r): Response
    {
        $kind = $this->kind($r->query('kind', 'customer'));
        $ownerId = (int) $r->query('owner_id', '0');
        $owners = $this->owners($kind);
        if ($ownerId <= 0 || !isset($owners[$ownerId])) {
            return $this->view('tariffs/import', $this->baseVars($kind, 0, $owners) + [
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
            ], 422);
        }
        $csv = (new TariffCsvService($this->db()))->exportCsv($kind, $ownerId);
        $safeName = preg_replace('/[^a-zA-Z0-9_-]+/', '-', (string) $owners[$ownerId]) ?: (string) $ownerId;
        $prefix = $kind === 'carrier' ? 'provider' : 'customer-plan';
        return new Response($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $prefix . '-' . $safeName . '-rates.csv"',
        ]);
    }

    public function upload(Request $r): Response
    {
        $kind = $this->kind($r->input('kind', 'customer'));
        $ownerId = (int) $r->input('owner_id', '0');
        $owners = $this->owners($kind);
        $vars = $this->baseVars($kind, $ownerId, $owners) + ['preview' => null];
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
        $map = SpreadsheetReader::guessMap(TariffCsvService::HEADERS, $stored['headers']);
        return $this->view('tariffs/import', $vars + [
            'step' => 'map',
            'flash' => 'Map your columns, then validate. Target: ' . $owners[$ownerId],
            'token' => $stored['token'],
            'headers' => $stored['headers'],
            'map' => $map,
            'sample' => $stored['sample'],
            'row_count' => $stored['row_count'],
        ]);
    }

    public function preview(Request $r): Response
    {
        $kind = $this->kind($r->input('kind', 'customer'));
        $ownerId = (int) $r->input('owner_id', '0');
        $token = (string) $r->input('token', '');
        $map = $this->readMap($r);
        $owners = $this->owners($kind);
        $vars = $this->baseVars($kind, $ownerId, $owners);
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
        try {
            $data = ImportUploadStore::load($token);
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
                    'flash' => "Map the required field: {$req}",
                    'token' => $token,
                    'headers' => $data['headers'],
                    'map' => $map,
                    'sample' => array_slice($data['rows'], 0, 5),
                    'row_count' => count($data['rows']),
                    'preview' => null,
                ], 422);
            }
        }
        $preview = (new TariffCsvService($this->db()))->previewMapped($kind, $ownerId, $data['headers'], $data['rows'], $map);
        return $this->view('tariffs/import', $vars + [
            'step' => 'preview',
            'flash' => $preview['ok']
                ? 'Validation OK — review then commit into ' . $owners[$ownerId] . '.'
                : 'Validation failed.',
            'token' => $token,
            'headers' => $data['headers'],
            'map' => $map,
            'sample' => array_slice($data['rows'], 0, 5),
            'row_count' => count($data['rows']),
            'preview' => $preview,
        ]);
    }

    public function commit(Request $r): Response
    {
        $kind = $this->kind($r->input('kind', 'customer'));
        $ownerId = (int) $r->input('owner_id', '0');
        $token = (string) $r->input('token', '');
        $map = $this->readMap($r);
        $owners = $this->owners($kind);
        $vars = $this->baseVars($kind, $ownerId, $owners);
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
        try {
            $data = ImportUploadStore::load($token);
            $preview = (new TariffCsvService($this->db()))->previewMapped($kind, $ownerId, $data['headers'], $data['rows'], $map);
            if (!$preview['ok']) {
                throw new \RuntimeException(implode('; ', $preview['errors']));
            }
            $n = (new TariffCsvService($this->db()))->importRows(
                $kind,
                $ownerId,
                $preview['rows'],
                (int) ($this->user($r)['id'] ?? 0)
            );
            ImportUploadStore::forget($token);
            return $this->view('tariffs/import', $vars + [
                'step' => 'upload',
                'flash' => "Imported {$n} row(s) into {$owners[$ownerId]}.",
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
                'headers' => [],
                'map' => $map,
                'sample' => [],
                'row_count' => 0,
                'preview' => null,
            ], 422);
        }
    }

    /**
     * @param array<int|string,string> $owners
     * @return array<string,mixed>
     */
    private function baseVars(string $kind, int $ownerId, array $owners): array
    {
        return [
            'title' => $kind === 'carrier' ? 'Provider rate import / export' : 'Customer plan import / export',
            'kind' => $kind,
            'owner_id' => $ownerId,
            'owners' => $owners,
            'owner_name' => $owners[$ownerId] ?? '',
            'fields' => TariffCsvService::HEADERS,
            'required' => TariffCsvService::REQUIRED,
        ];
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
        foreach (TariffCsvService::HEADERS as $f) {
            $map[$f] = trim((string) $r->input('map_' . $f, ''));
        }
        return $map;
    }
}
