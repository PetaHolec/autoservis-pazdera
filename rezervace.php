<?php
/**
 * Rezervace termínu — Autoservis Pazdera
 *
 *  POST (bez r)            nová rezervace z formuláře na webu → e-mail majiteli (Přijmout / Odmítnout / Navrhnout jiný termín)
 *  GET  ?a=taken           obsazené termíny (JSON) pro kalendář na webu
 *  GET  ?r=ID&t=KLÍČ       stránka rezervace pro majitele nebo zákazníka (podle klíče)
 *  POST ?r=ID&t=KLÍČ op=…  accept | decline | propose (datum, cas)
 *  GET  ?a=ics&r=ID&t=KLÍČ událost do kalendáře (.ics)
 *
 * Přijmout / Odmítnout v e-mailu funguje na jedno kliknutí; stránka s kalendářem se otevře jen u Navrhnout jiný termín.
 * Kdo je na tahu (awaiting), může přijmout, odmítnout nebo navrhnout jiný termín.
 * Kdo navrhne termín, je jím vázaný; druhá strana dostane e-mail se stejnými třemi možnostmi.
 * Data: složka rezervace-data/ (nemazat při nahrávání nové verze webu).
 */

date_default_timezone_set('Europe/Prague');
header('X-Content-Type-Options: nosniff');

$CFG = json_decode(file_get_contents(__DIR__ . '/rezervace-config.json'), true);
const SLOT_MIN = 60;        // délka jednoho termínu v minutách
const HORIZON_DAYS = 42;    // jak daleko dopředu jde rezervovat
const DATA_DIR = __DIR__ . '/rezervace-data';
define('OWNER', $CFG['email']);
define('FROM', 'web@' . preg_replace('/^www\./', '', parse_url($CFG['url'], PHP_URL_HOST)));

/* ── pomocné ─────────────────────────────────────────────── */
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function json_out($a, $code = 200) { http_response_code($code); header('Content-Type: application/json; charset=utf-8'); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }
function base_url() {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir . '/';
}
function clean($v, $max = 500) { $v = trim(str_replace(["\r", "\0"], '', (string)$v)); return mb_substr($v, 0, $max); }

function store_init() {
    if (!is_dir(DATA_DIR)) { mkdir(DATA_DIR, 0750, true); }
    if (!file_exists(DATA_DIR . '/.htaccess')) file_put_contents(DATA_DIR . '/.htaccess', "Require all denied\nDeny from all\n");
    if (!file_exists(DATA_DIR . '/index.html')) file_put_contents(DATA_DIR . '/index.html', '');
}
function load($id) {
    if (!preg_match('/^[a-f0-9]{16}$/', $id)) return null;
    $f = DATA_DIR . "/$id.json";
    return is_file($f) ? json_decode(file_get_contents($f), true) : null;
}
function save($b) { file_put_contents(DATA_DIR . "/{$b['id']}.json", json_encode($b, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX); }
// Ochrana osobních údajů: rezervace se mažou rok po termínu (viz stránka Ochrana osobních údajů).
const KEEP_DAYS = 365;
function purge_old() {
    $limit = date('Y-m-d', strtotime('-' . KEEP_DAYS . ' days'));
    foreach (glob(DATA_DIR . '/*.json') ?: [] as $f) {
        $b = json_decode(file_get_contents($f), true);
        $d = substr($b['slot'] ?? '', 0, 10);
        if (($d && $d < $limit) || (!$d && filemtime($f) < time() - KEEP_DAYS * 86400)) @unlink($f);
    }
}
function all_bookings() { $o = []; foreach (glob(DATA_DIR . '/*.json') ?: [] as $f) { $b = json_decode(file_get_contents($f), true); if ($b) $o[] = $b; } return $o; }

/* ── termíny ─────────────────────────────────────────────── */
function day_slots($date) {
    global $CFG;
    $dow = (int)date('N', strtotime($date));
    $out = [];
    foreach ($CFG['hours'][$dow] ?? [] as $range) {
        [$a, $b] = explode('-', $range);
        $t = strtotime("$date $a"); $end = strtotime("$date $b");
        while ($t + SLOT_MIN * 60 <= $end) { $out[] = date('H:i', $t); $t += SLOT_MIN * 60; }
    }
    return $out;
}
function taken($exceptId = '') {
    $t = [];
    foreach (all_bookings() as $b) if ($b['id'] !== $exceptId && in_array($b['status'], ['pending', 'confirmed'], true) && strtotime($b['slot']) > time()) $t[] = $b['slot'];
    return $t;
}
function slot_ok($date, $time, $exceptId = '') {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $time)) return false;
    $ts = strtotime("$date $time");
    $first = strtotime('tomorrow'); $last = strtotime('+' . HORIZON_DAYS . ' days');
    if (!$ts || $ts < $first || $ts > $last) return false;
    if (!in_array($time, day_slots($date), true)) return false;
    return !in_array("$date $time", taken($exceptId), true);
}
function slot_text($slot) {
    $dny = ['', 'pondělí', 'úterý', 'středa', 'čtvrtek', 'pátek', 'sobota', 'neděle'];
    $ts = strtotime($slot);
    return $dny[(int)date('N', $ts)] . ' ' . date('j. n. Y', $ts) . ' v ' . date('G:i', $ts);
}

