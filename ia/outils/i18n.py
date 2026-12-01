# -*- coding: utf-8 -*-
"""Version anglaise du site : extraction des textes français, puis génération des pages sous en/.

    python outils/i18n.py extraire   -> outils/i18n/fr.json   (liste des textes à traduire)
    python outils/i18n.py generer    -> en/**.html            (à partir de outils/i18n/en.json)

Les pages françaises restent la source : on ne modifie jamais en/ à la main, on relance « generer ».
Le découpage se fait sur le HTML brut (positions exactes), donc tout ce qui n'est pas du texte
(balises, styles, scripts) ressort à l'identique dans la page anglaise.
"""
import io, json, os, re, sys
from html.parser import HTMLParser
from pathlib import Path

IA = Path(__file__).resolve().parent.parent
DOSSIER = Path(__file__).resolve().parent / 'i18n'
PAGES = (['index.html', 'mentions-legales.html', 'confidentialite.html']
         + sorted('services/' + p.name for p in (IA / 'services').glob('*.html'))
         + sorted('solutions/' + p.name for p in (IA / 'solutions').glob('*.html')))
BLOG = sorted('blog/' + p.name for p in (IA / 'blog').glob('*.html'))

VIDES = {'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'}
IGNORES = {'script', 'style', 'svg', 'noscript', 'template'}
EN_LIGNE = {'strong', 'em', 'b', 'i', 'a', 'span', 'br', 'time', 'small', 'sup', 'sub', 'u', 'mark', 'abbr', 'code', 'wbr'}
ATTRIBUTS = ['alt', 'aria-label', 'placeholder', 'title', 'data-prompt', 'data-label', 'data-value', 'data-reco', 'data-reco-text', 'data-page']
METAS = {'description', 'keywords', 'twitter:title', 'twitter:description', 'og:title', 'og:description', 'og:site_name'}
CLES_JSON = {'name', 'description', 'text', 'headline', 'slogan', 'jobTitle', 'serviceType', 'knowsAbout', 'audienceType'}
TYPES_SANS_NOM = {'City', 'SoftwareApplication', 'Person', 'PostalAddress', 'Organization', 'ProfessionalService', 'WebSite', 'Action'}


def norm(t):
    return re.sub(r'\s+', ' ', t).strip()


class Noeud:
    __slots__ = ('tag', 'debut', 'fin_ouvrante', 'debut_fermante', 'fin', 'enfants', 'brut', 'attrs')

    def __init__(self, tag, debut, fin_ouvrante, brut='', attrs=()):
        self.tag, self.debut, self.fin_ouvrante = tag, debut, fin_ouvrante
        self.debut_fermante = self.fin = fin_ouvrante
        self.enfants, self.brut, self.attrs = [], brut, dict(attrs)


class Arbre(HTMLParser):
    """Arbre minimal avec la position exacte de chaque balise dans la source."""

    def __init__(self, src):
        super().__init__(convert_charrefs=False)
        self.src = src
        self.lignes = [0]
        for m in re.finditer('\n', src):
            self.lignes.append(m.end())
        self.racine = Noeud('#racine', 0, 0)
        self.racine.fin = self.racine.debut_fermante = len(src)
        self.pile = [self.racine]
        self.feed(src)
        self.close()

    def pos(self):
        l, c = self.getpos()
        return self.lignes[l - 1] + c

    def handle_starttag(self, tag, attrs):
        brut = self.get_starttag_text()
        d = self.pos()
        n = Noeud(tag, d, d + len(brut), brut, attrs)
        self.pile[-1].enfants.append(n)
        if tag not in VIDES and not brut.rstrip().endswith('/>'):
            self.pile.append(n)

    def handle_startendtag(self, tag, attrs):
        brut = self.get_starttag_text()
        d = self.pos()
        self.pile[-1].enfants.append(Noeud(tag, d, d + len(brut), brut, attrs))

    def handle_endtag(self, tag):
        d = self.pos()
        f = self.src.index('>', d) + 1
        for i in range(len(self.pile) - 1, 0, -1):
            if self.pile[i].tag == tag:
                for n in self.pile[i + 1:]:
                    n.debut_fermante = n.fin = d
                self.pile[i].debut_fermante, self.pile[i].fin = d, f
                del self.pile[i:]
                return

    def handle_comment(self, data):
        d = self.pos()
        n = Noeud('#commentaire', d, d + len(data) + 7)
        self.pile[-1].enfants.append(n)

    def handle_decl(self, decl):
        d = self.pos()
        self.pile[-1].enfants.append(Noeud('#decl', d, self.src.index('>', d) + 1))


def segments(src, n):
    """Morceaux de texte directs d'un élément : ce qui se trouve entre ses balises enfants."""
    out, cur = [], n.fin_ouvrante
    for e in n.enfants:
        if e.debut > cur:
            out.append((cur, e.debut))
        cur = max(cur, e.fin)
    if n.debut_fermante > cur:
        out.append((cur, n.debut_fermante))
    return out


def descendants(n):
    for e in n.enfants:
        yield e
        yield from descendants(e)


