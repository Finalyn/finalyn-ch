<?php
/**
 * Google Meet : un lien Meet par rendez-vous.
 *
 * Chaque personne de l'equipe peut relier son compte Google (admin, page Calendrier, « Google Meet »).
 * Le Meet d'un rendez-vous pris sur son lien (finalyn.ch/rdv/jack) est cree dans SON Google Agenda :
 * elle en est l'organisatrice et l'hote. Les rendez-vous du lien commun, ou d'une personne qui n'a pas
 * relie de compte, passent par le compte par defaut.
 *
 * L'evenement Google invite le client et l'equipe (adresses « Qui reçoit les reservations » et comptes
 * Google relies) : ils entrent dans la visio sans attendre d'etre admis. Google n'envoie aucun e-mail
 * (sendUpdates=none) : ce sont les e-mails du site qui portent le lien.
 *
 * Secrets : l'ID client et le code secret de l'application Google (config.php, sinon saisis dans l'admin
 * et gardes en base) et le jeton de chaque compte (en base, api/.data). Jamais versionnes, jamais
 * envoyes au navigateur.
 */
require_once __DIR__ . '/config_load.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/mail.php';

const FINALYN_GOOGLE_SCOPES = 'openid email https://www.googleapis.com/auth/calendar.events';
const FINALYN_GOOGLE_TZ = 'Europe/Zurich';

/* ---------------------------------------------------------------- Reglages */

function finalyn_reglage($cle) {
    $s = finalyn_db()->prepare('SELECT sval FROM settings WHERE skey = ?');
    $s->execute([$cle]);
    $v = $s->fetchColumn();
    return $v === false ? null : (string)$v;
}

function finalyn_reglage_set($cle, $val) {
    if ($val === null) {
        finalyn_db()->prepare('DELETE FROM settings WHERE skey = ?')->execute([$cle]);
        return;
    }
    finalyn_db()->prepare('INSERT INTO settings (skey, sval) VALUES (?, ?) ON CONFLICT(skey) DO UPDATE SET sval = excluded.sval')
        ->execute([$cle, (string)$val]);
}

/** Adresses de Google (remplacables dans config.php pour les essais en local). */
function finalyn_google_urls() {
    $cfg = finalyn_config();
    return [
        'auth'   => $cfg['google_auth_url'] ?? 'https://accounts.google.com/o/oauth2/v2/auth',
        'token'  => $cfg['google_token_url'] ?? 'https://oauth2.googleapis.com/token',
        'revoke' => $cfg['google_revoke_url'] ?? 'https://oauth2.googleapis.com/revoke',
        'api'    => rtrim($cfg['google_api_url'] ?? 'https://www.googleapis.com', '/'),
    ];
}

/** Adresse de retour a declarer dans Google Cloud (« URI de redirection autorises »). */
function finalyn_google_retour() {
    $cfg = finalyn_config();
    return (string)($cfg['google_redirect_uri'] ?? 'https://finalyn.ch/admin/google.php');
}

/** L'application Google : config.php d'abord, sinon ce qui a ete saisi dans l'admin. null si rien. */
function finalyn_google_client() {
    $cfg = finalyn_config();
    $id = trim((string)($cfg['google_client_id'] ?? ''));
    $secret = trim((string)($cfg['google_client_secret'] ?? ''));
    if ($id !== '' && $secret !== '') return ['id' => $id, 'secret' => $secret, 'source' => 'config'];
    $j = json_decode((string)finalyn_reglage('google_client'), true);
    $id = trim((string)($j['id'] ?? ''));
    $secret = trim((string)($j['secret'] ?? ''));
    return ($id !== '' && $secret !== '') ? ['id' => $id, 'secret' => $secret, 'source' => 'admin'] : null;
}

