# fly
Info om flytider etc.

## heli.html – Sokkelhelikopter

Live kart og regularitetsmåling for helikoptertrafikken til/fra norsk sokkel.

- **Data:** Avinors åpne XmlFeed med `serviceType=E` (uten den parameteren er helikopterflyvningene utelatt). Operatører: CHC (HKS), Bristow (NOR), Lufttransport (LTR). Baser: SVG, BGO, FRO, KSU, HFT, BNN.
- **Historikk:** Avinor viser bare ca. ett døgn bakover. `.github/workflows/update-heli-data.yml` kjører `scripts/fetch-heli-data.js` hver halvtime og arkiverer til `data/heli/YYYY-MM.json`. NB: planlagte workflows kjører bare fra standard-branchen.
- **Installasjoner:** `data/heli/installasjoner.json` (OurAirports + Sodir). Avinor-koden `1JS` tilsvarer som regel ICAO `ENJS` (Johan Sverdrup) – sifferet ignoreres. Offisiell liste over ICAO-koder: AIP Norge GEN 2.4. Koder uten ICAO-kode (rigger, flotell) legges under `codes` med eksakt Avinor-kode.
- **Rigger:** koder med `sodir`-felt får posisjon fra riggens siste brønn i Sodirs åpne brønndata, oppdatert daglig av `scripts/update-rig-positions.js`.
- **Live posisjoner (valgfritt):** deploy `heli-worker.js` som Cloudflare Worker og åpne `heli.html?adsb=https://<worker>.workers.dev`. Uten den estimeres posisjonene ut fra rutetidene.
