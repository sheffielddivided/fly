// Cloudflare Worker — CORS-proxy for live ADS-B-posisjoner til heli.html
// Deploy: https://dash.cloudflare.com → Workers & Pages → Create Worker,
// lim inn denne fila, og åpne heli.html?adsb=https://<din-worker>.workers.dev
// (eller sett ADSB_PROXY øverst i skriptet i heli.html).
//
// adsb.lol har et åpent API (ODbL-lisens) men sender ikke CORS-headere, så
// nettleseren kan ikke kalle det direkte. Workeren videresender kun
// /adsb/v2/point/<lat>/<lon>/<radius> og cacher svaret i 10 sek på kanten,
// slik at mange samtidige besøkende gir få kall mot adsb.lol.

const CORS = {
  'Access-Control-Allow-Origin': '*',
  'Access-Control-Allow-Methods': 'GET, OPTIONS',
  'Access-Control-Max-Age': '86400',
};

export default {
  async fetch(request, env, ctx) {
    if (request.method === 'OPTIONS') return new Response(null, { headers: CORS });
    const url = new URL(request.url);
    const m = url.pathname.match(/^\/adsb\/v2\/point\/(-?\d+(?:\.\d+)?)\/(-?\d+(?:\.\d+)?)\/(\d{1,3})$/);
    if (!m) return new Response('Not found', { status: 404, headers: CORS });

    const cache = caches.default;
    const cacheKey = new Request(url.toString(), { method: 'GET' });
    const hit = await cache.match(cacheKey);
    if (hit) return hit;

    const upstream = await fetch(`https://api.adsb.lol/v2/point/${m[1]}/${m[2]}/${Math.min(+m[3], 250)}`, {
      headers: { 'User-Agent': 'heli-regularitet/1.0' },
    });
    const res = new Response(upstream.body, upstream);
    for (const [k, v] of Object.entries(CORS)) res.headers.set(k, v);
    if (upstream.ok) {
      res.headers.set('Cache-Control', 'public, max-age=10, s-maxage=10');
      ctx.waitUntil(cache.put(cacheKey, res.clone()));
    }
    return res;
  },
};