/** Enregistre l'application saisie dans l'admin. Un code secret vide garde l'ancien. */
function finalyn_google_client_save($id, $secret) {
    $ancien = json_decode((string)finalyn_reglage('google_client'), true) ?: [];
    $id = trim((string)$id);
    $secret = trim((string)$secret);
    if ($secret === '') $secret = (string)($ancien['secret'] ?? '');
    finalyn_reglage_set('google_client', ($id === '' && $secret === '') ? null : json_encode(['id' => $id, 'secret' => $secret]));
}

/** Comptes relies : [mot du lien => ['email', 'refresh', 'access', 'exp', 'le', 'erreur']] */
function finalyn_google_comptes() {
    $j = json_decode((string)finalyn_reglage('google_comptes'), true);
    return is_array($j) ? $j : [];
}

function finalyn_google_comptes_save(array $c) {
    finalyn_reglage_set('google_comptes', $c ? json_encode($c) : null);
}

/** Compte par defaut (lien commun et personnes sans compte) : celui choisi, sinon le premier qui marche. */
function finalyn_google_defaut() {
    $c = array_filter(finalyn_google_comptes(), function ($x) { return empty($x['erreur']); });
    $choisi = (string)finalyn_reglage('google_defaut');
    if ($choisi !== '' && isset($c[$choisi])) return $choisi;
    return (string)(array_key_first($c) ?? '');
}

/** Le compte qui cree le Meet d'un rendez-vous : celui de la personne s'il est relie, sinon le compte par defaut. */
function finalyn_google_compte_pour($avec) {
    $c = finalyn_google_comptes();
    if ($avec !== '' && isset($c[$avec]) && empty($c[$avec]['erreur'])) return $avec;
    return finalyn_google_defaut();
}

/* ---------------------------------------------------------------- HTTP */

/**
 * Appel a Google. $donnees : tableau envoye en JSON (ou en formulaire si $formulaire), ou null.
 * Retourne [code HTTP, reponse JSON decodee ou null]. Code 0 : Google injoignable.
 */
function finalyn_google_http($methode, $url, $donnees = null, $jeton = null, $formulaire = false) {
    $entetes = ['Accept: application/json'];
    $corps = null;
    if ($donnees !== null) {
        $corps = $formulaire ? http_build_query($donnees) : json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $entetes[] = 'Content-Type: ' . ($formulaire ? 'application/x-www-form-urlencoded' : 'application/json; charset=utf-8');
    }
    if ($jeton) $entetes[] = 'Authorization: Bearer ' . $jeton;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $methode,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $entetes,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_USERAGENT      => 'Finalyn-rendez-vous/1.0',
        ]);
        if ($corps !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $corps);
        $r = curl_exec($ch);
        $code = $r === false ? 0 : (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => [
            'method' => $methode, 'header' => implode("\r\n", $entetes), 'content' => (string)$corps,
            'timeout' => 10, 'ignore_errors' => true, 'user_agent' => 'Finalyn-rendez-vous/1.0',
        ]]);
        $r = @file_get_contents($url, false, $ctx);
        $code = 0;
        foreach ($http_response_header ?? [] as $l) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $l, $m)) $code = (int)$m[1];
        }
    }
    $j = is_string($r) && $r !== '' ? json_decode($r, true) : null;
    return [$code, is_array($j) ? $j : null];
}

/* ---------------------------------------------------------------- Connexion d'un compte */

/** Adresse de la page Google ou la personne autorise le site. $etat : valeur aleatoire gardee en session. */
function finalyn_google_url_connexion($etat) {
    $c = finalyn_google_client();
    if (!$c) return '';
    return finalyn_google_urls()['auth'] . '?' . http_build_query([
        'client_id'              => $c['id'],
        'redirect_uri'           => finalyn_google_retour(),
        'response_type'          => 'code',
        'scope'                  => FINALYN_GOOGLE_SCOPES,
        'access_type'            => 'offline',              // jeton durable : le site cree les Meet sans vous
        'prompt'                 => 'select_account consent', // choisir le bon compte, et toujours recevoir le jeton durable
        'include_granted_scopes' => 'true',
        'state'                  => $etat,
    ], '', '&', PHP_QUERY_RFC3986);
}

