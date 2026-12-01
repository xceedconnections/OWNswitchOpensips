<?php

declare(strict_types=1);

namespace Ownswitch\Services\Tariffs;

use Ownswitch\Repositories\PrefixRepository;
use Ownswitch\Repositories\RatePlanRepository;
use Ownswitch\Repositories\TariffRepository;
use Ownswitch\Services\Billing\RatingService;
use Ownswitch\Support\SpreadsheetReader;
use PDO;
use RuntimeException;

/**
 * CSV/XLSX import/export for customer and carrier tariff tables, with column mapping.
 */
final class TariffCsvService
{
    public const HEADERS = [
        'prefix', 'destination', 'rate', 'rate_inter', 'initial_increment', 'subsequent_increment',
        'additional_time', 'connect_fee', 'status', 'effective_from', 'effective_to',
    ];

    /** Import mapping fields (includes optional combined billing_increment column). */
    public const IMPORT_FIELDS = [
        'prefix' => 'Prefix',
        'rate' => 'Rate Intra',
        'rate_inter' => 'Rate Inter',
        'destination' => 'Destination',
        'billing_increment' => 'Increment column (e.g. 6/6)',
        'initial_increment' => 'Initial increment (sec)',
        'subsequent_increment' => 'Subsequent increment (sec)',
        'additional_time' => 'Additional time (sec)',
        'connect_fee' => 'Connect fee',
        'status' => 'Status',
        'effective_from' => 'Effective from',
        'effective_to' => 'Effective to',
    ];

    public const REQUIRED = ['prefix', 'rate'];

    /** Preset billing increments shown in the import UI (initial/subsequent). */
    public const INCREMENT_PRESETS = [
        '1/1' => [1, 1],
        '6/6' => [6, 6],
        '12/6' => [12, 6],
        '30/6' => [30, 6],
        '60/60' => [60, 60],
    ];

    public function __construct(private PDO $db)
    {
    }

    /** @return list<array<string,mixed>> */
    public function exportRows(string $kind, int $ownerId): array
    {
        if ($kind === 'carrier') {
            $st = $this->db->prepare('SELECT prefix, destination, rate, rate_inter, initial_increment, subsequent_increment, additional_time, connect_fee, status, effective_from, effective_to FROM carrier_tariffs WHERE carrier_id = ? ORDER BY prefix');
            $st->execute([$ownerId]);
        } else {
            $st = $this->db->prepare('SELECT prefix, destination, rate, rate_inter, initial_increment, subsequent_increment, additional_time, connect_fee, status, effective_from, effective_to FROM rate_plan_tariffs WHERE rate_plan_id = ? ORDER BY prefix');
            $st->execute([$ownerId]);
        }
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function exportCsv(string $kind, int $ownerId): string
    {
        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            throw new RuntimeException('Unable to open temp stream');
        }
        fputcsv($out, self::HEADERS);
        foreach ($this->exportRows($kind, $ownerId) as $row) {
            $line = [];
            foreach (self::HEADERS as $h) {
                $line[] = $row[$h] ?? '';
            }
            fputcsv($out, $line);
        }
        rewind($out);
        $csv = stream_get_contents($out) ?: '';
        fclose($out);
        return $csv;
    }

    /**
     * @param array<string,string> $map field => source header
     * @param array{initial:?int,subsequent:?int}|null $defaultInc applied when row has no increments
     * @return array{ok:bool,errors:list<string>,warnings:list<string>,rows:list<array<string,mixed>>,duplicates:list<string>}
     */
    public function previewMapped(
        string $kind,
        int $ownerId,
        array $headers,
        array $dataRows,
        array $map,
        ?array $defaultInc = null
    ): array {
        $mapped = SpreadsheetReader::mapRows($headers, $dataRows, $map);
        return $this->previewRows($mapped, $defaultInc);
    }

