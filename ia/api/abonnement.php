<?php
/**
 * Calendrier « Rendez-vous Finalyn » : les reservations du site, a s'abonner une fois dans son agenda
 * (Apple Calendrier, Google Agenda, Outlook). Chaque rendez-vous pris sur le site y apparait tout seul,
 * et disparait s'il est annule. Demande de Jack du 9 dec. 2026 (« ca le met tout seul dans notre calendrier »).
 *
 * Le site ne peut pas ecrire dans un agenda iCloud sans garder le mot de passe Apple de chacun : on publie
 * donc un calendrier que l'agenda de chacun relit lui-meme.
 *
 * L'adresse contient une cle secrete (reglage « flux_cle », en base, jamais committee) : elle donne les noms
 * et e-mails des clients, elle n'est montree que dans l'administration. « Changer le lien » coupe l'ancienne.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/agendas.php';

const FINALYN_FLUX_PASSE = 90;   // jours d'historique gardes dans le calendrier

/** La cle actuelle ; la cree au premier appel si $creer. */
function finalyn_flux_cle($creer = true) {
    $pdo = finalyn_db();
    $s = $pdo->prepare('SELECT sval FROM settings WHERE skey = ?');
    $s->execute(['flux_cle']);
    $cle = (string)$s->fetchColumn();
    if (preg_match('/^[a-f0-9]{32}$/', $cle)) return $cle;
    return $creer ? finalyn_flux_nouvelle_cle() : '';
}

/** Nouvelle cle : l'ancienne adresse cesse aussitot de marcher. */
function finalyn_flux_nouvelle_cle() {
    $cle = bin2hex(random_bytes(16));
    finalyn_db()->prepare('INSERT INTO settings (skey, sval) VALUES (?, ?) ON CONFLICT(skey) DO UPDATE SET sval = excluded.sval')
        ->execute(['flux_cle', $cle]);
    return $cle;
}

/** Adresse https:// du calendrier (Google, Outlook) ; webcal:// pour Apple s'obtient en changeant le debut. */
function finalyn_flux_adresse($cle) {
    return 'https://finalyn.ch/ia/api/flux.php?k=' . $cle;
}

/** Texte iCal : antislash, virgule, point-virgule et retours a la ligne echappes. */
function finalyn_flux_texte($s) {
    $s = str_replace(["\r\n", "\r"], "\n", (string)$s);
    return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $s);
}

/** Replie une ligne iCal a 75 octets au plus, sans couper un caractere UTF-8. */
function finalyn_flux_ligne($ligne) {
    $out = '';
    $max = 75;                               // la 1re ligne ; les suites commencent par une espace
    while (strlen($ligne) > $max) {
        $n = $max;
        while ($n > 0 && (ord($ligne[$n]) & 0xC0) === 0x80) $n--;   // pas au milieu d'un caractere
        $out .= substr($ligne, 0, $n) . "\r\n ";
        $ligne = substr($ligne, $n);
        $max = 74;                           // 74 + l'espace du début = 75
    }
    return $out . $ligne . "\r\n";
}

