"""Injeta EXIF/GPS/XMP/comentário nos JPEGs e monta um GIF animado de 2 quadros.
Uso: python3 mk.py <pasta-com-as-imagens-base>"""
import os
import struct
import sys

out = sys.argv[1] if len(sys.argv) > 1 else '.'
P = lambda n: os.path.join(out, n)


def entry(tag, typ, count, val):
    return struct.pack('<HHI', tag, typ, count) + val


def tiff_exif(orientation):
    make = b'TesteCam\x00'
    ifd0_off = 8
    ifd0_size = 2 + 3 * 12 + 4
    make_off = ifd0_off + ifd0_size
    gps_off = make_off + len(make)
    e = [entry(0x010F, 2, len(make), struct.pack('<I', make_off)),
         entry(0x0112, 3, 1, struct.pack('<HH', orientation, 0)),
         entry(0x8825, 4, 1, struct.pack('<I', gps_off))]
    ifd0 = struct.pack('<H', 3) + b''.join(e) + struct.pack('<I', 0)
    lat_off = gps_off + 2 + 2 * 12 + 4
    g = [entry(0x0001, 2, 2, b'S\x00\x00\x00'), entry(0x0002, 5, 3, struct.pack('<I', lat_off))]
    gpsifd = struct.pack('<H', 2) + b''.join(g) + struct.pack('<I', 0) + struct.pack('<IIIIII', 23, 1, 33, 1, 0, 1)
    return b'Exif\x00\x00' + b'II*\x00' + struct.pack('<I', 8) + ifd0 + make + gpsifd


def inject(src, dst, orientation):
    b = open(P(src), 'rb').read()
    assert b[:2] == b'\xff\xd8'
    app1 = tiff_exif(orientation)
    seg = b'\xff\xe1' + struct.pack('>H', len(app1) + 2) + app1
    xmp = b'http://ns.adobe.com/xap/1.0/\x00<x:xmpmeta xmlns:x="adobe:ns:meta/">GPS-XMP-SECRETO</x:xmpmeta>'
    seg2 = b'\xff\xe1' + struct.pack('>H', len(xmp) + 2) + xmp
    com = b'comentario-secreto'
    seg3 = b'\xff\xfe' + struct.pack('>H', len(com) + 2) + com
    open(P(dst), 'wb').write(b[:2] + seg + seg2 + seg3 + b[2:])


def parse_gif(p):
    b = open(P(p), 'rb').read()
    flags = b[10]
    gct = b''
    i = 13
    if flags & 0x80:
        n = 3 * (2 ** ((flags & 7) + 1))
        gct = b[13:13 + n]
        i = 13 + n
    while b[i] != 0x2C:
        i += 2
        while b[i] != 0:
            i += b[i] + 1
        i += 1
    desc = bytearray(b[i:i + 10])
    i += 10
    j = i + 1
    while b[j] != 0:
        j += b[j] + 1
    return b[:13], flags, gct, desc, b[i:j + 1]


inject('photo-base.jpg', 'photo-gps.jpg', 1)
inject('rotated-base.jpg', 'rotated-exif6.jpg', 6)

hdr, flags, _, _, _ = parse_gif('frame0.gif')
gif = bytearray(hdr[:10]) + bytes([flags & 0x70]) + hdr[11:13]
gif += b'\x21\xff\x0bNETSCAPE2.0\x03\x01\x00\x00\x00'
for f in ['frame0.gif', 'frame1.gif']:
    _, fl, gct, desc, data = parse_gif(f)
    gif += b'\x21\xf9\x04\x04\x32\x00\x00\x00'
    desc[9] = 0x80 | (fl & 7)
    gif += bytes(desc) + gct + data
gif += b'\x3b'
open(P('animated.gif'), 'wb').write(bytes(gif))
print('imagens de teste prontas em', out)
