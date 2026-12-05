# Changelog

## 0.1.0

- First release: survey, export (REST + crawl), scaffold, build, verify, visual compare and deploy in PHP 8.4+.
- `wp2cf` command line entry point (wp = WordPress, cf = Cloudflare) and Claude Code skill.

## 0.1.1

- The command is now `wp2cf` (wp = WordPress, cf = Cloudflare); Composer package `beehexacorp/wp2cf`. The Claude Code skill is still named `wp2php` here.

## 0.1.2

- The Claude Code skill is now `php_wp2cf` (`/php_wp2cf <url>`), matching the repository name and not clashing with the Node skill `wp2cf`. Environment variables (`WP2PHP_*`) and `~/.config/wp2php/env` are unchanged.
