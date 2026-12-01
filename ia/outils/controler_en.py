# -*- coding: utf-8 -*-
"""Contrôles de la version anglaise : données structurées, scripts, liens internes, restes de français."""
import json, os, re, subprocess, sys, tempfile
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import i18n
from i18n import IA, PAGES, descendants

RACINE = IA.parent
MOTS_FR = re.compile(r"\b(vous|votre|vos|nous|notre|avec|pour|dans|les|des|une|est|sont|sur|qui|que|aux|cette|leurs|réservez|découvrez|gratuit|entreprise|données|outils)\b", re.I)


def texte_visible(src):
    s = re.sub(r'<(script|style|svg)\b.*?</\1>', ' ', src, flags=re.S | re.I)
    s = re.sub(r'<[^>]+>', ' ', s)
    return re.sub(r'\s+', ' ', s)


def main():
    pb = 0
    scripts = []
    for f in PAGES:
        p = IA / 'en' / f
        src = open(p, encoding='utf-8').read()
        unites, arbre = i18n.unites_html(src)
        for n in descendants(arbre.racine):
            if n.tag == 'script' and not n.attrs.get('src'):
                c = src[n.fin_ouvrante:n.debut_fermante]
                if n.attrs.get('type') == 'application/ld+json':
                    try:
                        json.loads(c)
                    except Exception as e:
                        print('JSON-LD invalide', f, e); pb += 1
                elif c.strip():
                    scripts.append((f, c))
        # liens et ressources
        for m in re.finditer(r'\b(?:href|src)="([^"]+)"', src):
            u = m.group(1)
            if u.startswith(('http', 'mailto:', 'tel:', '#', 'data:', 'javascript:', '{')) or '+' in u:
                continue
            chemin = u.split('#')[0].split('?')[0]
            if not chemin:
                continue
            cible = (RACINE / chemin.lstrip('/')) if chemin.startswith('/') else (p.parent / chemin)
            cible = Path(os.path.normpath(cible))
            if cible.is_dir():
                cible = cible / 'index.html'
            if not cible.exists():
                print('lien cassé', f, u); pb += 1
        for m in re.finditer(r"url\('([^']+)'\)", src):
            u = m.group(1)
            if u.startswith(('http', 'data:', '/')):
                continue
            if not Path(os.path.normpath(p.parent / u)).exists():
                print('image CSS absente', f, u); pb += 1
        # restes de français dans le texte visible
        vis = texte_visible(src)
        restes = [m.group(0) for m in MOTS_FR.finditer(vis)]
        if len(restes) > 3:
            print('français possible', f, len(restes), sorted(set(x.lower() for x in restes))[:12])
    # syntaxe des scripts
    with tempfile.TemporaryDirectory() as d:
        for i, (f, c) in enumerate(scripts):
            open(os.path.join(d, '%d.js' % i), 'w', encoding='utf-8').write(c)
        code = "const fs=require('fs');let k=0;for(const x of fs.readdirSync(process.argv[1])){try{new Function(fs.readFileSync(process.argv[1]+'/'+x,'utf8'))}catch(e){console.log('script invalide',x,e.message);k++}}console.log('scripts verifies:',fs.readdirSync(process.argv[1]).length,'| erreurs:',k)"
        r = subprocess.run(['node', '-e', code, d], capture_output=True, text=True)
        print(r.stdout.strip() or r.stderr.strip())
        if 'erreurs: 0' not in r.stdout:
            pb += 1
            for i, (f, c) in enumerate(scripts):
                pass
    print('problèmes :', pb)


if __name__ == '__main__':
    main()
