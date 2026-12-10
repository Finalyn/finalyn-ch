<?php
/**
 * Agendas de l'equipe relies au calendrier public.
 *
 * Chaque personne colle dans l'admin (Calendrier > Agendas relies) l'adresse privee de son agenda
 * au format iCal (Google Agenda, Outlook / Microsoft 365, Infomaniak, iCloud...). Le serveur lit
 * ces agendas (cache d'une minute) et n'en garde que les plages occupees : ni titre, ni lieu,
 * ni participants ne sont conserves.
 *
 * Regle choisie par Jack le 9 dec. 2026 : sur le lien commun (finalyn.ch/rdv), une heure n'est
 * proposee que si TOUTES les personnes reliees sont libres.
 * Depuis le 10 dec. 2026, chaque personne a aussi son lien (finalyn.ch/rdv/jack) : seul son agenda
 * compte, et ses rendez-vous. Le lien vient du prenom saisi dans l'admin ; plusieurs lignes au meme
 * prenom (Domicile, Travail...) sont la meme personne.
 *
 * Les adresses sont des secrets : elles restent en base (api/.data, jamais committee) et ne sont
 * jamais renvoyees au navigateur.
 */
require_once __DIR__ . '/db.php';

const FINALYN_AGENDA_TTL     = 60;             // relecture d'un agenda au plus toutes les minutes
const FINALYN_AGENDA_PERIME  = 7 * 86400;      // si l'agenda ne repond plus : derniere copie gardee 7 jours
const FINALYN_AGENDA_MAX     = 8 * 1024 * 1024; // 8 Mo par fichier au plus
const FINALYN_AGENDA_TZ      = 'Europe/Zurich';

/* ---------------------------------------------------------------- Reglages */

/** Liste des agendas relies : [['nom' => 'Jack', 'url' => 'https://...'], ...] */
function finalyn_agendas() {
    try {
        $s = finalyn_db()->prepare('SELECT sval FROM settings WHERE skey = ?');
        $s->execute(['agendas']);
        $j = json_decode((string)$s->fetchColumn(), true);
        if (is_array($j)) {
            $out = [];
            foreach ($j as $a) {
                if (is_array($a) && !empty($a['nom'])) $out[] = ['nom' => (string)$a['nom'], 'url' => (string)($a['url'] ?? '')];
            }
            return $out;
        }
    } catch (Throwable $e) {
        error_log('finalyn agendas: ' . $e->getMessage());
    }
    return [['nom' => 'Jack', 'url' => ''], ['nom' => 'Tania', 'url' => '']];
}

function finalyn_agendas_save(array $liste) {
    finalyn_db()->prepare('INSERT INTO settings (skey, sval) VALUES (?, ?) ON CONFLICT(skey) DO UPDATE SET sval = excluded.sval')
        ->execute(['agendas', json_encode(array_values($liste))]);
}

/* ---------------------------------------------------------------- Personnes et liens de rendez-vous */

