<?php
// Lager (eller bytter) nøkkelen webcron.php krever, og skriver ut adressene
// som en ekstern planlegger skal kalle. Kjør én gang, f.eks. med «Run now»
// på en planlagt oppgave i Plesk:  php hokus.kbak.no/cron/ny-webcron-nokkel.php

declare(strict_types=1);
require __DIR__ . '/lib.php';

$key = bin2hex(random_bytes(24));
$file = __DIR__ . '/webcron-key.txt';
if (file_put_contents($file, $key . "\n") === false) {
    warn("Klarte ikke å skrive $file");
    exit(1);
}
@chmod($file, 0640);
logline("Ny nøkkel lagret i $file. Adresser for planleggeren:");
foreach (['tog' => 'hvert 10. min', 'heli' => 'hvert 15. min', 'adsb' => 'hvert 5. min', 'vaer' => 'hver time', 'destinasjoner' => 'en gang i døgnet'] as $job => $when) {
    logline("  https://hokus.kbak.no/webcron.php?job=$job&key=$key   ($when)");
}
