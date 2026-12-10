<?php
/**
 * Deplacer un rendez-vous, par le client (page « Gérer mon rendez-vous » puis calendrier du site)
 * ou par l'equipe (administration). Le rendez-vous garde son id, son jeton, son lien Meet et son
 * identifiant d'agenda : l'ancien creneau se libere, l'evenement se deplace partout (Google,
 * agenda du client, abonnement aux rendez-vous) au lieu d'etre recree.
 */
require_once __DIR__ . '/config_load.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/agendas.php';
require_once __DIR__ . '/google.php';

/**
 * Le creneau [date heure, + $duree min[ peut-il etre pris ? null si oui, sinon [code HTTP, message fr, message en].
 * $client : regles du site (au moins 12 h a l'avance, du lundi au vendredi, jour et creneaux bloques,
 *           agendas relies) ; sinon (equipe, depuis l'admin) : dans le futur et sans toucher un autre rendez-vous.
 * $sauf : id du rendez-vous qu'on deplace (son creneau actuel ne compte pas).
 */
function finalyn_creneau_refus($date, $time, $duree, $avec, $sauf = 0, $client = true) {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$date)) return [400, 'Date invalide.', 'Invalid date.'];
    if (!preg_match('/^\d{2}:\d{2}$/', (string)$time)) return [400, 'Heure invalide.', 'Invalid time.'];
    $c = finalyn_creneau_ts($date, $time, $duree);
    if (!$c) return [400, 'Créneau invalide.', 'Invalid slot.'];

    if ($client) {
        if ($c[0] < time() + 12 * 3600) {
            return [400, 'Les rendez-vous se réservent au moins une demi-journée à l\'avance (12 h). Merci de choisir un créneau un peu plus tard.',
                         'Calls must be booked at least half a day (12 hours) in advance. Please choose a later slot.'];
        }
        if ((int)date('N', strtotime($date)) >= 6) return [400, 'Les rendez-vous ont lieu du lundi au vendredi.', 'Calls take place Monday to Friday.'];
        $chk = finalyn_db()->prepare('SELECT 1 FROM blocked_dates WHERE slot_date = ?');
        $chk->execute([$date]);
        if ($chk->fetchColumn()) return [409, 'Ce jour n\'est plus disponible. Merci d\'en choisir un autre.', 'This day is no longer available. Please choose another one.'];
    } elseif ($c[0] < time()) {
        return [400, 'Ce créneau est déjà passé.', 'This slot is in the past.'];
    }

    $dureeDefaut = max(5, (int)(finalyn_avail()['duration'] ?? 30));
    $veille = gmdate('Y-m-d', strtotime($date . ' -1 day'));
    $lendemain = gmdate('Y-m-d', strtotime($date . ' +1 day'));
    $resa = finalyn_reservations_plages($avec, $veille, $lendemain, $dureeDefaut, $sauf);
    usort($resa, function ($x, $y) { return $x[0] <=> $y[0]; });
    if (!finalyn_creneau_libre($resa, $c[0], $c[1])) {
        return [409, 'Ce créneau vient d\'être réservé. Merci d\'en choisir un autre.', 'This slot has just been booked. Please choose another one.'];
    }
    if (!$client) return null;

    $autres = finalyn_bloques_plages($veille, $lendemain, $dureeDefaut);
    try {
        $autres = array_merge($autres, finalyn_agendas_occupe($c[0] - 86400, $c[1] + 86400, false, $avec, $sauf)['plages']);
    } catch (Throwable $e) {
        error_log('finalyn creneau (agendas): ' . $e->getMessage());
    }
    usort($autres, function ($x, $y) { return $x[0] <=> $y[0]; });
    if (!finalyn_creneau_libre($autres, $c[0], $c[1])) {
        return [409, 'Ce créneau n\'est plus disponible. Merci d\'en choisir un autre.', 'This slot is no longer available. Please choose another one.'];
    }
    return null;
}

/** Le rendez-vous $id si le jeton $t est le sien, sinon null. */
function finalyn_resa_par_jeton($id, $t) {
    $id = (int)$id;
    $t = preg_replace('/[^a-f0-9]/', '', (string)$t);
    if ($id < 1 || $t === '') return null;
    $q = finalyn_db()->prepare('SELECT * FROM bookings WHERE id = ?');
    $q->execute([$id]);
    $b = $q->fetch(PDO::FETCH_ASSOC);
    if (!$b || empty($b['token']) || !hash_equals((string)$b['token'], $t)) return null;
    return $b;
}

/** Vrai si le rendez-vous peut encore etre deplace ou annule (confirme, et pas commence). */
function finalyn_resa_modifiable(array $b) {
    if (($b['status'] ?? '') !== 'confirmed') return false;
    $c = finalyn_creneau_ts((string)$b['slot_date'], (string)$b['slot_time'], 1);
    return $c && $c[0] > time();
}

/**
 * Deplace le rendez-vous $b au creneau $date $time (deja verifie par finalyn_creneau_refus).
 * $par : 'client' ou 'equipe'.
 * $opts : 'prevenir' => e-mail au client (oui par defaut), 'note' => mot personnel (equipe),
 *         'signe' => qui signe (equipe), 'copie' => copie a l'equipe (oui par defaut ; toujours quand le client deplace).
 * Retourne [ligne mise a jour, avertissement ou null].
 */
