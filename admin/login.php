<?php
require __DIR__ . '/auth.php';

if (finalyn_is_logged()) { header('Location: index.php'); exit; }

$error = '';
$now = time();

// Throttle simple anti-force-brute
$fails = $_SESSION['login_fails'] ?? ['n' => 0, 'until' => 0];
$locked = $fails['until'] > $now;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($locked) {
        $error = 'Trop de tentatives. Réessayez dans une minute.';
    } elseif (!finalyn_password_configured()) {
        $error = "Aucun mot de passe n'est défini dans api/config.php (champ admin_password).";
    } elseif (finalyn_password_ok($_POST['password'] ?? '')) {
        session_regenerate_id(true);
        $_SESSION['finalyn_admin'] = true;
        unset($_SESSION['login_fails']);
        header('Location: index.php');
        exit;
    } else {
        usleep(600000); // ralentit les tentatives
        $fails['n'] = (int)$fails['n'] + 1;
        if ($fails['n'] >= 5) { $fails = ['n' => 0, 'until' => $now + 60]; }
        $_SESSION['login_fails'] = $fails;
        $error = 'Mot de passe incorrect.';
    }
}
?>
<!DOCTYPE html>
<html lang="fr-CH">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Connexion · Administration Finalyn</title>
<link rel="icon" type="image/png" href="/favicon.png">
<link rel="icon" type="image/svg+xml" href="/favicon.svg">
<link rel="preload" href="/assets/fonts/inter-latin.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . "/style.css") ?>">
</head>
<body class="login-body">
  <header class="login-tete"><a href="/"><img src="/assets/logo-finalyn.svg" alt="Finalyn" width="92" height="25"></a></header>
  <form class="login-card" method="post" autocomplete="off">
    <h1 class="login-titre"><span class="muted">Administration</span><span>du site.</span></h1>
    <?php if ($error): ?><div class="login-error"><?= h($error) ?></div><?php endif; ?>
    <label class="login-label" for="password">Mot de passe</label>
    <input class="login-input" type="password" name="password" id="password" required autofocus>
    <button class="login-btn" type="submit">
      <span class="pastille" aria-hidden="true"><svg viewBox="0 0 24 24" fill="currentColor"><circle cx="6" cy="12" r="1.5"/><circle cx="10" cy="12" r="1.5"/><circle cx="14" cy="12" r="1.5"/><circle cx="18" cy="12" r="1.5"/><circle cx="14" cy="8" r="1.5"/><circle cx="10" cy="4" r="1.5"/><circle cx="14" cy="16" r="1.5"/><circle cx="10" cy="20" r="1.5"/></svg></span>
      Se connecter
    </button>
  </form>
  <div class="login-alpes" aria-hidden="true"><img src="/assets/alpes-eiger-1200.webp" srcset="/assets/alpes-eiger-1200.webp 1200w, /assets/alpes-eiger-2000.webp 2000w" sizes="100vw" alt=""></div>
</body>
</html>
