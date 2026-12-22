#!/usr/bin/env bash
# One-shot pipeline: survey → export → scaffold → build → verify → local server → visual compare → preview deploy.
# Usage: run.sh <wordpress-url> [workspace] [--full] [export options, e.g. --max-pages N --concurrency 4]
#   default : SAMPLE — only 3 pages (homepage, one content page, one listing page), then a preview deploy
#   --full  : the whole site (every URL)
# Default workspace: ${WP2CF_WORKSPACE:-$PWD/wp2cf-sites}/<domain>
# Optional config file ~/.config/wp2cf/env (sourced): CLOUDFLARE_API_TOKEN, CLOUDFLARE_ACCOUNT_ID,
#   WP2CF_PREVIEW_ZONE (preview at <site-slug>.<zone>), WP2CF_WORKSPACE, WP2CF_NO_DEPLOY=1, WP2CF_NO_COMPARE=1
set -euo pipefail
[ -f "${WP2CF_CONFIG:-$HOME/.config/wp2cf/env}" ] && set -a && . "${WP2CF_CONFIG:-$HOME/.config/wp2cf/env}" && set +a
URL="${1:?usage: run.sh <wordpress-url> [workspace] [--full]}"; shift
B="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
php -r 'exit(PHP_VERSION_ID >= 80400 && extension_loaded("curl") && extension_loaded("dom") && extension_loaded("mbstring") ? 0 : 1);' \
  || { echo "wp2cf needs PHP 8.4+ with the curl, dom and mbstring extensions (compare also needs gd)"; exit 2; }
HOST=$(php -r '$u=$argv[1]; if(!str_starts_with($u,"http")) $u="https://$u"; echo preg_replace("/^www\./","",parse_url($u,PHP_URL_HOST));' "$URL")
WS="${WP2CF_WORKSPACE:-$PWD/wp2cf-sites}/$HOST"
if [ $# -gt 0 ] && [[ "$1" != --* ]]; then WS="$1"; shift; fi
MODE=--sample; EXPORT_ARGS=()
for x in "$@"; do if [ "$x" = --full ]; then MODE=""; else EXPORT_ARGS+=("$x"); fi; done
mkdir -p "$WS"; WS="$(cd "$WS" && pwd)"

# survey first: it checks that the site is WordPress; exit 3 = not WordPress (report already printed), stop here
SURVEY_RC=0; php "$B/survey.php" "$URL" --out "$WS" > /dev/null || SURVEY_RC=$?
if [ "$SURVEY_RC" = 3 ]; then exit 3; elif [ "$SURVEY_RC" != 0 ]; then echo "[wp2cf] survey failed (exit $SURVEY_RC)"; exit "$SURVEY_RC"; fi
php "$B/export.php" --out "$WS" $MODE ${EXPORT_ARGS[@]+"${EXPORT_ARGS[@]}"}
php "$B/scaffold.php" --out "$WS" > "$WS/migration/scaffold.json"
cat "$WS/migration/scaffold.json" >&2
php "$B/build.php" --out "$WS" > "$WS/migration/build.log" 2>&1 || { tail -30 "$WS/migration/build.log"; exit 1; }
php "$B/verify.php" --out "$WS" > /dev/null || echo "[wp2cf] verify reported problems (migration/verify.json)"

if [ "${WP2CF_NO_COMPARE:-}" != 1 ]; then
  # a port the OS says is free (a random 8800+N collides with another workspace's server)
  PORT=$(php -r '$s=stream_socket_server("tcp://127.0.0.1:0"); echo parse_url(stream_socket_get_name($s,false),PHP_URL_PORT);')
  (cd "$WS/dist" && exec php -S 127.0.0.1:$PORT > "$WS/migration/php-server.log" 2>&1) & SRV=$!
  trap 'kill $SRV 2>/dev/null || true' EXIT
  READY=""
  for i in $(seq 1 30); do
    kill -0 $SRV 2>/dev/null || break   # our server died: whatever answers on the port is not it
    curl -s -o /dev/null "http://127.0.0.1:$PORT/" && { READY=1; break; }; sleep 1
  done
  if [ -z "$READY" ]; then
    echo "[wp2cf] local server did not start on port $PORT, visual compare skipped (see $WS/migration/php-server.log)"
  else
    run_compare() { php "$B/compare.php" --out "$WS" --target "http://127.0.0.1:$PORT" --n 12 > /dev/null 2> "$WS/migration/compare.err"; }
    if ! run_compare; then
      # Playwright found but its browser is missing or outdated: install Chromium once, retry
      if grep -q "playwright install" "$WS/migration/compare.err" 2>/dev/null; then
        echo "[wp2cf] Chromium for Playwright is missing - installing it once"
        npx --yes playwright install chromium >> "$WS/migration/compare.err" 2>&1 || true
        run_compare || { echo "[wp2cf] compare failed, see $WS/migration/compare.err"; tail -5 "$WS/migration/compare.err" >&2; }
      else echo "[wp2cf] compare failed or skipped, see $WS/migration/compare.err"; tail -5 "$WS/migration/compare.err" >&2; fi
    fi
  fi
  kill $SRV 2>/dev/null || true
fi

PREVIEW=""
if [ "${WP2CF_NO_DEPLOY:-}" != 1 ]; then
  if [ -n "${CLOUDFLARE_API_TOKEN:-}" ] || npx --yes wrangler@4 whoami 2>/dev/null | grep -q "associated with"; then
    if bash "$B/deploy.sh" "$WS" preview > "$WS/migration/deploy.log" 2>&1; then
      PREVIEW=$(php -r '$s=json_decode(file_get_contents($argv[1]."/migration/scaffold.json"),true); $l=file_get_contents($argv[1]."/migration/deploy.log"); echo $s["previewUrl"] ?? (preg_match("#https://[^\s]+workers\.dev#",$l,$m)?$m[0]:"");' "$WS")
    else echo "[wp2cf] preview deploy failed:"; tail -20 "$WS/migration/deploy.log"; fi
  else echo "[wp2cf] no Cloudflare credentials — skipped deploy (npx wrangler login, or CLOUDFLARE_API_TOKEN)"; fi
fi
php "$B/summary.php" "$WS" "$PREVIEW"
