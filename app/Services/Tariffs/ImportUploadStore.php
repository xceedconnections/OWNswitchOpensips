<?php

declare(strict_types=1);

namespace Ownswitch\Services\Tariffs;

use Ownswitch\Support\SpreadsheetReader;
use RuntimeException;

/** Persist uploaded spreadsheet for multi-step map → preview → commit. */
final class ImportUploadStore
{
    public static function dir(): string
    {
        $dir = \Ownswitch\App::basePath('storage/imports');
        if ($dir === '/storage/imports' || $dir === 'storage/imports') {
            $dir = sys_get_temp_dir() . '/ownswitch-imports';
        }
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create import storage.');
        }
        return $dir;
    }

    /** @return array{token:string,headers:list<string>,sample:list<list<string>>,row_count:int} */
    public static function storeUpload(array $file): array
    {
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new RuntimeException('File is larger than the server upload limit. Split the CSV or raise the upload size.');
        }
        if ($err !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Upload failed.');
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        $name = strtolower((string) ($file['name'] ?? ''));
        if ($tmp === '' || !is_file($tmp)) {
            throw new RuntimeException('Upload failed.');
        }
        if (($file['size'] ?? 0) > 64_000_000) {
            throw new RuntimeException('File too large (max 64 MB).');
        }

        $token = bin2hex(random_bytes(16));
        $dir = self::dir();
        // Large CSV/TSV stays on disk and is streamed. Embedding 200k+ rows in JSON
        // blows the 256MB PHP workers on Validate.
        if (str_ends_with($name, '.csv') || str_ends_with($name, '.txt') || str_ends_with($name, '.tsv')) {
            $dest = $dir . '/' . $token . '.csv';
            if (!@move_uploaded_file($tmp, $dest) && !@copy($tmp, $dest)) {
                throw new RuntimeException('Could not store the uploaded file.');
            }
            @chmod($dest, 0640);
            $info = SpreadsheetReader::inspectCsv($dest);
            if ($info['error'] !== null) {
                @unlink($dest);
                throw new RuntimeException($info['error']);
            }
            $meta = [
                'format' => 'csv',
                'file' => basename($dest),
                'headers' => $info['headers'],
                'row_count' => $info['row_count'],
                'sample' => $info['sample'],
                'header_is_data' => $info['header_is_data'],
                'created' => time(),
            ];
            file_put_contents($dir . '/' . $token . '.json', json_encode($meta, JSON_THROW_ON_ERROR));
            return [
                'token' => $token,
                'headers' => $info['headers'],
                'sample' => $info['sample'],
                'row_count' => $info['row_count'],
            ];
        }

        $parsed = SpreadsheetReader::fromUpload($file);
        if ($parsed['error']) {
            throw new RuntimeException($parsed['error']);
        }
        $path = $dir . '/' . $token . '.json';
        $payload = [
            'format' => 'rows',
            'headers' => $parsed['headers'],
            'rows' => $parsed['rows'],
            'created' => time(),
        ];
        file_put_contents($path, json_encode($payload, JSON_THROW_ON_ERROR));
        return [
            'token' => $token,
            'headers' => $parsed['headers'],
            'sample' => array_slice($parsed['rows'], 0, 5),
            'row_count' => count($parsed['rows']),
        ];
    }

    /** @return array{headers:list<string>,rows:list<list<string>>} */
    public static function load(string $token): array
    {
        $headers = self::headers($token);
        $rows = [];
        foreach (self::iterate($token) as $row) {
            $rows[] = $row;
        }
        return ['headers' => $headers, 'rows' => $rows];
    }

    /** @return list<string> */
    public static function headers(string $token): array
    {
        $meta = self::describe($token);
        if ($meta['format'] === 'csv' || $meta['format'] === 'rows') {
            return $meta['headers'];
        }
        return self::legacyHeaders($meta['path']);
    }

    public static function rowCount(string $token): int
    {
        $meta = self::describe($token);
        if (isset($meta['row_count'])) {
            return (int) $meta['row_count'];
        }
        return 0;
    }

    /** @return list<list<string>> */
    public static function sample(string $token, int $limit = 5): array
    {
        $meta = self::describe($token);
        if (isset($meta['sample']) && is_array($meta['sample'])) {
            return array_slice($meta['sample'], 0, $limit);
        }
        $out = [];
        foreach (self::iterate($token) as $row) {
            $out[] = $row;
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /**
     * One data row at a time. Does not json_decode a 200k-row payload.
     *
     * @return \Generator<int,list<string>>
     */
    public static function iterate(string $token): \Generator
    {
        $meta = self::describe($token);
        if ($meta['format'] === 'csv') {
            yield from SpreadsheetReader::iterateCsv($meta['path'], !empty($meta['header_is_data']));
            return;
        }
        if ($meta['format'] === 'rows') {
            foreach ($meta['rows'] as $row) {
                if (is_array($row)) {
                    yield array_map(static fn ($c) => trim((string) $c), $row);
                }
            }
            return;
        }
        yield from self::iterateLegacyJsonRows($meta['path']);
    }

    /**
     * @return array{format:string,path:string,headers?:list<string>,rows?:list<list<string>>,row_count?:int,sample?:list<list<string>>,header_is_data?:bool}
     */
    private static function describe(string $token): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            throw new RuntimeException('Invalid import token.');
        }
        $path = self::dir() . '/' . $token . '.json';
        if (!is_file($path)) {
            throw new RuntimeException('Import expired — upload the file again.');
        }
        $head = (string) file_get_contents($path, false, null, 0, 64);
        if (str_starts_with($head, '{"format":"csv"')) {
            $data = json_decode((string) file_get_contents($path), true);
            if (!is_array($data) || !isset($data['headers'], $data['file'])) {
                throw new RuntimeException('Corrupt import payload.');
            }
            $csv = self::dir() . '/' . basename((string) $data['file']);
            if (!is_file($csv)) {
                throw new RuntimeException('Import expired — upload the file again.');
            }
            return [
                'format' => 'csv',
                'path' => $csv,
                'headers' => $data['headers'],
                'row_count' => (int) ($data['row_count'] ?? 0),
                'sample' => is_array($data['sample'] ?? null) ? $data['sample'] : [],
                'header_is_data' => !empty($data['header_is_data']),
            ];
        }
        // Small embedded spreadsheets (xlsx) include "rows". Large legacy tariff
        // JSON also has "rows" but must be streamed — only fully decode modest files.
        $size = filesize($path) ?: 0;
        if ($size > 0 && $size <= 1_500_000 && str_contains($head, '"rows"')) {
            $data = json_decode((string) file_get_contents($path), true);
            if (!is_array($data) || !isset($data['headers'], $data['rows']) || !is_array($data['rows'])) {
                throw new RuntimeException('Corrupt import payload.');
            }
            return [
                'format' => 'rows',
                'path' => $path,
                'headers' => $data['headers'],
                'rows' => $data['rows'],
                'row_count' => count($data['rows']),
                'sample' => array_slice($data['rows'], 0, 5),
            ];
        }
        return ['format' => 'legacy-json', 'path' => $path];
    }

    /** @return list<string> */
    private static function legacyHeaders(string $path): array
    {
        $chunk = (string) file_get_contents($path, false, null, 0, 8192);
        if (preg_match('/"headers"\s*:\s*(\[[^\]]*\])/', $chunk, $m)) {
            $headers = json_decode($m[1], true);
            if (is_array($headers)) {
                return array_map(static fn ($h) => trim((string) $h), $headers);
            }
        }
        throw new RuntimeException('Corrupt import payload.');
    }

    /**
     * Stream {"headers":[...],"rows":[[...],...]} without building the full array.
     *
     * @return \Generator<int,list<string>>
     */
    private static function iterateLegacyJsonRows(string $path): \Generator
    {
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw new RuntimeException('Import expired — upload the file again.');
        }
        $buf = '';
        $started = false;
        try {
            while (true) {
                if (!$started) {
                    $buf .= (string) fread($fh, 65536);
                    $p = strpos($buf, '"rows"');
                    if ($p === false) {
                        if (feof($fh)) {
                            break;
                        }
                        if (strlen($buf) > 128) {
                            $buf = substr($buf, -32);
                        }
                        continue;
                    }
                    $b = strpos($buf, '[', $p);
                    if ($b === false) {
                        if (feof($fh)) {
                            break;
                        }
                        continue;
                    }
                    $buf = substr($buf, $b + 1);
                    $started = true;
                } elseif (!feof($fh)) {
                    $buf .= (string) fread($fh, 65536);
                }

                while (preg_match('/\[[^\[\]]*\]/', $buf, $m, PREG_OFFSET_CAPTURE)) {
                    $raw = $m[0][0];
                    $off = (int) $m[0][1];
                    $row = json_decode($raw, true);
                    if (is_array($row)) {
                        yield array_map(static fn ($cell) => trim((string) $cell), $row);
                    }
                    $buf = substr($buf, $off + strlen($raw));
                }
                if (feof($fh)) {
                    break;
                }
            }
        } finally {
            if (is_resource($fh)) {
                fclose($fh);
            }
        }
    }

    public static function forget(string $token): void
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token)) {
            $dir = self::dir();
            @unlink($dir . '/' . $token . '.json');
            @unlink($dir . '/' . $token . '.csv');
        }
    }
}
