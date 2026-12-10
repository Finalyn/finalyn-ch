<?php
/**
 * Apercu, dans un nouvel onglet, de l'e-mail qu'un client va recevoir (remerciement, lien de visio),
 * avec ce qui est saisi dans la fenetre. Rien n'est envoye ni enregistre, aucun Meet n'est cree.
 */
require __DIR__ . '/boot.php';
require_once __DIR__ . '/../api/mail.php';
require_once __DIR__ . '/../api/agendas.php';
require_once __DIR__ . '/../api/google.php';

header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !finalyn_csrf_ok($_POST['csrf'] ?? '')) {
    http_response_code(400); header('Content-Type: text/plain; charset=utf-8'); exit('Session expirée : rechargez la page de l\'administration.');
}
$q = $pdo->prepare('SELECT * FROM bookings WHERE id = ?');
$q->execute([(int)($_POST['id'] ?? 0)]);
$b = $q->fetch(PDO::FETCH_ASSOC);
if (!$b) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('Rendez-vous introuvable.'); }
// la langue choisie dans la fenêtre (rien n'est enregistré ici)
if (in_array($_POST['lang'] ?? '', ['fr', 'en'], true)) $b['lang'] = $_POST['lang'];

$exemple = false;
if (($_POST['apercu'] ?? '') === 'meet') {
    $lien = finalyn_meet_lien_ok($_POST['lien'] ?? '');
    if ($lien !== '' && empty($_POST['nouveau'])) {
        $b['meet'] = $lien;
    } elseif (empty($b['meet']) || !empty($_POST['nouveau']) || trim((string)($_POST['lien'] ?? '')) === '') {
        $b['meet'] = 'https://meet.google.com/abc-defg-hij'; // le vrai lien est cree a l'envoi
        $exemple = true;
    }
    $m = finalyn_booking_mail('meet', $b);
} elseif (($_POST['apercu'] ?? '') === 'deplace') {
    // la nouvelle heure saisie dans la fenetre « Déplacer » (rien n'est enregistre)
    $avant = ['date' => $b['slot_date'], 'time' => $b['slot_time']];
    $b['ics_uid'] = finalyn_resa_uid($b);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['date'] ?? ''))) $b['slot_date'] = $_POST['date'];
    if (preg_match('/^\d{2}:\d{2}/', (string)($_POST['time'] ?? ''))) $b['slot_time'] = substr($_POST['time'], 0, 5);
    $signe = (string)($_POST['signe'] ?? '');
    $m = finalyn_booking_mail('deplace', $b, [
        'avant' => $avant, 'par' => 'equipe',
        'note'  => (string)($_POST['note'] ?? ''),
        'signe' => isset(finalyn_personnes()[$signe]) ? $signe : '',
    ]);
} else {
    $signe = (string)($_POST['signe'] ?? '');
    $m = finalyn_booking_mail('done', $b, [
        'note'  => (string)($_POST['note'] ?? ''),
        'signe' => isset(finalyn_personnes()[$signe]) ? $signe : '',
        'suite' => !empty($_POST['suite']),
    ]);
}
if (!$m) { http_response_code(400); header('Content-Type: text/plain; charset=utf-8'); exit('Pas d\'e-mail à montrer pour ce rendez-vous.'); }

// images jointes (cid:) affichees directement
$html = $m['html'];
foreach (finalyn_mail_images($html) as $img) {
    $html = str_replace('cid:' . $img['cid'], 'data:' . $img['type'] . ';base64,' . base64_encode($img['data']), $html);
}
$bandeau = '<div style="font-family:Inter,system-ui,sans-serif;background:#0b0b0c;color:#fff;padding:12px 18px;font-size:14px;line-height:1.5;">'
    . '<strong>Aperçu</strong>, rien n\'est envoyé. Objet : ' . h($m['sujet']) . ' · À : ' . h($b['email'])
    . ($exemple ? '<br><span style="color:#b4b4bb;">Lien d\'exemple : le vrai lien Google Meet est créé au moment de l\'envoi.</span>' : '')
    . '</div>';
header('Content-Type: text/html; charset=utf-8');
echo preg_replace_callback('/<body[^>]*>/', function ($m) use ($bandeau) { return $m[0] . $bandeau; }, $html, 1);
