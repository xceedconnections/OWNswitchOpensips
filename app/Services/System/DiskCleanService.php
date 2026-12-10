<?php

declare(strict_types=1);

namespace Ownswitch\Services\System;

final class DiskCleanService
{
    private const BIN = '/usr/local/sbin/ownswitch-disk-clean';

    /**
     * @return array{
     *   ok:bool,detail:string,helper:bool,
     *   root_used_h:string,root_avail_h:string,root_size_h:string,root_use_percent:string,
     *   journal_h:string,syslog_h:string,apt_h:string,releases_h:string,
     *   releases_count:string,current_release:string,estimate_h:string,estimate_bytes:string
     * }
     */
    public function status(): array
    {
        $res = SudoHelper::run(self::BIN, ['status']);
        $f = $res['fields'];
        return [
            'ok' => $res['ok'],
            'detail' => $res['detail'],
            'helper' => is_file(self::BIN),
            'root_used_h' => (string) ($f['root_used_h'] ?? '—'),
            'root_avail_h' => (string) ($f['root_avail_h'] ?? '—'),
            'root_size_h' => (string) ($f['root_size_h'] ?? '—'),
            'root_use_percent' => (string) ($f['root_use_percent'] ?? '—'),
            'journal_h' => (string) ($f['journal_h'] ?? '—'),
            'syslog_h' => (string) ($f['syslog_h'] ?? '—'),
            'apt_h' => (string) ($f['apt_h'] ?? '—'),
            'releases_h' => (string) ($f['releases_h'] ?? '—'),
            'releases_count' => (string) ($f['releases_count'] ?? '0'),
            'current_release' => (string) ($f['current_release'] ?? ''),
            'estimate_h' => (string) ($f['estimate_h'] ?? '—'),
            'estimate_bytes' => (string) ($f['estimate_bytes'] ?? '0'),
        ];
    }

    /** @return array{ok:bool,detail:string,freed_h:string} */
    public function clean(): array
    {
        $res = SudoHelper::run(self::BIN, ['clean']);
        $f = $res['fields'];
        return [
            'ok' => $res['ok'],
            'detail' => $res['detail'],
            'freed_h' => (string) ($f['freed_h'] ?? ''),
        ];
    }
}