def a_du_texte(t):
    return bool(re.search(r'[A-Za-zÀ-ÿ0-9]', re.sub(r'&[a-zA-Z#0-9]+;', ' ', t)))


def unites_html(src):
    """Renvoie [(debut, fin, texte)] : les morceaux de la source à traduire, sans chevauchement."""
    arbre = Arbre(src)
    out = []

    def attributs(n):
        for a in ATTRIBUTS + (['content'] if n.tag == 'meta' and (n.attrs.get('name') in METAS or n.attrs.get('property') in METAS) else []):
            if n.attrs.get(a):
                m = re.search(r'\b' + re.escape(a) + r'\s*=\s*(["\'])(.*?)\1', n.brut, re.S)
                if m and a_du_texte(m.group(2)):
                    out.append((n.debut + m.start(2), n.debut + m.end(2), m.group(2)))

    def visiter(n):
        if n.tag in IGNORES or n.tag.startswith('#') and n.tag != '#racine':
            return
        if n.tag != '#racine':
            attributs(n)
        segs = [(a, b) for a, b in segments(src, n) if a_du_texte(src[a:b])]
        desc = list(descendants(n))
        if segs and n.tag != '#racine' and all(d.tag in EN_LIGNE for d in desc):
            out.append((n.fin_ouvrante, n.debut_fermante, src[n.fin_ouvrante:n.debut_fermante]))
            return
        for a, b in segs:
            out.append((a, b, src[a:b]))
        for e in n.enfants:
            visiter(e)

    visiter(arbre.racine)
    return sorted(out), arbre


def chaines_json(o, parent_type=None, cle=None):
    """Chaînes traduisibles d'un bloc JSON-LD."""
    if isinstance(o, dict):
        t = o.get('@type')
        for k, v in o.items():
            yield from chaines_json(v, t, k)
    elif isinstance(o, list):
        for v in o:
            yield from chaines_json(v, parent_type, cle)
    elif isinstance(o, str) and cle in CLES_JSON:
        if cle == 'name' and parent_type in TYPES_SANS_NOM:
            return
        if a_du_texte(o) and not o.startswith(('http', '/')):
            yield o


def blocs_json(src, arbre):
    for n in descendants(arbre.racine):
        if n.tag == 'script' and n.attrs.get('type') == 'application/ld+json':
            yield n.fin_ouvrante, n.debut_fermante, src[n.fin_ouvrante:n.debut_fermante]


def lire(f):
    return open(IA / f, 'rb').read().decode('utf-8').replace('\r\n', '\n')


def extraire():
    vus, liste = {}, []
    for f in PAGES:
        src = lire(f)
        unites, arbre = unites_html(src)
        textes = [norm(t) for _, _, t in unites]
        for _, _, brut in blocs_json(src, arbre):
            textes += [norm(t) for t in chaines_json(json.loads(brut))]
        for t in textes:
            if t and t not in vus:
                vus[t] = f
                liste.append({'fr': t, 'page': f})
    DOSSIER.mkdir(exist_ok=True)
    json.dump(liste, open(DOSSIER / 'fr.json', 'w', encoding='utf-8'), ensure_ascii=False, indent=0)
    mots = sum(len(re.sub(r'<[^>]+>', ' ', x['fr']).split()) for x in liste)
    print(len(liste), 'textes uniques,', mots, 'mots environ')
    par_page = {}
    for x in liste:
        par_page[x['page']] = par_page.get(x['page'], 0) + 1
    for k, v in par_page.items():
        print('  %4d  %s' % (v, k))


def chaines_js(js):
    """Chaînes littérales d'un script : [(debut, fin, guillemet, contenu)], commentaires et expressions régulières ignorés."""
    out, i, n = [], 0, len(js)
    dernier = ''
    while i < n:
        c = js[i]
        if c == '/' and js[i + 1:i + 2] == '/':
            j = js.find('\n', i)
            i = n if j < 0 else j
        elif c == '/' and js[i + 1:i + 2] == '*':
            j = js.find('*/', i + 2)
            i = n if j < 0 else j + 2
        elif c in '\'"`':
            j = i + 1
            while j < n and js[j] != c:
                j += 2 if js[j] == chr(92) else 1
            out.append((i + 1, j, c, js[i + 1:j]))
            i = j + 1
            dernier = c
        elif c == '/' and dernier in '(,=:[!&|?{};\n' + '':
            j, classe = i + 1, False
            while j < n and (js[j] != '/' or classe):
                if js[j] == chr(92):
                    j += 1
                elif js[j] == '[':
                    classe = True
                elif js[j] == ']':
                    classe = False
                elif js[j] == '\n':
                    break
                j += 1
            i = j + 1
            dernier = '/'
        else:
            if not c.isspace():
                dernier = c
            i += 1
    return out


def lisible(t):
    return bool(re.search(r'[àâäçéèêëîïôöùûüœÀÉÈÊÇ…’]', t) or re.search(r"[A-Za-zÀ-ÿ]{3,} [A-Za-zÀ-ÿ'’]{2,}", t))
