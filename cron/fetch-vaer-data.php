<?php
// Arkiverer målt vær fra plattformene på norsk sokkel: signifikant
// bølgehøyde, vindkast og middelvind, fra MET Norges Frost-API
// (https://frost.met.no, data under CC BY 4.0 – kreditér «MET Norge»).
//
// Hver kjøring henter de siste timene med 10-minuttersverdier og lagrer
// største verdi per time og stasjon i arkiv/vaer/ÅÅÅÅ-MM.json:
//
//   {
//     "updated": "2026-12-15T10:17:03.120Z",
//     "source": "MET Norge, Frost (CC BY 4.0)",
//     "units": {"hs": "m", "gust": "m/s", "wind": "m/s"},
//     "stations": {"SN76923": {"name": "GULLFAKS C", "lat": 61.2144, "lon": 2.2721}, …},
//     "obs": {"SN76923": {"2026-12-15T09": [4.21, 18.3, 14.1], …}, …}
//   }
//
// obs-verdiene er [bølgehøyde, vindkast, middelvind] for timen som starter
// på nøkkelen (UTC); null når stasjonen ikke målte.
//
// Klient-ID til Frost (https://frost.met.no/auth/requestCredentials.html)
// leses fra miljøvariabelen FROST_CLIENT_ID eller fra fila
// frost-client-id.txt i mappa over nettstedet (helst) eller i cron/.
// Client secret trengs ikke.
//
// Kjør: php cron/fetch-vaer-data.php            (siste 6 timer)
//       php cron/fetch-vaer-data.php --fra=2026-11-29   (henter historikk)

declare(strict_types=1);
require __DIR__ . '/lib.php';

single_instance('fetch-vaer-data');

const FROST = 'https://frost.met.no';
const ELEMENTS = [
    'hs' => 'sea_surface_wave_significant_height',
    'gust' => 'max(wind_speed_of_gust PT10M)',
    'wind' => 'wind_speed',
];
const LOOKBACK_H = 6;            // timer som hentes på nytt hver kjøring (Frost kan komme sent)
const STATIONS_MAX_AGE = 86400;  // stasjonslista oppdateres én gang i døgnet
const BATCH = 20;                // stasjoner per spørring

$OUT_DIR = archive_dir('vaer');

function client_id(): string
{
    $id = getenv('FROST_CLIENT_ID') ?: '';
    foreach ([dirname(site_root()) . '/frost-client-id.txt', __DIR__ . '/frost-client-id.txt'] as $f) {
        if ($id === '' && is_readable($f)) {
            $id = trim((string) file_get_contents($f));
        }
    }
    if ($id === '') {
        warn('Mangler klient-ID til Frost: legg den i frost-client-id.txt (se cron/README.md).');
        exit(1);
    }
    return $id;
}

function frost(string $path, array $q): array
{
    static $auth = null;
    $auth ??= 'Authorization: Basic ' . base64_encode(client_id() . ':');
    $txt = http_get(FROST . $path . '?' . http_build_query($q), [
        'headers' => [$auth], 'empty_on' => [404, 412], 'timeout' => 120,
    ]);
    return $txt === '' ? [] : (json_parse($txt)['data'] ?? []);
}

/** Ligger punktet på sokkelen (Nordsjøen, Norskehavet, Barentshavet) og ikke på land? */
function offshore(float $lat, float $lon): bool
{
    return ($lat > 55.5 && $lat < 62.5 && $lon > 0.5 && $lon < 4.6)   // Nordsjøen
        || ($lat > 63.8 && $lat < 68 && $lon > 5 && $lon < 8.3)       // Norskehavet
        || ($lat > 71.2 && $lat < 73.5 && $lon > 15 && $lon < 30);    // Barentshavet
}

