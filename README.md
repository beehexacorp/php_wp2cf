# wp2cf (PHP)

**wp2cf**: `wp` = WordPress, `cf` = Cloudflare. Migrate a public WordPress site to a **static site on Cloudflare Workers**, with the whole pipeline written in **PHP 8.4+**. No Astro, no Node framework, no Composer dependencies.

You give it a URL. It keeps **every old URL**, downloads all media and theme assets, rebuilds the pages as plain HTML that the original theme CSS still styles, checks 100% URL coverage, diffs the result against the live site pixel by pixel, and deploys a **noindex preview**. Going live is a manual, deliberate step.

It also ships as a [Claude Code](https://claude.com/claude-code) skill (skill name `php_wp2cf`, to avoid clashing with the Node skill `wp2cf`: `/php_wp2cf <url>`), so an AI agent can run and supervise the migration.

> Status: early (0.1.2). Verified end to end on one Bricks/WooCommerce site (209 pages, 3,635 assets, 100% URL coverage, average visual diff under 2%). There are no automated tests yet. Expect rough edges on other themes. Issues and pull requests are welcome.

## Why

- WordPress hosting is a recurring cost and a security chore for sites that rarely change.
- A static site on Cloudflare is fast, cheap and has no PHP or database to patch.
- Rebuilding a theme by hand is slow and changes the look. wp2cf keeps the original HTML and CSS.

## What it does

| Step | Command | Result |
| :-- | :-- | :-- |
| Survey | `wp2cf survey <url> --out <ws>` | REST availability, counts, theme, plugins, sitemaps, risks |
| Export | `wp2cf export --out <ws>` | REST API + full crawl, assets downloaded to the same paths |
| Scaffold | `wp2cf scaffold --out <ws>` | `wrangler.jsonc`, `_redirects`, `_headers` |
| Build | `wp2cf build --out <ws>` | `dist/` with pages, `sitemap.xml`, `feed.xml`, `404.html` |
| Verify | `wp2cf verify --out <ws>` | URL coverage, broken links, empty files, 25 MB limit |
| Compare | `wp2cf compare --out <ws> --target <url>` | old / new / diff PNGs and a ranked report |
| Deploy | `wp2cf deploy <ws> preview` | noindex preview on `workers.dev` |

`wp2cf migrate <url>` runs all of it. By default it migrates a **sample of 3 pages** so you can look at the result first; add `--full` for the whole site.

## Requirements

- PHP 8.4+ with `curl`, `dom`, `mbstring` (and `gd` for the visual compare)
- `bash` and `curl`
- Node with `npx` for `wrangler` (the Cloudflare deploy tool) and, optionally, Playwright for the screenshot helper. Without Playwright it falls back to a Chrome/Chromium binary, which cannot scroll, so expect false diffs on lazy-loaded pages.
- A Cloudflare account, only for deploying

Cloudflare Workers cannot run PHP, so the migrated site is static HTML. PHP is only the migration tool.

## Install

With Composer:

```bash
composer global require beehexacorp/wp2cf
wp2cf help
```

From source:

```bash
git clone https://github.com/beehexacorp/php_wp2cf.git
php php_wp2cf/bin/wp2cf help
```

As a Claude Code skill:

```bash
ln -s "$PWD/php_wp2cf/skills/php_wp2cf" ~/.claude/skills/php_wp2cf
```

then type `/php_wp2cf https://example.com` in Claude Code. The agent instructions are in [`skills/php_wp2cf/SKILL.md`](skills/php_wp2cf/SKILL.md).

## Quick start

```bash
wp2cf migrate https://example.com ./example          # sample: 3 pages, preview deploy
wp2cf migrate https://example.com ./example --full   # the whole site
```

Optional config in `~/.config/wp2php/env`: `CLOUDFLARE_API_TOKEN`, `CLOUDFLARE_ACCOUNT_ID`, `WP2PHP_PREVIEW_ZONE`, `WP2PHP_WORKSPACE`, `WP2PHP_NO_DEPLOY=1`, `WP2PHP_NO_COMPARE=1`, `WP2PHP_NO_PLAYWRIGHT=1`, `WP2PHP_CHROME`.

Everything stays in the workspace as plain files: `content/` (one HTML file per URL with JSON frontmatter), `public/` (assets), `dist/` (the build), `migration/` (survey, crawl, verify and compare results). Edit `content/pages/*.html`, run `wp2cf build` again.

## How it works

- **Content** is kept as HTML, not Markdown, so the original theme CSS still applies and the site looks the same without theming.
- **Shells** (header, sidebar, footer) are found by diffing pages of the same template and are stored once.
- **Fragments** (stylesheets, inline styles, scripts) are deduplicated. Comment, form, captcha and stats scripts are dropped.
- **Assets** keep their original paths, so `/wp-content/uploads/...` still resolves. Files over 25 MB (the Workers limit) stay on the origin and are listed.
- Query-string pagination (`?paged=2`, `?query-9-page=2`) is crawled and exported as static pages.

## Limits

A static site cannot do everything WordPress did. The tool flags these instead of hiding them:

- Forms, site search and new comments need a replacement (a Worker endpoint, a form service, client-side search).
- WooCommerce cart and checkout, memberships and logins cannot be migrated.
- Listing pages (blog, category, tag, pagination) are snapshots.
- Pages reachable only through JavaScript (infinite scroll, `admin-ajax`) or with no links, sitemap entry or REST record are missed.
- Without the REST API only the crawl is used, so dates and categories are missing.

100% URL coverage only covers URLs the crawler found. Compare REST counts, listings and sitemaps with the live site before calling a full run done.

## Responsible use

Only migrate sites you own or are authorised to migrate. Be gentle with small hosts (`--concurrency 2`).

## Known issues

- A Download Monitor gate page differs 8-14% visually from the original (cause not diagnosed).
- One REST item was not crawled in the test run (not investigated).
- No automated tests yet.

## Contributing

Issues and pull requests are welcome. Please describe the site type you tested on (theme, page builder, plugins) and attach the relevant part of `migration/verify.json` or `migration/compare/report.json`. Do not include private site data.

## Credits

Built by [Beehexa](https://www.beehexa.com/), the PHP counterpart of wp2cf (Node and Astro). Questions: hello@beehexa.com.

## Licence

[MIT](LICENSE)
