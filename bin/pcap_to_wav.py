#!/usr/bin/env python3
"""Convert an rtpengine eth-format RTP pcap (G.711 PCMU/PCMA) into a mixed WAV.

Usage:
  pcap_to_wav.py INPUT.pcap OUTPUT.wav

Exit 0 on success, 2 on empty/unsupported input, 1 on usage/IO errors.
"""
from __future__ import annotations

import warnings

warnings.filterwarnings("ignore", category=DeprecationWarning, module="audioop")

import audioop  # noqa: E402  # stdlib G.711 codec (removed in 3.13+)
import struct
import sys
from collections import defaultdict


PCAP_MAGIC_LE = 0xA1B2C3D4
PCAP_MAGIC_BE = 0xD4C3B2A1
PCAP_NS_LE = 0xA1B23C4D


def _u16(b: bytes, off: int, le: bool) -> int:
    return struct.unpack_from("<H" if le else ">H", b, off)[0]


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


def _parse_rtp_packets(pcap_path: str) -> dict[int, list[tuple[int, bytes]]]:
    """Return {ssrc: [(seq, pcm16_bytes), ...]} for G.711 streams."""
    with open(pcap_path, "rb") as fh:
        hdr = fh.read(24)
        if len(hdr) < 24:
            raise ValueError("pcap too short")
        magic = struct.unpack_from("<I", hdr, 0)[0]
        if magic in (PCAP_MAGIC_LE, PCAP_NS_LE):
            le = True
        elif magic == PCAP_MAGIC_BE:
            le = False
        else:
            raise ValueError(f"unsupported pcap magic {magic:#x}")

        streams: dict[int, list[tuple[int, bytes]]] = defaultdict(list)
        while True:
            rec = fh.read(16)
            if len(rec) < 16:
                break
            incl = _u32(rec, 8, le)
            pkt = fh.read(incl)
            if len(pkt) < incl:
                break
            off = 0
            if incl < 14:
                continue
            ethertype = struct.unpack_from(">H", pkt, 12)[0]
            off = 14
            # 802.1Q VLAN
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
            proto = pkt[off + 9]
            if proto != 17:  # UDP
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
            version = b0 >> 6
            if version != 2:
                continue
            cc = b0 & 0x0F
            pt = rtp[1] & 0x7F
            seq = struct.unpack_from(">H", rtp, 2)[0]
            ssrc = struct.unpack_from(">I", rtp, 8)[0]
            hdr_len = 12 + cc * 4
            # skip one-byte padding extension bit lightly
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
                streams[ssrc].append((seq, pcm))
        return streams


def _order_stream(packets: list[tuple[int, bytes]]) -> bytes:
    packets = sorted(packets, key=lambda x: x[0])
    return b"".join(p for _, p in packets)


def _mix_pcm16(streams: list[bytes]) -> bytes:
    if not streams:
        return b""
    if len(streams) == 1:
        return streams[0]
    max_len = max(len(s) for s in streams)
    padded = [s + (b"\x00\x00" * ((max_len - len(s)) // 2)) for s in streams]
    n = len(padded)
    out = bytearray(max_len)
    for i in range(0, max_len, 2):
        total = 0
        for s in padded:
            total += struct.unpack_from("<h", s, i)[0]
        sample = max(-32768, min(32767, total // n))
        struct.pack_into("<h", out, i, sample)
    return bytes(out)


def _write_wav(path: str, pcm16: bytes, rate: int = 8000) -> None:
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
    pcm_streams = [_order_stream(pkts) for pkts in streams.values() if pkts]
    pcm_streams = [s for s in pcm_streams if s]
    if not pcm_streams:
        return 2
    # Prefer the two longest SSRCs (typical bidirectional audio)
    pcm_streams.sort(key=len, reverse=True)
    mixed = _mix_pcm16(pcm_streams[:2])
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