    /**
     * @return array{ok:bool,errors:list<string>,warnings:list<string>,rows:list<array<string,mixed>>,duplicates:list<string>}
     */
    public function preview(string $kind, int $ownerId, string $csvContents): array
    {
        $parsed = SpreadsheetReader::fromCsv($csvContents);
        if ($parsed['error']) {
            return ['ok' => false, 'errors' => [$parsed['error']], 'warnings' => [], 'rows' => [], 'duplicates' => []];
        }
        $map = SpreadsheetReader::guessMap(self::HEADERS, $parsed['headers']);
        return $this->previewMapped($kind, $ownerId, $parsed['headers'], $parsed['rows'], $map);
    }

    /**
     * @param list<array<string,string>> $mapped
     * @param array{initial:?int,subsequent:?int}|null $defaultInc forced or fallback increments
     * @return array{ok:bool,errors:list<string>,warnings:list<string>,rows:list<array<string,mixed>>,duplicates:list<string>}
     */
    public function previewRows(array $mapped, ?array $defaultInc = null): array
    {
        $errors = [];
        $warnings = [];
        $rows = [];
        $seen = [];
        $duplicates = [];
        $forceInc = $defaultInc !== null
            && ($defaultInc['initial'] ?? null) !== null
            && ($defaultInc['subsequent'] ?? null) !== null
            && !empty($defaultInc['force']);
        foreach ($mapped as $i => $assoc) {
            $lineNo = $i + 2;
            $prefix = preg_replace('/\D+/', '', (string) ($assoc['prefix'] ?? '')) ?? '';
            if ($prefix === '') {
                $errors[] = "Row {$lineNo}: invalid prefix";
                continue;
            }
            $rate = trim((string) ($assoc['rate'] ?? ''));
            if ($rate === '') {
                $errors[] = "Row {$lineNo}: rate is required";
                continue;
            }
            $status = strtolower(trim((string) ($assoc['status'] ?? 'active')));
            if ($status === '') {
                $status = 'active';
            }
            if (!in_array($status, ['active', 'disabled'], true)) {
                $errors[] = "Row {$lineNo}: status must be active or disabled";
                continue;
            }
            if (isset($seen[$prefix])) {
                $duplicates[] = "Duplicate prefix {$prefix} (rows {$seen[$prefix]} and {$lineNo})";
            } else {
                $seen[$prefix] = $lineNo;
            }
            $rateInter = trim((string) ($assoc['rate_inter'] ?? ''));
            if ($rateInter === '') {
                $rateInter = $rate;
            }
            try {
                RatingService::assertDecimal($rate, 'rate');
                RatingService::assertDecimal($rateInter, 'rate_inter');
                if (bccomp($rate, '0', 8) < 0 || bccomp($rateInter, '0', 8) < 0) {
                    $errors[] = "Row {$lineNo}: negative rate rejected";
                }
            } catch (\Throwable $e) {
                $errors[] = "Row {$lineNo}: " . $e->getMessage();
            }

            [$initial, $subsequent, $incErr] = $this->resolveIncrements($assoc, $defaultInc, $forceInc);
            if ($incErr !== null) {
                $errors[] = "Row {$lineNo}: {$incErr}";
            }

            $addRaw = trim((string) ($assoc['additional_time'] ?? ''));
            $additional = $addRaw !== '' ? (int) $addRaw : 0;
            if ($additional < 0 || $additional > 3600) {
                $errors[] = "Row {$lineNo}: additional_time must be 0–3600";
                $additional = 0;
            }

            $destination = trim((string) ($assoc['destination'] ?? ''));
            // NPA/NXX imports often omit destination — fill from area_codes when possible.
            if ($destination === '') {
                $destination = $this->areaNameForPrefix($prefix);
            }
            $rows[] = [
                'prefix' => $prefix,
                'destination' => $destination,
                'rate' => $rate,
                'rate_inter' => $rateInter,
                'initial_increment' => $initial !== null ? (string) $initial : '',
                'subsequent_increment' => $subsequent !== null ? (string) $subsequent : '',
                'additional_time' => (string) $additional,
                'connect_fee' => (string) ($assoc['connect_fee'] ?? ''),
                'status' => $status,
                'effective_from' => (string) ($assoc['effective_from'] ?? ''),
                'effective_to' => (string) ($assoc['effective_to'] ?? ''),
            ];
        }
        if ($duplicates !== []) {
            $errors = array_merge($errors, $duplicates);
        }
        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'warnings' => $warnings,
            'rows' => $rows,
            'duplicates' => $duplicates,
        ];
    }

    /**
     * Resolve initial/subsequent from forced preset, slash column (6/6), separate columns, or defaults.
     *
     * @param array<string,string> $assoc
     * @param array{initial:?int,subsequent:?int,force?:bool}|null $defaultInc
     * @return array{0:?int,1:?int,2:?string}
     */
    private function resolveIncrements(array $assoc, ?array $defaultInc, bool $forceInc): array
    {
        if ($forceInc && $defaultInc !== null) {
            $a = (int) ($defaultInc['initial'] ?? 0);
            $b = (int) ($defaultInc['subsequent'] ?? 0);
            if ($a <= 0 || $b <= 0) {
                return [null, null, 'billing increment must be positive (e.g. 30/1)'];
            }
            return [$a, $b, null];
        }

        $slash = trim((string) ($assoc['billing_increment'] ?? ''));
        if ($slash === '') {
            $slash = trim((string) ($assoc['initial_increment'] ?? ''));
            if ($slash !== '' && !str_contains($slash, '/')) {
                $slash = '';
            }
        }
        if ($slash !== '' && str_contains($slash, '/')) {
            $parsed = self::parseIncrementPair($slash);
            if ($parsed === null) {
                return [null, null, 'increment must look like 1/1, 6/6, or 30/1'];
            }
            return [$parsed[0], $parsed[1], null];
        }

        $initialRaw = trim((string) ($assoc['initial_increment'] ?? ''));
        $subRaw = trim((string) ($assoc['subsequent_increment'] ?? ''));
        $initial = $initialRaw !== '' ? (int) $initialRaw : null;
        $subsequent = $subRaw !== '' ? (int) $subRaw : null;
        if ($initial !== null && $initial <= 0) {
            return [null, null, 'initial_increment must be a positive integer'];
        }
        if ($subsequent !== null && $subsequent <= 0) {
            return [null, null, 'subsequent_increment must be a positive integer'];
        }

        if (($initial === null || $subsequent === null) && $defaultInc !== null) {
            $initial = $initial ?? (isset($defaultInc['initial']) ? (int) $defaultInc['initial'] : null);
            $subsequent = $subsequent ?? (isset($defaultInc['subsequent']) ? (int) $defaultInc['subsequent'] : null);
        }

        // Sensible default when CSV has only prefix+rate.
        if ($initial === null && $subsequent === null) {
            return [1, 1, null];
        }
        if ($initial === null) {
            $initial = $subsequent;
        }
        if ($subsequent === null) {
            $subsequent = $initial;
        }
        return [$initial, $subsequent, null];
    }

    /** @return array{0:int,1:int}|null */
    public static function parseIncrementPair(string $raw): ?array
    {
        $raw = trim($raw);
        if (!preg_match('#^(\d+)\s*/\s*(\d+)$#', $raw, $m)) {
            return null;
        }
        $a = (int) $m[1];
        $b = (int) $m[2];
        if ($a <= 0 || $b <= 0 || $a > 3600 || $b > 3600) {
            return null;
        }
        return [$a, $b];
    }

    /** @param list<array<string,mixed>> $rows */
    public function importRows(string $kind, int $ownerId, array $rows, int $actorUserId): int
    {
        $preview = $this->previewRows(array_map(static fn ($r) => array_map('strval', $r), $rows));
        if (!$preview['ok']) {
            throw new RuntimeException('Validation failed: ' . implode('; ', $preview['errors']));
        }
        $this->db->beginTransaction();
        try {
            $count = 0;
            foreach ($preview['rows'] as $row) {
                $this->upsert($kind, $ownerId, $row);
                $count++;
            }
            if ($kind === 'customer') {
                (new RatePlanRepository($this->db))->createVersion($ownerId, $actorUserId ?: null);
            }
            $this->logBatch($kind, $ownerId, $actorUserId, $count);
            $this->db->commit();
            return $count;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function import(string $kind, int $ownerId, string $csvContents, int $actorUserId): int
    {
        $preview = $this->preview($kind, $ownerId, $csvContents);
        if (!$preview['ok']) {
            throw new RuntimeException('CSV validation failed: ' . implode('; ', $preview['errors']));
        }
        return $this->importRows($kind, $ownerId, $preview['rows'], $actorUserId);
    }

    /** @param array<string,mixed> $row */
    private function upsert(string $kind, int $ownerId, array $row): void
    {
        (new PrefixRepository($this->db))->upsert((string) $row['prefix'], (string) ($row['destination'] ?? ''));
        $intra = (string) $row['rate'];
        $inter = trim((string) ($row['rate_inter'] ?? ''));
        if ($inter === '') {
            $inter = $intra;
        }
        $cols = [
            'prefix' => $row['prefix'],
            'destination' => $row['destination'] ?: null,
            'rate' => $intra,
            'rate_inter' => $inter,
            'initial_increment' => $row['initial_increment'] !== '' && $row['initial_increment'] !== null ? (int) $row['initial_increment'] : null,
            'subsequent_increment' => $row['subsequent_increment'] !== '' && $row['subsequent_increment'] !== null ? (int) $row['subsequent_increment'] : null,
            'additional_time' => isset($row['additional_time']) && $row['additional_time'] !== '' ? max(0, min(3600, (int) $row['additional_time'])) : 0,
            'connect_fee' => $row['connect_fee'] !== '' && $row['connect_fee'] !== null ? $row['connect_fee'] : null,
            'status' => $row['status'] ?: 'active',
            'effective_from' => $row['effective_from'] ?: null,
            'effective_to' => $row['effective_to'] ?: null,
        ];
        if ($kind === 'carrier') {
            $find = $this->db->prepare('SELECT id FROM carrier_tariffs WHERE carrier_id = ? AND prefix = ? LIMIT 1');
            $find->execute([$ownerId, $cols['prefix']]);
            $id = $find->fetchColumn();
            $repo = TariffRepository::carrier($this->db);
            $cols['carrier_id'] = $ownerId;
            if ($id) {
                $repo->updateInternal((int) $id, $cols);
            } else {
                $repo->insert($cols);
            }
        } else {
            $find = $this->db->prepare('SELECT id FROM rate_plan_tariffs WHERE rate_plan_id = ? AND prefix = ? AND plan_prefix_id IS NULL LIMIT 1');
            $find->execute([$ownerId, $cols['prefix']]);
            $id = $find->fetchColumn();
            $repo = TariffRepository::customer($this->db);
            $cols['rate_plan_id'] = $ownerId;
            if ($id) {
                $repo->updateInternal((int) $id, $cols);
            } else {
                $repo->insert($cols);
            }
        }
    }

    private function logBatch(string $kind, int $ownerId, int $actorUserId, int $count): void
    {
        try {
            $st = $this->db->prepare('INSERT INTO tariff_import_batches (kind, owner_id, user_id, row_count, created_at) VALUES (?,?,?,?,UTC_TIMESTAMP())');
            $st->execute([$kind, $ownerId, $actorUserId ?: null, $count]);
        } catch (\Throwable) {
        }
    }

    /** Longest area-code match for an imported dial prefix (e.g. 1213 → Los Angeles). */
    private function areaNameForPrefix(string $prefix): string
    {
        $prefix = preg_replace('/\D+/', '', $prefix) ?? '';
        if ($prefix === '') {
            return '';
        }
        try {
            $st = $this->db->prepare(
                'SELECT description FROM area_codes
                 WHERE status = \'active\' AND ? LIKE CONCAT(code, \'%\')
                 ORDER BY CHAR_LENGTH(code) DESC LIMIT 1'
            );
            $st->execute([$prefix]);
            $name = $st->fetchColumn();
            return is_string($name) ? trim($name) : '';
        } catch (\Throwable) {
            return '';
        }
    }
}
