<?php
// Logger offshore-helikoptre fra ADS-B (adsb.lol, ODbL) for å finne
// helikoptertype og registrering per flyvning – noe Avinors flydata mangler.
// Foreløpig en test: kjør i et par uker og se hvor mange avganger som kan
// kobles før noe bygges på siden.
//
// Hver kjøring spør adsb.lol om alle luftfartøy innen 250 nm fra fire punkter
// (sørlige og nordlige Nordsjøen, Norskehavet, Barentshavet), og lagrer
// helikoptre med norsk registrering eller kallesignal fra CHC (HKS), Bristow
// (NOR) eller Lufttransport (LTR) i arkiv/adsb/ÅÅÅÅ-MM-DD.json (UTC-døgn):
//
//   {
//     "updated": "2026-12-15T12:05:02.123Z",
//     "source": "adsb.lol (ODbL)",
//     "ac": {
//       "478123": {"r": "LN-ONK", "t": "S92",
//                  "pts": [["12:05", "HKS124", 59.123, 3.456, 3000, 140], …]}
//     }
//   }
//
// pts: [tid UTC, kallesignal, breddegrad, lengdegrad, høyde (fot), fart (kn)],
// høyst ett punkt per minutt og helikopter.
//
// Kjør: php cron/fetch-adsb-log.php   (hvert 5. minutt)

declare(strict_types=1);
require __DIR__ . '/lib.php';

single_instance('fetch-adsb-log');

const ADSB = 'https://api.adsb.lol/v2/point';
const POINTS = [[58.9, 3.5], [61.2, 3.0], [64.8, 7.5], [71.0, 21.0]];
const RADIUS_NM = 250;
const HELI_TYPES = ['S92', 'H175', 'EC75', 'A189', 'A139', 'A169', 'EC25', 'EC55', 'AS32', 'AS65', 'S76'];
const CALLSIGNS = '/^(HKS|NOR|LTR)/';

$OUT_DIR = archive_dir('adsb');

$seen = [];
foreach (POINTS as [$lat, $lon]) {
    $j = optional("adsb.lol $lat,$lon", fn () => json_parse(http_get(ADSB . "/$lat/$lon/" . RADIUS_NM, ['timeout' => 40, 'retries' => 3, 'backoff' => 10])));
    foreach ($j['ac'] ?? [] as $a) {
        $type = $a['t'] ?? '';
        $reg = $a['r'] ?? '';
        $cs = trim($a['flight'] ?? '');
        $heli = ($a['category'] ?? '') === 'A7' || in_array($type, HELI_TYPES, true);
        if (!$heli || !isset($a['lat'], $a['lon'])) {
            continue;
        }
        // Norske offshoretyper, eller kallesignal fra de tre operatørene på norsk
        // side (CHC bruker HKS også i Storbritannia).
        $offshoreLn = str_starts_with($reg, 'LN-') && in_array($type, HELI_TYPES, true);
        $opCs = preg_match(CALLSIGNS, $cs) && (float) $a['lon'] > 0.5;
        if (!$offshoreLn && !$opCs) {
            continue;
        }
        $seen[$a['hex']] = [
            'r' => $reg, 't' => $type,
            'pt' => [$cs, round((float) $a['lat'], 3), round((float) $a['lon'], 3),
                is_numeric($a['alt_baro'] ?? null) ? (int) $a['alt_baro'] : 0, // «ground» → 0
                isset($a['gs']) ? (int) round((float) $a['gs']) : null],
        ];
    }
    sleep(3);   // adsb.lol svarer 429 ved tette spørringer
}

$now = time();
$file = $OUT_DIR . '/' . gmdate('Y-m-d', $now) . '.json';
$j = is_file($file) ? json_parse(file_get_contents($file)) : ['ac' => []];
$hhmm = gmdate('H:i', $now);
foreach ($seen as $hex => $s) {
    $e = $j['ac'][$hex] ?? ['r' => $s['r'], 't' => $s['t'], 'pts' => []];
    $e['r'] = $e['r'] ?: $s['r'];
    $e['t'] = $e['t'] ?: $s['t'];
    $last = end($e['pts']);
    if (!$last || $last[0] !== $hhmm) {
        $e['pts'][] = array_merge([$hhmm], $s['pt']);
    }
    $j['ac'][$hex] = $e;
}
ksort($j['ac']);
write_atomic($file, js_json(['updated' => iso_now(), 'source' => 'adsb.lol (ODbL)', 'ac' => $j['ac']]));
logline(count($seen) . ' helikoptre nå, ' . count($j['ac']) . ' så langt i døgnet');
