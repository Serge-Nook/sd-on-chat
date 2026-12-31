#!/usr/bin/env python3
"""Generates the bundled animated (Lottie) sticker collections and manifest.

All stickers are original vector drawings made from simple shapes, so they can be
distributed with the plugin under GPL-2.0-or-later.
"""
import json
import math
import os

ROOT = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'assets', 'stickers')
FR, OP, W = 30, 60, 256


def rgb(h):
    h = h.lstrip('#')
    return [round(int(h[i:i + 2], 16) / 255, 3) for i in (0, 2, 4)] + [1]


def st(v):
    return {'a': 0, 'k': v}


def anim(frames):
    """frames: list of (t, value)."""
    ks = []
    for i, (t, v) in enumerate(frames):
        v = v if isinstance(v, list) else [v]
        k = {'t': t, 's': v}
        if i < len(frames) - 1:
            n = len(v)
            k['i'] = {'x': [0.45] * n, 'y': [1] * n}
            k['o'] = {'x': [0.55] * n, 'y': [0] * n}
        ks.append(k)
    return {'a': 1, 'k': ks}


def loop(a, b, n=1):
    step = OP / (2 * n)
    return anim([(round(i * step), a if i % 2 == 0 else b) for i in range(2 * n + 1)])


def tr(p=(0, 0), s=100, r=0, o=100):
    return {'ty': 'tr', 'p': st(list(p)), 'a': st([0, 0]), 's': st([s, s]), 'r': st(r), 'o': st(o), 'sk': st(0), 'sa': st(0)}


def fill(c, o=100):
    return {'ty': 'fl', 'c': st(rgb(c)), 'o': st(o), 'r': 1}


def stroke(c, w):
    return {'ty': 'st', 'c': st(rgb(c)), 'o': st(100), 'w': st(w), 'lc': 2, 'lj': 2}


def ellipse(cx, cy, w, h, c, size=None):
    return {'ty': 'gr', 'it': [{'ty': 'el', 'p': st([0, 0]), 's': size or st([w, h])}, fill(c), tr((cx, cy))]}


def rect(cx, cy, w, h, c, r=0):
    return {'ty': 'gr', 'it': [{'ty': 'rc', 'p': st([0, 0]), 's': st([w, h]), 'r': st(r)}, fill(c), tr((cx, cy))]}


def path(points, c=None, closed=True, line=None, curves=None):
    n = len(points)
    zero = [[0, 0]] * n
    shape = {'ty': 'sh', 'ks': st({'c': closed, 'v': [list(p) for p in points], 'i': curves[0] if curves else zero, 'o': curves[1] if curves else zero})}
    it = [shape]
    if c:
        it.append(fill(c))
    if line:
        it.append(stroke(*line))
    it.append(tr())
    return {'ty': 'gr', 'it': it}


def heart(cx, cy, size, c):
    s = size / 100
    pts = [(0, 35), (-50, -10), (0, -30), (50, -10)]
    pts = [(cx + x * s, cy + y * s) for x, y in pts]
    ins = [[22 * s, 20 * s], [0, 28 * s], [-12 * s, -28 * s], [0, -28 * s]]
    outs = [[-22 * s, -20 * s], [0, -28 * s], [12 * s, -28 * s], [0, 28 * s]]
    # Fix tangents so the shape looks like a heart.
    ins = [[20 * s, 22 * s], [0, 20 * s], [-28 * s, -10 * s], [28 * s, -28 * s]]
    outs = [[-20 * s, -22 * s], [0, -28 * s], [28 * s, -28 * s], [0, 20 * s]]
    ins = [ins[0], ins[1], ins[2], ins[3]]
    return path(pts, c, curves=(ins, outs))


def star(cx, cy, r1, r2, c, n=5):
    pts = []
    for i in range(n * 2):
        a = -math.pi / 2 + i * math.pi / n
        r = r1 if i % 2 == 0 else r2
        pts.append((round(cx + r * math.cos(a), 2), round(cy + r * math.sin(a), 2)))
    return path(pts, c)


def smile(cx, cy, w, depth, c='#5b3a00', width=8):
    return path([(cx - w / 2, cy), (cx + w / 2, cy)], None, False, (c, width), ([[0, 0], [w / 4, depth]], [[-w / 4, depth], [0, 0]]))


def layer(shapes, ind, ks=None, name='l'):
    base = {'o': st(100), 'r': st(0), 'p': st([128, 128, 0]), 'a': st([128, 128, 0]), 's': st([100, 100, 100])}
    base.update(ks or {})
    return {'ddd': 0, 'ind': ind, 'ty': 4, 'nm': name, 'sr': 1, 'ks': base, 'ao': 0, 'shapes': shapes, 'ip': 0, 'op': OP, 'st': 0, 'bm': 0}