/* ── kalendář ────────────────────────────────────────────── */
function gcal_url($b) {
    global $CFG;
    $s = strtotime($b['slot']); $e = $s + SLOT_MIN * 60;
    $q = http_build_query([
        'action' => 'TEMPLATE', 'text' => 'Autoservis Pazdera: ' . ($b['sluzba'] ?: 'termín'),
        'dates' => date('Ymd\THis', $s) . '/' . date('Ymd\THis', $e), 'ctz' => 'Europe/Prague',
        'location' => "{$CFG['name']}, {$CFG['street']}, {$CFG['zip']} {$CFG['city']}",
        'details' => trim("Zákazník: {$b['jmeno']}, tel. {$b['telefon']}\nAuto: {$b['vuz']}\n{$b['zprava']}"),
    ]);
    return "https://calendar.google.com/calendar/render?$q";
}
function ics($b) {
    global $CFG;
    $s = strtotime($b['slot']); $e = $s + SLOT_MIN * 60;
    $esc = fn($t) => str_replace(["\\", ";", ",", "\n"], ["\\\\", "\\;", "\\,", "\\n"], $t);
    return implode("\r\n", [
        'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Autoservis Pazdera//Rezervace//CS', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
        'BEGIN:VEVENT', "UID:{$b['id']}@" . parse_url($CFG['url'], PHP_URL_HOST), 'DTSTAMP:' . gmdate('Ymd\THis\Z'),
        'DTSTART:' . gmdate('Ymd\THis\Z', $s), 'DTEND:' . gmdate('Ymd\THis\Z', $e),
        'SUMMARY:' . $esc('Autoservis Pazdera: ' . ($b['sluzba'] ?: 'termín')),
        'LOCATION:' . $esc("{$CFG['name']}, {$CFG['street']}, {$CFG['zip']} {$CFG['city']}"),
        'DESCRIPTION:' . $esc("Zákazník: {$b['jmeno']}, tel. {$b['telefon']}\nAuto: {$b['vuz']}\n{$b['zprava']}"),
        'END:VEVENT', 'END:VCALENDAR', '',
    ]);
}

