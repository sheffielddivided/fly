# fly
Info om flytider etc.

## heli.html – Sokkelhelikopter

Live kart og regularitetsmåling for helikoptertrafikken til/fra norsk sokkel.

- **Data:** Avinors åpne XmlFeed med `serviceType=E` (uten den parameteren er helikopterflyvningene utelatt). Operatører: CHC (HKS), Bristow (NOR), Lufttransport (LTR). Baser: SVG, BGO, FRO, KSU, HFT, BNN.
- **Historikk:** Avinor viser bare ca. ett døgn bakover. `.github/workflows/update-heli-data.yml` kjører `scripts/fetch-heli-data.js` hver halvtime og arkiverer til `data/heli/YYYY-MM.json`. NB: planlagte workflows kjører bare fra standard-branchen.
- **Installasjoner:** `data/heli/installasjoner.json` (fra OurAirports). Avinor-koden `1JS` tilsvarer ICAO `ENJS` (Johan Sverdrup) – sifferet ignoreres. Ukjente koder (ofte flyttbare rigger) kan legges til for hånd.
- **Live posisjoner (valgfritt):** deploy `heli-worker.js` som Cloudflare Worker og åpne `heli.html?adsb=https://<worker>.workers.dev`. Uten den estimeres posisjonene ut fra rutetidene.
