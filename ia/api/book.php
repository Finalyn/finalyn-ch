<?php
/** Enregistre une reservation (calendrier maison), cree son lien Google Meet si un compte Google est relie, et notifie par e-mail. */
require __DIR__ . '/guard.php';
require __DIR__ . '/config_load.php';
require __DIR__ . '/db.php';
require __DIR__ . '/settings.php';

finalyn_json_out();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') finalyn_die(405, 'Methode non autorisee.');
finalyn_check_origin();
finalyn_rate_limit('book', 8, 600);

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) finalyn_die(400, 'Requete invalide.');

function finalyn_field($body, $key, $max = 120) {
    $v = isset($body[$key]) && is_string($body[$key]) ? trim($body[$key]) : '';
    return mb_substr($v, 0, $max);
}

require __DIR__ . '/mail.php';
require_once __DIR__ . '/agendas.php';
require_once __DIR__ . '/google.php';

$firstname = finalyn_field($body, 'firstname', 80);
$lastname  = finalyn_field($body, 'lastname', 80);
$email     = finalyn_field($body, 'email', 160);
$company   = finalyn_field($body, 'company', 120);
$date      = finalyn_field($body, 'date', 10);
$time      = finalyn_field($body, 'time', 5);
$message   = finalyn_field($body, 'message', 500);
// Langue de la page d'où vient la réservation : 'en' pour finalyn.ch/en/, sinon français
$lang      = (stripos(finalyn_field($body, 'lang', 10), 'en') === 0) ? 'en' : 'fr';
function finalyn_t($fr, $en) { global $lang; return $lang === 'en' ? $en : $fr; }
// Avec qui : '' = toute l'equipe (finalyn.ch/rdv), sinon la personne du lien (finalyn.ch/rdv/jack)
$avec = finalyn_personne_demandee(finalyn_field($body, 'avec', 60));
if ($avec === null) finalyn_die(404, finalyn_t('Ce lien de rendez-vous n\'existe plus. Prenez rendez-vous sur finalyn.ch/rdv.', 'This booking link no longer exists. Please book on finalyn.ch/en/rdv.'));
$avecNom = $avec !== '' ? finalyn_personnes()[$avec] : '';
// Duree : celle de l'admin sur le lien commun ; 30 min ou 1 h, au choix du client, sur le lien d'une personne
$dureeDefaut = max(5, (int)(finalyn_avail()['duration'] ?? 30));
$duree = $avec !== '' ? FINALYN_DUREES_PERSO[0] : $dureeDefaut;
$demandee = is_numeric($body['duree'] ?? null) ? (int)$body['duree'] : 0;
if ($avec !== '' && in_array($demandee, FINALYN_DUREES_PERSO, true)) $duree = $demandee;