/** Echange le code recu au retour de Google. Retourne [compte, null] ou [null, message]. */
function finalyn_google_echanger($code) {
    $c = finalyn_google_client();
    if (!$c) return [null, 'Application Google pas encore configurée.'];
    [$http, $j] = finalyn_google_http('POST', finalyn_google_urls()['token'], [
        'code' => $code, 'client_id' => $c['id'], 'client_secret' => $c['secret'],
        'redirect_uri' => finalyn_google_retour(), 'grant_type' => 'authorization_code',
    ], null, true);
    if ($http !== 200 || empty($j['access_token'])) {
        $e = (string)($j['error_description'] ?? $j['error'] ?? '');
        return [null, 'Google a refusé la connexion' . ($e !== '' ? ' (' . $e . ')' : ($http ? ' (code ' . $http . ')' : ', serveur injoignable')) . '. Vérifiez l\'ID client, le code secret et l\'adresse de retour.'];
    }
    // Google laisse decocher l'acces a l'agenda sur sa page : sans lui, pas de Meet
    if (isset($j['scope']) && strpos((string)$j['scope'], 'calendar.events') === false) {
        return [null, 'L\'accès à Google Agenda n\'a pas été accordé. Recommencez et cochez la case « Afficher, modifier, partager et supprimer définitivement tous les agendas… » ou « événements ».'];
    }
    if (empty($j['refresh_token'])) {
        return [null, 'Google n\'a pas donné d\'accès durable. Dans votre compte Google (Sécurité, « Vos connexions à des applications tierces »), retirez l\'accès de l\'application, puis reconnectez-vous.'];
    }
    // adresse du compte : dans le jeton d'identite (recu directement de Google, en HTTPS)
    $email = '';
    if (!empty($j['id_token']) && count($p = explode('.', (string)$j['id_token'])) === 3) {
        $info = json_decode((string)base64_decode(strtr($p[1], '-_', '+/')), true);
        $email = (string)($info['email'] ?? '');
    }
    return [[
        'email'   => $email,
        'refresh' => (string)$j['refresh_token'],
        'access'  => (string)$j['access_token'],
        'exp'     => time() + (int)($j['expires_in'] ?? 3600),
        'le'      => gmdate('Y-m-d H:i:s'),
        'erreur'  => '',
    ], null];
}

/** Retire un compte (et rend l'acces a Google, au mieux). */
function finalyn_google_deconnecter($slug) {
    $c = finalyn_google_comptes();
    if (!isset($c[$slug])) return;
    if (!empty($c[$slug]['refresh'])) {
        finalyn_google_http('POST', finalyn_google_urls()['revoke'], ['token' => $c[$slug]['refresh']], null, true);
    }
    unset($c[$slug]);
    finalyn_google_comptes_save($c);
    if (finalyn_reglage('google_defaut') === $slug) finalyn_reglage_set('google_defaut', null);
}

/** Jeton d'acces valable pour un compte (renouvele si besoin). Retourne [jeton, null] ou [null, message]. */
function finalyn_google_jeton($slug) {
    $comptes = finalyn_google_comptes();
    $c = $comptes[$slug] ?? null;
    if (!$c) return [null, 'Aucun compte Google relié.'];
    if (!empty($c['access']) && (int)($c['exp'] ?? 0) > time() + 60) return [$c['access'], null];
    $cl = finalyn_google_client();
    if (!$cl) return [null, 'Application Google pas configurée.'];
    [$http, $j] = finalyn_google_http('POST', finalyn_google_urls()['token'], [
        'client_id' => $cl['id'], 'client_secret' => $cl['secret'],
        'refresh_token' => $c['refresh'], 'grant_type' => 'refresh_token',
    ], null, true);
    if ($http === 200 && !empty($j['access_token'])) {
        $comptes[$slug]['access'] = (string)$j['access_token'];
        $comptes[$slug]['exp'] = time() + (int)($j['expires_in'] ?? 3600);
        $comptes[$slug]['erreur'] = '';
        finalyn_google_comptes_save($comptes);
        return [$j['access_token'], null];
    }
    if (($j['error'] ?? '') === 'invalid_grant') {
        $err = 'L\'accès à Google a expiré ou a été retiré : reconnectez ce compte.';
        $comptes[$slug]['erreur'] = $err;
        $comptes[$slug]['access'] = '';
        finalyn_google_comptes_save($comptes);
        return [null, $err];
    }
    return [null, 'Google ne répond pas' . ($http ? ' (code ' . $http . ')' : '') . ', réessayez dans un instant.'];
}

