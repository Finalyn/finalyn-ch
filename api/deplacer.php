<?php
/**
 * Le client deplace son rendez-vous depuis le calendrier du site (lien de la page « Gérer mon rendez-vous »).
 * GET  ?id=&t=            : le rendez-vous (pour ouvrir le calendrier en mode « déplacer »).
 * POST {id, t, date, time} : le deplace. Memes regles qu'une reservation ; son creneau actuel ne compte pas.
 */
require __DIR__ . '/guard.php';
require_once __DIR__ . '/deplacement.php';

finalyn_json_out();
finalyn_check_origin();

$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post) {
    finalyn_rate_limit('deplacer', 10, 600);
    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body)) finalyn_die(400, 'Requete invalide.');
} elseif ($_SERVER['REQUEST_METHOD'] === 'GET') {
    finalyn_rate_limit('deplacer_lire', 60, 600);
    $body = $_GET;
} else {
    finalyn_die(405, 'Methode non autorisee.');
}

$row = finalyn_resa_par_jeton($body['id'] ?? 0, is_string($body['t'] ?? null) ? $body['t'] : '');
$en = $row ? (($row['lang'] ?? '') === 'en') : (stripos((string)($body['lang'] ?? ''), 'en') === 0);
$tr = function ($fr, $enTxt) use ($en) { return $en ? $enTxt : $fr; };

if (!$row) finalyn_die(404, $tr('Ce lien n\'est pas valide ou a expiré.', 'This link is not valid or has expired.'));
if ($row['status'] === 'cancelled') finalyn_die(409, $tr('Ce rendez-vous a été annulé. Prenez-en un nouveau quand vous voulez.', 'This call was cancelled. Book a new one whenever you like.'));
if (!finalyn_resa_modifiable($row)) finalyn_die(409, $tr('Ce rendez-vous est déjà passé.', 'This call has already taken place.'));

// avec qui : la personne du rendez-vous, ou toute l'equipe si son lien n'existe plus
$avec = finalyn_personne_demandee((string)($row['avec'] ?? ''));
if ($avec === null) $avec = '';
$duree = finalyn_resa_duree($row);

if (!$post) {
    echo json_encode([
        'ok' => true, 'id' => (int)$row['id'], 'date' => $row['slot_date'], 'time' => $row['slot_time'],
        'duree' => $duree, 'avec' => $avec, 'avec_nom' => $avec !== '' ? (finalyn_personnes()[$avec] ?? '') : '',
        'lang' => $en ? 'en' : 'fr', 'firstname' => (string)$row['firstname'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$date = is_string($body['date'] ?? null) ? trim($body['date']) : '';
$time = is_string($body['time'] ?? null) ? trim($body['time']) : '';
if ($date === $row['slot_date'] && $time === $row['slot_time']) {
    finalyn_die(400, $tr('C\'est déjà l\'heure de votre rendez-vous. Choisissez un autre créneau.', 'This is already the time of your call. Please choose another slot.'));
}
$refus = finalyn_creneau_refus($date, $time, $duree, $avec, (int)$row['id'], true);
if ($refus) finalyn_die($refus[0], $en ? $refus[2] : $refus[1]);

[$row] = finalyn_resa_deplacer($row, $date, $time, 'client');
echo json_encode(['ok' => true, 'date' => $row['slot_date'], 'time' => $row['slot_time'],
    'ics' => finalyn_resa_lien($row, 'ics'), 'cancel' => finalyn_resa_lien($row, 'gerer')], JSON_UNESCAPED_UNICODE);