/** Le mot d'une personne dans son lien de rendez-vous : « Jack » donne « jack », « Zoé Müller » donne « zoe-muller ». */
function finalyn_personne_slug($nom) {
    $s = mb_strtolower(trim((string)$nom), 'UTF-8');
    $s = strtr($s, ['à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a', 'æ' => 'ae', 'ç' => 'c',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'ø' => 'o', 'œ' => 'oe', 'ù' => 'u', 'ú' => 'u',
        'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'ß' => 'ss']);
    return trim(preg_replace('/[^a-z0-9]+/', '-', $s), '-');
}

/** Les personnes de l'equipe, dans l'ordre de l'admin : [mot du lien => prenom affiche]. */
function finalyn_personnes() {
    $out = [];
    foreach (finalyn_agendas() as $ag) {
        $s = finalyn_personne_slug($ag['nom']);
        if ($s !== '' && !isset($out[$s])) $out[$s] = $ag['nom'];
    }
    return $out;
}

/** La personne demandee par un lien (?avec=jack) : '' pour le lien commun, null si personne ne porte ce nom. */
function finalyn_personne_demandee($brut) {
    $s = finalyn_personne_slug($brut);
    if ($s === '') return '';
    return isset(finalyn_personnes()[$s]) ? $s : null;
}

/** Adresse publique du lien de rendez-vous ('' = toute l'equipe). */
function finalyn_personne_lien($slug, $lang = 'fr') {
    return 'https://finalyn.ch/' . ($lang === 'en' ? 'en/' : '') . 'rdv' . ($slug !== '' ? '/' . $slug : '');
}

/**
 * Condition SQL (a ajouter apres un WHERE) des reservations qui rendent la personne indisponible :
 * les siennes et celles de toute l'equipe. Pour le lien commun (''), toutes les reservations comptent.
 * Renvoie [texte SQL, parametres].
 */
function finalyn_reservations_de($personne) {
    if ($personne === '') return ['', []];
    return [" AND (avec IS NULL OR avec = '' OR avec = ?)", [$personne]];
}

/** Durees proposees sur le lien d'une personne (minutes). Le lien commun garde la duree reglee dans l'admin. */
const FINALYN_DUREES_PERSO = [30, 60];

/** « 30 min », « 1 h », « 1 h 30 ». */
function finalyn_duree_txt($min) {
    $min = (int)$min;
    if ($min < 60) return $min . ' min';
    return intdiv($min, 60) . ' h' . ($min % 60 ? ' ' . sprintf('%02d', $min % 60) : '');
}

/**
 * Plages [debut, fin] (timestamps) des reservations qui occupent la personne ('' = toute l'equipe),
 * entre les jours $depuis et $jusqua (YYYY-MM-DD, $jusqua facultatif). Une reservation sans duree
 * enregistree (avant le 10 dec. 2026) dure $dureeDefaut minutes.
 * $sauf : id d'un rendez-vous a ne pas compter (celui qu'on deplace : son creneau actuel se libere).
 */
function finalyn_reservations_plages($personne, $depuis, $jusqua, $dureeDefaut, $sauf = 0) {
    [$sql, $par] = finalyn_reservations_de($personne);
    $q = finalyn_db()->prepare("SELECT slot_date, slot_time, duree FROM bookings WHERE status != 'cancelled' AND slot_date >= ?"
        . ($jusqua ? ' AND slot_date <= ?' : '') . ((int)$sauf > 0 ? ' AND id != ?' : '') . $sql);
    $q->execute(array_merge([$depuis], $jusqua ? [$jusqua] : [], (int)$sauf > 0 ? [(int)$sauf] : [], $par));
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $c = finalyn_creneau_ts($r['slot_date'], $r['slot_time'], (int)$r['duree'] > 0 ? (int)$r['duree'] : $dureeDefaut);
        if ($c) $out[] = $c;
    }
    return $out;
}

/** Plages des creneaux bloques a la main dans l'admin (chacun dure $dureeDefaut minutes). */
function finalyn_bloques_plages($depuis, $jusqua, $dureeDefaut) {
    $q = finalyn_db()->prepare('SELECT slot_date, slot_time FROM blocked_slots WHERE slot_date >= ?' . ($jusqua ? ' AND slot_date <= ?' : ''));
    $q->execute(array_merge([$depuis], $jusqua ? [$jusqua] : []));
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $c = finalyn_creneau_ts($r['slot_date'], $r['slot_time'], $dureeDefaut);
        if ($c) $out[] = $c;
    }
    return $out;
}

/** Verifie et normalise une adresse collee (webcal:// devient https://). Renvoie null si invalide. */
function finalyn_agenda_url_ok($url) {
    $url = trim((string)$url);
    if (stripos($url, 'webcal://') === 0) $url = 'https://' . substr($url, 9);
    if (!preg_match('#^https://#i', $url) || strlen($url) > 2000) return null;
    $host = parse_url($url, PHP_URL_HOST);
    if (!$host || filter_var($host, FILTER_VALIDATE_IP) || preg_match('/^(localhost|.*\.local|.*\.internal)$/i', $host)) return null;
    return $url;
}

/** Version masquee pour l'affichage dans l'admin : seulement le service (ex. calendar.google.com). */
function finalyn_agenda_url_masquee($url) {
    if ($url === '') return '';
    return parse_url($url, PHP_URL_HOST) ?: 'adresse enregistree';
}

/* ---------------------------------------------------------------- Lecture (avec cache) */

function finalyn_agenda_cache($url) {
    $dir = __DIR__ . '/.cache';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    return $dir . '/agenda_' . hash('sha256', $url);
}

/**
 * Lit un agenda. Renvoie ['ics' => string|null, 'ok' => bool, 'erreur' => string, 'lu_le' => timestamp].
 * En cas d'echec, la derniere copie reussie sert encore pendant 7 jours.
 */
