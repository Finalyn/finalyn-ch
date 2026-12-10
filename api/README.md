# Assistant finalyn.ia · proxy Claude (Haiku)

Le chatbot du site parle à Claude **Haiku** via ce petit proxy PHP. La clef API
reste **côté serveur** : elle n'apparaît jamais dans le navigateur.

```
Navigateur (chat)  ->  POST /api/chat.php  ->  API Claude (Anthropic)
                         (détient la clef,        claude-haiku-4-5
                          garde-fous, prompt)
```

## Mise en route (Infomaniak ou tout hébergement PHP 8+)

1. **Récupérer une clef API** sur console.anthropic.com (commence par `sk-ant-...`).
2. **Déposer la clef**, au choix :
   - copier `config.example.php` en `config.php` et y coller la clef ; **ou**
   - définir la variable d'environnement `ANTHROPIC_API_KEY` (recommandé si dispo).
3. **Mettre les fichiers en ligne** : tout le dossier `api/` doit être servi par PHP.
   Sur Infomaniak, PHP est actif par défaut.
4. **Tester** : ouvrir le site, cliquer sur la bulle de chat, poser une question.

> `config.php` et `api/.cache/` sont dans `.gitignore` : ils ne sont jamais
> committés. Ne partagez jamais la clef.

## Important

