<?php
/**
 * Calendrier d'abonnement « Rendez-vous Finalyn » (voir abonnement.php), relu par l'agenda de chaque
 * personne de l'equipe. Acces par cle secrete : https://finalyn.ch/ia/api/flux.php?k=<cle>
 */
require __DIR__ . '/config_load.php';
require __DIR__ . '/db.php';
require __DIR__ . '/settings.php';
require __DIR__ . '/abonnement.php';

header('X-Robots-Tag: noindex, nofollow');
$k = isset($_GET['k']) ? (string)$_GET['k'] : '';
$cle = finalyn_flux_cle(false);
if ($cle === '' || !preg_match('/^[a-f0-9]{32}$/', $k) || !hash_equals($cle, $k)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Calendrier introuvable.');
}

$duree = max(5, (int)(finalyn_avail()['duration'] ?? 30));
header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: inline; filename="rendez-vous-finalyn.ics"');
header('Cache-Control: no-store, private');
echo finalyn_flux_ics($duree);
