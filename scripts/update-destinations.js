#!/usr/bin/env node
// Bygger data/heli/installasjoner.json: navn og posisjon for hver
// offshore-destinasjonskode som brukes i Avinors flydata (f.eks. 1JS, 2CI).
//
// Kilder:
//  - data/heli/avinor-destinasjoner.txt – avskrift av Avinors tabell
//    «Offshore Destinations» (kode → navn + ICAO-/Bristow-kode).
//  - Sodir faktasider (NLOD): faste innretninger med koordinater, og
//    brønnbaner med borerigg → posisjonen til flyttbare rigger.
//  - OurAirports (public domain): reserve for ICAO-koder Sodir ikke dekker.
//
// Posisjon velges slik:
//  1. Manuell kobling i SODIR_NAME (der navnet er tvetydig).
//  2. Sodir-innretning der alle ord i Avinor-navnet finnes i Sodir-navnet
//     (bare hvis det gir nøyaktig ett treff).
//  3. For rigger: siste brønn boret av riggen (maks MAX_WELL_AGE_DAYS dager gammel).
//  4. OurAirports via ICAO-koden (ikke for koder der OurAirports er feil).
//  Ellers: ingen posisjon (typisk flotell og fartøy) – vises bare med navn.
//
// Feltoperatør (Equinor, Aker BP …) velges slik:
//  a. data/heli/operator-overstyring.txt (manuelt, f.eks. for flotell).
//  b. Innretningens operatør i Sodir.
//  c. Rigger: operatøren som borer riggens siste brønn.
//  d. Feltet med samme navn som (starten av) destinasjonsnavnet.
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

const SODIR = (t) => `https://factpages.sodir.no/public?/Factpages/external/tableview/${t}` +
  '&rs:Command=Render&rc:Toolbar=false&rc:Parameters=f&IpAddress=not_used&CultureCode=en&rs:Format=CSV&Top100=false';
const OURAIRPORTS = 'https://davidmegginson.github.io/ourairports-data/airports.csv';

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

async function getCsv(url) {
  const res = await fetch(url, { headers: { 'User-Agent': 'heli-regularitet/1.0' } });
  if (!res.ok) throw new Error(`${url}: HTTP ${res.status}`);
  return parseCsv(await res.text());
}

