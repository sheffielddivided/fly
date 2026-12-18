# Helikopter- og togsiden på egen server (PHP + cron)

PHP-utgaver av `scripts/fetch-heli-data.js`, `scripts/update-destinations.js` og
`scripts/fetch-tog-data.js`, pluss værjobben `fetch-vaer-data.php`. De skriver de samme filene som Node-skriptene, men til
`arkiv/heli/` og `arkiv/tog/` i stedet for `data/heli/` og `data/tog/`. Krever PHP 8.1+ med `curl` og `mbstring` (standard i Plesk).
Ingen Node, ingen database.

## Hvorfor arkiv/

Koden speiles fra GitHub med Git-funksjonen i Plesk. `arkiv/` finnes ikke i repoet
(står i `.gitignore`), så en utrulling rører den aldri. `heli.html` og `tog.html`
leser `arkiv/…` når den finnes, ellers `data/…` (GitHub-utgaven).

Første kjøring lager `arkiv/heli/` eller `arkiv/tog/` og fyller den med arkivet fra
`data/heli/` eller `data/tog/`.
Destinasjonstabellen og operatøroverstyringene (`data/heli/*.txt`) leses fortsatt
fra repoet, så endringer i dem kommer med neste utrulling.

## Git i Plesk

Websites & Domains → Git → Add Repository:

- Remote repository: `https://github.com/sheffielddivided/fly.git`, branch `main`
- Deployment mode: automatic, deployment path: `httpdocs`
- Legg webhook-adressen Plesk viser inn i GitHub: repoet → Settings → Webhooks →
  Add webhook (Content type: `application/json`, «Just the push event»).

## Planlagte oppgaver i Plesk

Websites & Domains → Scheduled Tasks → Add Task → «Run a command»:

| Hva | Kommando | Når (cron) |
| --- | --- | --- |
| Flydata fra Avinor | `/opt/plesk/php/8.3/bin/php httpdocs/cron/fetch-heli-data.php` | `*/15 * * * *` |
| Installasjoner/AIS | `/opt/plesk/php/8.3/bin/php httpdocs/cron/update-destinations.php` | `7 4 * * *` |
| Tog RE10 fra Entur | `/opt/plesk/php/8.3/bin/php httpdocs/cron/fetch-tog-data.php` | `*/10 * * * *` |
| Vær fra MET Frost | `/opt/plesk/php/8.3/bin/php httpdocs/cron/fetch-vaer-data.php` | `23 * * * *` |
| Helikoptre fra ADS-B (test) | `/opt/plesk/php/8.3/bin/php httpdocs/cron/fetch-adsb-log.php` | `*/5 * * * *` |

Entur slipper sanntiden for en togtur et par timer etter ankomst, så togjobben
må kjøre ofte for at arkivet skal få med faktiske tider.

Bytt `8.3` med PHP-versjonen domenet bruker (PHP Settings). Bruk full sti
(`/var/www/vhosts/<domene>/httpdocs/cron/...`) hvis Plesk krever det.
Velg «Notify: Errors only» for å få e-post når noe feiler.

## Værjobben (MET Frost)

`fetch-vaer-data.php` henter målt signifikant bølgehøyde, vindkast og middelvind fra
rundt 45 plattformer på sokkelen og lagrer største verdi per time i
`arkiv/vaer/ÅÅÅÅ-MM.json` (formatet står øverst i skriptet). Hver kjøring henter de
siste 6 timene på nytt, så timesjobben tåler at Frost publiserer sent eller at en
kjøring faller ut. Stasjonslista (`arkiv/vaer/stasjoner.json`) oppdateres en gang i
døgnet. Første kjøring kopierer historikken fra `data/vaer/` (fra 29.11.2026).

Jobben trenger klient-ID-en fra https://frost.met.no/auth/requestCredentials.html
(client secret trengs ikke). Legg den alene på én linje i fila
`frost-client-id.txt` i **hjemmemappa til domenet**, altså mappa *over*
nettstedsmappa (ved siden av `hokus.kbak.no/` i Filbehandling). Der er den
utenfor nettstedet og utenfor Git. Går ikke det, kan fila ligge i `cron/`, som er
stengt for nettlesere (`cron/.htaccess`) og står i `.gitignore`. Miljøvariabelen
`FROST_CLIENT_ID` går foran begge.

Historikk for en periode hentes med `--fra`:
`php cron/fetch-vaer-data.php --fra=2026-11-29` (tar noen minutter).

Dataene er MET Norges og lisensiert CC BY 4.0: siden må kreditere «MET Norge».

## ADS-B-loggen (test)

`fetch-adsb-log.php` spør adsb.lol (ODbL) hvert 5. minutt om helikoptre innen 250 nm
fra fire punkter på sokkelen og lagrer norske offshorehelikoptre (LN-registrering
eller kallesignal HKS/NOR/LTR) med type, registrering, kallesignal og posisjon i
`arkiv/adsb/ÅÅÅÅ-MM-DD.json`. Formålet er å finne helikoptertype per flyvning, som
Avinor ikke oppgir. Etter et par uker sjekkes hvor mange avganger som kan kobles
(kallesignal og tid mot Avinors flightnummer) før noe vises på siden. Ingen nøkkel
trengs. adsb.lol svarer 429 ved tette spørringer, så skriptet venter litt mellom
punktene; et punkt som feiler, gir bare en advarsel.

## Merknader

- `HELI_DATA_DIR` / `TOG_DATA_DIR` / `VAER_DATA_DIR` / `ADSB_DATA_DIR` peker til en annen mappe (brukes ved testing).
- To kjøringer av samme skript kan ikke gå samtidig (låsefil).
- Kjører Plesk cron i chroot (stier som `/hokus.kbak.no/...`), mangler serverens
  rotsertifikater. Da brukes `cron/cacert.pem` (Mozillas liste fra
  https://curl.se/ca/cacert.pem) – oppdater den av og til.
- Ta med `httpdocs/arkiv` i Plesk-backupen – arkivet kan ikke hentes på nytt.

## Når planlagte oppgaver ikke kjører: webcron.php

Hvis Plesk ikke vil aktivere de planlagte oppgavene, kan jobbene startes utenfra
via `webcron.php` i rota av nettstedet:

1. Lag en nøkkel: kjør `php hokus.kbak.no/cron/ny-webcron-nokkel.php` én gang
   (f.eks. «Run now» på en planlagt oppgave). Den skriver nøkkelen til
   `cron/webcron-key.txt` (ikke i Git) og skriver ut adressene som skal kalles.
2. La en ekstern planlegger kalle adressene, f.eks. en Plesk-oppgave av typen
   «Fetch a URL» på et annet abonnement, WordPress-cron eller cron-job.org:

| Jobb | Adresse | Hyppighet |
|---|---|---|
| Tog | `webcron.php?job=tog&key=…` | hvert 10. min |
| Helikopter | `webcron.php?job=heli&key=…` | hvert 15. min |
| ADS-B | `webcron.php?job=adsb&key=…` | hvert 5. min |
| Vær | `webcron.php?job=vaer&key=…` | hver time |
| Destinasjoner | `webcron.php?job=destinasjoner&key=…` | én gang i døgnet |

Nøkkelen kan også sendes i headeren `X-Cron-Key` i stedet for i adressen.
Uten riktig nøkkel svarer siden 403. En jobb som allerede kjører, hoppes over.
