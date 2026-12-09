<?php
/** Bootstrap commun a toutes les pages du back-office. */
require_once __DIR__ . '/auth.php';
finalyn_require_login();
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/../api/settings.php';

$pdo = finalyn_db();
$csrf = finalyn_csrf();

function admin_flash_set($msg, $err = false) { $_SESSION['flash'] = ['msg' => $msg, 'err' => $err]; }
function admin_redirect($to) { header('Location: ' . $to); exit; }
function scalar($pdo, $sql, $p = []) { $s = $pdo->prepare($sql); $s->execute($p); return (int)$s->fetchColumn(); }
function fr_dt($s) { $t = strtotime($s . ' UTC'); return $t ? date('d.m.Y H:i', $t) : h($s); }
function fr_d($s)  { $t = strtotime($s); return $t ? date('d.m.Y', $t) : h($s); }
/** « lun. 14 déc. » (avec l'année si ce n'est pas l'année en cours). */
function fr_jour_court($s) {
    $t = strtotime((string)$s);
    if (!$t) return h($s);
    $j = ['', 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.', 'dim.'];
    $m = ['', 'janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
    return $j[(int)date('N', $t)] . ' ' . (int)date('j', $t) . ' ' . $m[(int)date('n', $t)] . (date('Y', $t) !== date('Y') ? ' ' . date('Y', $t) : '');
}
function statut_badge($s) {
    $txt = ['confirmed' => 'Confirmé', 'done' => 'Fait', 'cancelled' => 'Annulé'][$s] ?? $s;
    return '<span class="badge ' . h($s) . '">' . h($txt) . '</span>';
}
function flash_render() {
    if (!empty($_SESSION['flash'])) {
        $f = $_SESSION['flash']; unset($_SESSION['flash']);
        echo '<div class="adm-flash' . (!empty($f['err']) ? ' err' : '') . '">' . h($f['msg']) . '</div>';
    }
}
