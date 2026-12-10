<?php
require __DIR__ . '/boot.php';
require_once __DIR__ . '/../api/mail.php';
require_once __DIR__ . '/../api/agendas.php';
require_once __DIR__ . '/../api/abonnement.php';
require_once __DIR__ . '/../api/google.php';

// ---------- Actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $back = 'calendar.php' . (!empty($_POST['m']) ? '?m=' . urlencode($_POST['m']) : '');
    if (!finalyn_csrf_ok($_POST['csrf'] ?? '')) { admin_flash_set('Session expirée, recommencez.', true); admin_redirect($back); }
    $a = $_POST['action'] ?? '';
    if ($a === 'save_agendas' || $a === 'test_agendas') {
        $back .= '#agendas';
        if ($a === 'save_agendas') {
            // Les lignes du formulaire suivent l'ordre de finalyn_agendas(), plus une ligne vide pour ajouter quelqu'un.
            $anciens = finalyn_agendas();
            $noms = is_array($_POST['nom'] ?? null) ? $_POST['nom'] : [];
            $urls = is_array($_POST['url'] ?? null) ? $_POST['url'] : [];
            $retirer = array_flip(is_array($_POST['retirer'] ?? null) ? $_POST['retirer'] : []);
            $liste = []; $refusees = [];
            foreach ($noms as $i => $nom) {
                $nom = trim(mb_substr((string)$nom, 0, 40));
                $nouvelle = trim((string)($urls[$i] ?? ''));
                $garde = isset($retirer[(string)$i]) ? '' : ($anciens[$i]['url'] ?? '');
                if ($nom === '' && $nouvelle === '' && $garde === '') continue;
                if ($nom === '') $nom = 'Agenda ' . ($i + 1);
                if ($nouvelle !== '') {
                    $ok = finalyn_agenda_url_ok($nouvelle);
                    if ($ok) $garde = $ok; else $refusees[] = $nom;
                }
                $liste[] = ['nom' => $nom, 'url' => $garde];
            }
            finalyn_agendas_save($liste);
        }
        // relecture immediate, pour dire tout de suite si l'adresse marche
        $occ = finalyn_agendas_occupe(time(), time() + 30 * 86400, true);
        $msg = []; $err = false;
        foreach ($occ['etats'] as $e) {
            if (empty($e['relie'])) continue;
            if (!empty($e['ok'])) $msg[] = $e['nom'] . ' : agenda lu, ' . $e['plages'] . ' plage(s) occupée(s) sur les 30 prochains jours.';
            else { $msg[] = $e['nom'] . ' : ' . $e['erreur']; $err = true; }
        }
        if (!empty($refusees)) { $msg[] = 'Adresse refusée pour ' . implode(', ', $refusees) . ' : collez le lien complet, qui commence par https:// ou webcal://.'; $err = true; }
        admin_flash_set(($a === 'save_agendas' ? 'Agendas enregistrés. ' : '') . ($msg ? implode(' ', $msg) : 'Aucun agenda relié.'), $err);
    } elseif ($a === 'nouveau_flux') {
        $back .= '#abonnement';
        finalyn_flux_nouvelle_cle();
        admin_flash_set('Nouveau lien créé : l\'ancien ne marche plus. Chacun doit se réabonner avec le nouveau.');
    } elseif ($a === 'save_destinataires') {
        $back .= '#destinataires';
        $brut = preg_split('/[\s,;]+/', (string)($_POST['destinataires'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        $liste = finalyn_emails_propres($brut);
        $refusees = array_diff(array_map('strtolower', array_map('trim', $brut)), $liste);
        if (!$liste) {
            admin_flash_set('Gardez au moins une adresse : sinon plus personne n\'est prévenu des réservations.', true);
        } else {
            finalyn_equipe_emails_save($liste);
            admin_flash_set('Destinataires enregistrés : ' . implode(', ', $liste) . '.'
                . ($refusees ? ' Adresse(s) ignorée(s), format invalide : ' . implode(', ', $refusees) . '.' : ''), (bool)$refusees);
        }
    } elseif ($a === 'cancel_booking' && !empty($_POST['id'])) {
        $row = $pdo->prepare('SELECT * FROM bookings WHERE id=?'); $row->execute([(int)$_POST['id']]); $row = $row->fetch(PDO::FETCH_ASSOC);
        $pdo->prepare("UPDATE bookings SET status='cancelled' WHERE id=?")->execute([(int)$_POST['id']]);
        if ($row) {
            finalyn_booking_notify('cancel_admin', $row);
            try { finalyn_meet_supprimer($row); } catch (Throwable $e) { error_log('finalyn admin (meet): ' . $e->getMessage()); }
        }
        admin_flash_set('Rendez-vous annulé. Le client a reçu un e-mail pour en reprendre un.');
    } elseif ($a === 'move_booking' && !empty($_POST['id'])) {
        // Deplacer un rendez-vous : meme lien Meet, meme evenement (Google, agenda du client), l'ancien creneau se libere
        require_once __DIR__ . '/../api/deplacement.php';
        $row = $pdo->prepare('SELECT * FROM bookings WHERE id=?'); $row->execute([(int)$_POST['id']]); $row = $row->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['status'] !== 'confirmed') { admin_flash_set('Rendez-vous introuvable, annulé ou déjà fait.', true); admin_redirect($back); }
        $date = trim((string)($_POST['date'] ?? ''));
        $time = substr(trim((string)($_POST['time'] ?? '')), 0, 5);
        if ($date === $row['slot_date'] && $time === $row['slot_time']) { admin_flash_set('C\'est déjà l\'heure de ce rendez-vous : rien n\'a changé.', true); admin_redirect($back); }
        $avecR = finalyn_personne_demandee((string)($row['avec'] ?? ''));
        if ($avecR === null) $avecR = '';
        $dureeR = finalyn_resa_duree($row);
        // l'equipe peut deplacer sur n'importe quelle heure a venir, sauf sur un autre rendez-vous
        $refus = finalyn_creneau_refus($date, $time, $dureeR, $avecR, (int)$row['id'], false);
        if ($refus) { admin_flash_set($refus[0] === 409 ? 'Ce créneau touche un autre rendez-vous : choisissez une autre heure.' : $refus[1], true); admin_redirect($back); }
        // ce que le site aurait refuse (agenda occupe, jour ou creneau bloque) : on le signale sans bloquer
        $ferme = finalyn_creneau_refus($date, $time, $dureeR, $avecR, (int)$row['id'], true);
        appliquer_langue($pdo, $row);
        $prevenir = !empty($_POST['envoyer']);
        $signe = (string)($_POST['signe'] ?? '');
        [$row, $avert] = finalyn_resa_deplacer($row, $date, $time, 'equipe', [
            'prevenir' => $prevenir,
            'note'     => (string)($_POST['note'] ?? ''),
            'signe'    => isset(finalyn_personnes()[$signe]) ? $signe : '',
            'copie'    => !empty($_POST['equipe']),
        ]);
        admin_flash_set('Rendez-vous déplacé au ' . fr_jour_court($date) . ' à ' . $time . '.'
            . ($prevenir ? ' ' . $row['firstname'] . ' a reçu un e-mail avec la nouvelle heure et l\'invitation pour son agenda.' : ' Sans e-mail au client.')
            . ($ferme && $ferme[0] === 409 ? ' À noter : ce créneau était fermé sur le site (agenda occupé, jour ou créneau bloqué).' : '')
            . ($avert ? ' Attention : ' . $avert . ' L\'événement Google garde l\'ancienne heure, déplacez-le à la main.' : ''), (bool)$avert);
    } elseif ($a === 'done_booking' && !empty($_POST['id'])) {
        $row = $pdo->prepare('SELECT * FROM bookings WHERE id=?'); $row->execute([(int)$_POST['id']]); $row = $row->fetch(PDO::FETCH_ASSOC);
        $pdo->prepare("UPDATE bookings SET status='done' WHERE id=?")->execute([(int)$_POST['id']]);
        if ($row && !empty($_POST['envoyer'])) {
            appliquer_langue($pdo, $row);
            $signe = (string)($_POST['signe'] ?? '');
            $ok = finalyn_booking_notify('done', $row, [
                'note'  => (string)($_POST['note'] ?? ''),
                'signe' => isset(finalyn_personnes()[$signe]) ? $signe : '',
                'suite' => !empty($_POST['suite']),
            ]);
            admin_flash_set($ok ? 'Rendez-vous marqué comme fait. ' . $row['firstname'] . ' a reçu l\'e-mail de remerciement.'
                                : 'Rendez-vous marqué comme fait, mais l\'e-mail de remerciement n\'est pas parti : vérifiez l\'envoi des e-mails (config.php).', !$ok);
        } else {
            admin_flash_set('Rendez-vous marqué comme fait, sans e-mail.');
        }
    } elseif ($a === 'send_meet' && !empty($_POST['id'])) {
        // Envoyer (ou renvoyer) au client le lien de la visio : celui du rendez-vous, un nouveau Meet, ou un lien colle
        $row = $pdo->prepare('SELECT * FROM bookings WHERE id=?'); $row->execute([(int)$_POST['id']]); $row = $row->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['status'] === 'cancelled') { admin_flash_set('Rendez-vous introuvable ou annulé.', true); admin_redirect($back); }
        appliquer_langue($pdo, $row);
        $lien = trim((string)($_POST['lien'] ?? ''));
        $nouveau = !empty($_POST['nouveau']) || ($lien === '' && !empty($row['meet']));
        if (!$nouveau && $lien !== '' && $lien !== (string)$row['meet']) {
            $propre = finalyn_meet_lien_ok($lien);
            if ($propre === '') { admin_flash_set('Ce lien n\'est pas valable : collez l\'adresse complète, qui commence par https://.', true); admin_redirect($back); }
            if (!empty($row['meet_event'])) finalyn_meet_supprimer($row); // le Meet cree avant ne sert plus
            $pdo->prepare('UPDATE bookings SET meet = ?, meet_event = NULL, meet_compte = NULL WHERE id = ?')->execute([$propre, (int)$row['id']]);
            $row['meet'] = $propre; $row['meet_event'] = null; $row['meet_compte'] = null;
        } else {
            [$m2, $err] = finalyn_meet_assurer($row, $nouveau);
            if (!$m2) {
                admin_flash_set('Pas de lien Meet : ' . $err . ' Reliez un compte Google (section « Google Meet » plus bas), ou collez un lien dans la fenêtre.', true);
                admin_redirect($back);
            }
        }
        $ok = finalyn_booking_notify('meet', $row);
        if ($ok) {
            $pdo->prepare('UPDATE bookings SET meet_envoye = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), (int)$row['id']]);
            $copie = !empty($_POST['equipe']) && finalyn_meet_copie_equipe($row);
            admin_flash_set('Lien de visio envoyé à ' . $row['firstname'] . ' ' . $row['lastname'] . ' (' . $row['email'] . ')' . ($copie ? ', copie à l\'équipe' : '') . '.');
        } else {
            admin_flash_set('Le lien est prêt (' . finalyn_meet_court($row['meet']) . ') mais l\'e-mail n\'est pas parti : vérifiez l\'envoi des e-mails (config.php).', true);
        }
    } elseif (in_array($a, ['google_client_save', 'google_deconnecter', 'google_defaut', 'google_essai'], true)) {
        $back .= '#google';
        $slug = (string)($_POST['slug'] ?? '');
        $prenom = finalyn_personnes()[$slug] ?? $slug;
        if ($a === 'google_client_save') {
            $id = trim((string)($_POST['google_id'] ?? ''));
            if ($id !== '' && !preg_match('/^[A-Za-z0-9._-]+\.apps\.googleusercontent\.com$/', $id)) {
                admin_flash_set('L\'ID client ressemble à 1234…apps.googleusercontent.com : copiez-le en entier depuis Google Cloud.', true);
            } else {
                finalyn_google_client_save($id, (string)($_POST['google_secret'] ?? ''));
                admin_flash_set(finalyn_google_client() ? 'Application Google enregistrée. Cliquez maintenant sur « Connecter Google » à côté de votre prénom.' : 'Application Google retirée.');
            }
        } elseif ($a === 'google_deconnecter') {
            finalyn_google_deconnecter($slug);
            admin_flash_set('Compte Google de ' . $prenom . ' délié. Ses prochains rendez-vous passent par le compte par défaut, s\'il y en a un.');
        } elseif ($a === 'google_defaut' && isset(finalyn_google_comptes()[$slug])) {
            finalyn_reglage_set('google_defaut', $slug);
            admin_flash_set('Le compte Google de ' . $prenom . ' crée maintenant les Meet du lien commun.');
        } elseif ($a === 'google_essai') {
            // un evenement d'essai demain, sans invites, retire aussitot
            $demain = (new DateTime('tomorrow', new DateTimeZone(FINALYN_GOOGLE_TZ)))->format('Y-m-d');
            [$r, $err] = finalyn_meet_creer(['id' => 0, 'firstname' => 'Essai', 'lastname' => 'Finalyn', 'email' => 'essai@finalyn.ch',
                'company' => '', 'slot_date' => $demain, 'slot_time' => '07:00', 'duree' => 15, 'avec' => $slug], true);
            if ($r) {
                finalyn_meet_supprimer(['meet_event' => $r['event'], 'meet_compte' => $r['compte']]);
                admin_flash_set('Ça marche : Google a créé un lien Meet (' . finalyn_meet_court($r['meet']) . ') avec le compte de ' . (finalyn_personnes()[$r['compte']] ?? $r['compte']) . '. L\'essai a été retiré de l\'agenda.');
            } else {
                admin_flash_set('L\'essai n\'a pas marché : ' . $err, true);
            }
        }
    } elseif ($a === 'block_date' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['date'] ?? '')) {
        $pdo->prepare('INSERT OR IGNORE INTO blocked_dates (slot_date, created_at) VALUES (?,?)')->execute([$_POST['date'], gmdate('Y-m-d H:i:s')]);
        admin_flash_set('Jour bloqué.');
    } elseif ($a === 'unblock_date' && !empty($_POST['date'])) {
        $pdo->prepare('DELETE FROM blocked_dates WHERE slot_date=?')->execute([$_POST['date']]);
        admin_flash_set('Jour débloqué.');
    } elseif ($a === 'block_slot' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['date'] ?? '') && preg_match('/^\d{2}:\d{2}$/', $_POST['time'] ?? '')) {
        $pdo->prepare('INSERT OR IGNORE INTO blocked_slots (slot_date, slot_time, created_at) VALUES (?,?,?)')->execute([$_POST['date'], $_POST['time'], gmdate('Y-m-d H:i:s')]);
        admin_flash_set('Créneau bloqué : ' . fr_jour_court($_POST['date']) . ' à ' . $_POST['time'] . '.');
    } elseif ($a === 'unblock_slot' && !empty($_POST['date']) && !empty($_POST['time'])) {
        $pdo->prepare('DELETE FROM blocked_slots WHERE slot_date=? AND slot_time=?')->execute([$_POST['date'], $_POST['time']]);
        admin_flash_set('Créneau débloqué.');
    } elseif ($a === 'save_avail') {
        $days = isset($_POST['days']) && is_array($_POST['days']) ? array_values(array_map('intval', $_POST['days'])) : [];
        $slots = [];
        foreach (preg_split('/[\s,]+/', (string)($_POST['slots'] ?? '')) as $t) {
            $t = trim($t);
            if (preg_match('/^\d{1,2}:\d{2}$/', $t)) { $slots[] = sprintf('%02d:%s', (int)substr($t, 0, strpos($t, ':')), substr($t, strpos($t, ':') + 1)); }
        }
        $dur = max(5, (int)($_POST['duration'] ?? 30));
        if (!$days) $days = [1,2,3,4,5];
        if (!$slots) $slots = finalyn_avail_default()['slots'];
        finalyn_avail_save(['days' => $days, 'slots' => $slots, 'duration' => $dur]);
        admin_flash_set('Disponibilités enregistrées.');
    }
    admin_redirect($back);
}

