# wp2cf (PHP edition)

**wp2cf** = **WP** (WordPress) to **CF** (Cloudflare). It migrates a public WordPress site to a **static site on Cloudflare Workers**. This edition has the whole pipeline written in **PHP 8.4+**, with no Astro, no Node framework and no Composer dependencies. Give it a URL: it keeps **every old URL**, downloads all media and theme assets, rebuilds each page as plain HTML that the original theme CSS still styles, checks URL coverage, compares the result with the live site pixel by pixel, and deploys a **noindex preview**. Going live is always a separate, deliberate step.

It is also a [Claude Code](https://claude.com/claude-code) skill, so an AI agent can run and supervise a migration.

> **Status: early (0.1.x).** Verified end to end on one Bricks/WooCommerce site: 209 pages, 3,635 assets, 100% URL coverage, average visual diff under 2%. No automated tests yet, and other themes may need fixes. Issues and pull requests are welcome.

## Requirements

- PHP 8.4+ with `curl`, `dom`, `mbstring`, and `gd` (for the visual compare)
- `bash` and `curl`
- Node with `npx`, for `wrangler` (the Cloudflare deploy tool) and, optionally, Playwright for screenshots. Without Playwright the compare falls back to a Chrome/Chromium binary, which cannot scroll, so expect false diffs on lazy-loaded pages.
- A Cloudflare account, only to deploy

Cloudflare Workers cannot run PHP, so the migrated site is static HTML. PHP is only the migration tool.

## Installation

The Composer package `beehexacorp/wp2cf` is not on Packagist yet, so install from source:

```bash
git clone https://github.com/beehexacorp/php_wp2cf.git
php php_wp2cf/bin/wp2cf help

# Optional: put wp2cf on your PATH (the examples below assume this)
mkdir -p ~/.local/bin && ln -s "$PWD/php_wp2cf/bin/wp2cf" ~/.local/bin/wp2cf

# As a Claude Code skill
mkdir -p ~/.claude/skills && ln -s "$PWD/php_wp2cf/skills/php_wp2cf" ~/.claude/skills/php_wp2cf
```

The agent instructions are in [`skills/php_wp2cf/SKILL.md`](skills/php_wp2cf/SKILL.md).

### Names

| What | Name |
| :-- | :-- |
| Command line | `wp2cf` |
| Composer package | `beehexacorp/wp2cf` |
| Claude Code skill | `php_wp2cf` (type `/php_wp2cf <url>`) |
| Repository | `beehexacorp/php_wp2cf` |

The skill is called `php_wp2cf` so it does not clash with the Node/Astro skill `wp2cf`. Both read the same config file and environment variables (`~/.config/wp2cf/env`, `WP2CF_*`).

## Usage

### Quick start

```bash
wp2cf migrate https://example.com ./example          # sample: 3 pages, preview deploy
wp2cf migrate https://example.com ./example --full   # the whole site
```

A run is a **sample of 3 pages** by default, so you can look at the result before migrating everything.

### Commands

| Command | Result |
| :-- | :-- |
| `wp2cf migrate <url> [workspace] [--full]` | the whole pipeline below |
| `wp2cf survey <url> --out <ws>` | WordPress check (exit 3 and a report if the site is not WordPress), REST availability, counts, theme, plugins, sitemaps, risks |
| `wp2cf export --out <ws> [--max-pages N] [--concurrency N]` | REST API + full crawl, assets downloaded to the same paths |
| `wp2cf scaffold --out <ws>` | `wrangler.jsonc`, `_redirects`, `_headers` |
| `wp2cf build --out <ws> [--preview]` | `dist/` with pages, `sitemap.xml`, `feed.xml`, `404.html` |
| `wp2cf verify --out <ws>` | URL coverage, broken links, empty files, 25 MB limit |
| `wp2cf compare --out <ws> --target <url>` | old / new / diff PNGs and a ranked report |
| `wp2cf deploy <ws> preview\|production` | deploy with wrangler |
| `wp2cf summary <ws>` | JSON summary of a run |

## Configuration

Optional file `~/.config/wp2cf/env` (or set the variables in your shell). Only `wp2cf migrate` and `wp2cf deploy` read
the file; for the other commands, export the variables in your shell:

| Variable | Meaning |
| :-- | :-- |
| `CLOUDFLARE_API_TOKEN`, `CLOUDFLARE_ACCOUNT_ID` | deploy credentials (or run `npx wrangler login`) |
| `WP2CF_PREVIEW_ZONE` | preview at `https://<site-slug>.<zone>` |
| `WP2CF_WORKSPACE` | parent folder for workspaces; each site goes in `<folder>/<host>` (default `$PWD/wp2cf-sites`) |
| `WP2CF_NO_DEPLOY=1`, `WP2CF_NO_COMPARE=1` | skip the deploy or the visual compare |
| `WP2CF_NO_PLAYWRIGHT=1`, `WP2CF_CHROME` | force the Chrome fallback, or pick the binary |

## Why

- WordPress hosting is a recurring cost and a security chore for sites that rarely change.
- A static site on Cloudflare is fast and cheap, and has no PHP or database to patch.
- Rebuilding a theme by hand is slow and changes the look. wp2cf keeps the original HTML and CSS.

## How it works

Everything stays in the workspace as plain files:

- `content/`: one HTML file per URL with JSON frontmatter. Edit `content/pages/*.html`, then run `wp2cf build --out <ws>` again.
- `public/`: downloaded assets at their original paths, so `/wp-content/uploads/...` still resolves.
- `dist/`: the build the Worker serves.
- `migration/`: survey, crawl, verify and compare results.

Design choices:

- **HTML, not Markdown.** The original theme CSS still applies, so the site looks the same without theming.
- **Shells** (header, sidebar, footer) are found by diffing pages of one template and stored once.
- **Fragments** (stylesheets, inline styles, scripts) are deduplicated. Comment, form, captcha and stats scripts are dropped.
- **Large files** over 25 MB (the Workers limit) stay on the origin and are listed.
- **Query-string pagination** (`?paged=2`, `?query-9-page=2`) is crawled and exported as static pages.

## Limits

A static site cannot do everything WordPress did. The tool flags these instead of hiding them:

- Forms, site search and new comments need a replacement (a Worker endpoint, a form service, client-side search).
- WooCommerce cart and checkout, memberships and logins cannot be migrated.
- Listing pages (blog, category, tag, pagination) are snapshots.
- Pages reachable only through JavaScript (infinite scroll, `admin-ajax`), or with no link, sitemap entry or REST record, are missed.
- Without the REST API only the crawl is used, so dates and categories are missing.
- A crawl stops at 5,000 URLs by default, also with `--full`; raise it with `--max-pages N`.

100% URL coverage only covers URLs the crawler found. Compare REST counts, listings and sitemaps with the live site before calling a full run done.

## Known issues

- A Download Monitor gate page differs 8-14% visually from the original (cause not diagnosed).
- One REST item was not crawled in the test run (not investigated).
- No automated tests yet.

## Responsible use

Only migrate sites you own or are authorised to migrate. Be gentle with small hosts: `wp2cf migrate <url> [workspace] --concurrency 2` (the crawl default is 6 parallel requests).

## Contributing

Issues and pull requests are welcome. Say which site type you tested on (theme, page builder, plugins) and attach the relevant part of `migration/verify.json` or `migration/compare/report.json`. Do not include private site data.

## More from Beehexa

Built by [Beehexa](https://www.beehexa.com/). The Node/Astro edition is wp2cf. Questions: hello@beehexa.com.
Other projects: [Beehexa open source](https://www.beehexa.com/resources/open-source/).

## License

[MIT](LICENSE)

## Read more on beehexa.com

- [We Moved a 216-Page WordPress Site to Static: Full Results](https://www.beehexa.com/blog/wordpress-to-static-benchmark/), the benchmark behind the numbers
- [Convert WordPress to a Static Site: 4 Methods Compared](https://www.beehexa.com/blog/wordpress-to-static-site/)
- [How to Migrate a WordPress Site to a New Host, or to a Static Site](https://www.beehexa.com/blog/migrate-wordpress-site/)
- [About this edition and the other wp2cf editions](https://www.beehexa.com/resources/open-source/php_wp2cf/)