def comp(layers):
    for i, l in enumerate(layers):
        l['ind'] = i + 1
    return {'v': '5.7.4', 'fr': FR, 'ip': 0, 'op': OP, 'w': W, 'h': W, 'nm': 'sticker', 'ddd': 0, 'assets': [], 'layers': layers}


def s3(v):
    return [v, v, 100]


BOUNCE = {'p': anim([(0, [128, 128, 0]), (15, [128, 108, 0]), (30, [128, 128, 0]), (45, [128, 116, 0]), (60, [128, 128, 0])])}
PULSE = {'s': loop(s3(100), s3(112), 2)}
WOBBLE = {'r': anim([(0, 0), (15, -10), (30, 0), (45, 10), (60, 0)])}
SPIN = {'r': anim([(0, 0), (60, 360)])}
BLINK = {'s': anim([(0, s3(100)), (40, s3(100)), (44, [100, 10, 100]), (48, s3(100)), (60, s3(100))])}


def face_base(color='#ffcc33', edge='#f59e0b'):
    return [ellipse(128, 132, 196, 196, edge), ellipse(128, 128, 188, 188, color)]


def eyes(y=110, dx=36, w=22, h=30, c='#3b2300'):
    return [ellipse(128 - dx, y, w, h, c), ellipse(128 + dx, y, w, h, c)]


def kolobok(kind):
    layers = []
    body = face_base()
    if kind == 'happy':
        layers = [layer(eyes(), 0, BLINK), layer([smile(128, 150, 90, 40)], 0), layer(body, 0)]
        return comp([dict(l, ks=dict(l['ks'], **BOUNCE)) if i == 2 else l for i, l in enumerate(layers)])
    if kind == 'laugh':
        mouth = path([(78, 140), (178, 140), (128, 196)], '#7a2e00', curves=([[0, 0], [0, 0], [40, 0]], [[0, 0], [0, 30], [-40, 0]]))
        tears = [ellipse(56, 128, 16, 26, '#38bdf8'), ellipse(200, 128, 16, 26, '#38bdf8')]
        closed = [smile(92, 108, 40, -18, '#3b2300', 9), smile(164, 108, 40, -18, '#3b2300', 9)]
        return comp([layer(tears, 0, {'o': loop(0, 100, 2)}), layer(closed + [mouth], 0, WOBBLE), layer(body, 0, WOBBLE)])
    if kind == 'wink':
        return comp([layer([ellipse(92, 110, 22, 30, '#3b2300'), smile(164, 110, 40, -16, '#3b2300', 9), smile(128, 152, 80, 30)], 0, WOBBLE), layer(body, 0, WOBBLE)])
    if kind == 'love':
        hs = [heart(92, 112, 46, '#ef4444'), heart(164, 112, 46, '#ef4444')]
        return comp([layer(hs, 0, PULSE), layer([smile(128, 156, 70, 30)], 0), layer(body, 0)])
    if kind == 'cool':
        glasses = [rect(92, 108, 62, 34, '#111827', 12), rect(164, 108, 62, 34, '#111827', 12), rect(128, 102, 30, 8, '#111827')]
        shine = [rect(80, 100, 18, 6, '#ffffff', 3)]
        return comp([layer(shine, 0, {'o': loop(0, 100, 1)}), layer(glasses + [smile(132, 156, 60, 18)], 0), layer(body, 0, BOUNCE)])
    if kind == 'sad':
        tear = [ellipse(90, 140, 16, 24, '#38bdf8')]
        return comp([layer(tear, 0, {'p': anim([(0, [128, 128, 0]), (60, [128, 190, 0])]), 'o': anim([(0, 100), (50, 100), (60, 0)])}), layer(eyes(110, 36, 20, 24) + [smile(128, 168, 70, -28)], 0), layer(body, 0)])
    if kind == 'angry':
        brows = [path([(70, 84), (110, 98)], None, False, ('#3b2300', 10)), path([(186, 84), (146, 98)], None, False, ('#3b2300', 10))]
        return comp([layer(brows + eyes(116, 36, 20, 22) + [smile(128, 168, 64, -20)], 0), layer(face_base('#f87171', '#dc2626'), 0, {'p': anim([(t, [128 + (6 if t % 4 == 0 else -6) * (1 if t < 40 else 0), 128, 0]) for t in range(0, 61, 2)])})])
    if kind == 'surprised':
        return comp([layer(eyes(104, 38, 26, 36) + [ellipse(128, 160, 40, 50, '#7a2e00')], 0, {'s': loop(s3(100), s3(108), 2)}), layer(body, 0)])
    if kind == 'thinking':
        q = [ellipse(204, 52, 14, 14, '#94a3b8'), ellipse(222, 30, 20, 20, '#94a3b8')]
        return comp([layer(q, 0, {'o': loop(30, 100, 2)}), layer(eyes(108, 36, 20, 26) + [path([(100, 160), (156, 150)], None, False, ('#5b3a00', 8))], 0), layer(body, 0, WOBBLE)])
    if kind == 'sleep':
        zs = [path([(180, 40), (206, 40), (180, 66), (206, 66)], None, False, ('#60a5fa', 7))]
        closed = [smile(92, 112, 36, 10, '#3b2300', 8), smile(164, 112, 36, 10, '#3b2300', 8)]
        return comp([layer(zs, 0, {'p': anim([(0, [128, 140, 0]), (60, [140, 110, 0])]), 'o': anim([(0, 0), (20, 100), (60, 0)])}), layer(closed + [ellipse(128, 160, 20, 14, '#7a2e00')], 0), layer(body, 0, {'s': loop(s3(100), s3(104), 1)})])
    raise ValueError(kind)


