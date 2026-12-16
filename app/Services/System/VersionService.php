<?php

declare(strict_types=1);

namespace Ownswitch\Services\System;

use Ownswitch\App;

/**
 * Current install vs GitHub main (xceedconnections/OWNswitchOpensips).
 */
final class VersionService
{
    private const HELPER = '/usr/local/sbin/ownswitch-update';
    private const REPO = 'xceedconnections/OWNswitchOpensips';
    private const SRC = '/opt/ownswitch-src';
    private const CURRENT = '/opt/ownswitch/current';
    private const REFRESH = '/opt/ownswitch-src/deploy/refresh-ui.sh';

    /**
     * Short installed SHA for chrome (sidebar footer). Prefer release symlink — no GitHub call.
     */
    public function installedShort(): string
    {
        static $cached = null;
        if (is_string($cached)) {
            return $cached;
        }
        $link = @readlink(self::CURRENT);
        if (is_string($link) && preg_match('/-([0-9a-f]{7,40})$/i', basename($link), $m)) {
            return $cached = strtolower(substr($m[1], 0, 7));
        }
        $cur = $this->localHead();
        return $cached = (string) ($cur['short'] ?? '');
    }

    /** @return array{ok:bool,current_sha:string,current_short:string,current_date:string,remote_sha:string,remote_short:string,remote_date:string,remote_message:string,update_available:bool,detail:string,helper:bool,can_update:bool,update_running:bool,last_update_ok:?bool,last_update_detail:string} */
    public function status(): array
    {
        $cur = $this->localHead();
        $remote = $this->githubHead();
        $update = false;
        if ($cur['sha'] !== '' && $remote['sha'] !== '' && !$this->sameCommit($cur['sha'], $remote['sha'])) {
            $update = true;
        }
        $can = $this->canUpdate();
        $last = $this->lastUpdateResult();
        return [
            'ok' => $cur['sha'] !== '' || $remote['sha'] !== '',
            'current_sha' => $cur['sha'],
            'current_short' => $cur['short'],
            'current_date' => $cur['date'],
            'remote_sha' => $remote['sha'],
            'remote_short' => $remote['short'],
            'remote_date' => $remote['date'],
            'remote_message' => $remote['message'],
            'update_available' => $update,
            'detail' => $remote['error'] !== '' ? $remote['error'] : ($cur['sha'] === '' ? 'Local git SHA not found' : 'ok'),
            'helper' => $can,
            'can_update' => $can,
            'repo' => self::REPO,
            'branch' => 'main',
            'update_running' => $last['running'],
            'last_update_ok' => $last['ok'],
            'last_update_detail' => $last['detail'],
        ];
    }

    /** @return array{ok:bool,detail:string} */
    public function updateNow(): array
    {
        $cmd = $this->updateCommand();
        if ($cmd === null) {
            return [
                'ok' => false,
                'detail' => 'Update helper not installed. As root run once: '
                    . 'sudo bash /opt/ownswitch-src/deploy/install-update-helper.sh '
                    . 'then click Update now again.',
            ];
        }
        // Run detached: refresh-ui reloads PHP-FPM, which kills a synchronous portal request.
        $log = '/var/lib/ownswitch/storage/update.log';
        $lock = '/var/lib/ownswitch/storage/update.lock';
        @mkdir(dirname($log), 0770, true);
        if (is_file($lock)) {
            $age = time() - (int) @filemtime($lock);
            if ($age >= 0 && $age < 180) {
                return [
                    'ok' => true,
                    'detail' => 'An update is already running. Wait about a minute, then click Check again.',
                ];
            }
            @unlink($lock);
        }
        @file_put_contents($lock, (string) time());
        @file_put_contents($log, '[' . gmdate('c') . "] starting update\n");
        $full = 'nohup sudo -n ' . $cmd
            . ' >> ' . escapeshellarg($log) . ' 2>&1'
            . ' ; rc=$?; echo "[done rc=$rc]" >> ' . escapeshellarg($log)
            . ' ; rm -f ' . escapeshellarg($lock)
            . ' >/dev/null 2>&1 &';
        $out = [];
        $code = 0;
        exec($full, $out, $code);
        // Background launch should return immediately (shell &).
        if ($code !== 0) {
            @unlink($lock);
            $text = trim(implode("\n", $out));
            if (str_contains(strtolower($text), 'password is required')) {
                $text = 'The portal user is not allowed to update without a password. '
                    . 'On the server, as root, run: sudo bash /opt/ownswitch-src/deploy/install-update-helper.sh';
            }
            return ['ok' => false, 'detail' => $text !== '' ? $text : 'Could not start update'];
        }
        return [
            'ok' => true,
            'detail' => 'Update started in the background. Wait 1–2 minutes, then click Check again.',
        ];
    }

