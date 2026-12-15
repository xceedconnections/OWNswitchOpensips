<?php

declare(strict_types=1);

namespace Ownswitch\Support;

/**
 * Parse CDR sip_trace text into UI-friendly facts (codec, delay notes, SIP frames).
 */
final class SipTracePresenter
{
    /**
     * @return array{
     *   codec:?string,
     *   codec_label:string,
     *   delay:array<string,string>,
     *   facts:list<array{label:string,value:string}>,
     *   frames:list<array{dir:string,start:string,body:string}>,
     *   raw:string,
     *   has_sdp:bool
     * }
     */
    public static function present(string $trace, ?string $codecHint = null): array
    {
        $raw = trim($trace);
        $codec = self::normalizeCodec($codecHint ?? '');
        $delay = [];
        $facts = [];
        $frames = [];
        $hasSdp = false;

        if ($raw !== '') {
            if ($codec === null) {
                $codec = self::codecFromAnnotation($raw) ?? self::codecFromSdp($raw);
            }
            $hasSdp = (bool) preg_match('/\bm=audio\b|\ba=rtpmap:/i', $raw);
            [$delay, $facts, $body] = self::splitAnnotations($raw);
            $frames = self::splitFrames($body);
        }

        $label = '—';
        if ($codec !== null && $codec !== '') {
            $friendly = SipCodecs::displayShort($codec);
            $label = $friendly !== '' ? $friendly : $codec;
        }

        // Softswitch names in every display surface (frames + raw Trace log fallback).
        $rawFriendly = self::friendlyCodecLines($raw);
        foreach ($frames as &$fr) {
            $fr['body'] = self::friendlyCodecLines((string) ($fr['body'] ?? ''));
            $fr['start'] = self::friendlyCodecLines((string) ($fr['start'] ?? ''));
        }
        unset($fr);

        // Annotation-only traces leave $frames empty; keep a log frame so UI does not
        // dump the untransformed CDR sip_trace (still "Codec: PCMU").
        if ($frames === [] && $rawFriendly !== '') {
            $frames[] = [
                'dir' => 'log',
                'start' => 'Trace log',
                'body' => $rawFriendly,
            ];
        }

        return [
            'codec' => $codec,
            'codec_label' => $label,
            'delay' => $delay,
            'facts' => $facts,
            'frames' => $frames,
            'raw' => $rawFriendly,
            'has_sdp' => $hasSdp,
        ];
    }

    /** Rewrite "Codec: PCMU" → "Codec: ulaw" (and PCMA→alaw, …) in trace text. */
    public static function friendlyCodecLines(string $text): string
    {
        if ($text === '' || !preg_match('/Codec\s*:/i', $text)) {
            return $text;
        }
        return preg_replace_callback(
            '/((?:^|\n)(\s*)Codec\s*:\s*)([^\r\n]+)/i',
            static function (array $m): string {
                $pretty = SipCodecs::displayShort($m[3]);
                return $m[1] . ($pretty !== '' ? $pretty : trim($m[3]));
            },
            $text
        ) ?? $text;
    }