/** Stasjoner på sokkelen som har målt minst ett av elementene siste 30 døgn. */
function stations(string $dir): array
{
    $file = "$dir/stasjoner.json";
    if (is_file($file) && time() - filemtime($file) < STATIONS_MAX_AGE) {
        return json_parse(file_get_contents($file));
    }
    $from = gmdate('Y-m-d', time() - 30 * 86400);
    $have = [];
    foreach (frost('/observations/availableTimeSeries/v0.jsonld', [
        'elements' => implode(',', ELEMENTS), 'referencetime' => "$from/" . gmdate('Y-m-d', time() + 86400),
    ]) as $ts) {
        $have[explode(':', $ts['sourceId'])[0]] = true;
    }
    $out = [];
    foreach (frost('/sources/v0.jsonld', ['types' => 'SensorSystem', 'fields' => 'id,name,geometry']) as $s) {
        [$lon, $lat] = $s['geometry']['coordinates'] ?? [null, null];
        if ($lat === null || !isset($have[$s['id']]) || !offshore((float) $lat, (float) $lon)) {
            continue;
        }
        $out[$s['id']] = ['name' => $s['name'], 'lat' => (float) $lat, 'lon' => (float) $lon];
    }
    if (!$out) {
        throw new RuntimeException('Fant ingen stasjoner på sokkelen i Frost');
    }
    ksort($out);
    write_atomic($file, js_json($out, 1));
    logline(count($out) . ' stasjoner på sokkelen');
    return $out;
}

/** Største 10-minuttersverdi per stasjon og time i [$t0, $t1). */
function fetch_hours(array $ids, int $t0, int $t1): array
{
    $hours = [];
    $ref = gmdate('Y-m-d\TH:i:s\Z', $t0) . '/' . gmdate('Y-m-d\TH:i:s\Z', $t1);
    foreach (array_chunk($ids, BATCH) as $chunk) {
        foreach (array_keys(ELEMENTS) as $k => $key) {
            $data = frost('/observations/v0.jsonld', [
                'sources' => implode(',', $chunk), 'elements' => ELEMENTS[$key],
                'referencetime' => $ref, 'timeresolutions' => 'PT10M',
                'fields' => 'sourceId,referenceTime,value',
            ]);
            foreach ($data as $row) {
                $v = $row['observations'][0]['value'] ?? null;
                if (!is_numeric($v) || $v < 0 || $v > 60) {
                    continue; // utenfor fysisk rimelige verdier
                }
                $sid = explode(':', $row['sourceId'])[0];
                $h = substr($row['referenceTime'], 0, 13);
                $cur = $hours[$sid][$h] ?? [null, null, null];
                $cur[$k] = $cur[$k] === null ? (float) $v : max($cur[$k], (float) $v);
                $hours[$sid][$h] = $cur;
            }
        }
    }
    return $hours;
}

function save(string $dir, array $stations, array $hours): void
{
    $byMonth = [];
    foreach ($hours as $sid => $hs) {
        foreach ($hs as $h => $vals) {
            $byMonth[substr($h, 0, 7)][$sid][$h] = $vals;
        }
    }
    ksort($byMonth);
    foreach ($byMonth as $month => $obs) {
        $file = "$dir/$month.json";
        $j = is_file($file) ? json_parse(file_get_contents($file)) : ['obs' => []];
        foreach ($obs as $sid => $hs) {
            foreach ($hs as $h => [$hs_, $gust, $wind]) {
                // Hele timer hentes på nytt, så nye verdier erstatter gamle.
                $j['obs'][$sid][$h] = [
                    $hs_ === null ? null : round($hs_, 2),
                    $gust === null ? null : round($gust, 1),
                    $wind === null ? null : round($wind, 1),
                ];
            }
            ksort($j['obs'][$sid]);
        }
        ksort($j['obs']);
        $used = array_intersect_key($stations + ($j['stations'] ?? []), $j['obs']);
        ksort($used);
        $out = [
            'updated' => iso_now(),
            'source' => 'MET Norge, Frost (CC BY 4.0)',
            'units' => ['hs' => 'm', 'gust' => 'm/s', 'wind' => 'm/s'],
            'stations' => $used,
            'obs' => $j['obs'],
        ];
        write_atomic($file, js_json($out));
        $n = array_sum(array_map('count', $obs));
        logline("$month: $n stasjonstimer lagret");
    }
}

$from = null;
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--fra=(\d{4}-\d\d-\d\d)$/', $a, $m)) {
        $from = strtotime($m[1] . 'T00:00:00Z');
    }
}

$stations = stations($OUT_DIR);
$ids = array_keys($stations);
$end = intdiv(time(), 3600) * 3600 + 3600;   // til og med inneværende time
$start = $from ?? $end - (LOOKBACK_H + 1) * 3600;
// Historikk hentes i biter på ett døgn så hver spørring holder seg liten.
for ($t = $start; $t < $end; $t += 86400) {
    save($OUT_DIR, $stations, fetch_hours($ids, $t, min($t + 86400, $end)));
}
