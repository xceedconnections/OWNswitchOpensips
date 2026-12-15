<?php

declare(strict_types=1);

namespace Ownswitch\Services\System;

/**
 * Settings → Backup/Restore. Uses root helper for mysqldump / mysql restore.
 * Archives live in /var/lib/ownswitch/backups as ownswitch-backup-YYYYMMDD-HHMMSS.tar.gz
 */
final class BackupRestoreService
{
    private const BIN = '/usr/local/sbin/ownswitch-backup';
    private const DIR = '/var/lib/ownswitch/backups';

    /** @return array{ok:bool,detail:string,helper:bool,backup_dir:string,count:int} */
    public function status(): array
    {
        $helper = is_file(self::BIN);
        $list = $this->listBackups();
        if (!$helper) {
            return [
                'ok' => false,
                'detail' => 'Backup helper is not installed yet.',
                'helper' => false,
                'backup_dir' => self::DIR,
                'count' => count($list),
            ];
        }
        $res = SudoHelper::run(self::BIN, ['status']);
        return [
            'ok' => $res['ok'],
            'detail' => $res['detail'],
            'helper' => true,
            'backup_dir' => (string) ($res['fields']['backup_dir'] ?? self::DIR),
            'count' => count($list),
        ];
    }

    /**
     * @return list<array{file:string,path:string,bytes:int,mtime:int,label:string}>
     */
    public function listBackups(): array
    {
        $dir = self::DIR;
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        $dh = @opendir($dir);
        if ($dh === false) {
            return [];
        }
        while (($name = readdir($dh)) !== false) {
            if (!$this->isSafeName($name)) {
                continue;
            }
            $path = $dir . '/' . $name;
            if (!is_file($path)) {
                continue;
            }
            $mtime = (int) @filemtime($path);
            $out[] = [
                'file' => $name,
                'path' => $path,
                'bytes' => (int) @filesize($path),
                'mtime' => $mtime,
                'label' => $this->labelFromName($name, $mtime),
            ];
        }
        closedir($dh);
        usort($out, static fn ($a, $b) => ($b['mtime'] <=> $a['mtime']));
        return $out;
    }

    /** @return array{ok:bool,detail:string,file:?string} */
    public function create(): array
    {
        if (!is_file(self::BIN)) {
            return [
                'ok' => false,
                'detail' => 'Backup helper is not installed. As root run: sudo bash /opt/ownswitch-src/deploy/install-backup-helper.sh',
                'file' => null,
            ];
        }
        // Dumps can take minutes on large CDR tables.
        @set_time_limit(0);
        $res = SudoHelper::run(self::BIN, ['create']);
        $file = (string) ($res['fields']['file'] ?? '');
        return [
            'ok' => $res['ok'],
            'detail' => $res['detail'],
            'file' => $this->isSafeName($file) ? $file : null,
        ];
    }

    /** @return array{ok:bool,detail:string} */
    public function restore(string $file): array
    {
        if (!$this->isSafeName($file)) {
            return ['ok' => false, 'detail' => 'Invalid backup filename.'];
        }
        if (!is_file(self::BIN)) {
            return [
                'ok' => false,
                'detail' => 'Backup helper is not installed. As root run: sudo bash /opt/ownswitch-src/deploy/install-backup-helper.sh',
            ];
        }
        @set_time_limit(0);
        $res = SudoHelper::run(self::BIN, ['restore', $file]);
        return ['ok' => $res['ok'], 'detail' => $res['detail']];
    }

    /** @return array{ok:bool,detail:string} */
    public function delete(string $file): array
    {
        if (!$this->isSafeName($file)) {
            return ['ok' => false, 'detail' => 'Invalid backup filename.'];
        }
        $path = $this->absolutePath($file);
        if ($path === null || !is_file($path)) {
            return ['ok' => false, 'detail' => 'Backup not found: ' . $file];
        }
        // Portal owns /var/lib/ownswitch/backups — unlink directly when possible.
        if (@unlink($path)) {
            return ['ok' => true, 'detail' => 'Deleted ' . $file . '.'];
        }
        if (is_file(self::BIN)) {
            $res = SudoHelper::run(self::BIN, ['delete', $file]);
            return ['ok' => $res['ok'], 'detail' => $res['detail']];
        }
        return ['ok' => false, 'detail' => 'Could not delete backup file (permission denied).'];
    }

