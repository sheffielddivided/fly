#!/usr/bin/env node
// Bygger data/heli/installasjoner.json: navn, posisjon og feltoperatør for hver
// offshore-destinasjonskode som brukes i Avinors flydata (f.eks. 1JS, 2CI).
//
// Kilder:
//  - data/heli/avinor-destinasjoner.txt – avskrift av Avinors tabell
//    «Offshore Destinations» (kode → navn + ICAO-/Bristow-kode).
//  - Sodir faktasider (NLOD): faste innretninger, felt og brønnbaner.
//  - Kystverkets åpne AIS (Kystdatahuset): dagens posisjon for rigger,
//    flotell og fartøy – samme kilde som riggsporingen i ncs-production.
//  - ncs-production/data/rig_contracts.json: riggkontrakter (kunde og periode).
//  - OurAirports (public domain): reserve for ICAO-koder Sodir ikke dekker.
//
// Faste installasjoner (ICAO EN..):
//  posisjon fra Sodir-innretningen (SODIR_NAME eller entydig navnematch),
//  ellers OurAirports; operatør fra innretningen, ellers feltet med samme navn.
//
// Flyttbare enheter (Bristow-koder X..), i prioritert rekkefølge:
//  1. AIS-posisjon i dag. Ligger enheten innen NEAR_KM fra en innretning eller
//     en nylig brønn, er operatøren til den innretningen/brønnen operatør.
//  2. Pågående brønn hos Sodir (startet, ikke avsluttet) → brønnens operatør.
//  3. Aktiv fast kontrakt i ncs-production → kunden.
//  4. Siste brønn hos Sodir (maks MAX_WELL_AGE_DAYS gammel) → dens operatør.
//
// data/heli/operator-overstyring.txt går foran alt (manuell operatør).
//
// Kjøres daglig av .github/workflows/update-heli-data.yml.
// Krever Node 18+. Ingen npm-avhengigheter.

const fs = require('fs');
const path = require('path');

const DIR = path.join('data', 'heli');
const OUT = path.join(DIR, 'installasjoner.json');
const TABLE = path.join(DIR, 'avinor-destinasjoner.txt');
const OP_OVERRIDE = path.join(DIR, 'operator-overstyring.txt');
const MAX_WELL_AGE_DAYS = 730; // 2 år – brønndato vises på kartet
const NEAR_KM = 3;             // AIS-posisjon regnes som «ved» en innretning/brønn innen denne avstanden
const AIS_MAX_AGE_H = 72;      // eldre AIS-meldinger brukes ikke
const AREA = [-6, 54, 36, 76]; // lon_vest, lat_sør, lon_øst, lat_nord (som i ncs-production)

const BASES = {
  SVG: { name: 'Stavanger (Sola)', lat: 58.8767, lon: 5.6378 },
  BGO: { name: 'Bergen (Flesland)', lat: 60.2934, lon: 5.2181 },
  FRO: { name: 'Florø', lat: 61.5836, lon: 5.0247 },
  KSU: { name: 'Kristiansund (Kvernberget)', lat: 63.1118, lon: 7.8245 },
  HFT: { name: 'Hammerfest', lat: 70.6797, lon: 23.6686 },
  BNN: { name: 'Brønnøysund', lat: 65.4611, lon: 12.2175 },
};

// Avinor-kode → Sodir-innretning, der automatisk navnematch ikke holder.
const SODIR_NAME = {
  '1JS': 'JOHAN SVERDRUP LQ', '2DP': 'DRAUPNER S', '4LA': 'ULA QP',
  '8UN': 'AASTA HANSTEEN SPAR', '1HE': 'HEIDRUN', '1NI': 'NJORD BRAVO',
  '1HU': 'HUGIN A', '1XH': 'HUGIN B', '1XI': 'VALHALL FLANKE NORD',
  '1XJ': 'VALHALL FLANKE SØR', '9WF': 'VALHALL FLANKE VEST',
  '1JC': 'JOHAN CASTBERG FPSO', '1NE': 'NORNE FPSO', '3SK': 'SKARV FPSO',
  '1UG': 'GOLIAT FPSO', '1WA': 'ALVHEIM FPSO', '1AF': 'BALDER FPU', '1XN': 'JOTUN FPSO',
};
// ICAO-koder der OurAirports har feil installasjon.
const OA_WRONG = new Set(['ENXH', 'ENUK', 'ENUA']);
// Omdøpte rigger: navn hos Avinor → tidligere navn i Sodir.
const SODIR_ALIAS = { 'NOBLE INTERCEPTOR': 'MAERSK INTERCEPTOR', 'NOBLE INTREPID': 'MAERSK INTREPID', 'NOBLE INNOVATOR': 'MAERSK INNOVATOR' };

