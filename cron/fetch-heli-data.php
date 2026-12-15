<?php
// Arkiverer offshore-helikopterflyvninger fra Avinors åpne XML-feed.
// PHP-variant av scripts/fetch-heli-data.js – gir de samme filene.
//
// Avinors feed viser bare ca. ett døgn bakover, så for å kunne måle
// regularitet over tid må vi ta vare på dataene selv. Skriptet kjøres hver
// halvtime av cron og fletter nye/oppdaterte flyvninger inn i
// arkiv/heli/YYYY-MM.json (én fil per måned, nøkkel = Avinors uniqueID).
// Siste kjente status vinner, så en flyvning som først har «Ny tid» og senere
// «Avreist» eller «Innstilt» blir stående med den endelige statusen.
//
// Nøkkelen er parameteren serviceType=E: uten den utelater Avinor
// helikopterflyvningene helt. Se https://partner.avinor.no/tjenester/flydata/
//
// Kjør: php cron/fetch-heli-data.php   (fra hvor som helst)

declare(strict_types=1);
require __DIR__ . '/lib.php';

single_instance('fetch-heli-data');

// Helikopterbasene med offshoretrafikk.
const BASES = ['SVG', 'BGO', 'FRO', 'KSU', 'HFT', 'BNN'];
// Operatører: HKS = CHC Helikopter Service, NOR = Bristow Norway,
// LTR = Lufttransport. («NO» er duplikater av NOR-flyvninger og hoppes over.)
const OPERATORS = ['HKS', 'NOR', 'LTR'];
const FEED = 'https://asrv.avinor.no/XmlFeed/v1.0';

$OUT_DIR = heli_dir();
$DEST_FILE = $OUT_DIR . '/installasjoner.json';

function fetch_text(string $url): string
{
    $raw = http_get($url, ['retries' => 4, 'backoff' => 2, 'timeout' => 60]);
    // Avinor leverer ISO-8859-1.
    return mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-1');
}

function tag(string $xml, string $name): ?string
{
    return preg_match('/<' . $name . '>([^<]*)<\/' . $name . '>/', $xml, $m) ? $m[1] : null;
}

// Offshore-installasjoner har koder som starter med et siffer (f.eks. 1JS).
function is_offshore(string $code): bool
{
    return (bool) preg_match('/^\d/', $code);
}

function parse_flights(string $xml, string $base): array
{
    $out = [];
    preg_match_all('/<flight uniqueID="(\d+)">(.*?)<\/flight>/s', $xml, $all, PREG_SET_ORDER);
    foreach ($all as [, $id, $body]) {
        $op = tag($body, 'airline');
        if (!in_array($op, OPERATORS, true)) {
            continue;
        }
        $dir = tag($body, 'arr_dep');
        $airport = tag($body, 'airport');
        $via = array_values(array_filter(explode(',', tag($body, 'via_airport') ?? ''), 'strlen'));
        // Rute sett fra basen: installasjoner + ev. annen base/flyplass.
        $route = $via;
        if ($airport && $airport !== $base && !in_array($airport, $route, true)) {
            if ($dir === 'D') {
                $route[] = $airport;
            } else {
                array_unshift($route, $airport);
            }
        }
        if (!array_filter($route, 'is_offshore')) {
            continue; // f.eks. Bodø–Værøy
        }
        $st = preg_match('/<status code="(\w)"(?: time="([^"]+)")?/', $body, $sm) ? $sm : null;
        $out[] = [
            'id' => "$base:$dir:$id",
            'fl' => tag($body, 'flight_id'),
            'op' => $op,
            'b' => $base,
            'd' => $dir,
            'st' => tag($body, 'schedule_time'),
            'r' => $route,
            's' => $st ? $st[1] : null,
            't' => $st && isset($st[2]) && $st[2] !== '' ? $st[2] : null,
        ];
    }
    return $out;
}

// Avinor-kode → feltoperatør, fra installasjoner.json.
$DEST = [];
if (is_file($DEST_FILE)) {
    $DEST = (json_parse(file_get_contents($DEST_FILE))['codes'] ?? []) ?: [];
}
function field_ops(array $route, array $DEST): array
{
    $ops = [];
    foreach ($route as $c) {
        $op = $DEST[$c]['op'] ?? null;
        if ($op && !in_array($op, $ops, true)) {
            $ops[] = $op;
        }
    }
    return $ops;
}

