<?php
// Bygger arkiv/heli/installasjoner.json: navn, posisjon og feltoperatør for hver
// offshore-destinasjonskode som brukes i Avinors flydata (f.eks. 1JS, 2CI).
// PHP-variant av scripts/update-destinations.js – gir den samme fila.
// Kildene og prioriteringene er beskrevet øverst i Node-skriptet.
//
// Kjør: php cron/update-destinations.php   (daglig)

declare(strict_types=1);
require __DIR__ . '/lib.php';

single_instance('update-destinations');

$DIR = heli_dir();
$OUT = "$DIR/installasjoner.json";
$TABLE = heli_src_dir() . '/avinor-destinasjoner.txt';
$OP_OVERRIDE = heli_src_dir() . '/operator-overstyring.txt';
const MAX_WELL_AGE_DAYS = 730; // 2 år – brønndato vises på kartet
const NEAR_KM = 3;             // AIS-posisjon regnes som «ved» en innretning/brønn innen denne avstanden
const AIS_MAX_AGE_H = 72;      // eldre AIS-meldinger brukes ikke
const AREA = [-6, 54, 36, 76]; // lon_vest, lat_sør, lon_øst, lat_nord (som i ncs-production)
const TRACK_DAYS = 240;        // hvor langt tilbake vi leter etter siste spor
const USED_DAYS = 90;          // slå bare opp MMSI for enheter med flyvninger siste N dager

const BASES = [
    'SVG' => ['name' => 'Stavanger (Sola)', 'lat' => 58.8767, 'lon' => 5.6378],
    'BGO' => ['name' => 'Bergen (Flesland)', 'lat' => 60.2934, 'lon' => 5.2181],
    'FRO' => ['name' => 'Florø', 'lat' => 61.5836, 'lon' => 5.0247],
    'KSU' => ['name' => 'Kristiansund (Kvernberget)', 'lat' => 63.1118, 'lon' => 7.8245],
    'HFT' => ['name' => 'Hammerfest', 'lat' => 70.6797, 'lon' => 23.6686],
    'BNN' => ['name' => 'Brønnøysund', 'lat' => 65.4611, 'lon' => 12.2175],
];

// Avinor-kode → Sodir-innretning, der automatisk navnematch ikke holder.
const SODIR_NAME = [
    '1JS' => 'JOHAN SVERDRUP LQ', '2DP' => 'DRAUPNER S', '4LA' => 'ULA QP',
    '8UN' => 'AASTA HANSTEEN SPAR', '1HE' => 'HEIDRUN', '1NI' => 'NJORD BRAVO',
    '1HU' => 'HUGIN A', '1XH' => 'HUGIN B', '1XI' => 'VALHALL FLANKE NORD',
    '1XJ' => 'VALHALL FLANKE SØR', '9WF' => 'VALHALL FLANKE VEST',
    '1JC' => 'JOHAN CASTBERG FPSO', '1NE' => 'NORNE FPSO', '3SK' => 'SKARV FPSO',
    '1UG' => 'GOLIAT FPSO', '1WA' => 'ALVHEIM FPSO', '1AF' => 'BALDER FPU', '1XN' => 'JOTUN FPSO',
];
// ICAO-koder der OurAirports har feil installasjon.
const OA_WRONG = ['ENXH', 'ENUK', 'ENUA'];
// Omdøpte rigger: navn hos Avinor → tidligere navn i Sodir.
const SODIR_ALIAS = ['NOBLE INTERCEPTOR' => 'MAERSK INTERCEPTOR', 'NOBLE INTREPID' => 'MAERSK INTREPID', 'NOBLE INNOVATOR' => 'MAERSK INNOVATOR'];

