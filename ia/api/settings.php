<?php
/** Reglages de disponibilite du calendrier (style Calendly) et destinataires de l'equipe, stockes en base. */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config_load.php';

/** Adresses par defaut de l'equipe : notify_email de la config, et Tania. */
function finalyn_equipe_defaut() {
    $cfg = finalyn_config();
    return finalyn_emails_propres([(string)($cfg['notify_email'] ?? ''), 'tania@finalyn.com']);
}

/** Nettoie une liste d'adresses : valides, en minuscules, sans doublon. */
function finalyn_emails_propres($liste) {
    $out = [];
    foreach ((array)$liste as $e) {
        $e = strtolower(trim((string)$e));
        if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) && !in_array($e, $out, true)) $out[] = $e;
    }
    return $out;
}

/** Adresses de l'equipe qui recoivent les reservations et les annulations (reglees dans l'admin, sinon par defaut). */
function finalyn_equipe_emails() {
    try {
        $s = finalyn_db()->prepare('SELECT sval FROM settings WHERE skey = ?');
        $s->execute(['destinataires']);
        $raw = $s->fetchColumn();
        if ($raw) {
            $j = finalyn_emails_propres(json_decode($raw, true));
            if ($j) return $j;
        }
    } catch (Throwable $e) {
        error_log('finalyn destinataires: ' . $e->getMessage());
    }
    return finalyn_equipe_defaut();
}

function finalyn_equipe_emails_save($liste) {
    finalyn_db()->prepare('INSERT INTO settings (skey, sval) VALUES (?, ?) ON CONFLICT(skey) DO UPDATE SET sval = excluded.sval')
        ->execute(['destinataires', json_encode(array_values(finalyn_emails_propres($liste)))]);
}

function finalyn_avail_default() {
    return [
        'days'     => [1, 2, 3, 4, 5], // ISO : 1=lundi .. 7=dimanche
        'slots'    => ['08:00', '09:00', '10:00', '11:00', '14:00', '15:00', '16:00', '17:00'],
        'duration' => 30,
    ];
}

function finalyn_avail() {
    $def = finalyn_avail_default();
    try {
        $pdo = finalyn_db();
        $s = $pdo->prepare('SELECT sval FROM settings WHERE skey = ?');
        $s->execute(['availability']);
        $raw = $s->fetchColumn();
        if ($raw) {
            $j = json_decode($raw, true);
            if (is_array($j)) {
                return [
                    'days'     => (isset($j['days']) && is_array($j['days']) && $j['days']) ? array_values(array_map('intval', $j['days'])) : $def['days'],
                    'slots'    => (isset($j['slots']) && is_array($j['slots']) && $j['slots']) ? array_values($j['slots']) : $def['slots'],
                    'duration' => isset($j['duration']) ? (int)$j['duration'] : $def['duration'],
                ];
            }
        }
    } catch (Throwable $e) {
        error_log('finalyn avail: ' . $e->getMessage());
    }
    return $def;
}

function finalyn_avail_save($cfg) {
    $pdo = finalyn_db();
    $pdo->prepare('INSERT INTO settings (skey, sval) VALUES (?, ?) ON CONFLICT(skey) DO UPDATE SET sval = excluded.sval')
        ->execute(['availability', json_encode($cfg)]);
}