/** Le calendrier complet : rendez-vous confirmes ou faits, des 90 derniers jours et a venir. */
function finalyn_flux_ics($dureeMin) {
    $tz = new DateTimeZone('Europe/Zurich');
    $utc = new DateTimeZone('UTC');
    $depuis = (new DateTime('now', $tz))->modify('-' . FINALYN_FLUX_PASSE . ' days')->format('Y-m-d');
    $q = finalyn_db()->prepare("SELECT * FROM bookings WHERE status != 'cancelled' AND slot_date >= ? ORDER BY slot_date, slot_time");
    $q->execute([$depuis]);

    $l = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Finalyn//Rendez-vous//FR', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
          'X-WR-CALNAME:Rendez-vous Finalyn', 'X-WR-CALDESC:Rendez-vous pris sur finalyn.ch', 'X-WR-TIMEZONE:Europe/Zurich',
          // demande aux agendas qui le respectent de relire souvent
          'REFRESH-INTERVAL;VALUE=DURATION:PT15M', 'X-PUBLISHED-TTL:PT15M'];
    $maintenant = (new DateTime('now', $utc))->format('Ymd\THis\Z');
    $personnes = finalyn_personnes();
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $b) {
        // pris sur le lien d'une personne (finalyn.ch/rdv/jack) : son prenom dans le titre
        $avec = (string)($b['avec'] ?? '');
        $avecNom = $avec !== '' ? ($personnes[$avec] ?? ucfirst($avec)) : '';
        try {
            $debut = new DateTime($b['slot_date'] . ' ' . $b['slot_time'] . ':00', $tz);
        } catch (Throwable $e) { continue; }
        $min = (int)($b['duree'] ?? 0) > 0 ? (int)$b['duree'] : max(5, (int)$dureeMin);
        $fin = (clone $debut)->modify('+' . $min . ' minutes');
        $debut->setTimezone($utc); $fin->setTimezone($utc);
        $nom = trim($b['firstname'] . ' ' . $b['lastname']);
        $societe = trim((string)$b['company']);
        $recu = '';
        try { $recu = (new DateTime($b['created_at'], $utc))->setTimezone($tz)->format('d.m.Y à H:i'); } catch (Throwable $e) {}
        $desc = 'Rendez-vous pris sur finalyn.ch' . ($recu ? ' le ' . $recu : '') . ".\n"
              . ($avecNom !== '' ? 'Avec : ' . $avecNom . ' (son lien de rendez-vous)' . "\n" : 'Avec : toute l\'équipe' . "\n")
              . 'Durée : ' . finalyn_duree_txt($min) . "\n"
              . 'Personne : ' . $nom . "\n"
              . ($societe !== '' ? 'Entreprise : ' . $societe . "\n" : '')
              . 'E-mail : ' . $b['email'] . "\n"
              . 'Langue : ' . (($b['lang'] ?? '') === 'en' ? 'anglais' : 'français') . "\n"
              . 'Visio : ' . (!empty($b['meet']) ? $b['meet'] : 'pas encore de lien') . "\n"
              . (trim((string)$b['message']) !== '' ? 'Message : ' . trim($b['message']) . "\n" : '')
              . ($b['status'] === 'done' ? "Statut : fait\n" : '')
              . "\nAdministration : https://finalyn.ch/admin";
        $l[] = 'BEGIN:VEVENT';
        $l[] = 'UID:rdv-' . (int)$b['id'] . '@finalyn.ch';
        $l[] = 'DTSTAMP:' . $maintenant;
        $l[] = 'DTSTART:' . $debut->format('Ymd\THis\Z');
        $l[] = 'DTEND:' . $fin->format('Ymd\THis\Z');
        // lien commun : le premier appel ; lien d'une personne : un rendez-vous avec elle
        $quoi = $avecNom !== '' ? 'Rendez-vous avec ' . $avecNom : 'Premier appel Finalyn';
        $l[] = 'SUMMARY:' . finalyn_flux_texte($quoi . ' : ' . $nom . ($societe !== '' ? ', ' . $societe : ''));
        $l[] = 'DESCRIPTION:' . finalyn_flux_texte($desc);
        // le lien de la visio en lieu : l'agenda le rend cliquable
        $l[] = 'LOCATION:' . finalyn_flux_texte(!empty($b['meet']) ? $b['meet'] : 'Visio');
        $l[] = 'URL:' . (!empty($b['meet']) ? $b['meet'] : 'https://finalyn.ch/ia/admin/calendar.php');
        $l[] = 'STATUS:CONFIRMED';
        $l[] = 'TRANSP:OPAQUE';
        $l[] = 'BEGIN:VALARM';
        $l[] = 'ACTION:DISPLAY';
        $l[] = 'DESCRIPTION:' . finalyn_flux_texte($quoi . ' dans 15 minutes');
        $l[] = 'TRIGGER:-PT15M';
        $l[] = 'END:VALARM';
        $l[] = 'END:VEVENT';
    }
    $l[] = 'END:VCALENDAR';
    return implode('', array_map('finalyn_flux_ligne', $l));
}
