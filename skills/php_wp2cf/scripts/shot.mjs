// Screenshot helper for compare.php — the one Node piece (PHP cannot drive a browser). Usage: node shot.mjs jobs.json
// jobs.json = [{url, width, height, ua, out, block?:[hosts], cssWait?:ms}]. Fires the events "delay JS" plugins wait for, waits for delayed CSS,
// scrolls until the page height is stable (lazy images, reveal-on-scroll), hides cookie banners/backdrops, forces content-visibility sections
// visible, freezes animations, full-page PNG (capped at 16000 px). Writes [{out, ok, height, status, images}] as JSON to stdout.
// status: 'ok' | 'blocked: <why>' (HTTP error or bot-challenge page: not a real page, do not diff) | an error message.
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import { createRequire } from 'node:module';
import { execSync } from 'node:child_process';
const require = createRequire(import.meta.url);
const here = path.dirname(new URL(import.meta.url).pathname);
const tryPaths = [here, path.join(here, '..'), path.join(os.homedir(), '.claude/skills/wp2cf'), (() => { try { return execSync('npm root -g').toString().trim(); } catch { return null; } })()].filter(Boolean);
let chromium;
for (const p of tryPaths) { try { ({ chromium } = require(require.resolve('playwright', { paths: [p, path.join(p, 'node_modules')] }))); break; } catch {} }
if (!chromium) { console.error('playwright not found'); process.exit(3); }
const MAX_CAPTURE = 16000;
const challengePage = ({ headers = {}, title = '', html = '' }) => {
  if (String(headers['cf-mitigated'] || '').toLowerCase() === 'challenge') return 'cf-mitigated=challenge';
  if (/just a moment|performing security verification|attention required/i.test(title)) return `challenge page "${String(title).slice(0, 60)}"`;
  if (/challenges\.cloudflare\.com\/turnstile|_cf_chl_opt|cdn-cgi\/challenge-platform/i.test(html)) return 'challenge markup';
  return null;
};
const blockedBy = (url, hosts) => { try { const h = new URL(url).hostname.toLowerCase(); return hosts.some((b) => h === b || h.endsWith('.' + b)); } catch { return false; } };
// <img> still showing a lazy-load placeholder or broken: both sides scroll the same way, so compare counts/URLs, not pixels. Runs in the page.
function unloadedImages() {
  const lazyAttr = (i) => [...i.attributes].some((x) => /^data-(lazy-)?(src|srcset)$|^data-lazy/.test(x.name));
  const bad = []; let total = 0;
  for (const i of document.images) {
    const r = i.getBoundingClientRect();
    if (!r.width || !r.height || getComputedStyle(i).visibility === 'hidden') continue;
    if (i.closest('.swiper-slide:not(.swiper-slide-active), [hidden], [aria-hidden="true"]')) continue;
    total++;
    const src = i.currentSrc || i.src;
    const placeholder = /^data:image\/(svg|gif)/.test(src) && lazyAttr(i);
    if (placeholder || (i.complete && i.naturalWidth === 0 && src)) bad.push((i.getAttribute('data-lazy-src') || i.getAttribute('data-src') || src).slice(0, 160));
  }
  return { total, unloaded: bad.length, urls: [...new Set(bad)].slice(0, 100) };
}
const jobs = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const browser = await chromium.launch();
const ctxs = new Map();
const res = [];
for (const j of jobs) {
  const key = `${j.width}|${j.ua || ''}|${(j.block || []).join(',')}`;
  if (!ctxs.has(key)) {
    const c = await browser.newContext({ viewport: { width: j.width, height: 900 }, deviceScaleFactor: 1, userAgent: j.ua || undefined });
    if (j.block?.length) await c.route((u) => blockedBy(u.href, j.block), (r) => r.abort()); // A/B-testing hosts: blocked on BOTH sides
    ctxs.set(key, c);
  }
  const page = await ctxs.get(key).newPage();
  const cssWait = j.cssWait ?? 16000;
  try {
    const resp = await page.goto(j.url, { waitUntil: 'networkidle', timeout: 45000 }).catch(() => page.goto(j.url, { waitUntil: 'load', timeout: 45000 }));
    // an error page or a bot-challenge interstitial must not be diffed as if it were the real page
    const status = resp ? resp.status() : 0;
    const blocked = (status >= 400 ? `HTTP ${status}` : null) || challengePage({ headers: resp ? resp.headers() : {}, title: await page.title(), html: await page.content() });
    if (blocked) { res.push({ out: j.out, ok: false, status: `blocked: ${blocked}` }); continue; }
    // fire the events "delay JS until interaction" plugins (WP Rocket, Perfmatters, …) wait for, then let the delayed scripts load
    await page.mouse.move(10, 10);
    await page.mouse.wheel(0, 200);
    await page.evaluate(() => { document.dispatchEvent(new Event('touchstart', { bubbles: true })); document.dispatchEvent(new KeyboardEvent('keydown', { bubbles: true })); });
    await page.waitForLoadState('networkidle', { timeout: 10000 }).catch(() => {});
    // Perfmatters "delay CSS" (<link data-pmdelayedstyle>) has a 15 s fallback timer: wait for it (0 = don't)
    if (cssWait > 0) await page.waitForFunction(() => [...document.querySelectorAll('link[data-pmdelayedstyle]')].every((l) => l.getAttribute('href')), { timeout: cssWait }).catch(() => {});
    await page.waitForLoadState('networkidle', { timeout: 5000 }).catch(() => {});
    // lazy-loaded images and reveal-on-scroll sections: step = a third of the viewport, 250 ms per step; the page may grow while scrolled,
    // so keep going until its height was stable for 3 checks at the bottom (wp2cf PR #83, not yet merged). scroll-behavior:auto so a
    // smooth-scrolling theme is not still animating back to the top when the screenshot is taken.
    await page.addStyleTag({ content: 'html,body{scroll-behavior:auto!important}' });
    await page.evaluate(async ([cap, step, pause]) => {
      const wait = (ms) => new Promise((r) => setTimeout(r, ms));
      let y = 0, last = -1, stable = 0;
      while (y < cap) {
        window.scrollTo(0, y); await wait(pause);
        const h = document.documentElement.scrollHeight;
        if (y + step < h) { y += step; continue; }
        stable = h === last ? stable + 1 : 0; last = h;
        if (stable >= 3) break;
        await wait(200);
      }
      window.scrollTo(0, 0); await wait(100);
    }, [MAX_CAPTURE, Math.round(page.viewportSize().height / 3), 250]);
    await page.waitForFunction(() => [...document.images].every((i) => i.complete), { timeout: 8000 }).catch(() => {});
    const images = await page.evaluate(unloadedImages);
    // cookie / consent banners and their dimming backdrops appear on one side only: hide them on both (wp2cf PR #83/#85, not yet merged)
    await page.evaluate(() => {
      const re = /\bcookies?\b|\bconsent\b|we value your privacy|privacy (settings|preferences)/i;
      for (const e of document.querySelectorAll('body *')) {
        const cs = getComputedStyle(e);
        if (cs.position !== 'fixed') continue;
        if (re.test(e.innerText || e.getAttribute('aria-label') || '')) { e.style.setProperty('display', 'none', 'important'); continue; }
        const m = /rgba?\(([^)]+)\)/.exec(cs.backgroundColor); const a = m ? (m[1].split(',')[3] === undefined ? 1 : +m[1].split(',')[3]) : 0;
        const r = e.getBoundingClientRect();
        if (a > 0.05 && a < 0.95 && r.width >= innerWidth * 0.9 && r.height >= innerHeight * 0.9 && !(e.innerText || '').trim() && !e.querySelector('img,video,canvas,svg,iframe')) e.style.setProperty('display', 'none', 'important');
      }
    });
    // content-visibility:auto leaves everything outside the viewport unpainted in a fullPage screenshot taken from scrollY 0 (wp2cf PR #85, not yet merged)
    await page.addStyleTag({ content: '*,*::before,*::after{animation:none!important;transition:none!important;caret-color:transparent!important;content-visibility:visible!important}' });
    await page.waitForTimeout(600);
    const h = await page.evaluate(() => document.documentElement.scrollHeight);
    // capture the WHOLE page (the composite PNG is cut later, the diff % covers all of it)
    const buf = await page.screenshot(h > MAX_CAPTURE ? { fullPage: true, clip: { x: 0, y: 0, width: j.width, height: MAX_CAPTURE } } : { fullPage: true });
    fs.writeFileSync(j.out, buf);
    res.push({ out: j.out, ok: true, height: h, status: 'ok', images });
  } catch (e) { res.push({ out: j.out, ok: false, status: String(e.message).slice(0, 120) }); }
  finally { await page.close(); }
}
await browser.close();
console.log(JSON.stringify(res));
