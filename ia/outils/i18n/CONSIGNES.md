# Translation brief: finalyn.ia website, French to English

You are translating website copy for **finalyn.ia**, an AI agency based in Rolle (Vaud, Switzerland). It trains teams, advises management and implements AI systems (AI agents, automation, integrations) for SMEs, freelancers, individuals and private schools. The English version of the site is generated automatically from your translations, string by string.

## What you receive and what you return

A JSON file containing an array of objects: `{"n": 12, "type": "html" | "js", "fr": "..."}`.

Write a JSON file with the **same array, same order, same length**, each object becoming `{"n": 12, "en": "..."}`. Nothing else in the file. It must be valid JSON (check it by loading it with Python before you finish).

## Hard rules (a broken rule breaks the page)

1. **Keep every HTML tag and attribute exactly as it is**, in the same order: `<strong>`, `<span class="accent">`, `<a href="...">`, `<br>`, `<time ...>`. Translate only the visible text between the tags. Never add, remove or rename a tag. Do not translate `href`, `class`, `id` values.
2. **Keep HTML entities** as written: `&nbsp;`, `&amp;`, `&#039;`, `&rarr;`, `&middot;`, `&quot;`. If the French has `&nbsp;` before `?` or `:` (French typography), drop that non-breaking space in English, since English has no space before `?` or `:`.
3. **Do not introduce a raw double quote `"`** in the visible text. Use single quotes or rephrase. (Double quotes that are part of a tag attribute stay.)
4. **No em dash and no en dash** anywhere (`—`, `–`). Use a comma, a colon, a full stop or brackets.
5. **Never mention a price, a rate or an amount of money** that is not in the French. Never add a claim, a number or a fact. Never remove one either. Keep every figure exactly.
6. Strings of `"type": "js"` come from JavaScript. Some are not text at all (CSS class names like `uc-msg user`, positions like `center center`, selectors, code). **If a string is not human-readable copy, return it unchanged.** If it is a mix of markup and text, translate the text only. Keep JavaScript escapes such as `\n` and ` ` untouched.
7. If a string is a proper noun, a brand, a product name, a person's name, an e-mail address, a phone number or a place that keeps its name in English, return it unchanged (`finalyn.ia`, `Finalyn`, `bexio`, `n8n`, `Microsoft 365`, `Rolle`, `Vaud`, `Jack Guisolan`...). `Suisse` becomes `Switzerland`, `Genève` becomes `Geneva`.
8. Keep leading and trailing punctuation and the general shape: a title stays a title (no final full stop added), a label stays short. A French title ending with ` ?` ends with `?` in English.

## Style

- **British English** spelling (organisation, programme, specialise, colour).
- Plain, direct, warm. Short sentences. The French uses "vous": use "you". The French uses "on" and "nous" for the agency: use "we".
- Translate the meaning, not word for word. It must read as if written in English by a small Swiss agency talking to business owners, not like marketing filler. No "unlock", "leverage", "seamless", "cutting-edge", "empower", "delve".
- Do not make it longer than the French. Buttons and menu labels must stay as short as the original.

## Glossary (use these exact terms, for consistency across the whole site)

| French | English |
|---|---|
| Former / Conseiller / Implémenter (the three service pillars) | Train / Advise / Implement |
| Formation (menu, service) | Training |
| Conseil, Conseil IA (the service) | Consulting, AI consulting |
| Implémentation | Implementation |
| Formation en entreprise | Company training |
| Formation individuelle | One-to-one training |
| Formation pour écoles privées / Formation écoles privées | Training for private schools |
| Agents IA | AI agents |
| Workflows | Workflows |
| Intégrations | Integrations |
| Sur mesure | Bespoke |
| Audit gratuit / Audit gratuit de 30 minutes | Free audit / Free 30-minute audit |
| Réserver l'audit gratuit / Réservez un audit | Book the free audit / Book an audit |
| Prendre rendez-vous / Planifier un appel | Book a call |
| Services / Équipe / Blog / FAQ | Services / Team / Blog / FAQ |
| Qui vous accompagne | Who you'll work with |
| Quel est votre besoin ? | What do you need? |
| Ce qu'on a déjà livré | What we've already delivered |
| Compatible avec vos outils | Works with your tools |
| Vos données. Vos règles. | Your data. Your rules. |
| cas d'usage | use case(s) |
| PME | SMEs (singular: an SME) |
| indépendants | freelancers |
| particuliers | individuals |
| dirigeant / direction | owner or manager / management |
| équipes | teams |
| école privée | private school |
| corps enseignant / enseignants | teaching staff / teachers |
| étudiants | students |
| charte d'usage (de l'IA) | AI usage policy |
| EMS | care home |
| cabinet | firm (practice) |
| Suisse romande | French-speaking Switzerland |
| francophonie | French-speaking countries |
| nLPD | Swiss data protection act (nFADP) |
| RGPD | GDPR |
| devis | quote |
| facture / relance | invoice / payment reminder |
| comptabilité | accounting |
| logiciel métier | industry software |
| feuille de route / roadmap | roadmap |
| mise en production / mise en service | go-live |
| sans engagement | no commitment |
| en visio | by video call |
| sur site | on site |
| CFC (Certificat fédéral de capacité) | Swiss federal vocational diploma (CFC) |
| dessinateur en bâtiment | architectural draughtsman |
| médiamaticien | mediamatics specialist |
| Mentions légales / Confidentialité | Legal notice / Privacy |
| Tous droits réservés | All rights reserved |
| En savoir plus / Lire | Learn more / Read |
| Question précédente / Modifier mes réponses | Previous question / Change my answers |
| Notre recommandation | Our recommendation |

A client of the agency is described on the site as "un cabinet de conseil B2B": always "a B2B consulting firm", never a name.
