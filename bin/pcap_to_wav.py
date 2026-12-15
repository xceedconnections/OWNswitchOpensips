#!/usr/bin/env python3
"""Convert an rtpengine eth-format RTP pcap (G.711 PCMU/PCMA) into a mixed WAV.

Each RTP direction is reconstructed on its own RTP-timestamp timeline (smooth
playout, no per-packet wall-clock jitter). The two legs are then offset using
the first packet capture time so customer/agent stay in conversational sync.

Usage:
  pcap_to_wav.py INPUT.pcap OUTPUT.wav

Exit 0 on success, 2 on empty/unsupported input, 1 on usage/IO errors.
"""
from __future__ import annotations

import warnings

warnings.filterwarnings("ignore", category=DeprecationWarning)

import audioop  # noqa: E402  # stdlib G.711 codec (removed in 3.13+)
import struct
import sys
from collections import defaultdict


PCAP_MAGIC_LE = 0xA1B2C3D4
PCAP_MAGIC_BE = 0xD4C3B2A1
PCAP_NS_LE = 0xA1B23C4D
SAMPLE_RATE = 8000


def _u32(b: bytes, off: int, le: bool) -> int:
    return struct.unpack_from("<I" if le else ">I", b, off)[0]


def _decode_payload(pt: int, payload: bytes) -> bytes | None:
    if not payload:
        return None
    try:
        if pt == 0:  # PCMU
            return audioop.ulaw2lin(payload, 2)
        if pt == 8:  # PCMA
            return audioop.alaw2lin(payload, 2)
    except audioop.error:
        return None
    return None


def _parse_rtp_packets(pcap_path: str) -> dict[int, list[tuple[float, int, int, bytes]]]:
    """Return {ssrc: [(wall_sec, seq, rtp_ts, pcm16_bytes), ...]} for G.711."""
    with open(pcap_path, "rb") as fh:
        hdr = fh.read(24)
        if len(hdr) < 24:
            raise ValueError("pcap too short")
        magic = struct.unpack_from("<I", hdr, 0)[0]
        if magic in (PCAP_MAGIC_LE, PCAP_NS_LE):
            le = True
            ns = magic == PCAP_NS_LE
        elif magic == PCAP_MAGIC_BE:
            le = False
            ns = False
        else:
            raise ValueError(f"unsupported pcap magic {magic:#x}")

        streams: dict[int, list[tuple[float, int, int, bytes]]] = defaultdict(list)
        while True:
            rec = fh.read(16)
            if len(rec) < 16:
                break
            ts_sec = _u32(rec, 0, le)
            ts_frac = _u32(rec, 4, le)
            incl = _u32(rec, 8, le)
            pkt = fh.read(incl)
            if len(pkt) < incl:
                break
            wall = float(ts_sec) + (ts_frac * 1e-9 if ns else ts_frac * 1e-6)
            if incl < 14:
                continue
            ethertype = struct.unpack_from(">H", pkt, 12)[0]
            off = 14
            if ethertype == 0x8100 and incl >= 18:
                ethertype = struct.unpack_from(">H", pkt, 16)[0]
                off = 18
            if ethertype != 0x0800:
                continue
            if incl < off + 20:
                continue
            ihl = (pkt[off] & 0x0F) * 4
            if ihl < 20 or incl < off + ihl + 8:
                continue
            if pkt[off + 9] != 17:  # UDP
                continue
            ip_off = off
            udp_off = ip_off + ihl
            udp_len = struct.unpack_from(">H", pkt, udp_off + 4)[0]
            rtp_off = udp_off + 8
            if udp_len < 8 or incl < rtp_off + 12:
                continue
            rtp = pkt[rtp_off : ip_off + ihl + udp_len]
            if len(rtp) < 12:
                continue
            b0 = rtp[0]
            if (b0 >> 6) != 2:
                continue
            cc = b0 & 0x0F
            pt = rtp[1] & 0x7F
            if pt not in (0, 8):
                continue
            seq = struct.unpack_from(">H", rtp, 2)[0]
            rtp_ts = struct.unpack_from(">I", rtp, 4)[0]
            ssrc = struct.unpack_from(">I", rtp, 8)[0]
            hdr_len = 12 + cc * 4
            if b0 & 0x10:  # extension
                if len(rtp) < hdr_len + 4:
                    continue
                ext_len = struct.unpack_from(">H", rtp, hdr_len + 2)[0]
                hdr_len += 4 + ext_len * 4
            if len(rtp) <= hdr_len:
                continue
            payload = rtp[hdr_len:]
            if b0 & 0x20 and payload:  # padding
                pad = payload[-1]
                if pad and pad < len(payload):
                    payload = payload[:-pad]
            pcm = _decode_payload(pt, payload)
            if pcm:
                streams[ssrc].append((wall, seq, rtp_ts, pcm))
        return streams


