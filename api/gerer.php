<?php
/**
 * Page du client pour son rendez-vous, via le lien signe (id + jeton) de ses e-mails :
 * le deplacer (calendrier du site, en mode « déplacer ») ou l'annuler.
 * Ouvrir le lien ne change rien : l'annulation demande un clic sur le bouton (POST). Les messageries
 * qui ouvrent les liens toutes seules pour les verifier n'annulent donc plus de rendez-vous.
 */
require_once __DIR__ . '/deplacement.php';

$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$id = (int)($post ? ($_POST['id'] ?? 0) : ($_GET['id'] ?? 0));
$t  = (string)($post ? ($_POST['t'] ?? '') : ($_GET['t'] ?? ''));
$row = finalyn_resa_par_jeton($id, $t);

$state = 'invalid'; // gerer | ok (annule a l'instant) | already | past | invalid
if ($row) {
    if ($row['status'] === 'cancelled') $state = 'already';
    elseif (!finalyn_resa_modifiable($row)) $state = 'past';
    else $state = 'gerer';
}

if ($state === 'gerer' && $post && ($_POST['action'] ?? '') === 'annuler') {
    $pdo = finalyn_db();
    $up = $pdo->prepare("UPDATE bookings SET status = 'cancelled' WHERE id = ? AND status = 'confirmed'");
    $up->execute([(int)$row['id']]);
    if ($up->rowCount() > 0) {
        $state = 'ok';
        // l'evenement Google du Meet n'a plus lieu d'etre (au mieux)
        try { finalyn_meet_supprimer($row); } catch (Throwable $e) { error_log('finalyn annuler (meet): ' . $e->getMessage()); }
        // E-mail au client (on espere le revoir)
        finalyn_booking_notify('client_cancel', $row);
        // Notification a l'equipe (un seul e-mail a toutes les adresses, Reply-To = client)
        $equipe = finalyn_equipe_emails();
        if ($equipe) {
            $cfg   = finalyn_config();
            $from  = $cfg['from_email'] ?? 'noreply@finalyn.com';
            $nom   = $row['firstname'] . ' ' . $row['lastname'];
            $quand = finalyn_date_longue($row['slot_date'], 'fr') . ' à ' . $row['slot_time'];
            $h = function ($s) { return htmlspecialchars((string)$s); };
            $avecNom = finalyn_personnes()[(string)($row['avec'] ?? '')] ?? '';
            $texte = "Le client a annulé son rendez-vous depuis le lien de ses e-mails.\n\n"
                . ($avecNom !== '' ? 'Avec       : ' . $avecNom . "\n" : '')
                . 'Nom        : ' . $nom . "\n"
                . 'E-mail     : ' . $row['email'] . "\n"
                . 'Entreprise : ' . ($row['company'] ?? '') . "\n"
                . 'Créneau    : ' . $quand . "\n\nLe créneau est de nouveau libre sur le site.\n";
            $par = finalyn_email_p($h($row['firstname']) . ' a annulé son rendez-vous depuis le lien de ses e-mails. Le créneau est de nouveau libre sur le site.')
                . finalyn_email_details([
                    ['Créneau annulé', $h($quand) . ($avecNom !== '' ? ', avec ' . $h($avecNom) : '')],
                    ['Entreprise', $h($row['company'] ?? '')],
                    ['E-mail', '<a href="mailto:' . $h($row['email']) . '" style="color:#0b0b0c;text-decoration:underline;">' . $h($row['email']) . '</a>'],
                ]);
            $html = finalyn_email_html([$nom, 'a annulé son rendez-vous.'], $par,
                [['label' => 'Ouvrir l\'administration', 'url' => 'https://finalyn.ch/admin', 'primary' => false]],
                ['preheader' => ($row['company'] ?? '') . ' · ' . $quand]);
            finalyn_send_mail($equipe, 'Annulation : ' . $nom . ' (' . ($row['company'] ?? '') . ')', $texte, $from, $row['email'], null, $html);
        }
    } else {
        $state = 'already';
    }
}

// Langue de la page : celle de la reservation, sinon ?l=en
$en = ($row && ($row['lang'] ?? '') === 'en') || (!$row && ($_GET['l'] ?? '') === 'en');
$lang = $en ? 'en' : 'fr';
$contact = finalyn_contact_email();
$h = function ($s) { return htmlspecialchars((string)$s); };

