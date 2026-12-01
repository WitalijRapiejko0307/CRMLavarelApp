#!/usr/bin/env python3
"""
Читает геометрию бланков ТН-2 / ТТН-1 прямо из бинарного xls (BIFF8) и пишет
config/transport_geometry.php. В рантайме приложения xls не нужен.

Запуск (нужен пакет olefile):
    python3 scripts/build-transport-geometry.py tn-vert.xls ttn-vert.xls > config/transport_geometry.php
"""
import sys, struct
import olefile

# Ширина единицы колонки Excel/Google Sheets при печати/предпросмотре: 7 px (96 dpi) на единицу.
# Именно так её считает предпросмотр печати, с которым нужно совпадать (LibreOffice даёт 6,667 — не берём).
PX_PER_CHAR = 7
IN = 25.4


def parse(path):
    d = olefile.OleFileIO(path).openstream('Workbook').read()
    recs, p = [], 0
    while p + 4 <= len(d):
        t, l = struct.unpack('<HH', d[p:p + 4])
        recs.append((t, d[p + 4:p + 4 + l], p))
        p += 4 + l
    sheets = []
    for t, b, _ in recs:
        if t == 0x85:
            off = struct.unpack('<I', b[:4])[0]
            nl, fl = b[6], b[7]
            nm = b[8:8 + nl].decode('cp1251') if not fl & 1 else b[8:8 + 2 * nl].decode('utf-16le')
            sheets.append((nm, off))
    out = []
    for nm, off in sheets:
        q = off
        cols, rows, merged = {}, {}, []
        defrow, mar, wsbool, ps = 225, {}, 0, None
        maxr = maxc = 0
        first = True
        while q + 4 <= len(d):
            t, l = struct.unpack('<HH', d[q:q + 4])
            b = d[q + 4:q + 4 + l]
            q += 4 + l
            if t == 0x0A and not first:
                break
            first = False
            if t == 0x7D:
                c1, c2, w = struct.unpack('<HHH', b[:6])
                for c in range(c1, c2 + 1):
                    cols[c] = w
            elif t == 0x225:
                defrow = struct.unpack('<HH', b[:4])[1]
            elif t == 0x208:
                r, c1, c2, h = struct.unpack('<HHHH', b[:8])
                rows[r] = h & 0x7fff
            elif t == 0xE5:
                n = struct.unpack('<H', b[:2])[0]
                for i in range(n):
                    r1, r2, c1, c2 = struct.unpack('<HHHH', b[2 + 8 * i:10 + 8 * i])
                    merged.append((r1, c1, r2, c2))
                    maxr, maxc = max(maxr, r2), max(maxc, c2)
            elif t in (0x203, 0x27E, 0xFD, 0x204, 0x201):
                r, c = struct.unpack('<HH', b[:4])
                if t != 0x201:
                    maxr, maxc = max(maxr, r), max(maxc, c)
            elif t in (0x26, 0x27, 0x28, 0x29):
                mar[t] = struct.unpack('<d', b[:8])[0]
            elif t == 0x81:
                wsbool = struct.unpack('<H', b[:2])[0]
            elif t == 0xA1:
                ps = struct.unpack('<HHHHHHHH', b[:16])
        out.append(dict(name=nm, cols=cols, rows=rows, merged=merged, defrow=defrow, mar=mar,
                        fit=bool(wsbool & 0x100), scale=ps[1] if ps else 100, maxr=maxr, maxc=maxc))
    return out


def php(v, ind=0):
    pad = '    ' * ind
    if isinstance(v, dict):
        return '[\n' + ''.join(f"{pad}    {php(k)} => {php(x, ind + 1)},\n" for k, x in v.items()) + pad + ']'
    if isinstance(v, (list, tuple)):
        if all(isinstance(x, (int, float)) for x in v):
            return '[' + ', '.join(php(x) for x in v) + ']'
        return '[\n' + ''.join(f"{pad}    {php(x, ind + 1)},\n" for x in v) + pad + ']'
    if isinstance(v, bool):
        return 'true' if v else 'false'
    if isinstance(v, float):
        return repr(round(v, 3))
    if isinstance(v, int):
        return str(v)
    return "'" + str(v).replace("'", "\\'") + "'"


def sheet_cfg(s):
    ncols, nrows = s['maxc'] + 1, s['maxr'] + 1
    col_px = []
    for c in range(ncols):
        w = s['cols'].get(c, 8 * 256 + 0)
        col_px.append(round(w / 256 * PX_PER_CHAR, 3))
    row_pt = [round(s['rows'].get(r, s['defrow']) / 20, 2) for r in range(nrows)]
    m = s['mar']
    return dict(
        margins_mm=[round(m[0x26] * IN, 2), round(m[0x27] * IN, 2), round(m[0x28] * IN, 2), round(m[0x29] * IN, 2)],
        fit_to_page=s['fit'], scale_pct=s['scale'], col_px=col_px, row_pt=row_pt,
    )


def main():
    tn, ttn = parse(sys.argv[1]), parse(sys.argv[2])
    cfg = {
        'tn':  {'main': sheet_cfg(tn[0]), 'appendix': sheet_cfg(tn[1])},
        'ttn': {'main': sheet_cfg(ttn[0]), 'appendix': sheet_cfg(ttn[1])},
    }
    print('<?php\n\n// СГЕНЕРИРОВАНО scripts/build-transport-geometry.py из tn-vert.xls / ttn-vert.xls. Не править вручную.\n')
    print('return ' + php(cfg) + ';')


main()
