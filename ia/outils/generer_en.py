# -*- coding: utf-8 -*-
"""Génère la version anglaise du site sous ia/en/ à partir des pages françaises et des traductions.

    python outils/generer_en.py preparer   # pages FR : bascule de langue + liens hreflang (idempotent)
    python outils/generer_en.py generer    # écrit ia/en/**.html

Les pages françaises restent la source. Ne jamais modifier ia/en/ à la main : corriger la page
française ou la traduction (outils/i18n/lot_*.en.json, ou SURCHARGES ci-dessous), puis relancer.
"""
import json, os, posixpath, re, subprocess, sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import i18n
from i18n import IA, PAGES, norm, unites_html, descendants, chaines_js, lisible, chaines_json, CLES_JSON, TYPES_SANS_NOM

D = i18n.DOSSIER
BASE = 'https://finalyn.ch/ia/'
TRADUITES = set(PAGES)

# Corrections ponctuelles, prioritaires sur les fichiers de traduction (clé : texte français normalisé)
SURCHARGES = {
    "Guides pratiques sur la formation, le conseil et l'intégration de l'IA dans une PME ou une école suisse.":
        "Practical guides on training, consulting and AI integration for Swiss SMEs and schools. Our articles are in French for now.",
}
# Textes dont la traduction est gérée à part (bascule de langue)
IGNORES_MANQUANTS = {'EN', 'FR', 'English version', 'Version française'}

# Calendrier de réservation : noms de mois et de jours écrits en dur dans le script de l'accueil
CALENDRIER = [
    (r"var monthNames = \[[^\]]*\];",
     "var monthNames = ['January','February','March','April','May','June','July','August','September','October','November','December'];"),
    (r"var dayShort = \[[^\]]*\];",
     "var dayShort = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];"),
]

def url_page(f, en):
    chemin = '' if f == 'index.html' else f
    return BASE + ('en/' if en else '') + chemin


def bascule(f, vers_en):
    """Lien de changement de langue (chemins absolus, pour ne pas être réécrits)."""
    if vers_en:
        cible = '/ia/en/' + ('' if f == 'index.html' else f)
        return '<a class="lang-switch" href="%s" hreflang="en" lang="en" aria-label="English version">EN</a>' % cible
    cible = '/ia/' + ('' if f == 'index.html' else f)
    return '<a class="lang-switch" href="%s" hreflang="fr" lang="fr" aria-label="Version française">FR</a>' % cible


def bloc_hreflang(f):
    return ('<link rel="alternate" hreflang="fr-CH" href="%s" />\n'
            '<link rel="alternate" hreflang="en" href="%s" />\n'
            '<link rel="alternate" hreflang="x-default" href="%s" />\n') % (url_page(f, False), url_page(f, True), url_page(f, False))


# ------------------------------------------------------------------ pages françaises
def preparer():
    for f in PAGES:
        p = IA / f
        b = open(p, 'rb').read().decode('utf-8')
        crlf = '\r\n' in b
        s = b.replace('\r\n', '\n')
        o = s
        # hreflang : un seul bloc, juste après la balise canonical
        s = re.sub(r'(<!-- Hreflang -->\n)?<link rel="alternate" hreflang="[^"]*" href="[^"]*" />\n', '', s)
        m = re.search(r'<link rel="canonical" href="[^"]*" />\n', s)
        assert m, f
        s = s[:m.end()] + bloc_hreflang(f) + s[m.end():]
        # bascule FR -> EN dans la barre de navigation
        if 'class="lang-switch"' not in s:
            lien = bascule(f, True)
            if '<div class="menu-wrap"' in s:
                s = s.replace('  <div class="menu-wrap"', '  ' + lien + '\n  <div class="menu-wrap"', 1)
            else:
                i = s.index('<nav class="nav-links"')
                j = s.index('</nav>', i) + len('</nav>')
                s = s[:j] + '\n  ' + lien + s[j:]
        if s != o:
            if crlf:
                s = s.replace('\n', '\r\n')
            open(p, 'wb').write(s.encode('utf-8'))
            print('préparée :', f)


# ------------------------------------------------------------------ traductions
def charger_traductions():
    items = json.load(open(D / 'tout.fr.json', encoding='utf-8'))
    en = {}
    for k in range(1, 7):
        p = D / ('lot_%d.en.json' % k)
        if p.exists():
            for x in json.load(open(p, encoding='utf-8')):
                en[x['n']] = x['en']
    html, js = {}, {}
    for x in items:
        if x['n'] not in en:
            continue
        if x['type'] == 'js':
            js[x['fr']] = en[x['n']]
        else:
            html[norm(x['fr'])] = en[x['n']]
    html.update(SURCHARGES)
    return html, js


