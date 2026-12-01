# -*- coding: utf-8 -*-
"""Contrôle des lots traduits : même nombre d'éléments, mêmes balises, pas de tiret cadratin, pas de guillemet ajouté."""
import json, re, sys
from pathlib import Path

D = Path(__file__).resolve().parent
TAG = re.compile(r'<[^>]+>')


def verifier(k):
    fr = json.load(open(D / ('lot_%d.fr.json' % k), encoding='utf-8'))
    p = D / ('lot_%d.en.json' % k)
    if not p.exists():
        return ['lot %d : fichier absent' % k]
    en = json.load(open(p, encoding='utf-8'))
    pb = []
    if [x['n'] for x in fr] != [x['n'] for x in en]:
        return ['lot %d : numéros différents (%d fr, %d en)' % (k, len(fr), len(en))]
    for a, b in zip(fr, en):
        t = b.get('en')
        if not isinstance(t, str) or not t.strip():
            pb.append('n=%d vide' % a['n'])
            continue
        if TAG.findall(a['fr']) != TAG.findall(t):
            pb.append('n=%d balises différentes' % a['n'])
        if '—' in t or '–' in t:
            pb.append('n=%d tiret cadratin' % a['n'])
        vis_fr = TAG.sub('', a['fr']).count('"')
        vis_en = TAG.sub('', t).count('"')
        if vis_en > vis_fr:
            pb.append('n=%d guillemet double ajouté' % a['n'])
        if re.search(r'\d+\s?(CHF|francs?)\b', t) and not re.search(r'\d+\s?(CHF|francs?)\b', a['fr']):
            pb.append('n=%d montant ajouté' % a['n'])
    return pb


if __name__ == '__main__':
    lots = [int(x) for x in sys.argv[1:]] or [1, 2, 3, 4, 5, 6]
    for k in lots:
        pb = verifier(k)
        print('lot %d : %s' % (k, 'OK' if not pb else '%d problème(s)' % len(pb)))
        for x in pb[:20]:
            print('   ', x)