function sodir(string $t): string
{
    return "https://factpages.sodir.no/public?/Factpages/external/tableview/$t" .
        '&rs:Command=Render&rc:Toolbar=false&rc:Parameters=f&IpAddress=not_used&CultureCode=en&rs:Format=CSV&Top100=false';
}
const OURAIRPORTS = 'https://davidmegginson.github.io/ourairports-data/airports.csv';
const AIS_REALTIME = 'https://kystdatahuset.kystverket.no/ws/api/ais/realtime/geojson';
const RIG_CONTRACTS = 'https://raw.githubusercontent.com/sheffielddivided/ncs-production/main/data/rig_contracts.json';
const RIG_AIS = 'https://raw.githubusercontent.com/sheffielddivided/ncs-production/main/data/rig_ais.json';
const KDH = 'https://kystdatahuset.kystverket.no/ws/api';

function get_csv(string $url): array
{
    return parse_csv(http_get($url));
}

function up(?string $s): string
{
    return mb_strtoupper((string) $s, 'UTF-8');
}
function squash(?string $s): string
{
    return preg_replace('/[^A-Z0-9ÆØÅ]/u', '', up($s));
}
function words(?string $s): array
{
    $parts = preg_split('/[^A-Z0-9ÆØÅ]+/u', str_replace('-', ' ', up($s)));
    return array_values(array_filter($parts, 'strlen'));
}
function to_date(?string $s): ?string
{
    return preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', (string) $s, $m) ? "$m[3]-$m[2]-$m[1]" : null;
}
function num($s): float
{
    // Som unær + i JavaScript: tom streng blir 0, ugyldig tall blir NaN.
    $s = trim((string) $s);
    if ($s === '') {
        return 0.0;
    }
    return is_numeric($s) ? (float) $s : NAN;
}
function dms($d, $m, $s, $c): float
{
    return (num($d) + num($m) / 60 + num($s) / 3600) * ($c === 'S' || $c === 'W' ? -1 : 1);
}
function r4(float $x): float
{
    return js_round($x * 1e4) / 1e4;
}
function km(array $a, array $b): float
{
    $R = 6371;
    $r = M_PI / 180;
    $h = sin(($b['lat'] - $a['lat']) * $r / 2) ** 2 + cos($a['lat'] * $r) * cos($b['lat'] * $r) * sin(($b['lon'] - $a['lon']) * $r / 2) ** 2;
    return 2 * $R * asin(sqrt($h));
}

// Kortnavn for selskaper: «Equinor Energy AS» → «Equinor».
const OP_NAMES = [['/^Equinor/i', 'Equinor'], ['/^Aker BP/i', 'Aker BP'], ['/^Vår Energi/iu', 'Vår Energi'],
    ['/^ConocoPhillips/i', 'ConocoPhillips'], ['/^OKEA/i', 'OKEA'], ['/^Harbour Energy/i', 'Harbour Energy'],
    ['/^Wintershall/i', 'Harbour Energy'], ['/^Repsol/i', 'Repsol'], ['/Norske Shell|^Shell/i', 'Shell'],
    ['/^DNO/i', 'DNO'], ['/^OMV/i', 'OMV'], ['/^TotalEnergies/i', 'TotalEnergies'], ['/^Gassco/i', 'Gassco'],
    ['/^Lundin/i', 'Aker BP'], ['/^Neptune/i', 'Vår Energi']];
function short_op(?string $s): ?string
{
    $s = trim((string) $s);
    if ($s === '') {
        return null;
    }
    foreach (OP_NAMES as [$re, $n]) {
        if (preg_match($re, $s)) {
            return $n;
        }
    }
    $s = preg_replace('/\s*\(old\)$/i', '', $s);
    $s = preg_replace('/^A\/S\s+/', '', $s);
    $s = preg_replace('/\s+(ASA|AS|AB|Limited|Ltd\.?)$/i', '', $s);
    $s = preg_replace('/\s+\((Norge|Norway)\)|\s+(Norge|Norway|Skandinavia)$/i', '', $s);
    return trim($s);
}

/** Første treff i lista, eller null. */
function find(array $list, callable $fn)
{
    foreach ($list as $x) {
        if ($fn($x)) {
            return $x;
        }
    }
    return null;
}

