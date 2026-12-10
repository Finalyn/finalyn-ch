<?php
/**
 * Relier le compte Google d'une personne (liens Meet des rendez-vous).
 * 1) calendar.php envoie ici avec ?connecter=<mot du lien> : on part chez Google.
 * 2) Google revient ici avec ?code=...&state=... : on garde le jeton (en base, jamais montre).
 * Adresse a declarer dans Google Cloud : https://finalyn.ch/ia/admin/google.php
 */
require __DIR__ . '/boot.php';
require_once __DIR__ . '/../api/agendas.php';
require_once __DIR__ . '/../api/google.php';

$retour = 'calendar.php#google';

// 1) Depart vers Google
if (isset($_GET['connecter'])) {
    if (!finalyn_csrf_ok($_GET['csrf'] ?? '')) { admin_flash_set('Session expirée, recommencez.', true); admin_redirect($retour); }
    $slug = (string)$_GET['connecter'];
    if (!isset(finalyn_personnes()[$slug])) { admin_flash_set('Personne inconnue : ajoutez-la d\'abord dans « Agendas reliés ».', true); admin_redirect($retour); }
    if (!finalyn_google_client()) { admin_flash_set('Configurez d\'abord l\'application Google (ID client et code secret).', true); admin_redirect($retour); }
    $etat = bin2hex(random_bytes(16));
    $_SESSION['google_etat'] = ['etat' => $etat, 'slug' => $slug, 'le' => time()];
    header('Location: ' . finalyn_google_url_connexion($etat));
    exit;
}

// 2) Retour de Google
$attendu = $_SESSION['google_etat'] ?? null;
unset($_SESSION['google_etat']);
if (!is_array($attendu) || !hash_equals((string)$attendu['etat'], (string)($_GET['state'] ?? '')) || time() - (int)$attendu['le'] > 900) {
    admin_flash_set('Connexion à Google interrompue ou trop ancienne : recommencez depuis « Connecter Google ».', true);
    admin_redirect($retour);
}
$prenom = finalyn_personnes()[$attendu['slug']] ?? $attendu['slug'];
if (!empty($_GET['error'])) {
    admin_flash_set($_GET['error'] === 'access_denied'
        ? 'Connexion annulée : Google n\'a pas reçu votre accord.'
        : 'Google a refusé la connexion (' . mb_substr((string)$_GET['error'], 0, 80) . ').', true);
    admin_redirect($retour);
}
[$compte, $err] = finalyn_google_echanger((string)($_GET['code'] ?? ''));
if (!$compte) { admin_flash_set($err, true); admin_redirect($retour); }

$comptes = finalyn_google_comptes();
$comptes[$attendu['slug']] = $compte;
finalyn_google_comptes_save($comptes);
admin_flash_set('Compte Google de ' . $prenom . ' relié' . ($compte['email'] !== '' ? ' (' . $compte['email'] . ')' : '')
    . '. Ses rendez-vous reçoivent maintenant leur lien Meet tout seuls. Cliquez sur « Essayer » pour vérifier.');
admin_redirect($retour);
