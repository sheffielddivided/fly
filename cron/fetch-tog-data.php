<?php
// Arkiverer sanntidsdata for Vys regiontog RE10 (Drammen–Oslo S–Lillehammer)
// fra Enturs åpne Journey Planner v3. PHP-variant av scripts/fetch-tog-data.js
// – gir de samme filene, men i arkiv/tog/ (utenfor Git). Formatet er beskrevet
// øverst i Node-skriptet.
//
// Entur slipper sanntiden for en tur et par timer etter ankomst, så skriptet
// bør kjøre ofte (hvert 10.–15. minutt).
//
// Kjør: php cron/fetch-tog-data.php

declare(strict_types=1);
require __DIR__ . '/lib.php';

single_instance('fetch-tog-data');

const LINE = 'VYG:Line:RE10';
const JP_URL = 'https://api.entur.io/journey-planner/v3/graphql';
const TZ = 'Europe/Oslo';
const Q = 'query($d: Date!) {
  serviceJourneys(lines: ["' . LINE . '"], activeDates: [$d]) {
    id privateCode transportMode
    estimatedCalls(date: $d) {
      quay { name stopPlace { name } }
      aimedArrivalTime expectedArrivalTime actualArrivalTime
      aimedDepartureTime expectedDepartureTime actualDepartureTime
      realtime cancellation
    }
  }
}';

$OUT_DIR = archive_dir('tog');

function gql(array $variables): array
{
    $last = null;
    for ($attempt = 0; $attempt <= 3; $attempt++) {
        try {
            $j = json_parse(http_get(JP_URL, [
                'body' => ['query' => Q, 'variables' => $variables],
                'headers' => ['ET-Client-Name: fly-tog-arkiv'],
                'retries' => 1, 'backoff' => 0, 'timeout' => 60,
            ]));
            if (!empty($j['errors']) && empty($j['data'])) {
                throw new RuntimeException($j['errors'][0]['message'] ?? 'GraphQL-feil');
            }
            return $j['data'] ?? [];
        } catch (Throwable $e) {
            $last = $e;
            if ($attempt < 3) {
                sleep(2 * ($attempt + 1));
            }
        }
    }
    throw $last;
}

function ymd(int $ts): string
{
    return (new DateTimeImmutable("@$ts"))->setTimezone(new DateTimeZone(TZ))->format('Y-m-d');
}
function oslo_hour(int $ts): int
{
    return (int) (new DateTimeImmutable("@$ts"))->setTimezone(new DateTimeZone(TZ))->format('G');
}
// «Hamar stasjon», «Hamar skysstasjon» (buss for tog) → «Hamar».
function short_name(?string $n): string
{
    return preg_replace('/ (jernbane|skys)?stasjon$/i', '', (string) $n);
}

// «2026-12-08T00:41:00+01:00» på driftsdøgn 2026-12-07 → «24:41».
function clock(?string $iso, string $day): ?string
{
    if (!$iso) {
        return null;
    }
    $date = substr($iso, 0, 10);
    [$h, $m] = array_map('intval', explode(':', substr($iso, 11, 5)));
    $extra = (int) js_round((parse_ms($date . 'T00:00:00Z') - parse_ms($day . 'T00:00:00Z')) / 864e5) * 24;
    return str_pad((string) ($h + $extra), 2, '0', STR_PAD_LEFT) . ':' . str_pad((string) $m, 2, '0', STR_PAD_LEFT);
}

function secs(string $a, string $b): float
{
    return js_round((parse_ms($a) - parse_ms($b)) / 1000);
}

function build_trip(array $sj, string $day, float $now): array
{
    $calls = $sj['estimatedCalls'];
    $n = count($calls);
    $stops = [];
    foreach ($calls as $i => $c) {
        $last = $i === $n - 1;
        $aim = $last ? $c['aimedArrivalTime'] : $c['aimedDepartureTime'];
        $exp = $last ? $c['expectedArrivalTime'] : $c['expectedDepartureTime'];
        $act = $last ? $c['actualArrivalTime'] : $c['actualDepartureTime'];
        $name = short_name(($c['quay']['stopPlace']['name'] ?? null) ?: ($c['quay']['name'] ?? ''));
        if (!empty($c['cancellation'])) {
            $stops[] = [$name, clock($aim, $day), null, 'x'];
            continue;
        }
        if ($act) {
            $stop = [$name, clock($aim, $day), secs($act, $aim), ''];
        } elseif (!empty($c['realtime']) && $exp && parse_ms($exp) < $now - 60e3) {
            // Passert uten faktisk tid: bruk forventet tid, merket «e».
            $stop = [$name, clock($aim, $day), secs($exp, $aim), 'e'];
        } else {
            $stop = [$name, clock($aim, $day), null, ''];
        }
        // Ankomstavvik på mellomstasjoner.
        if ($i > 0 && !$last && !empty($c['actualArrivalTime']) && !empty($c['aimedArrivalTime'])) {
            $stop[] = secs($c['actualArrivalTime'], $c['aimedArrivalTime']);
        }
        $stops[] = $stop;
    }
    return ['d' => $day, 'n' => $sj['privateCode'], 'm' => ($sj['transportMode'] ?? '') === 'bus' ? 'b' : 'r', 'p' => $stops];
}