$today = gmdate('Y-m-d');
$nowMs = microtime(true) * 1000;
$table = [];
foreach (explode("\n", file_get_contents($TABLE)) as $l) {
    if (trim($l) === '' || str_starts_with($l, '#')) {
        continue;
    }
    $p = explode('|', $l);
    $table[] = ['code' => $p[0], 'name' => $p[1] ?? '', 'icao' => $p[2] ?? '', 'note' => $p[3] ?? ''];
}

$fac = get_csv(sodir('facility_fixed'));
$mov = get_csv(sodir('facility_moveable'));
$expl = get_csv(sodir('wellbore_exploration_all'));
$dev = get_csv(sodir('wellbore_development_all'));
$oa = get_csv(OURAIRPORTS);
$fields = get_csv(sodir('field'));
$ais = optional('AIS (Kystdatahuset)', fn() => json_parse(http_get(AIS_REALTIME, ['retries' => 4]))['features']);
$contracts = optional('riggkontrakter (ncs-production)', fn() => json_parse(http_get(RIG_CONTRACTS))['contracts']);
$rigAis = optional('rig_ais (ncs-production)', fn() => json_parse(http_get(RIG_AIS))['rigs']);
$prevCodes = is_file($OUT) ? (json_parse(file_get_contents($OUT))['codes'] ?? []) : [];

// ── Sodir: felt, innretninger, brønner ──────────────────────────────────
$fieldOp = [];
foreach ($fields as $f) {
    $fieldOp[up($f['fldName'])] = short_op($f['cmpLongName']);
}
$facOp = [];
foreach ($fac as $f) {
    $k = up($f['fclName']);
    if ($f['fclCurrentOperatorName'] && (!array_key_exists($k, $facOp) || $f['fclPhase'] === 'IN SERVICE')) {
        $facOp[$k] = short_op($f['fclCurrentOperatorName']);
    }
}

$facilities = []; // innretninger med helidekk-kandidater (til navnematch)
$allFac = [];     // alle innretninger i drift med posisjon (til «nærmeste»)
foreach ($fac as $f) {
    if (!in_array($f['fclPhase'], ['IN SERVICE', 'INSTALLATION', 'PARTLY REMOVED'], true) || !$f['fclNsDeg']) {
        continue;
    }
    $p = ['name' => up($f['fclName']), 'lat' => r4(dms($f['fclNsDeg'], $f['fclNsMin'], $f['fclNsSec'], $f['fclNsCode'])), 'lon' => r4(dms($f['fclEwDeg'], $f['fclEwMin'], $f['fclEwSec'], $f['fclEwCode']))];
    $p['op'] = short_op($f['fclCurrentOperatorName']) ?: ($fieldOp[up($f['fclBelongsToName'] ?? '')] ?? null) ?: null;
    $p['field'] = $f['fclBelongsToKind'] === 'FIELD' ? $f['fclBelongsToName'] : null;
    if (!preg_match('/PIPELINE|WIND/', $f['fclKind'])) {
        $allFac[] = $p;
    }
    if (!preg_match('/TEMPLATE|SUBSEA|PIPELINE|LOADING|WIND/', $f['fclKind'])) {
        $facilities[$p['name']] = ['lat' => $p['lat'], 'lon' => $p['lon']];
    }
}

$moveable = [];
foreach ($mov as $m) {
    $moveable[squash($m['fclName'])] = preg_match('/ACCOMMODATION/', $m['fclFunctions']) && !preg_match('/DRILLING/', $m['fclFunctions']) ? 'flotell'
        : (preg_match('/JACK-UP|SEMISUB|DRILLSHIP/', $m['fclKind']) || preg_match('/DRILLING/', $m['fclFunctions']) ? 'rigg' : 'fartøy');
}

