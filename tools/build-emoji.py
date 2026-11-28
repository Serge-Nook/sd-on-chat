#!/usr/bin/env python3
"""Builds assets/data/emoji.json from emojibase-data (MIT).

Usage: tools/build-emoji.py <path-to-emojibase-data-package>
"""
import json
import os
import sys

src = sys.argv[1]
root = os.path.join(os.path.dirname(__file__), '..')
limits = {0: 999, 1: 140, 3: 999, 4: 999, 5: 140, 6: 999, 7: 150, 8: 130, 9: 999}
groups = {0: 'smileys', 1: 'people', 3: 'animals', 4: 'food', 5: 'travel', 6: 'activities', 7: 'objects', 8: 'symbols', 9: 'flags'}


def load(lang):
    with open(os.path.join(src, lang, 'data.json'), encoding='utf-8') as f:
        return {e['hexcode']: e for e in json.load(f)}


FLAGS = set('RU BY KZ UA US GB DE FR IT ES CN JP KR IN BR CA AU TR PL NL SE FI NO CZ AM GE AZ UZ KG TJ MD RS IL AE EG AR MX PT GR CH AT BE DK IE EU UN'.split())


def flag_code(s):
    return ''.join(chr(ord(ch) - 0x1F1E6 + 65) for ch in s)


en, ru, zh = load('en'), load('ru'), load('zh')
items = sorted((e for e in en.values() if e.get('group') in groups and e.get('version', 99) <= 13),
               key=lambda e: e.get('order', 0))
count = {}
out = []
for e in items:
    g = e['group']
    if g == 9 and e.get('type') == 1 and len(e['emoji']) == 2 and not any(
            ord(ch) - 0x1F1E6 + 65 for ch in e['emoji'] if False) and flag_code(e['emoji']) not in FLAGS:
        continue
    count[g] = count.get(g, 0) + 1
    if count[g] > limits[g]:
        continue
    words = [e['label']] + e.get('tags', [])[:4]
    for loc in (ru, zh):
        le = loc.get(e['hexcode'])
        if le:
            words += [le['label']] + le.get('tags', [])[:3]
    out.append({'e': e['emoji'], 'c': groups[g], 'k': ' '.join(dict.fromkeys(w.lower() for w in words))})

with open(os.path.join(root, 'assets', 'data', 'emoji.json'), 'w', encoding='utf-8') as f:
    json.dump(out, f, ensure_ascii=False, separators=(',', ':'))
print(len(out), 'emoji')
