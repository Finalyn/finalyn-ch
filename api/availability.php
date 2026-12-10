<?php
/**
 * Disponibilites du calendrier public : jours ouvres, creneaux, dates bloquees/completes.
 * Sans parametre : le lien commun (finalyn.ch/rdv), toute l'equipe doit etre libre, duree de l'admin.
 * Avec ?avec=jack : le lien de Jack seul (finalyn.ch/rdv/jack), seuls son agenda et ses rendez-vous
 * comptent ; &duree=30 ou 60 : la duree choisie par le client (30 min par defaut).
 * Une heure est prise des que [heure, heure + duree[ touche un rendez-vous, un creneau bloque ou un agenda.
 */
require __DIR__ . '/guard.php';
require __DIR__ . '/db.php';
require __DIR__ . '/settings.php';
require __DIR__ . '/agendas.php';

finalyn_json_out();   // Cache-Control: no-store : un creneau pris ou un agenda modifie se voit a la visite suivante
finalyn_check_origin();

$avec = finalyn_personne_demandee(is_string($_GET['avec'] ?? null) ? $_GET['avec'] : '');
if ($avec === null) finalyn_die(404, 'Lien de rendez-vous inconnu.');

$avail = finalyn_avail();
$dureeDefaut = max(5, (int)$avail['duration']);
$duree = $avec !== '' ? FINALYN_DUREES_PERSO[0] : $dureeDefaut;
$demandee = (int)($_GET['duree'] ?? 0);
if ($avec !== '' && in_array($demandee, FINALYN_DUREES_PERSO, true)) $duree = $demandee;

// Deplacement (&sauf=<id>&t=<jeton>, voir deplacer.php) : le rendez-vous qu'on deplace ne compte pas
// (son creneau se libere) et garde sa duree
$sauf = 0;
if ((int)($_GET['sauf'] ?? 0) > 0 && is_string($_GET['t'] ?? null)) {
    $q = finalyn_db()->prepare("SELECT id, token, duree FROM bookings WHERE id = ? AND status = 'confirmed'");
    $q->execute([(int)$_GET['sauf']]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if ($r && !empty($r['token']) && hash_equals((string)$r['token'], preg_replace('/[^a-f0-9]/', '', $_GET['t']))) {
        $sauf = (int)$r['id'];
        $duree = (int)$r['duree'] > 0 ? (int)$r['duree'] : $dureeDefaut;
    }
}

$today = gmdate('Y-m-d');
$blocked = [];
$taken = []; // { 'YYYY-MM-DD' : ['HH:MM', ...] } heures indisponibles pour cette duree
$plages = []; // [debut, fin] : rendez-vous, creneaux bloques, agendas

try {
    $stmt = finalyn_db()->prepare('SELECT slot_date FROM blocked_dates WHERE slot_date >= ?');
    $stmt->execute([$today]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $d) { $blocked[$d] = true; }
    // rendez-vous deja pris (lien d'une personne : les siens et ceux de toute l'equipe) et creneaux bloques a la main
    $plages = array_merge(finalyn_reservations_plages($avec, $today, null, $dureeDefaut, $sauf), finalyn_bloques_plages($today, null, $dureeDefaut));
} catch (Throwable $e) {
    error_log('finalyn availability: ' . $e->getMessage());
}

$tzZ = new DateTimeZone(FINALYN_AGENDA_TZ);
$jour = new DateTimeImmutable('today', $tzZ);
$limite = $jour->modify('+190 days'); // le calendrier public va jusqu'a six mois

// Agendas relies (admin > Calendrier > Agendas relies) : toute l'equipe, ou la personne du lien
try {
    $plages = array_merge($plages, finalyn_agendas_occupe($jour->getTimestamp(), $limite->getTimestamp(), false, $avec, $sauf)['plages']);
} catch (Throwable $e) {
    error_log('finalyn availability (agendas): ' . $e->getMessage());
}

if ($plages) {
    usort($plages, function ($x, $y) { return $x[0] <=> $y[0]; });
    for (; $jour < $limite; $jour = $jour->modify('+1 day')) {
        if (!in_array((int)$jour->format('N'), $avail['days'], true)) continue;
        $ds = $jour->format('Y-m-d');
        foreach ($avail['slots'] as $h) {
            $c = finalyn_creneau_ts($ds, $h, $duree);
            if ($c && !finalyn_creneau_libre($plages, $c[0], $c[1])) $taken[$ds][] = $h;
        }
    }
}

// Un jour dont tous les creneaux sont pris est considere comme complet
$slotCount = max(1, count($avail['slots']));
foreach ($taken as $d => $times) {
    $taken[$d] = array_values(array_unique($times));
    if (count($taken[$d]) >= $slotCount) { $blocked[$d] = true; }
}

echo json_encode([
    'blocked'  => array_keys($blocked),
    'taken'    => (object)$taken,
    'days'     => $avail['days'],
    'slots'    => $avail['slots'],
    'duration' => $duree,
    'durees'   => $sauf ? [$duree] : ($avec !== '' ? FINALYN_DUREES_PERSO : [$dureeDefaut]),
    'avec'     => $avec !== '' ? ['id' => $avec, 'nom' => finalyn_personnes()[$avec]] : null,
], JSON_UNESCAPED_UNICODE);