$wellCutoff = gmdate('Y-m-d', (int) floor(($nowMs - MAX_WELL_AGE_DAYS * 864e5) / 1000));
$wells = [];
foreach (array_merge($expl, $dev) as $w) {
    if (!to_date($w['wlbEntryDate']) || !$w['wlbNsDecDeg']) {
        continue;
    }
    $wells[] = [
        'name' => $w['wlbWellboreName'], 'rig' => squash($w['wlbDrillingFacility']), 'op' => short_op($w['wlbDrillingOperator']), 'field' => ($w['wlbField'] ?? '') !== '' ? $w['wlbField'] : null,
        'lat' => r4(num($w['wlbNsDecDeg'])), 'lon' => r4(num(($w['wlbEwDecDeg'] ?? '') !== '' ? $w['wlbEwDecDeg'] : ($w['wlbEwDesDeg'] ?? ''))),
        'start' => to_date($w['wlbEntryDate']), 'done' => to_date($w['wlbCompletionDate']),
    ];
}
$recentWells = array_values(array_filter($wells, fn($w) => $w['start'] >= $wellCutoff));
$wellsByRig = [];
foreach ($wells as $w) {
    $wellsByRig[$w['rig']][] = $w;
}
foreach ($wellsByRig as &$l) {
    usort($l, fn($a, $b) => strcmp($b['start'], $a['start']));
}
unset($l);

function nearest(array $pos, array $list): ?array
{
    $best = null;
    $bd = INF;
    foreach ($list as $x) {
        $d = km($pos, $x);
        if ($d < $bd) {
            $bd = $d;
            $best = $x;
        }
    }
    return $best && $bd <= NEAR_KM ? $best + ['km' => js_round($bd * 10) / 10] : null;
}

// ── AIS ──────────────────────────────────────────────────────────────
function in_area($lon, $lat): bool
{
    return $lon >= AREA[0] && $lat >= AREA[1] && $lon <= AREA[2] && $lat <= AREA[3];
}
$aisCutoff = $nowMs - AIS_MAX_AGE_H * 3600e3;
$rtByMmsi = [];
$rtByName = [];
foreach ($ais ?: [] as $f) {
    $p = $f['properties'] ?? [];
    $c = $f['geometry']['coordinates'] ?? null;
    if (empty($p['mmsi']) || !$c) {
        continue;
    }
    [$lon, $lat] = is_array($c[0]) ? $c[count($c) - 1] : $c;
    $ds = (string) ($p['date_time_utc'] ?? '');
    $t = parse_ms($ds . (preg_match('/Z|[+-]\d\d:?\d\d$/', $ds) ? '' : 'Z'));
    if (!in_area($lon, $lat) || $t === null || !($t >= $aisCutoff)) {
        continue;
    }
    $rec = ['mmsi' => $p['mmsi'], 'lat' => r4((float) $lat), 'lon' => r4((float) $lon), 't' => substr(iso_now($t / 1000), 0, 16) . 'Z', 'dest' => trim((string) ($p['destination'] ?? '')), 'sog' => $p['speed'] ?? null, 'src' => 'ais'];
    $rtByMmsi[$p['mmsi']] = $rec;
    if (!empty($p['ship_name'])) {
        $rtByName[] = [squash($p['ship_name']), $rec];
    }
}
// AIS-navn er maks 20 tegn: «SHELF DRILLING BARS» = Shelf Drilling Barsk.
function rt_name_match(string $name, array $rtByName, array $allFac): ?array
{
    $key = squash($name);
    $hits = [];
    foreach ($rtByName as [$n, $r]) {
        if ($n === $key || (mb_strlen($n) >= 15 && str_starts_with($key, $n))) {
            $hits[] = $r;
        }
    }
    return find($hits, fn($r) => nearest($r, $allFac)) ?? ($hits[0] ?? null);
}
$rigAisByName = [];
foreach ($rigAis ?: [] as $k => $v) {
    $rigAisByName[squash((string) $k)] = $v['mmsi'] ?? [];
}

