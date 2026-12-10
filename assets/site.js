/* Finalyn : petits comportements communs à toutes les pages. */
(function () {
  // Le bouton WhatsApp flottant est caché quand le bas de page est à l'écran (WhatsApp y est déjà)
  // et sur le héros de l'accueil, pour laisser la place au bouton « Prendre un rendez-vous ».
  // Sur les pages intérieures, il est visible dès le haut sur ordinateur ; sur téléphone et tablette,
  // il reste caché sur le premier écran. Demandes de Jack du 9 déc.
  var bouton = document.querySelector('.wa-flottant');
  if (!bouton) return;
  var pied = document.querySelector('.fin-pied');
  var heros = document.querySelector('.hero-nav');
  var petitEcran = window.matchMedia('(max-width: 980px)');
  function maj() {
    var enHaut = (heros || petitEcran.matches) && window.scrollY < window.innerHeight * 0.6;
    var surPied = pied && pied.getBoundingClientRect().top < window.innerHeight - 40;
    bouton.classList.toggle('est-cache', enHaut || !!surPied);
  }
  window.addEventListener('scroll', maj, { passive: true });
  window.addEventListener('resize', maj);
  maj();
})();

(function () {
  // Sommaire des articles : la section en cours de lecture est surlignée.
  var liens = document.querySelectorAll('.sommaire a');
  if (!liens.length || !('IntersectionObserver' in window)) return;
  var parAncre = {};
  liens.forEach(function (a) { parAncre[a.getAttribute('href').slice(1)] = a; });
  var titres = Array.prototype.map.call(liens, function (a) { return document.getElementById(a.getAttribute('href').slice(1)); }).filter(Boolean);
  function marquer() {
    var courant = titres[0];
    titres.forEach(function (t) { if (t.getBoundingClientRect().top < window.innerHeight * 0.35) courant = t; });
    liens.forEach(function (a) { a.classList.remove('est-lu'); });
    if (courant && parAncre[courant.id]) parAncre[courant.id].classList.add('est-lu');
  }
  window.addEventListener('scroll', marquer, { passive: true });
  marquer();
})();

(function () {
  // Menu déroulant « Services » : s'ouvre au survol (CSS) et au clic ou au clavier (ici), se ferme avec Échap
  // ou en cliquant ailleurs.
  var bouton = document.querySelector('.nav-bouton');
  if (!bouton) return;
  function fermer() { bouton.setAttribute('aria-expanded', 'false'); }
  bouton.addEventListener('click', function (e) {
    e.stopPropagation();
    bouton.setAttribute('aria-expanded', bouton.getAttribute('aria-expanded') === 'true' ? 'false' : 'true');
  });
  document.addEventListener('click', function (e) { if (!bouton.parentNode.contains(e.target)) fermer(); });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && bouton.getAttribute('aria-expanded') === 'true') { fermer(); bouton.focus(); }
  });
})();