def _rtp_delta(ts: int, base: int) -> int:
    """Signed RTP timestamp delta in samples (G.711 clock = 8 kHz), unwrapped."""
    d = (ts - base) & 0xFFFFFFFF
    if d >= 0x80000000:
        return int(d - 0x100000000)
    return int(d)


def _seq_delta(seq: int, base: int) -> int:
    d = (seq - base) & 0xFFFF
    if d >= 0x8000:
        return int(d - 0x10000)
    return int(d)


def _playout_stream(pkts: list[tuple[float, int, int, bytes]]) -> tuple[float, bytearray]:
    """Rebuild one SSRC as continuous PCM.

    Prefer RTP timestamps; fall back to sequential frame playout when the
    timestamp map is nonsensical (avoids crackle from jittery wall-clock mix).
    """
    if not pkts:
        return 0.0, bytearray()
    first = min(pkts, key=lambda p: (p[0], p[1]))
    first_wall = first[0]
    wall_span = max(p[0] for p in pkts) - first_wall
    max_samples = max(SAMPLE_RATE * 5, int((wall_span + 2.0) * SAMPLE_RATE) + 1600)

    base_ts = first[2]
    ordered = sorted(pkts, key=lambda p: (_rtp_delta(p[2], base_ts), p[1]))
    placed: list[tuple[int, bytes]] = []
    end = 0
    for _wall, _seq, rtp_ts, pcm in ordered:
        start = _rtp_delta(rtp_ts, base_ts)
        if start < 0:
            start = 0
        if start > max_samples:
            continue
        n = len(pcm) // 2
        end = max(end, start + n)
        placed.append((start, pcm))

    # If RTP map exploded vs capture duration, stitch by sequence instead.
    if not placed or end > max_samples * 2:
        base_seq = first[1]
        frame = max((len(p[3]) // 2) for p in pkts) or 160
        ordered_seq = sorted(pkts, key=lambda p: _seq_delta(p[1], base_seq))
        placed = []
        end = 0
        cursor = 0
        last_seq = None
        for _wall, seq, _rts, pcm in ordered_seq:
            if last_seq is not None:
                gap = _seq_delta(seq, last_seq)
                if gap > 1:
                    cursor += (gap - 1) * frame
                elif gap <= 0:
                    continue  # retransmit / reorder already passed
            n = len(pcm) // 2
            placed.append((cursor, pcm))
            cursor += n
            end = cursor
            last_seq = seq

    if end <= 0 or not placed:
        return first_wall, bytearray()
    end = min(end, max_samples * 2)

    buf = bytearray(end * 2)
    filled = bytearray(end)
    for start, pcm in placed:
        n = len(pcm) // 2
        for i in range(n):
            pos = start + i
            if pos >= end:
                break
            if filled[pos]:
                continue
            buf[pos * 2 : pos * 2 + 2] = pcm[i * 2 : i * 2 + 2]
            filled[pos] = 1
    return first_wall, buf


def _mix_timeline(streams: dict[int, list[tuple[float, int, int, bytes]]]) -> bytes:
    """Two busiest G.711 SSRCs: RTP playout each, then wall-clock align + sum."""
    ranked = sorted(streams.items(), key=lambda kv: len(kv[1]), reverse=True)
    built: list[tuple[float, bytearray]] = []
    for _ssrc, pkts in ranked:
        if len(pkts) < 3:
            continue  # ignore stray/control blips
        wall, pcm = _playout_stream(pkts)
        if pcm:
            built.append((wall, pcm))
        if len(built) == 2:
            break
    if not built:
        return b""
    if len(built) == 1:
        return bytes(built[0][1])

    t0 = min(wall for wall, _ in built)
    ends = []
    pads = []
    for wall, pcm in built:
        pad = int(round((wall - t0) * SAMPLE_RATE))
        if pad < 0:
            pad = 0
        pads.append(pad)
        ends.append(pad + (len(pcm) // 2))
    total = max(ends)
    acc = [0] * total
    for (_wall, pcm), pad in zip(built, pads):
        n = len(pcm) // 2
        for i in range(n):
            pos = pad + i
            if pos >= total:
                break
            acc[pos] += struct.unpack_from("<h", pcm, i * 2)[0]

    out = bytearray(total * 2)
    for i, sample in enumerate(acc):
        # Soft saturation — keeps double-talk from hard-clip crackle.
        if sample > 32767:
            sample = 32767
        elif sample < -32768:
            sample = -32768
        struct.pack_into("<h", out, i * 2, sample)
    return bytes(out)


def _deglitch(pcm16: bytes) -> bytes:
    """Remove single-sample spikes that sound like crackle after RTP stitch/mix."""
    if len(pcm16) < 6:
        return pcm16
    n = len(pcm16) // 2
    samples = [struct.unpack_from("<h", pcm16, i * 2)[0] for i in range(n)]
    out = samples[:]
    # Threshold ~ high but below full-scale speech edges; 2-of-3 neighborhood.
    thr = 12000
    for i in range(1, n - 1):
        d0 = abs(samples[i] - samples[i - 1])
        d1 = abs(samples[i] - samples[i + 1])
        if d0 > thr and d1 > thr:
            out[i] = (samples[i - 1] + samples[i + 1]) // 2
    # Second pass for spike pairs.
    for i in range(1, n - 1):
        d0 = abs(out[i] - out[i - 1])
        d1 = abs(out[i] - out[i + 1])
        if d0 > thr and d1 > thr:
            out[i] = (out[i - 1] + out[i + 1]) // 2
    buf = bytearray(n * 2)
    for i, s in enumerate(out):
        struct.pack_into("<h", buf, i * 2, s)
    return bytes(buf)


def _write_wav(path: str, pcm16: bytes, rate: int = SAMPLE_RATE) -> None:
    data_size = len(pcm16)
    with open(path, "wb") as fh:
        fh.write(b"RIFF")
        fh.write(struct.pack("<I", 36 + data_size))
        fh.write(b"WAVEfmt ")
        fh.write(struct.pack("<IHHIIHH", 16, 1, 1, rate, rate * 2, 2, 16))
        fh.write(b"data")
        fh.write(struct.pack("<I", data_size))
        fh.write(pcm16)


def convert(pcap_path: str, wav_path: str) -> int:
    streams = _parse_rtp_packets(pcap_path)
    if not streams:
        return 2
    mixed = _mix_timeline(streams)
    if not mixed:
        return 2
    _write_wav(wav_path, _deglitch(mixed))
    return 0


def main(argv: list[str]) -> int:
    if len(argv) != 3:
        print("Usage: pcap_to_wav.py INPUT.pcap OUTPUT.wav", file=sys.stderr)
        return 1
    try:
        rc = convert(argv[1], argv[2])
    except Exception as exc:  # noqa: BLE001 - CLI boundary
        print(f"pcap_to_wav error: {exc}", file=sys.stderr)
        return 1
    if rc == 2:
        print("pcap_to_wav: no G.711 RTP audio found", file=sys.stderr)
    return rc


if __name__ == "__main__":
    raise SystemExit(main(sys.argv))
