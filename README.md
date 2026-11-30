# fly
Info om flytider etc.

## heli.html – Sokkelhelikopter

Live kart og regularitetsmåling for helikoptertrafikken til/fra norsk sokkel.

- **Data:** Avinors åpne XmlFeed med `serviceType=E` (uten den parameteren er helikopterflyvningene utelatt). Operatører: CHC (HKS), Bristow (NOR), Lufttransport (LTR). Baser: SVG, BGO, FRO, KSU, HFT, BNN.
- **Historikk:** Avinor viser bare ca. ett døgn bakover. `.github/workflows/update-heli-data.yml` kjører `scripts/fetch-heli-data.js` hver halvtime og arkiverer til `data/heli/YYYY-MM.json`. NB: planlagte workflows kjører bare fra standard-branchen.
- **Installasjoner:** Avinor-kodene (f.eks. `1JS` = Johan Sverdrup, `2CI` = COSL Innovator) slås opp i Avinors tabell «Offshore Destinations» (https://xwiki.avinor.no/pages/viewpage.action?pageId=24151237), avskrevet til `data/heli/avinor-destinasjoner.txt`. Oppdater fila når Avinor legger til nye koder.
- **Posisjoner og feltoperatør:** `scripts/update-destinations.js` bygger `data/heli/installasjoner.json` daglig. Faste installasjoner: posisjon og operatør fra Sodir (ellers OurAirports / feltets operatør). Rigger, flotell og fartøy: AIS-posisjon fra Kystverket (Kystdatahuset, samme kilde som riggsporingen i `ncs-production`) – sanntid, ellers slutten av siste spor (enheten har ligget i ro siden) – og operatøren for innretningen eller brønnen enheten ligger ved, eller feltet i AIS-destinasjonen. MMSI fra `ncs-production/data/rig_ais.json`, AIS-navn eller Kystverkets fritekstsøk. Ellers pågående brønn (Sodir), aktiv riggkontrakt (`ncs-production/data/rig_contracts.json`) eller siste brønn. `data/heli/operator-overstyring.txt` går foran alt. Operatøren låses på flyvningen ved arkivering (`fo`), så historikken stemmer når rigger flytter.
- **Live posisjoner (valgfritt):** deploy `heli-worker.js` som Cloudflare Worker og åpne `heli.html?adsb=https://<worker>.workers.dev`. Uten den estimeres posisjonene ut fra rutetidene.