/* ── e-maily ─────────────────────────────────────────────── */
function send_mail($to, $subject, $intro, $b, $buttons = [], $outro = '') {
    global $CFG;
    $rows = [['Termín', slot_text($b['slot'])], ['Jméno', $b['jmeno']], ['Telefon', $b['telefon']], ['E-mail', $b['email']], ['Auto', $b['vuz']], ['Služba', $b['sluzba']], ['Co je potřeba', $b['zprava']]];
    $txt = "$intro\n\n";
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;color:#15202b;max-width:560px;margin:0 auto;padding:24px">'
        . '<p style="font-size:13px;font-weight:bold;letter-spacing:.06em;color:#1565c0;margin:0 0 16px">' . h($CFG['brand']) . '</p>'
        . '<p style="font-size:16px;line-height:1.5;margin:0 0 18px">' . nl2br(h($intro)) . '</p>'
        . '<table style="width:100%;border-collapse:collapse;font-size:15px;margin:0 0 22px">';
    foreach ($rows as [$l, $v]) {
        if ($v === '' || $v === null) continue;
        $txt .= "$l: $v\n";
        $html .= '<tr><td style="padding:7px 12px 7px 0;color:#56626f;vertical-align:top;white-space:nowrap">' . h($l) . '</td><td style="padding:7px 0;' . ($l === 'Termín' ? 'font-weight:bold' : '') . '">' . nl2br(h($v)) . '</td></tr>';
    }
    $html .= '</table>';
    if ($buttons) {
        // Tlačítka jako tabulky s bgcolor – Gmail a Outlook jinak zahazují pozadí odkazu.
        $html .= '<div style="margin:0 0 12px">';
        foreach ($buttons as [$label, $url, $color]) {
            $txt .= "\n$label: $url";
            $html .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="left" style="margin:0 8px 10px 0;border-collapse:separate"><tr>'
                . '<td bgcolor="' . $color . '" style="background-color:' . $color . ';border-radius:8px">'
                . '<a href="' . h($url) . '" style="display:block;padding:12px 18px;border:1px solid ' . $color . ';border-radius:8px;background-color:' . $color . ';color:#ffffff;font-family:Arial,Helvetica,sans-serif;font-weight:bold;font-size:15px;line-height:18px;text-decoration:none">'
                . '<span style="color:#ffffff">' . h($label) . '</span></a></td></tr></table>';
        }
        $html .= '<div style="clear:both;font-size:0;line-height:0">&nbsp;</div></div>';
        $txt .= "\n";
    }
    if ($outro) { $txt .= "\n$outro\n"; $html .= '<p style="font-size:15px;line-height:1.5;margin:0 0 18px">' . nl2br(h($outro)) . '</p>'; }
    $sig = "{$CFG['name']}\n{$CFG['street']}, {$CFG['zip']} {$CFG['city']}\nTel. {$CFG['phone']}";
    $txt .= "\n--\n$sig\n";
    $html .= '<p style="font-size:13px;color:#56626f;border-top:1px solid #e1e6eb;padding-top:14px;margin:8px 0 0">' . nl2br(h($sig)) . '</p></div>';

    $bd = 'b' . bin2hex(random_bytes(8));
    $headers = ['MIME-Version: 1.0', "Content-Type: multipart/alternative; boundary=\"$bd\"", 'From: ' . mb_encode_mimeheader($CFG['short'], 'UTF-8') . ' <' . FROM . '>', 'Reply-To: ' . ($to === OWNER ? ($b['email'] ?: OWNER) : OWNER)];
    $body = "--$bd\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($txt))
          . "--$bd\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "--$bd--";
    return @mail($to, mb_encode_mimeheader($subject, 'UTF-8'), $body, implode("\r\n", $headers));
}
function link_for($b, $role, $do = '') { $t = $role === 'owner' ? $b['tOwner'] : $b['tCustomer']; return base_url() . 'rezervace.php?r=' . $b['id'] . '&t=' . $t . ($do ? "&do=$do" : ''); }
function action_buttons($b, $role) {
    return [['Přijmout', link_for($b, $role, 'accept'), '#1d8a4a'], ['Odmítnout', link_for($b, $role, 'decline'), '#b3261e'], ['Navrhnout jiný termín', link_for($b, $role, 'propose'), '#1565c0']];
}
function to_of($b, $role) { return $role === 'owner' ? OWNER : $b['email']; }
function other($role) { return $role === 'owner' ? 'customer' : 'owner'; }

function mail_confirmed($b) {
    foreach (['owner', 'customer'] as $role) {
        $intro = $role === 'owner' ? "Termín je potvrzený. {$b['jmeno']} přijede " . slot_text($b['slot']) . '.' : 'Váš termín v autoservisu je potvrzený. Těším se na vás ' . slot_text($b['slot']) . '.';
        send_mail(to_of($b, $role), 'Potvrzený termín: ' . slot_text($b['slot']), $intro, $b,
            [['Přidat do Google Kalendáře', gcal_url($b), '#1565c0'], ['Stáhnout do kalendáře (.ics)', base_url() . "rezervace.php?a=ics&r={$b['id']}&t=" . ($role === 'owner' ? $b['tOwner'] : $b['tCustomer']), '#15202b']],
            $role === 'customer' ? 'Kdyby se něco změnilo, zavolejte prosím.' : '');
    }
}