function month_file(string $dir, string $month): string
{
    return "$dir/$month.json";
}

if (!is_dir($OUT_DIR)) {
    mkdir($OUT_DIR, 0775, true);
}
$now = iso_now();
$seen = [];
foreach (BASES as $base) {
    $url = FEED . "?airport=$base&TimeFrom=36&TimeTo=24&serviceType=E";
    try {
        $fl = parse_flights(fetch_text($url), $base);
        logline("$base: " . count($fl) . ' offshore-flyvninger');
        array_push($seen, ...$fl);
    } catch (Throwable $e) {
        warn("$base: feil – " . $e->getMessage());
    }
    usleep(500000);
}
if (!$seen) {
    warn('Ingen data hentet – avbryter uten å skrive.');
    exit(1);
}

$months = [];
$added = 0;
$changed = 0;
foreach ($seen as $f) {
    // Ad hoc-flyvninger kan mangle planlagt tid; bruk statustiden.
    if (!$f['st']) {
        if (!$f['t']) {
            continue;
        }
        $f['st'] = $f['t'];
        $f['adhoc'] = 1;
    }
    $month = substr($f['st'], 0, 7);
    if (!isset($months[$month])) {
        $file = month_file($OUT_DIR, $month);
        $months[$month] = is_file($file) ? json_parse(file_get_contents($file)) : ['flights' => []];
        $months[$month]['flights'] = $months[$month]['flights'] ?: [];
    }
    $store = &$months[$month]['flights'];
    $id = $f['id'];
    $prev = $store[$id] ?? null;
    $rec = $f;
    unset($rec['id']);
    // Feltoperatør(er) for destinasjonene, låst ved første arkivering så
    // historikken stemmer selv om en rigg senere bytter operatør.
    $ops = field_ops($rec['r'], $DEST);
    if ($prev && !empty($prev['fo']) && count($prev['fo']) >= count($ops)) {
        $rec['fo'] = $prev['fo'];
    } elseif ($ops) {
        $rec['fo'] = $ops;
    }
    if (!$prev) {
        $store[$id] = $rec + ['fs' => $now];
        $added++;
        unset($store);
        continue;
    }
    // Behold en endelig status hvis feeden senere skulle miste den.
    $finalPrev = in_array($prev['s'] ?? null, ['A', 'D', 'C'], true);
    if ($finalPrev && !$rec['s']) {
        $rec['s'] = $prev['s'];
        $rec['t'] = $prev['t'] ?? null;
    }
    // Behold første planlagte tid som «opprinnelig plan» hvis den endres.
    if (($prev['st'] ?? null) !== $rec['st']) {
        $rec['st0'] = $prev['st0'] ?? $prev['st'];
    } elseif (!empty($prev['st0'])) {
        $rec['st0'] = $prev['st0'];
    }
    $next = $rec + ['fs' => $prev['fs'] ?? $now];
    if (js_json($next) !== js_json($prev)) {
        $changed++;
    }
    $store[$id] = $next;
    unset($store);
}

foreach ($months as $month => $data) {
    // Sorter på planlagt tid for lesbare diffs.
    $entries = [];
    foreach ($data['flights'] as $k => $v) {
        $entries[] = [(string) $k, $v];
    }
    usort($entries, fn($a, $b) => strcmp($a[1]['st'], $b[1]['st']) ?: strcmp($a[0], $b[0]));
    $lines = array_map(fn($e) => '  ' . js_str($e[0]) . ': ' . js_json($e[1]), $entries);
    write_atomic(month_file($OUT_DIR, $month), "{\"flights\": {\n" . implode(",\n", $lines) . "\n}}\n");
    logline('Skrev ' . month_file($OUT_DIR, $month) . ' (' . count($lines) . ' flyvninger)');
}

// Indeksfil så nettsiden vet hvilke måneder som finnes.
$all = [];
foreach (scandir($OUT_DIR) as $f) {
    if (preg_match('/^\d{4}-\d{2}\.json$/', $f)) {
        $all[] = substr($f, 0, 7);
    }
}
sort($all);
write_atomic("$OUT_DIR/index.json", js_json(['updated' => $now, 'months' => $all]) . "\n");
logline("Nye: $added, endret: $changed");