function finalyn_agenda_lire($url, $forcer = false) {
    $f = finalyn_agenda_cache($url);
    $meta = is_file($f . '.json') ? (json_decode((string)@file_get_contents($f . '.json'), true) ?: []) : [];
    $copie = is_file($f . '.ics') ? $f . '.ics' : null;
    $age = $copie ? time() - filemtime($copie) : PHP_INT_MAX;

    if (!$forcer && $copie && $age < FINALYN_AGENDA_TTL && !empty($meta['ok'])) {
        return ['ics' => (string)file_get_contents($copie), 'ok' => true, 'erreur' => '', 'lu_le' => filemtime($copie)];
    }
    // apres un echec recent, on ne retente pas a chaque visite
    if (!$forcer && !empty($meta['essai']) && time() - (int)$meta['essai'] < 60 && empty($meta['ok'])) {
        $ics = ($copie && $age < FINALYN_AGENDA_PERIME) ? (string)file_get_contents($copie) : null;
        return ['ics' => $ics, 'ok' => false, 'erreur' => (string)($meta['erreur'] ?? ''), 'lu_le' => $copie ? filemtime($copie) : 0];
    }

    $erreur = '';
    $corps = null;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $recu = '';
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_USERAGENT      => 'Finalyn-agenda/1.0',
            CURLOPT_HTTPHEADER     => ['Accept: text/calendar, */*'],
            CURLOPT_WRITEFUNCTION  => function ($ch, $morceau) use (&$recu) {
                $recu .= $morceau;
                return strlen($recu) > FINALYN_AGENDA_MAX ? 0 : strlen($morceau);
            },
        ]);
        $okCurl = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($okCurl === false) {
            $erreur = strlen($recu) > FINALYN_AGENDA_MAX ? 'Agenda trop volumineux.' : 'Agenda injoignable (' . curl_error($ch) . ').';
        } elseif ($code !== 200) {
            $erreur = 'L\'agenda a repondu ' . $code . ($code === 404 || $code === 403 ? ' : adresse invalide ou plus partagee.' : '.');
        } else {
            $corps = $recu;
        }
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['timeout' => 12, 'user_agent' => 'Finalyn-agenda/1.0']]);
        $r = @file_get_contents($url, false, $ctx, 0, FINALYN_AGENDA_MAX + 1);
        if ($r === false) $erreur = 'Agenda injoignable.'; else $corps = $r;
    }
    if ($corps !== null && strpos($corps, 'BEGIN:VCALENDAR') === false) {
        $erreur = 'Cette adresse ne renvoie pas un agenda au format iCal.';
        $corps = null;
    }

    if ($corps !== null) {
        @file_put_contents($f . '.ics', $corps, LOCK_EX);
        @file_put_contents($f . '.json', json_encode(['ok' => true, 'essai' => time()]), LOCK_EX);
        return ['ics' => $corps, 'ok' => true, 'erreur' => '', 'lu_le' => time()];
    }
    @file_put_contents($f . '.json', json_encode(['ok' => false, 'essai' => time(), 'erreur' => $erreur]), LOCK_EX);
    $ics = ($copie && $age < FINALYN_AGENDA_PERIME) ? (string)file_get_contents($copie) : null;
    return ['ics' => $ics, 'ok' => false, 'erreur' => $erreur, 'lu_le' => $copie ? filemtime($copie) : 0];
}

/* ---------------------------------------------------------------- Lecture du format iCal */

