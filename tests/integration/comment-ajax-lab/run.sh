#!/usr/bin/env bash
#
# Run the comment-ajax probes on the comment-types lab's sites and grade them.
#
#   LAB=/tmp/keel-comment-types WP=wp bash tests/integration/comment-types-lab/setup.sh
#   LAB=/tmp/keel-comment-types WP=wp bash tests/integration/comment-ajax-lab/run.sh
#
# Probe file: docs/review/probes/comment-ajax-moderation.md. For each cell it
# runs the baseline site once, the plugin site with comments off, and the
# plugin site again with comments turned on (SETTING_OFF), then restores the
# setting (SETTING_ON). Every request is a real admin-ajax POST through
# `php -S`, signed in with real auth cookies. Writes
# $LAB/ajax/<cell>-{base,keel,keel-on}.json and results.txt; exits 1 on a FAIL.

set -uo pipefail

LAB="${LAB:-/tmp/keel-comment-types}"
WP="${WP:-wp}"
PHP="${PHP:-php}"
HERE="$(cd "$(dirname "$0")" && pwd)"
CELLS="${CELLS:-w69-hpos w69-posts w72-hpos w72-posts}"
PORT="${PORT:-9560}"
SIDE="${LAB_SIDE:-keel}"
SETTING_OFF="${SETTING_OFF:-\$s = get_option( 'keel_settings', array() ); \$s['disable_comments'] = 'no'; update_option( 'keel_settings', \$s );}"
SETTING_ON="${SETTING_ON:-\$s = get_option( 'keel_settings', array() ); \$s['disable_comments'] = 'yes'; update_option( 'keel_settings', \$s );}"
# PHP for a must-use plugin that lets `review` through on the plugin site.
if [ -z "${ALLOW_REVIEW:-}" ]; then
	ALLOW_REVIEW='add_filter( '"'"'keel_allowed_comment_types'"'"', static function ( $t ) { $t[] = '"'"'review'"'"'; return $t; } );'
fi
OUT="$LAB/ajax"
mkdir -p "$OUT"

wpe() { "$WP" --path="$1" --allow-root "${@:2}" 2>/dev/null | sed -n '/^{/,$p'; }

observe() {
	local site="$1" port="$2" json="$3"
	local router="$site/ajax-router.php"
	cat > "$router" <<'PHPR'
<?php
if ( ! isset( $_SERVER['QUERY_STRING'] ) ) { $_SERVER['QUERY_STRING'] = ''; }
$uri = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
$f   = __DIR__ . $uri;
if ( '/' !== $uri && file_exists( $f ) && ! is_dir( $f ) && '.php' !== substr( $f, -4 ) ) { return false; }
if ( '/' !== $uri && is_dir( $f ) && file_exists( rtrim( $f, '/' ) . '/index.php' ) ) { require rtrim( $f, '/' ) . '/index.php'; return true; }
if ( '/' !== $uri && file_exists( $f ) && ! is_dir( $f ) ) { chdir( dirname( $f ) ); require $f; return true; }
require __DIR__ . '/index.php';
PHPR
	mkdir -p "$site/wp-content/mu-plugins"
	printf '<?php\n// Comment-ajax lab: an allowed comment type for P7.\n%s\n' "$ALLOW_REVIEW" > "$site/wp-content/mu-plugins/lab-allow-review.php"
	local log="$site/wp-content/debug.log" log_from=0
	[ -f "$log" ] && log_from="$(wc -c < "$log")"

	"$PHP" -d opcache.enable=0 -d realpath_cache_size=0 -S "127.0.0.1:$port" -t "$site" "$router" >"$OUT/server-$port.log" 2>&1 &
	local pid=$!
	for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$port/" && break; "$PHP" -r 'usleep(100000);'; done

	local marker="AJ$(date +%s)$RANDOM" fx
	fx="$(wpe "$site" eval-file "$HERE/fixtures.php" "$marker")"
	[ -n "$fx" ] || { echo "no fixtures from $site" >&2; kill "$pid"; return 2; }
	local acookie ecookie
	acookie="$("$PHP" -r 'echo json_decode($argv[1],true)["admin"]["cookie"];' "$fx")"
	ecookie="$("$PHP" -r 'echo json_decode($argv[1],true)["editor"]["cookie"];' "$fx")"

	local resp="$OUT/.resp-$port.jsonl"
	: > "$resp"
	local key role body ck code text
	while read -r key role body; do
		[ -n "$key" ] || continue
		ck="$acookie"; [ "$role" = editor ] && ck="$ecookie"
		text="$(curl -s -o - -w '\n%{http_code}' -H 'Host: lab.test' -H "Cookie: $ck" --data "$body" "http://127.0.0.1:$port/wp-admin/admin-ajax.php")"
		code="${text##*$'\n'}"
		text="${text%$'\n'*}"
		"$PHP" -r 'echo json_encode(array("key"=>$argv[1],"status"=>$argv[2],"body"=>substr($argv[3],0,4000))),"\n";' "$key" "$code" "$text" >> "$resp"
	done < <("$PHP" "$HERE/requests.php" "$fx")
	kill "$pid" 2>/dev/null; wait "$pid" 2>/dev/null

	local rd fatals=0
	rd="$(wpe "$site" eval-file "$HERE/read.php" "$fx")"
	[ -f "$log" ] && fatals="$(tail -c +$((log_from + 1)) "$log" | grep -c 'PHP Fatal error' || true)"
	"$PHP" -r '
		$http = array();
		foreach ( file( $argv[1], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $l ) { $r = json_decode( $l, true ); $http[ $r["key"] ] = $r; }
		echo json_encode( array( "fixtures" => json_decode( $argv[2], true ), "http" => $http, "read" => json_decode( $argv[3], true ), "fatals" => (int) $argv[4] ) ), "\n";
	' "$resp" "$fx" "${rd:-null}" "$fatals" > "$json"
}

i=0
for cell in $CELLS; do
	base="$LAB/$cell-base" plug="$LAB/$cell-$SIDE"
	[ -d "$base" ] && [ -d "$plug" ] || { echo "missing $cell sites: run comment-types-lab/setup.sh first" >&2; exit 2; }
	observe "$base" $((PORT + i)) "$OUT/$cell-base.json" || exit 2
	observe "$plug" $((PORT + i + 1)) "$OUT/$cell-$SIDE.json" || exit 2
	"$WP" --path="$plug" --allow-root eval "$SETTING_OFF" >/dev/null 2>&1
	observe "$plug" $((PORT + i + 2)) "$OUT/$cell-$SIDE-on.json"; rc=$?
	"$WP" --path="$plug" --allow-root eval "$SETTING_ON" >/dev/null 2>&1
	[ "$rc" = 0 ] || exit 2
	i=$((i + 3))
done

sha=unknown
for f in "$LAB/keel-build.sha" "$LAB/plugin-build.sha"; do [ -s "$f" ] && sha="$(cat "$f")" && break; done
LAB_SIDE="$SIDE" "$PHP" "$HERE/grade.php" "$OUT" "$sha" $CELLS
