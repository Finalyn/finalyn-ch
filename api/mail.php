<?php
/** Envoi d'e-mails Finalyn : HTML (DA du site) + repli texte, via SMTP authentifie si configure, sinon mail() natif. */
require_once __DIR__ . '/config_load.php';

/**
 * Adresse de contact de Finalyn, la meme que sur le site : affichee dans les e-mails et sur les pages publiques,
 * Reply-To des e-mails aux clients et organisatrice des invitations. 'contact_email' dans la config pour la changer.
 */
function finalyn_contact_email() {
    $cfg = finalyn_config();
    $e = $cfg['contact_email'] ?? '';
    return (is_string($e) && filter_var($e, FILTER_VALIDATE_EMAIL)) ? $e : 'contact@finalyn.com';
}

/** Images du gabarit, jointes en ligne (cid:) : le logo, le bandeau des Alpes et la photo de qui signe. */
function finalyn_mail_images($html) {
    $dir = __DIR__ . '/mail-img/';
    $out = [];
    $liste = [
        'finalyn-logo@finalyn.ch'  => ['logo-finalyn.png', 'image/png'],
        'finalyn-alpes@finalyn.ch' => ['alpes-eiger.jpg', 'image/jpeg'],
        'finalyn-fleche@finalyn.ch' => ['fleche.png', 'image/png'],
    ];
    if (preg_match_all('/cid:(personne-[a-z0-9-]{1,60})@finalyn\.ch/', $html, $m)) {
        foreach (array_unique($m[1]) as $p) $liste[$p . '@finalyn.ch'] = [$p . '.png', 'image/png'];
    }
    foreach ($liste as $cid => $f) {
        if (strpos($html, 'cid:' . $cid) === false || !is_readable($dir . $f[0])) continue;
        $out[] = ['cid' => $cid, 'name' => $f[0], 'type' => $f[1], 'data' => file_get_contents($dir . $f[0])];
    }
    return $out;
}

/**
 * Envoi e-mail UTF-8 (best effort).
 * $to    : une adresse, ou une liste d'adresses (un seul e-mail, tous en destinataires).
 * $body  : version texte (repli).
 * $ics   : invitation .ics optionnelle (multipart/mixed).
 * $html  : version HTML optionnelle (multipart/alternative, images du gabarit en multipart/related).
 * Si SMTP configure, l'expediteur (From) est force a smtp_user (Infomaniak rejette un From different).
 */
function finalyn_send_mail($to, $subject, $body, $from, $replyTo, $ics = null, $html = null) {
    $dests = [];
    foreach ((array)$to as $t) {
        $t = trim((string)$t);
        if ($t !== '' && filter_var($t, FILTER_VALIDATE_EMAIL) && !in_array(strtolower($t), array_map('strtolower', $dests), true)) $dests[] = $t;
    }
    if (!$dests) return false;
    $toHd = implode(', ', $dests);
    $subjEnc = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $b64text = rtrim(chunk_split(base64_encode($body)));

    // 1) Corps : texte seul, ou texte + HTML (multipart/alternative)
    if ($html !== null && $html !== '') {
        $alt = 'alt_' . bin2hex(random_bytes(8));
        $partHd = 'Content-Type: multipart/alternative; boundary="' . $alt . '"';
        $partBody = '--' . $alt . "\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $b64text . "\r\n"
            . '--' . $alt . "\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . rtrim(chunk_split(base64_encode($html))) . "\r\n"
            . '--' . $alt . "--\r\n";

        // 2) Logo et photo du gabarit joints en ligne : multipart/related
        $imgs = finalyn_mail_images($html);
        if ($imgs) {
            $rel = 'rel_' . bin2hex(random_bytes(8));
            $relBody = '--' . $rel . "\r\n" . $partHd . "\r\n\r\n" . $partBody . "\r\n";
            foreach ($imgs as $img) {
                $relBody .= '--' . $rel . "\r\n"
                    . 'Content-Type: ' . $img['type'] . '; name="' . $img['name'] . "\"\r\n"
                    . "Content-Transfer-Encoding: base64\r\n"
                    . 'Content-ID: <' . $img['cid'] . ">\r\n"
                    . 'Content-Disposition: inline; filename="' . $img['name'] . "\"\r\n\r\n"
                    . rtrim(chunk_split(base64_encode($img['data']))) . "\r\n";
            }
            $relBody .= '--' . $rel . "--\r\n";
            $partHd = 'Content-Type: multipart/related; type="multipart/alternative"; boundary="' . $rel . '"';
            $partBody = $relBody;
        }
    } else {
        $partHd = "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64";
        $partBody = $b64text;
    }

    // 3) Invitation .ics jointe : multipart/mixed
    if ($ics === null) {
        $ctypeHd = $partHd . "\r\n";
        $content = $partBody;
    } else {
        $bnd = 'mix_' . bin2hex(random_bytes(8));
        $ctypeHd = 'Content-Type: multipart/mixed; boundary="' . $bnd . "\"\r\n";
        $content = '--' . $bnd . "\r\n" . $partHd . "\r\n\r\n" . $partBody . "\r\n"
            . '--' . $bnd . "\r\n"
            . "Content-Type: text/calendar; method=REQUEST; charset=UTF-8; name=\"rendez-vous.ics\"\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . "Content-Disposition: attachment; filename=\"rendez-vous.ics\"\r\n\r\n"
            . rtrim(chunk_split(base64_encode($ics))) . "\r\n"
            . '--' . $bnd . "--\r\n";
    }

    $cfg = finalyn_config();

    // --- SMTP authentifie (recommande, fiable) ---
    if (!empty($cfg['smtp_host']) && !empty($cfg['smtp_user'])) {
        $envFrom = $cfg['smtp_user']; // l'expediteur DOIT etre la boite authentifiee
        $dom = substr(strrchr($envFrom, '@'), 1) ?: 'finalyn.ch';
        $headers = 'Date: ' . date('r') . "\r\n"
                 . 'From: Finalyn <' . $envFrom . '>' . "\r\n"
                 . 'Reply-To: ' . $replyTo . "\r\n"
                 . 'To: ' . $toHd . "\r\n"
                 . 'Subject: ' . $subjEnc . "\r\n"
                 . 'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . $dom . ">\r\n"
                 . "MIME-Version: 1.0\r\n"
                 . $ctypeHd;
        return finalyn_smtp_send($cfg, $envFrom, $dests, $headers . "\r\n" . $content);
    }

    // --- Repli : fonction mail() native ---
    $headers = 'From: Finalyn <' . $from . '>' . "\r\n"
             . 'Reply-To: ' . $replyTo . "\r\n"
             . "MIME-Version: 1.0\r\n"
             . $ctypeHd;
    return @mail($toHd, $subjEnc, $content, $headers);
}

