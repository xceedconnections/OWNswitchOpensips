<?php

declare(strict_types=1);

namespace Ownswitch\Services\Media;

use Ownswitch\App;
use Ownswitch\Repositories\BaseRepository;
use Ownswitch\Support\TenantScope;
use PDO;

/** Secure recording access: tenant-scoped lookup, path confinement, access audit. */
final class RecordingService
{
    private BaseRepository $repo;
    private static bool $linkQueueReady = false;

    public function __construct(private PDO $pdo, private ?string $baseDir = null, private ?string $spoolDir = null)
    {
        $this->baseDir ??= (string) App::config('app.recordings_dir', '');
        $this->spoolDir ??= (string) App::config('app.rtpengine_spool_dir', '/var/spool/rtpengine');
        $this->repo = new BaseRepository($pdo, 'recordings',
            ['cdr_id', 'reseller_id', 'customer_id', 'file_path', 'sha256', 'duration_sec', 'size_bytes', 'status', 'retention_until'],
            'owned', ['file_path'], ['id', 'created_at', 'duration_sec']);
    }

    public function repo(): BaseRepository
    {
        return $this->repo;
    }

    /** @return array<string,mixed>|null */
    public function findAuthorized(int $id, TenantScope $scope): ?array
    {
        return $this->repo->find($id, $scope);
    }

