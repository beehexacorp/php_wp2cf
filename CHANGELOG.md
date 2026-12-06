# Changelog

## Unreleased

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
