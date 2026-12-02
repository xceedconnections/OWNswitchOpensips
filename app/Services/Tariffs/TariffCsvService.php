<?php

declare(strict_types=1);

namespace Ownswitch\Services\Tariffs;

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

    /** Human CSV header labels (same order as HEADERS). */
    public const EXPORT_LABELS = [
        'prefix' => 'Prefix',
        'destination' => 'Destination',
        'rate' => 'Intra-R1',
        'rate_inter' => 'Inter-R2',
        'initial_increment' => 'Initial block',
        'subsequent_increment' => 'Billing block',
        'additional_time' => 'Additional time',
        'connect_fee' => 'Connect fee',
        'status' => 'Status',
        'effective_from' => 'Effective from',
        'effective_to' => 'Effective to',
    ];

    /** Import mapping fields (includes optional combined billing_increment column). */
    public const IMPORT_FIELDS = [
        'prefix' => 'Prefix',
        'rate' => 'Intra-R1 (initial rate)',
        'rate_inter' => 'Inter-R2 (later rate)',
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

    private const MAX_PREVIEW_ERRORS = 80;

    /** @var array<string,string>|null code => description */
    private ?array $areaByCode = null;

    public function __construct(private PDO $db)
    {
    }

    /** @return list<array<string,mixed>> */
    public function exportRows(string $kind, int $ownerId, ?int $planPrefixId = null): array
    {
        if ($kind === 'carrier') {
            $st = $this->db->prepare('SELECT prefix, destination, rate, rate_inter, initial_increment, subsequent_increment, additional_time, connect_fee, status, effective_from, effective_to FROM carrier_tariffs WHERE carrier_id = ? ORDER BY prefix');
            $st->execute([$ownerId]);
        } else {
            $sql = 'SELECT prefix, destination, rate, rate_inter, initial_increment, subsequent_increment, additional_time, connect_fee, status, effective_from, effective_to
                    FROM rate_plan_tariffs WHERE rate_plan_id = ?';
            $params = [$ownerId];
            if ($planPrefixId !== null && $planPrefixId > 0) {
                $sql .= ' AND plan_prefix_id = ?';
                $params[] = $planPrefixId;
            } else {
                $sql .= ' AND plan_prefix_id IS NULL';
            }
            $sql .= ' ORDER BY prefix';
            $st = $this->db->prepare($sql);
            $st->execute($params);
        }
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function exportCsv(string $kind, int $ownerId, ?int $planPrefixId = null): string
    {
        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            throw new RuntimeException('Unable to open temp stream');
        }
        $labels = [];
        foreach (self::HEADERS as $h) {
            $labels[] = self::EXPORT_LABELS[$h] ?? $h;
        }
        fputcsv($out, $labels);
        foreach ($this->exportRows($kind, $ownerId, $planPrefixId) as $row) {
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
     * @param array{initial:?int,subsequent:?int,force?:bool}|null $defaultInc applied when row has no increments
     * @param array<string,string> $fieldDefaults forced values for additional_time/connect_fee/status/effective_* when mode=custom
     * @return array{ok:bool,errors:list<string>,warnings:list<string>,rows:list<array<string,mixed>>,duplicates:list<string>}
     */
    public function previewMapped(
        string $kind,
        int $ownerId,
        array $headers,
        array $dataRows,
        array $map,
        ?array $defaultInc = null,
        array $fieldDefaults = []
    ): array {
        $mapped = SpreadsheetReader::mapRows($headers, $dataRows, $map);
        return $this->previewRows($mapped, $defaultInc, $fieldDefaults);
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
     * @param iterable<array<string,string>> $mapped
     * @param array{initial:?int,subsequent:?int,force?:bool}|null $defaultInc forced or fallback increments
     * @param array<string,string> $fieldDefaults forced values (additional_time, connect_fee, status, effective_from, effective_to)
     * @param callable(array<string,mixed>):void|null $onRow called for each accepted row instead of retaining them all
     * @return array{ok:bool,errors:list<string>,warnings:list<string>,rows:list<array<string,mixed>>,duplicates:list<string>,row_count:int,source_rows:int}
     */
    public function previewRows(iterable $mapped, ?array $defaultInc = null, array $fieldDefaults = [], int $sampleLimit = 0, ?callable $onRow = null): array
    {
        $errors = [];
        $warnings = [];
        $rows = [];
        $seen = [];
        $duplicates = [];
        $builtCount = 0;
        $sourceRows = 0;
        $forceInc = $defaultInc !== null
            && ($defaultInc['initial'] ?? null) !== null
            && ($defaultInc['subsequent'] ?? null) !== null
            && !empty($defaultInc['force']);
        // Preload once — per-row SQL made 200k+ imports time out with a blank 500 page.
        $this->loadAreaCodes();
        $errorBudget = self::MAX_PREVIEW_ERRORS;
        foreach ($mapped as $i => $assoc) {
            $sourceRows++;
            $lineNo = (int) $i + 2;
            // Apply custom "apply to all rows" overrides before validation.
            foreach (['destination', 'additional_time', 'connect_fee', 'status', 'effective_from', 'effective_to'] as $fk) {
                if (array_key_exists($fk, $fieldDefaults)) {
                    $assoc[$fk] = (string) $fieldDefaults[$fk];
                }
            }
            $forcedDestination = array_key_exists('destination', $fieldDefaults);
            $prefix = preg_replace('/\D+/', '', (string) ($assoc['prefix'] ?? '')) ?? '';
            if ($prefix === '') {
                if ($errorBudget-- > 0) {
                    $errors[] = "Row {$lineNo}: invalid prefix";
                }
                continue;
            }
            $rate = trim((string) ($assoc['rate'] ?? ''));
            if ($rate === '') {
                if ($errorBudget-- > 0) {
                    $errors[] = "Row {$lineNo}: rate is required";
                }
                continue;
            }
            $status = strtolower(trim((string) ($assoc['status'] ?? 'active')));
            if ($status === '') {
                $status = 'active';
            }
            if (!in_array($status, ['active', 'disabled'], true)) {
                if ($errorBudget-- > 0) {
                    $errors[] = "Row {$lineNo}: status must be active or disabled";
                }
                continue;
            }
            if (isset($seen[$prefix])) {
                if (count($duplicates) < 40) {
                    $duplicates[] = "Duplicate prefix {$prefix} (rows {$seen[$prefix]} and {$lineNo})";
                }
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
                    if ($errorBudget-- > 0) {
                        $errors[] = "Row {$lineNo}: negative rate rejected";
                    }
                }
            } catch (\Throwable $e) {
                if ($errorBudget-- > 0) {
                    $errors[] = "Row {$lineNo}: " . $e->getMessage();
                }
            }

            [$initial, $subsequent, $incErr] = $this->resolveIncrements($assoc, $defaultInc, $forceInc);
            if ($incErr !== null && $errorBudget-- > 0) {
                $errors[] = "Row {$lineNo}: {$incErr}";
            }

            $addRaw = trim((string) ($assoc['additional_time'] ?? ''));
            $additional = $addRaw !== '' ? (int) $addRaw : 0;
            if ($additional < 0 || $additional > 3600) {
                if ($errorBudget-- > 0) {
                    $errors[] = "Row {$lineNo}: additional_time must be 0–3600";
                }
                $additional = 0;
            }

            $connectFee = trim((string) ($assoc['connect_fee'] ?? ''));
            if ($connectFee !== '') {
                try {
                    RatingService::assertDecimal($connectFee, 'connect_fee');
                    if (bccomp($connectFee, '0', 8) < 0) {
                        if ($errorBudget-- > 0) {
                            $errors[] = "Row {$lineNo}: negative connect_fee rejected";
                        }
                        $connectFee = '';
                    }
                } catch (\Throwable $e) {
                    if ($errorBudget-- > 0) {
                        $errors[] = "Row {$lineNo}: " . $e->getMessage();
                    }
                    $connectFee = '';
                }
            }

            $effFrom = $this->normalizeDate((string) ($assoc['effective_from'] ?? ''));
            $effTo = $this->normalizeDate((string) ($assoc['effective_to'] ?? ''));
            if (($assoc['effective_from'] ?? '') !== '' && $effFrom === null) {
                if ($errorBudget-- > 0) {
                    $errors[] = "Row {$lineNo}: effective_from must be a valid date";
                }
            }
            if (($assoc['effective_to'] ?? '') !== '' && $effTo === null) {
                if ($errorBudget-- > 0) {
                    $errors[] = "Row {$lineNo}: effective_to must be a valid date";
                }
            }

            $destination = trim((string) ($assoc['destination'] ?? ''));
            // NPA/NXX imports often omit destination — fill from area_codes when possible.
            // Skip auto-fill when a custom destination was forced (even blank).
            if ($destination === '' && !$forcedDestination) {
                $destination = $this->areaNameForPrefix($prefix);
            }
            $built = [
                'prefix' => $prefix,
                'destination' => $destination,
                'rate' => $rate,
                'rate_inter' => $rateInter,
                'initial_increment' => $initial !== null ? (string) $initial : '',
                'subsequent_increment' => $subsequent !== null ? (string) $subsequent : '',
                'additional_time' => (string) $additional,
                'connect_fee' => $connectFee,
                'status' => $status,
                'effective_from' => $effFrom ?? '',
                'effective_to' => $effTo ?? '',
            ];
            $builtCount++;
            if ($onRow !== null) {
                $onRow($built);
            } elseif ($sampleLimit <= 0 || count($rows) < $sampleLimit) {
                $rows[] = $built;
            }
        }
        if ($duplicates !== []) {
            $errors = array_merge($errors, $duplicates);
            if (count($duplicates) >= 40) {
                $warnings[] = 'More duplicate prefixes were found; only the first 40 are listed.';
            }
        }
        if ($errorBudget < 0) {
            $warnings[] = 'Additional validation errors were truncated (showing first ' . self::MAX_PREVIEW_ERRORS . ').';
        }
        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'warnings' => $warnings,
            'rows' => $rows,
            'row_count' => $builtCount,
            'source_rows' => $sourceRows,
            'duplicates' => $duplicates,
        ];
    }

    /**
     * Validate a large upload one row at a time (keeps a short sample only).
     *
     * @param iterable<list<string>> $dataRows
     * @param list<string> $headers
     * @param array<string,string> $map
     * @param array{initial:?int,subsequent:?int,force?:bool}|null $defaultInc
     * @param array<string,string> $fieldDefaults
     * @return array{ok:bool,errors:list<string>,warnings:list<string>,rows:list<array<string,mixed>>,duplicates:list<string>,row_count:int,source_rows:int}
     */
    public function previewMappedStream(
        iterable $dataRows,
        array $headers,
        array $map,
        ?array $defaultInc = null,
        array $fieldDefaults = [],
        int $sampleLimit = 40
    ): array {
        return $this->previewRows(
            SpreadsheetReader::mapIterable($headers, $dataRows, $map),
            $defaultInc,
            $fieldDefaults,
            $sampleLimit
        );
    }

    /**
     * Stream a mapped upload straight into batched upserts. Rolls back if validation fails.
     *
     * @param iterable<list<string>> $dataRows
     * @param list<string> $headers
     * @param array<string,string> $map
     * @param array{initial:?int,subsequent:?int,force?:bool}|null $defaultInc
     * @param array<string,string> $fieldDefaults
     */
    public function importMappedStream(
        string $kind,
        int $ownerId,
        iterable $dataRows,
        array $headers,
        array $map,
        int $actorUserId,
        ?array $defaultInc = null,
        array $fieldDefaults = [],
        ?int $planPrefixId = null
    ): int {
        @set_time_limit(0);
        $batch = [];
        $count = 0;
        $this->db->beginTransaction();
        try {
            $preview = $this->previewRows(
                SpreadsheetReader::mapIterable($headers, $dataRows, $map),
                $defaultInc,
                $fieldDefaults,
                1,
                function (array $row) use (&$batch, &$count, $kind, $ownerId, $planPrefixId): void {
                    $batch[] = $row;
                    if (count($batch) >= 400) {
                        $count += $kind === 'carrier'
                            ? $this->bulkUpsertCarrier($ownerId, $batch)
                            : $this->bulkUpsertCustomer($ownerId, $batch, $planPrefixId);
                        $batch = [];
                    }
                }
            );
            if (!$preview['ok']) {
                throw new RuntimeException('CSV validation failed: ' . implode('; ', array_slice($preview['errors'], 0, 8)));
            }
            if ($batch !== []) {
                $count += $kind === 'carrier'
                    ? $this->bulkUpsertCarrier($ownerId, $batch)
                    : $this->bulkUpsertCustomer($ownerId, $batch, $planPrefixId);
            }
            if ($count === 0) {
                throw new RuntimeException('No valid rows to import.');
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
    public function importRows(string $kind, int $ownerId, array $rows, int $actorUserId, ?int $planPrefixId = null): int
    {
        // Rows from a successful preview are already validated — re-validating 200k+
        // rows only burns time/memory before the write.
        $normalized = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $prefix = preg_replace('/\D+/', '', (string) ($row['prefix'] ?? '')) ?? '';
            if ($prefix === '') {
                continue;
            }
            $intra = trim((string) ($row['rate'] ?? ''));
            if ($intra === '') {
                continue;
            }
            $inter = trim((string) ($row['rate_inter'] ?? ''));
            if ($inter === '') {
                $inter = $intra;
            }
            $normalized[] = [
                'prefix' => $prefix,
                'destination' => trim((string) ($row['destination'] ?? '')),
                'rate' => $intra,
                'rate_inter' => $inter,
                'initial_increment' => $row['initial_increment'] ?? '',
                'subsequent_increment' => $row['subsequent_increment'] ?? '',
                'additional_time' => $row['additional_time'] ?? '0',
                'connect_fee' => $row['connect_fee'] ?? '',
                'status' => ((string) ($row['status'] ?? 'active')) !== '' ? (string) $row['status'] : 'active',
                'effective_from' => $row['effective_from'] ?? '',
                'effective_to' => $row['effective_to'] ?? '',
            ];
        }
        if ($normalized === []) {
            throw new RuntimeException('No valid rows to import.');
        }

        @set_time_limit(0);
        $this->db->beginTransaction();
        try {
            $count = $this->bulkUpsert($kind, $ownerId, $normalized, $planPrefixId);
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

    public function import(string $kind, int $ownerId, string $csvContents, int $actorUserId, ?int $planPrefixId = null): int
    {
        $preview = $this->preview($kind, $ownerId, $csvContents);
        if (!$preview['ok']) {
            throw new RuntimeException('CSV validation failed: ' . implode('; ', $preview['errors']));
        }
        return $this->importRows($kind, $ownerId, $preview['rows'], $actorUserId, $planPrefixId);
    }

    /**
     * Batch upsert tariffs only (ON DUPLICATE KEY) so 100k–300k CSV imports finish.
     * Does not touch the Prefixes catalog — that stays manual (/prefixes or Import Prefixes).
     * Destination labels are stored on the tariff row; billing matches tariff.prefix, not prefixes.
     *
     * @param list<array<string,mixed>> $rows
     */
    private function bulkUpsert(string $kind, int $ownerId, array $rows, ?int $planPrefixId = null): int
    {
        $chunk = 400;
        $count = 0;
        for ($offset = 0, $n = count($rows); $offset < $n; $offset += $chunk) {
            $slice = array_slice($rows, $offset, $chunk);
            if ($kind === 'carrier') {
                $count += $this->bulkUpsertCarrier($ownerId, $slice);
            } else {
                $count += $this->bulkUpsertCustomer($ownerId, $slice, $planPrefixId);
            }
        }
        return $count;
    }

    /** @param list<array<string,mixed>> $rows */
    private function bulkUpsertCarrier(int $carrierId, array $rows): int
    {
        if ($rows === []) {
            return 0;
        }
        $placeholders = [];
        $params = [];
        foreach ($rows as $row) {
            $placeholders[] = '(?,?,?,?,?,?,?,?,?,?,?,?)';
            $params[] = $carrierId;
            $params[] = (string) $row['prefix'];
            $params[] = ($row['destination'] ?? '') !== '' ? (string) $row['destination'] : null;
            $params[] = (string) $row['rate'];
            $params[] = (string) $row['rate_inter'];
            $params[] = $row['initial_increment'] !== '' && $row['initial_increment'] !== null ? (int) $row['initial_increment'] : null;
            $params[] = $row['subsequent_increment'] !== '' && $row['subsequent_increment'] !== null ? (int) $row['subsequent_increment'] : null;
            $params[] = isset($row['additional_time']) && $row['additional_time'] !== '' ? max(0, min(3600, (int) $row['additional_time'])) : 0;
            $params[] = $row['connect_fee'] !== '' && $row['connect_fee'] !== null ? $row['connect_fee'] : null;
            $params[] = $row['status'] ?: 'active';
            $params[] = $row['effective_from'] ?: null;
            $params[] = $row['effective_to'] ?: null;
        }
        $sql = 'INSERT INTO carrier_tariffs
            (carrier_id, prefix, destination, rate, rate_inter, initial_increment, subsequent_increment, additional_time, connect_fee, status, effective_from, effective_to)
            VALUES ' . implode(',', $placeholders) . '
            ON DUPLICATE KEY UPDATE
              destination = VALUES(destination),
              rate = VALUES(rate),
              rate_inter = VALUES(rate_inter),
              initial_increment = VALUES(initial_increment),
              subsequent_increment = VALUES(subsequent_increment),
              additional_time = VALUES(additional_time),
              connect_fee = VALUES(connect_fee),
              status = VALUES(status),
              effective_from = VALUES(effective_from),
              effective_to = VALUES(effective_to)';
        $this->db->prepare($sql)->execute($params);
        return count($rows);
    }

    /** @param list<array<string,mixed>> $rows */
    private function bulkUpsertCustomer(int $ratePlanId, array $rows, ?int $planPrefixId = null): int
    {
        // Unique key is (rate_plan_id, plan_prefix_key, prefix) where plan_prefix_key = IFNULL(plan_prefix_id, 0).
        if ($rows === []) {
            return 0;
        }
        $ppid = ($planPrefixId !== null && $planPrefixId > 0) ? $planPrefixId : null;
        $placeholders = [];
        $params = [];
        foreach ($rows as $row) {
            $placeholders[] = '(?,?,?,?,?,?,?,?,?,?,?,?,?)';
            $params[] = $ratePlanId;
            $params[] = $ppid;
            $params[] = (string) $row['prefix'];
            $params[] = ($row['destination'] ?? '') !== '' ? (string) $row['destination'] : null;
            $params[] = (string) $row['rate'];
            $params[] = (string) $row['rate_inter'];
            $params[] = $row['initial_increment'] !== '' && $row['initial_increment'] !== null ? (int) $row['initial_increment'] : null;
            $params[] = $row['subsequent_increment'] !== '' && $row['subsequent_increment'] !== null ? (int) $row['subsequent_increment'] : null;
            $params[] = isset($row['additional_time']) && $row['additional_time'] !== '' ? max(0, min(3600, (int) $row['additional_time'])) : 0;
            $params[] = $row['connect_fee'] !== '' && $row['connect_fee'] !== null ? $row['connect_fee'] : null;
            $params[] = $row['status'] ?: 'active';
            $params[] = $row['effective_from'] ?: null;
            $params[] = $row['effective_to'] ?: null;
        }
        $sql = 'INSERT INTO rate_plan_tariffs
            (rate_plan_id, plan_prefix_id, prefix, destination, rate, rate_inter, initial_increment, subsequent_increment, additional_time, connect_fee, status, effective_from, effective_to)
            VALUES ' . implode(',', $placeholders) . '
            ON DUPLICATE KEY UPDATE
              destination = VALUES(destination),
              rate = VALUES(rate),
              rate_inter = VALUES(rate_inter),
              initial_increment = VALUES(initial_increment),
              subsequent_increment = VALUES(subsequent_increment),
              additional_time = VALUES(additional_time),
              connect_fee = VALUES(connect_fee),
              status = VALUES(status),
              effective_from = VALUES(effective_from),
              effective_to = VALUES(effective_to)';
        $this->db->prepare($sql)->execute($params);
        return count($rows);
    }

    private function logBatch(string $kind, int $ownerId, int $actorUserId, int $count): void
    {
        try {
            $st = $this->db->prepare('INSERT INTO tariff_import_batches (kind, owner_id, user_id, row_count, created_at) VALUES (?,?,?,?,UTC_TIMESTAMP())');
            $st->execute([$kind, $ownerId, $actorUserId ?: null, $count]);
        } catch (\Throwable) {
        }
    }

    /** Accept YYYY-MM-DD or common CSV date strings; return Y-m-d or null. */
    private function normalizeDate(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $raw);
            return ($dt && $dt->format('Y-m-d') === $raw) ? $raw : null;
        }
        $ts = strtotime($raw);
        if ($ts === false) {
            return null;
        }
        return gmdate('Y-m-d', $ts);
    }

    /** Load active area codes once into memory for large CSV previews. */
    private function loadAreaCodes(): void
    {
        if ($this->areaByCode !== null) {
            return;
        }
        $this->areaByCode = [];
        try {
            $st = $this->db->query(
                "SELECT code, description FROM area_codes WHERE status = 'active'"
            );
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $code = preg_replace('/\D+/', '', (string) ($row['code'] ?? '')) ?? '';
                if ($code === '') {
                    continue;
                }
                $desc = trim((string) ($row['description'] ?? ''));
                if ($desc !== '') {
                    $this->areaByCode[$code] = $desc;
                }
            }
        } catch (\Throwable) {
            $this->areaByCode = [];
        }
    }

    /** Longest area-code match for an imported dial prefix (e.g. 1213 → Los Angeles). */
    private function areaNameForPrefix(string $prefix): string
    {
        $prefix = preg_replace('/\D+/', '', $prefix) ?? '';
        if ($prefix === '') {
            return '';
        }
        $this->loadAreaCodes();
        $map = $this->areaByCode ?? [];
        for ($len = strlen($prefix); $len >= 1; $len--) {
            $cand = substr($prefix, 0, $len);
            if (isset($map[$cand])) {
                return $map[$cand];
            }
        }
        return '';
    }
}