/** Client SMTP minimal : SSL (465) ou STARTTLS (587), AUTH LOGIN. Debug si FINALYN_MAIL_DEBUG. */
function finalyn_smtp_send($cfg, $from, $to, $message) {
    $host = $cfg['smtp_host'];
    $port = (int)($cfg['smtp_port'] ?? 465);
    $user = $cfg['smtp_user'];
    $pass = (string)($cfg['smtp_pass'] ?? '');
    $secure = $cfg['smtp_secure'] ?? 'ssl';
    $prefix = ($secure === 'ssl') ? 'ssl://' : '';
    $debug = defined('FINALYN_MAIL_DEBUG') && FINALYN_MAIL_DEBUG;

    $fp = @stream_socket_client($prefix . $host . ':' . $port, $errno, $errstr, 20);
    if (!$fp) {
        $msg = 'connexion impossible a ' . $host . ':' . $port . ' (' . $errstr . ')';
        if ($debug) fwrite(STDOUT, "!! $msg\n");
        error_log('finalyn smtp: ' . $msg);
        return false;
    }
    stream_set_timeout($fp, 20);
    $get = function () use ($fp) {
        $data = '';
        while (($line = fgets($fp, 600)) !== false) {
            $data .= $line;
            if (isset($line[3]) && $line[3] === ' ') break;
        }
        return $data;
    };
    $io = function ($c, $secret = false) use ($fp, $get, $debug) {
        if ($debug) fwrite(STDOUT, '>> ' . ($secret ? '(identifiants masques)' : $c) . "\n");
        fwrite($fp, $c . "\r\n");
        $r = $get();
        if ($debug) fwrite(STDOUT, '<< ' . trim($r) . "\n");
        return $r;
    };

    $g = $get();
    if ($debug) fwrite(STDOUT, '<< ' . trim($g) . "\n");
    $io('EHLO finalyn.ch');
    if ($secure === 'tls') {
        $io('STARTTLS');
        if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            error_log('finalyn smtp: STARTTLS echoue'); fclose($fp); return false;
        }
        $io('EHLO finalyn.ch');
    }
    $io('AUTH LOGIN');
    $io(base64_encode($user), true);
    $r = $io(base64_encode($pass), true);
    if (strpos($r, '235') === false) { error_log('finalyn smtp auth: ' . trim($r)); $io('QUIT'); fclose($fp); return false; }
    $io('MAIL FROM:<' . $from . '>');
    $acceptes = 0;
    foreach ((array)$to as $dest) {
        $r = $io('RCPT TO:<' . $dest . '>');
        if (strpos($r, '250') === 0 || strpos($r, '251') === 0) $acceptes++;
        else error_log('finalyn smtp rcpt ' . $dest . ': ' . trim($r));
    }
    if ($acceptes === 0) { $io('QUIT'); fclose($fp); return false; }
    $r = $io('DATA');
    if (strpos($r, '354') === false) { error_log('finalyn smtp data: ' . trim($r)); $io('QUIT'); fclose($fp); return false; }
    $message = preg_replace('/^\./m', '..', $message); // dot-stuffing
    fwrite($fp, $message . "\r\n.\r\n");
    $r = $get();
    if ($debug) fwrite(STDOUT, '<< ' . trim($r) . "\n");
    $io('QUIT');
    fclose($fp);
    return strpos($r, '250') !== false;
}

/* ------------------------------------------------------------------------------------------------
 * Gabarit HTML dans la DA du site finalyn.ch : fond gris clair, carte blanche aux grands arrondis,
 * logo Finalyn, titre sur deux lignes (gris puis noir), bouton pilule noir avec la pastille blanche,
 * et l'Eiger en bas de la carte (photo CC0 de Leonhard Lenz, comme sur l'accueil).
 * Les images partent en pieces jointes en ligne (cid:), affichees sans « charger les images ».
 * ---------------------------------------------------------------------------------------------- */

/** Paragraphe du corps. $html deja echappe. */
function finalyn_email_p($html, $dernier = false) {
    return '<p style="margin:0 0 ' . ($dernier ? '0' : '14px') . ';">' . $html . '</p>';
}

/** Encadre gris des informations (date, format...). $lignes : [[libelle, valeur HTML deja echappee], ...] */
function finalyn_email_details($lignes) {
    $html = '';
    foreach (array_values($lignes) as $i => $l) {
        $html .= '<tr><td style="padding:' . ($i ? '12px' : '0') . ' 0 0;">'
            . '<div style="font-size:12.5px;line-height:1.4;color:#96969d;">' . htmlspecialchars($l[0]) . '</div>'
            . '<div style="font-size:15px;line-height:1.5;color:#0b0b0c;font-weight:500;">' . $l[1] . '</div></td></tr>';
    }
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" '
        . 'style="background:#f4f4f5;border-radius:18px;margin:6px 0 16px;">'
        . '<tr><td style="padding:18px 20px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">'
        . $html . '</table></td></tr></table>';
}

/**
 * $titre : texte, ou [ligne grise, ligne noire] comme les titres du site.
 * $corpsHtml : contenu deja echappe (finalyn_email_p, finalyn_email_details).
 * $boutons : [ ['label'=>..,'url'=>..,'primary'=>bool], ... ]
 * $opts : 'lang' => 'fr'|'en', 'preheader' => apercu affiche dans la boite de reception,
 *         'signature' => bloc de qui signe, sous les boutons (finalyn_email_signature).
 */
