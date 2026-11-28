#!/usr/bin/env python3
"""Builds languages/sd-on-chat-{ru_RU,zh_CN}.po from the POT and tools/translations.py."""
import json
import os
import re
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from translations import RU, ZH  # noqa: E402

LANG = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'languages')
pot = open(os.path.join(LANG, 'sd-on-chat.pot'), encoding='utf-8').read()
blocks = pot.split('\n\n')
header, entries = blocks[0], blocks[1:]
PLURALS = {'ru_RU': ('nplurals=3; plural=(n%10==1 && n%100!=11 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2);', RU), 'zh_CN': ('nplurals=1; plural=0;', ZH)}


def q(s):
    return json.dumps(s, ensure_ascii=False)


for locale, (plural, tr) in PLURALS.items():
    ids = [e for e in entries if re.search(r'^msgid ', e, re.M)]
    assert len(ids) == len(tr), (locale, len(ids), len(tr))
    h = header.replace('"Language-Team: LANGUAGE <LL@li.org>\\n"\n', '')
    h = re.sub(r'"Language: .*?\\n"\n', '', h)
    h = h.replace('"Content-Type: text/plain; charset=UTF-8\\n"', '"Language: %s\\n"\n"Content-Type: text/plain; charset=UTF-8\\n"\n"Plural-Forms: %s\\n"' % (locale, plural))
    h = h.replace('FULL NAME <EMAIL@ADDRESS>', 'Горшков Сергей Владимирович').replace('YEAR-MO-DA HO:MI+ZONE', '2026-11-28 12:00+0300')
    h = h.replace('# Copyright (C)', '# Translation of SD-ON Chat. Copyright (C)')
    out = [h]
    for e, t in zip(ids, tr):
        e = e.strip()
        e = re.sub(r'\nmsgstr\[0\] ""\nmsgstr\[1\] ""$', '', e)
        e = re.sub(r'\nmsgstr ""$', '', e)
        if isinstance(t, list):
            e += '\n' + '\n'.join('msgstr[%d] %s' % (i, q(v)) for i, v in enumerate(t))
        else:
            e += '\nmsgstr ' + q(t)
        out.append(e)
    open(os.path.join(LANG, 'sd-on-chat-%s.po' % locale), 'w', encoding='utf-8').write('\n\n'.join(out) + '\n')
    print(locale, len(ids))