const SODIR = (t) => `https://factpages.sodir.no/public?/Factpages/external/tableview/${t}` +
  '&rs:Command=Render&rc:Toolbar=false&rc:Parameters=f&IpAddress=not_used&CultureCode=en&rs:Format=CSV&Top100=false';
const OURAIRPORTS = 'https://davidmegginson.github.io/ourairports-data/airports.csv';
const AIS_REALTIME = 'https://kystdatahuset.kystverket.no/ws/api/ais/realtime/geojson';
const RIG_CONTRACTS = 'https://raw.githubusercontent.com/sheffielddivided/ncs-production/main/data/rig_contracts.json';

function parseCsv(text) {
  const rows = [];
  let row = [], field = '', q = false;
  for (let i = 0; i < text.length; i++) {
    const c = text[i];
    if (q) {
      if (c === '"') { if (text[i + 1] === '"') { field += '"'; i++; } else q = false; }
      else field += c;
    } else if (c === '"') q = true;
    else if (c === ',') { row.push(field); field = ''; }
    else if (c === '\n') { row.push(field.replace(/\r$/, '')); rows.push(row); row = []; field = ''; }
    else field += c;
  }
  if (field || row.length) { row.push(field); rows.push(row); }
  const head = rows.shift().map((h) => h.replace(/^﻿/, ''));
  return rows.filter((r) => r.length === head.length).map((r) => Object.fromEntries(head.map((h, i) => [h, r[i]])));
}

async function get(url, { retries = 3, timeout = 180e3 } = {}) {
  let last;
  for (let i = 0; i < retries; i++) {
    try {
      const res = await fetch(url, { headers: { 'User-Agent': 'heli-regularitet/1.0' }, signal: AbortSignal.timeout(timeout) });
      if (!res.ok) throw new Error(`HTTP ${res.status}`);
      return await res.text();
    } catch (e) { last = e; await new Promise((r) => setTimeout(r, 5000 * (i + 1))); }
  }
  throw new Error(`${url}: ${last && last.message}`);
}
const getCsv = async (url) => parseCsv(await get(url));
// Valgfrie kilder: en feil gir en advarsel, ikke en stoppet jobb.
async function optional(label, fn) {
  try { return await fn(); } catch (e) { console.warn(`! ${label} utilgjengelig: ${e.message}`); return null; }
}

const squash = (s) => String(s || '').toUpperCase().replace(/[^A-Z0-9ÆØÅ]/g, '');
const words = (s) => String(s || '').toUpperCase().replace(/-/g, ' ').split(/[^A-Z0-9ÆØÅ]+/).filter(Boolean);
const toDate = (s) => { const m = /^(\d{2})\.(\d{2})\.(\d{4})$/.exec(s || ''); return m ? `${m[3]}-${m[2]}-${m[1]}` : null; };
const dms = (d, m, s, c) => (+d + m / 60 + s / 3600) * (c === 'S' || c === 'W' ? -1 : 1);
const r4 = (x) => Math.round(x * 1e4) / 1e4;
const km = (a, b) => {
  const R = 6371, r = Math.PI / 180;
  const h = Math.sin((b.lat - a.lat) * r / 2) ** 2 + Math.cos(a.lat * r) * Math.cos(b.lat * r) * Math.sin((b.lon - a.lon) * r / 2) ** 2;
  return 2 * R * Math.asin(Math.sqrt(h));
};

// Kortnavn for selskaper: «Equinor Energy AS» → «Equinor».
const OP_NAMES = [[/^Equinor/i, 'Equinor'], [/^Aker BP/i, 'Aker BP'], [/^Vår Energi/i, 'Vår Energi'],
  [/^ConocoPhillips/i, 'ConocoPhillips'], [/^OKEA/i, 'OKEA'], [/^Harbour Energy/i, 'Harbour Energy'],
  [/^Wintershall/i, 'Harbour Energy'], [/^Repsol/i, 'Repsol'], [/Norske Shell|^Shell/i, 'Shell'],
  [/^DNO/i, 'DNO'], [/^OMV/i, 'OMV'], [/^TotalEnergies/i, 'TotalEnergies'], [/^Gassco/i, 'Gassco'],
  [/^Lundin/i, 'Aker BP'], [/^Neptune/i, 'Vår Energi']];