    /**
     * @param list<string> $files
     * @return array{ok:bool,detail:string,deleted:int}
     */
    public function deleteMany(array $files): array
    {
        $n = 0;
        $errors = [];
        foreach (array_values(array_unique($files)) as $file) {
            $file = trim((string) $file);
            if ($file === '') {
                continue;
            }
            $res = $this->delete($file);
            if ($res['ok']) {
                $n++;
            } else {
                $errors[] = $res['detail'];
            }
        }
        if ($n === 0) {
            return [
                'ok' => false,
                'detail' => $errors[0] ?? 'No backups were deleted.',
                'deleted' => 0,
            ];
        }
        $detail = 'Deleted ' . $n . ' backup' . ($n === 1 ? '' : 's') . '.';
        if ($errors !== []) {
            $detail .= ' Some failed: ' . $errors[0];
        }
        return ['ok' => true, 'detail' => $detail, 'deleted' => $n];
    }

    /**
     * Import an uploaded archive into the backup library (then restore separately).
     *
     * @return array{ok:bool,detail:string,file:?string}
     */
    public function importUpload(string $tmpPath, string $originalName): array
    {
        if (!is_uploaded_file($tmpPath) && !is_file($tmpPath)) {
            return ['ok' => false, 'detail' => 'Upload missing.', 'file' => null];
        }
        $base = basename($originalName);
        if (!$this->isSafeName($base)) {
            // Accept any .tar.gz upload and rename to a dated archive name.
            if (!preg_match('/\.tar\.gz$/i', $base)) {
                return ['ok' => false, 'detail' => 'Upload must be a .tar.gz backup archive.', 'file' => null];
            }
            $base = 'ownswitch-backup-' . gmdate('Ymd-His') . '.tar.gz';
        }
        if (!is_dir(self::DIR) && !@mkdir(self::DIR, 0750, true)) {
            // Helper create ensures dir; try status to create via sudo.
            if (is_file(self::BIN)) {
                SudoHelper::run(self::BIN, ['status']);
            }
        }
        if (!is_dir(self::DIR) || !is_writable(self::DIR)) {
            return [
                'ok' => false,
                'detail' => 'Backup directory is not writable. Install the backup helper first.',
                'file' => null,
            ];
        }
        $dest = self::DIR . '/' . $base;
        if (!@rename($tmpPath, $dest) && !@copy($tmpPath, $dest)) {
            return ['ok' => false, 'detail' => 'Could not store uploaded backup.', 'file' => null];
        }
        @chmod($dest, 0640);
        @unlink($tmpPath);
        return ['ok' => true, 'detail' => 'Uploaded as ' . $base, 'file' => $base];
    }

    public function absolutePath(string $file): ?string
    {
        if (!$this->isSafeName($file)) {
            return null;
        }
        $path = self::DIR . '/' . $file;
        $real = realpath($path);
        $dirReal = realpath(self::DIR);
        if ($real === false || $dirReal === false || !str_starts_with($real, $dirReal . DIRECTORY_SEPARATOR)) {
            return is_file($path) ? $path : null;
        }
        return $real;
    }

    public function isSafeName(string $name): bool
    {
        return (bool) preg_match('/^ownswitch-backup-\d{8}-\d{6}\.tar\.gz$/', $name);
    }

    private function labelFromName(string $name, int $mtime): string
    {
        if (preg_match('/^ownswitch-backup-(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})\.tar\.gz$/', $name, $m)) {
            return sprintf('%s-%s-%s %s:%s:%s UTC', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6]);
        }
        return $mtime > 0 ? gmdate('Y-m-d H:i:s', $mtime) . ' UTC' : $name;
    }
}