    public function canUpdate(): bool
    {
        return $this->updateCommand() !== null;
    }

    /** @return array{running:bool,ok:?bool,detail:string} */
    private function lastUpdateResult(): array
    {
        $log = '/var/lib/ownswitch/storage/update.log';
        $lock = '/var/lib/ownswitch/storage/update.lock';
        if (is_file($lock)) {
            $age = time() - (int) @filemtime($lock);
            if ($age >= 0 && $age < 300) {
                return ['running' => true, 'ok' => null, 'detail' => 'Update is running…'];
            }
        }
        if (!is_file($log) || !is_readable($log)) {
            return ['running' => false, 'ok' => null, 'detail' => ''];
        }
        $raw = @file_get_contents($log);
        if (!is_string($raw) || $raw === '') {
            return ['running' => false, 'ok' => null, 'detail' => ''];
        }
        $lines = preg_split('/\R/', trim($raw)) ?: [];
        $done = null;
        foreach (array_reverse($lines) as $line) {
            if (preg_match('/\[done rc=(\-?\d+)\]/', $line, $m)) {
                $done = (int) $m[1];
                break;
            }
        }
        if ($done === null) {
            return ['running' => false, 'ok' => null, 'detail' => ''];
        }
        if ($done === 0) {
            return ['running' => false, 'ok' => true, 'detail' => 'Last update finished successfully.'];
        }
        $snip = '';
        foreach (array_reverse($lines) as $line) {
            $t = trim($line);
            if ($t === '' || str_starts_with($t, '[done ') || str_starts_with($t, '[20')) {
                continue;
            }
            if (stripos($t, 'fatal') !== false || stripos($t, 'failed') !== false || stripos($t, 'error') !== false) {
                $snip = $t;
                break;
            }
        }
        if ($snip === '') {
            $snip = 'Update exited with code ' . $done;
        }
        return ['running' => false, 'ok' => false, 'detail' => $snip];
    }

    /** Shell fragment after `sudo -n` (already escaped), or null. */
    private function updateCommand(): ?string
    {
        // A readable refresh-ui.sh is not enough. The PHP user has no sudo
        // password, so the command is offered only when sudoers says NOPASSWD.
        if ($this->passwordless(self::HELPER)) {
            return escapeshellarg(self::HELPER);
        }
        $bash = is_file('/usr/bin/bash') ? '/usr/bin/bash' : '/bin/bash';
        if (is_file(self::REFRESH) && $this->passwordless($bash, [self::REFRESH])) {
            return escapeshellarg($bash) . ' ' . escapeshellarg(self::REFRESH);
        }
        return null;
    }

    /** @param list<string> $args */
    private function passwordless(string $bin, array $args = []): bool
    {
        if ($bin === '' || !is_file($bin)) {
            return false;
        }
        $cmd = 'sudo -n -l ' . escapeshellarg($bin);
        foreach ($args as $arg) {
            $cmd .= ' ' . escapeshellarg($arg);
        }
        $out = [];
        $code = 1;
        exec($cmd . ' >/dev/null 2>&1', $out, $code);
        return $code === 0;
    }

    private function sameCommit(string $a, string $b): bool
    {
        $a = strtolower(trim($a));
        $b = strtolower(trim($b));
        if ($a === '' || $b === '') {
            return false;
        }
        if (hash_equals($a, $b)) {
            return true;
        }
        $len = min(strlen($a), strlen($b));
        if ($len < 7) {
            return false;
        }
        return hash_equals(substr($a, 0, $len), substr($b, 0, $len));
    }

    /** @return array{sha:string,short:string,date:string} */
    private function localHead(): array
    {
        $sha = '';
        $date = '';
        // Prefer the live release symlink (what nginx/PHP actually serves).
        // Src HEAD can move during a failed/partial update and hide "Update available".
        $link = @readlink(self::CURRENT);
        if (is_string($link) && preg_match('/-([0-9a-f]{7,40})$/i', basename($link), $m)) {
            $sha = strtolower($m[1]);
            if (is_dir(self::SRC . '/.git') && preg_match('/^[0-9a-f]{7,40}$/', $sha)) {
                $dout = [];
                exec(
                    'git -C ' . escapeshellarg(self::SRC)
                    . ' show -s --format=%ci ' . escapeshellarg($sha) . ' 2>/dev/null',
                    $dout
                );
                $date = trim($dout[0] ?? '');
            }
        }
        if ($sha === '' && is_dir(self::SRC . '/.git')) {
            $out = [];
            $code = 0;
            exec('git -C ' . escapeshellarg(self::SRC) . ' rev-parse HEAD 2>/dev/null', $out, $code);
            if ($code === 0 && isset($out[0]) && preg_match('/^[0-9a-f]{7,40}$/i', trim($out[0]))) {
                $sha = strtolower(trim($out[0]));
                $dout = [];
                exec('git -C ' . escapeshellarg(self::SRC) . ' show -s --format=%ci HEAD 2>/dev/null', $dout);
                $date = trim($dout[0] ?? '');
            }
        }
        return [
            'sha' => $sha,
            'short' => $sha !== '' ? substr($sha, 0, 7) : '',
            'date' => $date,
        ];
    }