/* ---------------------------------------------------------------- Meet d'un rendez-vous */

/** Duree d'un rendez-vous en minutes : la sienne, sinon celle de l'admin. */
function finalyn_resa_duree(array $b) {
    $d = (int)($b['duree'] ?? 0);
    return $d > 0 ? $d : max(5, (int)(finalyn_avail()['duration'] ?? 30));
}

/**
 * Cree, dans le Google Agenda du bon compte, l'evenement du rendez-vous $b avec un lien Meet.
 * Retourne [['meet' => lien, 'event' => id Google, 'compte' => mot du lien], null] ou [null, message].
 * $essai : evenement d'essai de l'admin, sans invites (retire aussitot par l'appelant).
 */
function finalyn_meet_creer(array $b, $essai = false) {
    $slug = finalyn_google_compte_pour((string)($b['avec'] ?? ''));
    if ($slug === '') return [null, 'Aucun compte Google relié.'];
    [$jeton, $err] = finalyn_google_jeton($slug);
    if (!$jeton) return [null, $err];

    try {
        $tz = new DateTimeZone(FINALYN_GOOGLE_TZ);
        $debut = new DateTime($b['slot_date'] . ' ' . $b['slot_time'] . ':00', $tz);
        $fin = (clone $debut)->modify('+' . finalyn_resa_duree($b) . ' minutes');
    } catch (Throwable $e) { return [null, 'Créneau invalide.']; }

    require_once __DIR__ . '/agendas.php';
    $comptes = finalyn_google_comptes();
    $organisateur = strtolower((string)($comptes[$slug]['email'] ?? ''));
    $nom = trim($b['firstname'] . ' ' . $b['lastname']);
    $societe = trim((string)($b['company'] ?? ''));
    $avecNom = finalyn_personnes()[(string)($b['avec'] ?? '')] ?? '';

    // Invites : le client, l'equipe, et les autres comptes Google relies (pour entrer sans attendre)
    $invites = [['email' => $b['email'], 'displayName' => $nom]];
    $vus = [strtolower($b['email']) => true, $organisateur => true];
    $equipe = array_merge(finalyn_equipe_emails(), array_column($comptes, 'email'));
    foreach ($equipe as $e) {
        $e = strtolower(trim((string)$e));
        if ($e === '' || isset($vus[$e]) || !filter_var($e, FILTER_VALIDATE_EMAIL)) continue;
        $vus[$e] = true;
        $invites[] = ['email' => $e];
    }

    // Le client voit aussi l'evenement (il est invite) : dans sa langue, et sans lien vers l'administration
    $en = (($b['lang'] ?? '') === 'en');
    $message = trim((string)($b['message'] ?? ''));
    $desc = $en
        ? 'Booked on finalyn.ch.' . "\n"
            . 'With: ' . ($avecNom !== '' ? $avecNom : 'the Finalyn team') . "\n"
            . 'Name: ' . $nom . "\n"
            . ($societe !== '' ? 'Company: ' . $societe . "\n" : '')
            . 'Email: ' . $b['email'] . "\n"
            . ($message !== '' ? 'Message: ' . $message . "\n" : '')
        : 'Rendez-vous pris sur finalyn.ch.' . "\n"
            . 'Avec : ' . ($avecNom !== '' ? $avecNom : 'l\'équipe Finalyn') . "\n"
            . 'Personne : ' . $nom . "\n"
            . ($societe !== '' ? 'Entreprise : ' . $societe . "\n" : '')
            . 'E-mail : ' . $b['email'] . "\n"
            . ($message !== '' ? 'Message : ' . $message . "\n" : '');
    $titre = $en
        ? ($avecNom !== '' ? 'Call with ' . $avecNom : 'Finalyn intro call') . ': '
        : ($avecNom !== '' ? 'Rendez-vous avec ' . $avecNom : 'Premier appel Finalyn') . ' : ';
    $corps = [
        'summary'               => $titre . $nom . ($societe !== '' ? ', ' . $societe : ''),
        'description'           => $desc,
        'start'                 => ['dateTime' => $debut->format('Y-m-d\TH:i:s'), 'timeZone' => FINALYN_GOOGLE_TZ],
        'end'                   => ['dateTime' => $fin->format('Y-m-d\TH:i:s'), 'timeZone' => FINALYN_GOOGLE_TZ],
        'attendees'             => $invites,
        'guestsCanInviteOthers' => false,
        'guestsCanModify'       => false,
        // meme identifiant que l'invitation du site : un client sous Google Agenda ne voit pas le rendez-vous en double
        'iCalUID'               => finalyn_resa_uid($b),
        'conferenceData'        => ['createRequest' => [
            'requestId' => 'finalyn-' . (int)($b['id'] ?? 0) . '-' . bin2hex(random_bytes(6)),
            'conferenceSolutionKey' => ['type' => 'hangoutsMeet'],
        ]],
    ];
    if ($essai) {
        $corps['summary'] = 'Essai Finalyn (retiré tout de suite)';
        $corps['description'] = 'Essai du lien Google Meet depuis l\'administration de finalyn.ch.';
        unset($corps['attendees'], $corps['iCalUID']);
    }
    $base = finalyn_google_urls()['api'] . '/calendar/v3/calendars/primary/events';
    $url = $base . '?conferenceDataVersion=1&sendUpdates=none';
    [$http, $j] = finalyn_google_http('POST', $url, $corps, $jeton);
    if ($http === 409 || $http === 400) {
        // identifiant deja pris (meme client, meme creneau, apres une annulation) : Google en choisit un
        unset($corps['iCalUID']);
        [$http, $j] = finalyn_google_http('POST', $url, $corps, $jeton);
    }
    if ($http !== 200 || empty($j['id'])) {
        $msg = (string)($j['error']['message'] ?? '');
        return [null, 'Google a refusé de créer le rendez-vous' . ($msg !== '' ? ' (' . $msg . ')' : ($http ? ' (code ' . $http . ')' : ', serveur injoignable')) . '.'];
    }
    $lien = finalyn_meet_lien_de($j);
    // la visio peut etre preparee en differe : on relit l'evenement quelques fois
    for ($i = 0; $lien === '' && $i < 3; $i++) {
        usleep(700000);
        [$h2, $j2] = finalyn_google_http('GET', $base . '/' . rawurlencode($j['id']) . '?conferenceDataVersion=1', null, $jeton);
        if ($h2 === 200 && $j2) $lien = finalyn_meet_lien_de($j2);
    }
    if ($lien === '') {
        finalyn_google_http('DELETE', $base . '/' . rawurlencode($j['id']) . '?sendUpdates=none', null, $jeton);
        return [null, 'Google n\'a pas créé de lien Meet pour ce compte. Vérifiez que Google Meet est activé sur ce compte Google.'];
    }
    return [['meet' => $lien, 'event' => (string)$j['id'], 'compte' => $slug], null];
}

