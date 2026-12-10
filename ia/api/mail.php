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

/** Images du gabarit, jointes en ligne (cid:) : le logo et le bandeau des Alpes. */
function finalyn_mail_images($html) {
    $dir = __DIR__ . '/mail-img/';
    $out = [];
    foreach ([
        'finalyn-logo@finalyn.ch'  => ['logo-finalyn.png', 'image/png'],
        'finalyn-alpes@finalyn.ch' => ['alpes-eiger.jpg', 'image/jpeg'],
    ] as $cid => $f) {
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
 * $opts : 'lang' => 'fr'|'en', 'preheader' => apercu affiche dans la boite de reception.
 */
function finalyn_email_html($titre, $corpsHtml, $boutons = [], $opts = []) {
    $en = (($opts['lang'] ?? 'fr') === 'en');
    $police = "Inter,-apple-system,BlinkMacSystemFont,'Segoe UI',Helvetica,Arial,sans-serif";

    $h1 = is_array($titre)
        ? '<span style="color:#96969d;">' . htmlspecialchars($titre[0]) . '</span><br>' . htmlspecialchars($titre[1] ?? '')
        : htmlspecialchars($titre);
    $titreTexte = is_array($titre) ? implode(' ', $titre) : $titre;

    $btns = '';
    foreach ($boutons as $b) {
        if (empty($b['url']) || empty($b['label'])) continue;
        $url = htmlspecialchars($b['url']);
        $lab = htmlspecialchars($b['label']);
        $commun = 'display:inline-block;text-decoration:none;font-family:' . $police . ';font-weight:600;font-size:15px;'
            . 'line-height:20px;letter-spacing:-0.01em;border-radius:999px;margin:0 8px 10px 0;';
        if (!empty($b['primary'])) {
            // Pilule noire et sa pastille blanche, comme « Prendre un rendez-vous » sur le site
            $btns .= '<a href="' . $url . '" style="' . $commun . 'background:#0b0b0c;color:#ffffff;padding:5px 24px 5px 5px;">'
                . '<span style="display:inline-block;width:48px;height:38px;line-height:38px;border-radius:999px;background:#ffffff;'
                . 'color:#0b0b0c;text-align:center;font-size:17px;font-weight:500;margin-right:14px;vertical-align:middle;">&rarr;</span>'
                . '<span style="vertical-align:middle;color:#ffffff;">' . $lab . '</span></a>';
        } else {
            $btns .= '<a href="' . $url . '" style="' . $commun . 'background:#f4f4f5;color:#0b0b0c;padding:14px 24px;">' . $lab . '</a>';
        }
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
        . '<title>' . htmlspecialchars($titreTexte) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f4f4f5;-webkit-text-size-adjust:100%;">' . $pre
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f4f4f5;font-family:' . $police . ';">'
        . '<tr><td align="center" style="padding:28px 12px 4px;">'

        // Carte
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" '
        . 'style="max-width:560px;background:#ffffff;border-radius:28px;overflow:hidden;">'
        . '<tr><td style="padding:32px 36px 0;">'
        . '<img src="cid:finalyn-logo@finalyn.ch" width="96" height="27" alt="Finalyn" style="display:block;border:0;outline:none;width:96px;height:27px;">'
        . '</td></tr>'
        . '<tr><td style="padding:34px 36px 0;"><h1 style="margin:0;font-family:' . $police . ';font-size:30px;line-height:1.12;'
        . 'font-weight:500;letter-spacing:-0.03em;color:#0b0b0c;">' . $h1 . '</h1></td></tr>'
        . '<tr><td style="padding:18px 36px 0;font-family:' . $police . ';font-size:15px;line-height:1.65;color:#3f3f46;">' . $corpsHtml . '</td></tr>'
        . ($btns !== '' ? '<tr><td style="padding:14px 36px 0;">' . $btns . '</td></tr>' : '')
        . '<tr><td style="padding:24px 0 0;line-height:0;font-size:0;">'
        . '<img src="cid:finalyn-alpes@finalyn.ch" width="560" alt="" style="display:block;border:0;outline:none;width:100%;max-width:560px;'
        . 'height:auto;border-radius:0 0 28px 28px;">'
        . '</td></tr>'
        . '</table>'

        // Pied, sous la carte
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;">'
        . '<tr><td style="padding:22px 36px 28px;font-family:' . $police . ';font-size:13px;line-height:1.65;color:#96969d;">'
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

/**
 * E-mail dedie selon l'action sur une reservation (HTML + texte), en francais ou en anglais
 * selon la langue de la reservation.
 * $type : 'cancel_admin' (on annule), 'client_cancel' (le client annule), 'done' (audit fait).
 * $b : ligne bookings (tableau associatif).
 */
function finalyn_booking_notify($type, $b) {
    if (!is_array($b) || empty($b['email']) || !filter_var($b['email'], FILTER_VALIDATE_EMAIL)) return false;
    $cfg   = finalyn_config();
    $from  = $cfg['from_email'] ?? 'noreply@finalyn.com';
    $reply = finalyn_contact_email() ?: $from;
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
        if ($en) {
            // lien d'une personne : un rendez-vous, pas l'audit du premier appel
            $subj = $avec !== '' ? 'Thank you for our conversation · Finalyn' : 'Thank you for your audit · Finalyn';
            $titre = $avec !== '' ? ['Thank you', 'for our conversation.'] : ['Thank you', 'for your audit.'];
            $text = 'Hello ' . $first . ",\n\nThank you for this conversation, it was a pleasure.\n\n"
                . "If a question comes up or you would like to move forward, just write to us, we are here to help.\n\n"
                . 'And to explore another topic, book a new slot whenever you like: ' . $rebook . $sign;
            $par = finalyn_email_p('Hello ' . $f . ',')
                . finalyn_email_p('Thank you for this conversation, it was a pleasure.')
                . finalyn_email_p('If a question comes up or you would like to move forward, just reply to this e-mail, we are here to help. And to explore another topic:', true);
        } else {
            $subj = $avec !== '' ? 'Merci pour cet échange · Finalyn' : 'Merci pour votre audit · Finalyn';
            $titre = $avec !== '' ? ['Merci pour', 'cet échange.'] : ['Merci pour', 'votre audit.'];
            $text = 'Bonjour ' . $first . ",\n\nMerci pour cet échange, c'était un plaisir.\n\n"
                . "Si une question vous vient ou si vous souhaitez avancer, écrivez-nous simplement, on reste à votre disposition.\n\n"
                . 'Et pour approfondir un autre sujet, reprenez un créneau quand vous voulez : ' . $rebook . $sign;
            $par = finalyn_email_p('Bonjour ' . $f . ',')
                . finalyn_email_p('Merci pour cet échange, c\'était un plaisir.')
                . finalyn_email_p('Si une question vous vient ou si vous souhaitez avancer, répondez simplement à cet e-mail, on reste à votre disposition. Et pour approfondir un autre sujet :', true);
        }
    } else {
        return false;
    }
    $htmlMail = finalyn_email_html($titre, $par, $btns, ['lang' => $lang, 'preheader' => $quand]);
    return finalyn_send_mail($b['email'], $subj, $text, $from, $reply, null, $htmlMail);
}

/** Genere l'invitation .ics (METHOD:REQUEST) pour un rendez-vous. Compatible Apple, Outlook, Google, etc. */
function finalyn_build_ics($firstname, $lastname, $email, $date, $time, $duration, $organizer, $lang = 'fr', $avecNom = '') {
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
    if ($lang === 'en') {
        $sum  = 'Finalyn call (video) - ' . $firstname . ' ' . $lastname;
        $desc = $min . '-minute video call with ' . ($avecNom !== '' ? $avecNom . ' (Finalyn)' : 'Finalyn') . '. The joining link will be sent to you before the call.';
        $lieu = 'Video call';
    } else {
        $sum  = 'Rendez-vous Finalyn (visio) - ' . $firstname . ' ' . $lastname;
        $desc = 'Rendez-vous de ' . $min . ' min en visioconférence avec ' . ($avecNom !== '' ? $avecNom . ' (Finalyn)' : 'Finalyn') . '. Le lien de connexion vous sera envoyé avant le rendez-vous.';
        $lieu = 'Visioconférence';
    }
    $uid = 'audit-' . $date . '-' . str_replace(':', '', $time) . '-' . substr(md5($email), 0, 8) . '@finalyn.com';
    $org = filter_var($organizer, FILTER_VALIDATE_EMAIL) ? "ORGANIZER;CN=Finalyn:mailto:" . $organizer . "\r\n" : '';
    return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Finalyn//Audit//FR\r\nCALSCALE:GREGORIAN\r\nMETHOD:REQUEST\r\nBEGIN:VEVENT\r\n"
        . "UID:" . $uid . "\r\n"
        . "DTSTAMP:" . $stampStr . "\r\n"
        . "DTSTART:" . $startStr . "\r\n"
        . "DTEND:" . $endStr . "\r\n"
        . "SUMMARY:" . $esc($sum) . "\r\n"
        . "DESCRIPTION:" . $esc($desc) . "\r\n"
        . "LOCATION:" . $esc($lieu) . "\r\n"
        . $org
        . "ATTENDEE;CN=" . $esc($firstname . ' ' . $lastname) . ";RSVP=TRUE:mailto:" . $email . "\r\n"
        . "STATUS:CONFIRMED\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
}
