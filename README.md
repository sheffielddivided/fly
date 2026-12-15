# fly
Info om flytider etc.

## heli.html – Helikoptertrafikk på norsk sokkel

Live kart og regularitetsmåling for helikoptertrafikken til/fra norsk sokkel.

- **Data:** Avinors åpne XmlFeed med `serviceType=E` (uten den parameteren er helikopterflyvningene utelatt). Operatører: CHC (HKS), Bristow (NOR), Lufttransport (LTR). Baser: SVG, BGO, FRO, KSU, HFT, BNN.
- **Historikk:** Avinor viser bare ca. ett døgn bakover, så flyvningene arkiveres. Arkivet samles nå på egen server (https://hokus.kbak.no) av `cron/fetch-heli-data.php` hvert kvarter, i `arkiv/heli/` (se `cron/README.md`). GitHub-workflowen `.github/workflows/update-heli-data.yml` (Node-skriptene, arkiv i `data/heli/`) er slått av siden 15.12.2026, men kan slås på igjen under Actions. `data/heli/` er GitHub-kopien og startpunkt hvis serverarkivet må gjenopprettes.
- **Installasjoner:** Avinor-kodene (f.eks. `1JS` = Johan Sverdrup, `2CI` = COSL Innovator) slås opp i Avinors tabell «Offshore Destinations» (https://xwiki.avinor.no/pages/viewpage.action?pageId=24151237), avskrevet til `data/heli/avinor-destinasjoner.txt`. Oppdater fila når Avinor legger til nye koder.
- **Posisjoner og feltoperatør:** `scripts/update-destinations.js` bygger `data/heli/installasjoner.json` daglig. Faste installasjoner: posisjon og operatør fra Sodir (ellers OurAirports / feltets operatør). Rigger, flotell og fartøy: AIS-posisjon fra Kystverket (Kystdatahuset, samme kilde som riggsporingen i `ncs-production`) – sanntid, ellers slutten av siste spor (enheten har ligget i ro siden) – og operatøren for innretningen eller brønnen enheten ligger ved, eller feltet i AIS-destinasjonen. MMSI fra `ncs-production/data/rig_ais.json`, AIS-navn eller Kystverkets fritekstsøk. Ellers pågående brønn (Sodir), aktiv riggkontrakt (`ncs-production/data/rig_contracts.json`) eller siste brønn. `data/heli/operator-overstyring.txt` går foran alt. Operatøren låses på flyvningen ved arkivering (`fo`), så historikken stemmer når rigger flytter.
- **Vær:** `cron/fetch-vaer-data.php` arkiverer målt bølgehøyde, vindkast og middelvind fra plattformene (MET Norge, Frost, CC BY 4.0) hver time til `arkiv/vaer/YYYY-MM.json`, med historikk fra 29.11.2026 i `data/vaer/`. Grunnlag for å se regularitet mot vær.
- **Egen server (PHP):** `cron/fetch-heli-data.php` og `cron/update-destinations.php` er PHP-utgaver av de to Node-skriptene. De skriver samme format til `arkiv/heli/` (utenfor Git), og `heli.html` leser derfra når mappa finnes. Se `cron/README.md` for oppsett i Plesk med Git-speiling.
- **Live posisjoner (valgfritt):** deploy `heli-worker.js` som Cloudflare Worker og åpne `heli.html?adsb=https://<worker>.workers.dev`. Uten den estimeres posisjonene ut fra rutetidene.

## tog.html – RE10 Drammen–Oslo S–Lillehammer

Live status og punktlighet for Vys regiontog RE10, rett fra Enturs åpne API-er (uten nøkkel, CORS åpent – ingen proxy trengs).

- **Data:** Entur Journey Planner v3 (`serviceJourneys(lines:["VYG:Line:RE10"])` med `estimatedCalls`): planlagte, forventede og faktiske tider per stopp, innstillinger, belegg og avviksmeldinger. Linjegeometri fra `pointsOnLink`. Togposisjoner (GPS, forsinkelse) fra Entur Vehicle Positions (`vehicles(lineRef:…)`).
- **Definisjoner:** Punktlighet = andel tog fremme ved endestasjon innen 3:59. Regularitet = andel avganger som ikke er helt/delvis innstilt. Buss for tog (`railReplacementBus`, vanlig i helger) holdes utenfor.
- **Min strekning:** «Fra»/«Til»-valg (f.eks. `tog.html?fra=Hamar&til=Lysaker`, `&begge=0` for bare én retning) kutter alle turer til reisen din: tavle, nøkkeltall (inkl. neste avgang), grafer og historikk regner avgang fra «Fra» og ankomst på «Til». Valget huskes i nettleseren.
- **Sanntid forsvinner:** Entur slipper sanntiden for et tog ca. 1,5–2 timer etter ankomst. Siden fyller da inn fra arkivet (også for «I går»), og tog uten sanntid over en time etter planlagt ankomst vises som «Uten sanntid».
- **Historikk:** Entur har bare sanntid for dagens driftsdøgn. `cron/fetch-tog-data.php` kjører hvert 10. minutt på egen server (https://hokus.kbak.no/tog.html) og arkiverer til `arkiv/tog/YYYY-MM.json` (se `cron/README.md`); GitHub-workflowen `.github/workflows/update-tog-data.yml` (Node, `data/tog/`) er slått av siden 15.12.2026, men kan slås på igjen under Actions (per tur: stopp, planlagt tid, forsinkelse i sekunder, flagg `x` = innstilt / `e` = bare forventet tid). En kjent faktisk tid overskrives aldri. «Over tid»-delen av siden bruker bare avsluttede driftsdøgn.