const shortOp = (s) => {
  s = String(s || '').trim();
  if (!s) return null;
  for (const [re, n] of OP_NAMES) if (re.test(s)) return n;
  return s.replace(/\s*\(old\)$/i, '').replace(/^A\/S\s+/, '').replace(/\s+(ASA|AS|AB|Limited|Ltd\.?)$/i, '').replace(/\s+\((Norge|Norway)\)|\s+(Norge|Norway|Skandinavia)$/i, '').trim();
};

async function main() {
  const today = new Date().toISOString().slice(0, 10);
  const table = fs.readFileSync(TABLE, 'utf8').split('\n')
    .filter((l) => l.trim() && !l.startsWith('#'))
    .map((l) => { const [code, name, icao, note] = l.split('|'); return { code, name, icao, note: note || '' }; });

  const [fac, mov, expl, dev, oa, fields, ais, contracts] = await Promise.all([
    getCsv(SODIR('facility_fixed')),
    getCsv(SODIR('facility_moveable')),
    getCsv(SODIR('wellbore_exploration_all')),
    getCsv(SODIR('wellbore_development_all')),
    getCsv(OURAIRPORTS),
    getCsv(SODIR('field')),
    optional('AIS (Kystdatahuset)', async () => JSON.parse(await get(AIS_REALTIME, { retries: 4 })).features),
    optional('riggkontrakter (ncs-production)', async () => JSON.parse(await get(RIG_CONTRACTS)).contracts),
  ]);

  // ── Sodir: felt, innretninger, brønner ──────────────────────────────────
  const fieldOp = new Map(fields.map((f) => [f.fldName.toUpperCase(), shortOp(f.cmpLongName)]));
  const facOp = new Map();
  for (const f of fac) if (f.fclCurrentOperatorName && (!facOp.has(f.fclName.toUpperCase()) || f.fclPhase === 'IN SERVICE')) facOp.set(f.fclName.toUpperCase(), shortOp(f.fclCurrentOperatorName));

  const facilities = new Map(); // innretninger med helidekk-kandidater (til navnematch)
  const allFac = [];            // alle innretninger i drift med posisjon (til «nærmeste»)
  for (const f of fac) {
    if (!['IN SERVICE', 'INSTALLATION', 'PARTLY REMOVED'].includes(f.fclPhase) || !f.fclNsDeg) continue;
    const p = { name: f.fclName.toUpperCase(), lat: r4(dms(f.fclNsDeg, f.fclNsMin, f.fclNsSec, f.fclNsCode)), lon: r4(dms(f.fclEwDeg, f.fclEwMin, f.fclEwSec, f.fclEwCode)) };
    p.op = shortOp(f.fclCurrentOperatorName) || fieldOp.get(String(f.fclBelongsToName || '').toUpperCase()) || null;
    p.field = f.fclBelongsToKind === 'FIELD' ? f.fclBelongsToName : null;
    if (!/PIPELINE|WIND/.test(f.fclKind)) allFac.push(p);
    if (!/TEMPLATE|SUBSEA|PIPELINE|LOADING|WIND/.test(f.fclKind)) facilities.set(p.name, { lat: p.lat, lon: p.lon });
  }

  const moveable = new Map(mov.map((m) => [squash(m.fclName),
    /ACCOMMODATION/.test(m.fclFunctions) && !/DRILLING/.test(m.fclFunctions) ? 'flotell'
      : /JACK-UP|SEMISUB|DRILLSHIP/.test(m.fclKind) || /DRILLING/.test(m.fclFunctions) ? 'rigg' : 'fartøy']));

  const wellCutoff = new Date(Date.now() - MAX_WELL_AGE_DAYS * 864e5).toISOString().slice(0, 10);
  const wells = [...expl, ...dev].filter((w) => toDate(w.wlbEntryDate) && w.wlbNsDecDeg).map((w) => ({
    name: w.wlbWellboreName, rig: squash(w.wlbDrillingFacility), op: shortOp(w.wlbDrillingOperator), field: w.wlbField || null,
    lat: r4(+w.wlbNsDecDeg), lon: r4(+(w.wlbEwDecDeg || w.wlbEwDesDeg)),
    start: toDate(w.wlbEntryDate), done: toDate(w.wlbCompletionDate),
  }));
  const recentWells = wells.filter((w) => w.start >= wellCutoff);
  const wellsByRig = new Map();
  for (const w of wells) { if (!wellsByRig.has(w.rig)) wellsByRig.set(w.rig, []); wellsByRig.get(w.rig).push(w); }
  for (const l of wellsByRig.values()) l.sort((a, b) => b.start.localeCompare(a.start));

  const nearest = (pos, list) => {
    let best = null, bd = Infinity;
    for (const x of list) { const d = km(pos, x); if (d < bd) { bd = d; best = x; } }
    return best && bd <= NEAR_KM ? { ...best, km: Math.round(bd * 10) / 10 } : null;
  };

  // ── AIS: siste melding per skipsnavn, innenfor sokkelområdet ─────────────
  const aisByName = new Map();
  const aisCutoff = Date.now() - AIS_MAX_AGE_H * 3600e3;
  for (const f of ais || []) {
    const p = f.properties || {};
    const c = (f.geometry || {}).coordinates;
    if (!p.ship_name || !c) continue;
    const [lon, lat] = Array.isArray(c[0]) ? c[c.length - 1] : c;
    if (lon < AREA[0] || lat < AREA[1] || lon > AREA[2] || lat > AREA[3]) continue;
    const t = Date.parse(p.date_time_utc + (/Z|[+-]\d\d:?\d\d$/.test(p.date_time_utc) ? '' : 'Z'));
    if (!(t >= aisCutoff)) continue;
    const key = squash(p.ship_name);
    const rec = { lat: r4(lat), lon: r4(lon), t: new Date(t).toISOString().slice(0, 16) + 'Z', dest: (p.destination || '').trim(), sog: p.speed, mmsi: p.mmsi };
    // Flere skip med samme navn: velg det som ligger ved en innretning.
    const prev = aisByName.get(key);
    if (!prev || (!nearest(prev, allFac) && nearest(rec, allFac))) aisByName.set(key, rec);
  }

  // ── Riggkontrakter: aktiv fast kontrakt i dag ────────────────────────────
  const contractByRig = new Map();
  for (const c of contracts || []) {
    if (c.kind !== 'firm' || !(c.start <= today && today <= c.end)) continue;
    const ops = [...new Set((c.companies || []).map(shortOp).filter(Boolean))];
    if (ops.length === 1) contractByRig.set(squash(c.rig), { op: ops[0], client: c.client, start: c.start, end: c.end });
  }

  const overrides = new Map((fs.existsSync(OP_OVERRIDE) ? fs.readFileSync(OP_OVERRIDE, 'utf8') : '').split('\n')
    .filter((l) => l.trim() && !l.startsWith('#')).map((l) => l.split('|').map((x) => x.trim())).filter((x) => x[0] && x[1]).map((x) => [x[0], x[1]]));
  const ourairports = new Map(oa.filter((a) => a.iso_country === 'NO').map((a) => [a.ident, a]));

  // ── Destinasjonene ───────────────────────────────────────────────────────
  const codes = {};
  const tally = {};
  const count = (k) => { tally[k] = (tally[k] || 0) + 1; };
  for (const d of table) {
    const rec = { name: d.name, icao: d.icao };
    const isMoveable = /^X/.test(d.icao);

    if (!isMoveable) {
      // Fast installasjon
      const fixedName = SODIR_NAME[d.code] ||
        (() => { const w = words(d.name); const c = [...facilities.keys()].filter((k) => w.every((t) => words(k).includes(t))); return c.length === 1 ? c[0] : null; })();
      if (fixedName && facilities.has(fixedName)) Object.assign(rec, facilities.get(fixedName), { src: 'sodir', sodir: fixedName });
      else if (/^EN[A-Z]{2}$/.test(d.icao) && !OA_WRONG.has(d.icao) && ourairports.has(d.icao)) {
        const a = ourairports.get(d.icao);
        Object.assign(rec, { lat: r4(+a.latitude_deg), lon: r4(+a.longitude_deg), src: 'ourairports' });
      }
      const w = words(d.name);
      const names = [fixedName, ...[...facOp.keys()].filter((k) => w.every((t) => words(k).includes(t)))].filter(Boolean);
      const ops = [...new Set(names.map((n) => facOp.get(n)).filter(Boolean))];
      if (ops.length === 1) { rec.op = ops[0]; rec.opSrc = 'innretning'; }
      for (let n = w.length; n > 0 && !rec.op; n--) {
        const f = fieldOp.get(w.slice(0, n).join(' '));
        if (f) { rec.op = f; rec.opSrc = 'felt'; }
      }
    } else {
      // Flyttbar enhet: rigg, flotell eller fartøy
      const key = squash(d.name);
      const rigWells = wellsByRig.get(key) || wellsByRig.get(squash(SODIR_ALIAS[d.name.toUpperCase()])) || [];
      const ongoing = rigWells.find((w) => !w.done && w.start >= wellCutoff);
      const latest = rigWells.find((w) => w.start >= wellCutoff);
      rec.type = latest ? 'rigg' : (moveable.get(key) || moveable.get(squash(SODIR_ALIAS[d.name.toUpperCase()])) || 'fartøy');

      const a = aisByName.get(key);
      if (a) {
        Object.assign(rec, { lat: a.lat, lon: a.lon, src: 'ais', aisTime: a.t, aisDest: a.dest || undefined });
        const nf = nearest(a, allFac);
        const nw = nearest(a, recentWells);
        // Nærmeste av innretning og brønn bestemmer stedet.
        const at = nf && (!nw || nf.km <= nw.km) ? { kind: 'innretning', name: nf.name, op: nf.op, km: nf.km }
          : nw ? { kind: 'brønn', name: nw.name, op: nw.op, km: nw.km } : null;
        if (at) { rec.at = `${at.name}`; if (at.op) { rec.op = at.op; rec.opSrc = `ais-${at.kind}`; } }
      }
      if (!rec.op && ongoing) { rec.op = ongoing.op; rec.opSrc = 'pågående brønn'; }
      const contract = contractByRig.get(key);
      if (!rec.op && contract) { rec.op = contract.op; rec.opSrc = 'kontrakt'; }
      if (!rec.op && latest) { rec.op = latest.op; rec.opSrc = 'siste brønn'; }
      if (latest) Object.assign(rec, { well: latest.name, field: latest.field, wellStart: latest.start, wellDone: latest.done || undefined });
      if (contract) rec.contract = `${contract.client} ${contract.start}–${contract.end}`;
      if (rec.lat == null && latest) Object.assign(rec, { lat: latest.lat, lon: latest.lon, src: 'sodir-brønn' });
    }

    if (overrides.has(d.code)) { rec.op = overrides.get(d.code); rec.opSrc = 'manuell'; }
    codes[d.code] = JSON.parse(JSON.stringify(rec)); // dropp undefined
    count('pos:' + (rec.src || 'ingen'));
    count('op:' + (rec.opSrc || 'ingen'));
  }

  const out = {
    _kilde: 'Generert av scripts/update-destinations.js fra data/heli/avinor-destinasjoner.txt (Avinor), Sodir faktasider (NLOD), ' +
      'Kystverkets AIS (Kystdatahuset), riggkontrakter fra ncs-production og OurAirports. Ikke rediger for hånd – endre kildefilene eller skriptet.',
    bases: BASES,
    codes,
  };
  // Behold forrige AIS-posisjon og -operatør hvis AIS var nede denne gangen.
  if (!ais && fs.existsSync(OUT)) {
    const prev = JSON.parse(fs.readFileSync(OUT, 'utf8')).codes || {};
    for (const [k, v] of Object.entries(prev)) if (v.src === 'ais' && codes[k] && codes[k].opSrc !== 'manuell') {
      codes[k] = { ...codes[k], ...Object.fromEntries(['lat', 'lon', 'src', 'aisTime', 'aisDest', 'at', 'op', 'opSrc'].filter((x) => x in v).map((x) => [x, v[x]])) };
    }
  }
  const prevText = fs.existsSync(OUT) ? fs.readFileSync(OUT, 'utf8') : '';
  const next = JSON.stringify(out, null, 1) + '\n';
  if (prevText !== next) fs.writeFileSync(OUT, next);
  console.log(`${table.length} koder. ${JSON.stringify(tally)}. ${prevText === next ? 'Uendret.' : 'Skrev ' + OUT}`);
}

main().catch((e) => { console.error(e); process.exit(1); });