// Flett inn ny tur: behold kjente forsinkelser som den nye kjøringen mangler,
// og la faktiske tider vinne over forventede.
function merge_trip(?array $prev, array $next): array
{
    if (!$prev) {
        return $next;
    }
    $byKey = [];
    foreach ($prev['p'] as $s) {
        $byKey[$s[0] . '@' . $s[1]] = $s;
    }
    $next['p'] = array_map(function ($s) use ($byKey) {
        $o = $byKey[$s[0] . '@' . $s[1]] ?? null;
        if (!$o || $s[3] === 'x') {
            return $s;
        }
        $r = array_slice($s, 0, 4);
        // Entur slipper sanntiden et par timer etter ankomst: behold kjent innstilling og kjente tider.
        if ($s[2] === null && $o[3] === 'x') {
            return $o;
        }
        if ($s[2] === null && $o[2] !== null) {
            $r = array_slice($o, 0, 4);
        } elseif ($s[3] === 'e' && $o[2] !== null && $o[3] === '') {
            $r = array_slice($o, 0, 4);
        }
        $arr = $s[4] ?? $o[4] ?? null;
        if ($arr !== null) {
            $r[] = $arr;
        }
        return $r;
    }, $next['p']);
    return $next;
}

$t = microtime(true);
$nowTs = (int) floor($t);
$now = $t * 1000;
// Dagens driftsdøgn, og gårsdagens de første timene etter midnatt
// (sene tog ankommer etter midnatt, og nattens kjøringer fanger dem).
$days = [ymd($nowTs)];
if (oslo_hour($nowTs) < 4) {
    array_unshift($days, ymd($nowTs - 86400));
}

$months = [];
$added = $changed = $total = 0;
foreach ($days as $day) {
    try {
        $d = gql(['d' => $day]);
    } catch (Throwable $e) {
        warn("$day: feil – " . $e->getMessage());
        continue;
    }
    $sjs = array_values(array_filter($d['serviceJourneys'] ?? [], fn($sj) => !empty($sj['estimatedCalls'])));
    $rt = count(array_filter($sjs, function ($sj) {
        foreach ($sj['estimatedCalls'] as $c) {
            if (!empty($c['realtime']) || !empty($c['actualDepartureTime']) || !empty($c['actualArrivalTime'])) {
                return true;
            }
        }
        return false;
    }));
    logline("$day: " . count($sjs) . " turer, $rt med sanntid");
    $month = substr($day, 0, 7);
    if (!isset($months[$month])) {
        $file = "$OUT_DIR/$month.json";
        $months[$month] = ['file' => $file, 'trips' => is_file($file) ? (json_parse(file_get_contents($file))['trips'] ?: []) : []];
    }
    foreach ($sjs as $sj) {
        $key = $day . '|' . preg_replace('/^VYG:ServiceJourney:/', '', $sj['id']);
        $prev = $months[$month]['trips'][$key] ?? null;
        $next = merge_trip($prev, build_trip($sj, $day, $now));
        $total++;
        if (!$prev) {
            $added++;
        } elseif (js_json($prev) !== js_json($next)) {
            $changed++;
        }
        $months[$month]['trips'][$key] = $next;
    }
}
if (!$total) {
    warn('Ingen data hentet – avbryter uten å skrive.');
    exit(1);
}

foreach ($months as $m) {
    // Sorter på driftsdøgn og planlagt avgang for lesbare diffs.
    $ent = [];
    foreach ($m['trips'] as $k => $v) {
        $ent[] = [(string) $k, $v];
    }
    $str = fn($x) => $x === null ? 'null' : (string) $x;
    usort($ent, fn($a, $b) => locale_compare($a[1]['d'], $b[1]['d'])
        ?: locale_compare($str($a[1]['p'][0][1] ?? null), $str($b[1]['p'][0][1] ?? null))
        ?: locale_compare($a[0], $b[0]));
    $lines = array_map(fn($e) => '  ' . js_str($e[0]) . ': ' . js_json($e[1]), $ent);
    write_atomic($m['file'], "{\"trips\": {\n" . implode(",\n", $lines) . "\n}}\n");
    logline("Skrev {$m['file']} (" . count($lines) . ' turer)');
}

// Indeksfil så nettsiden vet hvilke måneder som finnes.
$all = [];
foreach (scandir($OUT_DIR) as $f) {
    if (preg_match('/^\d{4}-\d{2}\.json$/', $f)) {
        $all[] = substr($f, 0, 7);
    }
}
sort($all);
write_atomic("$OUT_DIR/index.json", js_json(['updated' => iso_now($t), 'months' => $all]) . "\n");
logline("Nye: $added, endret: $changed");