def cat(kind):
    fur = {'ginger': ('#fb923c', '#ea580c'), 'grey': ('#9ca3af', '#6b7280'), 'black': ('#374151', '#111827'), 'white': ('#f8fafc', '#cbd5e1'), 'love': ('#fda4af', '#f43f5e'), 'sleepy': ('#fcd34d', '#d97706')}
    c, e = fur[kind]
    ears = [path([(52, 90), (70, 28), (112, 64)], e), path([(204, 90), (186, 28), (144, 64)], e)]
    head = [ellipse(128, 136, 184, 160, e), ellipse(128, 134, 176, 152, c)]
    nose = [path([(118, 140), (138, 140), (128, 152)], '#f472b6')]
    wh = [path([(60, 150), (24, 142)], None, False, ('#1f2937', 4)), path([(60, 162), (26, 168)], None, False, ('#1f2937', 4)), path([(196, 150), (232, 142)], None, False, ('#1f2937', 4)), path([(196, 162), (230, 168)], None, False, ('#1f2937', 4))]
    mouth = [smile(116, 160, 24, 10, '#1f2937', 5), smile(140, 160, 24, 10, '#1f2937', 5)]
    ec = '#ecfeff' if kind == 'black' else '#1f2937'
    if kind == 'love':
        eye = [heart(92, 118, 40, '#e11d48'), heart(164, 118, 40, '#e11d48')]
        return comp([layer(eye, 0, PULSE), layer(nose + mouth + wh, 0), layer(ears + head, 0, WOBBLE)])
    if kind == 'sleepy':
        eye = [smile(92, 120, 34, 10, '#1f2937', 6), smile(164, 120, 34, 10, '#1f2937', 6)]
        return comp([layer(eye + nose + mouth + wh, 0), layer(ears + head, 0, {'r': loop(-4, 4, 1)})])
    eye = [ellipse(92, 118, 30, 36, ec), ellipse(164, 118, 30, 36, ec)]
    motion = {'ginger': BOUNCE, 'grey': WOBBLE, 'black': PULSE, 'white': BOUNCE}[kind]
    return comp([layer(eye, 0, BLINK), layer(nose + mouth + wh, 0), layer(ears + head, 0, motion)])