// Validation
if ($firstname === '' || $lastname === '' || $email === '' || $company === '' || $date === '' || $time === '') {
    finalyn_die(400, finalyn_t('Merci de remplir tous les champs.', 'Please fill in all the fields.'));
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) finalyn_die(400, finalyn_t('Adresse e-mail invalide.', 'Invalid e-mail address.'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) finalyn_die(400, finalyn_t('Date invalide.', 'Invalid date.'));
if (!preg_match('/^\d{2}:\d{2}$/', $time)) finalyn_die(400, finalyn_t('Heure invalide.', 'Invalid time.'));

// Date dans le futur et jour ouvre (lundi-vendredi)
$ts = strtotime($date . ' ' . $time . ':00');
if ($ts === false) finalyn_die(400, finalyn_t('Creneau invalide.', 'Invalid slot.'));
if ($ts < time() + 12 * 3600) finalyn_die(400, finalyn_t("Les rendez-vous se reservent au moins une demi-journee a l'avance (12 h). Merci de choisir un creneau un peu plus tard.", 'Calls must be booked at least half a day (12 hours) in advance. Please choose a later slot.'));
$weekday = (int)date('N', strtotime($date)); // 1=lundi .. 7=dimanche
if ($weekday >= 6) finalyn_die(400, finalyn_t('Les rendez-vous ont lieu du lundi au vendredi.', 'Calls take place Monday to Friday.'));

$pdo = finalyn_db();

// Date bloquee par l'admin ?
$chk = $pdo->prepare('SELECT 1 FROM blocked_dates WHERE slot_date = ?');
$chk->execute([$date]);
if ($chk->fetchColumn()) finalyn_die(409, finalyn_t('Ce jour n\'est plus disponible. Merci d\'en choisir un autre.', 'This day is no longer available. Please choose another one.'));

// Le rendez-vous [debut, fin[ touche-t-il un autre rendez-vous (lien d'une personne : les siens et ceux de
// toute l'equipe ; lien commun : tous), un creneau bloque a la main, ou l'agenda d'une personne concernee ?
$c = finalyn_creneau_ts($date, $time, $duree);
if (!$c) finalyn_die(400, finalyn_t('Creneau invalide.', 'Invalid slot.'));
$veille = gmdate('Y-m-d', strtotime($date . ' -1 day'));
$lendemain = gmdate('Y-m-d', strtotime($date . ' +1 day'));
$resa = finalyn_reservations_plages($avec, $veille, $lendemain, $dureeDefaut);
usort($resa, function ($x, $y) { return $x[0] <=> $y[0]; });
if (!finalyn_creneau_libre($resa, $c[0], $c[1])) finalyn_die(409, finalyn_t('Ce creneau vient d\'etre reserve. Merci d\'en choisir un autre.', 'This slot has just been booked. Please choose another one.'));

$autres = finalyn_bloques_plages($veille, $lendemain, $dureeDefaut);
try {
    $autres = array_merge($autres, finalyn_agendas_occupe($c[0] - 86400, $c[1] + 86400, false, $avec)['plages']);
} catch (Throwable $e) {
    error_log('finalyn book (agendas): ' . $e->getMessage());
}
usort($autres, function ($x, $y) { return $x[0] <=> $y[0]; });
if (!finalyn_creneau_libre($autres, $c[0], $c[1])) finalyn_die(409, finalyn_t('Ce creneau n\'est plus disponible. Merci d\'en choisir un autre.', 'This slot is no longer available. Please choose another one.'));

$now = gmdate('Y-m-d H:i:s');
$token = bin2hex(random_bytes(16));
$ins = $pdo->prepare("INSERT INTO bookings (created_at, firstname, lastname, email, company, slot_date, slot_time, message, status, token, lang, avec, duree)
                      VALUES (?,?,?,?,?,?,?,?, 'confirmed', ?, ?, ?, ?)");
$ins->execute([$now, $firstname, $lastname, $email, $company, $date, $time, $message, $token, $lang, $avec !== '' ? $avec : null, $duree]);
$bookingId = (int)$pdo->lastInsertId();
$cancelUrl = 'https://finalyn.ch/ia/api/cancel.php?id=' . $bookingId . '&t=' . $token;

// ----- Lien Google Meet, cree dans l'agenda Google de la personne du rendez-vous (au mieux : sans compte Google
// relie, ou si Google ne repond pas, le rendez-vous est quand meme pris et le lien s'envoie plus tard depuis l'admin)
$meet = '';
$resa = ['id' => $bookingId, 'firstname' => $firstname, 'lastname' => $lastname, 'email' => $email, 'company' => $company,
         'slot_date' => $date, 'slot_time' => $time, 'message' => $message, 'avec' => $avec, 'duree' => $duree, 'lang' => $lang];
try {
    [$meet, $meetErr] = finalyn_meet_assurer($resa);
    $meet = (string)$meet;
    if ($meet === '' && $meetErr !== 'Aucun compte Google relié.') error_log('finalyn book (meet): ' . $meetErr);
} catch (Throwable $e) {
    error_log('finalyn book (meet): ' . $e->getMessage());
}
if ($meet !== '') $pdo->prepare('UPDATE bookings SET meet_envoye = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), $bookingId]);

// ----- E-mails + invitation agenda (best effort, ne bloquent jamais la reservation) -----
$cfg       = finalyn_config();
$equipe    = finalyn_equipe_emails(); // notify_email et Tania, ou la liste reglee dans l'admin
$from      = $cfg['from_email'] ?? 'noreply@finalyn.com';
$organizer = finalyn_contact_email() ?: ($equipe[0] ?? '');
$duration  = $duree;
$nom       = $firstname . ' ' . $lastname;
$h         = function ($s) { return htmlspecialchars((string)$s); };
$fort      = function ($s) use ($h) { return '<strong style="color:#0b0b0c;font-weight:600;">' . $h($s) . '</strong>'; };

$jourFr = finalyn_date_longue($date, 'fr');
$quandFr = $jourFr . ' à ' . $time;

// Invitation .ics jointe + lien "Ajouter au calendrier" universel (sert le .ics : l'appareil choisit l'agenda ou met le defaut)
$ics    = finalyn_build_ics($firstname, $lastname, $email, $date, $time, $duration, $organizer, $lang, $avecNom, $meet) ?: null;
$icsUrl = 'https://finalyn.ch/ia/api/ics.php?id=' . $bookingId . '&t=' . $token;

// 1) Notification a l'equipe, un seul e-mail a toutes les adresses (Reply-To = client) - HTML + texte
if ($equipe) {
    $tBody = "Nouvelle réservation via finalyn.ch\n\n"
        . ($avecNom !== '' ? 'Avec       : ' . $avecNom . ' (lien ' . finalyn_personne_lien($avec) . ")\n" : '')
        . 'Nom        : ' . $nom . "\n"
        . 'E-mail     : ' . $email . "\n"
        . 'Entreprise : ' . $company . "\n"
        . 'Créneau    : ' . $quandFr . " (heure suisse)\n"
        . 'Durée      : ' . finalyn_duree_txt($duree) . "\n"
        . 'Visio      : ' . ($meet !== '' ? $meet : 'pas encore de lien (à envoyer depuis l\'administration)') . "\n";
    if ($lang === 'en') { $tBody .= "Langue     : anglais (réservé depuis la version anglaise du site)\n"; }
    if ($message !== '') { $tBody .= "\nMessage    : " . $message . "\n"; }
    $tBody .= "\nAjouter au calendrier : " . $icsUrl . "\nAdministration : https://finalyn.ch/admin\n";

    $lignes = [
        ['Créneau', $h($quandFr) . ' <span style="color:#96969d;font-weight:400;">(heure suisse)</span>'],
        ['Durée', $h(finalyn_duree_txt($duree))],
        ['Visio', $meet !== '' ? '<a href="' . $h($meet) . '" style="color:#0b0b0c;text-decoration:underline;">' . $h(finalyn_meet_court($meet)) . '</a>'
                               : '<span style="font-weight:400;">Pas encore de lien : envoyez-le depuis l\'administration.</span>'],
        ['Entreprise', $h($company)],
        ['E-mail', '<a href="mailto:' . $h($email) . '" style="color:#0b0b0c;text-decoration:underline;">' . $h($email) . '</a>'],
    ];
    if ($avecNom !== '') array_unshift($lignes, ['Avec', $h($avecNom) . ' <span style="color:#96969d;font-weight:400;">(son lien de rendez-vous)</span>']);
    if ($lang === 'en') $lignes[] = ['Langue', 'Anglais, réservé depuis la version anglaise du site'];
    if ($message !== '') $lignes[] = ['Message', '<span style="font-weight:400;">' . nl2br($h($message)) . '</span>'];

    $tPar = finalyn_email_p('Un nouveau rendez-vous vient d\'être pris sur ' . $fort('finalyn.ch') . '. Répondez à cet e-mail pour écrire directement à ' . $h($firstname) . '.')
        . finalyn_email_details($lignes);
    $tBtns = $meet !== '' ? [
        ['label' => 'Rejoindre la visio', 'url' => $meet, 'primary' => true],
        ['label' => 'Ajouter au calendrier', 'url' => $icsUrl, 'primary' => false],
        ['label' => 'Ouvrir l\'administration', 'url' => 'https://finalyn.ch/admin', 'primary' => false],
    ] : [
        ['label' => 'Ajouter au calendrier', 'url' => $icsUrl, 'primary' => true],
        ['label' => 'Ouvrir l\'administration', 'url' => 'https://finalyn.ch/admin', 'primary' => false],
    ];
    $tHtml = finalyn_email_html([$nom, 'a pris rendez-vous' . ($avecNom !== '' ? ' avec ' . $avecNom : '') . '.'], $tPar, $tBtns, ['preheader' => $company . ' · ' . $quandFr]);
    finalyn_send_mail($equipe, 'Nouvelle réservation' . ($avecNom !== '' ? ' avec ' . $avecNom : '') . ' : ' . $nom . ' (' . $company . ')', $tBody, $from, $email, $ics, $tHtml);
}

// 2) Confirmation au client (Reply-To = equipe finalyn) - HTML + texte
$contact = finalyn_contact_email();
if ($lang === 'en') {
    // Version anglaise, pour une réservation faite depuis finalyn.ch/en/
    $jourEn = finalyn_date_longue($date, 'en');
    $cBody = "Hello " . $firstname . ",\n\n"
        . "Your call with Finalyn is confirmed.\n\n"
        . "Date: " . $jourEn . "\n"
        . "Time: " . $time . " (Swiss time)\n"
        . "Format: video call, " . finalyn_duree_txt($duration) . "\n"
        . ($avecNom !== '' ? "With: " . $avecNom . "\n" : '') . "\n"
        . "To add it to your calendar, use the link below: your app (Apple, Outlook, Google...) will offer to save it in the calendar of your choice.\n"
        . "Add to calendar: " . $icsUrl
        . ($meet !== '' ? "\n\nJoin the call: " . $meet . "\n" : "\n\nWe will send you the joining link shortly before the call.\n")
        . "Need to cancel or reschedule? One click here: " . $cancelUrl . "\n\n"
        . "Speak soon,\n"
        . "The Finalyn team\n"
        . ($contact !== '' ? $contact . ' · ' : '') . "+41 79 639 36 84";
    $cPar = finalyn_email_p('Hello ' . $h($firstname) . ',')
        . finalyn_email_p('Your call with Finalyn is confirmed.')
        . finalyn_email_details(array_merge([
            ['Date', $h($jourEn)],
            ['Time', $h($time) . ' <span style="color:#96969d;font-weight:400;">(Swiss time)</span>'],
            ['Format', 'Video call, ' . finalyn_duree_txt($duration)],
        ], $avecNom !== '' ? [['With', $h($avecNom)]] : [], $meet !== '' ? [['Video call', '<a href="' . $h($meet) . '" style="color:#0b0b0c;text-decoration:underline;">' . $h(finalyn_meet_court($meet)) . '</a>']] : []))
        . finalyn_email_p('Add it to your calendar: your app (Apple, Outlook, Google...) will offer to save it in the calendar of your choice.'
            . ($meet !== '' ? ' When it is time, just click the video call link, nothing to install.' : ' We will send you the joining link shortly before the call.'), true);
    $cBtns = [
        ['label' => 'Add to calendar', 'url' => $icsUrl, 'primary' => true],
        ['label' => 'Cancel or reschedule', 'url' => $cancelUrl, 'primary' => false],
    ];
    $cTitle   = ['Your call', 'is confirmed.'];
    $cSubject = 'Your call is confirmed · Finalyn';
    $cPre     = $jourEn . ' at ' . $time . ', video call.';
} else {
    $cBody = "Bonjour " . $firstname . ",\n\n"
        . "Votre rendez-vous avec Finalyn est bien confirmé.\n\n"
        . "Date : " . $jourFr . "\n"
        . "Heure : " . $time . " (heure suisse)\n"
        . "Format : visioconférence, " . finalyn_duree_txt($duration) . "\n"
        . ($avecNom !== '' ? "Avec : " . $avecNom . "\n" : '') . "\n"
        . "Pour l'ajouter à votre agenda, cliquez sur le lien ci-dessous : votre application (Apple, Outlook, Google...) vous proposera de l'enregistrer dans le calendrier de votre choix.\n"
        . "Ajouter au calendrier : " . $icsUrl
        . ($meet !== '' ? "\n\nRejoindre la visio : " . $meet . "\n" : "\n\nNous vous enverrons le lien de connexion peu avant le rendez-vous.\n")
        . "Besoin d'annuler ou de décaler ? C'est ici, en un clic : " . $cancelUrl . "\n\n"
        . "À très bientôt,\n"
        . "L'équipe Finalyn\n"
        . ($contact !== '' ? $contact . ' · ' : '') . "+41 79 639 36 84";
    $cPar = finalyn_email_p('Bonjour ' . $h($firstname) . ',')
        . finalyn_email_p('Votre rendez-vous avec Finalyn est bien confirmé.')
        . finalyn_email_details(array_merge([
            ['Date', $h($jourFr)],
            ['Heure', $h($time) . ' <span style="color:#96969d;font-weight:400;">(heure suisse)</span>'],
            ['Format', 'Visioconférence, ' . finalyn_duree_txt($duration)],
        ], $avecNom !== '' ? [['Avec', $h($avecNom)]] : [], $meet !== '' ? [['Visio', '<a href="' . $h($meet) . '" style="color:#0b0b0c;text-decoration:underline;">' . $h(finalyn_meet_court($meet)) . '</a>']] : []))
        . finalyn_email_p('Ajoutez-le à votre agenda : votre application (Apple, Outlook, Google...) vous proposera de l\'enregistrer dans le calendrier de votre choix.'
            . ($meet !== '' ? ' À l\'heure du rendez-vous, cliquez simplement sur le lien de la visio, sans rien installer.' : ' Nous vous enverrons le lien de connexion peu avant le rendez-vous.'), true);
    $cBtns = [
        ['label' => 'Ajouter au calendrier', 'url' => $icsUrl, 'primary' => true],
        ['label' => 'Annuler ou décaler', 'url' => $cancelUrl, 'primary' => false],
    ];
    $cTitle   = ['Votre rendez-vous', 'est confirmé.'];
    $cSubject = 'Votre rendez-vous est confirmé · Finalyn';
    $cPre     = $quandFr . ', en visioconférence.';
}
$cHtml = finalyn_email_html($cTitle, $cPar, $cBtns, ['lang' => $lang, 'preheader' => $cPre]);
finalyn_send_mail($email, $cSubject, $cBody, $from, $organizer ?: $from, $ics, $cHtml);

// ics : le bouton « Ajouter à mon agenda » de l'écran de confirmation (le même lien que dans l'e-mail du client)
echo json_encode(['ok' => true, 'date' => $date, 'time' => $time, 'cancel' => $cancelUrl, 'ics' => $icsUrl], JSON_UNESCAPED_UNICODE);