- **Ne fonctionne pas avec `python -m http.server`** (Python n'exécute pas le PHP).
  En local, il faut `php -S localhost:8000` à la racine du site, ou tester
  directement sur l'hébergement.
- Prérequis : **PHP 8.0+** (utilise `str_ends_with`) avec l'extension `curl`.

## Garde-fous déjà en place (dans `chat.php`)

- **Clef jamais exposée** au navigateur.
- **Jamais de tarif** et **jamais de tiret cadratin** (règles éditoriales, dans le prompt système).
- **Limitation de débit** : 25 messages / 10 min par IP.
- **Longueur** : 1000 caractères max par message, 12 messages d'historique max.
- **Réponses courtes** : `max_tokens = 600`.
- **Origine** : seules les requêtes depuis finalyn.com / finalyn.ch (et localhost) sont acceptées.
- **Sujet** : l'assistant reste sur finalyn.ia, l'IA/automatisation et la prise de rendez-vous ; il invite à l'audit gratuit.
- **Confidentialité** : ne demande pas de données sensibles ; mention ajoutée dans la politique de confidentialité.

## Réglages rapides

Tout est en haut de `chat.php` (constantes `FINALYN_*`) : modèle, longueur,
limites de débit. Le **prompt système** (identité, faits, garde-fous) est le
bloc `$system` dans le même fichier.

## Back-office (dossier `admin/`)

Tableau de bord relié à la même base SQLite (`api/.data/finalyn.sqlite`) :
réservations, 30 dernières conversations, stats site & blog.

- **Accès** : `https://finalyn.ch/admin/` puis connexion.
- **Mot de passe** : champ `admin_password` (ou `admin_password_hash`) dans `api/config.php`.
- **E-mail des réservations** : champ `notify_email` dans `api/config.php`.

Modules :
- **Réservations** : le calendrier du site enregistre les RDV (via `api/book.php`) et envoie
  **deux e-mails** : une notification à `notify_email` (vous) et une **confirmation au client**.
  L'expéditeur est `from_email` (doit appartenir à votre domaine). L'admin peut annuler, déplacer, marquer
  fait + bloquer des jours/créneaux.
  Les jours bloqués/complets sont grisés sur le calendrier public (via `api/availability.php`).
- **Liens de rendez-vous** : `finalyn.ch/rdv` est le lien commun (une heure n'est proposée que si
  toutes les personnes reliées sont libres). Chaque prénom saisi dans Calendrier > Agendas reliés a
  aussi son lien, `finalyn.ch/rdv/<prénom>` (ex. `/rdv/jack`) : le `.htaccess` le renvoie vers
  `/?avec=jack#rdv`, `availability.php?avec=jack` ne tient compte que de son agenda et de ses
  rendez-vous, et `book.php` enregistre `avec` dans la réservation. Sur ce lien, le client choisit 30 min ou 1 h
  (`&duree=60`, colonne `duree`) ; les chevauchements se calculent sur les vraies heures de début et de fin. Une réservation commune bloque
  tout le monde ; celle d'une personne bloque cette personne et le lien commun.
- **Déplacer ou annuler** (depuis le 10 déc. 2026) : le lien « Déplacer ou annuler » des e-mails ouvre
  `api/gerer.php` (l'ancienne adresse `api/cancel.php` y mène aussi). Ouvrir la page ne change rien :
  l'annulation se fait au clic sur le bouton (POST), pour que les messageries qui ouvrent les liens toutes
  seules n'annulent plus rien. « Déplacer le rendez-vous » ouvre le calendrier du site en mode déplacer
  (`/?deplacer=<id>&t=<jeton>`, lu par `assets/site.js`) : `availability.php?sauf=<id>&t=<jeton>` libère le
  créneau actuel, `deplacer.php` enregistre le nouveau, avec les mêmes règles qu'une réservation.
  L'équipe déplace depuis l'admin (bouton « Déplacer » : n'importe quelle heure à venir, sauf sur un
  autre rendez-vous). Dans les deux cas (`deplacement.php`) : même lien Meet, l'événement Google est
  déplacé (PATCH, sans e-mail de Google), le client reçoit l'e-mail « déplacé » avec l'invitation, et
  l'équipe une copie. Le rendez-vous garde son identifiant d'agenda (colonne `ics_uid`, l'UID d'origine) :
  l'invitation remplace l'ancienne dans l'agenda du client au lieu d'en ajouter une. Les copies de nos
  rendez-vous dans les agendas reliés (même UID, ou `rdv-<id>@finalyn.ch`, ou `<événement>@google.com`)
  ne bloquent rien quand elles sont périmées (annulé, ou déplacé depuis) : l'ancien créneau se libère
  tout de suite, sans attendre la relecture de l'agenda.
- **Agendas reliés** : relus au plus toutes les minutes (`FINALYN_AGENDA_TTL` dans `agendas.php`),
  le reste du délai vient du service d'agenda lui-même (Google, iCloud...).
- **Google Meet** (`google.php`, admin Calendrier > « Google Meet ») : chaque réservation reçoit son
  propre lien Meet. Le site crée l'événement dans le Google Agenda de la personne du rendez-vous
  (API Google Calendar, `conferenceData`), qui en est l'hôte ; lien commun ou personne sans compte :
  le compte par défaut. Le client et l'équipe sont invités sans e-mail de Google (`sendUpdates=none`) :
  ce sont les e-mails du site qui portent le lien (client, équipe, invitation .ics, calendrier
  « Rendez-vous Finalyn »). Sans compte relié, ou si Google ne répond pas, la réservation passe quand
  même et le lien s'envoie depuis l'admin (« Envoyer le Meet » / « Renvoyer le Meet », avec copie à
  l'équipe ; on peut aussi y coller un lien Zoom ou Teams). Annuler retire l'événement Google.
  Secrets : ID client et code secret de l'application Google (`google_client_id` /
  `google_client_secret` dans `config.php`, sinon saisis dans l'admin) et jeton de chaque compte,
  en base. Adresse de retour à déclarer chez Google : `https://finalyn.ch/admin/google.php`.
- **Fait et remerciement** : « Fait » ouvre une fenêtre : envoyer ou non l'e-mail de remerciement,
  qui le signe (photo et rôle, `mail-img/personne-<prénom>.png`), un mot personnel, et le bouton
  « Prendre un prochain rendez-vous » vers le lien de la personne qui signe (jamais le lien commun,
  qui est celui du premier appel). « Aperçu » montre l'e-mail sans l'envoyer. Les rendez-vous passés
  des 30 derniers jours restent à clore sous la liste.
- **Conversations** : chaque échange du chat est journalisé (`api/chat.php` -> base) et consultable.
- **Stats** : pages vues (traceur `api/track.php` déclenché par `assets/consent.js`,
  uniquement si le visiteur accepte la mesure d'audience), top pages et top articles de blog.

Tout cela nécessite **PHP 8+ avec SQLite (PDO)**, standard sur Infomaniak. Le dossier
`api/.data/` (la base) et `api/config.php` ne sont jamais committés.
