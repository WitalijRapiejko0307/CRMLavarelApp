#!/usr/bin/env python3
"""
Читает статический слой бланков ТН-2 / ТТН-1 (надписи, шрифты, выравнивание, границы ячеек)
прямо из бинарного xls (BIFF8) и пишет config/transport_forms.php.
Геометрия (ширины колонок/высоты строк) — отдельно, scripts/build-transport-geometry.py.

Запуск (нужен пакет olefile):
    python3 scripts/build-transport-forms.py tn-vert.xls ttn-vert.xls > config/transport_forms.php
"""
import sys, struct
import olefile


def records(d):
    p = 0
    while p + 4 <= len(d):
        t, l = struct.unpack('<HH', d[p:p + 4])
        yield t, d[p + 4:p + 4 + l]
        p += 4 + l


def read_sst(chunks):
    """chunks: [первый блок SST, CONTINUE, ...] -> список строк."""
    # склеиваем с учётом того, что в CONTINUE внутри строки первым байтом идёт флаг кодировки
    out = []
    ci, pos = 0, 8  # пропускаем total/unique в первом блоке
    cur = chunks[0]

    def need(n):
        nonlocal ci, pos, cur
        res = b''
        while n > 0:
            if pos >= len(cur):
                ci += 1
                cur = chunks[ci]
                pos = 0
                return res, True  # граница блока
            take = min(n, len(cur) - pos)
            res += cur[pos:pos + take]
            pos += take
            n -= take
        return res, False

    total = struct.unpack('<I', chunks[0][4:8])[0]
    for _ in range(total):
        if pos >= len(cur):
            ci += 1
            if ci >= len(chunks):
                break
            cur = chunks[ci]
            pos = 0
        cch, fl = struct.unpack('<HB', cur[pos:pos + 3])
        pos += 3
        runs = ext = 0
        if fl & 8:
            runs = struct.unpack('<H', cur[pos:pos + 2])[0]
            pos += 2
        if fl & 4:
            ext = struct.unpack('<I', cur[pos:pos + 4])[0]
            pos += 4
        wide = fl & 1
        s = ''
        left = cch
        while left > 0:
            if pos >= len(cur):
                ci += 1
                cur = chunks[ci]
                wide = cur[0] & 1
                pos = 1
            bpc = 2 if wide else 1
            n = min(left, (len(cur) - pos) // bpc)
            raw = cur[pos:pos + n * bpc]
            s += raw.decode('utf-16le') if wide else raw.decode('cp1251', 'replace')
            pos += n * bpc
            left -= n
        skip = runs * 4 + ext
        while skip > 0:
            if pos >= len(cur):
                ci += 1
                cur = chunks[ci]
                pos = 0
            take = min(skip, len(cur) - pos)
            pos += take
            skip -= take
        out.append(s)
    return out


def parse(path):
    d = olefile.OleFileIO(path).openstream('Workbook').read()
    recs = list(records(d))
    # глобальные записи
    fonts, xfs, sst_chunks, sheets = [], [], [], []
    in_sst = False
    for t, b in recs:
        if t == 0x31:
            h, opt, col, wt, esc, ul, fam, cs, _r = struct.unpack('<HHHHHBBBB', b[:14])
            nl, fl = b[14], b[15]
            nm = b[16:16 + nl].decode('cp1251') if not fl & 1 else b[16:16 + 2 * nl].decode('utf-16le')
            fonts.append(dict(pt=h / 20, bold=wt >= 700, italic=bool(opt & 2), underline=ul != 0, name=nm))
            if len(fonts) == 4:
                fonts.append(None)  # индекс 4 в BIFF не используется
        elif t == 0xE0:
            font, fmt, typ, al, rot, tp, ua = struct.unpack('<HHHBBBB', b[:10])
            bl = struct.unpack('<H', b[10:12])[0]
            xfs.append(dict(font=font, ha=al & 7, wrap=bool(al & 8), va=(al >> 4) & 7, rot=rot, indent=tp & 15,
                            l=bl & 15, r=(bl >> 4) & 15, t=(bl >> 8) & 15, b=(bl >> 12) & 15))
        elif t == 0xFC:
            sst_chunks = [b]
            in_sst = True
        elif t == 0x3C and in_sst:
            sst_chunks.append(b)
        elif t != 0x3C:
            in_sst = False
        if t == 0x85:
            off = struct.unpack('<I', b[:4])[0]
            nl, fl = b[6], b[7]
            nm = b[8:8 + nl].decode('cp1251') if not fl & 1 else b[8:8 + 2 * nl].decode('utf-16le')
            sheets.append((nm, off))
    sst = read_sst(sst_chunks) if sst_chunks else []

    out = []
    for nm, off in sheets:
        q = off
        cells, blanks, merged = {}, {}, []
        first = True
        while q + 4 <= len(d):
            t, l = struct.unpack('<HH', d[q:q + 4])
            b = d[q + 4:q + 4 + l]
            q += 4 + l
            if t == 0x0A and not first:
                break
            first = False
            if t == 0xFD:
                r, c, x, i = struct.unpack('<HHHI', b[:10])
                cells[(r, c)] = (sst[i], x)
            elif t == 0x203:
                r, c, x = struct.unpack('<HHH', b[:6])
                v = struct.unpack('<d', b[6:14])[0]
                cells[(r, c)] = (str(int(v)) if v == int(v) else str(v), x)
            elif t == 0x27E:
                r, c, x, rk = struct.unpack('<HHHI', b[:10])
                v = (rk >> 2) if rk & 2 else struct.unpack('<d', struct.pack('<Q', (rk & 0xFFFFFFFC) << 32))[0]
                if rk & 2:
                    v = struct.unpack('<i', struct.pack('<I', rk))[0] >> 2
                if rk & 1:
                    v /= 100
                cells[(r, c)] = (str(int(v)) if v == int(v) else str(v), x)
            elif t == 0x201:
                r, c, x = struct.unpack('<HHH', b[:6])
                blanks[(r, c)] = x
            elif t == 0xBE:
                r, c1 = struct.unpack('<HH', b[:4])
                c2 = struct.unpack('<H', b[-2:])[0]
                for k, c in enumerate(range(c1, c2 + 1)):
                    blanks[(r, c)] = struct.unpack('<H', b[4 + 2 * k:6 + 2 * k])[0]
            elif t == 0xE5:
                n = struct.unpack('<H', b[:2])[0]
                for i in range(n):
                    r1, r2, c1, c2 = struct.unpack('<HHHH', b[2 + 8 * i:10 + 8 * i])
                    merged.append((r1, c1, r2, c2))
        out.append(dict(name=nm, cells=cells, blanks=blanks, merged=merged))
    return fonts, xfs, out


def php(v, ind=0):
    pad = '    ' * ind
    if isinstance(v, dict):
        return '[\n' + ''.join(f"{pad}    {php(k)} => {php(x, ind + 1)},\n" for k, x in v.items()) + pad + ']'
    if isinstance(v, (list, tuple)):
        if all(not isinstance(x, (list, tuple, dict)) for x in v):
            return '[' + ', '.join(php(x) for x in v) + ']'
        return '[\n' + ''.join(f"{pad}    {php(x, ind + 1)},\n" for x in v) + pad + ']'
    if isinstance(v, bool):
        return 'true' if v else 'false'
    if isinstance(v, float):
        return repr(round(v, 2))
    if isinstance(v, int):
        return str(v)
    return "'" + str(v).replace('\\', '\\\\').replace("'", "\\'") + "'"


def sheet_cfg(fonts, xfs, s):
    merged = {(r1, c1): (r2, c2) for r1, c1, r2, c2 in s['merged']}
    cover = {}
    for (r1, c1), (r2, c2) in merged.items():
        for r in range(r1, r2 + 1):
            for c in range(c1, c2 + 1):
                cover[(r, c)] = (r1, c1)
    maxc = max([c for _, c in list(s['cells']) + list(s['blanks'])] + [c2 for _, _, _, c2 in s['merged']])
    occupied = {}
    for (r, c) in s['cells']:
        occupied.setdefault(r, []).append(c)
    texts = []
    for (r, c), (v, x) in sorted(s['cells'].items()):
        v = v.strip()
        if v == '':
            continue
        xf, f = xfs[x], fonts[xfs[x]['font']]
        r2, c2 = merged.get((r, c), (r, c))
        if (r, c) not in merged and not xf['wrap'] and xf['ha'] in (0, 1):
            nxt = [k for k in occupied[r] if k > c]
            c2 = (min(nxt) - 1) if nxt else maxc
        texts.append([r, c, r2, c2, v, f['pt'], int(f['bold']), int(f['italic']), int(f['underline']),
                      xf['ha'], xf['va'], int(xf['wrap']), xf['rot']])
    allx = dict(s['blanks'])
    for k, (v, x) in s['cells'].items():
        allx[k] = x
    h, v = set(), set()  # горизонтальные (линия y, колонка), вертикальные (линия x, строка)
    for (r, c), x in allx.items():
        xf = xfs[x]
        # внутри объединённой области границы ячеек не рисуются — только внешний контур
        r1, c1 = cover.get((r, c), (r, c))
        r2, c2 = merged.get((r1, c1), (r, c))
        if xf['t'] and r == r1:
            h.add((r, c))
        if xf['b'] and r == r2:
            h.add((r + 1, c))
        if xf['l'] and c == c1:
            v.add((c, r))
        if xf['r'] and c == c2:
            v.add((c + 1, r))

    def runs(items):
        res = []
        for line in sorted({a for a, _ in items}):
            ks = sorted(k for a, k in items if a == line)
            start = prev = ks[0]
            for k in ks[1:]:
                if k != prev + 1:
                    res.append([line, start, prev + 1])
                    start = k
                prev = k
            res.append([line, start, prev + 1])
        return res

    borders = dict(h=runs(h), v=runs(v))
    return dict(texts=texts, borders=borders)


def tn_main_overrides(cfg):
    """ТН, лицевой лист: «Товар к доставке принял» — подпись отдельной строкой, «по доверенности…» — второй строкой."""
    t = cfg['texts']
    drop = {(46, 49), (46, 78), (47, 22), (47, 66), (47, 88), (48, 22), (48, 88)}
    cfg['texts'] = [x for x in t if (x[0], x[1]) not in drop]
    cap = '(должность служащего (профессия рабочего), фамилия, инициалы, подпись)'
    cfg['texts'] += [
        [47, 22, 47, 99, cap, 8.0, 0, 1, 0, 2, 0, 0, 0],
        [48, 23, 48, 37, 'по доверенности', 10.0, 0, 0, 0, 1, 2, 0, 0],
        [48, 67, 48, 76, 'выданной', 10.0, 0, 0, 0, 2, 2, 0, 0],
        [49, 38, 49, 66, '(номер, дата)', 8.0, 0, 1, 0, 2, 0, 0, 0],
        [49, 77, 49, 99, '(наименование организации)', 8.0, 0, 1, 0, 2, 0, 0, 0],
    ]
    h = [b for b in cfg['borders']['h'] if b[0] != 47 or b[1] < 23 or b[1] > 88]
    h = [b for b in cfg['borders']['h'] if b[0] != 47]
    h += [[47, 23, 100], [49, 38, 67], [49, 77, 100]]
    cfg['borders']['h'] = h


def main():
    cfg = {}
    for key, path in (('tn', sys.argv[1]), ('ttn', sys.argv[2])):
        fonts, xfs, sh = parse(path)
        cfg[key] = {'main': sheet_cfg(fonts, xfs, sh[0]), 'appendix': sheet_cfg(fonts, xfs, sh[1])}
    tn_main_overrides(cfg['tn']['main'])
    print('<?php\n\n// СГЕНЕРИРОВАНО scripts/build-transport-forms.py из tn-vert.xls / ttn-vert.xls. Не править вручную.\n'
          '// texts: [r1, c1, r2, c2, текст, pt, bold, italic, underline, halign, valign, wrap, rot]\n'
          '// borders.h: [линия y, колонка от, колонка до) ; borders.v: [линия x, строка от, строка до) — тонкие линии 1 px\n')
    print('return ' + php(cfg) + ';')


if __name__ == '__main__':
    if len(sys.argv) > 1 and sys.argv[1] == '--dump':
        fonts, xfs, sh = parse(sys.argv[2])
        for s in sh:
            print('SHEET', s['name'], len(s['cells']), len(s['blanks']), len(s['merged']))
            for (r, c), (v, x) in sorted(s['cells'].items()):
                f = fonts[xfs[x]['font']]
                print(r, c, repr(v[:50]), f['pt'], xfs[x]['ha'], xfs[x]['va'], xfs[x]['rot'])
    else:
        main()