    /**
     * Resolve a DB-relative path to an absolute file strictly inside the recordings directory.
     * Rejects traversal, symlink escapes and absolute paths. Returns null when unavailable.
     */
    public function resolvePath(string $relative): ?string
    {
        if ($this->baseDir === null || $this->baseDir === '' || !is_dir($this->baseDir)) {
            return null;
        }
        if ($relative === '' || str_contains($relative, "\0") || preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $relative) || preg_match('#^([a-zA-Z]:|[\\\\/])#', $relative)) {
            return null;
        }
        $base = realpath($this->baseDir);
        $real = realpath($base . DIRECTORY_SEPARATOR . $relative);
        if ($base === false || $real === false || !is_file($real)) {
            return null;
        }
        $baseWithSep = rtrim($base, '\\/') . DIRECTORY_SEPARATOR;
        return str_starts_with($real, $baseWithSep) ? $real : null;
    }

    /**
     * @return array{rows:list<array<string,mixed>>,total:int,page:int,perPage:int,pages:int,q:string}
     */
    public function listFor(TenantScope $scope, int $page = 1, int $perPage = 25, string $sort = 'id', string $dir = 'desc', string $q = ''): array
    {
        $page = max(1, $page);
        $perPage = min(100, max(1, $perPage));
        $q = trim($q);
        if (strlen($q) > 64) {
            $q = substr($q, 0, 64);
        }
        $sortMap = [
            'id' => 'r.id',
            'created_at' => 'r.created_at',
            'sip_username' => 'sa.username',
            'src' => 'c.src',
            'dst_normalized' => 'c.dst_normalized',
            'cdr_id' => 'r.cdr_id',
            'duration_sec' => 'r.duration_sec',
            'size_bytes' => 'r.size_bytes',
            'status' => 'r.status',
        ];
        $sortKey = array_key_exists($sort, $sortMap) ? $sort : 'id';
        $orderBy = $sortMap[$sortKey];
        $dirSql = \Ownswitch\Support\Sql::dir($dir);
        [$tw, $tp] = $scope->where('owned', 'r');
        $where = "({$tw})";
        $params = $tp;
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where .= ' AND (sa.username LIKE ? OR c.src LIKE ? OR c.dst_normalized LIKE ? OR c.dst_raw LIKE ? OR CAST(r.cdr_id AS CHAR) LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like);
        }
        $join = 'FROM recordings r
                LEFT JOIN cdrs c ON c.id = r.cdr_id
                LEFT JOIN sip_accounts sa ON sa.id = c.sip_account_id';
        $cnt = $this->pdo->prepare("SELECT COUNT(*) {$join} WHERE {$where}");
        $cnt->execute($params);
        $total = (int) $cnt->fetchColumn();
        $sql = "SELECT r.*, c.src, c.dst_normalized, sa.username AS sip_username
                {$join}
                WHERE {$where}
                ORDER BY {$orderBy} {$dirSql}, r.id DESC
                LIMIT {$perPage} OFFSET " . (($page - 1) * $perPage);
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        $pages = max(1, (int) ceil($total / max(1, $perPage)));
        return [
            'rows' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [],
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'pages' => $pages,
            'sort' => $sortKey,
            'dir' => strtolower($dirSql) === 'asc' ? 'asc' : 'desc',
            'q' => $q,
        ];
    }

    /** Remove the database row, WAV (and sidecars), and matching rtpengine raw spool files. */
    public function delete(int $id, TenantScope $scope): bool
    {
        $row = $this->findAuthorized($id, $scope);
        if ($row === null) {
            return false;
        }
        $cdrId = (int) ($row['cdr_id'] ?? 0);
        $rel = (string) ($row['file_path'] ?? '');
        $this->deleteRecordingFiles($rel);
        if ($cdrId > 0) {
            $st = $this->pdo->prepare('SELECT sip_call_id, uuid FROM cdrs WHERE id = ? LIMIT 1');
            $st->execute([$cdrId]);
            $cdr = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            $this->deleteSpoolForCall((string) ($cdr['sip_call_id'] ?? ''));
            // UUID-named leftovers / failed convert temps.
            $uuid = trim((string) ($cdr['uuid'] ?? ''));
            if ($uuid !== '') {
                $this->deleteRecordingFiles($uuid . '.wav');
            }
        }
        $this->pdo->prepare('DELETE FROM recording_access_logs WHERE recording_id = ?')->execute([$id]);
        $this->pdo->prepare('DELETE FROM recordings WHERE id = ?')->execute([$id]);
        if ($cdrId > 0) {
            $this->pdo->prepare("UPDATE cdrs SET recording_status = 'deleted' WHERE id = ?")->execute([$cdrId]);
        }
        return true;
    }

    /** Delete WAV + common sidecar suffixes under the recordings directory. */
    public function deleteRecordingFiles(string $relative): void
    {
        $relative = str_replace('\\', '/', $relative);
        $relative = ltrim($relative, '/');
        if ($relative === '' || str_contains($relative, '..') || str_contains($relative, "\0")) {
            return;
        }
        $abs = $this->resolvePath($relative);
        $candidates = [];
        if ($abs !== null) {
            $candidates[] = $abs;
            foreach (['.bak', '.badmix.bak', '.tmp', '.new', '.rebuild'] as $suf) {
                $candidates[] = $abs . $suf;
            }
            // Also uuid.wav.badmix.bak style already covered by abs+suf.
            $dir = dirname($abs);
            $base = basename($abs);
            foreach (glob($dir . DIRECTORY_SEPARATOR . $base . '.*') ?: [] as $extra) {
                $candidates[] = $extra;
            }
        } elseif ($this->baseDir !== null && $this->baseDir !== '' && is_dir($this->baseDir)) {
            $base = rtrim($this->baseDir, '\\/') . DIRECTORY_SEPARATOR . $relative;
            $candidates[] = $base;
            foreach (glob($base . '.*') ?: [] as $extra) {
                $candidates[] = $extra;
            }
        }
        $recRoot = $this->baseDir !== null && $this->baseDir !== '' ? realpath($this->baseDir) : false;
        if ($recRoot === false) {
            return;
        }
        $rootSep = rtrim($recRoot, '\\/') . DIRECTORY_SEPARATOR;
        foreach (array_unique($candidates) as $path) {
            $real = realpath($path);
            if ($real === false || !is_file($real) || !str_starts_with($real, $rootSep)) {
                // Unresolved path (already gone) — try unlink of literal if still under base.
                if (is_file($path) && str_starts_with($path, $rootSep)) {
                    @unlink($path);
                }
                continue;
            }
            @unlink($real);
        }
    }

    /** Remove rtpengine pcap + metadata leftovers for a SIP Call-ID. */
    public function deleteSpoolForCall(string $callId): int
    {
        $callId = trim($callId);
        if ($callId === '' || $this->spoolDir === null || $this->spoolDir === '') {
            return 0;
        }
        $spool = realpath($this->spoolDir);
        if ($spool === false || !is_dir($spool)) {
            return 0;
        }
        $encoded = $this->encodeCallId($callId);
        $prefix = explode('@', $callId, 2)[0];
        if ($prefix === '' || strlen($prefix) < 8) {
            return 0; // refuse overly broad globs
        }
        $removed = 0;
        $dirs = [
            $spool . DIRECTORY_SEPARATOR . 'pcaps',
            $spool . DIRECTORY_SEPARATOR . 'metadata',
            $spool . DIRECTORY_SEPARATOR . 'tmp',
        ];
        $patterns = [];
        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $patterns[] = $dir . DIRECTORY_SEPARATOR . $encoded . '*';
            $patterns[] = $dir . DIRECTORY_SEPARATOR . $prefix . '*';
            $patterns[] = $dir . DIRECTORY_SEPARATOR . 'rtpengine-meta-' . $encoded . '*';
            $patterns[] = $dir . DIRECTORY_SEPARATOR . 'rtpengine-meta-' . $prefix . '*';
        }
        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $path) {
                $real = realpath($path);
                if ($real === false || !is_file($real) || !str_starts_with($real, $spool . DIRECTORY_SEPARATOR)) {
                    continue;
                }
                if (@unlink($real)) {
                    $removed++;
                }
            }
        }
        return $removed;
    }

    /** @param list<int> $ids @return int rows removed */
    public function deleteMany(array $ids, TenantScope $scope): int
    {
        $n = 0;
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            if ($id > 0 && $this->delete($id, $scope)) {
                $n++;
            }
        }
        return $n;
    }

    public function logAccess(int $recordingId, int $userId, string $action, string $ip): void
    {
        $this->pdo->prepare('INSERT INTO recording_access_logs (recording_id, user_id, action, ip) VALUES (?,?,?,?)')
            ->execute([$recordingId, $userId, $action, $ip]);
    }

    /**
     * Drain the tiny recording_link_queue (cdr ids that still need a WAV).
     * Never full-scans cdrs — only the few "record" calls you turned on.
     */
    public function processLinkQueue(int $limit = 40): int
    {
        $this->ensureLinkQueue();
        $limit = max(1, min(200, $limit));
        $st = $this->pdo->query(
            "SELECT q.cdr_id, q.attempts, c.uuid, c.external_cdr_key, c.sip_call_id,
                    c.customer_id, c.reseller_id, c.duration_actual, c.recording_status, c.end_at
             FROM recording_link_queue q
             INNER JOIN cdrs c ON c.id = q.cdr_id
             WHERE q.next_try_at <= UTC_TIMESTAMP(3)
             ORDER BY q.next_try_at ASC, q.cdr_id ASC
             LIMIT {$limit}"
        );
        $linked = 0;
        foreach ($st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : [] as $row) {
            $cdrId = (int) ($row['cdr_id'] ?? 0);
            if ($cdrId <= 0) {
                continue;
            }
            $status = strtolower(trim((string) ($row['recording_status'] ?? '')));
            if ($status === 'available' || $status === 'deleted') {
                $this->dequeueLink($cdrId);
                continue;
            }
            if ($status !== 'pending' || (int) ($row['customer_id'] ?? 0) <= 0) {
                $this->dequeueLink($cdrId);
                continue;
            }
            $payload = [
                'id' => $cdrId,
                'uuid' => (string) ($row['uuid'] ?? ''),
                'external_cdr_key' => (string) ($row['external_cdr_key'] ?? ''),
                'sip_call_id' => (string) ($row['sip_call_id'] ?? ''),
                'customer_id' => (int) $row['customer_id'],
                'reseller_id' => $row['reseller_id'] ?? null,
                'duration_actual' => (int) ($row['duration_actual'] ?? 0),
            ];
            try {
                $this->ensureWavFromPcap($payload);
                if ($this->attachCdrRow($payload)) {
                    $linked++;
                    continue;
                }
                // Already linked on a prior pass.
                $exists = $this->pdo->prepare('SELECT id FROM recordings WHERE cdr_id = ? LIMIT 1');
                $exists->execute([$cdrId]);
                if ($exists->fetchColumn()) {
                    $this->pdo->prepare("UPDATE cdrs SET recording_status = 'available' WHERE id = ? AND recording_status = 'pending'")
                        ->execute([$cdrId]);
                    $this->dequeueLink($cdrId);
                    $linked++;
                    continue;
                }
                if ($this->shouldMarkMissing($payload + ['end_at' => $row['end_at'] ?? null])) {
                    $this->pdo->prepare("UPDATE cdrs SET recording_status = 'missing' WHERE id = ? AND recording_status = 'pending'")
                        ->execute([$cdrId]);
                    $this->dequeueLink($cdrId);
                    continue;
                }
                $this->bumpLinkAttempt($cdrId, (int) ($row['attempts'] ?? 0));
            } catch (\Throwable $e) {
                $this->bumpLinkAttempt($cdrId, (int) ($row['attempts'] ?? 0), mb_substr($e->getMessage(), 0, 180));
            }
        }
        return $linked;
    }

    /** @deprecated Use processLinkQueue — kept for call sites / older workers. */
    public function syncPending(int $limit = 100): int
    {
        return $this->processLinkQueue($limit);
    }

    /** True when at least one CDR is waiting for a WAV (cheap; empty = no MySQL work). */
    public function hasLinkWork(): bool
    {
        $this->ensureLinkQueue();
        try {
            $st = $this->pdo->query(
                'SELECT 1 FROM recording_link_queue WHERE next_try_at <= UTC_TIMESTAMP(3) LIMIT 1'
            );
            return (bool) ($st && $st->fetchColumn());
        } catch (\Throwable) {
            return false;
        }
    }

    /** Enqueue a CDR after ingest if the WAV was not ready yet. */
    public function enqueueLink(int $cdrId): void
    {
        $cdrId = (int) $cdrId;
        if ($cdrId <= 0) {
            return;
        }
        $this->ensureLinkQueue();
        try {
            $this->pdo->prepare(
                'INSERT IGNORE INTO recording_link_queue (cdr_id, attempts, next_try_at)
                 VALUES (?, 0, UTC_TIMESTAMP(3))'
            )->execute([$cdrId]);
        } catch (\Throwable) {
        }
    }

    public function dequeueLink(int $cdrId): void
    {
        $cdrId = (int) $cdrId;
        if ($cdrId <= 0) {
            return;
        }
        $this->ensureLinkQueue();
        try {
            $this->pdo->prepare('DELETE FROM recording_link_queue WHERE cdr_id = ?')->execute([$cdrId]);
        } catch (\Throwable) {
        }
    }

    /**
     * One-shot link for CDR detail / recordings UI (no table scan).
     * @return bool true when a recording row is now available for this CDR
     */
    public function tryLinkCdr(int $cdrId): bool
    {
        $cdrId = (int) $cdrId;
        if ($cdrId <= 0) {
            return false;
        }
        $st = $this->pdo->prepare(
            "SELECT id, uuid, external_cdr_key, sip_call_id, customer_id, reseller_id,
                    duration_actual, recording_status, end_at
             FROM cdrs WHERE id = ? LIMIT 1"
        );
        $st->execute([$cdrId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        $status = strtolower(trim((string) ($row['recording_status'] ?? '')));
        if ($status === 'available') {
            $ex = $this->pdo->prepare('SELECT id FROM recordings WHERE cdr_id = ? LIMIT 1');
            $ex->execute([$cdrId]);
            return (bool) $ex->fetchColumn();
        }
        if ($status !== 'pending' || (int) ($row['customer_id'] ?? 0) <= 0) {
            $this->dequeueLink($cdrId);
            return false;
        }
        $payload = [
            'id' => $cdrId,
            'uuid' => (string) ($row['uuid'] ?? ''),
            'external_cdr_key' => (string) ($row['external_cdr_key'] ?? ''),
            'sip_call_id' => (string) ($row['sip_call_id'] ?? ''),
            'customer_id' => (int) $row['customer_id'],
            'reseller_id' => $row['reseller_id'] ?? null,
            'duration_actual' => (int) ($row['duration_actual'] ?? 0),
        ];
        $this->ensureWavFromPcap($payload);
        if ($this->attachCdrRow($payload)) {
            return true;
        }
        $ex = $this->pdo->prepare('SELECT id FROM recordings WHERE cdr_id = ? LIMIT 1');
        $ex->execute([$cdrId]);
        if ($ex->fetchColumn()) {
            $this->pdo->prepare("UPDATE cdrs SET recording_status = 'available' WHERE id = ?")->execute([$cdrId]);
            $this->dequeueLink($cdrId);
            return true;
        }
        // Keep waiting — ensure it stays on the small queue for the worker.
        $this->enqueueLink($cdrId);
        return false;
    }

    /**
     * Pending with no usable pcap/wav after the call has aged out — media never landed.
     * @param array<string,mixed> $row
     */
    private function shouldMarkMissing(array $row): bool
    {
        if ($this->findExistingRelative($row) !== null) {
            return false;
        }
        if ($this->findPcapForCall((string) ($row['sip_call_id'] ?? '')) !== null) {
            return false; // pcap present but convert failed; keep pending for retry
        }
        $id = (int) ($row['id'] ?? 0);
        if ($id <= 0) {
            return false;
        }
        // Prefer end_at when present; else created_at-ish via queue age handled by attempts.
        if (!empty($row['end_at'])) {
            try {
                $end = new \DateTimeImmutable((string) $row['end_at'], new \DateTimeZone('UTC'));
                return $end < new \DateTimeImmutable('-5 minutes', new \DateTimeZone('UTC'));
            } catch (\Throwable) {
            }
        }
        $st = $this->pdo->prepare(
            "SELECT 1 FROM cdrs WHERE id = ? AND recording_status = 'pending'
             AND end_at IS NOT NULL AND end_at < (UTC_TIMESTAMP() - INTERVAL 5 MINUTE) LIMIT 1"
        );
        $st->execute([$id]);
        return (bool) $st->fetchColumn();
    }

    private function bumpLinkAttempt(int $cdrId, int $attempts, ?string $err = null): void
    {
        $attempts = max(0, $attempts) + 1;
        // Short early retries (WAV often lands in seconds), then back off.
        $delaySec = match (true) {
            $attempts <= 2 => 10,
            $attempts <= 5 => 30,
            $attempts <= 10 => 120,
            $attempts <= 20 => 300,
            default => 900,
        };
        if ($attempts >= 48) { // ~few hours of retries → give up
            try {
                $this->pdo->prepare("UPDATE cdrs SET recording_status = 'missing' WHERE id = ? AND recording_status = 'pending'")
                    ->execute([$cdrId]);
            } catch (\Throwable) {
            }
            $this->dequeueLink($cdrId);
            return;
        }
        try {
            $this->pdo->prepare(
                'UPDATE recording_link_queue
                 SET attempts = ?, next_try_at = DATE_ADD(UTC_TIMESTAMP(3), INTERVAL ? SECOND), last_error = ?
                 WHERE cdr_id = ?'
            )->execute([$attempts, $delaySec, $err, $cdrId]);
        } catch (\Throwable) {
        }
    }

    private function ensureLinkQueue(): void
    {
        if (self::$linkQueueReady) {
            return;
        }
        try {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS recording_link_queue (
                    cdr_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
                    attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                    next_try_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                    last_error VARCHAR(190) NULL,
                    created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                    KEY ix_rec_link_next (next_try_at, attempts)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        } catch (\Throwable) {
        }
        self::$linkQueueReady = true;
    }

    /** @param array<string,mixed> $row */
    public function attachCdrRow(array $row): bool
    {
        $cdrId = (int) ($row['id'] ?? 0);
        $customerId = (int) ($row['customer_id'] ?? 0);
        if ($cdrId <= 0 || $customerId <= 0) {
            return false;
        }
        $exists = $this->pdo->prepare('SELECT id FROM recordings WHERE cdr_id = ? LIMIT 1');
        $exists->execute([$cdrId]);
        if ($exists->fetchColumn()) {
            $this->pdo->prepare("UPDATE cdrs SET recording_status = 'available' WHERE id = ? AND recording_status = 'pending'")
                ->execute([$cdrId]);
            $this->dequeueLink($cdrId);
            return true;
        }

        $relative = $this->findExistingRelative($row);
        if ($relative === null) {
            return false;
        }
        $days = 30;
        try {
            $raw = (new \Ownswitch\Services\Settings\SettingsService($this->pdo))->get('recording_retention_days', '7');
            if (is_numeric($raw) && (int) $raw > 0) {
                $days = (int) $raw;
            }
        } catch (\Throwable) {
            $days = 30;
        }
        $reseller = isset($row['reseller_id']) && $row['reseller_id'] !== null ? (int) $row['reseller_id'] : null;
        $this->register($customerId, $reseller, $cdrId, $relative, (int) ($row['duration_actual'] ?? 0), $days);
        $this->pdo->prepare("UPDATE cdrs SET recording_status = 'available' WHERE id = ?")->execute([$cdrId]);
        $this->dequeueLink($cdrId);
        return true;
    }

    /** Register a finished recording file (called by the media worker). */
    public function register(int $customerId, ?int $resellerId, ?int $cdrId, string $relativePath, int $durationSec, int $retentionDays): int
    {
        $abs = $this->resolvePath($relativePath);
        $hash = $abs ? hash_file('sha256', $abs) : null;
        $size = $abs ? (int) filesize($abs) : 0;
        return $this->repo->insert([
            'customer_id' => $customerId, 'reseller_id' => $resellerId, 'cdr_id' => $cdrId, 'file_path' => $relativePath,
            'sha256' => $hash ?: null, 'size_bytes' => $size, 'duration_sec' => $durationSec,
            'status' => $abs ? 'available' : 'missing', 'retention_until' => gmdate('Y-m-d', time() + $retentionDays * 86400),
        ]);
    }

    /**
     * Convert a matching rtpengine pcap into {uuid}.wav when no wav exists yet.
     * @param array<string,mixed> $row
     */
    public function ensureWavFromPcap(array $row): bool
    {
        if ($this->findExistingRelative($row) !== null) {
            return true;
        }
        $uuid = $this->cdrUuid($row);
        if ($uuid === null || $this->baseDir === null || $this->baseDir === '' || !is_dir($this->baseDir)) {
            return false;
        }
        $pcap = $this->findPcapForCall((string) ($row['sip_call_id'] ?? ''));
        if ($pcap === null) {
            return false;
        }
        $relative = $uuid . '.wav';
        $out = rtrim($this->baseDir, '\\/') . DIRECTORY_SEPARATOR . $relative;
        $converter = App::basePath('bin/pcap_to_wav.py');
        if (!is_file($converter)) {
            return false;
        }
        $tmp = $out . '.tmp.' . getmypid();
        $cmd = 'python3 ' . escapeshellarg($converter) . ' ' . escapeshellarg($pcap) . ' ' . escapeshellarg($tmp) . ' 2>/dev/null';
        $rc = 1;
        @exec($cmd, $output, $rc);
        if ($rc !== 0 || !is_file($tmp) || filesize($tmp) < 44) {
            @unlink($tmp);
            return false;
        }
        if (!@rename($tmp, $out)) {
            @unlink($tmp);
            return false;
        }
        @chmod($out, 0660);
        // Raw pcap/metadata are only needed until the WAV exists — free disk immediately.
        $this->deleteSpoolForCall((string) ($row['sip_call_id'] ?? ''));
        return is_file($out);
    }

    /**
     * @param array<string,mixed> $row
     */
    private function findExistingRelative(array $row): ?string
    {
        foreach ($this->candidateRelativePaths($row) as $rel) {
            if ($this->resolvePath($rel) !== null) {
                return $rel;
            }
        }
        return null;
    }

    /**
     * @param array<string,mixed> $row
     * @return list<string>
     */
    private function candidateRelativePaths(array $row): array
    {
        $out = [];
        $uuid = $this->cdrUuid($row);
        if ($uuid !== null) {
            $out[] = $uuid . '.wav';
        }
        $callId = trim((string) ($row['sip_call_id'] ?? ''));
        if ($callId !== '') {
            $encoded = $this->encodeCallId($callId);
            foreach ([$callId, $encoded] as $stem) {
                if ($stem === '' || str_contains($stem, '/') || str_contains($stem, '\\') || str_contains($stem, "\0")) {
                    continue;
                }
                $out[] = $stem . '-mix.wav';
                $out[] = $stem . '.wav';
            }
        }
        return array_values(array_unique($out));
    }

    /** @param array<string,mixed> $row */
    private function cdrUuid(array $row): ?string
    {
        $uuid = trim((string) ($row['uuid'] ?? ''));
        if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $uuid)) {
            return $uuid;
        }
        $key = (string) ($row['external_cdr_key'] ?? '');
        $tail = str_contains($key, ':') ? substr($key, strrpos($key, ':') + 1) : $key;
        if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $tail)) {
            return $tail;
        }
        return null;
    }

    private function encodeCallId(string $callId): string
    {
        // rtpengine percent-encodes '@' in spool filenames.
        return str_replace('@', '%40', $callId);
    }

    private function findPcapForCall(string $callId): ?string
    {
        $callId = trim($callId);
        if ($callId === '' || $this->spoolDir === null || $this->spoolDir === '') {
            return null;
        }
        $spool = realpath($this->spoolDir);
        if ($spool === false || !is_dir($spool)) {
            return null;
        }
        $pcaps = $spool . DIRECTORY_SEPARATOR . 'pcaps';
        if (!is_dir($pcaps)) {
            return null;
        }
        $encoded = $this->encodeCallId($callId);
        $prefix = explode('@', $callId, 2)[0];
        $patterns = [
            $pcaps . DIRECTORY_SEPARATOR . $encoded . '*.pcap',
            $pcaps . DIRECTORY_SEPARATOR . $prefix . '*.pcap',
        ];
        $best = null;
        $bestSize = 0;
        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $path) {
                $real = realpath($path);
                if ($real === false || !is_file($real) || !str_starts_with($real, $pcaps . DIRECTORY_SEPARATOR)) {
                    continue;
                }
                $size = (int) filesize($real);
                if ($size > $bestSize) {
                    $best = $real;
                    $bestSize = $size;
                }
            }
        }
        // Empty/header-only pcaps are useless.
        return ($best !== null && $bestSize >= 64) ? $best : null;
    }
}
