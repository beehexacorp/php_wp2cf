// A tiny fake WordPress site for crawl tests (no REST API, like a site that blocks /wp-json/).
// Cases from real migrations:
// - variux.com /blogs/: Query Loop block paginates with ?query-9-page=N — pages 2+ were never exported (wp2cf 0.2.0)
// - /?p=12 redirects to the pretty permalink; /about/?page=2 is ignored by WordPress (same page)
// - robots.txt lists only a pages sitemap; /orphan/ is only in wp-sitemap.xml and linked from nowhere
// Usage: import { startMockWp } from './mock-wp.mjs'  or  node tests/mock-wp.mjs --export <workspace> [export args]
import http from 'node:http';
import { execFile } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const POSTS = [1, 2, 3, 4, 5]; // 2 per listing page → /blogs/ has 3 pages
const PER = 2;

const page = (title, body, cls = 'page') => `<!doctype html><html lang="en" dir="rtl" class="no-js"><head><meta name="generator" content="WordPress 6.8"><title>${title} – Mock</title>
<link rel="stylesheet" href="/wp-content/themes/mock/style.css">
<link rel='stylesheet' id='all-css-0' href='/_static/??/wp-content/themes/mock/a.css,/wp-content/themes/mock/b.css?m=1700000000' type='text/css' media='all' />
<noscript><link rel='stylesheet' href='/_static/??/wp-content/themes/mock/a.css,/wp-content/themes/mock/b.css?m=1700000000' /></noscript></head>
<body class="${cls}" data-theme="dark"><header class="site-header"><nav><ul><li class="menu-item"><a href="/">Home</a></li>
<li class="menu-item"><a href="/blogs/">Blog</a></li><li class="menu-item"><a href="/about/">About</a></li></ul></nav></header>
<main id="main" class="site-main">${body}</main><footer class="site-footer"><p>© Mock</p></footer>
<script type="text/javascript" src="/_static/??-eJzLzEvOSU1RyCnNS1coKMovS8xR0FLITc0tTlRIKy1KTVHIycxLVcjNTEnNSwQA2vQNbA=="></script></body></html>`;

function blogs(n) {
  const posts = POSTS.slice((n - 1) * PER, n * PER);
  const pages = Math.ceil(POSTS.length / PER);
  const link = (k) => (k === 1 ? '/blogs/' : `?query-9-page=${k}`);
  const nav = Array.from({ length: pages }, (_, i) => i + 1)
    .map((k) => (k === n ? `<span aria-current="page">${k}</span>` : `<a class="page-numbers" href="${link(k)}">${k}</a>`)).join(' ');
  return page('Blog', `<h1>Blog</h1><ul class="wp-block-post-template">${posts.map((p) => `<li class="wp-block-post post-${p}"><a href="/post-${p}/">Post ${p}</a></li>`).join('')}</ul>
<nav class="wp-block-query-pagination">${nav}${n < pages ? ` <a class="wp-block-query-pagination-next" href="/blogs/?query-9-page=${n + 1}&amp;utm_source=x">Next</a>` : ''}</nav>`, 'blog page');
}

// Houzez agency/agent listings (oliversuites.com): ANY /agency/page/N/ answers 200 and links to page N+1, so the crawl never ends.
// Only served with startMockWp({ endless: true }); other tests keep their finite site.
const agency = (n) => page('Agencies', `<h1>Agencies</h1><p>Page ${n}</p><a class="next page-numbers" href="/agency/page/${n + 1}/">Next</a>`, 'archive');