const squash = (s) => String(s || '').toUpperCase().replace(/[^A-Z0-9ÆØÅ]/g, '');
const words = (s) => String(s || '').toUpperCase().replace(/-/g, ' ').split(/[^A-Z0-9ÆØÅ]+/).filter(Boolean);
const toDate = (s) => { const m = /^(\d{2})\.(\d{2})\.(\d{4})$/.exec(s || ''); return m ? `${m[3]}-${m[2]}-${m[1]}` : null; };
const dms = (d, m, s, c) => (+d + m / 60 + s / 3600) * (c === 'S' || c === 'W' ? -1 : 1);
const r4 = (x) => Math.round(x * 1e4) / 1e4;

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
  const table = fs.readFileSync(TABLE, 'utf8').split('\n')
    .filter((l) => l.trim() && !l.startsWith('#'))
    .map((l) => { const [code, name, icao, note] = l.split('|'); return { code, name, icao, note: note || '' }; });

  const [fac, mov, expl, dev, oa, fields] = await Promise.all([
    getCsv(SODIR('facility_fixed')),
    getCsv(SODIR('facility_moveable')),
    getCsv(SODIR('wellbore_exploration_all')),
    getCsv(SODIR('wellbore_development_all')),
    getCsv(OURAIRPORTS),
    getCsv(SODIR('field')),
  ]);
  const fieldOp = new Map(fields.map((f) => [f.fldName.toUpperCase(), shortOp(f.cmpLongName)]));
  // Operatør per innretningsnavn, alle faser (også innretninger uten posisjon).
  const facOp = new Map();
  for (const f of fac) if (f.fclCurrentOperatorName && (!facOp.has(f.fclName.toUpperCase()) || f.fclPhase === 'IN SERVICE')) facOp.set(f.fclName.toUpperCase(), shortOp(f.fclCurrentOperatorName));
  const overrides = new Map((fs.existsSync(OP_OVERRIDE) ? fs.readFileSync(OP_OVERRIDE, 'utf8') : '').split('\n')
    .filter((l) => l.trim() && !l.startsWith('#')).map((l) => l.split('|').map((x) => x.trim())).filter((x) => x[0] && x[1]).map((x) => [x[0], x[1]]));

  const facilities = new Map();
  for (const f of fac) {
    if (!['IN SERVICE', 'INSTALLATION', 'PARTLY REMOVED'].includes(f.fclPhase) || !f.fclNsDeg) continue;
    if (/TEMPLATE|SUBSEA|PIPELINE|LOADING|WIND/.test(f.fclKind)) continue;
    facilities.set(f.fclName.toUpperCase(), {
      lat: r4(dms(f.fclNsDeg, f.fclNsMin, f.fclNsSec, f.fclNsCode)),
      lon: r4(dms(f.fclEwDeg, f.fclEwMin, f.fclEwSec, f.fclEwCode)),
    });
  }
  // Type for flyttbare innretninger: rigg, flotell eller fartøy.
  const moveable = new Map(mov.map((m) => [squash(m.fclName),
    /ACCOMMODATION/.test(m.fclFunctions) && !/DRILLING/.test(m.fclFunctions) ? 'flotell'
      : /JACK-UP|SEMISUB|DRILLSHIP/.test(m.fclKind) || /DRILLING/.test(m.fclFunctions) ? 'rigg' : 'fartøy']));
  const wells = [...expl, ...dev].filter((w) => toDate(w.wlbEntryDate) && w.wlbNsDecDeg);
  const ourairports = new Map(oa.filter((a) => a.iso_country === 'NO').map((a) => [a.ident, a]));
  const cutoff = new Date(Date.now() - MAX_WELL_AGE_DAYS * 864e5).toISOString().slice(0, 10);

  const codes = {};
  const tally = {};
  for (const d of table) {
    const rec = { name: d.name, icao: d.icao };
    let pos = null;

    // 1–2: faste innretninger i Sodir
    const fixedName = SODIR_NAME[d.code] ||
      (() => { const w = words(d.name); const c = [...facilities.keys()].filter((k) => w.every((t) => words(k).includes(t))); return c.length === 1 ? c[0] : null; })();
    if (fixedName && facilities.has(fixedName)) pos = { ...facilities.get(fixedName), src: 'sodir', sodir: fixedName };

    // 3: rigger via siste brønn
    if (!pos) {
      const key = squash(d.name);
      const w = wells.filter((x) => squash(x.wlbDrillingFacility) === key)
        .sort((a, b) => toDate(b.wlbEntryDate).localeCompare(toDate(a.wlbEntryDate)))[0];
      if (w && toDate(w.wlbEntryDate) >= cutoff) {
        pos = {
          lat: r4(+w.wlbNsDecDeg), lon: r4(+(w.wlbEwDecDeg || w.wlbEwDesDeg)), src: 'sodir-brønn',
          well: w.wlbWellboreName, field: w.wlbField || null,
          wellStart: toDate(w.wlbEntryDate), wellDone: toDate(w.wlbCompletionDate),
        };
        rec.op = shortOp(w.wlbDrillingOperator); rec.opSrc = 'brønn';
        rec.rig = true; // midlertidig, erstattes av type
      }
    }

    // 4: OurAirports via ICAO
    if (!pos && /^EN[A-Z]{2}$/.test(d.icao) && !OA_WRONG.has(d.icao) && ourairports.has(d.icao)) {
      const a = ourairports.get(d.icao);
      pos = { lat: r4(+a.latitude_deg), lon: r4(+a.longitude_deg), src: 'ourairports' };
    }

    // Feltoperatør
    if (overrides.has(d.code)) { rec.op = overrides.get(d.code); rec.opSrc = 'manuell'; }
    if (!rec.op) {
      const w = words(d.name);
      const names = [fixedName, ...[...facOp.keys()].filter((k) => w.every((t) => words(k).includes(t)))].filter(Boolean);
      const ops = [...new Set(names.map((n) => facOp.get(n)).filter(Boolean))];
      if (ops.length === 1) { rec.op = ops[0]; rec.opSrc = 'innretning'; }
    }
    if (!rec.op && !/^X/.test(d.icao)) {
      const w = words(d.name);
      for (let n = w.length; n > 0 && !rec.op; n--) {
        const f = fieldOp.get(w.slice(0, n).join(' '));
        if (f) { rec.op = f; rec.opSrc = 'felt'; }
      }
    }

    // Flyttbare enheter (Bristow-koder X…): type fra Sodir, ellers «fartøy».
    if (/^X/.test(d.icao)) rec.type = rec.rig ? 'rigg' : (moveable.get(squash(d.name)) || 'fartøy');
    delete rec.rig;
    Object.assign(rec, pos || {});
    codes[d.code] = rec;
    tally[pos ? pos.src : 'ingen'] = (tally[pos ? pos.src : 'ingen'] || 0) + 1;
    tally['operatør:' + (rec.opSrc || 'ingen')] = (tally['operatør:' + (rec.opSrc || 'ingen')] || 0) + 1;
  }

  const out = {
    _kilde: 'Generert av scripts/update-destinations.js fra data/heli/avinor-destinasjoner.txt (Avinor), ' +
      'Sodir faktasider (NLOD) og OurAirports (public domain). Ikke rediger for hånd – endre kildefila eller skriptet.',
    bases: BASES,
    codes,
  };
  const prev = fs.existsSync(OUT) ? fs.readFileSync(OUT, 'utf8') : '';
  const next = JSON.stringify(out, null, 1) + '\n';
  if (prev !== next) fs.writeFileSync(OUT, next);
  console.log(`${table.length} koder. Posisjon fra: ${JSON.stringify(tally)}. ${prev === next ? 'Uendret.' : 'Skrev ' + OUT}`);
}

main().catch((e) => { console.error(e); process.exit(1); });
