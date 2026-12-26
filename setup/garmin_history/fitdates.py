"""Shift the dates inside a FIT file recorded by a watch whose clock was wrong or never set.

A watch without the time counts from when it was switched on: FIT calls it system time, any
date_time under 0x10000000, which readers show as 31 Dec 1989. Everything in the file is off by the
same amount, so one shift corrects it. Only the date bytes and the file's CRC change.
"""
from __future__ import annotations

import struct

FIT_EPOCH = 631065600  # 31 Dec 1989 00:00 UTC
SYSTEM_TIME_BELOW = 0x10000000
UINT32 = 0x86
INVALID = 0xFFFFFFFF
TIMESTAMP = 253  # in every message
# Other date_time fields: {global message: fields}. Not activity.local_timestamp, a local time.
DATES = {0: {4}, 18: {2}, 19: {2}, 101: {2}, 225: {6}, 312: {9}}

_CRC = [0x0000, 0xCC01, 0xD801, 0x1400, 0xF001, 0x3C00, 0x2800, 0xE401,
        0xA001, 0x6C00, 0x7800, 0xB401, 0x5000, 0x9C01, 0x8801, 0x4400]


class CannotShift(Exception):
    pass


def crc16(data: bytes) -> int:
    crc = 0
    for byte in data:
        for nibble in (byte & 0xF, byte >> 4):
            crc = (crc >> 4) ^ _CRC[crc & 0xF] ^ _CRC[nibble]
    return crc


def _dates(data: bytes):
    """Yields (offset, format, value) for each date, and (offset, None, header) for each compressed header."""
    size = data[0]
    end = size + struct.unpack_from("<I", data, 4)[0]
    if data[8:12] != b".FIT" or len(data) != end + 2:
        raise CannotShift("not one complete FIT file")
    at, layouts = size, {}
    while at < end:
        header = data[at]
        if header & 0x80:
            yield at, None, header
            local = (header >> 5) & 0x3
        else:
            local = header & 0xF
        at += 1
        if not header & 0x80 and header & 0x40:
            order = ">" if data[at + 1] else "<"
            message = struct.unpack_from(order + "H", data, at + 2)[0]
            count, at = data[at + 4], at + 5
            wanted, position, fields = DATES.get(message, set()) | {TIMESTAMP}, 0, []
            for _ in range(count):
                number, length, base = data[at:at + 3]
                if number in wanted and length == 4 and base == UINT32:
                    fields.append(position)
                position, at = position + length, at + 3
            if header & 0x20:
                count, at = data[at], at + 1
                for _ in range(count):
                    position, at = position + data[at + 1], at + 3
            layouts[local] = (order + "I", position, fields)
            continue
        if local not in layouts:
            raise CannotShift("data without a definition")
        form, length, fields = layouts[local]
        for position in fields:
            value = struct.unpack_from(form, data, at + position)[0]
            if value != INVALID:
                yield at + position, form, value
        at += length
    if at != end:
        raise CannotShift("messages don't end where the file does")


def shift(data: bytes, seconds: int) -> bytes:
    """The same file with all its dates moved by `seconds`. Refuses a file whose clock was set on the way."""
    found = list(_dates(data))
    values = [value for _, form, value in found if form]
    if not values:
        raise CannotShift("no dates")
    if len({value < SYSTEM_TIME_BELOW for value in values}) > 1:
        raise CannotShift("the clock was set during the recording")
    if not all(SYSTEM_TIME_BELOW <= value + seconds < INVALID for value in values):
        raise CannotShift("the new dates are out of range")
    out = bytearray(data)
    for at, form, value in found:
        if form:
            struct.pack_into(form, out, at, value + seconds)
        else:
            # A compressed header has the low 5 bits of the time
            out[at] = (value & 0xE0) | ((value + seconds) & 0x1F)
    struct.pack_into("<H", out, len(out) - 2, crc16(out[:-2]))
    return bytes(out)