function finalyn_email_html($titre, $corpsHtml, $boutons = [], $opts = []) {
    $en = (($opts['lang'] ?? 'fr') === 'en');
    $police = "Inter,-apple-system,BlinkMacSystemFont,'Segoe UI',Helvetica,Arial,sans-serif";

    $h1 = is_array($titre)
        ? '<span style="color:#96969d;">' . htmlspecialchars($titre[0]) . '</span><br>' . htmlspecialchars($titre[1] ?? '')
        : htmlspecialchars($titre);
    $titreTexte = is_array($titre) ? implode(' ', $titre) : $titre;

    // Chaque bouton est un petit tableau aligné à gauche : les boutons se suivent sur une ligne et
    // passent à la ligne suivante sur un écran étroit. Tout est placé par des cellules (align, valign)
    // et des hauteurs fixes, comme le bouton des signatures : Mail sur Mac ne tenait compte ni de la
    // hauteur de ligne ni des marges de l'image, et la flèche finissait en haut à gauche de la pastille.
    $tab = 'role="presentation" cellpadding="0" cellspacing="0" border="0"';
    $txt = 'font-family:' . $police . ';font-weight:600;font-size:15px;line-height:20px;letter-spacing:-0.01em;'
        . 'text-decoration:none;'; // pas de nowrap : un libellé long passe sur deux lignes sur un petit écran
    $btns = '';
    foreach ($boutons as $b) {
        if (empty($b['url']) || empty($b['label'])) continue;
        $url = htmlspecialchars($b['url']);
        $lab = htmlspecialchars($b['label']);
        // un mot à trait d'union (« rendez-vous ») ne se coupe pas en fin de ligne
        $lab = preg_replace('/\S+-\S+/u', '<span style="white-space:nowrap;">$0</span>', $lab);
        if (!empty($b['primary'])) {
            // Pilule noire et sa pastille blanche avec la flèche en points du site (mail-img/fleche.png),
            // comme « Prendre un rendez-vous » sur le site
            $btn = '<table ' . $tab . ' style="border-collapse:separate;"><tr>'
                . '<td bgcolor="#0b0b0c" style="background:#0b0b0c;border-radius:999px;padding:5px 24px 5px 5px;">'
                . '<table ' . $tab . ' style="border-collapse:separate;"><tr>'
                . '<td width="48" height="38" align="center" valign="middle" bgcolor="#ffffff" '
                . 'style="width:48px;height:38px;background:#ffffff;border-radius:999px;line-height:0;font-size:0;">'
                . '<a href="' . $url . '" style="display:block;text-decoration:none;">'
                . '<img src="cid:finalyn-fleche@finalyn.ch" width="18" height="18" alt="" '
                . 'style="display:block;width:18px;height:18px;border:0;margin:0 auto;"></a></td>'
                . '<td valign="middle" style="padding:0 0 0 14px;">'
                . '<a href="' . $url . '" style="' . $txt . 'color:#ffffff;">' . $lab . '</a></td>'
                . '</tr></table></td></tr></table>';
        } else {
            $btn = '<table ' . $tab . ' style="border-collapse:separate;"><tr>'
                . '<td bgcolor="#f4f4f5" style="background:#f4f4f5;border-radius:999px;">'
                . '<a href="' . $url . '" style="display:block;padding:14px 24px;' . $txt . 'color:#0b0b0c;">' . $lab . '</a>'
                . '</td></tr></table>';
        }
        $btns .= '<table ' . $tab . ' align="left"><tr><td style="padding:0 8px 10px 0;">' . $btn . '</td></tr></table>';
    }

    $pre = '';
    if (!empty($opts['preheader'])) {
        $pre = '<div style="display:none;max-height:0;max-width:0;overflow:hidden;opacity:0;mso-hide:all;font-size:1px;line-height:1px;color:#f4f4f5;">'
            . htmlspecialchars($opts['preheader']) . str_repeat('&#847;&zwnj;&nbsp;', 40) . '</div>';
    }

    $contact = finalyn_contact_email();
    $equipe  = $en ? 'The Finalyn team' : "L'équipe Finalyn";
    $lieu    = $en ? 'Rolle, Switzerland' : 'Rolle, Vaud';
    $lien    = 'color:#96969d;text-decoration:none;';

    return '<!DOCTYPE html><html lang="' . ($en ? 'en' : 'fr-CH') . '"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1.0">'
        . '<meta name="color-scheme" content="light only"><meta name="supported-color-schemes" content="light">'
        . '<title>' . htmlspecialchars($titreTexte) . '</title>'
        // Téléphone : marges de la carte réduites, pour que les boutons (« Reprendre un rendez-vous »)
        // tiennent sur une ligne dès 360 px. Sans ce style (messageries qui l'enlèvent), le libellé
        // passe simplement sur deux lignes.
        . '<style>@media only screen and (max-width:440px){.fl-c{padding-left:22px!important;padding-right:22px!important}}</style>'
        . '</head>'
        . '<body style="margin:0;padding:0;background:#f4f4f5;-webkit-text-size-adjust:100%;">' . $pre
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f4f4f5;font-family:' . $police . ';">'
        . '<tr><td align="center" style="padding:28px 12px 4px;">'

        // Carte
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" '
        . 'style="max-width:560px;background:#ffffff;border-radius:28px;overflow:hidden;">'
        . '<tr><td class="fl-c" style="padding:32px 36px 0;">'
        . '<img src="cid:finalyn-logo@finalyn.ch" width="96" height="27" alt="Finalyn" style="display:block;border:0;outline:none;width:96px;height:27px;">'
        . '</td></tr>'
        . '<tr><td class="fl-c" style="padding:34px 36px 0;"><h1 style="margin:0;font-family:' . $police . ';font-size:30px;line-height:1.12;'
        . 'font-weight:500;letter-spacing:-0.03em;color:#0b0b0c;">' . $h1 . '</h1></td></tr>'
        . '<tr><td class="fl-c" style="padding:18px 36px 0;font-family:' . $police . ';font-size:15px;line-height:1.65;color:#3f3f46;">' . $corpsHtml . '</td></tr>'
        . ($btns !== '' ? '<tr><td class="fl-c" style="padding:14px 36px 0;">' . $btns . '</td></tr>' : '')
        . (!empty($opts['signature']) ? '<tr><td class="fl-c" style="padding:' . ($btns !== '' ? '14px' : '22px') . ' 36px 0;">' . $opts['signature'] . '</td></tr>' : '')
        . '<tr><td style="padding:24px 0 0;line-height:0;font-size:0;">'
        . '<img src="cid:finalyn-alpes@finalyn.ch" width="560" alt="" style="display:block;border:0;outline:none;width:100%;max-width:560px;'
        . 'height:auto;border-radius:0 0 28px 28px;">'
        . '</td></tr>'
        . '</table>'

        // Pied, sous la carte
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;">'
        . '<tr><td class="fl-c" style="padding:22px 36px 28px;font-family:' . $police . ';font-size:13px;line-height:1.65;color:#96969d;">'
        . '<span style="color:#3f3f46;font-weight:600;">' . $equipe . '</span><br>'
        . ($contact !== '' ? '<a href="mailto:' . htmlspecialchars($contact) . '" style="' . $lien . '">' . htmlspecialchars($contact) . '</a> · ' : '')
        . '<a href="tel:+41796393684" style="' . $lien . '">+41 79 639 36 84</a><br>'
        . '<a href="https://finalyn.ch/' . ($en ? 'en/' : '') . '" style="' . $lien . '">finalyn.ch</a> · ' . $lieu
        . '</td></tr></table>'

        . '</td></tr></table></body></html>';
}