// Destinasjonsfelt i AIS («MARULK», «GULLFAKS-K») → operatør via felt/innretning.
function dest_op(string $dest, array $fieldOp, array $allFac): ?array
{
    $w = words($dest);
    for ($n = min(count($w), 3); $n > 0; $n--) {
        $k = implode(' ', array_slice($w, 0, $n));
        if (array_key_exists($k, $fieldOp)) {
            return ['op' => $fieldOp[$k], 'name' => $k];
        }
        $f = find($allFac, fn($x) => $x['name'] === $k);
        if ($f && $f['op']) {
            return ['op' => $f['op'], 'name' => $k];
        }
    }
    return null;
}

// Enheter med flyvninger nylig: bare disse slås opp i fritekstsøk/spor.
$usedCodes = [];
$since = iso_now(($nowMs - USED_DAYS * 864e5) / 1000);
foreach (scandir($DIR) as $fn) {
    if (!preg_match('/^\d{4}-\d{2}\.json$/', $fn)) {
        continue;
    }
    foreach (json_parse(file_get_contents("$DIR/$fn"))['flights'] ?: [] as $r) {
        if (strcmp((string) $r['st'], $since) >= 0) {
            foreach ($r['r'] as $c) {
                $usedCodes[$c] = true;
            }
        }
    }
}

// Alias-oppslag: bare når enheten har et kjent tidligere navn.
function alias_key(string $name): ?string
{
    $a = SODIR_ALIAS[up($name)] ?? null;
    return $a === null ? null : squash($a);
}

// Finn MMSI for en enhet. Et MMSI som sender i sanntid vinner alltid (rigger
// kan bytte MMSI ved omflagging); ellers ncs-production, tidligere søk, fritekstsøk.
function mmsi_for(string $code, string $name, array $ctx): ?array
{
    ['rigAisByName' => $rigAisByName, 'prevCodes' => $prevCodes, 'rtByMmsi' => $rtByMmsi, 'rtByName' => $rtByName, 'allFac' => $allFac, 'usedCodes' => $usedCodes] = $ctx;
    $ak = alias_key($name);
    $list = $rigAisByName[squash($name)] ?? ($ak !== null ? ($rigAisByName[$ak] ?? null) : null) ?? [];
    $fromRig = array_map(fn($m) => ['mmsi' => $m, 'how' => 'ncs-production'], $list);
    $prev = !empty($prevCodes[$code]['mmsi']) ? [['mmsi' => $prevCodes[$code]['mmsi'], 'how' => $prevCodes[$code]['mmsiSrc'] ?? 'tidligere']] : [];
    $live = find(array_merge($fromRig, $prev), fn($c) => isset($rtByMmsi[$c['mmsi']]));
    if ($live) {
        return $live;
    }
    $rt = rt_name_match($name, $rtByName, $allFac);
    if ($rt) {
        return ['mmsi' => $rt['mmsi'], 'how' => 'ais-navn'];
    }
    if ($fromRig) {
        return $fromRig[0];
    }
    if ($prev) {
        return $prev[0];
    }
    if (!isset($usedCodes[$code])) {
        return null;
    }
    $y = (int) date('Y');
    $res = optional("fritekstsøk $name", fn() => json_parse(http_get(KDH . '/ship/data/ais/free-text?q=' . rawurlencode($name) . '&y1=' . ($y - 1) . '&y2=' . $y))['data']);
    // Velg et stort skip (IMO-nummer, klasse A) med eksakt navn – unngå småbåter med samme navn.
    $hits = array_values(array_filter($res ?: [], fn($x) => squash($x['ship_name'] ?? '') === squash($name) && ($x['imo'] ?? 0) > 0 && ($x['ais_class'] ?? '') === 'A'));
    usort($hits, fn($a, $b) => ($b['length'] ?? 0) <=> ($a['length'] ?? 0));
    return $hits ? ['mmsi' => $hits[0]['mmsi'], 'how' => 'kystverket-søk'] : null;
}

