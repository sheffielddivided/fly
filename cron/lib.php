<?php
// Felles hjelpefunksjoner for cron-skriptene (PHP-varianten av scripts/*.js).
//
// Skriptene skal gi nøyaktig samme filer som Node-versjonene, så heli.html
// kan lese dem uendret. Derfor etterligner js_json() JavaScripts
// JSON.stringify (tallformat, innrykk, escaping) og js_round() Math.round.
//
// Krever PHP 8.0+ med curl- og mbstring-utvidelsene (standard i Plesk).

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    // Skal bare kjøres av cron, eller av webcron.php etter at nøkkelen er sjekket.
    if (!defined('WEBCRON')) {
        http_response_code(404);
        exit;
    }
    // Uten kommandolinje: logg og advarsler går til svaret.
    defined('STDOUT') || define('STDOUT', fopen('php://output', 'w'));
    defined('STDERR') || define('STDERR', fopen('php://output', 'w'));
}

ini_set('serialize_precision', '-1');
ini_set('memory_limit', '1024M');
set_time_limit(0);
date_default_timezone_set('UTC');

/** Rotmappa til nettstedet (mappa over cron/). */
function site_root(): string
{
    return dirname(__DIR__);
}

/**
 * Arkivmappa et skript skriver til: arkiv/<navn>/, som ikke finnes i Git, så
 * en utrulling fra GitHub aldri overskriver den. Første gang fylles den med
 * kopier av arkivet i repoet (data/<navn>/). Overstyres med miljøvariabelen
 * <NAVN>_DATA_DIR (brukes ved testing).
 */
function archive_dir(string $name): string
{
    $env = getenv(strtoupper($name) . '_DATA_DIR');
    if ($env) {
        return rtrim($env, '/');
    }
    $dir = site_root() . "/arkiv/$name";
    if (!is_dir($dir)) {
        if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Klarte ikke å lage $dir");
        }
        $src = site_root() . "/data/$name";
        foreach (glob("$src/*.json") ?: [] as $f) {
            copy($f, $dir . '/' . basename($f));
        }
        logline("Opprettet $dir fra $src");
    }
    return $dir;
}

/** Helikopterarkivet (arkiv/heli/). */
function heli_dir(): string
{
    return archive_dir('heli');
}

/** Kildefiler som vedlikeholdes i Git (destinasjonstabell, operatøroverstyring). */
function heli_src_dir(): string
{
    $env = getenv('HELI_DATA_DIR');
    return $env ? rtrim($env, '/') : site_root() . '/data/heli';
}

/**
 * Som String.prototype.localeCompare i Node (ICU): bruker intl-utvidelsens
 * Collator når den finnes, ellers vanlig strcmp.
 */
function locale_compare(string $a, string $b): int
{
    static $coll = null;
    if ($coll === null) {
        $coll = class_exists('Collator') ? new Collator('en_US') : false;
    }
    $r = $coll ? $coll->compare($a, $b) : strcmp($a, $b);
    return $r <=> 0;
}

function logline(string $msg): void
{
    fwrite(STDOUT, $msg . "\n");
}

function warn(string $msg): void
{
    fwrite(STDERR, $msg . "\n");
}

/**
 * HTTP GET (eller POST med JSON-body) med nye forsøk.
 * Kaster RuntimeException når alle forsøk feiler.
 */
function http_get(string $url, array $opt = []): string
{
    $retries = $opt['retries'] ?? 3;
    $timeout = $opt['timeout'] ?? 180;
    $body = $opt['body'] ?? null;
    $ua = $opt['ua'] ?? 'heli-regularitet/1.0';
    $extra = $opt['headers'] ?? [];
    $backoff = $opt['backoff'] ?? 5;
    // Mozillas rotsertifikater (cron/cacert.pem) brukes når serverens egne ikke
    // kan leses – typisk når Plesk kjører cron i chroot uten /etc/pki.
    static $bundled = false;
    $last = '';
    for ($i = 0; $i < $retries; $i++) {
        $ch = curl_init($url);
        if ($bundled) {
            curl_setopt($ch, CURLOPT_CAINFO, __DIR__ . '/cacert.pem');
            curl_setopt($ch, CURLOPT_CAPATH, __DIR__);
        }
        $headers = array_merge(['User-Agent: ' . $ua], $extra);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_ENCODING => '',
        ]);
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $res = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        $errno = curl_errno($ch);
        curl_close($ch);
        if ($errno === 77 && !$bundled && is_readable(__DIR__ . '/cacert.pem')) {
            // CURLE_SSL_CACERT_BADFILE: prøv på nytt med medfølgende sertifikater.
            $bundled = true;
            $i--;
            continue;
        }
        if ($res !== false && $code >= 200 && $code < 300) {
            return $res;
        }
        if ($res !== false && in_array($code, $opt['empty_on'] ?? [], true)) {
            // Statuskoder som betyr «ingen data» for dette API-et (Frost: 404).
            return '';
        }
        $last = $res === false ? $err : "HTTP $code";
        sleep($backoff * ($i + 1));
    }
    throw new RuntimeException("$url: $last");
}

/** Valgfri kilde: en feil gir en advarsel, ikke en stoppet jobb. */
function optional(string $label, callable $fn)
{
    try {
        return $fn();
    } catch (Throwable $e) {
        warn("! $label utilgjengelig: " . $e->getMessage());
        return null;
    }
}