# ------------------------------------------------------------------ réécriture des chemins
EXTERNE = ('http:', 'https:', 'mailto:', 'tel:', 'data:', 'javascript:', '//', '#', '{', '?')


def reecrire_url(u, f):
    """Chemin vu depuis la page FR f -> chemin équivalent depuis la page EN en/f."""
    if not u or u.startswith(EXTERNE):
        return u
    m = re.match(r'([^?#]*)(.*)$', u, re.S)
    chemin, suite = m.group(1), m.group(2)
    if chemin.startswith('/'):
        if chemin.startswith('/ia/'):
            rel = chemin[4:]
            cible = 'index.html' if rel in ('', 'index.html') else rel
            if cible in TRADUITES:
                return '/ia/en/' + ('' if rel == '' else rel) + suite
        return u
    dossier = posixpath.dirname(f)
    est_dossier = chemin.endswith('/') or chemin in ('', '.', './')
    cible = posixpath.normpath(posixpath.join(dossier, chemin or '.'))
    if cible == '.':
        cible = ''
    if (cible + '/index.html' if est_dossier and cible else ('index.html' if cible == '' else cible)) in TRADUITES:
        nouvelle = 'en/' + cible if cible else 'en'
    else:
        nouvelle = cible
    rel = posixpath.relpath(nouvelle or '.', posixpath.dirname('en/' + f))
    if est_dossier:
        rel = rel.rstrip('/') + '/'
    if rel.endswith('index.html') and 'index.html' not in chemin:
        rel = rel[:-len('index.html')] or './'
    return rel + suite


def reecrire_srcset(v, f):
    return ', '.join(' '.join([reecrire_url(p.split()[0], f)] + p.split()[1:]) for p in v.split(',') if p.strip())


def reecrire_css(css, f):
    return re.sub(r'url\(\s*([\'"]?)([^)\'"]+)\1\s*\)', lambda m: 'url(%s%s%s)' % (m.group(1), reecrire_url(m.group(2), f), m.group(1)), css)


ATTR_URL = re.compile(r'\b(href|src|srcset|poster|action|data-src|style)\s*=\s*(["\'])(.*?)\2', re.S)
CHEMIN_JS = re.compile(r'^(?:\.\./|\./)?[\w.-]+(?:/[\w.-]+)*\.(?:webp|png|jpe?g|svg|gif|html|json|php|css|js|woff2?)(?:[?#].*)?$')


def js_echapper(s, q):
    s = s.replace('\r\n', '\n').replace('\n', '\\n')
    if q in '\'"`':
        s = re.sub(r'(?<!\\)' + re.escape(q), '\\\\' + q, s)
    if q == '`':
        s = s.replace('${', '\\${')
    return s


