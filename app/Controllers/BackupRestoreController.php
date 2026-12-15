<?php

declare(strict_types=1);

namespace Ownswitch\Controllers;

use Ownswitch\Http\Request;
use Ownswitch\Http\Response;
use Ownswitch\Services\System\BackupRestoreService;

final class BackupRestoreController extends BaseController
{
    public function index(Request $r, array $p = []): Response
    {
        $svc = new BackupRestoreService();
        return $this->view('settings/backup', [
            'title' => 'Backup / Restore',
            'status' => $svc->status(),
            'backups' => $svc->listBackups(),
        ]);
    }

    public function create(Request $r, array $p = []): Response
    {
        $res = (new BackupRestoreService())->create();
        try {
            $this->audit($r, 'backup_create', 'system', null, null, [
                'ok' => $res['ok'],
                'file' => $res['file'],
            ]);
        } catch (\Throwable) {
        }
        return $this->redirect($r, '/settings/backup', $res['detail'], $res['ok'] ? 'success' : 'danger');
    }

    public function download(Request $r, array $p = []): Response
    {
        $file = trim((string) $r->query('file', ''));
        $svc = new BackupRestoreService();
        $path = $svc->absolutePath($file);
        if ($path === null || !is_file($path)) {
            return $this->redirect($r, '/settings/backup', 'Backup file not found.', 'danger');
        }
        $size = (int) filesize($path);
        return Response::stream(
            static function () use ($path): void {
                $fp = fopen($path, 'rb');
                if ($fp === false) {
                    return;
                }
                try {
                    while (!feof($fp)) {
                        $chunk = fread($fp, 1024 * 1024);
                        if ($chunk === false || $chunk === '') {
                            break;
                        }
                        echo $chunk;
                    }
                } finally {
                    fclose($fp);
                }
            },
            'application/gzip',
            [
                'Content-Disposition' => 'attachment; filename="' . basename($path) . '"',
                'Content-Length' => (string) $size,
                'Cache-Control' => 'no-store',
            ]
        );
    }

    public function restore(Request $r, array $p = []): Response
    {
        $file = trim((string) $r->input('file', ''));
        $confirm = strtoupper(trim((string) $r->input('confirm', '')));
        if ($confirm !== 'RESTORE') {
            return $this->redirect($r, '/settings/backup', 'Type RESTORE to confirm.', 'danger');
        }
        $res = (new BackupRestoreService())->restore($file);
        try {
            $this->audit($r, 'backup_restore', 'system', null, null, [
                'ok' => $res['ok'],
                'file' => $file,
            ]);
        } catch (\Throwable) {
        }
        return $this->redirect($r, '/settings/backup', $res['detail'], $res['ok'] ? 'warning' : 'danger');
    }

    public function delete(Request $r, array $p = []): Response
    {
        $svc = new BackupRestoreService();
        $raw = $r->input('files', null);
        if ($raw === null) {
            $raw = $r->input('ids', null);
        }
        $files = [];
        if (is_array($raw)) {
            foreach ($raw as $f) {
                if (is_string($f) || is_numeric($f)) {
                    $files[] = trim((string) $f);
                }
            }
        }
        $single = trim((string) $r->input('file', ''));
        if ($single !== '') {
            $files[] = $single;
        }
        $files = array_values(array_unique(array_filter($files, static fn (string $f): bool => $f !== '')));
        if ($files === []) {
            return $this->redirect($r, '/settings/backup', 'Select at least one backup to delete.', 'danger');
        }
        $res = count($files) === 1 ? $svc->delete($files[0]) : $svc->deleteMany($files);
        $deleted = count($files) === 1
            ? (!empty($res['ok']) ? 1 : 0)
            : (int) ($res['deleted'] ?? 0);
        try {
            $this->audit($r, 'backup_delete', 'system', null, null, [
                'ok' => $res['ok'],
                'files' => $files,
                'deleted' => $deleted,
            ]);
        } catch (\Throwable) {
        }
        return $this->redirect($r, '/settings/backup', $res['detail'], $res['ok'] ? 'success' : 'danger');
    }

    public function upload(Request $r, array $p = []): Response
    {
        $files = $_FILES['backup'] ?? null;
        if (!is_array($files) || (int) ($files['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return $this->redirect($r, '/settings/backup', 'Choose a .tar.gz backup to upload.', 'danger');
        }
        $tmp = (string) ($files['tmp_name'] ?? '');
        $name = (string) ($files['name'] ?? '');
        $res = (new BackupRestoreService())->importUpload($tmp, $name);
        try {
            $this->audit($r, 'backup_upload', 'system', null, null, [
                'ok' => $res['ok'],
                'file' => $res['file'],
            ]);
        } catch (\Throwable) {
        }
        return $this->redirect($r, '/settings/backup', $res['detail'], $res['ok'] ? 'success' : 'danger');
    }
}