// Siste spor for MMSI-er uten fersk sanntidsposisjon.
function last_tracks(array $mmsis, float $nowMs): array
{
    if (!$mmsis) {
        return [];
    }
    $body = [
        'mmsiIds' => $mmsis,
        'startTime' => gmdate('Y-m-d', (int) floor(($nowMs - TRACK_DAYS * 864e5) / 1000)) . 'T00:00:00Z',
        'endTime' => gmdate('Y-m-d', (int) floor(($nowMs + 864e5) / 1000)) . 'T00:00:00Z',
    ];
    $data = optional('AIS-spor (Kystdatahuset)', fn() => json_parse(http_get(KDH . '/tracks/for-ships/by-mmsi', ['body' => $body, 'retries' => 3]))['data']);
    $out = [];
    foreach ($data ?: [] as $seg) {
        $c = $seg['geometry']['coordinates'] ?? null;
        if (!$c) {
            continue;
        }
        [$lon, $lat] = $c[count($c) - 1];
        if (!in_area($lon, $lat)) {
            continue;
        }
        $prev = $out[$seg['mmsi']] ?? null;
        if (!$prev || strcmp($seg['endtime'], $prev['endtime']) > 0) {
            $out[$seg['mmsi']] = ['endtime' => $seg['endtime'], 'mmsi' => $seg['mmsi'], 'lat' => r4((float) $lat), 'lon' => r4((float) $lon), 't' => substr($seg['endtime'], 0, 16) . 'Z', 'src' => 'ais-spor'];
        }
    }
    return $out;
}

// ── Riggkontrakter: aktiv fast kontrakt i dag ────────────────────────────
$contractByRig = [];
foreach ($contracts ?: [] as $c) {
    if (($c['kind'] ?? '') !== 'firm' || !(strcmp($c['start'], $today) <= 0 && strcmp($today, $c['end']) <= 0)) {
        continue;
    }
    $ops = array_values(array_unique(array_filter(array_map('short_op', $c['companies'] ?? []))));
    if (count($ops) === 1) {
        $contractByRig[squash($c['rig'])] = ['op' => $ops[0], 'client' => $c['client'], 'start' => $c['start'], 'end' => $c['end']];
    }
}

$overrides = [];
foreach (explode("\n", is_file($OP_OVERRIDE) ? file_get_contents($OP_OVERRIDE) : '') as $l) {
    if (trim($l) === '' || str_starts_with($l, '#')) {
        continue;
    }
    $x = array_map('trim', explode('|', $l));
    if (($x[0] ?? '') !== '' && ($x[1] ?? '') !== '') {
        $overrides[$x[0]] = $x[1];
    }
}
$ourairports = [];
foreach ($oa as $a) {
    if ($a['iso_country'] === 'NO') {
        $ourairports[$a['ident']] = $a;
    }
}

// ── AIS-posisjon per flyttbar enhet ──────────────────────────────────────
$ctx = compact('rigAisByName', 'prevCodes', 'rtByMmsi', 'rtByName', 'allFac', 'usedCodes');
$mmsiInfo = [];
$aisPos = [];
foreach ($table as $d) {
    if (!preg_match('/^X/', $d['icao'])) {
        continue;
    }
    $m = mmsi_for($d['code'], $d['name'], $ctx);
    if ($m) {
        $mmsiInfo[$d['code']] = $m;
    }
}
foreach ($mmsiInfo as $code => $m) {
    if (isset($rtByMmsi[$m['mmsi']])) {
        $aisPos[$code] = $rtByMmsi[$m['mmsi']];
    }
}
$missing = [];
foreach ($mmsiInfo as $code => $m) {
    if (!isset($aisPos[$code]) && isset($usedCodes[$code])) {
        $missing[$code] = $m;
    }
}
$mm = [];
foreach ($missing as $m) {
    if (!in_array($m['mmsi'], $mm, true)) {
        $mm[] = $m['mmsi'];
    }
}
$tracks = last_tracks($mm, $nowMs);
foreach ($missing as $code => $m) {
    if (isset($tracks[$m['mmsi']])) {
        $aisPos[$code] = $tracks[$m['mmsi']];
    }
}