def symbol(kind):
    if kind == 'heart':
        return comp([layer([heart(128, 128, 170, '#ef4444')], 0, {'s': anim([(0, s3(100)), (8, s3(120)), (16, s3(100)), (24, s3(115)), (32, s3(100)), (60, s3(100))])})])
    if kind == 'hearts':
        return comp([layer([heart(90, 150, 90, '#f472b6')], 0, {'p': anim([(0, [128, 140, 0]), (30, [128, 110, 0]), (60, [128, 140, 0])])}), layer([heart(160, 110, 110, '#ef4444')], 0, PULSE)])
    if kind == 'sparkle':
        return comp([layer([star(70, 70, 26, 8, '#fde047', 4), star(196, 190, 22, 7, '#fde047', 4)], 0, {'o': loop(20, 100, 2)}), layer([heart(128, 128, 150, '#ec4899')], 0, WOBBLE)])
    if kind == 'star':
        return comp([layer([star(128, 128, 100, 44, '#facc15')], 0, SPIN)])
    if kind == 'fire':
        flame = path([(128, 30), (196, 150), (128, 226), (60, 150)], '#f97316', curves=([[0, 0], [0, -50], [40, 0], [0, 40]], [[30, 40], [0, 40], [-40, 0], [-10, -60]]))
        inner = path([(128, 100), (168, 170), (128, 216), (88, 170)], '#facc15', curves=([[0, 0], [0, -30], [24, 0], [0, 24]], [[18, 24], [0, 24], [-24, 0], [-6, -36]]))
        return comp([layer([inner], 0, {'s': loop(s3(100), s3(110), 3)}), layer([flame], 0, {'s': loop(s3(100), [96, 108, 100], 3), 'a': st([128, 226, 0]), 'p': st([128, 226, 0])})])
    if kind == 'check':
        return comp([layer([path([(76, 130), (112, 166), (184, 92)], None, False, ('#ffffff', 22))], 0, {'s': anim([(0, s3(0)), (12, s3(115)), (20, s3(100)), (60, s3(100))])}), layer([ellipse(128, 128, 200, 200, '#22c55e')], 0, PULSE)])
    if kind == 'cross':
        return comp([layer([path([(84, 84), (172, 172)], None, False, ('#ffffff', 22)), path([(172, 84), (84, 172)], None, False, ('#ffffff', 22))], 0, WOBBLE), layer([ellipse(128, 128, 200, 200, '#ef4444')], 0)])
    if kind == 'question':
        q = path([(92, 90), (164, 96), (128, 150), (128, 170)], None, False, ('#ffffff', 22), ([[0, 0], [0, -40], [0, 20], [0, 0]], [[0, -50], [0, 30], [0, 0], [0, 0]]))
        return comp([layer([q, ellipse(128, 204, 24, 24, '#ffffff')], 0, WOBBLE), layer([ellipse(128, 128, 210, 210, '#6366f1')], 0)])
    if kind == 'exclaim':
        return comp([layer([rect(128, 106, 30, 110, '#ffffff', 15), ellipse(128, 194, 30, 30, '#ffffff')], 0, {'p': anim([(t, [128 + (5 if t % 4 == 0 else -5), 128, 0]) for t in range(0, 61, 2)])}), layer([ellipse(128, 128, 210, 210, '#f59e0b')], 0)])
    if kind == 'idea':
        bulb = [ellipse(128, 110, 130, 130, '#fde047'), rect(128, 186, 60, 40, '#94a3b8', 8)]
        rays = [path([(128, 10), (128, 32)], None, False, ('#facc15', 10)), path([(40, 50), (58, 66)], None, False, ('#facc15', 10)), path([(216, 50), (198, 66)], None, False, ('#facc15', 10))]
        return comp([layer(rays, 0, {'o': loop(0, 100, 2)}), layer(bulb, 0, PULSE)])
    raise ValueError(kind)


