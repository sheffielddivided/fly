# Helikopter- og togsiden på egen server (PHP + cron)

PHP-utgaver av `scripts/fetch-heli-data.js`, `scripts/update-destinations.js` og
`scripts/fetch-tog-data.js`. De skriver de samme filene som Node-skriptene, men til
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

Entur slipper sanntiden for en togtur et par timer etter ankomst, så togjobben
må kjøre ofte for at arkivet skal få med faktiske tider.

Bytt `8.3` med PHP-versjonen domenet bruker (PHP Settings). Bruk full sti
(`/var/www/vhosts/<domene>/httpdocs/cron/...`) hvis Plesk krever det.
Velg «Notify: Errors only» for å få e-post når noe feiler.

## Merknader

- `HELI_DATA_DIR` / `TOG_DATA_DIR` peker til en annen mappe (brukes ved testing).
- To kjøringer av samme skript kan ikke gå samtidig (låsefil).
- Kjører Plesk cron i chroot (stier som `/hokus.kbak.no/...`), mangler serverens
  rotsertifikater. Da brukes `cron/cacert.pem` (Mozillas liste fra
  https://curl.se/ca/cacert.pem) – oppdater den av og til.
- Ta med `httpdocs/arkiv` i Plesk-backupen – arkivet kan ikke hentes på nytt.