// ---------- Mois affiche ----------
$m = $_GET['m'] ?? gmdate('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $m)) $m = gmdate('Y-m');
$year = (int)substr($m, 0, 4); $month = (int)substr($m, 5, 2);
$firstTs = mktime(0, 0, 0, $month, 1, $year);
$daysInMonth = (int)date('t', $firstTs);
$startCol = ((int)date('N', $firstTs)) - 1; // 0=lundi
$prevM = date('Y-m', mktime(0, 0, 0, $month - 1, 1, $year));
$nextM = date('Y-m', mktime(0, 0, 0, $month + 1, 1, $year));
$frMonths = ['', 'janvier','février','mars','avril','mai','juin','juillet','août','septembre','octobre','novembre','décembre'];
$todayStr = gmdate('Y-m-d');

$avail = finalyn_avail();
$slotCount = max(1, count($avail['slots']));

// Donnees du mois
$like = sprintf('%04d-%02d-%%', $year, $month);
$counts = $pdo->prepare("SELECT slot_date, COUNT(*) c FROM bookings WHERE status!='cancelled' AND slot_date LIKE ? GROUP BY slot_date");
$counts->execute([$like]); $counts = $counts->fetchAll(PDO::FETCH_KEY_PAIR);
$blk = $pdo->prepare("SELECT slot_date FROM blocked_dates WHERE slot_date LIKE ?");
$blk->execute([$like]); $blocked = array_flip($blk->fetchAll(PDO::FETCH_COLUMN));

// Reservations a venir (table sous le calendrier)
$bk = $pdo->prepare("SELECT * FROM bookings WHERE status='confirmed' AND slot_date >= ? ORDER BY slot_date, slot_time");
$bk->execute([$todayStr]); $upcoming = $bk->fetchAll(PDO::FETCH_ASSOC);
// Passes des 30 derniers jours, pas encore marques comme faits : pour envoyer le merci apres coup
$bk = $pdo->prepare("SELECT * FROM bookings WHERE status='confirmed' AND slot_date < ? AND slot_date >= ? ORDER BY slot_date DESC, slot_time DESC");
$bk->execute([$todayStr, gmdate('Y-m-d', strtotime('-30 days'))]); $aClore = $bk->fetchAll(PDO::FETCH_ASSOC);
$gPret = finalyn_google_client() && finalyn_google_defaut() !== '';

/** « lun. 14 déc. à 10:00 · 30 min · avec Jack · claire@… » */
function resa_resume($b, $personnes, $avail) {
    return fr_jour_court($b['slot_date']) . ' à ' . $b['slot_time'] . ' · ' . finalyn_duree_txt((int)$b['duree'] ?: (int)$avail['duration'])
        . (!empty($b['avec']) ? ' · avec ' . ($personnes[$b['avec']] ?? ucfirst($b['avec'])) : ' · premier appel') . ' · ' . $b['email'];
}
/** Etat de la visio sous le creneau : le lien et s'il a ete envoye. */
function meet_etat($b) {
    if (empty($b['meet'])) return '<span class="sous meet-etat">Pas encore de lien de visio</span>';
    return '<span class="sous meet-etat"><a href="' . h($b['meet']) . '" target="_blank" rel="noopener">' . h(finalyn_meet_court($b['meet'])) . '</a>'
        . (!empty($b['meet_envoye']) ? ' · envoyé le ' . h(heure_suisse($b['meet_envoye'])) : ' · pas encore envoyé') . '</span>';
}
/** « 10.12 à 13:28 », heure suisse, depuis une date UTC de la base. */
function heure_suisse($utc) {
    try { return (new DateTime($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Zurich'))->format('d.m à H:i'); }
    catch (Throwable $e) { return (string)$utc; }
}
/** Langue choisie dans la fenêtre : appliquée au rendez-vous et gardée pour ses prochains e-mails. */
function appliquer_langue($pdo, &$row) {
    $l = (string)($_POST['lang'] ?? '');
    if (!$row || !in_array($l, ['fr', 'en'], true) || $l === (($row['lang'] ?? 'fr') === 'en' ? 'en' : 'fr')) return;
    $pdo->prepare('UPDATE bookings SET lang = ? WHERE id = ?')->execute([$l, (int)$row['id']]);
    $row['lang'] = $l;
}
/** Choix de la langue de l'e-mail dans une fenêtre : par défaut, celle dans laquelle le client a réservé. */
function choix_langue($id, $b) {
    $en = (($b['lang'] ?? 'fr') === 'en');
    return '<div><label for="' . h($id) . '">Langue de l\'e-mail</label>'
        . '<select id="' . h($id) . '" name="lang">'
        . '<option value="fr"' . ($en ? '' : ' selected') . '>Français</option>'
        . '<option value="en"' . ($en ? ' selected' : '') . '>English</option></select>'
        . '<p class="field-help">Par défaut, la langue dans laquelle ' . h($b['firstname'])
        . ' a réservé, ou la dernière choisie ici : elle est gardée pour les prochains e-mails de ce rendez-vous.</p></div>';
}

$bs = $pdo->prepare("SELECT slot_date, slot_time FROM blocked_slots WHERE slot_date >= ? ORDER BY slot_date, slot_time");
$bs->execute([$todayStr]); $blockedSlots = $bs->fetchAll(PDO::FETCH_ASSOC);

// Agendas relies : etat de chacun (lecture en cache, relue au plus toutes les minutes)
$agendas = finalyn_agendas();
$personnes = finalyn_personnes();   // [mot du lien => prenom] : un lien de rendez-vous chacun, cree tout seul
$agEtats = finalyn_agendas_occupe(time(), time() + 30 * 86400)['etats'];
$tzAff = new DateTimeZone(FINALYN_AGENDA_TZ);
$joursCourts = [1 => 'lun.', 2 => 'mar.', 3 => 'mer.', 4 => 'jeu.', 5 => 'ven.', 6 => 'sam.', 7 => 'dim.'];
function agenda_plage_txt($p, $tz, $jours) {
    $d = (new DateTime('@' . $p[0]))->setTimezone($tz);
    $f = (new DateTime('@' . $p[1]))->setTimezone($tz);
    $memeJour = $d->format('Y-m-d') === $f->format('Y-m-d') || ($f->format('H:i') === '00:00' && $p[1] - $p[0] <= 86400);
    if ($d->format('H:i') === '00:00' && $f->format('H:i') === '00:00') {
        return $jours[(int)$d->format('N')] . ' ' . $d->format('d.m') . ($p[1] - $p[0] > 86400 ? ' au ' . (clone $f)->modify('-1 day')->format('d.m') : '') . ', toute la journée';
    }
    return $jours[(int)$d->format('N')] . ' ' . $d->format('d.m') . ' ' . $d->format('H:i') . '–' . ($memeJour ? '' : $f->format('d.m') . ' ') . $f->format('H:i');
}
function agenda_il_y_a($ts) {
    if (!$ts) return '';
    $s = max(0, time() - $ts);
    if ($s < 90) return 'à l\'instant';
    if ($s < 3600) return 'il y a ' . round($s / 60) . ' min';
    if ($s < 86400) return 'il y a ' . round($s / 3600) . ' h';
    return 'il y a ' . round($s / 86400) . ' jour(s)';
}

admin_header('calendar', 'Calendrier');
flash_render();
?>
<div class="adm-block">
  <div class="adm-bloc-tete">
    <h2>Rendez-vous à venir</h2>
    <a class="btn" href="#liens">Liens à partager</a>
  </div>
  <?php if (!$upcoming): ?>
    <div class="card"><p class="adm-empty" style="margin:0">Aucun rendez-vous à venir.</p></div>
  <?php else: ?>
  <div class="adm-table-wrap">
    <table class="adm-table">
      <thead><tr><th>Créneau</th><th>Personne</th><th class="cache-mobile">Contact</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($upcoming as $b): ?>
        <tr id="rdv-<?= (int)$b['id'] ?>">
          <td><strong><?= h(fr_jour_court($b['slot_date'])) ?></strong><span class="sous"><?= h($b['slot_time']) ?><?= !empty($b['avec']) ? ' · ' . h(finalyn_duree_txt((int)$b['duree'] ?: $avail['duration'])) . ' · avec ' . h($personnes[$b['avec']] ?? ucfirst($b['avec'])) : '' ?></span>
            <?= meet_etat($b) ?></td>
          <td><?= h($b['firstname'] . ' ' . $b['lastname']) ?><span class="sous"><?= h($b['company']) ?><?= ($b['lang'] ?? '') === 'en' ? ' · en anglais' : '' ?></span></td>
          <td class="cache-mobile"><a href="mailto:<?= h($b['email']) ?>"><?= h($b['email']) ?></a>
            <?php if (trim((string)$b['message']) !== ''): ?><span class="sous" title="<?= h($b['message']) ?>">« <?= h(mb_strimwidth((string)$b['message'], 0, 70, '…')) ?> »</span><?php endif; ?></td>
          <td>
            <div class="adm-actions">
              <button class="btn" type="button" data-ouvrir="meet-<?= (int)$b['id'] ?>"><?= !empty($b['meet_envoye']) ? 'Renvoyer le Meet' : 'Envoyer le Meet' ?></button>
              <button class="btn" type="button" data-ouvrir="deplacer-<?= (int)$b['id'] ?>">Déplacer</button>
              <button class="btn ghost" type="button" data-ouvrir="fait-<?= (int)$b['id'] ?>">Fait</button>
              <form method="post" onsubmit="return confirm('Annuler ce rendez-vous ? <?= h(addslashes($b['firstname'])) ?> recevra un e-mail pour en reprendre un.');"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="m" value="<?= h($m) ?>"><input type="hidden" name="action" value="cancel_booking"><input type="hidden" name="id" value="<?= (int)$b['id'] ?>"><button class="btn danger" type="submit">Annuler</button></form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
  <?php if ($aClore): ?>
    <h3 class="adm-sous-titre">Passés, à clore</h3>
    <p class="field-help">Rendez-vous des 30 derniers jours pas encore marqués comme faits. « Fait » envoie l'e-mail de remerciement, ou rien si vous décochez l'envoi (client absent, par exemple).</p>
    <div class="adm-table-wrap" style="margin-top:12px">
      <table class="adm-table">
        <tbody>
        <?php foreach ($aClore as $b): ?>
          <tr id="rdv-<?= (int)$b['id'] ?>">
            <td><strong><?= h(fr_jour_court($b['slot_date'])) ?></strong><span class="sous"><?= h($b['slot_time']) ?><?= !empty($b['avec']) ? ' · avec ' . h($personnes[$b['avec']] ?? ucfirst($b['avec'])) : '' ?></span></td>
            <td><?= h($b['firstname'] . ' ' . $b['lastname']) ?><span class="sous"><?= h($b['company']) ?></span></td>
            <td><div class="adm-actions"><button class="btn ghost" type="button" data-ouvrir="fait-<?= (int)$b['id'] ?>">Fait</button></div></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<?php foreach ($upcoming as $b): ?>
  <dialog class="adm-dialog" id="meet-<?= (int)$b['id'] ?>" aria-labelledby="meet-<?= (int)$b['id'] ?>-titre">
    <form method="post" class="adm-form" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="m" value="<?= h($m) ?>"><input type="hidden" name="action" value="send_meet"><input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
      <div>
        <h3 class="adm-dialog-titre" id="meet-<?= (int)$b['id'] ?>-titre">Lien de visio pour <?= h($b['firstname'] . ' ' . $b['lastname']) ?></h3>
        <p class="field-help"><?= h(resa_resume($b, $personnes, $avail)) ?></p>
      </div>
      <div>
        <label for="meet-<?= (int)$b['id'] ?>-lien">Lien de la visio</label>
        <input type="text" inputmode="url" id="meet-<?= (int)$b['id'] ?>-lien" name="lien" value="<?= h($b['meet'] ?? '') ?>" spellcheck="false"
               placeholder="Vide : un lien Google Meet est créé tout seul">
        <p class="field-help"><?= !empty($b['meet']) ? 'Le lien actuel. Collez-en un autre (Zoom, Teams…) pour le remplacer.' : 'Laissez vide pour créer un Google Meet' . ($gPret ? ' (compte Google de ' . h($personnes[finalyn_google_compte_pour((string)($b['avec'] ?? ''))] ?? '') . ')' : '') . ', ou collez un lien Zoom, Teams…' ?></p>
      </div>
      <?php if (!empty($b['meet'])): ?>
        <label class="adm-check"><input type="checkbox" name="nouveau" value="1"> Créer un nouveau lien Google Meet à la place</label>
      <?php endif; ?>
      <?= choix_langue('meet-' . (int)$b['id'] . '-lang', $b) ?>
      <label class="adm-check"><input type="checkbox" name="equipe" value="1" checked> Envoyer aussi une copie à l'équipe</label>
      <p class="field-help" style="margin-top:-8px"><?= h(implode(', ', finalyn_equipe_emails())) ?></p>
      <div class="adm-actions">
        <button class="btn dark" type="submit"><?= !empty($b['meet_envoye']) ? 'Renvoyer' : 'Envoyer' ?> à <?= h($b['firstname']) ?></button>
        <button class="btn" type="submit" formaction="apercu.php" formtarget="_blank" name="apercu" value="meet">Aperçu</button>
        <button class="btn" type="button" data-fermer>Fermer</button>
      </div>
    </form>
  </dialog>
<?php endforeach; ?>

<?php foreach ($upcoming as $b):
  $bid = (int)$b['id'];
  $signeDefaut = isset($personnes[(string)$b['avec']]) ? (string)$b['avec'] : (string)(array_key_first($personnes) ?? ''); ?>
  <dialog class="adm-dialog" id="deplacer-<?= $bid ?>" aria-labelledby="deplacer-<?= $bid ?>-titre">
    <form method="post" class="adm-form" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="m" value="<?= h($m) ?>"><input type="hidden" name="action" value="move_booking"><input type="hidden" name="id" value="<?= $bid ?>">
      <div>
        <h3 class="adm-dialog-titre" id="deplacer-<?= $bid ?>-titre">Déplacer le rendez-vous de <?= h($b['firstname'] . ' ' . $b['lastname']) ?></h3>
        <p class="field-help"><?= h(resa_resume($b, $personnes, $avail)) ?></p>
      </div>
      <div class="adm-row2">
        <div>
          <label for="deplacer-<?= $bid ?>-date">Nouveau jour</label>
          <input type="date" id="deplacer-<?= $bid ?>-date" name="date" value="<?= h($b['slot_date']) ?>" min="<?= h($todayStr) ?>" required>
        </div>
        <div>
          <label for="deplacer-<?= $bid ?>-heure">Nouvelle heure</label>
          <input type="time" id="deplacer-<?= $bid ?>-heure" name="time" value="<?= h($b['slot_time']) ?>" step="300" required>
        </div>
      </div>
      <p class="field-help" style="margin-top:-8px">Heure suisse. N'importe quelle heure à venir, sauf sur un autre rendez-vous. Le lien de la visio ne change pas, l'événement Google se déplace, et l'ancien créneau se libère sur le site.</p>
      <label class="adm-check"><input type="checkbox" name="envoyer" value="1" checked data-bascule="deplacer-<?= $bid ?>-mail"> Prévenir <?= h($b['firstname']) ?> par e-mail (nouvelle heure et invitation pour son agenda)</label>
      <div class="adm-dialog-mail" id="deplacer-<?= $bid ?>-mail">
        <?= choix_langue('deplacer-' . $bid . '-lang', $b) ?>
        <?php if ($personnes): ?>
        <div>
          <label for="deplacer-<?= $bid ?>-signe">Signé par</label>
          <select id="deplacer-<?= $bid ?>-signe" name="signe">
            <?php foreach ($personnes as $slug => $prenom): $fi = finalyn_equipe_fiche($slug); ?>
              <option value="<?= h($slug) ?>" <?= $slug === $signeDefaut ? 'selected' : '' ?>><?= h($fi['nom'] ?? $prenom) ?></option>
            <?php endforeach; ?>
            <option value="">L'équipe Finalyn, sans signature</option>
          </select>
        </div>
        <?php endif; ?>
        <div>
          <label for="deplacer-<?= $bid ?>-note">Un mot personnel (facultatif)</label>
          <textarea id="deplacer-<?= $bid ?>-note" name="note" rows="3" maxlength="2000" style="min-height:0"
                    placeholder="Par exemple : un imprévu de mon côté, merci de votre compréhension."></textarea>
          <p class="field-help">Ajouté tel quel dans l'e-mail, après l'annonce de la nouvelle heure.</p>
        </div>
      </div>
      <label class="adm-check"><input type="checkbox" name="equipe" value="1" checked> Prévenir aussi l'équipe (avec l'invitation mise à jour)</label>
      <div class="adm-actions">
        <button class="btn dark" type="submit">Déplacer</button>
        <button class="btn" type="submit" formaction="apercu.php" formtarget="_blank" name="apercu" value="deplace">Aperçu de l'e-mail</button>
        <button class="btn" type="button" data-fermer>Fermer</button>
      </div>
    </form>
  </dialog>
<?php endforeach; ?>

<?php foreach (array_merge($upcoming, $aClore) as $b):
  $signeDefaut =isset($personnes[(string)$b['avec']]) ? (string)$b['avec'] : (string)(array_key_first($personnes) ?? ''); ?>
  <dialog class="adm-dialog" id="fait-<?= (int)$b['id'] ?>" aria-labelledby="fait-<?= (int)$b['id'] ?>-titre">
    <form method="post" class="adm-form" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="m" value="<?= h($m) ?>"><input type="hidden" name="action" value="done_booking"><input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
      <div>
        <h3 class="adm-dialog-titre" id="fait-<?= (int)$b['id'] ?>-titre">Rendez-vous fait avec <?= h($b['firstname'] . ' ' . $b['lastname']) ?></h3>
        <p class="field-help"><?= h(resa_resume($b, $personnes, $avail)) ?></p>
      </div>
      <label class="adm-check"><input type="checkbox" name="envoyer" value="1" checked data-bascule="fait-<?= (int)$b['id'] ?>-mail"> Envoyer l'e-mail de remerciement à <?= h($b['firstname']) ?></label>
      <div class="adm-dialog-mail" id="fait-<?= (int)$b['id'] ?>-mail">
        <?= choix_langue('fait-' . (int)$b['id'] . '-lang', $b) ?>
        <?php if ($personnes): ?>
        <div>
          <label for="fait-<?= (int)$b['id'] ?>-signe">Signé par</label>
          <select id="fait-<?= (int)$b['id'] ?>-signe" name="signe">
            <?php foreach ($personnes as $slug => $prenom): $fi = finalyn_equipe_fiche($slug); ?>
              <option value="<?= h($slug) ?>" <?= $slug === $signeDefaut ? 'selected' : '' ?>><?= h($fi['nom'] ?? $prenom) ?></option>
            <?php endforeach; ?>
            <option value="">L'équipe Finalyn, sans signature</option>
          </select>
        </div>
        <?php endif; ?>
        <div>
          <label for="fait-<?= (int)$b['id'] ?>-note">Votre message (facultatif)</label>
          <textarea id="fait-<?= (int)$b['id'] ?>-note" name="note" rows="6" maxlength="2000" style="min-height:0"
                    placeholder="Par exemple : merci pour cet échange. Comme convenu, je vous envoie notre proposition d'ici vendredi."></textarea>
          <p class="field-help">Rempli, il remplace le texte de base de l'e-mail : restent seulement « Bonjour <?= h($b['firstname']) ?>, », votre message, le bouton du prochain rendez-vous (si coché) et la signature. Vide, c'est le texte habituel. Une ligne vide sépare deux paragraphes.</p>
        </div>
        <label class="adm-check"><input type="checkbox" name="suite" value="1" checked> Proposer un prochain rendez-vous (lien de la personne qui signe, 30 min ou 1 h)</label>
      </div>
      <div class="adm-actions">
        <button class="btn dark" type="submit">Marquer comme fait</button>
        <button class="btn" type="submit" formaction="apercu.php" formtarget="_blank" name="apercu" value="done">Aperçu de l'e-mail</button>
        <button class="btn" type="button" data-fermer>Fermer</button>
      </div>
    </form>
  </dialog>
<?php endforeach; ?>

<div class="adm-block card" id="liens">
  <h2>Liens de rendez-vous</h2>
  <p class="field-help">Le lien commun ne propose une heure que si toute l'équipe est libre. Le lien d'une personne ne regarde que son agenda et ses rendez-vous : le client prend rendez-vous avec elle seule, et choisit 30 min ou 1 h. Chaque personne ajoutée dans «&nbsp;Agendas reliés&nbsp;» a son lien tout de suite.</p>
  <div class="liens-rdv">
    <div class="lien-rdv">
      <span class="lien-rdv-qui">Toute l'équipe<span>lien commun</span></span>
      <div class="lien-partage"><code id="lien-rdv-commun"><?= h(finalyn_personne_lien('')) ?></code><button class="btn" type="button" data-copier="lien-rdv-commun">Copier</button></div>
    </div>
    <?php foreach ($personnes as $slug => $prenom): ?>
      <div class="lien-rdv">
        <span class="lien-rdv-qui"><?= h($prenom) ?><span>seulement <?= h($prenom) ?></span></span>
        <div class="lien-partage"><code id="lien-rdv-<?= h($slug) ?>"><?= h(finalyn_personne_lien($slug)) ?></code><button class="btn" type="button" data-copier="lien-rdv-<?= h($slug) ?>">Copier</button></div>
      </div>
    <?php endforeach; ?>
  </div>
  <p class="field-help" style="margin-top:12px">Pour un client anglophone, ajoutez /en après finalyn.ch : finalyn.ch/en/rdv<?= $personnes ? ' ou finalyn.ch/en/rdv/' . h(array_key_first($personnes)) : '' ?>.</p>
</div>

<?php
$gClient = finalyn_google_client();
$gComptes = finalyn_google_comptes();
$gDefaut = finalyn_google_defaut();
$gAdmin = json_decode((string)finalyn_reglage('google_client'), true) ?: [];
?>
<div class="adm-block card" id="google">
  <h2>Google Meet</h2>
  <p class="field-help">Chaque rendez-vous reçoit son propre lien Google Meet, créé tout seul à la réservation. Le lien part dans l'e-mail du client et dans celui de l'équipe, et s'ajoute au calendrier « Rendez-vous Finalyn ». Le Meet est créé dans le Google Agenda de la personne du rendez-vous, qui en est l'hôte. Le client et l'équipe y sont invités : ils entrent sans attendre d'être admis. Les rendez-vous du lien commun passent par le compte par défaut.</p>
  <?php if ($gClient): ?>
    <?php if (!$personnes): ?>
      <p class="adm-empty" style="margin-top:14px">Ajoutez d'abord les personnes dans « Agendas reliés » : chacune pourra ensuite relier son compte Google.</p>
    <?php else: ?>
    <div class="google-comptes">
      <?php foreach ($personnes as $slug => $prenom): $c = $gComptes[$slug] ?? null; ?>
        <div class="google-compte">
          <span class="lien-rdv-qui"><?= h($prenom) ?>
            <?php if (!$c): ?>
              <span>Pas relié<?= $gDefaut !== '' ? ' : ses Meet passent par le compte de ' . h($personnes[$gDefaut] ?? $gDefaut) : '' ?></span>
            <?php elseif (!empty($c['erreur'])): ?>
              <span class="google-err"><?= h($c['erreur']) ?></span>
            <?php else: ?>
              <span class="google-ok">Relié<?= $c['email'] !== '' ? ' · ' . h($c['email']) : '' ?><?= $slug === $gDefaut ? ' · compte par défaut' : '' ?></span>
            <?php endif; ?>
          </span>
          <div class="adm-actions">
            <?php if (!$c || !empty($c['erreur'])): ?>
              <a class="btn dark" href="google.php?connecter=<?= h(rawurlencode($slug)) ?>&amp;csrf=<?= h($csrf) ?>"><?= $c ? 'Reconnecter Google' : 'Connecter Google' ?></a>
            <?php endif; ?>
            <?php if ($c && empty($c['erreur'])): ?>
              <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="m" value="<?= h($m) ?>"><input type="hidden" name="action" value="google_essai"><input type="hidden" name="slug" value="<?= h($slug) ?>"><button class="btn" type="submit">Essayer</button></form>
              <?php if ($slug !== $gDefaut): ?>
                <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="m" value="<?= h($m) ?>"><input type="hidden" name="action" value="google_defaut"><input type="hidden" name="slug" value="<?= h($slug) ?>"><button class="btn" type="submit">Par défaut</button></form>
              <?php endif; ?>
            <?php endif; ?>
            <?php if ($c): ?>
              <form method="post" onsubmit="return confirm('Délier le compte Google de <?= h(addslashes($prenom)) ?> ? Les liens Meet déjà envoyés restent valables.');"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="m" value="<?= h($m) ?>"><input type="hidden" name="action" value="google_deconnecter"><input type="hidden" name="slug" value="<?= h($slug) ?>"><button class="btn danger" type="submit">Délier</button></form>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  <?php else: ?>
    <p class="agenda-etat err">Pas encore configuré : les rendez-vous sont pris sans lien Meet. Il faut d'abord créer l'application Google, une seule fois (environ 10 minutes).</p>
  <?php endif; ?>

  <details class="agenda-aide"<?= $gClient ? '' : ' open' ?>>
    <summary><?= $gClient ? 'Application Google (ID client, code secret)' : 'Créer l\'application Google, étape par étape' ?></summary>
    <ol class="google-etapes">
      <li>Ouvrez <a href="https://console.cloud.google.com/" target="_blank" rel="noopener">console.cloud.google.com</a> avec votre compte Google et créez un projet, par exemple « Finalyn site ».</li>
      <li>Menu « API et services », « Bibliothèque » : cherchez <strong>Google Calendar API</strong> et cliquez sur « Activer ».</li>
      <li>Menu « Google Auth Platform » (ou « Écran de consentement OAuth ») : nom de l'application « Finalyn », votre e-mail, audience <strong>Externe</strong>. Ensuite, dans « Audience », cliquez sur <strong>Publier l'application</strong> : sans cela, Google coupe l'accès au bout de 7 jours.</li>
      <li>« Clients » (ou « Identifiants »), « Créer un client OAuth », type <strong>Application Web</strong>. Dans « URI de redirection autorisés », ajoutez exactement :
        <div class="lien-partage"><code id="google-retour"><?= h(finalyn_google_retour()) ?></code><button class="btn" type="button" data-copier="google-retour">Copier</button></div></li>
      <li>Copiez l'<strong>ID client</strong> et le <strong>code secret</strong> ci-dessous, enregistrez, puis cliquez sur « Connecter Google » à côté de votre prénom.</li>
    </ol>
    <p class="field-help">En vous connectant, Google affiche « Google n'a pas validé cette application » : c'est normal, c'est votre propre application. Cliquez sur « Paramètres avancés », puis sur « Accéder à Finalyn ». Avec Google Workspace, choisissez l'audience « Interne » : ni avertissement, ni publication. Avec un Gmail personnel, chaque personne qui relie son compte doit l'accepter une fois.</p>
    <?php if (($gClient['source'] ?? '') === 'config'): ?>
      <p class="field-help" style="margin-top:12px">L'application est réglée dans le fichier config.php du serveur.</p>
    <?php else: ?>
      <form method="post" class="adm-form" style="margin-top:16px" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="m" value="<?= h($m) ?>"><input type="hidden" name="action" value="google_client_save">
        <div>
          <label for="google-id">ID client</label>
          <input type="text" id="google-id" name="google_id" value="<?= h($gAdmin['id'] ?? '') ?>" spellcheck="false" placeholder="1234567890-abc…apps.googleusercontent.com">
        </div>
        <div>
          <label for="google-secret">Code secret du client</label>
          <input type="text" id="google-secret" name="google_secret" value="" spellcheck="false" autocomplete="off"
                 placeholder="<?= !empty($gAdmin['secret']) ? 'Enregistré (laisser vide pour le garder)' : 'GOCSPX-…' ?>">
          <p class="field-help">Il reste sur le serveur et n'est plus jamais affiché.</p>
        </div>
        <div><button class="btn dark" type="submit">Enregistrer</button></div>
      </form>
    <?php endif; ?>
  </details>
</div>

<div class="adm-block card">
  <div class="cal-admin-head">
    <h2><?= $frMonths[$month] . ' ' . $year ?></h2>
    <a class="btn" href="?m=<?= $prevM ?>" aria-label="Mois précédent">&larr;</a>
    <a class="btn" href="?m=<?= $nextM ?>" aria-label="Mois suivant">&rarr;</a>
  </div>
  <div class="cal-admin-grid-head"><span>Lun</span><span>Mar</span><span>Mer</span><span>Jeu</span><span>Ven</span><span>Sam</span><span>Dim</span></div>
  <div class="cal-admin-grid">
    <?php for ($i = 0; $i < $startCol; $i++): ?><span class="cal-cell blank"></span><?php endfor; ?>
    <?php for ($d = 1; $d <= $daysInMonth; $d++):
      $ds = sprintf('%04d-%02d-%02d', $year, $month, $d);
      $iso = (int)date('N', mktime(0,0,0,$month,$d,$year));
      $isOff = !in_array($iso, $avail['days'], true);
      $isBlocked = isset($blocked[$ds]);
      $n = (int)($counts[$ds] ?? 0);
      $cls = 'cal-cell'; if ($isOff) $cls .= ' off'; if ($isBlocked) $cls .= ' blocked'; if ($ds === $todayStr) $cls .= ' today';
    ?>
      <div class="<?= $cls ?>">
        <span class="cdate"><?= $d ?></span>
        <?php if ($n > 0): ?><span class="cbook"><?= $n ?><span class="rdv-mot"> RDV</span></span><?php endif; ?>
        <?php if ($isBlocked): ?><span class="cbloque">Bloqué</span><?php endif; ?>
        <?php if (!$isOff && $ds >= $todayStr): ?>
          <span class="cblock-btn">
            <form method="post"<?= $isBlocked ? '' : ' onsubmit="return confirm(\'Bloquer le ' . h(fr_jour_court($ds)) . ' ? Plus aucun créneau ne sera proposé ce jour-là.\');"' ?>><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="m" value="<?= h($m) ?>"><input type="hidden" name="date" value="<?= $ds ?>">
              <?php if ($isBlocked): ?>
                <input type="hidden" name="action" value="unblock_date"><button type="submit" aria-label="Débloquer le <?= h(fr_jour_court($ds)) ?>">Débloquer</button>
              <?php else: ?>
                <input type="hidden" name="action" value="block_date"><button type="submit" aria-label="Bloquer le <?= h(fr_jour_court($ds)) ?>">Bloquer</button>
              <?php endif; ?>
            </form>
          </span>
        <?php endif; ?>
      </div>
    <?php endfor; ?>
  </div>
  <div class="cal-legende">
    <span><i style="background:var(--soft)"></i>Jour fermé</span>
    <span><i style="background:var(--danger-bg)"></i>Jour bloqué</span>
    <span><i style="background:var(--ink)"></i>Rendez-vous pris</span>
    <span class="aide-bureau">« Bloquer » dans une case ferme ce jour sur le site.</span><span class="aide-mobile">Touchez un jour ouvert pour le bloquer ou le débloquer.</span>
  </div>
</div>

<div class="adm-block adm-cols">
  <div class="card">
    <h2>Disponibilités</h2>
    <p class="field-help">Les jours ouverts, les heures proposées sur le site et la durée d'un rendez-vous.</p>
    <form method="post" class="adm-form" style="margin-top:18px">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="save_avail"><input type="hidden" name="m" value="<?= h($m) ?>">
      <div>
        <label>Jours ouverts</label>
        <div class="days-pick">
          <?php $dn = [1=>'Lun',2=>'Mar',3=>'Mer',4=>'Jeu',5=>'Ven',6=>'Sam',7=>'Dim'];
          foreach ($dn as $iso => $lbl): ?>
            <label><input type="checkbox" name="days[]" value="<?= $iso ?>" <?= in_array($iso, $avail['days'], true) ? 'checked' : '' ?>> <?= $lbl ?></label>
          <?php endforeach; ?>
        </div>
      </div>
      <div>
        <label for="slots">Heures proposées</label>
        <input type="text" id="slots" name="slots" value="<?= h(implode(', ', $avail['slots'])) ?>">
        <p class="field-help">Séparées par des virgules, au format 24 h. Par exemple : 08:00, 09:00, 14:00, 15:00.</p>
      </div>
      <div style="max-width:200px">
        <label for="duration">Durée (minutes)</label>
        <input type="number" id="duration" name="duration" min="5" step="5" value="<?= (int)$avail['duration'] ?>">
      </div>
      <div><button class="btn dark" type="submit">Enregistrer</button></div>
    </form>
  </div>

  <div class="card">
    <h2>Bloquer un créneau précis</h2>
    <p class="field-help">Pour « ce jour-là, je ne suis pas disponible à telle heure ». Le créneau disparaît du site. Les créneaux déjà réservés, ou occupés dans un agenda relié, sont retirés tout seuls.</p>
    <form method="post" class="adm-inline-form" style="margin-top:18px">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="m" value="<?= h($m) ?>"><input type="hidden" name="action" value="block_slot">
      <input type="date" name="date" required aria-label="Jour">
      <select name="time" required aria-label="Heure">
        <?php foreach ($avail['slots'] as $s): ?><option value="<?= h($s) ?>"><?= h($s) ?></option><?php endforeach; ?>
      </select>
      <button class="btn dark" type="submit">Bloquer</button>
    </form>
    <?php if ($blockedSlots): ?>
      <div class="adm-chips">
        <?php foreach ($blockedSlots as $bsr): ?>
          <span class="adm-chip"><?= h(fr_jour_court($bsr['slot_date'])) ?> · <?= h($bsr['slot_time']) ?>
            <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="m" value="<?= h($m) ?>"><input type="hidden" name="action" value="unblock_slot"><input type="hidden" name="date" value="<?= h($bsr['slot_date']) ?>"><input type="hidden" name="time" value="<?= h($bsr['slot_time']) ?>"><button type="submit" aria-label="Débloquer">&times;</button></form>
          </span>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <p class="adm-empty" style="margin-top:14px">Aucun créneau bloqué pour l'instant.</p>
    <?php endif; ?>
  </div>
</div>


<?php
// Calendrier « Rendez-vous Finalyn » : les réservations arrivent toutes seules dans l'agenda de chacun
$fluxHttps = finalyn_flux_adresse(finalyn_flux_cle());
$fluxWebcal = 'webcal://' . substr($fluxHttps, strlen('https://'));
?>
<div class="adm-block card" id="abonnement">
  <h2>Les rendez-vous dans votre agenda</h2>
  <p class="field-help">Abonnez-vous une fois à ce calendrier : chaque rendez-vous pris sur le site y apparaît tout seul, avec le nom, l'entreprise et l'e-mail du client, et disparaît s'il est annulé. À faire une fois par personne.</p>
  <div class="abonnement-apple">
    <a class="btn dark" href="<?= h($fluxWebcal) ?>">S'abonner dans Apple Calendrier</a>
    <p class="field-help">Ouvrez cette page sur votre iPhone ou votre Mac et touchez le bouton : Calendrier propose de s'abonner. Sur Mac, choisissez l'emplacement « iCloud » pour l'avoir aussi sur l'iPhone, et l'actualisation la plus fréquente (toutes les 5 minutes).</p>
  </div>
  <div class="lien-partage">
    <code id="lien-flux"><?= h($fluxHttps) ?></code>
    <button class="btn" type="button" data-copier="lien-flux">Copier</button>
  </div>
  <p class="field-help">Google Agenda : « Autres agendas », +, « À partir de l'URL », collez le lien (Google ne le relit que toutes les quelques heures). Outlook : « Ajouter un calendrier », « S'abonner à partir du web ». Les nouveaux rendez-vous arrivent avec un petit délai : c'est votre agenda qui décide quand il relit le calendrier.</p>
  <p class="field-help">Ce lien donne les noms et e-mails des clients : gardez-le pour l'équipe. S'il a circulé, changez-le : l'ancien cesse aussitôt de marcher et chacun doit se réabonner.</p>
  <form method="post" style="margin-top:.6rem" onsubmit="return confirm('Changer le lien ? L\'ancien ne marchera plus et chacun devra se réabonner.');">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="m" value="<?= h($m) ?>"><input type="hidden" name="action" value="nouveau_flux">
    <button class="btn ghost" type="submit">Changer le lien</button>
  </form>
</div>

<div class="adm-block card" id="agendas">
  <h2>Agendas reliés</h2>
  <p class="field-help">Reliez ici vos agendas (Google, Outlook, Infomaniak, iCloud…) : le site les relit au plus toutes les minutes. Sur le lien commun, une heure n'est proposée aux clients que si <strong>toutes les personnes reliées sont libres</strong> ; sur le lien d'une personne, seul son agenda compte. Seules les plages occupées sont lues, jamais le titre ni le contenu de vos rendez-vous. Les événements marqués « disponible » ne bloquent rien.</p>
  <p class="field-help">Chaque prénom a son lien de rendez-vous, créé tout seul. Plusieurs agendas d'une même personne (Domicile, Travail…) : mettez le même prénom sur chaque ligne.</p>
  <form method="post" class="adm-form agendas-form" style="margin-top:1rem;max-width:none" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="m" value="<?= h($m) ?>"><input type="hidden" name="action" value="save_agendas">
    <?php foreach (array_merge($agendas, [['nom' => '', 'url' => '']]) as $i => $ag):
      $e = $agEtats[$i] ?? null; $nouveau = $i >= count($agendas); ?>
      <div class="agenda-ligne">
        <div class="agenda-nom">
          <label for="ag-nom-<?= $i ?>"><?= $nouveau ? 'Ajouter une personne' : 'Prénom' ?></label>
          <input type="text" id="ag-nom-<?= $i ?>" name="nom[]" value="<?= h($ag['nom']) ?>" maxlength="40" <?= $nouveau ? 'placeholder="Prénom"' : '' ?>>
          <?php if (!$nouveau && ($sl = finalyn_personne_slug($ag['nom'])) !== ''): ?>
            <p class="agenda-lien">Son lien : <a href="/rdv/<?= h($sl) ?>" target="_blank" rel="noopener">finalyn.ch/rdv/<?= h($sl) ?></a></p>
          <?php endif; ?>
        </div>
        <div class="agenda-url">
          <label for="ag-url-<?= $i ?>">Adresse privée de l'agenda (format iCal)</label>
          <input type="text" inputmode="url" id="ag-url-<?= $i ?>" name="url[]" value="" spellcheck="false"
                 placeholder="<?= $ag['url'] !== '' ? h('Reliée : ' . finalyn_agenda_url_masquee($ag['url']) . ' (laisser vide pour la garder)') : 'https://… ou webcal://…' ?>">
          <?php if ($ag['url'] !== '' && $e): ?>
            <p class="agenda-etat <?= !empty($e['ok']) ? 'ok' : 'err' ?>">
              <?php if (!empty($e['ok'])): ?>
                Relié, lu <?= h(agenda_il_y_a($e['lu_le'])) ?> · <?= (int)$e['plages'] ?> plage(s) occupée(s) sur les 30 prochains jours
              <?php else: ?>
                Problème : <?= h($e['erreur']) ?>
                <?= !empty($e['copie']) ? ' On utilise la dernière copie lue ' . h(agenda_il_y_a($e['lu_le'])) . '.' : ' Cet agenda n\'est pas pris en compte tant qu\'il ne répond pas.' ?>
              <?php endif; ?>
            </p>
            <?php if (!empty($e['apercu'])): ?>
              <p class="field-help">Prochaines : <?= h(implode(' · ', array_map(function ($p) use ($tzAff, $joursCourts) { return agenda_plage_txt($p, $tzAff, $joursCourts); }, $e['apercu']))) ?></p>
            <?php endif; ?>
            <label class="agenda-retirer"><input type="checkbox" name="retirer[]" value="<?= $i ?>"> Délier cet agenda</label>
          <?php elseif (!$nouveau): ?>
            <p class="agenda-etat">Pas encore relié.</p>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
    <div class="adm-actions">
      <button class="btn dark" type="submit">Enregistrer</button>
    </div>
  </form>
  <form method="post" style="margin-top:.6rem">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="m" value="<?= h($m) ?>"><input type="hidden" name="action" value="test_agendas">
    <button class="btn ghost" type="submit">Relire les agendas maintenant</button>
  </form>
  <details class="agenda-aide">
    <summary>Où trouver l'adresse privée de mon agenda ?</summary>
    <ul>
      <li><strong>Google Agenda</strong> (sur ordinateur) : Paramètres (roue dentée), cliquez sur votre agenda dans la colonne de gauche, section « Intégrer l'agenda », copiez l'<em>Adresse secrète au format iCal</em>.</li>
      <li><strong>Outlook / Microsoft 365</strong> (Outlook sur le web) : Paramètres, Calendrier, Calendriers partagés, « Publier un calendrier » : choisissez l'agenda et « Peut afficher quand je suis occupé », cliquez sur Publier, puis copiez le lien <em>ICS</em>. Si l'option manque, votre administrateur Microsoft 365 doit autoriser la publication.</li>
      <li><strong>Infomaniak</strong> : dans l'agenda, ouvrez les options de partage et copiez le lien de partage au format <em>ICS</em> (lecture seule).</li>
      <li><strong>Apple iCloud</strong> : sur iPhone, app Calendrier, « Calendriers » en bas, touchez ⓘ à côté de l'agenda, activez « Calendrier public », puis « Partager le lien » et « Copier ». Sur Mac, clic droit sur l'agenda dans la colonne de gauche, « Partager le calendrier », cochez « Calendrier public » et copiez l'adresse. Un lien par agenda : si vous en avez plusieurs (Domicile, Travail…), reliez chacun sur sa propre ligne. Les calendriers auxquels vous êtes seulement abonné (celui du Finalyn Hub, par exemple) ne passent pas par ce lien : reliez-les directement.</li>
      <li><strong>Finalyn Hub</strong> : page Calendrier, bouton « S'abonner », copiez le lien. Les jours de télétravail ne bloquent rien, les congés et absences bloquent la journée.</li>
    </ul>
    <p class="field-help">Ces adresses donnent accès à votre agenda : ne les partagez nulle part ailleurs. Elles restent sur le serveur et ne sont jamais montrées aux visiteurs du site. Pour couper l'accès, cochez « Délier cet agenda » ou réinitialisez l'adresse dans votre agenda.</p>
  </details>
</div>

<div class="adm-block card" id="destinataires">
  <h2>Qui reçoit les réservations</h2>
  <p class="field-help">Ces adresses reçoivent un e-mail à chaque réservation et à chaque annulation faite par un client, avec l'invitation pour l'agenda. Une adresse par ligne.</p>
  <form method="post" class="adm-form" style="margin-top:1rem" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="m" value="<?= h($m) ?>"><input type="hidden" name="action" value="save_destinataires">
    <div>
      <label for="destinataires">Adresses de l'équipe</label>
      <textarea id="destinataires" name="destinataires" rows="3" spellcheck="false" style="min-height:0"><?= h(implode("\n", finalyn_equipe_emails())) ?></textarea>
    </div>
    <div><button class="btn dark" type="submit">Enregistrer les destinataires</button></div>
  </form>
</div>
<?php
$scripts = '<script>document.querySelectorAll("[data-copier]").forEach(function(b){b.addEventListener("click",function(){'
. 'var t=document.getElementById(b.dataset.copier).textContent;'
. 'navigator.clipboard.writeText(t).then(function(){b.textContent="Copié";setTimeout(function(){b.textContent="Copier"},1600);});});});'
// fenetres « Envoyer le Meet » et « Fait » : ouvrir, fermer (bouton, Echap, clic a cote), cacher l'e-mail si on ne l'envoie pas
. 'document.querySelectorAll("[data-ouvrir]").forEach(function(b){b.addEventListener("click",function(){var d=document.getElementById(b.dataset.ouvrir);if(d&&d.showModal)d.showModal();});});'
. 'document.querySelectorAll("dialog.adm-dialog").forEach(function(d){d.addEventListener("click",function(e){if(e.target===d)d.close();});'
. 'd.querySelectorAll("[data-fermer]").forEach(function(b){b.addEventListener("click",function(){d.close();});});});'
. 'document.querySelectorAll("[data-bascule]").forEach(function(c){var z=document.getElementById(c.dataset.bascule);var f=function(){z.hidden=!c.checked;'
. 'var a=c.form.querySelector("[name=apercu]");if(a)a.disabled=!c.checked;};c.addEventListener("change",f);f();});</script>';
admin_footer($scripts);