/** Le lien de la visio dans la reponse de Google. */
function finalyn_meet_lien_de(array $ev) {
    if (!empty($ev['hangoutLink'])) return (string)$ev['hangoutLink'];
    foreach ($ev['conferenceData']['entryPoints'] ?? [] as $p) {
        if (($p['entryPointType'] ?? '') === 'video' && !empty($p['uri'])) return (string)$p['uri'];
    }
    return '';
}

/** Retire l'evenement Google d'un rendez-vous (annulation, nouveau lien). Au mieux, sans bloquer. */
function finalyn_meet_supprimer(array $b) {
    if (empty($b['meet_event']) || empty($b['meet_compte'])) return false;
    [$jeton] = finalyn_google_jeton((string)$b['meet_compte']);
    if (!$jeton) return false;
    $url = finalyn_google_urls()['api'] . '/calendar/v3/calendars/primary/events/' . rawurlencode((string)$b['meet_event']) . '?sendUpdates=none';
    [$http] = finalyn_google_http('DELETE', $url, null, $jeton);
    return $http === 204 || $http === 200 || $http === 404 || $http === 410;
}

/**
 * Met l'evenement Google d'un rendez-vous deplace a sa nouvelle heure ($b = la ligne deja mise a jour).
 * Le lien Meet reste le meme. Google n'ecrit a personne (sendUpdates=none) : c'est notre e-mail qui previent.
 * Retourne [true, null], [false, message], ou [null, null] s'il n'y a pas d'evenement Google.
 */
