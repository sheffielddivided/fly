<?php
// Starter én cron-jobb via HTTP, for når Plesks planlagte oppgaver ikke kjører.
// En ekstern planlegger (cron-job.org, en Plesk-oppgave av typen «Fetch a URL»
// på et annet domene, e.l.) kaller f.eks.
//
//   https://hokus.kbak.no/webcron.php?job=tog&key=<nøkkel>
//
// Nøkkelen kan også sendes i headeren X-Cron-Key. Den lages med
// «php cron/ny-webcron-nokkel.php» og ligger i cron/webcron-key.txt (ikke i Git,
// og cron/ er stengt for nettlesere).

$JOBS = [
    'tog' => 'fetch-tog-data.php',
    'heli' => 'fetch-heli-data.php',
    'vaer' => 'fetch-vaer-data.php',
    'adsb' => 'fetch-adsb-log.php',
    'destinasjoner' => 'update-destinations.php',
];

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$want = '';
foreach ([dirname(__DIR__) . '/webcron-key.txt', __DIR__ . '/cron/webcron-key.txt'] as $f) {
    if (is_file($f)) {
        $want = trim((string) file_get_contents($f));
        break;
    }
}
$got = (string) ($_SERVER['HTTP_X_CRON_KEY'] ?? $_GET['key'] ?? '');
if (strlen($want) < 20 || !hash_equals($want, $got)) {
    http_response_code(403);
    exit("Ingen tilgang.\n");
}
$job = (string) ($_GET['job'] ?? '');
if (!isset($JOBS[$job])) {
    http_response_code(400);
    exit('Ukjent jobb. Gyldige: ' . implode(', ', array_keys($JOBS)) . "\n");
}

// Fullfør jobben selv om planleggeren gir opp å vente på svaret.
ignore_user_abort(true);
@set_time_limit(0);
define('WEBCRON', true);
$argv = [$JOBS[$job]];
$argc = 1;
echo '[' . gmdate('Y-m-d\TH:i:s\Z') . "] $job\n";
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        echo "FEIL: {$e['message']}\n";
    }
});
try {
    require __DIR__ . '/cron/' . $JOBS[$job];
} catch (Throwable $e) {
    http_response_code(500);
    echo 'FEIL: ' . $e->getMessage() . "\n";
}