/** Som JSON.parse: objekter blir assosiative arrayer. */
function json_parse(string $text)
{
    return json_decode($text, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
}

/** Math.round fra JavaScript: halve runder alltid opp (mot +∞). */
function js_round(float $x): float
{
    return floor($x + 0.5);
}

/** Tall slik JSON.stringify skriver dem (5 og ikke 5.0, 1e-7 og ikke 1.0e-7). */
function js_num($v): string
{
    if (is_int($v)) {
        return (string) $v;
    }
    if (is_nan($v) || is_infinite($v)) {
        return 'null';
    }
    if ($v == 0.0) {
        return '0';
    }
    if (floor($v) == $v && abs($v) < 1e21) {
        return sprintf('%.0f', $v);
    }
    $s = json_encode($v);
    if (stripos($s, 'e') !== false) {
        [$m, $e] = preg_split('/e/i', $s);
        $m = preg_replace('/\.0$/', '', $m);
        $e = (int) $e;
        $s = $m . 'e' . ($e > 0 ? '+' : '') . $e;
    }
    return $s;
}

/** Streng slik JSON.stringify skriver den (æøå og / uten escaping). */
function js_str(string $s): string
{
    return json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE);
}

/**
 * Som JSON.stringify(v, null, indent). Lister (0..n-1) blir JSON-lister,
 * andre arrayer objekter. Tom array blir [].
 */
function js_json($v, int $indent = 0, string $pad = ''): string
{
    if ($v === null) {
        return 'null';
    }
    if (is_bool($v)) {
        return $v ? 'true' : 'false';
    }
    if (is_int($v) || is_float($v)) {
        return js_num($v);
    }
    if (is_string($v)) {
        return js_str($v);
    }
    if (is_object($v)) {
        $v = (array) $v;
        $isList = false;
    } else {
        $isList = array_is_list($v);
    }
    if (!$v) {
        return $isList ? '[]' : '{}';
    }
    $inner = $pad . str_repeat(' ', $indent);
    $parts = [];
    foreach ($v as $k => $x) {
        $val = js_json($x, $indent, $inner);
        $parts[] = $isList ? $val : js_str((string) $k) . ($indent ? ': ' : ':') . $val;
    }
    if (!$indent) {
        return ($isList ? '[' : '{') . implode(',', $parts) . ($isList ? ']' : '}');
    }
    return ($isList ? '[' : '{') . "\n" . $inner . implode(",\n" . $inner, $parts) . "\n" . $pad . ($isList ? ']' : '}');
}

/** new Date().toISOString(): 2026-12-15T06:15:42.123Z */
function iso_now(?float $t = null): string
{
    $t = $t ?? microtime(true);
    $sec = (int) floor($t);
    $ms = (int) floor(($t - $sec) * 1000);
    return gmdate('Y-m-d\TH:i:s', $sec) . sprintf('.%03dZ', $ms);
}

/** Date.parse for ISO-tider; uten tidssone tolkes som UTC. Gir ms eller null. */
function parse_ms(?string $s): ?float
{
    if ($s === null || $s === '') {
        return null;
    }
    try {
        $d = new DateTimeImmutable($s, new DateTimeZone('UTC'));
    } catch (Throwable $e) {
        return null;
    }
    return (float) $d->format('U') * 1000 + (int) $d->format('v');
}

/**
 * CSV-tolking som parseCsv() i Node-skriptet: én rad per linje (\n), felt i
 * anførselstegn kan inneholde komma og linjeskift, rader med feil antall felt
 * hoppes over. Gir liste av assosiative arrayer (kolonnenavn → verdi).
 */
function parse_csv(string $text): array
{
    if (str_starts_with($text, "\xEF\xBB\xBF")) {
        $text = substr($text, 3);
    }
    $rows = [];
    $row = [];
    $field = '';
    $q = false;
    $n = strlen($text);
    $i = 0;
    while ($i < $n) {
        if ($q) {
            $j = strpos($text, '"', $i);
            if ($j === false) {
                $field .= substr($text, $i);
                break;
            }
            $field .= substr($text, $i, $j - $i);
            if ($j + 1 < $n && $text[$j + 1] === '"') {
                $field .= '"';
                $i = $j + 2;
            } else {
                $q = false;
                $i = $j + 1;
            }
            continue;
        }
        $len = strcspn($text, "\",\n", $i);
        $field .= substr($text, $i, $len);
        $i += $len;
        if ($i >= $n) {
            break;
        }
        $c = $text[$i];
        if ($c === '"') {
            $q = true;
        } elseif ($c === ',') {
            $row[] = $field;
            $field = '';
        } else {
            if (str_ends_with($field, "\r")) {
                $field = substr($field, 0, -1);
            }
            $row[] = $field;
            $rows[] = $row;
            $row = [];
            $field = '';
        }
        $i++;
    }
    if ($field !== '' || $row) {
        $row[] = $field;
        $rows[] = $row;
    }
    $head = array_shift($rows) ?? [];
    $count = count($head);
    $out = [];
    foreach ($rows as $r) {
        if (count($r) === $count) {
            $out[] = array_combine($head, $r);
        }
    }
    return $out;
}

/** Skriv fil bare når innholdet er nytt; via midlertidig fil så siden aldri leser en halv fil. */
function write_atomic(string $file, string $content): void
{
    $tmp = $file . '.tmp-' . getmypid();
    if (file_put_contents($tmp, $content) === false || !rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException("Klarte ikke å skrive $file");
    }
}

/** Hindrer at to kjøringer av samme skript går samtidig. */
function single_instance(string $name): void
{
    static $locks = [];
    // Systemets temp-mappe, ellers cron/ (Plesk kan stenge /tmp med open_basedir).
    $fh = @fopen(sys_get_temp_dir() . "/$name.lock", 'c') ?: @fopen(__DIR__ . "/$name.lock", 'c');
    if (!$fh || !flock($fh, LOCK_EX | LOCK_NB)) {
        warn("$name kjører allerede – avbryter.");
        exit(0);
    }
    $locks[] = $fh;
}
