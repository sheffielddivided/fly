#!/usr/bin/env node
// Arkiverer sanntidsdata for Vys regiontog RE10 (Drammen–Oslo S–Lillehammer)
// fra Enturs åpne Journey Planner v3.
//
// Entur har bare sanntid for dagens driftsdøgn, så for å kunne vise
// punktlighet over tid må vi ta vare på dataene selv. Skriptet kjøres jevnlig
// av .github/workflows/update-tog-data.yml og fletter turene inn i
// data/tog/YYYY-MM.json (én fil per måned, nøkkel = driftsdøgn|tur-id).
//
// Per tur lagres hvert stopp som [stasjon, planlagt tid, forsinkelse i
// sekunder, flagg]. Planlagt tid er «HH:MM» regnet fra driftsdøgnets midnatt,
// så tog etter midnatt får f.eks. «24:41». Forsinkelsen er avgang, unntatt ved
// endestasjonen der den er ankomst. Flagg: «x» = stoppet innstilt,
// «e» = bare forventet tid (Entur meldte aldri faktisk tid). Mellomstasjoner
// med faktisk ankomsttid får et femte felt: ankomstavvik i sekunder (brukes
// når siden filtrerer på en strekning som slutter der). En faktisk tid
// overskrives aldri av en senere kjøring som mangler den.
//
// Krever Node 18+ (global fetch). Ingen npm-avhengigheter.

const fs = require('fs');
const path = require('path');

const LINE = 'VYG:Line:RE10';
const JP_URL = 'https://api.entur.io/journey-planner/v3/graphql';
const OUT_DIR = path.join('data', 'tog');
const TZ = 'Europe/Oslo';

const Q = `query($d: Date!) {
  serviceJourneys(lines: ["${LINE}"], activeDates: [$d]) {
    id privateCode transportMode
    estimatedCalls(date: $d) {
      quay { name stopPlace { name } }
      aimedArrivalTime expectedArrivalTime actualArrivalTime
      aimedDepartureTime expectedDepartureTime actualDepartureTime
      realtime cancellation
    }
  }
}`;

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function gql(variables, attempt = 0) {
  try {
    const res = await fetch(JP_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'ET-Client-Name': 'fly-tog-arkiv' },
      body: JSON.stringify({ query: Q, variables }),
    });
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    const j = await res.json();
    if (j.errors && !j.data) throw new Error(j.errors[0].message);
    return j.data;
  } catch (e) {
    if (attempt >= 3) throw e;
    await sleep(2000 * (attempt + 1));
    return gql(variables, attempt + 1);
  }
}

const ymd = (d) => new Intl.DateTimeFormat('sv-SE', { timeZone: TZ }).format(d);
const osloHour = (d) => +new Intl.DateTimeFormat('en-GB', { timeZone: TZ, hour: '2-digit', hourCycle: 'h23' }).format(d);
// «Hamar stasjon», «Hamar skysstasjon» (buss for tog) → «Hamar».
const shortName = (n) => String(n || '').replace(/ (jernbane|skys)?stasjon$/i, '');

// «2026-12-08T00:41:00+01:00» på driftsdøgn 2026-12-07 → «24:41».
function clock(iso, day) {
  if (!iso) return null;
  const date = iso.slice(0, 10), [h, m] = iso.slice(11, 16).split(':').map(Number);
  const extra = Math.round((Date.parse(date + 'T00:00:00Z') - Date.parse(day + 'T00:00:00Z')) / 864e5) * 24;
  return String(h + extra).padStart(2, '0') + ':' + String(m).padStart(2, '0');
}

function buildTrip(sj, day, now) {
  const calls = sj.estimatedCalls;
  const stops = calls.map((c, i) => {
    const last = i === calls.length - 1;
    const aim = last ? c.aimedArrivalTime : c.aimedDepartureTime;
    const exp = last ? c.expectedArrivalTime : c.expectedDepartureTime;
    const act = last ? c.actualArrivalTime : c.actualDepartureTime;
    const name = shortName(c.quay.stopPlace?.name || c.quay.name);
    if (c.cancellation) return [name, clock(aim, day), null, 'x'];
    let stop;
    if (act) stop = [name, clock(aim, day), Math.round((Date.parse(act) - Date.parse(aim)) / 1000), ''];
    // Passert uten faktisk tid: bruk forventet tid, merket «e».
    else if (c.realtime && exp && Date.parse(exp) < now - 60e3) stop = [name, clock(aim, day), Math.round((Date.parse(exp) - Date.parse(aim)) / 1000), 'e'];
    else stop = [name, clock(aim, day), null, ''];
    // Ankomstavvik på mellomstasjoner.
    if (i > 0 && !last && c.actualArrivalTime && c.aimedArrivalTime) stop.push(Math.round((Date.parse(c.actualArrivalTime) - Date.parse(c.aimedArrivalTime)) / 1000));
    return stop;
  });
  return { d: day, n: sj.privateCode, m: sj.transportMode === 'bus' ? 'b' : 'r', p: stops };
}