    public static function normalizeCodec(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '' || strcasecmp($raw, 'null') === 0) {
            return null;
        }
        // SDP style: opus/48000/2 or PCMU/8000
        if (preg_match('/^([A-Za-z0-9\-\.\+]+)/', $raw, $m)) {
            $raw = $m[1];
        }
        $list = SipCodecs::normalizeList($raw);
        if ($list !== []) {
            return $list[0];
        }
        return strtoupper($raw);
    }

    private static function codecFromAnnotation(string $trace): ?string
    {
        if (preg_match('/(?:^|\n)\s*Codec\s*:\s*([^\r\n]+)/i', $trace, $m)) {
            return self::normalizeCodec($m[1]);
        }
        return null;
    }

    /** Prefer first payload type on m=audio, else first non-DTMF rtpmap. */
    public static function codecFromSdp(string $blob): ?string
    {
        $map = [];
        if (preg_match_all('/a=rtpmap:(\d+)\s+([^\s\/\r\n]+)/i', $blob, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $row) {
                $map[(int) $row[1]] = (string) $row[2];
            }
        }
        if ($map === []) {
            return null;
        }
        if (preg_match('/m=audio\s+\d+\s+\S+\s+([0-9]+(?:\s+[0-9]+)*)/i', $blob, $mLine)) {
            foreach (preg_split('/\s+/', trim($mLine[1])) ?: [] as $pt) {
                if (!ctype_digit($pt)) {
                    continue;
                }
                $name = $map[(int) $pt] ?? null;
                if ($name === null) {
                    continue;
                }
                if (stripos($name, 'telephone-event') !== false) {
                    continue;
                }
                return self::normalizeCodec($name);
            }
        }
        foreach ($map as $name) {
            if (stripos($name, 'telephone-event') !== false) {
                continue;
            }
            return self::normalizeCodec($name);
        }
        return null;
    }

    /**
     * @return array{0:array<string,string>,1:list<array{label:string,value:string}>,2:string}
     */
    private static function splitAnnotations(string $raw): array
    {
        $delayKeys = [
            'Delay BYE' => 'delay_bye',
            'Delay MCD' => 'delay_mcd',
            'Hold added' => 'hold',
            'Delay applied' => 'applied',
            'Buy uses hold' => 'buy_hold',
            'Codec' => 'codec',
            'Vendor dial' => 'vendor_dial',
            'Hangup' => 'hangup',
        ];
        $delay = [];
        $facts = [];
        $rest = [];
        foreach (preg_split("/\r\n|\n|\r/", $raw) ?: [] as $line) {
            $trim = trim($line);
            if ($trim === '') {
                continue;
            }
            $matched = false;
            foreach ($delayKeys as $prefix => $key) {
                if (preg_match('/^' . preg_quote($prefix, '/') . '\s*:\s*(.+)$/i', $trim, $m)) {
                    $val = trim($m[1]);
                    if ($key === 'codec') {
                        $matched = true;
                        break;
                    }
                    $delay[$key] = $val;
                    $facts[] = ['label' => $prefix, 'value' => $val];
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                $rest[] = $line;
            }
        }
        return [$delay, $facts, implode("\n", $rest)];
    }

    /**
     * @return list<array{dir:string,start:string,body:string}>
     */
    private static function splitFrames(string $body): array
    {
        $body = trim($body);
        if ($body === '') {
            return [];
        }
        // Split on SIP request/response start lines
        $parts = preg_split(
            '/(?=^(?:(?:INVITE|ACK|BYE|CANCEL|OPTIONS|REGISTER|UPDATE|PRACK|INFO|NOTIFY|REFER|SUBSCRIBE|PUBLISH|MESSAGE)\s+|(?:SIP\/2\.0\s+\d{3})))/mi',
            $body
        ) ?: [];
        $frames = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $start = strtok($part, "\r\n") ?: '';
            $dir = 'msg';
            if (preg_match('/^SIP\/2\.0\s+(\d{3})/i', $start, $m)) {
                $code = (int) $m[1];
                $dir = $code >= 200 ? 'reply-final' : 'reply-provisional';
            } elseif (preg_match('/^(INVITE|BYE|ACK|CANCEL|OPTIONS)\b/i', $start, $m)) {
                $dir = strtoupper($m[1]) === 'INVITE' ? 'invite' : 'request';
            }
            $frames[] = [
                'dir' => $dir,
                'start' => mb_substr($start, 0, 160),
                'body' => $part,
            ];
        }
        // Single blob that is not SIP frames — keep as one "log" frame
        if ($frames === [] && $body !== '') {
            $frames[] = [
                'dir' => 'log',
                'start' => 'Trace log',
                'body' => $body,
            ];
        }
        return $frames;
    }
}