function finalyn_resa_deplacer(array $b, $date, $time, $par, $opts = []) {
    $avant = ['date' => (string)$b['slot_date'], 'time' => (string)$b['slot_time']];
    $uid = finalyn_resa_uid($b); // garde l'identifiant d'origine : l'evenement se deplace au lieu d'etre recree
    finalyn_db()->prepare('UPDATE bookings SET slot_date = ?, slot_time = ?, ics_uid = ?, deplace_le = ? WHERE id = ?')
        ->execute([$date, $time, $uid, gmdate('Y-m-d H:i:s'), (int)$b['id']]);
    $b['slot_date'] = $date;
    $b['slot_time'] = $time;
    $b['ics_uid'] = $uid;
    $b['deplace_le'] = gmdate('Y-m-d H:i:s');

    $avert = null;
    try {
        [$ok, $err] = finalyn_meet_deplacer($b);
        if ($ok === false) { $avert = $err; error_log('finalyn deplacer (google): ' . $err); }
    } catch (Throwable $e) {
        $avert = 'Google n\'a pas répondu.';
        error_log('finalyn deplacer (google): ' . $e->getMessage());
    }

    $prevenir = $opts['prevenir'] ?? true;
    if ($prevenir) {
        finalyn_booking_notify('deplace', $b, ['avant' => $avant, 'par' => $par, 'note' => (string)($opts['note'] ?? ''), 'signe' => (string)($opts['signe'] ?? '')
            ?: (string)($b['avec'] ?? '')]);
    }
    if ($par === 'client' || ($opts['copie'] ?? true)) finalyn_deplace_copie_equipe($b, $avant, $par, $prevenir);
    return [$b, $avert];
}

/**
 * E-mail a l'equipe : le rendez-vous a change d'heure (un seul e-mail a toutes les adresses de
 * « Qui reçoit les reservations », Reply-To = client). L'invitation jointe deplace le rendez-vous
 * dans les agendas de l'equipe aussi.
 */
function finalyn_deplace_copie_equipe(array $b, array $avant, $par, $clientPrevenu = true) {
    $equipe = finalyn_equipe_emails();
    if (!$equipe) return false;
    $cfg = finalyn_config();
    $from = $cfg['from_email'] ?? 'noreply@finalyn.com';
    $h = function ($s) { return htmlspecialchars((string)$s); };
    $nom = trim($b['firstname'] . ' ' . $b['lastname']);
    $societe = trim((string)($b['company'] ?? ''));
    $avecNom = finalyn_personnes()[(string)($b['avec'] ?? '')] ?? '';
    $min = finalyn_resa_duree($b);
    $quand = finalyn_date_longue($b['slot_date'], 'fr') . ' à ' . $b['slot_time'];
    $quandAvant = finalyn_date_longue($avant['date'], 'fr') . ' à ' . $avant['time'];
    $parClient = $par === 'client';
    $phrase = $parClient
        ? $b['firstname'] . ' a choisi une autre heure depuis le lien de ses e-mails. Le créneau d\'avant est de nouveau libre.'
        : 'Le rendez-vous avec ' . $nom . ' a été déplacé depuis l\'administration'
            . ($clientPrevenu ? ', et ' . $b['firstname'] . ' a reçu un e-mail avec la nouvelle heure.' : ', sans e-mail au client.');
    $texte = $phrase . "\n\n"
        . 'Nouveau créneau : ' . $quand . ' (heure suisse), ' . finalyn_duree_txt($min) . "\n"
        . 'Avant           : ' . $quandAvant . "\n"
        . ($avecNom !== '' ? 'Avec            : ' . $avecNom . "\n" : '')
        . ($societe !== '' ? 'Entreprise      : ' . $societe . "\n" : '')
        . (!empty($b['meet']) ? 'Visio           : ' . $b['meet'] . " (le même lien)\n" : '')
        . "\nAdministration : https://finalyn.ch/admin\n";
    $par2 = finalyn_email_p($h($phrase) . ($parClient ? ' Répondez à cet e-mail pour écrire directement à ' . $h($b['firstname']) . '.' : ''))
        . finalyn_email_details(array_merge([
            ['Nouveau créneau', $h($quand) . ' <span style="color:#96969d;font-weight:400;">(heure suisse), ' . $h(finalyn_duree_txt($min)) . '</span>'],
            ['Avant', '<span style="font-weight:400;text-decoration:line-through;color:#96969d;">' . $h($quandAvant) . '</span>'],
        ], $avecNom !== '' ? [['Avec', $h($avecNom)]] : [], $societe !== '' ? [['Entreprise', $h($societe)]] : [],
           !empty($b['meet']) ? [['Visio', '<a href="' . $h($b['meet']) . '" style="color:#0b0b0c;text-decoration:underline;">' . $h(finalyn_meet_court($b['meet'])) . '</a>'
                                   . ' <span style="color:#96969d;font-weight:400;">(le même lien)</span>']] : []));
    $btns = [['label' => 'Ajouter au calendrier', 'url' => finalyn_resa_lien($b, 'ics'), 'primary' => true],
             ['label' => 'Ouvrir l\'administration', 'url' => 'https://finalyn.ch/admin', 'primary' => false]];
    $html = finalyn_email_html($parClient ? [$nom, 'a déplacé son rendez-vous.'] : ['Le rendez-vous de ' . $nom, 'est déplacé.'], $par2, $btns,
        ['preheader' => ($societe !== '' ? $societe . ' · ' : '') . $quand]);
    return finalyn_send_mail($equipe, 'Rendez-vous déplacé : ' . $nom . ($societe !== '' ? ' (' . $societe . ')' : '') . ', ' . $quand,
        $texte, $from, $b['email'], finalyn_resa_ics($b) ?: null, $html);
}
