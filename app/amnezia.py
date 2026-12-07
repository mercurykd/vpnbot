import sys
import zlib
import base64
import struct


def enc(s):
    # Формат AmneziaVPN: "vpn://" + base64url(qCompress(json)).
    # qCompress = 4 байта длины (big-endian) + обычный zlib-поток, base64url без паддинга.
    # Раньше это делал PyQt5 (тянул ~200 МБ зависимостей) — теперь только стандартная библиотека.
    raw = s.encode()
    compressed = struct.pack('>I', len(raw)) + zlib.compress(raw)
    print('vpn://' + base64.urlsafe_b64encode(compressed).decode('ascii').rstrip('='))


s = ''
for line in sys.stdin:
    s += line
s = s.strip()
enc(s)
