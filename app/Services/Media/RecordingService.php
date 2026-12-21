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

    public function __construct(private PDO $pdo, private ?string $baseDir = null, private ?string $spoolDir = null)
    {
        $this->baseDir ??= (string) App::config('app.recordings_dir', '');
        $this->spoolDir ??= (string) App::config('app.rtpengine_spool_dir', '/var/spool/rtpengine');
        $this->repo = new BaseRepository($pdo, 'recordings',
            ['cdr_id', 'reseller_id', 'customer_id', 'file_path', 'sha256', 'duration_sec', 'size_bytes', 'status', 'retention_until'],
            'owned', ['file_path'], ['id', 'created_at', 'duration_sec']);
        (new \Ownswitch\Services\Cdr\CdrIdentityService($pdo))->ensureColumns();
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
            $where .= ' AND (sa.username LIKE ? OR c.sip_username LIKE ? OR c.src LIKE ? OR c.dst_normalized LIKE ? OR c.dst_raw LIKE ? OR CAST(r.cdr_id AS CHAR) LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like, $like);
        }
        $join = 'FROM recordings r
                LEFT JOIN cdrs c ON c.id = r.cdr_id
                LEFT JOIN sip_accounts sa ON sa.id = c.sip_account_id';
        $cnt = $this->pdo->prepare("SELECT COUNT(*) {$join} WHERE {$where}");
        $cnt->execute($params);
        $total = (int) $cnt->fetchColumn();
        $sql = "SELECT r.*, c.src, c.dst_normalized, COALESCE(NULLIF(sa.username, ''), NULLIF(c.sip_username, '')) AS sip_username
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
            // Drop any legacy link-queue row so nothing remains to sync.
            try {
                $this->pdo->prepare('DELETE FROM recording_link_queue WHERE cdr_id = ?')->execute([$cdrId]);
            } catch (\Throwable) {
            }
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
     * Recordings-menu refresh: drain pending/missing rows in `recordings`, then pick up
     * untracked WAV/pcap files. Never scans `cdrs` for recording_status.
     */
    public function refreshRecordingsMenu(int $limit = 150): int
    {
        $limit = max(1, min(500, $limit));
        $n = 0;
        if ($this->hasPendingRecordingWork()) {
            $n += $this->syncPendingRecordings($limit);
        }
        $n += $this->discoverFromDisk($limit);
        return $n;
    }

    /** Cheap: true only when the Recordings table still has work. */
    public function hasPendingRecordingWork(): bool
    {
        try {
            $st = $this->pdo->query(
                "SELECT 1 FROM recordings WHERE status IN ('pending','missing') LIMIT 1"
            );
            return (bool) ($st && $st->fetchColumn());
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Scan Recordings rows (not CDRs) for pending/missing and promote when WAV lands.
     */
    public function syncPendingRecordings(int $limit = 50): int
    {
        $limit = max(1, min(200, $limit));
        try {
            $st = $this->pdo->query(
                "SELECT id, cdr_id, file_path, customer_id, reseller_id, duration_sec, created_at, status
                 FROM recordings
                 WHERE status IN ('pending','missing')
                 ORDER BY id ASC
                 LIMIT {$limit}"
            );
        } catch (\Throwable) {
            return 0;
        }
        $done = 0;
        foreach ($st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : [] as $rec) {
            $recId = (int) ($rec['id'] ?? 0);
            $cdrId = (int) ($rec['cdr_id'] ?? 0);
            if ($recId <= 0 || $cdrId <= 0) {
                continue;
            }
            $cdr = $this->lookupCdrById($cdrId);
            if ($cdr === null) {
                // CDR gone — drop the Recordings log so sync stays empty.
                $this->pdo->prepare('DELETE FROM recording_access_logs WHERE recording_id = ?')->execute([$recId]);
                $this->pdo->prepare('DELETE FROM recordings WHERE id = ?')->execute([$recId]);
                continue;
            }
            if (strtolower(trim((string) ($cdr['recording_status'] ?? ''))) === 'deleted') {
                $this->deleteRecordingFiles((string) ($rec['file_path'] ?? ''));
                $this->pdo->prepare('DELETE FROM recording_access_logs WHERE recording_id = ?')->execute([$recId]);
                $this->pdo->prepare('DELETE FROM recordings WHERE id = ?')->execute([$recId]);
                continue;
            }
            $payload = [
                'id' => $cdrId,
                'uuid' => (string) ($cdr['uuid'] ?? ''),
                'external_cdr_key' => (string) ($cdr['external_cdr_key'] ?? ''),
                'sip_call_id' => (string) ($cdr['sip_call_id'] ?? ''),
                'customer_id' => (int) ($cdr['customer_id'] ?? $rec['customer_id'] ?? 0),
                'reseller_id' => $cdr['reseller_id'] ?? $rec['reseller_id'] ?? null,
                'duration_actual' => (int) ($cdr['duration_actual'] ?? $rec['duration_sec'] ?? 0),
            ];
            try {
                $this->ensureWavFromPcap($payload);
                if ($this->promoteRecordingRow($recId, $payload)) {
                    $done++;
                    continue;
                }
                // Age out stuck pending → missing (still listed on Recordings; no CDR scan).
                $created = (string) ($rec['created_at'] ?? '');
                if ($created !== '' && strtolower((string) ($rec['status'] ?? '')) === 'pending') {
                    try {
                        $at = new \DateTimeImmutable($created, new \DateTimeZone('UTC'));
                        if ($at < new \DateTimeImmutable('-10 minutes', new \DateTimeZone('UTC'))) {
                            $this->pdo->prepare("UPDATE recordings SET status = 'missing' WHERE id = ? AND status = 'pending'")
                                ->execute([$recId]);
                        }
                    } catch (\Throwable) {
                    }
                }
            } catch (\Throwable $e) {
                error_log('[ownswitch] recording sync pending: ' . $e->getMessage());
            }
        }
        return $done;
    }

    /**
     * Create a Recordings-menu log row when a call used media=record (ingest path).
     * Status starts pending until WAV is found — no CDR pending table scan.
     *
     * @param array<string,mixed> $row CDR fields: id, uuid, external_cdr_key, sip_call_id, customer_id, reseller_id, duration_actual
     */
    public function enqueuePendingLog(array $row): void
    {
        $cdrId = (int) ($row['id'] ?? 0);
        $customerId = (int) ($row['customer_id'] ?? 0);
        if ($cdrId <= 0 || $customerId <= 0) {
            return;
        }
        if ($this->recordingForCdrExists($cdrId)) {
            // Already logged — try promote if WAV ready.
            $this->ensureWavFromPcap($row);
            $this->attachCdrRow($row);
            return;
        }
        $this->ensureWavFromPcap($row);
        if ($this->attachCdrRow($row)) {
            return;
        }
        $uuid = $this->cdrUuid($row);
        $path = $uuid !== null ? ($uuid . '.wav') : ('pending-' . $cdrId . '.wav');
        $reseller = isset($row['reseller_id']) && $row['reseller_id'] !== null ? (int) $row['reseller_id'] : null;
        try {
            $this->repo->insert([
                'customer_id' => $customerId,
                'reseller_id' => $reseller,
                'cdr_id' => $cdrId,
                'file_path' => $path,
                'sha256' => null,
                'size_bytes' => 0,
                'duration_sec' => (int) ($row['duration_actual'] ?? 0),
                'status' => 'pending',
                'retention_until' => gmdate('Y-m-d', time() + $this->retentionDays() * 86400),
            ]);
        } catch (\Throwable $e) {
            error_log('[ownswitch] recording enqueue pending: ' . $e->getMessage());
        }
    }

    /**
     * Discover WAV/pcap files on disk and register them into the Recordings menu.
     * Point-lookups CDR by uuid / Call-ID only — never scans cdrs for recording_status.
     */
    public function discoverFromDisk(int $maxFiles = 200): int
    {
        $maxFiles = max(1, min(500, $maxFiles));
        $n = $this->discoverWavFiles($maxFiles);
        $n += $this->discoverPcapsAndConvert(min(50, $maxFiles));
        return $n;
    }

    /** @deprecated Prefer refreshRecordingsMenu. */
    public function syncPending(int $limit = 100): int
    {
        return $this->refreshRecordingsMenu($limit);
    }

    /** @deprecated Prefer refreshRecordingsMenu. */
    public function processLinkQueue(int $limit = 40): int
    {
        return $this->refreshRecordingsMenu($limit);
    }

    /** @deprecated Prefer hasPendingRecordingWork. */
    public function hasLinkWork(): bool
    {
        return $this->hasPendingRecordingWork();
    }

    /** @deprecated */
    public function enqueueLink(int $cdrId): void
    {
    }

    /** @deprecated */
    public function dequeueLink(int $cdrId): void
    {
    }

    /** @deprecated Prefer refreshRecordingsMenu. */
    public function tryLinkCdr(int $cdrId): bool
    {
        return false;
    }

    /**
     * Point-lookup for SIP Trace: recording row for one CDR (no table scan).
     * @return array{id:int,status:string}|null
     */
    public function findMetaForCdr(int $cdrId): ?array
    {
        $cdrId = (int) $cdrId;
        if ($cdrId <= 0) {
            return null;
        }
        $st = $this->pdo->prepare('SELECT id, status FROM recordings WHERE cdr_id = ? LIMIT 1');
        $st->execute([$cdrId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        return ['id' => (int) $row['id'], 'status' => (string) ($row['status'] ?? '')];
    }

    /** Register untracked *.wav under the recordings directory. */
    private function discoverWavFiles(int $maxFiles): int
    {
        if ($this->baseDir === null || $this->baseDir === '' || !is_dir($this->baseDir)) {
            return 0;
        }
        $base = realpath($this->baseDir);
        if ($base === false) {
            return 0;
        }
        $files = glob($base . DIRECTORY_SEPARATOR . '*.wav') ?: [];
        if ($files === []) {
            return 0;
        }
        // Newest first so recent record sessions show up first.
        usort($files, static fn (string $a, string $b): int => (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0));
        $registered = 0;
        $seen = 0;
        foreach ($files as $abs) {
            if ($seen >= $maxFiles) {
                break;
            }
            $seen++;
            $real = realpath($abs);
            if ($real === false || !is_file($real) || filesize($real) < 44) {
                continue;
            }
            $relative = basename($real);
            if ($this->recordingPathExists($relative)) {
                continue;
            }
            $stem = pathinfo($relative, PATHINFO_FILENAME);
            $cdr = $this->lookupCdrForStem($stem);
            if ($cdr === null || (int) ($cdr['customer_id'] ?? 0) <= 0) {
                continue;
            }
            if (strtolower(trim((string) ($cdr['recording_status'] ?? ''))) === 'deleted') {
                continue; // user deleted from Recordings — do not re-sync
            }
            $cdrId = (int) $cdr['id'];
            if ($this->recordingForCdrExists($cdrId)) {
                $this->attachCdrRow([
                    'id' => $cdrId,
                    'uuid' => (string) ($cdr['uuid'] ?? ''),
                    'external_cdr_key' => (string) ($cdr['external_cdr_key'] ?? ''),
                    'sip_call_id' => (string) ($cdr['sip_call_id'] ?? ''),
                    'customer_id' => (int) $cdr['customer_id'],
                    'reseller_id' => $cdr['reseller_id'] ?? null,
                    'duration_actual' => (int) ($cdr['duration_actual'] ?? 0),
                ]);
                continue;
            }
            try {
                $this->attachCdrRow([
                    'id' => $cdrId,
                    'uuid' => (string) ($cdr['uuid'] ?? ''),
                    'external_cdr_key' => (string) ($cdr['external_cdr_key'] ?? ''),
                    'sip_call_id' => (string) ($cdr['sip_call_id'] ?? ''),
                    'customer_id' => (int) $cdr['customer_id'],
                    'reseller_id' => $cdr['reseller_id'] ?? null,
                    'duration_actual' => (int) ($cdr['duration_actual'] ?? 0),
                ]);
                // attach uses findExistingRelative — force-register if path is non-uuid stem
                if (!$this->recordingForCdrExists($cdrId) && !$this->recordingPathExists($relative)) {
                    $days = $this->retentionDays();
                    $reseller = isset($cdr['reseller_id']) && $cdr['reseller_id'] !== null ? (int) $cdr['reseller_id'] : null;
                    $this->register((int) $cdr['customer_id'], $reseller, $cdrId, $relative, (int) ($cdr['duration_actual'] ?? 0), $days);
                    $this->markCdrAvailable($cdrId);
                }
                if ($this->recordingForCdrExists($cdrId) || $this->recordingPathExists($relative)) {
                    $registered++;
                }
            } catch (\Throwable $e) {
                error_log('[ownswitch] recording discover wav: ' . $e->getMessage());
            }
        }
        return $registered;
    }

    /** Convert recent rtpengine pcaps → WAV and register (Call-ID point lookup only). */
    private function discoverPcapsAndConvert(int $maxFiles): int
    {
        if ($this->spoolDir === null || $this->spoolDir === '') {
            return 0;
        }
        $spool = realpath($this->spoolDir);
        if ($spool === false) {
            return 0;
        }
        $pcapsDir = $spool . DIRECTORY_SEPARATOR . 'pcaps';
        if (!is_dir($pcapsDir)) {
            return 0;
        }
        $files = glob($pcapsDir . DIRECTORY_SEPARATOR . '*.pcap') ?: [];
        if ($files === []) {
            return 0;
        }
        usort($files, static fn (string $a, string $b): int => (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0));
        $cutoff = time() - 3 * 86400;
        $registered = 0;
        $seen = 0;
        foreach ($files as $path) {
            if ($seen >= $maxFiles) {
                break;
            }
            $mtime = @filemtime($path) ?: 0;
            if ($mtime < $cutoff) {
                continue;
            }
            $seen++;
            $real = realpath($path);
            if ($real === false || !is_file($real) || filesize($real) < 64) {
                continue;
            }
            $callId = $this->callIdFromPcapName(basename($real));
            if ($callId === null) {
                continue;
            }
            $cdr = $this->lookupCdrByCallId($callId);
            if ($cdr === null || (int) ($cdr['customer_id'] ?? 0) <= 0) {
                continue;
            }
            if (strtolower(trim((string) ($cdr['recording_status'] ?? ''))) === 'deleted') {
                continue;
            }
            $cdrId = (int) $cdr['id'];
            if ($this->recordingForCdrExists($cdrId)) {
                $this->attachCdrRow([
                    'id' => $cdrId,
                    'uuid' => (string) ($cdr['uuid'] ?? ''),
                    'external_cdr_key' => (string) ($cdr['external_cdr_key'] ?? ''),
                    'sip_call_id' => (string) ($cdr['sip_call_id'] ?? $callId),
                    'customer_id' => (int) $cdr['customer_id'],
                    'reseller_id' => $cdr['reseller_id'] ?? null,
                    'duration_actual' => (int) ($cdr['duration_actual'] ?? 0),
                ]);
                continue;
            }
            $payload = [
                'id' => $cdrId,
                'uuid' => (string) ($cdr['uuid'] ?? ''),
                'external_cdr_key' => (string) ($cdr['external_cdr_key'] ?? ''),
                'sip_call_id' => (string) ($cdr['sip_call_id'] ?? $callId),
                'customer_id' => (int) $cdr['customer_id'],
                'reseller_id' => $cdr['reseller_id'] ?? null,
                'duration_actual' => (int) ($cdr['duration_actual'] ?? 0),
            ];
            try {
                $this->ensureWavFromPcap($payload);
                if ($this->attachCdrRow($payload)) {
                    $registered++;
                }
            } catch (\Throwable $e) {
                error_log('[ownswitch] recording discover pcap: ' . $e->getMessage());
            }
        }
        return $registered;
    }

    private function callIdFromPcapName(string $basename): ?string
    {
        $stem = preg_replace('/\.pcap$/i', '', $basename) ?? $basename;
        // rtpengine appends -<hex tag> (and sometimes -N). Strip that before matching Call-ID.
        $stem = preg_replace('/-[0-9a-fA-F]{6,}$/', '', $stem) ?? $stem;
        $stem = preg_replace('/-\d+$/', '', $stem) ?? $stem;
        $stem = trim($stem);
        if ($stem === '' || strlen($stem) < 8) {
            return null;
        }
        return str_replace('%40', '@', $stem);
    }

    /** @return array<string,mixed>|null */
    private function lookupCdrById(int $cdrId): ?array
    {
        if ($cdrId <= 0) {
            return null;
        }
        $st = $this->pdo->prepare(
            'SELECT id, uuid, external_cdr_key, sip_call_id, customer_id, reseller_id,
                    duration_actual, recording_status
             FROM cdrs WHERE id = ? LIMIT 1'
        );
        $st->execute([$cdrId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @return array<string,mixed>|null */
    private function lookupCdrForStem(string $stem): ?array
    {
        $stem = trim($stem);
        if ($stem === '') {
            return null;
        }
        // uuid.wav
        if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $stem)) {
            $st = $this->pdo->prepare(
                'SELECT id, uuid, external_cdr_key, sip_call_id, customer_id, reseller_id,
                        duration_actual, recording_status
                 FROM cdrs WHERE uuid = ? LIMIT 1'
            );
            $st->execute([$stem]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        }
        // callid.wav / callid-mix.wav
        $callStem = preg_replace('/-mix$/i', '', $stem) ?? $stem;
        $callId = str_replace('%40', '@', $callStem);
        return $this->lookupCdrByCallId($callId);
    }

    /** @return array<string,mixed>|null */
    private function lookupCdrByCallId(string $callId): ?array
    {
        $callId = trim($callId);
        if ($callId === '') {
            return null;
        }
        $st = $this->pdo->prepare(
            'SELECT id, uuid, external_cdr_key, sip_call_id, customer_id, reseller_id,
                    duration_actual, recording_status
             FROM cdrs WHERE sip_call_id = ? ORDER BY id DESC LIMIT 1'
        );
        $st->execute([$callId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function recordingPathExists(string $relative): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM recordings WHERE file_path = ? LIMIT 1');
        $st->execute([$relative]);
        return (bool) $st->fetchColumn();
    }

    private function recordingForCdrExists(int $cdrId): bool
    {
        if ($cdrId <= 0) {
            return false;
        }
        $st = $this->pdo->prepare('SELECT 1 FROM recordings WHERE cdr_id = ? LIMIT 1');
        $st->execute([$cdrId]);
        return (bool) $st->fetchColumn();
    }

    private function markCdrAvailable(int $cdrId): void
    {
        if ($cdrId <= 0) {
            return;
        }
        try {
            $this->pdo->prepare("UPDATE cdrs SET recording_status = 'available' WHERE id = ? AND recording_status = 'pending'")
                ->execute([$cdrId]);
        } catch (\Throwable) {
        }
    }

    private function retentionDays(): int
    {
        try {
            $raw = (new \Ownswitch\Services\Settings\SettingsService($this->pdo))->get('recording_retention_days', '7');
            if (is_numeric($raw) && (int) $raw > 0) {
                return (int) $raw;
            }
        } catch (\Throwable) {
        }
        return 30;
    }

    /** @param array<string,mixed> $row */
    public function attachCdrRow(array $row): bool
    {
        $cdrId = (int) ($row['id'] ?? 0);
        $customerId = (int) ($row['customer_id'] ?? 0);
        if ($cdrId <= 0 || $customerId <= 0) {
            return false;
        }
        $exists = $this->pdo->prepare('SELECT id, status FROM recordings WHERE cdr_id = ? LIMIT 1');
        $exists->execute([$cdrId]);
        $ex = $exists->fetch(PDO::FETCH_ASSOC);
        if ($ex) {
            $recId = (int) ($ex['id'] ?? 0);
            if (strtolower((string) ($ex['status'] ?? '')) === 'available') {
                $this->markCdrAvailable($cdrId);
                return true;
            }
            return $recId > 0 && $this->promoteRecordingRow($recId, $row);
        }

        $relative = $this->findExistingRelative($row);
        if ($relative === null) {
            return false;
        }
        $reseller = isset($row['reseller_id']) && $row['reseller_id'] !== null ? (int) $row['reseller_id'] : null;
        $this->register($customerId, $reseller, $cdrId, $relative, (int) ($row['duration_actual'] ?? 0), $this->retentionDays());
        $this->pdo->prepare("UPDATE cdrs SET recording_status = 'available' WHERE id = ?")->execute([$cdrId]);
        return true;
    }

    /** Promote a pending/missing Recordings row when the WAV is on disk. */
    private function promoteRecordingRow(int $recId, array $row): bool
    {
        $relative = $this->findExistingRelative($row);
        if ($relative === null) {
            return false;
        }
        $abs = $this->resolvePath($relative);
        if ($abs === null) {
            return false;
        }
        $hash = hash_file('sha256', $abs) ?: null;
        $size = (int) filesize($abs);
        $dur = (int) ($row['duration_actual'] ?? 0);
        $this->pdo->prepare(
            "UPDATE recordings
             SET file_path = ?, sha256 = ?, size_bytes = ?, duration_sec = IF(? > 0, ?, duration_sec),
                 status = 'available'
             WHERE id = ?"
        )->execute([$relative, $hash, $size, $dur, $dur, $recId]);
        $cdrId = (int) ($row['id'] ?? 0);
        if ($cdrId > 0) {
            $this->pdo->prepare("UPDATE cdrs SET recording_status = 'available' WHERE id = ?")->execute([$cdrId]);
        }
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