/* ── stránka ─────────────────────────────────────────────── */
function page($title, $inner) {
    global $CFG;
    $v = h($CFG['assetVer']);
    $cfg = json_encode(['hours' => $CFG['hours'], 'phone' => $CFG['phone'], 'phoneIntl' => $CFG['phoneIntl'], 'email' => $CFG['email']], JSON_UNESCAPED_UNICODE);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex');
    echo '<!doctype html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
        . '<title>' . h($title) . ' | ' . h($CFG['short']) . '</title>'
        . ''
        . '<link rel="stylesheet" href="assets/site.css?v=' . $v . '"><link rel="icon" href="assets/favicon.png"><script>window.PAZDERA=' . $cfg . '</script></head><body class="rzp">'
        . '<header class="rzp__top"><div class="wrap"><a href="./" class="rzp__logo"><img src="assets/logo.png" alt="" width="44" height="44"><span>' . h($CFG['brand']) . '</span></a><a class="btn btn--blue" href="tel:' . h($CFG['phoneIntl']) . '">' . h($CFG['phone']) . '</a></div></header>'
        . '<main class="rzp__main"><div class="wrap"><div class="rzp__card">' . $inner . '</div></div></main>'
        . '<script src="assets/site.js?v=' . $v . '" defer></script></body></html>';
    exit;
}
function summary($b) {
    $o = '<dl class="rzp__dl"><dt>Termín</dt><dd><strong>' . h(slot_text($b['slot'])) . '</strong></dd>';
    foreach ([['Jméno', 'jmeno'], ['Telefon', 'telefon'], ['E-mail', 'email'], ['Auto', 'vuz'], ['Služba', 'sluzba'], ['Co je potřeba', 'zprava']] as [$l, $k]) if (($b[$k] ?? '') !== '') $o .= '<dt>' . h($l) . '</dt><dd>' . nl2br(h($b[$k])) . '</dd>';
    return $o . '</dl>';
}
function picker_html() {
    global $CFG;
    return '<fieldset class="pick" data-pick data-slot="' . SLOT_MIN . '" data-horizon="' . HORIZON_DAYS . '" data-taken-url="rezervace.php?a=taken"><legend>Vyberte nový termín</legend><div class="pick__cal" data-pick-cal></div><div class="pick__slots" data-pick-slots></div><p class="pick__sel" data-pick-sel aria-live="polite"></p><input type="hidden" name="datum" required><input type="hidden" name="cas" required></fieldset>';
}

