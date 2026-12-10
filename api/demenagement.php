<?php
/**
 * Décembre 2026 : plus de /ia sur finalyn.ch, le dossier ia/api est devenu api/ (et ia/admin, admin/).
 * Le `git pull` déplace le code, mais pas ce qui n'est pas dans Git : la configuration secrète (config.php),
 * la base (.data) et le cache (.cache) restent dans l'ancien dossier ia/api. Ils sont déplacés ici une seule
 * fois, au premier appel du serveur des rendez-vous ou de l'administration, puis l'ancien dossier vide est
 * retiré. Rien n'est écrasé : si l'élément existe déjà ici, l'ancien reste où il est.
 * Chargé en tout premier par config_load.php, db.php et guard.php. Sans effet une fois le déménagement fait.
 */
(function () {
    $ancien = dirname(__DIR__) . '/ia/api';
    if (!is_dir($ancien)) return;
    $noms = ['config.php', '.data', '.cache'];
    $reste = false;
    foreach ($noms as $n) {
        if (file_exists($ancien . '/' . $n)) $reste = true;
    }
    if ($reste) {
        // un seul appel déménage à la fois : les autres attendent qu'il ait fini avant de créer la base ici
        $verrou = @fopen($ancien . '/.demenagement', 'c');
        if ($verrou) flock($verrou, LOCK_EX);
        foreach ($noms as $n) {
            $de = $ancien . '/' . $n;
            $vers = __DIR__ . '/' . $n;
            if (file_exists($de) && !file_exists($vers)) {
                if (!@rename($de, $vers)) error_log('finalyn : déménagement impossible de ' . $de . ' vers ' . $vers);
            }
        }
        if ($verrou) {
            flock($verrou, LOCK_UN);
            fclose($verrou);
        }
        @unlink($ancien . '/.demenagement');
    }
    // retire les dossiers restés vides (ia/api/mail-img, ia/api, ia/admin, ia)
    foreach ([$ancien . '/mail-img', $ancien, dirname($ancien) . '/admin', dirname($ancien)] as $d) {
        if (is_dir($d)) @rmdir($d);
    }
})();
