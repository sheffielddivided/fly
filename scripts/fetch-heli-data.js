#!/usr/bin/env node
// Arkiverer offshore-helikopterflyvninger fra Avinors åpne XML-feed.
//
// Avinors feed viser bare ca. ett døgn bakover, så for å kunne måle
// regularitet over tid må vi ta vare på dataene selv. Skriptet kjøres jevnlig
// av .github/workflows/update-heli-data.yml og fletter nye/oppdaterte
// flyvninger inn i data/heli/YYYY-MM.json (én fil per måned, nøkkel = Avinors
// uniqueID). Siste kjente status vinner, så en flyvning som først har «Ny tid»
// og senere «Avreist» eller «Innstilt» blir stående med den endelige statusen.
//
// Nøkkelen er parameteren serviceType=E: uten den utelater Avinor
// helikopterflyvningene helt. Se https://partner.avinor.no/tjenester/flydata/
//
// Krever Node 18+ (global fetch). Ingen npm-avhengigheter.

const fs = require('fs');
const path = require('path');

// Helikopterbasene med offshoretrafikk.
const BASES = ['SVG', 'BGO', 'FRO', 'KSU', 'HFT', 'BNN'];
// Operatører: HKS = CHC Helikopter Service, NOR = Bristow Norway,
// LTR = Lufttransport. («NO» er duplikater av NOR-flyvninger og hoppes over.)
const OPERATORS = new Set(['HKS', 'NOR', 'LTR']);
const FEED = 'https://asrv.avinor.no/XmlFeed/v1.0';
const OUT_DIR = path.join('data', 'heli');
const DEST_FILE = path.join(OUT_DIR, 'installasjoner.json');

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function fetchText(url, attempt = 0) {
  try {
    const res = await fetch(url, { headers: { 'User-Agent': 'heli-regularitet/1.0' } });
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    // Avinor leverer ISO-8859-1.
    return new TextDecoder('iso-8859-1').decode(await res.arrayBuffer());
  } catch (e) {
    if (attempt >= 3) throw e;
    await sleep(2000 * (attempt + 1));
    return fetchText(url, attempt + 1);
  }
}

const tag = (xml, name) => {
  const m = xml.match(new RegExp(`<${name}>([^<]*)</${name}>`));
  return m ? m[1] : null;
};

// Offshore-installasjoner har koder som starter med et siffer (f.eks. 1JS).
const isOffshore = (code) => /^\d/.test(code);

function parseFlights(xml, base) {
  const out = [];
  for (const m of xml.matchAll(/<flight uniqueID="(\d+)">([\s\S]*?)<\/flight>/g)) {
    const [, id, body] = m;
    const op = tag(body, 'airline');
    if (!OPERATORS.has(op)) continue;
    const dir = tag(body, 'arr_dep');
    const airport = tag(body, 'airport');
    const via = (tag(body, 'via_airport') || '').split(',').filter(Boolean);
    // Rute sett fra basen: installasjoner + ev. annen base/flyplass.
    const route = [...via];
    if (airport && airport !== base && !route.includes(airport)) {
      if (dir === 'D') route.push(airport); else route.unshift(airport);
    }
    if (!route.some(isOffshore)) continue; // f.eks. Bodø–Værøy
    const st = body.match(/<status code="(\w)"(?: time="([^"]+)")?/);
    out.push({
      id: `${base}:${dir}:${id}`,
      fl: tag(body, 'flight_id'),
      op,
      b: base,
      d: dir,
      st: tag(body, 'schedule_time'),
      r: route,
      s: st ? st[1] : null,
      t: st && st[2] ? st[2] : null,
    });
  }
  return out;
}

// Avinor-kode → feltoperatør, fra data/heli/installasjoner.json.
let DEST = {};
try { DEST = JSON.parse(fs.readFileSync(DEST_FILE, 'utf8')).codes || {}; } catch { /* ingen fil ennå */ }
const fieldOps = (route) => [...new Set(route.map((c) => DEST[c] && DEST[c].op).filter(Boolean))];

function loadMonth(month) {
  const file = path.join(OUT_DIR, `${month}.json`);
  if (!fs.existsSync(file)) return { file, data: { flights: {} } };
  return { file, data: JSON.parse(fs.readFileSync(file, 'utf8')) };
}

async function main() {
  fs.mkdirSync(OUT_DIR, { recursive: true });
  const now = new Date().toISOString();
  const seen = [];
  for (const base of BASES) {
    const url = `${FEED}?airport=${base}&TimeFrom=36&TimeTo=24&serviceType=E`;
    try {
      const xml = await fetchText(url);
      const fl = parseFlights(xml, base);
      console.log(`${base}: ${fl.length} offshore-flyvninger`);
      seen.push(...fl);
    } catch (e) {
      console.error(`${base}: feil – ${e.message}`);
    }
    await sleep(500);
  }
  if (!seen.length) {
    console.error('Ingen data hentet – avbryter uten å skrive.');
    process.exit(1);
  }

  const months = new Map();
  let added = 0, changed = 0;
  for (const f of seen) {
    // Ad hoc-flyvninger kan mangle planlagt tid; bruk statustiden.
    if (!f.st) { if (!f.t) continue; f.st = f.t; f.adhoc = 1; }
    const month = f.st.slice(0, 7);
    if (!months.has(month)) months.set(month, loadMonth(month));
    const store = months.get(month).data.flights;
    const prev = store[f.id];
    const rec = { ...f };
    delete rec.id;
    // Feltoperatør(er) for destinasjonene, låst ved første arkivering så
    // historikken stemmer selv om en rigg senere bytter operatør.
    const ops = fieldOps(rec.r);
    if (prev && prev.fo && prev.fo.length >= ops.length) rec.fo = prev.fo;
    else if (ops.length) rec.fo = ops;
    if (!prev) {
      store[f.id] = { ...rec, fs: now };
      added++;
      continue;
    }
    // Behold en endelig status hvis feeden senere skulle miste den.
    const finalPrev = prev.s === 'A' || prev.s === 'D' || prev.s === 'C';
    if (finalPrev && !rec.s) { rec.s = prev.s; rec.t = prev.t; }
    // Behold første planlagte tid som «opprinnelig plan» hvis den endres.
    if (prev.st !== rec.st) rec.st0 = prev.st0 || prev.st;
    else if (prev.st0) rec.st0 = prev.st0;
    const next = { ...rec, fs: prev.fs };
    if (JSON.stringify(next) !== JSON.stringify(prev)) changed++;
    store[f.id] = next;
  }

  for (const [month, { file, data }] of months) {
    // Sorter på planlagt tid for lesbare diffs.
    data.flights = Object.fromEntries(
      Object.entries(data.flights).sort((a, b) => a[1].st.localeCompare(b[1].st) || a[0].localeCompare(b[0]))
    );
    const lines = Object.entries(data.flights).map(([k, v]) => `  ${JSON.stringify(k)}: ${JSON.stringify(v)}`);
    fs.writeFileSync(file, `{"flights": {\n${lines.join(',\n')}\n}}\n`);
    console.log(`Skrev ${file} (${lines.length} flyvninger)`);
  }

  // Indeksfil så nettsiden vet hvilke måneder som finnes.
  const all = fs.readdirSync(OUT_DIR).filter((f) => /^\d{4}-\d{2}\.json$/.test(f)).map((f) => f.slice(0, 7)).sort();
  fs.writeFileSync(path.join(OUT_DIR, 'index.json'), JSON.stringify({ updated: now, months: all }) + '\n');
  console.log(`Nye: ${added}, endret: ${changed}`);
}

main().catch((e) => { console.error(e); process.exit(1); });