def party(kind):
    if kind == 'balloon':
        b = [ellipse(128, 100, 130, 156, '#ef4444'), path([(120, 178), (136, 178), (128, 190)], '#b91c1c'), path([(128, 190), (118, 220), (134, 246)], None, False, ('#64748b', 4), ([[0, 0], [0, -10], [0, 0]], [[0, 10], [0, 10], [0, 0]]))]
        return comp([layer([ellipse(100, 70, 26, 40, '#fecaca')], 0, BOUNCE), layer(b, 0, dict(BOUNCE, **WOBBLE))])
    if kind == 'gift':
        box = [rect(128, 160, 170, 120, '#8b5cf6', 10), rect(128, 160, 26, 120, '#fde047'), rect(128, 92, 190, 40, '#a78bfa', 10), rect(128, 92, 26, 40, '#fde047')]
        bow = [ellipse(104, 62, 44, 30, '#facc15'), ellipse(152, 62, 44, 30, '#facc15')]
        return comp([layer(bow, 0, PULSE), layer(box, 0, {'r': anim([(0, 0), (6, -6), (12, 6), (18, -6), (24, 0), (60, 0)])})])
    if kind == 'confetti':
        colors = ['#ef4444', '#f59e0b', '#22c55e', '#3b82f6', '#a855f7', '#ec4899']
        layers = []
        for i in range(12):
            a = i * math.pi * 2 / 12
            x, y = 128 + 100 * math.cos(a), 128 + 100 * math.sin(a)
            layers.append(layer([rect(128, 128, 18, 10, colors[i % 6], 2)], 0, {'p': anim([(0, [128, 128, 0]), (30, [round(x), round(y), 0]), (60, [round(x), round(y) + 30, 0])]), 'r': anim([(0, 0), (60, 360 if i % 2 else -360)]), 'o': anim([(0, 100), (45, 100), (60, 0)])}))
        cone = [path([(90, 236), (128, 140), (166, 236)], '#f59e0b')]
        return comp(layers + [layer([star(128, 128, 30, 12, '#fde047')], 0, {'s': anim([(0, s3(0)), (10, s3(130)), (30, s3(0)), (60, s3(0))])}), layer(cone, 0)])
    if kind == 'cake':
        cake = [rect(128, 180, 180, 80, '#f9a8d4', 14), rect(128, 148, 180, 20, '#fdf2f8', 10), rect(128, 110, 14, 50, '#60a5fa', 4)]
        flame = [ellipse(128, 76, 20, 30, '#f97316')]
        return comp([layer(flame, 0, {'s': loop(s3(100), [80, 120, 100], 4), 'a': st([128, 90, 0]), 'p': st([128, 90, 0])}), layer(cake, 0)])
    if kind == 'sun':
        rays = [path([(128 + 80 * math.cos(i * math.pi / 4), 128 + 80 * math.sin(i * math.pi / 4)), (128 + 116 * math.cos(i * math.pi / 4), 128 + 116 * math.sin(i * math.pi / 4))], None, False, ('#f59e0b', 14)) for i in range(8)]
        return comp([layer(eyes(118, 22, 14, 18) + [smile(128, 146, 44, 16)], 0), layer([ellipse(128, 128, 130, 130, '#facc15')], 0, PULSE), layer(rays, 0, SPIN)])
    if kind == 'rain':
        drops = [layer([ellipse(x, 170, 12, 24, '#38bdf8')], 0, {'p': anim([(0, [128, 110, 0]), (30, [128, 190, 0])]), 'o': anim([(0, 100), (30, 0), (60, 0)])}) for x in (88, 128, 168)]
        cloud = [ellipse(96, 120, 90, 80, '#cbd5e1'), ellipse(150, 104, 110, 100, '#e2e8f0'), rect(128, 140, 160, 50, '#e2e8f0', 25)]
        return comp(drops + [layer(cloud, 0, {'p': loop([124, 128, 0], [132, 128, 0], 1)})])
    if kind == 'moon':
        moon = [ellipse(128, 128, 150, 150, '#fde68a'), ellipse(168, 104, 130, 130, '#1e293b')]
        stars = [star(60, 60, 16, 6, '#fef08a'), star(206, 190, 12, 5, '#fef08a'), star(200, 50, 10, 4, '#fef08a')]
        return comp([layer(stars, 0, {'o': loop(20, 100, 2)}), layer(moon, 0, WOBBLE), layer([ellipse(128, 128, 230, 230, '#1e293b')], 0)])
    if kind == 'snow':
        arms = [path([(128 - 90 * math.cos(i * math.pi / 3), 128 - 90 * math.sin(i * math.pi / 3)), (128 + 90 * math.cos(i * math.pi / 3), 128 + 90 * math.sin(i * math.pi / 3))], None, False, ('#7dd3fc', 14)) for i in range(3)]
        return comp([layer(arms + [ellipse(128, 128, 36, 36, '#e0f2fe')], 0, SPIN)])
    raise ValueError(kind)


COLLECTIONS = [
    ('kolobki', kolobok, ['happy', 'laugh', 'wink', 'love', 'cool', 'sad', 'angry', 'surprised', 'thinking', 'sleep']),
    ('cats', cat, ['ginger', 'grey', 'black', 'white', 'love', 'sleepy']),
    ('hearts', symbol, ['heart', 'hearts', 'sparkle', 'star', 'fire']),
    ('party', party, ['balloon', 'gift', 'confetti', 'cake', 'sun', 'rain', 'moon', 'snow']),
    ('gestures', symbol, ['check', 'cross', 'question', 'exclaim', 'idea']),
]


def main():
    manifest = {'collections': []}
    total = 0
    for cid, fn, items in COLLECTIONS:
        os.makedirs(os.path.join(ROOT, cid), exist_ok=True)
        for item in items:
            data = fn(item)
            with open(os.path.join(ROOT, cid, item + '.json'), 'w') as f:
                json.dump(data, f, separators=(',', ':'))
            total += 1
        manifest['collections'].append({'id': cid, 'items': items})
    with open(os.path.join(ROOT, 'manifest.json'), 'w') as f:
        json.dump(manifest, f, indent=1)
    print('stickers:', total)


if __name__ == '__main__':
    main()