/* ── směrování ───────────────────────────────────────────── */
store_init(); purge_old();
$a = $_GET['a'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($a === 'taken') json_out(['taken' => taken()]);

$id = $_GET['r'] ?? ''; $tok = $_GET['t'] ?? '';
if ($id !== '') {
    $b = load($id);
    $role = $b ? (hash_equals($b['tOwner'], $tok) ? 'owner' : (hash_equals($b['tCustomer'], $tok) ? 'customer' : '')) : '';
    if (!$b || !$role) { http_response_code(404); page('Rezervace nenalezena', '<h1>Rezervace nenalezena</h1><p>Odkaz je neplatný nebo neúplný. Zavolejte prosím.</p>'); }

    if ($a === 'ics') { header('Content-Type: text/calendar; charset=utf-8'); header('Content-Disposition: attachment; filename="autoservis-pazdera.ics"'); echo ics($b); exit; }

    $myTurn = $b['status'] === 'pending' && $b['awaiting'] === $role;
    $self = 'rezervace.php?r=' . h($b['id']) . '&amp;t=' . h($tok);

    if ($method === 'POST' && $myTurn) {
        $op = $_POST['op'] ?? '';
        if ($op === 'accept') {
            $b['status'] = 'confirmed'; $b['log'][] = [date('c'), $role, 'accept']; save($b); mail_confirmed($b);
            page('Termín potvrzen', '<h1>Termín je potvrzený</h1>' . summary($b) . '<p>Potvrzení s možností přidat událost do kalendáře přišlo e-mailem ' . ($role === 'owner' ? 'vám i zákazníkovi' : 'vám i autoservisu') . '.</p><p class="rzp__btns"><a class="btn btn--blue" href="' . h(gcal_url($b)) . '" target="_blank" rel="noopener">Přidat do Google Kalendáře</a><a class="btn btn--line" href="' . $self . '&amp;a=ics">Stáhnout .ics</a></p>');
        }
        if ($op === 'decline') {
            $b['status'] = 'declined'; $b['log'][] = [date('c'), $role, 'decline']; save($b);
            if ($role === 'owner') send_mail($b['email'], 'Termín nemůžeme uskutečnit', 'Omlouváme se, ale termín ' . slot_text($b['slot']) . " nejsme schopni uskutečnit.\nZkuste prosím vybrat jiný termín na webu, nebo zavolejte a domluvíme se.", $b, [['Vybrat jiný termín', base_url() . '#zadost', '#1565c0']]);
            else send_mail(OWNER, 'Zákazník termín odmítl', "{$b['jmeno']} odmítl(a) termín " . slot_text($b['slot']) . '.', $b);
            page('Termín odmítnut', '<h1>Termín je odmítnutý</h1><p>' . ($role === 'owner' ? 'Zákazníkovi odešel e-mail s omluvou.' : 'Dali jsme vědět autoservisu. Když budete chtít jiný termín, zavolejte nebo vyberte nový na webu.') . '</p>');
        }
        if ($op === 'propose') {
            $d = $_POST['datum'] ?? ''; $c = $_POST['cas'] ?? '';
            if (!slot_ok($d, $c, $b['id'])) page('Termín není volný', '<h1>Tento termín už není volný</h1><p>Vyberte prosím jiný.</p><p><a class="btn btn--blue" href="' . $self . '&amp;do=propose">Zpět na výběr termínu</a></p>');
            $b['slot'] = "$d $c"; $b['awaiting'] = other($role); $b['log'][] = [date('c'), $role, 'propose', $b['slot']]; save($b);
            $note = clean($_POST['poznamka'] ?? '', 500);
            if ($role === 'owner') send_mail($b['email'], 'Návrh jiného termínu: ' . slot_text($b['slot']), "Původní termín nemůžu, navrhuju jiný: " . slot_text($b['slot']) . ($note ? "\n\n$note" : '') . "\n\nVyberte prosím, jestli vám vyhovuje.", $b, action_buttons($b, 'customer'));
            else send_mail(OWNER, 'Zákazník navrhuje jiný termín: ' . slot_text($b['slot']), "{$b['jmeno']} navrhuje jiný termín: " . slot_text($b['slot']) . ($note ? "\n\n$note" : ''), $b, action_buttons($b, 'owner'));
            page('Termín navržen', '<h1>Nový termín je odeslaný</h1>' . summary($b) . '<p>' . ($role === 'owner' ? 'Zákazník dostal e-mail a může termín přijmout, odmítnout nebo navrhnout jiný.' : 'Autoservis dostal e-mail a termín potvrdí, odmítne nebo navrhne jiný.') . ' Tímto termínem jste vázaní, dokud druhá strana neodpoví.</p>');
        }
    }

    if (!$myTurn) {
        $st = ['confirmed' => 'Termín je potvrzený.', 'declined' => 'Rezervace byla odmítnutá.', 'pending' => 'Čeká se na odpověď ' . ($b['awaiting'] === 'owner' ? 'autoservisu' : 'zákazníka') . '.'][$b['status']] ?? '';
        $cal = $b['status'] === 'confirmed' ? '<p class="rzp__btns"><a class="btn btn--blue" href="' . h(gcal_url($b)) . '" target="_blank" rel="noopener">Přidat do Google Kalendáře</a><a class="btn btn--line" href="' . $self . '&amp;a=ics">Stáhnout .ics</a></p>' : '';
        page('Rezervace', '<h1>Rezervace</h1><p class="rzp__state">' . h($st) . '</p>' . summary($b) . $cal);
    }

    $do = $_GET['do'] ?? '';
    $form = fn($op, $label, $cls, $extra = '') => '<form method="post" action="' . $self . '" class="rzp__form">' . $extra . '<input type="hidden" name="op" value="' . $op . '"><button class="btn ' . $cls . '" type="submit">' . $label . '</button></form>';
    // Přijmout / Odmítnout z e-mailu: provede se hned po otevření odkazu (formulář se odešle sám).
    // Kontroly odkazů v poště JavaScript nespouštějí, takže termín omylem nepřijmou.
    if ($do === 'accept' || $do === 'decline') {
        page($do === 'accept' ? 'Přijímám termín' : 'Odmítám termín', '<h1>' . ($do === 'accept' ? 'Přijímám termín…' : 'Odmítám termín…') . '</h1>'
            . '<form method="post" action="' . $self . '" id="auto"><input type="hidden" name="op" value="' . $do . '"><noscript><button class="btn btn--blue" type="submit">Dokončit</button></noscript></form>'
            . '<script>document.getElementById("auto").submit()</script>');
    }
    if ($do === 'propose') {
        page('Navrhnout jiný termín', '<h1>Navrhnout jiný termín</h1><p class="rzp__muted">Původní termín: ' . h(slot_text($b['slot'])) . '</p>'
            . '<form method="post" action="' . $self . '" class="rzp__form rzp__form--pick" data-pick-form>' . picker_html()
            . '<div class="field field--full"><label for="r-pozn">Poznámka <small>nepovinné</small></label><textarea id="r-pozn" name="poznamka" rows="3"></textarea></div>'
            . '<input type="hidden" name="op" value="propose"><p class="form__err" data-form-err role="alert" hidden></p><button class="btn btn--blue btn--big" type="submit">Potvrdit nový termín</button></form>'
            . '<p class="rzp__muted">Potvrzením se k novému termínu zavazujete. Druhá strana ho může přijmout, odmítnout nebo navrhnout jiný.</p>');
    }
    $head = $role === 'owner' ? ($b['log'] && end($b['log'])[2] === 'propose' ? 'Zákazník navrhuje jiný termín' : 'Nová rezervace') : 'Autoservis navrhuje jiný termín';
    page($head, '<h1>' . h($head) . '</h1>' . summary($b)
        . '<div class="rzp__btns">' . $form('accept', 'Přijmout', 'btn--ok') . $form('decline', 'Odmítnout', 'btn--no')
        . '<a class="btn btn--line" href="' . $self . '&amp;do=propose">Navrhnout jiný termín</a></div>'
);
}

/* ── nová rezervace z webu ───────────────────────────────── */
$wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
$fail = function ($err, $code = 400) use ($wantsJson) { if ($wantsJson) json_out(['ok' => false, 'error' => $err], $code); header('Location: ./?chyba=1#zadost', true, 303); exit; };
if ($method !== 'POST') $fail('method', 405);
if (!empty($_POST['web'])) json_out(['ok' => true]); // past na roboty

$b = [
    'jmeno' => clean($_POST['jmeno'] ?? '', 120), 'telefon' => clean($_POST['telefon'] ?? '', 40), 'email' => clean($_POST['email'] ?? '', 160),
    'vuz' => clean($_POST['vuz'] ?? '', 160), 'sluzba' => clean($_POST['sluzba'] ?? '', 120), 'zprava' => clean($_POST['zprava'] ?? '', 3000),
];
$d = $_POST['datum'] ?? ''; $c = $_POST['cas'] ?? '';
if ($b['jmeno'] === '' || strlen(preg_replace('/\D/', '', $b['telefon'])) < 9) $fail('fields');
if (!filter_var($b['email'], FILTER_VALIDATE_EMAIL)) $fail('email');
if (!slot_ok($d, $c)) $fail('slot', 409);

$b += ['id' => bin2hex(random_bytes(8)), 'tOwner' => bin2hex(random_bytes(16)), 'tCustomer' => bin2hex(random_bytes(16)),
       'slot' => "$d $c", 'status' => 'pending', 'awaiting' => 'owner', 'created' => date('c'), 'log' => [[date('c'), 'customer', 'create', "$d $c"]]];
save($b);
$ok = send_mail(OWNER, 'Nová rezervace: ' . slot_text($b['slot']), "Nová rezervace z webu na " . slot_text($b['slot']) . '.', $b, action_buttons($b, 'owner'));
send_mail($b['email'], 'Rezervace přijata: ' . slot_text($b['slot']), 'Děkujeme, rezervaci jsme přijali. Termín vám potvrdíme e-mailem, případně navrhneme jiný.', $b);
if (!$ok) $fail('mail', 500);
if ($wantsJson) json_out(['ok' => true, 'slot' => slot_text($b['slot'])]);
header('Location: ./?odeslano=1#zadost', true, 303);