    /** @return array{sha:string,short:string,date:string,message:string,error:string} */
    private function githubHead(): array
    {
        $api = $this->githubApiHead();
        if ($api['sha'] !== '') {
            return $api;
        }
        // Private repos return GitHub API 404 without a token. Fall back to the
        // last-fetched origin/main ref in /opt/ownswitch-src (updated by refresh-ui).
        $local = $this->originMainHead();
        if ($local['sha'] !== '') {
            // Do not surface API 404 as a blocking warning when origin/main is available.
            $local['error'] = '';
            return $local;
        }
        return $api['error'] !== ''
            ? $api
            : ['sha' => '', 'short' => '', 'date' => '', 'message' => '', 'error' => 'Could not read GitHub main'];
    }

    /** @return array{sha:string,short:string,date:string,message:string,error:string} */
    private function githubApiHead(): array
    {
        $url = 'https://api.github.com/repos/' . self::REPO . '/commits/main';
        $headers = "Accept: application/vnd.github+json\r\nUser-Agent: Ownswitch-Portal\r\n";
        $token = trim((string) App::config('app.github_token', ''));
        if ($token !== '') {
            $headers .= 'Authorization: Bearer ' . $token . "\r\n";
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => $headers,
                'timeout' => 8,
                'ignore_errors' => true,
            ],
        ]);
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false || $raw === '') {
            return ['sha' => '', 'short' => '', 'date' => '', 'message' => '', 'error' => 'Could not reach GitHub API'];
        }
        $j = json_decode($raw, true);
        if (!is_array($j) || empty($j['sha'])) {
            $msg = is_array($j) ? trim((string) ($j['message'] ?? '')) : '';
            if ($msg === 'Not Found' || str_contains(strtolower($msg), 'not found')) {
                return [
                    'sha' => '',
                    'short' => '',
                    'date' => '',
                    'message' => '',
                    'error' => 'GitHub API 404 (private repo needs GITHUB_TOKEN in ownswitch.env)',
                ];
            }
            return ['sha' => '', 'short' => '', 'date' => '', 'message' => '', 'error' => 'Unexpected GitHub response'];
        }
        $sha = strtolower((string) $j['sha']);
        $msg = trim((string) ($j['commit']['message'] ?? ''));
        if (($nl = strpos($msg, "\n")) !== false) {
            $msg = substr($msg, 0, $nl);
        }
        return [
            'sha' => $sha,
            'short' => substr($sha, 0, 7),
            'date' => (string) ($j['commit']['committer']['date'] ?? ''),
            'message' => mb_substr($msg, 0, 160),
            'error' => '',
        ];
    }

    /** @return array{sha:string,short:string,date:string,message:string,error:string} */
    private function originMainHead(): array
    {
        if (!is_dir(self::SRC . '/.git')) {
            return ['sha' => '', 'short' => '', 'date' => '', 'message' => '', 'error' => ''];
        }
        $out = [];
        $code = 1;
        exec('git -C ' . escapeshellarg(self::SRC) . ' rev-parse origin/main 2>/dev/null', $out, $code);
        if ($code !== 0 || !isset($out[0]) || !preg_match('/^[0-9a-f]{7,40}$/i', trim($out[0]))) {
            return ['sha' => '', 'short' => '', 'date' => '', 'message' => '', 'error' => ''];
        }
        $sha = strtolower(trim($out[0]));
        $dout = [];
        exec('git -C ' . escapeshellarg(self::SRC) . ' show -s --format=%ci origin/main 2>/dev/null', $dout);
        $mout = [];
        exec('git -C ' . escapeshellarg(self::SRC) . ' show -s --format=%s origin/main 2>/dev/null', $mout);
        return [
            'sha' => $sha,
            'short' => substr($sha, 0, 7),
            'date' => trim($dout[0] ?? ''),
            'message' => mb_substr(trim($mout[0] ?? ''), 0, 160),
            'error' => '',
        ];
    }
}
