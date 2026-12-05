# php_wp2cf

`wp2php`: a Claude Code skill that migrates a public WordPress site to a static site on Cloudflare Workers, with the whole pipeline written in PHP 8.4+ (no Astro, no npm packages). PHP version of [wp2cf](https://github.com/beehexacorp/wp2cf).

Pipeline: survey, export (REST API + crawl), build, verify (URL coverage, broken links), visual compare, deploy a noindex preview, go live after owner approval.

Install: `ln -s "$PWD/skills/wp2php" ~/.claude/skills/wp2php`, then `/wp2php <url>`. See `skills/wp2php/SKILL.md`.

Status: tested end to end on one site (otimo.vn). Known open issue: a Download Monitor gate page differs 8-14% visually.