// ── Destinasjonene ───────────────────────────────────────────────────────
$codes = [];
$tally = [];
$count = function (string $k) use (&$tally) {
    $tally[$k] = ($tally[$k] ?? 0) + 1;
};
$facKeys = array_map('strval', array_keys($facilities));
$facOpKeys = array_map('strval', array_keys($facOp));
foreach ($table as $d) {
    $rec = ['name' => $d['name'], 'icao' => $d['icao']];
    $isMoveable = (bool) preg_match('/^X/', $d['icao']);

    if (!$isMoveable) {
        // Fast installasjon
        $w = words($d['name']);
        $fixedName = SODIR_NAME[$d['code']] ?? null;
        if ($fixedName === null) {
            $c = array_values(array_filter($facKeys, fn($k) => !array_diff($w, words($k))));
            $fixedName = count($c) === 1 ? $c[0] : null;
        }
        if ($fixedName && isset($facilities[$fixedName])) {
            $rec = array_merge($rec, $facilities[$fixedName], ['src' => 'sodir', 'sodir' => $fixedName]);
        } elseif (preg_match('/^EN[A-Z]{2}$/', $d['icao']) && !in_array($d['icao'], OA_WRONG, true) && isset($ourairports[$d['icao']])) {
            $a = $ourairports[$d['icao']];
            $rec = array_merge($rec, ['lat' => r4(num($a['latitude_deg'])), 'lon' => r4(num($a['longitude_deg'])), 'src' => 'ourairports']);
        }
        $names = array_values(array_filter(array_merge([$fixedName], array_filter($facOpKeys, fn($k) => !array_diff($w, words($k))))));
        $ops = [];
        foreach ($names as $n) {
            $o = $facOp[$n] ?? null;
            if ($o && !in_array($o, $ops, true)) {
                $ops[] = $o;
            }
        }
        if (count($ops) === 1) {
            $rec['op'] = $ops[0];
            $rec['opSrc'] = 'innretning';
        }
        for ($n = count($w); $n > 0 && empty($rec['op']); $n--) {
            $f = $fieldOp[implode(' ', array_slice($w, 0, $n))] ?? null;
            if ($f) {
                $rec['op'] = $f;
                $rec['opSrc'] = 'felt';
            }
        }
    } else {
        // Flyttbar enhet: rigg, flotell eller fartøy
        $key = squash($d['name']);
        $ak = alias_key($d['name']);
        $rigWells = $wellsByRig[$key] ?? ($ak !== null ? ($wellsByRig[$ak] ?? null) : null) ?? [];
        $ongoing = find($rigWells, fn($w) => !$w['done'] && $w['start'] >= $wellCutoff);
        $latest = find($rigWells, fn($w) => $w['start'] >= $wellCutoff);
        $rec['type'] = $latest ? 'rigg' : ($moveable[$key] ?? ($ak !== null ? ($moveable[$ak] ?? null) : null) ?? 'fartøy');

        $a = $aisPos[$d['code']] ?? null;
        if ($a) {
            $rec = array_merge($rec, ['lat' => $a['lat'], 'lon' => $a['lon'], 'src' => $a['src'], 'aisTime' => $a['t']]);
            if (!empty($a['dest'])) {
                $rec['aisDest'] = $a['dest'];
            }
            $nf = nearest($a, $allFac);
            $nw = nearest($a, $recentWells);
            // Nærmeste av innretning og brønn bestemmer stedet.
            $at = $nf && (!$nw || $nf['km'] <= $nw['km']) ? ['kind' => 'innretning', 'name' => $nf['name'], 'op' => $nf['op']]
                : ($nw ? ['kind' => 'brønn', 'name' => $nw['name'], 'op' => $nw['op']] : null);
            if ($at) {
                $rec['at'] = (string) $at['name'];
                if ($at['op']) {
                    $rec['op'] = $at['op'];
                    $rec['opSrc'] = 'ais-' . $at['kind'];
                }
            }
            if (empty($rec['op']) && !empty($a['dest'])) {
                $dd = dest_op($a['dest'], $fieldOp, $allFac);
                if ($dd) {
                    $rec['op'] = $dd['op'];
                    $rec['opSrc'] = 'ais-destinasjon';
                    $rec['at'] = 'på vei til ' . $dd['name'];
                }
            }
        }
        if (isset($mmsiInfo[$d['code']])) {
            $rec['mmsi'] = $mmsiInfo[$d['code']]['mmsi'];
            $rec['mmsiSrc'] = $mmsiInfo[$d['code']]['how'];
        }
        if (empty($rec['op']) && $ongoing) {
            $rec['op'] = $ongoing['op'];
            $rec['opSrc'] = 'pågående brønn';
        }
        $contract = $contractByRig[$key] ?? null;
        if (empty($rec['op']) && $contract) {
            $rec['op'] = $contract['op'];
            $rec['opSrc'] = 'kontrakt';
        }
        if (empty($rec['op']) && $latest) {
            $rec['op'] = $latest['op'];
            $rec['opSrc'] = 'siste brønn';
        }
        if ($latest) {
            $rec['well'] = $latest['name'];
            $rec['field'] = $latest['field'];
            $rec['wellStart'] = $latest['start'];
            if ($latest['done']) {
                $rec['wellDone'] = $latest['done'];
            }
        }
        if ($contract) {
            $rec['contract'] = $contract['client'] . ' ' . $contract['start'] . '–' . $contract['end'];
        }
        if (!isset($rec['lat']) && $latest) {
            $rec = array_merge($rec, ['lat' => $latest['lat'], 'lon' => $latest['lon'], 'src' => 'sodir-brønn']);
        }
    }

    if (isset($overrides[$d['code']])) {
        $rec['op'] = $overrides[$d['code']];
        $rec['opSrc'] = 'manuell';
    }
    $codes[$d['code']] = $rec;
    $count('pos:' . ($rec['src'] ?? 'ingen'));
    $count('op:' . (!empty($rec['opSrc']) ? $rec['opSrc'] : 'ingen'));
}

