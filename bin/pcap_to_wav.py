#!/usr/bin/env python3
"""Convert an rtpengine eth-format RTP pcap (G.711 PCMU/PCMA) into a mixed WAV.

Both RTP directions are mixed onto one timeline using pcap capture timestamps
so agent/customer audio stays in conversational order (not naively jammed from t=0).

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


def _parse_rtp_packets(pcap_path: str) -> dict[int, list[tuple[float, int, bytes]]]:
    """Return {ssrc: [(wall_sec, seq, pcm16_bytes), ...]} for G.711 streams."""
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

        streams: dict[int, list[tuple[float, int, bytes]]] = defaultdict(list)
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
            seq = struct.unpack_from(">H", rtp, 2)[0]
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
                streams[ssrc].append((wall, seq, pcm))
        return streams


def _mix_timeline(streams: dict[int, list[tuple[float, int, bytes]]]) -> bytes:
    """Place the two busiest SSRCs on a shared wall-clock timeline and sum them."""
    ranked = sorted(streams.items(), key=lambda kv: len(kv[1]), reverse=True)
    ranked = [(ssrc, pkts) for ssrc, pkts in ranked if pkts][:2]
    if not ranked:
        return b""

    t0 = min(pkts[0][0] for _, pkts in ranked)
    # Estimate end from last packet + its frame duration.
    end_sample = 0
    placed: list[tuple[int, bytes]] = []  # (start_sample, pcm)
    for _, pkts in ranked:
        # Stable conversational order: wall time first, seq as tie-breaker.
        ordered = sorted(pkts, key=lambda p: (p[0], p[1]))
        for wall, _seq, pcm in ordered:
            start = int(round((wall - t0) * SAMPLE_RATE))
            if start < 0:
                start = 0
            placed.append((start, pcm))
            end_sample = max(end_sample, start + (len(pcm) // 2))

    if end_sample <= 0:
        return b""

    # Mix into int32 accumulator then clamp to int16.
    acc = [0] * end_sample
    for start, pcm in placed:
        n = len(pcm) // 2
        for i in range(n):
            pos = start + i
            if pos >= end_sample:
                break
            acc[pos] += struct.unpack_from("<h", pcm, i * 2)[0]

    out = bytearray(end_sample * 2)
    for i, sample in enumerate(acc):
        # Average overlapping talk (2 legs) to avoid harsh clipping on double-talk.
        # Single-talk stays near full level because the other side is ~0.
        if sample > 32767 or sample < -32768:
            sample = sample // 2
        sample = max(-32768, min(32767, sample))
        struct.pack_into("<h", out, i * 2, sample)
    return bytes(out)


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
    _write_wav(wav_path, mixed)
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