// twentynineteen single post with a featured image (silkcommerce.com, #49): the image, title and byline are rendered INSIDE
// header#masthead, so the lowest common ancestor of what differs between two posts is #page (the whole page).
const t19 = (n) => `<!doctype html><html lang="en"><head><meta name="generator" content="WordPress 6.8"><title>T19 ${n} – Mock</title><link rel="stylesheet" href="/wp-content/themes/mock/style.css"></head>
<body class="single single-t19post"><div id="page" class="site"><a class="skip-link screen-reader-text" href="#content">Skip to content</a>
<header id="masthead" class="site-header featured-image"><div class="site-branding-container"><nav class="main-navigation"><ul><li class="menu-item"><a href="/">Home</a></li><li class="menu-item"><a href="/about/">About</a></li><li class="menu-item"><a href="/blogs/">Blog</a></li></ul></nav></div>
<div class="site-featured-image"><figure class="post-thumbnail"><img src="/wp-content/themes/mock/bg.png?post=${n}" alt="Cover ${n}"></figure><div class="entry-header"><h1 class="entry-title">T19 post ${n}</h1><span class="byline">By author ${n}</span></div></div></header>
<div id="content" class="site-content"><div id="primary" class="content-area"><main id="main" class="site-main"><article class="post"><div class="entry-content"><p>Unique body text number ${n}.</p></div></article></main></div></div>
<footer id="colophon" class="site-footer"><p>© Mock footer, same on every page.</p></footer></div></body></html>`;

function route(u, opts = {}) {
  const q = u.searchParams;
  switch (u.pathname) {
    case '/robots.txt': return [200, 'text/plain', `User-agent: *\nDisallow: /wp-admin/\nDisallow: /?s=\nSitemap: ${u.origin}/page-sitemap.xml\n`];
    case '/favicon.ico': return [200, 'image/x-icon', 'icodata'];
    case '/page-sitemap.xml': return [200, 'application/xml', `<?xml version="1.0"?><urlset><url><loc>${u.origin}/about/</loc></url></urlset>`];
    case '/wp-sitemap.xml': return [200, 'application/xml', `<?xml version="1.0"?><urlset><url><loc>${u.origin}/orphan/</loc></url><url><loc>${u.origin}/post-1/</loc></url></urlset>`];
    case '/wp-content/themes/mock/style.css': return [200, 'text/css', 'body{font-family:sans-serif}'];
    case '/wp-content/themes/mock/bg.png':
    case '/logo.png': return [200, 'image/png', 'PNG'];
    // Jetpack / Page Optimize concatenation (saucal.com, #5): the files to join are in the query string
    case '/_static/':
      if (u.search.startsWith('??/')) return [200, 'text/css', '.mock-a{color:red}\n.mock-b{background:url(/wp-content/themes/mock/bg.png)}'];
      if (u.search.startsWith('??-eJ')) return [200, 'application/javascript', 'window.mockConcat=1;'];
      return [404, 'text/html', page('Not found', '<h1>404</h1>', 'error404')];
    case '/':
      if (q.get('p') === '12') return [301, `${u.origin}/hello-world/`];
      return [200, 'text/html', page('Home', `<h1>Home</h1>${opts.endless ? '<a href="/agency/">Agencies</a>' : ''}${opts.t19 ? [1, 2, 3].map((n) => `<a href="/t19-post-${n}/">T${n}</a>`).join(' ') : ''}<p><a href="/about/?utm_source=news">About</a> <a href="/about/?page=2">About 2</a> <a href="/?p=12">Hello</a> <a href="/?s=x">search</a></p>`, 'home page')];
    case '/about/': return [200, 'text/html', page('About', '<h1>About</h1><p>About us.</p>')];
    case '/orphan/': return [200, 'text/html', page('Orphan', '<h1>Orphan</h1><p>Only in the sitemap.</p>')];
    case '/hello-world/': return [200, 'text/html', page('Hello world', '<h1>Hello world</h1>', 'single single-post')];
    case '/agency/': return [200, 'text/html', agency(1)];
    case '/blogs/': {
      const n = Number(q.get('query-9-page') || 1);
      return n >= 1 && n <= Math.ceil(POSTS.length / PER) ? [200, 'text/html', blogs(n)] : [404, 'text/html', page('Not found', '<h1>404</h1>', 'error404')];
    }
  }
  const ag = u.pathname.match(/^\/agency\/page\/(\d+)\/$/);
  if (ag && opts.endless) return [200, 'text/html', agency(Number(ag[1]))];
  const t = u.pathname.match(/^\/t19-post-(\d)\/$/);
  if (t && opts.t19) return [200, 'text/html', t19(t[1])];
  const m = u.pathname.match(/^\/post-(\d+)\/$/);
  if (m && POSTS.includes(Number(m[1]))) return [200, 'text/html', page(`Post ${m[1]}`, `<h1>Post ${m[1]}</h1><p><a href="/blogs/">Back</a></p>`, 'single single-post')];
  return [404, 'text/html', page('Not found', '<h1>404</h1>', 'error404')];
}