$out = [
    '_kilde' => 'Generert av scripts/update-destinations.js fra data/heli/avinor-destinasjoner.txt (Avinor), Sodir faktasider (NLOD), ' .
        'Kystverkets AIS (Kystdatahuset), riggkontrakter fra ncs-production og OurAirports. Ikke rediger for hånd – endre kildefilene eller skriptet.',
    'bases' => BASES,
    'codes' => $codes,
];
// Behold forrige AIS-posisjon og -operatør hvis AIS var nede denne gangen.
if (!$ais && is_file($OUT)) {
    $prev = json_parse(file_get_contents($OUT))['codes'] ?? [];
    foreach ($prev as $k => $v) {
        if (preg_match('/^ais/', $v['src'] ?? '') && isset($out['codes'][$k]) && ($out['codes'][$k]['opSrc'] ?? null) !== 'manuell') {
            foreach (['lat', 'lon', 'src', 'aisTime', 'aisDest', 'at', 'op', 'opSrc', 'mmsi', 'mmsiSrc'] as $x) {
                if (array_key_exists($x, $v)) {
                    $out['codes'][$k][$x] = $v[$x];
                }
            }
        }
    }
}
$prevText = is_file($OUT) ? file_get_contents($OUT) : '';
$next = js_json($out, 1) . "\n";
if ($prevText !== $next) {
    write_atomic($OUT, $next);
}
logline(count($table) . ' koder. ' . js_json($tally) . '. ' . ($prevText === $next ? 'Uendret.' : "Skrev $OUT"));
