# Changelog

## Unreleased

Sync with the wp2cf 2026-12 updates (wp2cf commits 045c278..1e50a0b and open PRs #81, #83, #84, #85, #86). Output of `export`/`build` stays the reference for the other editions.

- Assets: Jetpack concatenated `/_static/??` CSS/JS saved under static paths (wp2cf #5); root files (`robots.txt` with Sitemap repointed, `favicon.ico`, `ads.txt`, `app-ads.txt`, `security.txt`) copied and listed in `export.json.rootFiles`; U+202F filenames kept; commented-out assets skipped; slideshow images from Elementor `data-settings`; webpack runtime chunks; more media extensions; CSS `url()` ignores `data:` and `#fragment` refs.
- Export: all `<html>`/`<body>` attributes kept (`htmlAttrs`, `bodyAttrs` in frontmatter, rendered by `build`); shells deduplicate despite per-page noise (page-id/state classes, lazy placeholders, nav state, noscript twins); original Bricks ids kept in stored shells (wp2cf #77); multi-slot shells (`parts`, `<!--WP2CF-SLOT-->`, wp2cf #75); `kind_of` matches whole class tokens; localize data such as `bricksData` kept; verification/author/app head metas kept.
- Crawl: redirect loops reported as `redirect-loop`; private post types and out-of-sitemap custom types skipped; sample run finds a listing page from links; `--max-paginate N` with round-robin partial crawl; `--no-crawl` keeps sample mode; WP Rocket beacon dropped.
- Build: RSS autodiscovery link and feed GUIDs (`?p=ID`, not a permalink); term feeds and every surveyed sitemap redirect to the new pages.
- Scaffold: `_redirects.local` / `_headers.local` merged; fixed rule order.
- Survey: third-party embeds (`providers.json`), plugin/theme fingerprints across sampled pages, admin-ajax actions, REST namespaces, A/B-testing services (wp2cf #73), WPBakery note.
- Verify: `--allow-partial` (preview deploys only, `WP2CF_ALLOW_PARTIAL=1`); comments stripped before link checks; per-page de-dupe of broken links.
- TLS: incomplete certificate chains repaired via the AIA issuer (curl CA bundle).
- Compare: whole-page diff, bot-challenge detection, delay-JS trigger, Perfmatters CSS wait (`--css-wait`), runaway-height pages skipped, unloaded-image report, A/B hosts blocked (`--keep-ab` to keep).
- run.sh: free port, liveness check, one-time Chromium install retry.
- NitroPack pages are unwrapped before export (wp2cf PR #81, not yet merged); Elementor 4 chunks collected (wp2cf PR #81, not yet merged).
- Compare: stable scroll and cookie-banner/backdrop hiding (wp2cf PR #83, not yet merged); `content-visibility: visible` (wp2cf PR #85, not yet merged).
- Image names found as string literals in theme JS are downloaded (wp2cf PR #84, not yet merged).
- Native forms: Contact Form 7, WPForms, Gravity Forms, Elementor and generic forms converted to a Worker (`worker/index.mjs`, Telegram/email, `migration/forms.json`, `forms.local.json`, `WP2CF_FORMS_TO`/`WP2CF_FORMS_FROM`); verify fails on unconverted forms unless acknowledged (wp2cf PR #86, not yet merged).
- Tests: `php tests/run.php` (helpers, assets, forms, and an integration run against a mock WordPress site; needs `node` for the mock only).
- Skipped (not applicable to PHP): Astro template changes, Node version checks and proxy plumbing, `--allow-non-wp` (PHP exits 3 for non-WordPress sites).
- Composer package renamed `beehexacorp/wp2cf` → `beehexa/wp2cf`.
- PHP 8.4 works again (#1): `Dom\Element::$outerHTML` and `$children` only exist from PHP 8.5, so export crashed on 8.4. New helpers `outer_html()` and `child_elements()` use them on 8.5 and fall back to `saveHtml()` / `childNodes` on 8.4 (same output, checked).
- `compare` always writes `migration/compare/report.json`: when it cannot run (no Playwright and no Chrome/Chromium, or no `gd`), the file holds one `skipped` row with the reason and how to fix it, and the run summary shows `visual: "skipped: <reason>"`.
- WordPress check before any migration: `survey` decides from the homepage and REST API whether the site is WordPress
  (1 strong or 2 medium signals). A non-WordPress site gets a report (signals found, other platform markers, server)
  in the terminal and in `migration/survey.json` → `wordpressCheck`, and `migrate`/`survey` exit with code 3; nothing
  is exported. `export` and `scaffold` refuse a workspace whose survey says it is not WordPress.
- Fixes for #3–#15 (path traversal, lost wrangler routes, silent write failures and more), see PR #16.

## 0.1.3

- Naming made consistent: command `wp2cf`, package `beehexacorp/wp2cf`, skill `php_wp2cf`.
- Environment variables are now `WP2CF_*` and the config file is `~/.config/wp2cf/env` (shared with the Node edition). `WP2PHP_*` and `~/.config/wp2php/env` are gone.
- README and skill text rewritten.

## 0.1.2

- Claude Code skill renamed to `php_wp2cf`.

## 0.1.1

- Command renamed to `wp2cf`; Composer package `beehexacorp/wp2cf`.

## 0.1.0

- First release: survey, export (REST + crawl), scaffold, build, verify, visual compare and deploy in PHP 8.4+.