/** Page-specific noise in otherwise identical theme chrome (outerboxdesign.com): a Gravity Forms form posting to the
 *  page itself + a UA-dependent browser class, WP Rocket location hashes on some pages, WP Rocket LazyLoad on some. */
function withNoise(html, pathname, search = '') {
  const k = pathname.length % 3; // varies per page
  const form = `<div class="gform_wrapper gf_browser_${k ? 'chrome' : 'unknown'}"><form method="post" action="${pathname}${search}" id="gform_1"><input type="text" name="x"></form></div>`;
  const hash = k === 1 ? ' data-rocket-location-hash="abc123"' : '';
  const logo = k === 2
    ? `<img src="data:image/svg+xml,%3Csvg%20xmlns=&#039;http://www.w3.org/2000/svg&#039;%3E%3C/svg%3E" data-lazy-src="/logo.png" alt="logo"><noscript><img src="/logo.png" alt="logo"></noscript>`
    : `<img src="/logo.png" alt="logo">`;
  html = html.replace('<a href="/">Home</a></li>', '<a href="/">Start</a></li>').replace('<a href="/blogs/">Blog</a></li>', '<a href="/blogs/">Journal</a></li>').replace('<a href="/about/">About</a></li>', '<a href="/about/">Company</a></li>'); // nav labels ≠ page titles
  const sform = '<form role="search" method="get" action="/"><input name="s"></form>'; // action "/" is the endpoint, even on the home page
  const brx = `<a id="brxe-${(pathname.length * 2654435761 >>> 0).toString(16).slice(0, 6).padStart(6, '0')}" class="brxe-text-link" href="/x/">X</a>`; // Bricks: random id per page
  const css = `<noscript><link rel="stylesheet" href="/a${k}.css"><link rel="stylesheet" href="/b.css"></noscript>`; // per-page CSS fallback list
  html = html.replace('</footer>', `${css}</footer>`);
  return html.replace('<header class="site-header">', `<header class="site-header"${hash}>${logo}${form}${sform}${brx}`)
    .replace('<footer class="site-footer">', `<footer class="site-footer"${hash}>`);
}

export function startMockWp(opts = {}) {
  const server = http.createServer((req, res) => {
    const u = new URL(req.url, `http://${req.headers.host}`);
    const [status, type, body] = route(u, opts);
    if (status === 301) { res.writeHead(301, { location: type }); res.end(); return; }
    res.writeHead(status, { 'content-type': `${type}; charset=utf-8` });
    res.end(status === 200 && type === 'text/html' ? withNoise(body, u.pathname, u.search) : body);
  });
  return new Promise((resolve) => server.listen(0, '127.0.0.1', () => resolve({ origin: `http://127.0.0.1:${server.address().port}`, close: () => server.close() })));
}

/** survey + export a workspace from the mock site (scripts run as child processes, like run.sh does). */
export async function exportMock(ws, extra = [], opts = {}) {
  const wp = await startMockWp(opts);
  const scripts = path.join(path.dirname(fileURLToPath(import.meta.url)), '../skills/wp2cf/scripts');
  const run = (f, a) => new Promise((resolve, reject) => execFile('node', [path.join(scripts, f), ...a], { maxBuffer: 1 << 26 },
    (e, out, err) => (e ? reject(Object.assign(e, { stderr: err })) : resolve(out))));
  try {
    await run('survey.mjs', [wp.origin, '--out', ws]);
    return JSON.parse(await run('export.mjs', ['--out', ws, '--concurrency', '2', ...extra]));
  } finally { wp.close(); }
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const i = process.argv.indexOf('--export');
  if (i < 0) { const wp = await startMockWp(); console.log(wp.origin); }
  else console.log(JSON.stringify(await exportMock(path.resolve(process.argv[i + 1]), process.argv.slice(i + 2)), null, 2));
}