$titres = $en ? [
    'ok'      => ['Your call', 'is cancelled.'],
    'already' => ['This call', 'was already cancelled.'],
    'past'    => ['This call', 'is in the past.'],
    'invalid' => ['This link', 'is not valid.'],
] : [
    'ok'      => ['Votre rendez-vous', 'est annulé.'],
    'already' => ['Ce rendez-vous', 'était déjà annulé.'],
    'past'    => ['Ce rendez-vous', 'est passé.'],
    'invalid' => ['Ce lien', 'n\'est pas valide.'],
];
$messages = $en ? [
    'ok'      => 'Noted, your call is cancelled. We hope to talk to you soon: pick the slot that suits you whenever you like.',
    'already' => 'This call had already been cancelled. You can book a new one at any time.',
    'past'    => 'This call has already taken place, there is nothing to change. To plan a new one, it is this way.',
    'invalid' => 'This link is not valid or has expired.' . ($contact !== '' ? ' For any question, write to us at ' . $contact . '.' : ''),
] : [
    'ok'      => "C'est noté, votre rendez-vous est annulé. On espère vous revoir très vite : reprenez le créneau qui vous arrange quand vous voulez.",
    'already' => 'Ce rendez-vous avait déjà été annulé. Vous pouvez en reprendre un nouveau à tout moment.',
    'past'    => "Ce rendez-vous est déjà passé, il n'y a plus rien à changer. Pour en planifier un nouveau, c'est par ici.",
    'invalid' => "Ce lien n'est pas valide ou a expiré." . ($contact !== '' ? ' Pour toute question, écrivez-nous à ' . $contact . '.' : ''),
];
$bouton = $en ? 'Book a call' : 'Prendre un rendez-vous';
$rdv    = $en ? '/en/#rdv' : '/#rdv';
// pris sur le lien d'une personne : on reprend rendez-vous avec elle
if ($row && preg_match('/^[a-z0-9-]{1,60}$/', (string)($row['avec'] ?? ''))) $rdv = ($en ? '/en/' : '/') . 'rdv/' . $row['avec'];