function finalyn_meet_deplacer(array $b) {
    if (empty($b['meet_event']) || empty($b['meet_compte'])) return [null, null];
    [$jeton, $err] = finalyn_google_jeton((string)$b['meet_compte']);
    if (!$jeton) return [false, $err];
    try {
        $tz = new DateTimeZone(FINALYN_GOOGLE_TZ);
        $debut = new DateTime($b['slot_date'] . ' ' . $b['slot_time'] . ':00', $tz);
        $fin = (clone $debut)->modify('+' . finalyn_resa_duree($b) . ' minutes');
    } catch (Throwable $e) { return [false, 'Créneau invalide.']; }
    $url = finalyn_google_urls()['api'] . '/calendar/v3/calendars/primary/events/' . rawurlencode((string)$b['meet_event']) . '?sendUpdates=none';
    [$http, $j] = finalyn_google_http('PATCH', $url, [
        'start' => ['dateTime' => $debut->format('Y-m-d\TH:i:s'), 'timeZone' => FINALYN_GOOGLE_TZ],
        'end'   => ['dateTime' => $fin->format('Y-m-d\TH:i:s'), 'timeZone' => FINALYN_GOOGLE_TZ],
    ], $jeton);
    if ($http === 200) return [true, null];
    $msg = (string)($j['error']['message'] ?? '');
    return [false, 'Google n\'a pas déplacé l\'événement' . ($msg !== '' ? ' (' . $msg . ')' : ($http ? ' (code ' . $http . ')' : ', serveur injoignable')) . '.'];
}

/**
 * Lien Meet du rendez-vous : celui deja enregistre, sinon un nouveau (enregistre en base, et dans $b).
 * $nouveau : remplace le lien actuel par un nouveau Meet. Retourne [lien, null] ou [null, message].
 */
function finalyn_meet_assurer(array &$b, $nouveau = false) {
    if (!$nouveau && !empty($b['meet'])) return [$b['meet'], null];
    [$r, $err] = finalyn_meet_creer($b);
    if (!$r) return [null, $err];
    if (!empty($b['meet_event'])) finalyn_meet_supprimer($b); // l'ancien evenement ne sert plus
    finalyn_db()->prepare('UPDATE bookings SET meet = ?, meet_event = ?, meet_compte = ? WHERE id = ?')
        ->execute([$r['meet'], $r['event'], $r['compte'], (int)$b['id']]);
    $b['meet'] = $r['meet'];
    $b['meet_event'] = $r['event'];
    $b['meet_compte'] = $r['compte'];
    return [$r['meet'], null];
}

/** Lien saisi a la main (Meet, Zoom, Teams...) : https seulement. Retourne le lien propre, ou ''. */
function finalyn_meet_lien_ok($lien) {
    $lien = trim((string)$lien);
    if ($lien === '' || strlen($lien) > 500) return '';
    if (!preg_match('#^https://[^\s<>"]+$#i', $lien) || !filter_var($lien, FILTER_VALIDATE_URL)) return '';
    return $lien;
}