/** Date longue : « lundi 15 décembre 2026 » ou « Monday 15 December 2026 ». */
function finalyn_date_longue($date, $lang = 'fr') {
    $ts = strtotime((string)$date);
    if (!$ts) return (string)$date;
    if ($lang === 'en') return date('l j F Y', $ts);
    $jours = ['', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'];
    $mois  = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    return $jours[(int)date('N', $ts)] . ' ' . (int)date('j', $ts) . ' ' . $mois[(int)date('n', $ts)] . ' ' . date('Y', $ts);
}

/** Qui peut signer un e-mail : nom complet, role, photo (mail-img/personne-<mot>.png). null si inconnu. */
function finalyn_equipe_fiche($slug) {
    $slug = (string)$slug;
    if (!preg_match('/^[a-z0-9-]{1,60}$/', $slug)) return null;
    $fiches = [
        'jack'  => ['nom' => 'Jack Guisolan', 'fr' => 'Fondateur, consultant IA', 'en' => 'Founder, AI consultant'],
        'tania' => ['nom' => 'Tania Monla', 'fr' => 'Business Developer', 'en' => 'Business Developer'],
    ];
    require_once __DIR__ . '/agendas.php';
    $prenom = finalyn_personnes()[$slug] ?? '';
    $f = $fiches[$slug] ?? ($prenom !== '' ? ['nom' => $prenom, 'fr' => '', 'en' => ''] : null);
    if (!$f) return null;
    $f['photo'] = is_readable(__DIR__ . '/mail-img/personne-' . $slug . '.png') ? 'personne-' . $slug : '';
    return $f;
}

/** Signature d'une personne : [bloc HTML pour l'option 'signature' de finalyn_email_html, version texte]. */
function finalyn_email_signature($slug, $lang = 'fr') {
    $f = finalyn_equipe_fiche($slug);
    if (!$f) return ['', ''];
    $en = $lang === 'en';
    $police = "Inter,-apple-system,BlinkMacSystemFont,'Segoe UI',Helvetica,Arial,sans-serif";
    $role = (string)$f[$en ? 'en' : 'fr'];
    $sous = ($role !== '' ? $role . ' · ' : '') . 'Finalyn';
    $salut = $en ? 'Speak soon,' : 'À bientôt,';
    $html = '<p style="margin:0 0 12px;font-family:' . $police . ';font-size:15px;line-height:1.65;color:#3f3f46;">' . $salut . '</p>'
        . '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>'
        . ($f['photo'] !== '' ? '<td style="padding:0 14px 0 0;vertical-align:middle;"><img src="cid:' . $f['photo'] . '@finalyn.ch" width="48" height="48" alt="' . htmlspecialchars($f['nom']) . '" style="display:block;width:48px;height:48px;border:0;border-radius:999px;"></td>' : '')
        . '<td style="vertical-align:middle;font-family:' . $police . ';">'
        . '<div style="font-size:15px;line-height:1.35;font-weight:600;color:#0b0b0c;">' . htmlspecialchars($f['nom']) . '</div>'
        . '<div style="font-size:13px;line-height:1.45;color:#96969d;">' . htmlspecialchars($sous) . '</div>'
        . '</td></tr></table>';
    return [$html, $salut . "\n" . $f['nom'] . "\n" . $sous];
}

/**
 * E-mail au client selon l'action sur une reservation (HTML + texte), en francais ou en anglais
 * selon la langue de la reservation.
 * $type : 'cancel_admin' (on annule), 'client_cancel' (le client annule), 'done' (rendez-vous fait : merci),
 *         'meet' (le lien de la visio).
 * $b : ligne bookings (tableau associatif).
 * $opts : 'signe' => mot du lien de qui signe (done, meet ; par defaut la personne du rendez-vous),
 *         'note' => message personnalise, qui remplace le texte de base (done), 'suite' => proposer un prochain rendez-vous (done, oui par defaut).
 * Retourne ['sujet', 'texte', 'html', 'ics'], ou null.
 */
function finalyn_booking_mail($type, $b, $opts = []) {
    if (!is_array($b) || empty($b['email']) || !filter_var($b['email'], FILTER_VALIDATE_EMAIL)) return null;
    $ics   = null;
    $sigHtml = '';
    $en    = (($b['lang'] ?? '') === 'en');
    $lang  = $en ? 'en' : 'fr';

    $quand = trim(finalyn_date_longue($b['slot_date'] ?? '', $lang) . ($en ? ' at ' : ' à ') . ($b['slot_time'] ?? ''));
    $first = (string)($b['firstname'] ?? '');
    $f     = htmlspecialchars($first);
    $q     = htmlspecialchars($quand);
    $rebook = $en ? 'https://finalyn.ch/en/#rdv' : 'https://finalyn.ch/#rdv';
    // rendez-vous pris sur le lien d'une personne : on le reprend avec elle (un lien devenu inconnu ouvre le calendrier commun)
    $avec = (string)($b['avec'] ?? '');
    if (preg_match('/^[a-z0-9-]{1,60}$/', $avec)) $rebook = 'https://finalyn.ch/' . ($en ? 'en/' : '') . 'rdv/' . $avec;
    $contact = finalyn_contact_email();
    $sign  = $en
        ? "\n\nSpeak soon,\nThe Finalyn team\n" . ($contact !== '' ? $contact . ' · ' : '') . '+41 79 639 36 84'
        : "\n\nÀ bientôt,\nL'équipe Finalyn\n" . ($contact !== '' ? $contact . ' · ' : '') . '+41 79 639 36 84';
    $btns = [['label' => $en ? 'Book another call' : 'Reprendre un rendez-vous', 'url' => $rebook, 'primary' => true]];

    if ($type === 'cancel_admin') {
        if ($en) {
            $subj = 'Your call has been rescheduled · Finalyn';
            $titre = ['Your call', 'has been rescheduled.'];
            $text = 'Hello ' . $first . ",\n\nUnfortunately we have to cancel the call planned for " . $quand
                . ".\n\nOur apologies for the inconvenience. Pick the slot that suits you here and we will gladly talk then: " . $rebook . $sign;
            $par = finalyn_email_p('Hello ' . $f . ',')
                . finalyn_email_p('Unfortunately we have to cancel the call planned for <strong style="color:#0b0b0c;font-weight:600;">' . $q . '</strong>.')
                . finalyn_email_p('Our apologies for the inconvenience. Pick the slot that suits you and we will gladly talk then.', true);
        } else {
            $subj = 'Votre rendez-vous a été reporté · Finalyn';
            $titre = ['Votre rendez-vous', 'a été reporté.'];
            $text = 'Bonjour ' . $first . ",\n\nNous devons malheureusement annuler votre rendez-vous prévu le " . $quand
                . ".\n\nToutes nos excuses pour ce contretemps. Reprenez le créneau qui vous arrange ici, on se refait ça avec plaisir : " . $rebook . $sign;
            $par = finalyn_email_p('Bonjour ' . $f . ',')
                . finalyn_email_p('Nous devons malheureusement annuler votre rendez-vous prévu le <strong style="color:#0b0b0c;font-weight:600;">' . $q . '</strong>.')
                . finalyn_email_p('Toutes nos excuses pour ce contretemps. Reprenez le créneau qui vous arrange, on se refait ça avec plaisir.', true);
        }
    } elseif ($type === 'client_cancel') {
        if ($en) {
            $subj = 'Your call is cancelled · Finalyn';
            $titre = ['Your call', 'is cancelled.'];
            $text = 'Hello ' . $first . ",\n\nYour call on " . $quand . " is cancelled.\n\n"
                . 'No problem: whenever you like, pick the slot that suits you here: ' . $rebook . "\n\nWe hope to talk to you soon!" . $sign;
            $par = finalyn_email_p('Hello ' . $f . ',')
                . finalyn_email_p('Your call on <strong style="color:#0b0b0c;font-weight:600;">' . $q . '</strong> is cancelled.')
                . finalyn_email_p('No problem: whenever you like, pick the slot that suits you. We hope to talk to you soon!', true);
        } else {
            $subj = 'Votre rendez-vous est annulé · Finalyn';
            $titre = ['Votre rendez-vous', 'est annulé.'];
            $text = 'Bonjour ' . $first . ",\n\nVotre rendez-vous du " . $quand . " est bien annulé.\n\n"
                . 'Pas de souci : dès que vous le souhaitez, reprenez le créneau qui vous arrange ici : ' . $rebook . "\n\nOn espère vous revoir très vite !" . $sign;
            $par = finalyn_email_p('Bonjour ' . $f . ',')
                . finalyn_email_p('Votre rendez-vous du <strong style="color:#0b0b0c;font-weight:600;">' . $q . '</strong> est bien annulé.')
                . finalyn_email_p('Pas de souci : dès que vous le souhaitez, reprenez le créneau qui vous arrange. On espère vous revoir très vite !', true);
        }
    } elseif ($type === 'done') {
        // Signe par une personne : son lien de rendez-vous (finalyn.ch/rdv/jack) sert au prochain rendez-vous,
        // 30 min ou 1 h. Jamais le lien commun, qui est celui du premier appel.
        $signe = (string)($opts['signe'] ?? $avec);
        [$sigHtml, $sigTxt] = finalyn_email_signature($signe, $lang);
        require_once __DIR__ . '/agendas.php';
        $personnes = finalyn_personnes();
        $suiteAvec = isset($personnes[$signe]) ? $signe : (isset($personnes[$avec]) ? $avec : '');
        $suite = ($opts['suite'] ?? true) && $suiteAvec !== '';
        $btns = $suite ? [['label' => $en ? 'Book a follow-up call' : 'Prendre un prochain rendez-vous', 'url' => finalyn_personne_lien($suiteAvec, $lang), 'primary' => true]] : [];
        $avecQui = $suiteAvec === $signe ? ($en ? 'me' : 'moi') : $personnes[$suiteAvec] ?? '';

        // message personnalise : il REMPLACE le texte de base (demande de Jack) ; restent le « Bonjour X, »,
        // le bouton du prochain rendez-vous (si coche) et la signature
        $note = trim(str_replace("\r", '', mb_substr((string)($opts['note'] ?? ''), 0, 2000)));
        $blocs = array_values(array_filter(array_map('trim', $note !== '' ? preg_split("/\n\s*\n/", $note) : []), 'strlen'));
        // premier appel (lien commun) : on reprend le nom de l'entreprise
        $societe = trim((string)($b['company'] ?? ''));
        $premier = $avec === '' && $societe !== '';

        if ($en) {
            $subj = 'Thank you for our conversation · Finalyn';
            $titre = ['Thank you', 'for our conversation.'];
            $merci = $premier ? 'Thank you for taking the time to tell us about ' . $societe . ', it was a pleasure talking with you.'
                              : 'Thank you for your time, it was a pleasure talking with you.';
            $question = 'Any question? Just reply to this e-mail, it comes straight to us.';
            $suiteTxt = 'And whenever you would like to talk again, book a time with ' . $avecQui . ', 30 minutes or an hour:';
        } else {
            $subj = 'Merci pour notre échange · Finalyn';
            $titre = ['Merci pour', 'notre échange.'];
            $merci = $premier ? 'Merci d\'avoir pris le temps de nous présenter ' . $societe . ', c\'était un plaisir d\'échanger avec vous.'
                              : 'Merci pour ce moment, c\'était un plaisir d\'échanger avec vous.';
            $question = 'Une question vous vient ? Répondez simplement à cet e-mail, il nous arrive directement.';
            $suiteTxt = 'Et pour la suite, réservez un moment avec ' . $avecQui . ' quand vous le souhaitez, 30 minutes ou une heure :';
        }
        if ($blocs) {
            $text = ($en ? 'Hello ' : 'Bonjour ') . $first . ",\n\n" . implode("\n\n", $blocs)
                . ($suite ? "\n\n" . ($en ? 'Book a follow-up call: ' : 'Prendre un prochain rendez-vous : ') . finalyn_personne_lien($suiteAvec, $lang) : '')
                . ($sigTxt !== '' ? "\n\n" . $sigTxt : $sign);
            $par = finalyn_email_p(($en ? 'Hello ' : 'Bonjour ') . $f . ',');
            foreach ($blocs as $i => $bloc) {
                $par .= finalyn_email_p(nl2br(htmlspecialchars($bloc), false), $i === count($blocs) - 1);
            }
        } else {
            $text = ($en ? 'Hello ' : 'Bonjour ') . $first . ",\n\n" . $merci . "\n\n" . $question
                . ($suite ? "\n\n" . $suiteTxt . ' ' . finalyn_personne_lien($suiteAvec, $lang) : '')
                . ($sigTxt !== '' ? "\n\n" . $sigTxt : $sign);
            $par = finalyn_email_p(($en ? 'Hello ' : 'Bonjour ') . $f . ',')
                . finalyn_email_p(htmlspecialchars($merci))
                . finalyn_email_p(htmlspecialchars($question), !$suite)
                . ($suite ? finalyn_email_p(htmlspecialchars($suiteTxt), true) : '');
        }
    } elseif ($type === 'meet') {
        $lien = (string)($b['meet'] ?? '');
        if ($lien === '') return null;
        require_once __DIR__ . '/agendas.php';
        $avecNom = finalyn_personnes()[$avec] ?? '';
        $min = (int)($b['duree'] ?? 0);
        if ($min < 1) $min = function_exists('finalyn_avail') ? max(5, (int)(finalyn_avail()['duration'] ?? 30)) : 30;
        $date = (string)($b['slot_date'] ?? '');
        $time = (string)($b['slot_time'] ?? '');
        // l'invitation jointe garde l'identifiant de la premiere : elle met a jour le rendez-vous deja dans l'agenda
        $ics = finalyn_build_ics($first, (string)($b['lastname'] ?? ''), $b['email'], $date, $time, $min, finalyn_contact_email(), $lang, $avecNom, $lien, finalyn_resa_uid($b)) ?: null;
        $icsUrl = !empty($b['token']) && !empty($b['id']) ? 'https://finalyn.ch/api/ics.php?id=' . (int)$b['id'] . '&t=' . $b['token'] : '';
        [$sigHtml, $sigTxt] = finalyn_email_signature((string)($opts['signe'] ?? $avec), $lang);
        $lienHtml = '<a href="' . htmlspecialchars($lien) . '" style="color:#0b0b0c;text-decoration:underline;">' . htmlspecialchars(finalyn_meet_court($lien)) . '</a>';
        $jour = finalyn_date_longue($date, $lang);
        if ($en) {
            $subj = 'Your video call link · Finalyn';
            $titre = ['The link', 'to your call.'];
            $text = 'Hello ' . $first . ",\n\nHere is the link to join our video call on " . $quand . " (Swiss time).\n\n"
                . 'Join the call: ' . $lien . "\n"
                . 'Duration: ' . finalyn_duree_txt($min) . "\n" . ($avecNom !== '' ? 'With: ' . $avecNom . "\n" : '')
                . "\nWhen it is time, just click the link: it works from a computer or a phone, nothing to install. The attached invitation also updates the call in your calendar."
                . ($sigTxt !== '' ? "\n\n" . $sigTxt : $sign);
            $par = finalyn_email_p('Hello ' . $f . ',')
                . finalyn_email_p('Here is the link to join our video call.')
                . finalyn_email_details(array_merge([
                    ['Date', htmlspecialchars($jour)],
                    ['Time', htmlspecialchars($time) . ' <span style="color:#96969d;font-weight:400;">(Swiss time), ' . htmlspecialchars(finalyn_duree_txt($min)) . '</span>'],
                ], $avecNom !== '' ? [['With', htmlspecialchars($avecNom)]] : [], [['Video call', $lienHtml]]))
                . finalyn_email_p('When it is time, just click “Join the call”: it works from a computer or a phone, nothing to install. The attached invitation also updates the call in your calendar.', true);
            $btns = [['label' => 'Join the call', 'url' => $lien, 'primary' => true]];
            if ($icsUrl !== '') $btns[] = ['label' => 'Add to calendar', 'url' => $icsUrl, 'primary' => false];
        } else {
            $subj = 'Le lien de votre rendez-vous · Finalyn';
            $titre = ['Le lien de', 'votre rendez-vous.'];
            $text = 'Bonjour ' . $first . ",\n\nVoici le lien pour nous retrouver en visioconférence le " . $quand . " (heure suisse).\n\n"
                . 'Rejoindre la visio : ' . $lien . "\n"
                . 'Durée : ' . finalyn_duree_txt($min) . "\n" . ($avecNom !== '' ? 'Avec : ' . $avecNom . "\n" : '')
                . "\nÀ l'heure du rendez-vous, cliquez simplement sur le lien : cela marche depuis un ordinateur ou un téléphone, sans rien installer. L'invitation jointe met aussi à jour le rendez-vous dans votre agenda."
                . ($sigTxt !== '' ? "\n\n" . $sigTxt : $sign);
            $par = finalyn_email_p('Bonjour ' . $f . ',')
                . finalyn_email_p('Voici le lien pour nous retrouver en visioconférence.')
                . finalyn_email_details(array_merge([
                    ['Date', htmlspecialchars($jour)],
                    ['Heure', htmlspecialchars($time) . ' <span style="color:#96969d;font-weight:400;">(heure suisse), ' . htmlspecialchars(finalyn_duree_txt($min)) . '</span>'],
                ], $avecNom !== '' ? [['Avec', htmlspecialchars($avecNom)]] : [], [['Visio', $lienHtml]]))
                . finalyn_email_p('À l\'heure du rendez-vous, cliquez sur « Rejoindre la visio » : cela marche depuis un ordinateur ou un téléphone, sans rien installer. L\'invitation jointe met aussi à jour le rendez-vous dans votre agenda.', true);
            $btns = [['label' => 'Rejoindre la visio', 'url' => $lien, 'primary' => true]];
            if ($icsUrl !== '') $btns[] = ['label' => 'Ajouter au calendrier', 'url' => $icsUrl, 'primary' => false];
        }
    } elseif ($type === 'deplace') {
        // Rendez-vous deplace, par le client ('par' => 'client') ou par nous ('par' => 'equipe').
        // L'invitation jointe garde l'identifiant du rendez-vous : elle le deplace dans l'agenda du client.
        require_once __DIR__ . '/agendas.php';
        $parNous = ($opts['par'] ?? 'client') === 'equipe';
        $avecNom = finalyn_personnes()[$avec] ?? '';
        $min = (int)($b['duree'] ?? 0);
        if ($min < 1) $min = function_exists('finalyn_avail') ? max(15, (int)(finalyn_avail()['duration'] ?? 30)) : 30;
        $date = (string)($b['slot_date'] ?? '');
        $time = (string)($b['slot_time'] ?? '');
        $avant = (array)($opts['avant'] ?? []);
        $quandAvant = !empty($avant['date']) ? trim(finalyn_date_longue($avant['date'], $lang) . ($en ? ' at ' : ' à ') . ($avant['time'] ?? '')) : '';
        $ics = finalyn_resa_ics($b) ?: null;
        $icsUrl = finalyn_resa_lien($b, 'ics');
        $gerer = finalyn_resa_lien($b, 'gerer');
        $lien = (string)($b['meet'] ?? '');
        $sigTxt = '';
        if ($parNous) {
            [$sigHtml, $sigTxt] = finalyn_email_signature((string)($opts['signe'] ?? $avec), $lang);
        }
        $note = trim(str_replace("\r", '', mb_substr((string)($opts['note'] ?? ''), 0, 2000)));
        $noteHtml = '';
        foreach ($note !== '' && $parNous ? preg_split("/\n\s*\n/", $note) : [] as $bloc) {
            if (trim($bloc) !== '') $noteHtml .= finalyn_email_p(nl2br(htmlspecialchars(trim($bloc)), false));
        }
        $noteTxt = $noteHtml !== '' ? $note . "\n\n" : '';
        $fort = function ($s) { return '<strong style="color:#0b0b0c;font-weight:600;">' . htmlspecialchars($s) . '</strong>'; };
        $gris = function ($s) { return ' <span style="color:#96969d;font-weight:400;">' . $s . '</span>'; };
        $jour = finalyn_date_longue($date, $lang);
        $lienHtml = $lien !== '' ? '<a href="' . htmlspecialchars($lien) . '" style="color:#0b0b0c;text-decoration:underline;">' . htmlspecialchars(finalyn_meet_court($lien)) . '</a>' : '';
        if ($en) {
            $subj = $parNous ? 'Your call has been moved · Finalyn' : 'Your call is moved · Finalyn';
            $titre = $parNous ? ['Your call', 'has been moved.'] : ['Your call', 'is moved.'];
            $intro = $parNous
                ? 'We have had to move our call' . ($quandAvant !== '' ? ' planned for ' . $quandAvant : '') . '. It now takes place on ' . $quand . ' (Swiss time).'
                : 'All set: your call' . ($quandAvant !== '' ? ' of ' . $quandAvant : '') . ' is moved to ' . $quand . ' (Swiss time).';
            $introHtml = $parNous
                ? 'We have had to move our call' . ($quandAvant !== '' ? ' planned for ' . htmlspecialchars($quandAvant) : '') . '. It now takes place on ' . $fort($quand) . ' (Swiss time).'
                : 'All set: your call' . ($quandAvant !== '' ? ' of ' . htmlspecialchars($quandAvant) : '') . ' is moved to ' . $fort($quand) . ' (Swiss time).';
            $fin = 'The attached invitation moves the call in your calendar. '
                . ($parNous ? 'If this new time does not suit you, pick another one or cancel with the link below. Our apologies for the change.'
                            : 'Need to change it again? Use the link below.');
            $details = array_merge([
                ['Date', htmlspecialchars($jour)],
                ['Time', htmlspecialchars($time) . $gris('(Swiss time), ' . htmlspecialchars(finalyn_duree_txt($min)))],
            ], $avecNom !== '' ? [['With', htmlspecialchars($avecNom)]] : [], $lienHtml !== '' ? [['Video call', $lienHtml]] : []);
            $text = 'Hello ' . $first . ",\n\n" . $intro . "\n\n" . $noteTxt
                . 'Duration: ' . finalyn_duree_txt($min) . "\n" . ($avecNom !== '' ? 'With: ' . $avecNom . "\n" : '')
                . ($lien !== '' ? 'Join the call: ' . $lien . "\n" : '')
                . "\n" . $fin . "\n" . 'Reschedule or cancel: ' . $gerer
                . ($sigTxt !== '' ? "\n\n" . $sigTxt : $sign);
            $btns = $lien !== '' ? [['label' => 'Join the call', 'url' => $lien, 'primary' => true], ['label' => 'Add to calendar', 'url' => $icsUrl, 'primary' => false]]
                                 : [['label' => 'Add to calendar', 'url' => $icsUrl, 'primary' => true]];
            $btns[] = ['label' => 'Reschedule or cancel', 'url' => $gerer, 'primary' => false];
        } else {
            $subj = $parNous ? 'Votre rendez-vous a été déplacé · Finalyn' : 'Votre rendez-vous est déplacé · Finalyn';
            $titre = $parNous ? ['Votre rendez-vous', 'a été déplacé.'] : ['Votre rendez-vous', 'est déplacé.'];
            $intro = $parNous
                ? 'Nous avons dû déplacer notre rendez-vous' . ($quandAvant !== '' ? ' prévu le ' . $quandAvant : '') . '. Il aura lieu le ' . $quand . ' (heure suisse).'
                : 'C\'est noté : votre rendez-vous' . ($quandAvant !== '' ? ' du ' . $quandAvant : '') . ' est déplacé au ' . $quand . ' (heure suisse).';
            $introHtml = $parNous
                ? 'Nous avons dû déplacer notre rendez-vous' . ($quandAvant !== '' ? ' prévu le ' . htmlspecialchars($quandAvant) : '') . '. Il aura lieu le ' . $fort($quand) . ' (heure suisse).'
                : 'C\'est noté : votre rendez-vous' . ($quandAvant !== '' ? ' du ' . htmlspecialchars($quandAvant) : '') . ' est déplacé au ' . $fort($quand) . ' (heure suisse).';
            $fin = 'L\'invitation jointe déplace le rendez-vous dans votre agenda. '
                . ($parNous ? 'Si ce nouveau créneau ne vous convient pas, choisissez-en un autre ou annulez avec le lien ci-dessous. Toutes nos excuses pour ce changement.'
                            : 'Besoin de le changer encore ? Utilisez le lien ci-dessous.');
            $details = array_merge([
                ['Date', htmlspecialchars($jour)],
                ['Heure', htmlspecialchars($time) . $gris('(heure suisse), ' . htmlspecialchars(finalyn_duree_txt($min)))],
            ], $avecNom !== '' ? [['Avec', htmlspecialchars($avecNom)]] : [], $lienHtml !== '' ? [['Visio', $lienHtml]] : []);
            $text = 'Bonjour ' . $first . ",\n\n" . $intro . "\n\n" . $noteTxt
                . 'Durée : ' . finalyn_duree_txt($min) . "\n" . ($avecNom !== '' ? 'Avec : ' . $avecNom . "\n" : '')
                . ($lien !== '' ? 'Rejoindre la visio : ' . $lien . "\n" : '')
                . "\n" . $fin . "\n" . 'Déplacer ou annuler : ' . $gerer
                . ($sigTxt !== '' ? "\n\n" . $sigTxt : $sign);
            $btns = $lien !== '' ? [['label' => 'Rejoindre la visio', 'url' => $lien, 'primary' => true], ['label' => 'Ajouter au calendrier', 'url' => $icsUrl, 'primary' => false]]
                                 : [['label' => 'Ajouter au calendrier', 'url' => $icsUrl, 'primary' => true]];
            $btns[] = ['label' => 'Déplacer ou annuler', 'url' => $gerer, 'primary' => false];
        }
        $par = finalyn_email_p(($en ? 'Hello ' : 'Bonjour ') . $f . ',')
            . finalyn_email_p($introHtml)
            . $noteHtml
            . finalyn_email_details($details)
            . finalyn_email_p(htmlspecialchars($fin), true);
    } else {
        return null;
    }
    return [
        'sujet' => $subj,
        'texte' => $text,
        'html'  => finalyn_email_html($titre, $par, $btns, ['lang' => $lang, 'preheader' => $quand, 'signature' => $sigHtml]),
        'ics'   => $ics,
    ];
}

/** Envoie au client l'e-mail d'une action sur sa reservation (voir finalyn_booking_mail). */
function finalyn_booking_notify($type, $b, $opts = []) {
    $m = finalyn_booking_mail($type, $b, $opts);
    if (!$m) return false;
    $cfg  = finalyn_config();
    $from = $cfg['from_email'] ?? 'noreply@finalyn.com';
    return finalyn_send_mail($b['email'], $m['sujet'], $m['texte'], $from, finalyn_contact_email() ?: $from, $m['ics'], $m['html']);
}

/** Lien court pour l'affichage : meet.google.com/abc-defg-hij */
function finalyn_meet_court($lien) {
    return preg_replace('#^https?://#i', '', rtrim((string)$lien, '/'));
}

/**
 * Copie a l'equipe du lien de visio envoye a un client (un seul e-mail a toutes les adresses de
 * « Qui reçoit les reservations », Reply-To = client).
 */
function finalyn_meet_copie_equipe($b) {
    if (empty($b['meet']) || !function_exists('finalyn_equipe_emails')) return false;
    $equipe = finalyn_equipe_emails();
    if (!$equipe) return false;
    require_once __DIR__ . '/agendas.php';
    $cfg = finalyn_config();
    $from = $cfg['from_email'] ?? 'noreply@finalyn.com';
    $h = function ($s) { return htmlspecialchars((string)$s); };
    $nom = trim($b['firstname'] . ' ' . $b['lastname']);
    $societe = trim((string)($b['company'] ?? ''));
    $avecNom = finalyn_personnes()[(string)($b['avec'] ?? '')] ?? '';
    $min = (int)($b['duree'] ?? 0);
    if ($min < 1) $min = function_exists('finalyn_avail') ? max(5, (int)(finalyn_avail()['duration'] ?? 30)) : 30;
    $quand = finalyn_date_longue($b['slot_date'], 'fr') . ' à ' . $b['slot_time'];
    $texte = 'Le lien de la visio vient d\'être envoyé à ' . $nom . ($societe !== '' ? ' (' . $societe . ')' : '') . ".\n\n"
        . 'Créneau : ' . $quand . ' (heure suisse), ' . finalyn_duree_txt($min) . "\n"
        . ($avecNom !== '' ? 'Avec    : ' . $avecNom . "\n" : '')
        . 'Visio   : ' . $b['meet'] . "\n\nAdministration : https://finalyn.ch/admin\n";
    $par = finalyn_email_p('Le lien de la visio vient d\'être envoyé à ' . $h($b['firstname']) . '. Le voici aussi pour vous.')
        . finalyn_email_details(array_merge([
            ['Créneau', $h($quand) . ' <span style="color:#96969d;font-weight:400;">(heure suisse), ' . $h(finalyn_duree_txt($min)) . '</span>'],
        ], $avecNom !== '' ? [['Avec', $h($avecNom)]] : [], [
            ['Entreprise', $h($societe)],
            ['Visio', '<a href="' . $h($b['meet']) . '" style="color:#0b0b0c;text-decoration:underline;">' . $h(finalyn_meet_court($b['meet'])) . '</a>'],
        ]));
    $html = finalyn_email_html([$nom, 'a reçu le lien de la visio.'], $par, [
        ['label' => 'Rejoindre la visio', 'url' => $b['meet'], 'primary' => true],
        ['label' => 'Ouvrir l\'administration', 'url' => 'https://finalyn.ch/admin', 'primary' => false],
    ], ['preheader' => ($societe !== '' ? $societe . ' · ' : '') . $quand]);
    return finalyn_send_mail($equipe, 'Lien de visio envoyé à ' . $nom . ($societe !== '' ? ' (' . $societe . ')' : ''), $texte, $from, $b['email'], null, $html);
}

/** Identifiant de l'invitation du client : le meme dans l'e-mail, le lien « Ajouter au calendrier » et chez Google. */
function finalyn_ics_uid($date, $time, $email) {
    return 'audit-' . $date . '-' . str_replace(':', '', (string)$time) . '-' . substr(md5((string)$email), 0, 8) . '@finalyn.com';
}

/**
 * Identifiant fixe d'un rendez-vous dans les agendas : celui enregistre (garde au premier deplacement),
 * sinon celui calcule sur le creneau d'origine. Un rendez-vous deplace garde ainsi le meme evenement.
 */
function finalyn_resa_uid(array $b) {
    $uid = (string)($b['ics_uid'] ?? '');
    if ($uid !== '') return $uid;
    return finalyn_ics_uid((string)($b['slot_date'] ?? ''), (string)($b['slot_time'] ?? ''), (string)($b['email'] ?? ''));
}

/**
 * Liens prives d'un rendez-vous (acces par jeton) : 'gerer' (page du client pour deplacer ou annuler),
 * 'ics' (invitation a ajouter a l'agenda). '' sans jeton.
 */
function finalyn_resa_lien(array $b, $quoi) {
    if (empty($b['id']) || empty($b['token'])) return '';
    $q = '?id=' . (int)$b['id'] . '&t=' . rawurlencode((string)$b['token']);
    return $quoi === 'ics' ? 'https://finalyn.ch/api/ics.php' . $q : 'https://finalyn.ch/api/gerer.php' . $q;
}

/** L'invitation .ics d'un rendez-vous enregistre (son identifiant fixe, sa duree, sa langue, son lien de visio). */
function finalyn_resa_ics(array $b) {
    require_once __DIR__ . '/agendas.php';
    $min = (int)($b['duree'] ?? 0);
    if ($min < 1) $min = function_exists('finalyn_avail') ? max(15, (int)(finalyn_avail()['duration'] ?? 30)) : 30;
    return finalyn_build_ics((string)$b['firstname'], (string)$b['lastname'], (string)$b['email'], (string)$b['slot_date'], (string)$b['slot_time'],
        $min, finalyn_contact_email(), ($b['lang'] ?? '') === 'en' ? 'en' : 'fr', finalyn_personnes()[(string)($b['avec'] ?? '')] ?? '',
        (string)($b['meet'] ?? ''), finalyn_resa_uid($b));
}

/**
 * Genere l'invitation .ics (METHOD:REQUEST) pour un rendez-vous. Compatible Apple, Outlook, Google, etc.
 * $meet : lien de la visio. $uid : identifiant fixe du rendez-vous (finalyn_resa_uid), sinon celui du creneau.
 * Chaque invitation porte un numero de version plus grand que la precedente : renvoyee (lien de visio,
 * deplacement), elle met a jour le rendez-vous deja enregistre dans l'agenda du client (meme identifiant).
 */
function finalyn_build_ics($firstname, $lastname, $email, $date, $time, $duration, $organizer, $lang = 'fr', $avecNom = '', $meet = '', $uid = '') {
    try {
        $tz = new DateTimeZone('Europe/Zurich'); $utc = new DateTimeZone('UTC');
        $start = new DateTime($date . ' ' . $time . ':00', $tz);
        $end = (clone $start)->modify('+' . max(15, (int)$duration) . ' minutes');
        $start->setTimezone($utc); $end->setTimezone($utc);
        $startStr = $start->format('Ymd\THis\Z');
        $endStr   = $end->format('Ymd\THis\Z');
        $stampStr = (new DateTime('now', $utc))->format('Ymd\THis\Z');
    } catch (Throwable $e) { return ''; }
    $esc = function ($s) { return str_replace([',', ';', "\n"], ['\\,', '\\;', '\\n'], $s); };
    $min = max(15, (int)$duration);
    $meet = (string)$meet;
    if ($lang === 'en') {
        $sum  = 'Finalyn call (video) - ' . $firstname . ' ' . $lastname;
        $desc = $min . '-minute video call with ' . ($avecNom !== '' ? $avecNom . ' (Finalyn)' : 'Finalyn') . '. '
            . ($meet !== '' ? 'Join the call: ' . $meet : 'The joining link will be sent to you before the call.');
        $lieu = $meet !== '' ? $meet : 'Video call';
    } else {
        $sum  = 'Rendez-vous Finalyn (visio) - ' . $firstname . ' ' . $lastname;
        $desc = 'Rendez-vous de ' . $min . ' min en visioconférence avec ' . ($avecNom !== '' ? $avecNom . ' (Finalyn)' : 'Finalyn') . '. '
            . ($meet !== '' ? 'Rejoindre la visio : ' . $meet : 'Le lien de connexion vous sera envoyé avant le rendez-vous.');
        $lieu = $meet !== '' ? $meet : 'Visioconférence';
    }
    if ((string)$uid === '') $uid = finalyn_ics_uid($date, $time, $email);
    $org = filter_var($organizer, FILTER_VALIDATE_EMAIL) ? "ORGANIZER;CN=Finalyn:mailto:" . $organizer . "\r\n" : '';
    // version : les secondes depuis 2026, toujours plus grand que l'envoi precedent (meme deux changements dans la
    // meme minute ; et plus grand que les anciennes versions, comptees en minutes)
    $seq = max(1, time() - 1767225600);
    return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Finalyn//Audit//FR\r\nCALSCALE:GREGORIAN\r\nMETHOD:REQUEST\r\nBEGIN:VEVENT\r\n"
        . "UID:" . $uid . "\r\n"
        . "SEQUENCE:" . $seq . "\r\n"
        . "DTSTAMP:" . $stampStr . "\r\n"
        . "DTSTART:" . $startStr . "\r\n"
        . "DTEND:" . $endStr . "\r\n"
        . "SUMMARY:" . $esc($sum) . "\r\n"
        . "DESCRIPTION:" . $esc($desc) . "\r\n"
        . "LOCATION:" . $esc($lieu) . "\r\n"
        . ($meet !== '' ? "URL:" . $meet . "\r\n" : '')
        . $org
        . "ATTENDEE;CN=" . $esc($firstname . ' ' . $lastname) . ";RSVP=TRUE:mailto:" . $email . "\r\n"
        . "STATUS:CONFIRMED\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
}
