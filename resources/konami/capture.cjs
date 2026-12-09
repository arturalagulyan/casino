// Load a Konami "All Aboard" (OGS) game page (a Betboy DEMO launch) in headless
// Chromium and record what it loads: every URL (its static files). Its Phaser
// loader builds the paths in code, so the list is what the page loads — the
// preload, then a few spins. Used by KonamiOgsMirror.
//
//   node capture.cjs <launch url> <out.json> [wait ms]
//
// Playwright comes from KONAMI_PLAYWRIGHT (its node_modules folder).
const { chromium } = require((process.env.KONAMI_PLAYWRIGHT || '/opt/pw/node_modules') + '/playwright');
const fs = require('fs');

(async () => {
  const [url, out] = [process.argv[2], process.argv[3]];
  const wait = +(process.argv[4] || 35000);
  const b = await chromium.launch({ args: ['--use-angle=swiftshader', '--use-gl=angle', '--enable-unsafe-swiftshader', '--ignore-gpu-blocklist', '--enable-webgl', '--autoplay-policy=no-user-gesture-required'] });
  const p = await b.newPage({ viewport: { width: 1280, height: 720 } });
  const requests = [];
  const errors = [];
  p.on('pageerror', e => errors.push(String(e).slice(0, 300)));
  p.on('response', r => requests.push({ url: r.url(), method: r.request().method(), status: r.status() }));
  p.on('requestfailed', r => requests.push({ url: r.url(), failed: (r.failure() || {}).errorText || 'failed' }));
  await p.goto(url, { waitUntil: 'domcontentloaded' }).catch(e => errors.push('goto: ' + e.message));
  await p.waitForTimeout(wait);
  // a few spins (the spin button, lower middle): what loads on demand
  for (let i = 0; i < 4; i++) { await p.mouse.click(640, 665).catch(() => {}); await p.waitForTimeout(7000); }
  fs.writeFileSync(out, JSON.stringify({ url, requests, errors }));
  await b.close();
})();