(function () {
  // Prise de rendez-vous : tous les boutons « Prendre un rendez-vous » (.btn-rdv, [data-rdv]) et l'adresse #rdv
  // ouvrent cette fenêtre. Elle reprend le serveur du calendrier de l'ancien site, tel quel :
  //   api/availability.php  jours ouverts, créneaux, jours bloqués ou complets, heures déjà prises
  //   api/book.php          enregistre le rendez-vous et envoie les deux e-mails (à l'équipe et au client)
  // Sans JavaScript, le bouton mène au bas de page (e-mail, téléphone, WhatsApp).
  var script = document.currentScript;
  var racine = script ? script.src.replace(/assets\/site\.js.*$/, '') : '/';
  // le serveur des rendez-vous (dossier api/ du dépôt finalyn-ch, sous /ia/api jusqu'au 10 déc. 2026)
  var API = '/api/';
  var en = (document.documentElement.lang || '').toLowerCase().indexOf('en') === 0;
  var locale = en ? 'en-GB' : 'fr-CH';
  var T = en ? {
    fermer: 'Close', sur: 'First call with Finalyn', surAvec: function (n) { return 'Meeting with ' + n; },
    titre: 'Thirty minutes to know where to start.', titreAvec: 'Let’s find a time that suits you.',
    durees: 'Length of the meeting',
    duree: '30 min', visio: 'Video call', fuseau: 'Zurich time',
    texte: 'We go over your tasks and your tools. No commitment.',
    jour: 'Choose a day', avant: 'Previous month', apres: 'Next month', semaine: ['M', 'T', 'W', 'T', 'F', 'S', 'S'],
    aide: 'Pick a day to see the free times.', heures: 'Free times on ', aucune: 'No free time left on this day.',
    changer: 'Change the time', prenom: 'First name', nom: 'Last name', email: 'Work e-mail', societe: 'Company',
    confirmer: 'Confirm the call', envoi: 'Sending…',
    note: 'Your details are only used to organise this call. ', confid: 'Privacy',
    fait: "It's booked.", faitTexte: function (p, q) { return p + ', your call is confirmed for ' + q + ' (Zurich time).'; },
    faitNote: 'A confirmation e-mail is on its way. The video call link will follow shortly before.',
    ajouter: 'Add to my calendar',
    depTitre: 'Move your call.',
    depTexte: function (q) { return 'It is planned for ' + q + '. Pick a new time: the old one is freed as soon as you confirm.'; },
    depAvant: function (q) { return 'Instead of ' + q + '.'; },
    depConfirmer: 'Move to this time', depFait: "It's moved.",
    depFaitTexte: function (p, q) { return (p ? p + ', your' : 'Your') + ' call is moved to ' + q + ' (Zurich time).'; },
    depFaitNote: 'An e-mail with the new time is on its way, with the invitation to update your calendar.',
    echec: 'The booking did not go through. Please try again, or write to contact@finalyn.com.',
    reseau: 'No connection right now. Please try again in a moment.', a: ' at '
  } : {
    fermer: 'Fermer', sur: 'Premier appel avec Finalyn', surAvec: function (n) { return 'Rendez-vous avec ' + n; },
    titre: 'Trente minutes pour savoir par où commencer.', titreAvec: 'Trouvons un moment qui vous arrange.',
    durees: 'Durée du rendez-vous',
    duree: '30 min', visio: 'En visio', fuseau: 'Heure de Zurich',
    texte: 'On fait le point sur vos tâches et vos outils. Sans engagement.',
    jour: 'Choisissez un jour', avant: 'Mois précédent', apres: 'Mois suivant', semaine: ['L', 'M', 'M', 'J', 'V', 'S', 'D'],
    aide: 'Choisissez un jour pour voir les heures libres.', heures: 'Heures libres le ', aucune: 'Plus aucune heure libre ce jour-là.',
    changer: "Changer l'heure", prenom: 'Prénom', nom: 'Nom', email: 'E-mail professionnel', societe: 'Entreprise',
    confirmer: 'Confirmer le rendez-vous', envoi: 'Envoi…',
    note: 'Vos coordonnées servent uniquement à organiser ce rendez-vous. ', confid: 'Confidentialité',
    fait: "C'est réservé.", faitTexte: function (p, q) { return p + ', votre rendez-vous est confirmé pour le ' + q + ' (heure de Zurich).'; },
    faitNote: 'Un e-mail de confirmation vient de partir. Le lien de la visio suit peu avant le rendez-vous.',
    ajouter: 'Ajouter à mon agenda',
    depTitre: 'Déplacez votre rendez-vous.',
    depTexte: function (q) { return 'Il est prévu le ' + q + '. Choisissez un nouveau créneau : l\'ancien se libère dès que vous confirmez.'; },
    depAvant: function (q) { return 'Au lieu du ' + q + '.'; },
    depConfirmer: 'Déplacer à ce créneau', depFait: "C'est déplacé.",
    depFaitTexte: function (p, q) { return (p ? p + ', votre' : 'Votre') + ' rendez-vous est déplacé au ' + q + ' (heure de Zurich).'; },
    depFaitNote: 'Un e-mail avec la nouvelle heure vient de partir, avec l\'invitation pour mettre votre agenda à jour.',
    echec: "La réservation n'a pas abouti. Réessayez, ou écrivez-nous à contact@finalyn.com.",
    reseau: 'Connexion impossible pour le moment. Réessayez dans un instant.', a: ' à '
  };
  var DELAI = 12 * 3600 * 1000;   // au moins une demi-journée à l'avance, comme le vérifie book.php
  var dispo = { days: [1, 2, 3, 4, 5], slots: ['08:00', '09:00', '10:00', '11:00', '14:00', '15:00', '16:00', '17:00'], blocked: {}, taken: {} };
  var charge = null, chargeA = 0;
  // Lien d'une personne : finalyn.ch/rdv/jack mène ici avec ?avec=jack (voir .htaccess). Seuls son agenda et
  // ses rendez-vous comptent, et le rendez-vous est pris avec elle. Un nom inconnu : le calendrier commun.
  var avec = '';
  try { avec = (new URLSearchParams(location.search).get('avec') || '').toLowerCase().replace(/[^a-z0-9-]/g, '').slice(0, 60); } catch (e) {}
  var avecNom = avec ? majuscule(avec.replace(/-/g, ' ')) : '';   // remplacé par le prénom exact dès la réponse du serveur
  var avecPage = avec;
  // Déplacer un rendez-vous : la page « Gérer mon rendez-vous » (api/gerer.php) mène ici avec ?deplacer=<id>&t=<jeton>.
  // La fenêtre garde la personne et la durée du rendez-vous, son créneau actuel ne compte pas (api/availability.php
  // avec &sauf=), et le nouveau créneau s'enregistre par api/deplacer.php, sans redemander les coordonnées.
  var deplacement = null, erreurDeplacement = '';
  var PHOTOS = { jack: 'assets/equipe/jack-guisolan.webp', tania: 'assets/equipe/tania-monla.jpg' };
  // Sur le lien d'une personne, ce n'est plus le premier appel : le client choisit 30 min ou 1 h (book.php accepte ces deux)
  var DUREES = [30, 60], duree = 30;
  function dureeTxt(m) { return m >= 60 ? (m / 60) + ' h' : m + ' min'; }
  var boite, vue, jourChoisi, heureChoisie, dernierFocus;

  function el(tag, attrs, enfants) {
    var n = document.createElement(tag);
    for (var k in attrs || {}) {
      if (k === 'texte') n.textContent = attrs[k];
      else if (k === 'html') n.innerHTML = attrs[k];
      else n.setAttribute(k, attrs[k]);
    }
    (enfants || []).forEach(function (c) { if (c) n.appendChild(c); });
    return n;
  }
  function dateDe(s) { var p = String(s).split('-'); return new Date(+p[0], +p[1] - 1, +p[2]); }
  function ymd(d) { return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
  function majuscule(s) { return s.charAt(0).toUpperCase() + s.slice(1); }
  function longue(d) { return new Intl.DateTimeFormat(locale, { weekday: 'long', day: 'numeric', month: 'long' }).format(d); }

  // l'instant réel d'une heure de Zurich (les créneaux sont donnés à l'heure suisse, où que soit le visiteur)
  function instantZurich(d, hhmm) {
    var p = hhmm.split(':');
    var utc = Date.UTC(d.getFullYear(), d.getMonth(), d.getDate(), +p[0], +p[1]);
    try {
      var f = new Intl.DateTimeFormat('en-GB', { timeZone: 'Europe/Zurich', hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' });
      var x = {};
      f.formatToParts(new Date(utc)).forEach(function (q) { x[q.type] = +q.value; });
      var vu = Date.UTC(x.year, x.month - 1, x.day, x.hour, x.minute);
      return utc - (vu - utc);
    } catch (e) { return new Date(d.getFullYear(), d.getMonth(), d.getDate(), +p[0], +p[1]).getTime(); }
  }
  function heuresLibres(d) {
    var prises = dispo.taken[ymd(d)] || [];
    var actuelle = deplacement && deplacement.date === ymd(d) ? deplacement.time : '';
    return dispo.slots.filter(function (h) { return prises.indexOf(h) === -1 && h !== actuelle && instantZurich(d, h) > Date.now() + DELAI; });
  }
  function jourOuvert(d) {
    var iso = d.getDay() === 0 ? 7 : d.getDay();
    return dispo.days.indexOf(iso) !== -1 && !dispo.blocked[ymd(d)] && heuresLibres(d).length > 0;
  }

  // les disponibilités sont relues à chaque ouverture, au plus une fois par minute
  function chargerDispo() {
    if (charge && Date.now() - chargeA < 60000) return charge;
    chargeA = Date.now();
    var url = API + 'availability.php';
    var opts = { headers: { Accept: 'application/json' }, cache: 'no-store' };
    var pour = duree;
    var q = [];
    if (avec) q.push('avec=' + encodeURIComponent(avec), 'duree=' + duree);
    if (deplacement) q.push('sauf=' + deplacement.id, 't=' + deplacement.t);
    charge = fetch(url + (q.length ? '?' + q.join('&') : ''), opts)
      .then(function (r) {
        if (r.status === 404 && avec) {   // personne de ce nom : on propose le calendrier de toute l'équipe
          avec = ''; avecNom = ''; enTete();
          return fetch(url, opts).then(function (r2) { return r2.json(); });
        }
        return r.json();
      })
      .then(function (d) {
        if (pour !== duree) return;   // réponse pour l'autre durée, arrivée après un changement : ignorée
        if (avec && d.avec && d.avec.nom) { avecNom = d.avec.nom; enTete(); }
        if (Array.isArray(d.days) && d.days.length) dispo.days = d.days;
        if (Array.isArray(d.slots) && d.slots.length) dispo.slots = d.slots;
        dispo.blocked = {};
        (d.blocked || []).forEach(function (x) { dispo.blocked[x] = true; });
        dispo.taken = d.taken || {};
      })
      .catch(function () { /* serveur injoignable : on garde les réglages habituels, book.php tranchera */ });
    return charge;
  }

  var ICONES = {
    fermer: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 6l12 12M18 6 6 18"/></svg>',
    duree: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>',
    visio: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="6" width="13" height="12" rx="3"/><path d="m16 10 5-3v10l-5-3"/></svg>',
    fuseau: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 2.6 3.8 5.6 3.8 9s-1.3 6.4-3.8 9c-2.5-2.6-3.8-5.6-3.8-9S9.5 5.6 12 3z"/></svg>',
    gauche: '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M10 4 6 8l4 4"/></svg>',
    droite: '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m6 4 4 4-4 4"/></svg>',
    ok: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>'
  };

  // haut de la fenêtre : toute l'équipe, ou la personne du lien (sa photo si on l'a)
  function enTete() {
    if (!boite) return;
    var photos = avec ? (PHOTOS[avec] ? [PHOTOS[avec]] : []) : [PHOTOS.jack, PHOTOS.tania];
    var v = boite.querySelector('.team-faces');
    v.innerHTML = '';
    photos.forEach(function (src) { v.appendChild(el('img', { src: racine + src, alt: '', width: 38, height: 38 })); });
    v.style.display = photos.length ? '' : 'none';
    var dep = deplacement && !deplacement.fini ? deplacement : null;
    boite.querySelector('.rdv-sur').textContent = avec ? T.surAvec(avecNom) : T.sur;
    boite.querySelector('.rdv-titre').textContent = dep ? T.depTitre : avec ? T.titreAvec : T.titre;
    var texte = boite.querySelector('.rdv-texte');
    texte.textContent = dep ? T.depTexte(longue(dateDe(dep.date)) + T.a + dep.time) : T.texte;
    texte.style.display = avec && !dep ? 'none' : '';      // « Sans engagement » : seulement le premier appel
    var dureeLi = boite.querySelector('.rdv-details li');
    dureeLi.lastChild.textContent = dep ? dureeTxt(duree) : T.duree;
    dureeLi.style.display = avec && !dep ? 'none' : '';    // la durée : le choix 30 min / 1 h la montre
    var choixDuree = boite.querySelector('.rdv-durees');
    choixDuree.hidden = !avec || !!dep;                    // un rendez-vous déplacé garde sa durée
    choixDuree.querySelectorAll('button').forEach(function (b) { b.setAttribute('aria-checked', +b.getAttribute('data-duree') === duree ? 'true' : 'false'); });
  }

  // 30 min ou 1 h : les heures libres changent (une heure prend deux demi-heures), on les relit
  function choisirDuree(m) {
    if (m === duree) return;
    duree = m;
    enTete();
    charge = null;
    chargerDispo().then(function () { if (jourChoisi) choisirJour(jourChoisi); else dessinerMois(); });
  }

  function construire() {
    var visages = el('span', { 'class': 'team-faces' });
    var durees = el('div', { 'class': 'rdv-durees', role: 'radiogroup', 'aria-label': T.durees, hidden: '' }, DUREES.map(function (m) {
      var b = el('button', { type: 'button', role: 'radio', 'class': 'rdv-duree', 'data-duree': m, texte: dureeTxt(m) });
      b.addEventListener('click', function () { choisirDuree(m); });
      return b;
    }));
    var details = el('ul', { 'class': 'rdv-details' }, ['duree', 'visio', 'fuseau'].map(function (k) {
      return el('li', { html: ICONES[k] + '<span></span>' });
    }));
    ['duree', 'visio', 'fuseau'].forEach(function (k, i) { details.children[i].lastChild.textContent = T[k]; });

    var choix = el('section', { 'class': 'rdv-etape rdv-choix', 'aria-labelledby': 'rdv-jour' }, [
      el('div', { 'class': 'rdv-haut' }, [
        el('h3', { 'class': 'rdv-etape-titre', id: 'rdv-jour', texte: T.jour }),
        el('div', { 'class': 'rdv-mois' }, [
          el('button', { type: 'button', 'class': 'rdv-fleche', 'data-dir': '-1', 'aria-label': T.avant, html: ICONES.gauche }),
          el('span', { 'class': 'rdv-mois-nom', 'aria-live': 'polite' }),
          el('button', { type: 'button', 'class': 'rdv-fleche', 'data-dir': '1', 'aria-label': T.apres, html: ICONES.droite })
        ])
      ]),
      el('div', { 'class': 'rdv-semaine', 'aria-hidden': 'true' }, T.semaine.map(function (j) { return el('span', { texte: j }); })),
      el('div', { 'class': 'rdv-jours' }),
      el('div', { 'class': 'rdv-creneaux', 'aria-live': 'polite' }, [
        el('p', { 'class': 'rdv-creneaux-titre', texte: T.aide }),
        el('div', { 'class': 'rdv-heures' })
      ])
    ]);

    function champ(nom, label, type, auto) {
      return el('label', { 'class': 'rdv-champ' }, [
        el('span', { texte: label }),
        el('input', { type: type, name: nom, autocomplete: auto, required: '', maxlength: nom === 'email' ? 160 : 100 })
      ]);
    }
    var formulaire = el('form', { 'class': 'rdv-etape rdv-form', hidden: '' }, [
      el('button', { type: 'button', 'class': 'rdv-retour', html: ICONES.gauche + '<span></span>' }),
      el('p', { 'class': 'rdv-recap' }),
      el('p', { 'class': 'rdv-avant', hidden: '' }),
      el('div', { 'class': 'rdv-duo' }, [champ('firstname', T.prenom, 'text', 'given-name'), champ('lastname', T.nom, 'text', 'family-name')]),
      champ('email', T.email, 'email', 'email'),
      champ('company', T.societe, 'text', 'organization'),
      el('p', { 'class': 'rdv-erreur', role: 'alert', hidden: '' }),
      el('button', { type: 'submit', 'class': 'rdv-valider', texte: T.confirmer }),
      el('p', { 'class': 'rdv-note' }, [document.createTextNode(T.note),
        el('a', { href: racine + (en ? 'en/' : '') + 'confidentialite', texte: T.confid })])
    ]);
    formulaire.querySelector('.rdv-retour span').textContent = T.changer;

    var fait = el('div', { 'class': 'rdv-etape rdv-fait', hidden: '', role: 'status' }, [
      el('span', { 'class': 'rdv-fait-icone', html: ICONES.ok }),
      el('h3', { 'class': 'rdv-etape-titre', texte: T.fait, tabindex: '-1' }),
      el('p', { 'class': 'rdv-fait-texte' }),
      el('p', { 'class': 'rdv-fait-note', texte: T.faitNote }),
      el('div', { 'class': 'rdv-fait-actions' }, [
        // le fichier agenda du rendez-vous : le téléphone ou l'ordinateur propose de l'enregistrer
        el('a', { 'class': 'rdv-ajouter', href: '#', hidden: '', texte: T.ajouter }),
        el('button', { type: 'button', 'class': 'rdv-fin', texte: T.fermer })
      ])
    ]);

    boite = el('dialog', { 'class': 'rdv', 'aria-labelledby': 'rdv-titre', lang: en ? 'en' : 'fr' }, [
      el('div', { 'class': 'rdv-carte' }, [
        el('button', { type: 'button', 'class': 'rdv-fermer', 'aria-label': T.fermer, html: ICONES.fermer }),
        el('aside', { 'class': 'rdv-infos' }, [
          visages,
          el('p', { 'class': 'rdv-sur', texte: T.sur }),
          el('h2', { 'class': 'rdv-titre', id: 'rdv-titre', texte: T.titre }),
          durees,
          details,
          el('p', { 'class': 'rdv-texte', texte: T.texte })
        ]),
        el('div', { 'class': 'rdv-corps' }, [choix, formulaire, fait])
      ])
    ]);
    document.body.appendChild(boite);
    enTete();

    boite.querySelector('.rdv-fermer').addEventListener('click', fermer);
    fait.querySelector('.rdv-fin').addEventListener('click', fermer);
    boite.addEventListener('click', function (e) { if (e.target === boite) fermer(); });   // clic sur le fond
    boite.addEventListener('close', apresFermeture);
    choix.querySelectorAll('.rdv-fleche').forEach(function (b) {
      b.addEventListener('click', function () {
        vue = new Date(vue.getFullYear(), vue.getMonth() + +b.getAttribute('data-dir'), 1);
        dessinerMois();
      });
    });
    formulaire.querySelector('.rdv-retour').addEventListener('click', function () { etape('choix'); });
    formulaire.addEventListener('submit', envoyer);
  }

  function etape(nom) {
    ['choix', 'form', 'fait'].forEach(function (k) { boite.querySelector('.rdv-' + k).hidden = k !== nom; });
    boite.querySelector('.rdv-carte').setAttribute('data-etape', nom);
  }

  function dessinerMois() {
    var aujourdhui = new Date(); aujourdhui.setHours(0, 0, 0, 0);
    var ceMois = new Date(aujourdhui.getFullYear(), aujourdhui.getMonth(), 1);
    if (vue < ceMois) vue = ceMois;
    var limite = new Date(ceMois.getFullYear(), ceMois.getMonth() + 6, 1);   // six mois d'avance au plus
    boite.querySelector('.rdv-mois-nom').textContent = majuscule(new Intl.DateTimeFormat(locale, { month: 'long', year: 'numeric' }).format(vue));
    boite.querySelector('[data-dir="-1"]').disabled = vue.getTime() <= ceMois.getTime();
    boite.querySelector('[data-dir="1"]').disabled = new Date(vue.getFullYear(), vue.getMonth() + 1, 1) >= limite;
    var grille = boite.querySelector('.rdv-jours');
    grille.innerHTML = '';
    var decalage = (new Date(vue.getFullYear(), vue.getMonth(), 1).getDay() + 6) % 7;
    for (var i = 0; i < decalage; i++) grille.appendChild(el('span'));
    var fin = new Date(vue.getFullYear(), vue.getMonth() + 1, 0).getDate();
    for (var j = 1; j <= fin; j++) {
      var d = new Date(vue.getFullYear(), vue.getMonth(), j);
      var b = el('button', { type: 'button', 'class': 'rdv-jour', texte: j, 'aria-label': longue(d) });
      if (d < aujourdhui || !jourOuvert(d)) b.disabled = true;
      if (d.getTime() === aujourdhui.getTime()) b.classList.add('est-aujourdhui');
      if (jourChoisi && d.getTime() === jourChoisi.getTime()) { b.classList.add('est-choisi'); b.setAttribute('aria-pressed', 'true'); }
      (function (d) { b.addEventListener('click', function () { choisirJour(d); }); })(d);
      grille.appendChild(b);
    }
  }

  function choisirJour(d) {
    jourChoisi = d; heureChoisie = null;
    dessinerMois();
    var libres = heuresLibres(d);
    boite.querySelector('.rdv-creneaux-titre').textContent = libres.length ? T.heures + longue(d) : T.aucune;
    var liste = boite.querySelector('.rdv-heures');
    liste.innerHTML = '';
    libres.forEach(function (h) {
      var b = el('button', { type: 'button', 'class': 'rdv-heure', texte: h });
      b.addEventListener('click', function () { choisirHeure(h); });
      liste.appendChild(b);
    });
    boite.querySelector('.rdv-creneaux').classList.add('est-ouvert');
  }

  function choisirHeure(h) {
    heureChoisie = h;
    var dep = deplacement && !deplacement.fini ? deplacement : null;
    boite.querySelector('.rdv-recap').textContent = majuscule(longue(jourChoisi)) + ' · ' + h + ' · ' + (avec || dep ? dureeTxt(duree) : T.duree);
    var avant = boite.querySelector('.rdv-avant');
    avant.hidden = !dep;
    if (dep) avant.textContent = T.depAvant(longue(dateDe(dep.date)) + T.a + dep.time);
    // déplacer : les coordonnées sont déjà connues, on ne les redemande pas
    var f = boite.querySelector('.rdv-form');
    f.querySelectorAll('.rdv-duo, .rdv-form > .rdv-champ, .rdv-note').forEach(function (n) { n.style.display = dep ? 'none' : ''; });
    f.querySelectorAll('input').forEach(function (i) { i.disabled = !!dep; });
    var valider = f.querySelector('.rdv-valider');
    valider.textContent = dep ? T.depConfirmer : T.confirmer;
    boite.querySelector('.rdv-erreur').hidden = true;
    etape('form');
    var cible = dep ? valider : f.querySelector('input[name="firstname"]');
    setTimeout(function () { cible.focus(); }, 60);
  }

  function envoyer(e) {
    e.preventDefault();
    var f = e.target;
    var v = function (n) { return f.querySelector('[name="' + n + '"]').value.trim(); };
    var bouton = f.querySelector('.rdv-valider');
    var erreur = f.querySelector('.rdv-erreur');
    var dep = deplacement && !deplacement.fini ? deplacement : null;
    var etiquette = dep ? T.depConfirmer : T.confirmer;
    erreur.hidden = true;
    bouton.disabled = true; bouton.textContent = T.envoi;
    fetch(API + (dep ? 'deplacer.php' : 'book.php'), {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(dep ? { id: dep.id, t: dep.t, date: ymd(jourChoisi), time: heureChoisie } : {
        firstname: v('firstname'), lastname: v('lastname'), email: v('email'), company: v('company'),
        date: ymd(jourChoisi), time: heureChoisie, message: '', lang: en ? 'en' : 'fr', avec: avec, duree: avec ? duree : undefined })
    }).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (d) { return { ok: r.ok, statut: r.status, d: d }; });
    }).then(function (r) {
      bouton.disabled = false; bouton.textContent = etiquette;
      if (r.ok && r.d && r.d.ok) {
        // l'heure est prise : on la retire pour la suite
        (dispo.taken[ymd(jourChoisi)] = dispo.taken[ymd(jourChoisi)] || []).push(heureChoisie);
        var quand = longue(jourChoisi) + T.a + heureChoisie;
        boite.querySelector('.rdv-fait .rdv-etape-titre').textContent = dep ? T.depFait : T.fait;
        boite.querySelector('.rdv-fait-texte').textContent = dep ? T.depFaitTexte(dep.prenom, quand) : T.faitTexte(v('firstname'), quand);
        boite.querySelector('.rdv-fait-note').textContent = dep ? T.depFaitNote : T.faitNote;
        if (dep) dep.fini = true;   // à la fermeture, la fenêtre redevient celle d'une nouvelle réservation
        var ajouter = boite.querySelector('.rdv-ajouter');
        var lienIcs = r.d.ics && /^https:\/\/finalyn\.ch\//.test(r.d.ics) ? r.d.ics : '';
        ajouter.href = lienIcs || '#';
        ajouter.hidden = !lienIcs;
        etape('fait');
        boite.querySelector('.rdv-fait .rdv-etape-titre').focus();
        f.reset();
      } else {
        if (r.statut === 409) {   // jour ou heure pris entre-temps : on les retire avant que le visiteur en choisisse un autre
          (dispo.taken[ymd(jourChoisi)] = dispo.taken[ymd(jourChoisi)] || []).push(heureChoisie);
          choisirJour(jourChoisi);
        }
        erreur.textContent = (r.d && r.d.error) || T.echec;
        erreur.hidden = false;
      }
    }).catch(function () {
      bouton.disabled = false; bouton.textContent = etiquette;
      erreur.textContent = T.reseau;
      erreur.hidden = false;
    });
  }

  function ouvrir() {
    if (!boite) construire();
    if (boite.open) return;
    dernierFocus = document.activeElement;
    jourChoisi = heureChoisie = null;
    var auj = new Date();
    vue = new Date(auj.getFullYear(), auj.getMonth(), 1);
    boite.querySelector('.rdv-creneaux').classList.remove('est-ouvert');
    boite.querySelector('.rdv-creneaux-titre').textContent = erreurDeplacement || T.aide;
    erreurDeplacement = '';
    boite.querySelector('.rdv-heures').innerHTML = '';
    enTete();
    etape('choix');
    dessinerMois();
    document.documentElement.classList.add('rdv-ouvert');
    boite.showModal();
    chargerDispo().then(function () {
      // si ce mois n'a plus aucun jour libre, on montre directement le suivant
      var d = new Date(); d.setHours(0, 0, 0, 0);
      var finMois = new Date(d.getFullYear(), d.getMonth() + 1, 0);
      var libre = false;
      for (; d <= finMois; d.setDate(d.getDate() + 1)) if (jourOuvert(d)) { libre = true; break; }
      if (!libre && !jourChoisi) vue = new Date(vue.getFullYear(), vue.getMonth() + 1, 1);
      if (jourChoisi) choisirJour(jourChoisi); else dessinerMois();
    });
  }
  function fermer() { if (boite && boite.open) boite.close(); }
  function apresFermeture() {
    document.documentElement.classList.remove('rdv-ouvert');
    if (deplacement && deplacement.fini) {   // rendez-vous déplacé : retour à la prise de rendez-vous de la page
      deplacement = null;
      avec = avecPage; avecNom = avec ? majuscule(avec.replace(/-/g, ' ')) : ''; duree = DUREES[0];
      charge = null;
      enTete();
    }
    if (location.hash === '#rdv') history.replaceState(null, '', location.pathname + location.search);
    if (dernierFocus && dernierFocus.focus) dernierFocus.focus();
  }

  window.finalynOpenCal = ouvrir;

  // Téléphone et tablette : pas de survol. Un toucher sur « Prendre un rendez-vous » joue d'abord
  // l'animation de la pastille, puis ouvre la fenêtre ; on peut aussi glisser la pastille vers la
  // droite : au-delà de la moitié, le rendez-vous s'ouvre, sinon elle revient en place.
  var pointeur = 'mouse', finGlisse = 0;
  var lent = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  function remettre(btn) {
    btn.classList.remove('est-actif', 'glisse');
    btn.style.removeProperty('--p');
    var s = btn.querySelector('.cta-slider');
    if (s) s.style.width = '';
  }
  function lancer(btn) {
    btn.classList.add('est-actif');
    setTimeout(function () {
      ouvrir();
      setTimeout(function () { remettre(btn); }, 600);
    }, lent ? 0 : 380);
  }
  document.addEventListener('pointerdown', function (e) {
    pointeur = e.pointerType || 'mouse';
    if (pointeur === 'mouse') return;
    var btn = e.target.closest && e.target.closest('a.btn-rdv');
    var pastille = btn && btn.querySelector('.cta-slider');
    if (!pastille || btn.classList.contains('est-actif')) return;
    var x0 = e.clientX, y0 = e.clientY, w0 = pastille.offsetWidth, max = btn.clientWidth - 10, glisse = false;
    function bouge(ev) {
      var dx = ev.clientX - x0, dy = ev.clientY - y0;
      if (!glisse) {
        if (Math.abs(dy) > 12 && Math.abs(dy) > Math.abs(dx)) return fin();     // l'utilisateur fait défiler la page
        if (Math.abs(dx) < 8) return;
        glisse = true;
        btn.classList.add('glisse');
      }
      var w = Math.max(w0, Math.min(max, w0 + dx));
      pastille.style.width = w + 'px';
      btn.style.setProperty('--p', ((w - w0) / Math.max(1, max - w0)).toFixed(3));
    }
    function fin() {
      document.removeEventListener('pointermove', bouge);
      document.removeEventListener('pointerup', fin);
      document.removeEventListener('pointercancel', fin);
      if (!glisse) return;
      finGlisse = Date.now();
      var p = parseFloat(btn.style.getPropertyValue('--p')) || 0;
      btn.classList.remove('glisse');
      if (p > .5) {
        pastille.style.width = '';
        btn.style.removeProperty('--p');
        lancer(btn);
      } else {
        remettre(btn);
      }
    }
    document.addEventListener('pointermove', bouge, { passive: true });
    document.addEventListener('pointerup', fin);
    document.addEventListener('pointercancel', fin);
  }, { passive: true });

  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a.btn-rdv, [data-rdv], a[href="#rdv"]');
    if (!a || e.ctrlKey || e.metaKey || e.shiftKey) return;
    e.preventDefault();
    if (Date.now() - finGlisse < 600) return;              // le glissé a déjà décidé
    if (pointeur !== 'mouse' && e.detail !== 0 && a.querySelector('.cta-slider')) {
      if (!a.classList.contains('est-actif')) lancer(a);   // toucher : l'animation, puis la fenêtre
      return;
    }
    ouvrir();
  });
  function depuisAdresse() { if (location.hash === '#rdv') ouvrir(); }
  window.addEventListener('hashchange', depuisAdresse);

  var depId = '', depT = '';
  try {
    var sp = new URLSearchParams(location.search);
    depId = (sp.get('deplacer') || '').replace(/\D/g, '').slice(0, 12);
    depT = (sp.get('t') || '').toLowerCase().replace(/[^a-f0-9]/g, '').slice(0, 64);
  } catch (e) {}
  if (depId && depT) {
    // le jeton ne reste pas dans l'adresse (historique, partage)
    try { history.replaceState(null, '', location.pathname + '#rdv'); } catch (e) {}
    fetch(API + 'deplacer.php?id=' + depId + '&t=' + depT, { headers: { Accept: 'application/json' }, cache: 'no-store' })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) { return { ok: r.ok, d: d }; }); })
      .then(function (r) {
        if (r.ok && r.d && r.d.ok) {
          deplacement = { id: +depId, t: depT, date: r.d.date, time: r.d.time, prenom: r.d.firstname || '' };
          avec = r.d.avec || ''; avecNom = r.d.avec_nom || ''; duree = +r.d.duree || DUREES[0];
          charge = null;
        } else {
          erreurDeplacement = (r.d && r.d.error) || T.echec;
        }
        ouvrir();
      })
      .catch(function () { erreurDeplacement = T.reseau; ouvrir(); });
  } else {
    depuisAdresse();
  }
})();