// Flett inn ny tur: behold kjente forsinkelser som den nye kjøringen mangler,
// og la faktiske tider vinne over forventede.
function merge(prev, next) {
  if (!prev) return next;
  const byKey = new Map(prev.p.map((s) => [s[0] + '@' + s[1], s]));
  next.p = next.p.map((s) => {
    const o = byKey.get(s[0] + '@' + s[1]);
    if (!o || s[3] === 'x') return s;
    let r = s.slice(0, 4);
    // Entur slipper sanntiden et par timer etter ankomst: behold kjent innstilling og kjente tider.
    if (s[2] == null && o[3] === 'x') return o;
    if (s[2] == null && o[2] != null) r = o.slice(0, 4);
    else if (s[3] === 'e' && o[2] != null && o[3] === '') r = o.slice(0, 4);
    const arr = s[4] ?? o[4];
    return arr != null ? [...r, arr] : r;
  });
  return next;
}

function loadMonth(month) {
  const file = path.join(OUT_DIR, `${month}.json`);
  if (!fs.existsSync(file)) return { file, data: { trips: {} } };
  return { file, data: JSON.parse(fs.readFileSync(file, 'utf8')) };
}

async function main() {
  fs.mkdirSync(OUT_DIR, { recursive: true });
  const nowD = new Date(), now = nowD.getTime();
  // Dagens driftsdøgn, og gårsdagens de første timene etter midnatt
  // (sene tog ankommer etter midnatt, og nattens kjøringer fanger dem).
  const days = [ymd(nowD)];
  if (osloHour(nowD) < 4) days.unshift(ymd(new Date(now - 864e5)));

  const months = new Map();
  let added = 0, changed = 0, total = 0;
  for (const day of days) {
    let d;
    try { d = await gql({ d: day }); } catch (e) { console.error(`${day}: feil – ${e.message}`); continue; }
    const sjs = (d.serviceJourneys || []).filter((sj) => sj.estimatedCalls?.length);
    const rt = sjs.filter((sj) => sj.estimatedCalls.some((c) => c.realtime || c.actualDepartureTime || c.actualArrivalTime)).length;
    console.log(`${day}: ${sjs.length} turer, ${rt} med sanntid`);
    const month = day.slice(0, 7);
    if (!months.has(month)) months.set(month, loadMonth(month));
    const store = months.get(month).data.trips;
    for (const sj of sjs) {
      const key = `${day}|${sj.id.replace(/^VYG:ServiceJourney:/, '')}`;
      const prev = store[key];
      const next = merge(prev, buildTrip(sj, day, now));
      total++;
      if (!prev) added++;
      else if (JSON.stringify(prev) !== JSON.stringify(next)) changed++;
      store[key] = next;
    }
  }
  if (!total) {
    console.error('Ingen data hentet – avbryter uten å skrive.');
    process.exit(1);
  }

  for (const [, { file, data }] of months) {
    // Sorter på driftsdøgn og planlagt avgang for lesbare diffs.
    const ent = Object.entries(data.trips).sort((a, b) =>
      a[1].d.localeCompare(b[1].d) || String(a[1].p[0][1]).localeCompare(String(b[1].p[0][1])) || a[0].localeCompare(b[0]));
    const lines = ent.map(([k, v]) => `  ${JSON.stringify(k)}: ${JSON.stringify(v)}`);
    fs.writeFileSync(file, `{"trips": {\n${lines.join(',\n')}\n}}\n`);
    console.log(`Skrev ${file} (${lines.length} turer)`);
  }

  // Indeksfil så nettsiden vet hvilke måneder som finnes.
  const all = fs.readdirSync(OUT_DIR).filter((f) => /^\d{4}-\d{2}\.json$/.test(f)).map((f) => f.slice(0, 7)).sort();
  fs.writeFileSync(path.join(OUT_DIR, 'index.json'), JSON.stringify({ updated: nowD.toISOString(), months: all }) + '\n');
  console.log(`Nye: ${added}, endret: ${changed}`);
}

main().catch((e) => { console.error(e); process.exit(1); });
