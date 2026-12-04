// Load an Aristocrat game page (a Betboy DEMO launch) in headless Chromium and
// record what it loads: every URL (its static files), and the bodies of what
// the session host answers. Used by AristocratMirror.
//
//   node capture.cjs <launch url> <out.json> [wait ms]
//
// Playwright comes from ARISTOCRAT_PLAYWRIGHT (its node_modules folder).
const { chromium } = require((process.env.ARISTOCRAT_PLAYWRIGHT || '/opt/pw/node_modules') + '/playwright');
const fs = require('fs');

(async () => {
  const [url, out] = [process.argv[2], process.argv[3]];
  const wait = +(process.argv[4] || 30000);
  const b = await chromium.launch({ args: ['--use-angle=swiftshader', '--use-gl=angle', '--enable-unsafe-swiftshader', '--ignore-gpu-blocklist', '--enable-webgl', '--autoplay-policy=no-user-gesture-required'] });
  const p = await b.newPage({ viewport: { width: 1280, height: 720 } });
  const requests = [];
  const errors = [];
  p.on('pageerror', e => errors.push(String(e).slice(0, 300)));
  p.on('response', async r => {
    const u = r.url();
    const item = { url: u, method: r.request().method(), status: r.status(), type: r.headers()['content-type'] || '' };
    if (!u.includes('static.joker-entry.link')) {
      item.request = r.request().postData() || '';
      try { item.body = (await r.text()).slice(0, 200000); } catch (e) { item.body = ''; }
    }
    requests.push(item);
  });
  p.on('requestfailed', r => requests.push({ url: r.url(), failed: (r.failure() || {}).errorText || 'failed' }));
  await p.goto(url, { waitUntil: 'domcontentloaded' }).catch(e => errors.push('goto: ' + e.message));
  await p.waitForTimeout(wait);
  // past a splash (centre), then a couple of spins (Space, and a click on the usual spin spots): what loads on demand
  for (const [x, y] of [[640, 400], [640, 600], [1180, 360]]) { await p.mouse.click(x, y).catch(() => {}); await p.waitForTimeout(2500); }
  for (const key of ['Space', 'Space']) { await p.keyboard.press(key).catch(() => {}); await p.waitForTimeout(6000); }
  await p.screenshot({ path: out.replace(/\.json$/, '.png') }).catch(() => {});
  fs.writeFileSync(out, JSON.stringify({ url, requests, errors }));
  await b.close();
})();
