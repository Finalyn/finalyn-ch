# Version anglaise de finalyn.ch/ia

Le site est en français (version par défaut, `/ia/`) et en anglais (`/ia/en/`).
Les pages anglaises sont **générées** à partir des pages françaises : ne jamais les modifier à la main.

## Après une modification d'une page française

```
python ia/outils/generer_en.py generer     # réécrit ia/en/ à partir des pages FR et des traductions
python ia/outils/controler_en.py           # scripts, données structurées, liens, restes de français
```

Si `generer` annonce des « textes sans traduction », ils sont listés dans `i18n/manquants.json` et restent en français dans la page anglaise. Pour les traduire :

- une correction ou un petit ajout : l'écrire dans `SURCHARGES` en haut de `generer_en.py` (clé = texte français exact) ;
- beaucoup de nouveaux textes : relancer `python ia/outils/i18n.py extraire`, puis traduire les nouveaux éléments en suivant `i18n/CONSIGNES.md` (règles et glossaire).

## Nouvelle page

1. Ajouter la page française (dans `services/` ou `solutions/`, elle est prise automatiquement ; ailleurs, l'ajouter à `PAGES` dans `i18n.py`).
2. `python ia/outils/generer_en.py preparer` : ajoute le lien FR/EN et les balises hreflang à la page française.
3. Traduire, puis `generer` et `controler_en.py`, puis mettre à jour `sitemap.xml`.

## Ce qui n'est pas traduit

- Le blog (articles en français uniquement pour l'instant) : la version anglaise y renvoie.
- La page d'annulation de rendez-vous (`api/cancel.php`) et l'e-mail reçu par l'équipe.

Le chatbot et l'e-mail de confirmation de rendez-vous suivent la langue de la page (`lang` envoyé par le navigateur).

Ce dossier est bloqué côté serveur (`.htaccess`).