/** Fuseaux Windows (Outlook) les plus courants vers leur nom IANA. */
function finalyn_ics_tz($tzid) {
    static $cache = [];
    $tzid = trim((string)$tzid, "\" \t");
    if ($tzid === '') return new DateTimeZone(FINALYN_AGENDA_TZ);
    if (isset($cache[$tzid])) return $cache[$tzid];
    $windows = [
        'W. Europe Standard Time' => 'Europe/Zurich', 'Romance Standard Time' => 'Europe/Paris',
        'Central Europe Standard Time' => 'Europe/Budapest', 'Central European Standard Time' => 'Europe/Warsaw',
        'GMT Standard Time' => 'Europe/London', 'Greenwich Standard Time' => 'Atlantic/Reykjavik',
        'E. Europe Standard Time' => 'Europe/Chisinau', 'FLE Standard Time' => 'Europe/Kiev', 'GTB Standard Time' => 'Europe/Bucharest',
        'Eastern Standard Time' => 'America/New_York', 'Central Standard Time' => 'America/Chicago',
        'Mountain Standard Time' => 'America/Denver', 'Pacific Standard Time' => 'America/Los_Angeles',
        'UTC' => 'UTC', 'Coordinated Universal Time' => 'UTC',
    ];
    $nom = $windows[$tzid] ?? $tzid;
    // certains agendas prefixent le nom (ex. « /mozilla.org/20050126_1/Europe/Zurich »)
    if (preg_match('#([A-Za-z]+/[A-Za-z_]+(?:/[A-Za-z_]+)?)$#', $nom, $m) && !isset($windows[$tzid])) $nom = $m[1];
    try { $tz = new DateTimeZone($nom); } catch (Throwable $e) { $tz = new DateTimeZone(FINALYN_AGENDA_TZ); }
    return $cache[$tzid] = $tz;
}

/** Une date iCal en DateTimeImmutable (dans son fuseau) et un drapeau « journee entiere ». */
function finalyn_ics_date($valeur, array $params) {
    $valeur = trim($valeur);
    if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $valeur, $m) || strtoupper($params['VALUE'] ?? '') === 'DATE') {
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})/', $valeur, $m)) return null;
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', "$m[1]-$m[2]-$m[3]", new DateTimeZone(FINALYN_AGENDA_TZ));
        return $d ? [$d, true] : null;
    }
    if (!preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z?)$/i', $valeur, $m)) return null;
    $tz = $m[7] !== '' ? new DateTimeZone('UTC') : finalyn_ics_tz($params['TZID'] ?? '');
    $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "$m[1]-$m[2]-$m[3] $m[4]:$m[5]:$m[6]", $tz);
    return $d ? [$d, false] : null;
}

/** Duree ISO 8601 (P1D, PT1H30M, P2W...) en DateInterval, ou null. */
function finalyn_ics_duree($v) {
    $v = trim($v);
    $neg = false;
    if ($v !== '' && ($v[0] === '-' || $v[0] === '+')) { $neg = $v[0] === '-'; $v = substr($v, 1); }
    try { $i = new DateInterval($v); } catch (Throwable $e) { return null; }
    if ($neg) $i->invert = 1;
    return $i;
}

/** Decoupe le texte iCal en evenements : liste de proprietes [nom, params, valeur]. */
function finalyn_ics_evenements($ics) {
    $ics = str_replace(["\r\n", "\r"], "\n", $ics);
    $ics = preg_replace("/\n[ \t]/", '', $ics); // lignes repliees
    $evs = [];
    $pile = [];
    $ev = null;
    foreach (explode("\n", $ics) as $ligne) {
        if ($ligne === '') continue;
        if (stripos($ligne, 'BEGIN:') === 0) {
            $bloc = strtoupper(trim(substr($ligne, 6)));
            $pile[] = $bloc;
            if ($bloc === 'VEVENT' && count($pile) <= 2) $ev = [];
            continue;
        }
        if (stripos($ligne, 'END:') === 0) {
            $bloc = strtoupper(trim(substr($ligne, 4)));
            array_pop($pile);
            if ($bloc === 'VEVENT' && $ev !== null) { $evs[] = $ev; $ev = null; }
            continue;
        }
        if ($ev === null || end($pile) !== 'VEVENT') continue; // VALARM, VTIMEZONE... ignores
        // nom;param=val;param="a:b":valeur  (le premier « : » hors guillemets separe la valeur)
        $pos = -1; $guill = false;
        for ($i = 0, $n = strlen($ligne); $i < $n; $i++) {
            if ($ligne[$i] === '"') $guill = !$guill;
            elseif ($ligne[$i] === ':' && !$guill) { $pos = $i; break; }
        }
        if ($pos < 0) continue;
        $tete = substr($ligne, 0, $pos);
        $valeur = substr($ligne, $pos + 1);
        $morceaux = explode(';', $tete);
        $nom = strtoupper(array_shift($morceaux));
        $params = [];
        foreach ($morceaux as $p) {
            $eg = strpos($p, '=');
            if ($eg !== false) $params[strtoupper(substr($p, 0, $eg))] = trim(substr($p, $eg + 1), '"');
        }
        $ev[$nom][] = [$params, $valeur];
    }
    return $evs;
}

