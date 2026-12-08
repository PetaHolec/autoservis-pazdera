<?php
/**
 * Formulář „Žádost o termín“ — Autoservis Pazdera
 * Odešle e-mail majiteli. Funguje na běžném hostingu s PHP a funkcí mail().
 * Odpověď: JSON (pro fetch z webu) nebo přesměrování zpět na /?odeslano=1#zadost
 */

const RECIPIENT = 'tom@autopazdera.cz';
const FROM      = 'web@autopazdera.cz';   // adresa na stejné doméně jako web (kvůli doručitelnosti)
const SUBJECT   = 'Žádost z webu';

date_default_timezone_set('Europe/Prague');
header('X-Content-Type-Options: nosniff');
$wantsJson = isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json');

function respond(bool $ok, string $error = '', int $code = 200): void {
    global $wantsJson;
    http_response_code($code);
    if ($wantsJson) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok, 'error' => $error], JSON_UNESCAPED_UNICODE);
    } else {
        header('Location: /' . ($ok ? '?odeslano=1' : '?chyba=1') . '#zadost', true, 303);
    }
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') respond(false, 'method', 405);

// past na roboty
if (!empty($_POST['web'])) respond(true);

$clean = static function (string $key, int $max = 500): string {
    $v = trim((string)($_POST[$key] ?? ''));
    $v = str_replace(["\r", "\0"], '', $v);
    return mb_substr($v, 0, $max);
};

$data = [
    'Jméno'   => $clean('jmeno', 120),
    'Telefon' => $clean('telefon', 40),
    'E-mail'  => $clean('email', 160),
    'Auto'    => $clean('vuz', 200),
    'Služba'  => $clean('sluzba', 80),
    'Termín'  => $clean('termin', 200),
    'Popis'   => $clean('zprava', 4000),
];

if ($data['Jméno'] === '' || strlen(preg_replace('/\D/', '', $data['Telefon'])) < 9) respond(false, 'invalid', 422);
if ($data['E-mail'] !== '' && !filter_var($data['E-mail'], FILTER_VALIDATE_EMAIL)) $data['E-mail'] = '';

// jednoduché omezení: max. 5 odeslání za 10 minut z jedné IP
$ip = $_SERVER['REMOTE_ADDR'] ?? 'x';
$lock = sys_get_temp_dir() . '/pazdera_' . md5($ip);
$hits = array_filter(explode(',', @file_get_contents($lock) ?: ''), fn($t) => $t && (time() - (int)$t) < 600);
if (count($hits) >= 5) respond(false, 'rate', 429);
$hits[] = time();
@file_put_contents($lock, implode(',', $hits));

$lines = [];
foreach ($data as $label => $value) if ($value !== '') $lines[] = $label . ': ' . str_replace("\n", "\n  ", $value);
$body = "Nová žádost z webu autopazdera.cz\n\n" . implode("\n", $lines) . "\n\n— odesláno " . date('j. n. Y H:i');

$headers = [
    'From: Web autoservisu <' . FROM . '>',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
    'X-Mailer: PHP',
];
if ($data['E-mail'] !== '') $headers[] = 'Reply-To: ' . $data['E-mail'];

$subject = '=?UTF-8?B?' . base64_encode(SUBJECT . ' — ' . $data['Jméno']) . '?=';
$sent = @mail(RECIPIENT, $subject, $body, implode("\r\n", $headers));

respond($sent, $sent ? '' : 'mail', $sent ? 200 : 500);