$infos = '';
if ($state === 'gerer') {
    $titre = $en ? ['Your call on', finalyn_date_longue($row['slot_date'], 'en') . ' at ' . $row['slot_time'] . '.']
                 : ['Votre rendez-vous du', finalyn_date_longue($row['slot_date'], 'fr') . ' à ' . $row['slot_time'] . '.'];
    $avecNom = finalyn_personnes()[(string)($row['avec'] ?? '')] ?? '';
    $duree = finalyn_duree_txt(finalyn_resa_duree($row));
    $msg = $en
        ? $duree . ' video call with ' . ($avecNom !== '' ? $avecNom : 'the Finalyn team') . ' (Swiss time). Something came up? Move it to another slot, or cancel it.'
        : 'Visioconférence de ' . $duree . ' avec ' . ($avecNom !== '' ? $avecNom : 'l\'équipe Finalyn') . ' (heure suisse). Un empêchement ? Déplacez-le sur un autre créneau, ou annulez-le.';
    if (!empty($row['meet'])) {
        $infos = '<p class="visio">' . ($en ? 'Video call link: ' : 'Lien de la visio : ')
            . '<a href="' . $h($row['meet']) . '">' . $h(finalyn_meet_court($row['meet'])) . '</a></p>';
    }
    $bouton = $en ? 'Reschedule' : 'Déplacer le rendez-vous';
    $rdv = ($en ? '/en/' : '/') . '?deplacer=' . (int)$row['id'] . '&t=' . rawurlencode((string)$row['token']) . '#rdv';
} else {
    $titre = $titres[$state];
    $msg = $messages[$state];
}
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header('Referrer-Policy: no-referrer');
?>
<!DOCTYPE html>
<html lang="<?= $en ? 'en' : 'fr-CH' ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= $h(implode(' ', $titre)) ?> · Finalyn</title>
<meta name="robots" content="noindex">
<link rel="icon" type="image/png" href="/favicon.png">
<link rel="icon" type="image/svg+xml" href="/favicon.svg">
<link rel="preload" href="/assets/fonts/inter-latin.woff2" as="font" type="font/woff2" crossorigin>
<style>
  @font-face { font-family: 'Inter'; font-style: normal; font-weight: 100 900; font-display: swap;
    src: url('/assets/fonts/inter-latin.woff2') format('woff2'); }
  :root { --ink: #0b0b0c; --muted: #96969d; --text: #3f3f46; --frame: 12px; --radius: 28px;
    --ressort: cubic-bezier(.22, 1, .36, 1); }
  * { box-sizing: border-box; }
  html, body { margin: 0; }
  body { min-height: 100vh; min-height: 100svh; display: flex; flex-direction: column; background: #fff; color: var(--ink);
    font-family: 'Inter', system-ui, -apple-system, 'Segoe UI', sans-serif; -webkit-font-smoothing: antialiased; }
  .tete { padding: 28px clamp(18px, 3.2vw, 48px) 0; }
  .tete img { display: block; width: 92px; height: auto; }
  .corps { flex: 1; display: flex; flex-direction: column; justify-content: center;
    padding: clamp(40px, 8vh, 96px) clamp(18px, 3.2vw, 48px) 32px; max-width: 760px; }
  h1 { margin: 0; font-size: clamp(36px, 5.4vw, 60px); line-height: 1.06; font-weight: 500; letter-spacing: -0.035em; }
  h1 span { display: block; }
  h1 .muted { color: var(--muted); }
  p { margin: 22px 0 0; max-width: 500px; font-size: 17px; line-height: 1.6; color: var(--text); }
  p.visio { margin-top: 10px; font-size: 15px; }
  p.visio a { color: var(--ink); }
  .actions { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; margin-top: 32px; }
  .actions form { margin: 0; }
  .btn-rdv { position: relative; display: inline-flex; align-items: center; align-self: flex-start; height: 56px;
    padding: 0 28px 0 84px; border-radius: 999px; background: var(--ink); color: #fff; font-size: 16px; font-weight: 600;
    letter-spacing: -.01em; text-decoration: none; overflow: hidden; white-space: nowrap;
    box-shadow: 0 1px 2px rgba(0,0,0,.2), 0 14px 28px -14px rgba(0,0,0,.5); }
  .btn-rdv .pastille { position: absolute; left: 5px; top: 5px; bottom: 5px; width: 64px; display: flex; align-items: center;
    justify-content: center; border-radius: 999px; background: #fff; color: var(--ink);
    box-shadow: inset 0 -2px 4px rgba(0,0,0,.12); transition: width .65s var(--ressort); }
  .btn-rdv svg { width: 24px; height: 24px; }   /* la flèche en points du site */
  .btn-rdv:hover .pastille, .btn-rdv:focus-visible .pastille { width: 74px; }
  .btn-annuler { height: 56px; padding: 0 26px; border: 0; border-radius: 999px; background: #f4f4f5; color: var(--ink);
    font: inherit; font-size: 16px; font-weight: 600; letter-spacing: -.01em; cursor: pointer; transition: background .2s; }
  .btn-annuler:hover, .btn-annuler:focus-visible { background: #e9e9ec; }
  /* Petit téléphone : pilule plus serrée, pour que « Déplacer le rendez-vous » garde sa marge à droite */
  @media (max-width: 380px) {
    .btn-rdv { padding: 0 22px 0 74px; font-size: 15px; }
    .btn-rdv .pastille { width: 58px; }
    .btn-rdv:hover .pastille, .btn-rdv:focus-visible .pastille { width: 66px; }
    .btn-annuler { padding: 0 22px; font-size: 15px; }
  }
  .alpes { margin: 0 var(--frame) var(--frame); border-radius: var(--radius); overflow: hidden; line-height: 0; }
  .alpes img { display: block; width: 100%; height: clamp(180px, 34vh, 380px); object-fit: cover; object-position: 62% 30%; }
  /* Sur grand écran, l'Eiger occupe le bas de la page comme sur l'accueil, le texte se pose sur le ciel */
  @media (min-width: 900px) {
    body { position: relative; }
    .tete, .corps { position: relative; z-index: 1; }
    .corps { flex: 0 0 auto; padding-top: clamp(56px, 14vh, 150px); }
    .alpes { position: absolute; z-index: 0; left: var(--frame); right: var(--frame); bottom: var(--frame); margin: 0;
      height: min(64vh, 50vw); }
    .alpes img { height: 100%; object-position: 70% 0; }
  }
</style>
</head>
<body>
  <header class="tete"><a href="<?= $en ? '/en/' : '/' ?>"><img src="/assets/logo-finalyn.svg" alt="Finalyn" width="92" height="25"></a></header>
  <main class="corps">
    <h1><span class="muted"><?= $h($titre[0]) ?></span><span><?= $h($titre[1]) ?></span></h1>
    <p><?= $h($msg) ?></p>
    <?= $infos ?>
    <div class="actions">
      <a class="btn-rdv" href="<?= $h($rdv) ?>">
        <span class="pastille" aria-hidden="true"><svg viewBox="0 0 24 24" fill="currentColor"><circle cx="6" cy="12" r="1.5"/><circle cx="10" cy="12" r="1.5"/><circle cx="14" cy="12" r="1.5"/><circle cx="18" cy="12" r="1.5"/><circle cx="14" cy="8" r="1.5"/><circle cx="10" cy="4" r="1.5"/><circle cx="14" cy="16" r="1.5"/><circle cx="10" cy="20" r="1.5"/></svg></span>
        <?= $h($bouton) ?>
      </a>
<?php if ($state === 'gerer'): ?>
      <form method="post" action="/api/gerer.php">
        <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
        <input type="hidden" name="t" value="<?= $h($row['token']) ?>">
        <input type="hidden" name="action" value="annuler">
        <button type="submit" class="btn-annuler"><?= $en ? 'Cancel the call' : 'Annuler le rendez-vous' ?></button>
      </form>
<?php endif; ?>
    </div>
  </main>
  <div class="alpes" aria-hidden="true"><img src="/assets/alpes-eiger-1200.webp" srcset="/assets/alpes-eiger-1200.webp 1200w, /assets/alpes-eiger-2000.webp 2000w" sizes="100vw" alt=""></div>
</body>
</html>
