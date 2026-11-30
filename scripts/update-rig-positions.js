#!/usr/bin/env node
// Oppdaterer posisjonen til flyttbare rigger i data/heli/installasjoner.json.
//
// Rigger flytter seg mellom brønner, så en fast posisjon blir fort feil.
// Sodir (Sokkeldirektoratet) publiserer alle brønnbaner som åpne data, med
// borerigg, startdato og koordinater. For hver kode under "codes" som har et
// "sodir"-felt (riggens navn slik Sodir skriver det, f.eks. "COSLInnovator"),
// bruker vi den sist påbegynte brønnen til riggen som posisjon.
//
// Kjøres daglig av .github/workflows/update-heli-data.yml.
// Data: https://factpages.sodir.no (Norsk lisens for offentlige data, NLOD).
// Krever Node 18+. Ingen npm-avhengigheter.

const fs = require('fs');
const path = require('path');

const FILE = path.join('data', 'heli', 'installasjoner.json');
const TABLES = ['wellbore_exploration_all', 'wellbore_development_all'];
const url = (t) => `https://factpages.sodir.no/public?/Factpages/external/tableview/${t}` +
  '&rs:Command=Render&rc:Toolbar=false&rc:Parameters=f&IpAddress=not_used&CultureCode=en&rs:Format=CSV&Top100=false';

// Enkel CSV-parser som håndterer anførselstegn og komma i felt.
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

const norm = (s) => String(s || '').toUpperCase().replace(/[^A-Z0-9]/g, '');
const toDate = (s) => { const m = /^(\d{2})\.(\d{2})\.(\d{4})$/.exec(s || ''); return m ? `${m[3]}-${m[2]}-${m[1]}` : null; };

async function main() {
  const data = JSON.parse(fs.readFileSync(FILE, 'utf8'));
  const rigs = Object.entries(data.codes || {}).filter(([, v]) => v.sodir);
  if (!rigs.length) return console.log('Ingen rigger å oppdatere.');

  const wells = [];
  for (const t of TABLES) {
    const res = await fetch(url(t), { headers: { 'User-Agent': 'heli-regularitet/1.0' } });
    if (!res.ok) throw new Error(`${t}: HTTP ${res.status}`);
    const rows = parseCsv(await res.text());
    console.log(`${t}: ${rows.length} brønnbaner`);
    wells.push(...rows);
  }

  let changed = 0;
  for (const [code, rig] of rigs) {
    const key = norm(rig.sodir);
    const latest = wells
      .filter((w) => norm(w.wlbDrillingFacility) === key && toDate(w.wlbEntryDate) && w.wlbNsDecDeg)
      .sort((a, b) => toDate(b.wlbEntryDate).localeCompare(toDate(a.wlbEntryDate)))[0];
    if (!latest) { console.warn(`${code} ${rig.name}: ingen brønn funnet i Sodir`); continue; }
    const next = {
      ...rig,
      lat: +(+latest.wlbNsDecDeg).toFixed(4),
      lon: +(+(latest.wlbEwDecDeg || latest.wlbEwDesDeg)).toFixed(4),
      well: latest.wlbWellboreName,
      field: latest.wlbField || null,
      wellStart: toDate(latest.wlbEntryDate),
      wellDone: toDate(latest.wlbCompletionDate),
    };
    if (JSON.stringify(next) !== JSON.stringify(rig)) { data.codes[code] = next; changed++; }
    console.log(`${code} ${rig.name}: ${next.well} (${next.field || '–'}) ${next.lat}, ${next.lon}, start ${next.wellStart}${next.wellDone ? ', ferdig ' + next.wellDone : ''}`);
  }
  if (changed) fs.writeFileSync(FILE, JSON.stringify(data, null, 1) + '\n');
  console.log(`Oppdaterte ${changed} rigger.`);
}

main().catch((e) => { console.error(e); process.exit(1); });