function finalyn_ics_prop($ev, $nom) { return $ev[$nom][0] ?? null; }

/** Jours de la semaine iCal vers numero ISO (1 = lundi). */
function finalyn_ics_jour($code) {
    return ['MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7][strtoupper($code)] ?? 0;
}

/** Les jours d'un mois qui correspondent a BYDAY (ex. « MO,WE », « 2TU », « -1FR ») et BYMONTHDAY. */
function finalyn_ics_jours_du_mois($annee, $mois, array $regle, DateTimeImmutable $debut) {
    $nb = (int)finalyn_jours_du_mois_nb($annee, $mois);
    $jours = [];
    if (!empty($regle['BYMONTHDAY'])) {
        foreach (explode(',', $regle['BYMONTHDAY']) as $j) {
            $j = (int)$j;
            if ($j < 0) $j = $nb + 1 + $j;
            if ($j >= 1 && $j <= $nb) $jours[] = $j;
        }
    } elseif (!empty($regle['BYDAY'])) {
        foreach (explode(',', $regle['BYDAY']) as $code) {
            if (!preg_match('/^([+-]?\d{1,2})?(MO|TU|WE|TH|FR|SA|SU)$/i', trim($code), $m)) continue;
            $iso = finalyn_ics_jour($m[2]);
            $tous = [];
            for ($j = 1; $j <= $nb; $j++) {
                if ((int)date('N', gmmktime(12, 0, 0, $mois, $j, $annee)) === $iso) $tous[] = $j;
            }
            if (($m[1] ?? '') === '') { $jours = array_merge($jours, $tous); continue; }
            $rang = (int)$m[1];
            $pris = $rang > 0 ? ($tous[$rang - 1] ?? null) : ($tous[count($tous) + $rang] ?? null);
            if ($pris) $jours[] = $pris;
        }
        if (!empty($regle['BYSETPOS']) && $jours) {
            sort($jours);
            $pos = (int)$regle['BYSETPOS'];
            $j = $pos > 0 ? ($jours[$pos - 1] ?? null) : ($jours[count($jours) + $pos] ?? null);
            $jours = $j ? [$j] : [];
        }
    } else {
        $j = (int)$debut->format('j');
        if ($j <= $nb) $jours[] = $j;
    }
    $jours = array_unique($jours);
    sort($jours);
    return $jours;
}

/** Nombre de jours d'un mois, sans dependre de l'extension calendar. */
function finalyn_jours_du_mois_nb($annee, $mois) {
    return (int)gmdate('t', gmmktime(0, 0, 0, $mois, 1, $annee));
}

/**
 * Debuts des occurrences d'un evenement recurrent, entre son debut et $fin (timestamp).
 * Gere FREQ DAILY / WEEKLY / MONTHLY / YEARLY, INTERVAL, COUNT, UNTIL, BYDAY, BYMONTHDAY,
 * BYMONTH et BYSETPOS (mensuel). Les heures restent a l'heure locale de l'evenement, passage
 * a l'heure d'ete compris.
 */
function finalyn_ics_occurrences(DateTimeImmutable $debut, $rrule, $fin, $dureeSec) {
    $regle = [];
    foreach (explode(';', $rrule) as $p) {
        $eg = strpos($p, '=');
        if ($eg !== false) $regle[strtoupper(substr($p, 0, $eg))] = strtoupper(trim(substr($p, $eg + 1)));
    }
    $freq = $regle['FREQ'] ?? '';
    $pas = max(1, (int)($regle['INTERVAL'] ?? 1));
    $compte = isset($regle['COUNT']) ? (int)$regle['COUNT'] : null;
    $jusqua = null;
    if (!empty($regle['UNTIL'])) {
        $u = finalyn_ics_date($regle['UNTIL'], []);
        if ($u) $jusqua = $u[1] ? $u[0]->setTime(23, 59, 59)->getTimestamp() : $u[0]->getTimestamp();
    }
    $mois = !empty($regle['BYMONTH']) ? array_map('intval', explode(',', $regle['BYMONTH'])) : null;
    $heure = [(int)$debut->format('G'), (int)$debut->format('i'), (int)$debut->format('s')];
    $t0 = $debut->getTimestamp();
    $sorties = [];
    $n = 0;            // occurrences comptees (pour COUNT)
    $garde = 0;

    $ajouter = function (DateTimeImmutable $d) use (&$sorties, &$n, $t0, $compte, $jusqua, $fin, $mois) {
        $t = $d->getTimestamp();
        if ($t < $t0) return true;
        if ($mois && !in_array((int)$d->format('n'), $mois, true)) return true;
        if ($jusqua !== null && $t > $jusqua) return false;
        if ($compte !== null && $n >= $compte) return false;
        if ($t > $fin) return false;
        $n++;
        $sorties[] = $t;
        return true;
    };

    if ($freq === 'DAILY') {
        $d = $debut;
        // sans COUNT, on saute directement pres de la periode utile
        if ($compte === null) {
            $avance = (int)floor((time() - 2 * 86400 - $dureeSec - $t0) / (86400 * $pas));
            if ($avance > 0) $d = $d->modify('+' . ($avance * $pas) . ' days');
        }
        $jours = !empty($regle['BYDAY']) ? array_map(function ($c) { return finalyn_ics_jour(substr($c, -2)); }, explode(',', $regle['BYDAY'])) : null;
        while ($garde++ < 4000) {
            if (!$jours || in_array((int)$d->format('N'), $jours, true)) {
                if (!$ajouter($d)) break;
            } elseif ($d->getTimestamp() > $fin) break;
            $d = $d->modify('+' . $pas . ' days');
        }
    } elseif ($freq === 'WEEKLY') {
        $jours = !empty($regle['BYDAY'])
            ? array_values(array_filter(array_map(function ($c) { return finalyn_ics_jour(substr(trim($c), -2)); }, explode(',', $regle['BYDAY']))))
            : [(int)$debut->format('N')];
        sort($jours);
        $lundi = $debut->modify('-' . ((int)$debut->format('N') - 1) . ' days');
        if ($compte === null) {
            $avance = (int)floor((time() - 8 * 86400 - $dureeSec - $t0) / (7 * 86400 * $pas));
            if ($avance > 0) $lundi = $lundi->modify('+' . ($avance * $pas * 7) . ' days');
        }
        while ($garde++ < 2000) {
            $stop = false;
            foreach ($jours as $iso) {
                $d = $lundi->modify('+' . ($iso - 1) . ' days')->setTime($heure[0], $heure[1], $heure[2]);
                if (!$ajouter($d)) { $stop = true; break; }
            }
            if ($stop || $lundi->getTimestamp() > $fin) break;
            $lundi = $lundi->modify('+' . (7 * $pas) . ' days');
        }
    } elseif ($freq === 'MONTHLY' || $freq === 'YEARLY') {
        $annee = (int)$debut->format('Y');
        $m = (int)$debut->format('n');
        $tz = $debut->getTimezone();
        while ($garde++ < 1200) {
            $listeMois = ($freq === 'YEARLY') ? ($mois ?: [(int)$debut->format('n')]) : [$m];
            $stop = false;
            foreach ($listeMois as $mm) {
                $regleMois = $regle;
                if ($freq === 'YEARLY' && empty($regle['BYDAY']) && empty($regle['BYMONTHDAY'])) $regleMois['BYMONTHDAY'] = $debut->format('j');
                foreach (finalyn_ics_jours_du_mois($annee, $mm, $regleMois, $debut) as $j) {
                    $d = (new DateTimeImmutable('now', $tz))->setDate($annee, $mm, $j)->setTime($heure[0], $heure[1], $heure[2]);
                    if (!$ajouter($d)) { $stop = true; break 2; }
                }
            }
            if ($stop) break;
            if ($freq === 'YEARLY') { $annee += $pas; }
            else { $m += $pas; while ($m > 12) { $m -= 12; $annee++; } }
            if (gmmktime(0, 0, 0, $freq === 'YEARLY' ? 1 : $m, 1, $annee) > $fin + 86400) break;
        }
    } else {
        $sorties[] = $t0;
    }
    return $sorties;
}

/**
 * Plages occupees d'un agenda entre $de et $a (timestamps) : liste de [debut, fin].
 * Ignore les evenements annules, ceux marques « disponible » (TRANSP:TRANSPARENT, ou FREE chez
 * Outlook), les invitations refusees ou pas encore acceptees par la personne, et les jours de
 * teletravail du Finalyn Hub (CATEGORIES:teletravail).
 * $connus : nos propres rendez-vous, par identifiant d'agenda (voir finalyn_resas_connues). Leur copie
 * dans un agenda est ignoree quand elle est perimee (rendez-vous annule, ou deplace depuis) : l'ancien
 * creneau se libere tout de suite, sans attendre que l'agenda soit relu.
 */
function finalyn_ics_occupe($ics, $de, $a, array $connus = []) {
    $evs = finalyn_ics_evenements($ics);
    $exceptions = []; // UID => [timestamps d'occurrences remplacees]
    foreach ($evs as $ev) {
        $rid = finalyn_ics_prop($ev, 'RECURRENCE-ID');
        $uid = finalyn_ics_prop($ev, 'UID');
        if ($rid && $uid) {
            $d = finalyn_ics_date($rid[1], $rid[0]);
            if ($d) $exceptions[$uid[1]][$d[0]->getTimestamp()] = true;
        }
    }

    $plages = [];
    foreach ($evs as $ev) {
        $st = finalyn_ics_prop($ev, 'STATUS');
        if ($st && strtoupper(trim($st[1])) === 'CANCELLED') continue;
        $tr = finalyn_ics_prop($ev, 'TRANSP');
        if ($tr && strtoupper(trim($tr[1])) === 'TRANSPARENT') continue;
        $ms = finalyn_ics_prop($ev, 'X-MICROSOFT-CDO-BUSYSTATUS');
        if ($ms && strtoupper(trim($ms[1])) === 'FREE') continue;
        // Finalyn Hub : un jour de teletravail n'empeche pas un appel en visio
        $cat = finalyn_ics_prop($ev, 'CATEGORIES');
        if ($cat && preg_match('/(^|,)\s*t[eé]l[eé]travail\s*(,|$)/iu', trim($cat[1]))) continue;

        $ds = finalyn_ics_prop($ev, 'DTSTART');
        if (!$ds) continue;
        $debut = finalyn_ics_date($ds[1], $ds[0]);
        if (!$debut) continue;
        [$d0, $journee] = $debut;

        $de1 = finalyn_ics_prop($ev, 'DTEND');
        $du = finalyn_ics_prop($ev, 'DURATION');
        $f0 = null;
        if ($de1 && ($x = finalyn_ics_date($de1[1], $de1[0]))) $f0 = $x[0];
        elseif ($du && ($i = finalyn_ics_duree($du[1]))) $f0 = $d0->add($i);
        elseif ($journee) $f0 = $d0->modify('+1 day');
        if (!$f0) continue;
        $duree = $f0->getTimestamp() - $d0->getTimestamp();
        if ($duree <= 0) continue;

        $rr = finalyn_ics_prop($ev, 'RRULE');
        $uid = finalyn_ics_prop($ev, 'UID');
        if ($uid && $connus) {
            $cle = strtolower(trim($uid[1]));
            if (array_key_exists($cle, $connus)) {
                // un de nos rendez-vous : compte depuis la base, a son heure actuelle ; une copie perimee ne bloque rien
                if ($connus[$cle] === null || $connus[$cle] !== $d0->getTimestamp()) continue;
            }
        }
        $estException = (bool)finalyn_ics_prop($ev, 'RECURRENCE-ID');
        if ($rr && !$estException) {
            $exclus = $uid ? ($exceptions[$uid[1]] ?? []) : [];
            foreach ($ev['EXDATE'] ?? [] as [$p, $v]) {
                foreach (explode(',', $v) as $x) {
                    $dx = finalyn_ics_date($x, $p + ($journee ? ['VALUE' => 'DATE'] : []));
                    if ($dx) {
                        // une date d'exception sans heure exclut l'occurrence de ce jour-la
                        if ($dx[1] && !$journee) $exclus['jour:' . $dx[0]->format('Y-m-d')] = true;
                        else $exclus[$dx[0]->getTimestamp()] = true;
                    }
                }
            }
            $tzEv = $d0->getTimezone();
            foreach (finalyn_ics_occurrences($d0, $rr[1], $a, $duree) as $t) {
                if (isset($exclus[$t])) continue;
                if (isset($exclus['jour:' . (new DateTimeImmutable('@' . $t))->setTimezone($tzEv)->format('Y-m-d')])) continue;
                if ($t + $duree > $de && $t < $a) $plages[] = [$t, $t + $duree];
            }
        } else {
            $t = $d0->getTimestamp();
            if ($t + $duree > $de && $t < $a) $plages[] = [$t, $t + $duree];
        }
    }
    usort($plages, function ($x, $y) { return $x[0] <=> $y[0]; });
    return $plages;
}

/* ---------------------------------------------------------------- Pour le calendrier public */

/**
 * Plages occupees des agendas relies, et l'etat de chacun (pour l'admin). Avec $personne (mot du
 * lien, ex. 'jack'), seulement les agendas de cette personne ; sinon ceux de toute l'equipe.
 * $sauf : id du rendez-vous qu'on deplace (sa copie dans les agendas ne compte pas).
 * Renvoie ['plages' => [[debut, fin], ...], 'etats' => [rang => [...]]] (meme ordre que finalyn_agendas()).
 */
function finalyn_agendas_occupe($de, $a, $forcer = false, $personne = '', $sauf = 0) {
    $plages = [];
    $etats = [];
    $connus = null;
    foreach (finalyn_agendas() as $i => $ag) {
        if ($personne !== '' && finalyn_personne_slug($ag['nom']) !== $personne) continue;
        if ($ag['url'] === '') { $etats[$i] = ['nom' => $ag['nom'], 'relie' => false]; continue; }
        $l = finalyn_agenda_lire($ag['url'], $forcer);
        $p = [];
        if ($l['ics'] !== null) {
            if ($connus === null) {
                try { $connus = finalyn_resas_connues($de, $sauf); }
                catch (Throwable $e) { $connus = []; error_log('finalyn agenda (rendez-vous): ' . $e->getMessage()); }
            }
            try { $p = finalyn_ics_occupe($l['ics'], $de, $a, $connus); }
            catch (Throwable $e) { $l['ok'] = false; $l['erreur'] = 'Agenda illisible.'; error_log('finalyn agenda: ' . $e->getMessage()); }
        }
        $plages = array_merge($plages, $p);
        $etats[$i] = ['nom' => $ag['nom'], 'relie' => true, 'ok' => $l['ok'], 'erreur' => $l['erreur'], 'lu_le' => $l['lu_le'],
                              'copie' => $l['ics'] !== null, 'plages' => count($p), 'apercu' => array_slice($p, 0, 5)];
    }
    usort($plages, function ($x, $y) { return $x[0] <=> $y[0]; });
    return ['plages' => $plages, 'etats' => $etats];
}

/**
 * Nos rendez-vous tels qu'ils peuvent apparaitre dans un agenda relie : evenement Google du Meet,
 * invitation ajoutee a la main, abonnement aux rendez-vous. Cle = identifiant d'agenda (minuscules),
 * valeur = debut actuel (timestamp), ou null si le rendez-vous est annule, ou si c'est $sauf (celui qu'on
 * deplace : sa copie ne bloque pas les creneaux voisins).
 */
function finalyn_resas_connues($depuis, $sauf = 0) {
    require_once __DIR__ . '/mail.php';
    $q = finalyn_db()->prepare('SELECT id, email, slot_date, slot_time, status, ics_uid, meet_event FROM bookings WHERE slot_date >= ?');
    $q->execute([gmdate('Y-m-d', (int)$depuis - 86400)]);
    $out = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $c = finalyn_creneau_ts($b['slot_date'], $b['slot_time'], 1);
        $v = ($b['status'] === 'cancelled' || !$c || (int)$b['id'] === (int)$sauf) ? null : $c[0];
        $out[strtolower(finalyn_resa_uid($b))] = $v;
        $out['rdv-' . (int)$b['id'] . '@finalyn.ch'] = $v;
        // evenement cree par Google sans notre identifiant (voir finalyn_meet_creer)
        if (!empty($b['meet_event'])) $out[strtolower($b['meet_event']) . '@google.com'] = $v;
    }
    return $out;
}

/** Debut et fin (timestamps) d'un creneau « YYYY-MM-DD » + « HH:MM », a l'heure de Zurich. */
function finalyn_creneau_ts($date, $heure, $dureeMin) {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . $heure, new DateTimeZone(FINALYN_AGENDA_TZ));
    if (!$d) return null;
    return [$d->getTimestamp(), $d->getTimestamp() + 60 * max(1, (int)$dureeMin)];
}

/** Vrai si le creneau [debut, fin[ ne chevauche aucune plage occupee (liste triee). */
function finalyn_creneau_libre(array $plages, $debut, $fin) {
    foreach ($plages as [$s, $e]) {
        if ($s >= $fin) break;
        if ($e > $debut) return false;
    }
    return true;
}