# ------------------------------------------------------------------ génération d'une page
def traduire_page(f, html_map, js_map, manquants):
    src = i18n.lire(f)
    unites, arbre = unites_html(src)
    edits = []

    def trad(t):
        k = norm(t)
        if k in html_map:
            return html_map[k]
        if k not in IGNORES_MANQUANTS:
            manquants.setdefault(k, f)
        return None

    # textes et attributs visibles
    for a, b, t in unites:
        en = trad(t)
        if en is not None:
            debut = t[:len(t) - len(t.lstrip())]
            fin = t[len(t.rstrip()):]
            edits.append((a, b, debut + en + fin))

    for n in descendants(arbre.racine):
        if n.tag.startswith('#'):
            continue
        # chemins dans les attributs
        if n.brut:
            for m in ATTR_URL.finditer(n.brut):
                nom, v = m.group(1), m.group(3)
                if n.tag == 'link' and n.attrs.get('rel') in ('canonical', 'alternate'):
                    continue
                if nom == 'srcset':
                    nv = reecrire_srcset(v, f)
                elif nom == 'style':
                    nv = reecrire_css(v, f)
                elif nom == 'href' and n.tag == 'a' and v.startswith(BASE):
                    rel = v[len(BASE):]
                    cible = 'index.html' if rel.split('#')[0] in ('', 'index.html') else rel.split('#')[0]
                    nv = BASE + 'en/' + rel if cible in TRADUITES else v
                else:
                    nv = reecrire_url(v, f)
                if nv != v:
                    edits.append((n.debut + m.start(3), n.debut + m.end(3), nv))
        contenu = src[n.fin_ouvrante:n.debut_fermante]
        # feuilles de style dans la page
        if n.tag == 'style':
            nv = reecrire_css(contenu, f)
            if nv != contenu:
                edits.append((n.fin_ouvrante, n.debut_fermante, nv))
        # données structurées
        elif n.tag == 'script' and n.attrs.get('type') == 'application/ld+json':
            data = json.loads(contenu)
            nouveau = json.dumps(traduire_json(data, html_map, manquants, f), ensure_ascii=False, indent=2)
            edits.append((n.fin_ouvrante, n.debut_fermante, '\n' + nouveau + '\n'))
        # scripts dans la page
        elif n.tag == 'script' and not n.attrs.get('src'):
            for a, b, q, t in chaines_js(contenu):
                nv = None
                if CHEMIN_JS.match(t):
                    nv = reecrire_url(t, f)
                elif len(t) >= 3 and lisible(t):
                    en = js_map.get(t)
                    if en is None:
                        en = html_map.get(norm(t))
                    if en is None:
                        manquants.setdefault(norm(t), f + ' (script)')
                    else:
                        nv = js_echapper(en, q)
                if nv is not None and ('src="' in nv or 'href="' in nv):
                    nv = re.sub(r'\b(src|href)="([^"]*)"', lambda m: '%s="%s"' % (m.group(1), reecrire_url(m.group(2), f)), nv)
                if nv is not None and nv != t:
                    edits.append((n.fin_ouvrante + a, n.fin_ouvrante + b, nv))

    edits.sort(key=lambda e: e[0])
    for i in range(1, len(edits)):
        assert edits[i][0] >= edits[i - 1][1], ('chevauchement', f, edits[i - 1][:2], edits[i][:2])
    out = src
    for a, b, t in reversed(edits):
        out = out[:a] + t + out[b:]

    # en-tête et bascule de langue
    out = out.replace('<html lang="fr-CH">', '<html lang="en">', 1)
    out = re.sub(r'<link rel="canonical" href="[^"]*" />', '<link rel="canonical" href="%s" />' % url_page(f, True), out, count=1)
    out = re.sub(r'<meta property="og:url" content="[^"]*" />', '<meta property="og:url" content="%s" />' % url_page(f, True), out, count=1)
    out = out.replace('<meta property="og:locale" content="fr_CH" />', '<meta property="og:locale" content="en_GB" />\n<meta property="og:locale:alternate" content="fr_CH" />', 1)
    out = re.sub(r'<a class="lang-switch"[^>]*>[^<]*</a>', bascule(f, False), out)
    if f == 'index.html':
        for motif, en in CALENDRIER:
            out, k = re.subn(motif, lambda m: en, out)
            assert k == 1, motif
        # initiales des jours du calendrier (« M » vaut mardi et mercredi en français : traduction lettre par lettre impossible)
        jours = '<span>M</span><span>T</span><span>W</span><span>T</span><span>F</span><span>S</span><span>S</span>'
        out, k = re.subn(r'(<span>[A-Z]</span>){7}', lambda m: jours, out)
        assert k == 1, k
        # mots qui défilent dans le titre « Bring AI into your … »
        out, k = re.subn(r'var words = \[[^\]]*\];', "var words = [\n      'business',\n      'school',\n      'team',\n      'workflow',\n      'startup',\n      'company',\n      'SME',\n      'agency',\n      'studio',\n      'practice'\n    ];", out)
        assert k == 1
    return out


def traduire_json(o, html_map, manquants, f, parent=None, cle=None):
    if isinstance(o, dict):
        t = o.get('@type')
        return {k: traduire_json(v, html_map, manquants, f, t, k) for k, v in o.items()}
    if isinstance(o, list):
        return [traduire_json(v, html_map, manquants, f, parent, cle) for v in o]
    if not isinstance(o, str):
        return o
    if cle == 'inLanguage':
        return 'en'
    if cle in ('url', 'item', '@id') and o.startswith(BASE):
        rel = o[len(BASE):]
        page = rel.split('#')[0]
        cible = 'index.html' if page in ('', 'index.html') else page
        protege = cle == '@id' and re.search(r'#(organization|website|jack-guisolan|tania-monla|mario-percuoco)$', o)
        if cible in TRADUITES and not protege:
            return BASE + 'en/' + rel
        return o
    if cle in CLES_JSON and not (cle == 'name' and parent in TYPES_SANS_NOM) and i18n.a_du_texte(o) and not o.startswith(('http', '/')):
        k = norm(o)
        if k in html_map:
            return html_map[k]
        manquants.setdefault(k, f + ' (données structurées)')
    return o


def generer():
    html_map, js_map = charger_traductions()
    manquants = {}
    for f in PAGES:
        out = traduire_page(f, html_map, js_map, manquants)
        dest = IA / 'en' / f
        dest.parent.mkdir(parents=True, exist_ok=True)
        open(dest, 'wb').write(out.replace('\r\n', '\n').replace('\n', '\r\n').encode('utf-8'))
    print(len(PAGES), 'pages anglaises écrites dans ia/en/')
    print(len(manquants), 'textes sans traduction (restés en français)')
    json.dump(manquants, open(D / 'manquants.json', 'w', encoding='utf-8'), ensure_ascii=False, indent=1)


if __name__ == '__main__':
    {'preparer': preparer, 'generer': generer}[sys.argv[1]]()
