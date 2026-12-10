<?php
/**
 * Disponibilites du calendrier public : jours ouvres, creneaux, dates bloquees/completes.
 * Sans parametre : le lien commun (finalyn.ch/rdv), toute l'equipe doit etre libre.
 * Avec ?avec=jack : le lien de Jack seul (finalyn.ch/rdv/jack), seuls son agenda et ses rendez-vous comptent.
 */
require __DIR__ . '/guard.php';
require __DIR__ . '/db.php';
require __DIR__ . '/settings.php';
require __DIR__ . '/agendas.php';

finalyn_json_out();   // Cache-Control: no-store : un creneau pris ou un agenda modifie se voit a la visite suivante
finalyn_check_origin();

$avec = finalyn_personne_demandee(is_string($_GET['avec'] ?? null) ? $_GET['avec'] : '');
if ($avec === null) finalyn_die(404, 'Lien de rendez-vous inconnu.');
[$sqlAvec, $parAvec] = finalyn_reservations_de($avec);

$avail = finalyn_avail();
$today = gmdate('Y-m-d');
$blocked = [];
$taken = []; // { 'YYYY-MM-DD' : ['HH:MM', ...] } creneaux indisponibles (reserves ou bloques)

try {
    $pdo = finalyn_db();
    $slotCount = max(1, count($avail['slots']));

    $stmt = $pdo->prepare('SELECT slot_date FROM blocked_dates WHERE slot_date >= ?');
    $stmt->execute([$today]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $d) { $blocked[$d] = true; }

    // Creneaux deja reserves (lien d'une personne : les siens et ceux de toute l'equipe)
    $stmt = $pdo->prepare("SELECT slot_date, slot_time FROM bookings WHERE status != 'cancelled' AND slot_date >= ?" . $sqlAvec);
    $stmt->execute(array_merge([$today], $parAvec));
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) { $taken[$r['slot_date']][] = $r['slot_time']; }

    // Creneaux bloques a la main par l'admin
    $stmt = $pdo->prepare("SELECT slot_date, slot_time FROM blocked_slots WHERE slot_date >= ?");
    $stmt->execute([$today]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) { $taken[$r['slot_date']][] = $r['slot_time']; }

} catch (Throwable $e) {
    error_log('finalyn availability: ' . $e->getMessage());
}

// Agendas relies de l'equipe (admin > Calendrier > Agendas relies) : une heure n'est proposee
// que si les personnes concernees (toutes, ou celle du lien) sont libres sur toute la duree du rendez-vous.
try {
    $tzZ = new DateTimeZone(FINALYN_AGENDA_TZ);
    $jour = new DateTimeImmutable('today', $tzZ);
    $limite = $jour->modify('+190 days'); // le calendrier public va jusqu'a six mois
    $occ = finalyn_agendas_occupe($jour->getTimestamp(), $limite->getTimestamp(), false, $avec);
    if ($occ['plages']) {
        for (; $jour < $limite; $jour = $jour->modify('+1 day')) {
            if (!in_array((int)$jour->format('N'), $avail['days'], true)) continue;
            $ds = $jour->format('Y-m-d');
            foreach ($avail['slots'] as $h) {
                $c = finalyn_creneau_ts($ds, $h, $avail['duration']);
                if ($c && !finalyn_creneau_libre($occ['plages'], $c[0], $c[1])) $taken[$ds][] = $h;
            }
        }
    }
} catch (Throwable $e) {
    error_log('finalyn availability (agendas): ' . $e->getMessage());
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
    'duration' => $avail['duration'],
    'avec'     => $avec !== '' ? ['id' => $avec, 'nom' => finalyn_personnes()[$avec]] : null,
], JSON_UNESCAPED_UNICODE);
