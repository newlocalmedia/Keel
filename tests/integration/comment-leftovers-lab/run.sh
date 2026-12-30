#!/usr/bin/env bash
#
# Run the comment-leftovers probes on the comment-types lab's sites and grade them.
#
#   LAB=/tmp/keel-comment-types WP=wp bash tests/integration/comment-types-lab/setup.sh
#   LAB=/tmp/keel-comment-types WP=wp bash tests/integration/comment-leftovers-lab/run.sh
#
# Probe file: docs/review/probes/comment-leftovers.md. Reuses the sites that
# comment-types-lab/setup.sh builds (rebuild them after each Keel change; only
# committed code is exported). Serves each site with `php -S` on 127.0.0.1 for
# the admin-screen rows, signed in with real auth cookies. Writes
# $LAB/leftovers/<cell>-{base,keel}.json and results.txt; exits 1 on a FAIL.

set -uo pipefail

LAB="${LAB:-/tmp/keel-comment-types}"
WP="${WP:-wp}"
PHP="${PHP:-php}"
HERE="$(cd "$(dirname "$0")" && pwd)"
CELLS="${CELLS:-w69-hpos w69-posts w72-hpos w72-posts}"
PORT="${PORT:-9530}"
OUT="$LAB/leftovers"
mkdir -p "$OUT"

wpe() { "$WP" --path="$1" --allow-root "${@:2}" 2>/dev/null | sed -n '/^{/,$p'; }

observe() {
	local site="$1" port="$2" json="$3"
	local router="$site/leftovers-router.php"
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
	"$PHP" -d opcache.enable=0 -S "127.0.0.1:$port" -t "$site" "$router" >"$OUT/server-$port.log" 2>&1 &
	local pid=$!
	for _ in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$port/" && break; "$PHP" -r 'usleep(100000);'; done

	local marker="LO$(date +%s)$RANDOM"
	local fx
	fx="$(wpe "$site" eval-file "$HERE/fixtures.php" "$marker")"
	[ -n "$fx" ] || { echo "no fixtures from $site" >&2; kill "$pid"; return 2; }
	jq_() { "$PHP" -r '$d=json_decode(stream_get_contents(STDIN),true); foreach(explode(".",$argv[1]) as $k){$d=$d[$k]??"";} echo is_scalar($d)?$d:json_encode($d);' "$1" <<<"$fx"; }
	local post comment note review acookie ecookie
	post="$(jq_ post)"; comment="$(jq_ comment)"; note="$(jq_ note)"; review="$(jq_ review)"
	acookie="$(jq_ admin.cookie)"; ecookie="$(jq_ editor.cookie)"

	local U="http://127.0.0.1:$port" H="Host: lab.test"
	# get <cookie|-> <path> -> "status leak(0|1) note(0|1) review(0|1)"
	get() {
		local ck=() body
		[ "$1" != - ] && ck=( -H "Cookie: $1" )
		body="$(curl -s -o - -w '\n%{http_code}' -H "$H" "${ck[@]}" "$U$2")"
		local status="${body##*$'\n'}"
		body="${body%$'\n'*}"
		printf '%s %d %d %d' "$status" \
			"$(grep -c "comment-$marker" <<<"$body")" "$(grep -c "note-$marker" <<<"$body")" "$(grep -c "review-$marker" <<<"$body")"
	}
	post_() { curl -s -o /dev/null -w '%{http_code}' -H "$H" -H "Cookie: $1" --data "$3" "$U$2"; }

	local r=()
	r+=( "\"P1_list\":\"$(get "$acookie" /wp-admin/edit-comments.php)\"" )
	r+=( "\"P1_all\":\"$(get "$acookie" '/wp-admin/edit-comments.php?comment_status=all')\"" )
	r+=( "\"P1_post\":\"$(get "$acookie" "/wp-admin/edit-comments.php?p=$post")\"" )
	r+=( "\"P2_admin\":\"$(get "$acookie" "/wp-admin/comment.php?action=editcomment&c=$comment")\"" )
	r+=( "\"P2_editor\":\"$(get "$ecookie" "/wp-admin/comment.php?action=editcomment&c=$comment")\"" )
	r+=( "\"P11_list\":\"$(get - /wp-admin/edit-comments.php)\"" )
	r+=( "\"P11_edit\":\"$(get - "/wp-admin/comment.php?action=editcomment&c=$comment")\"" )
	r+=( "\"P6_admin\":\"$(post_ "$acookie" /wp-admin/admin-ajax.php "action=replyto-comment&_ajax_nonce-replyto-comment=$(jq_ admin.nonces.replyto-comment)&comment_post_ID=$post&comment_ID=$comment&content=reply-$marker-a")\"" )
	r+=( "\"P6_editor\":\"$(post_ "$ecookie" /wp-admin/admin-ajax.php "action=replyto-comment&_ajax_nonce-replyto-comment=$(jq_ editor.nonces.replyto-comment)&comment_post_ID=$post&comment_ID=$comment&content=reply-$marker-e")\"" )
	r+=( "\"P3\":\"$(post_ "$acookie" /wp-admin/comment.php "action=editedcomment&comment_ID=$comment&comment_post_ID=$post&_wpnonce=$(jq_ "admin.nonces.update-comment_$comment")&content=edited-$marker&comment_status=1&newcomment_author=Visitor&newcomment_author_email=v@example.com")\"" )
	r+=( "\"P4_unapprove\":\"$(get "$acookie" "/wp-admin/comment.php?action=unapprovecomment&c=$comment&_wpnonce=$(jq_ "admin.nonces.approve-comment_$comment")")\"" )
	r+=( "\"P4_spam\":\"$(get "$acookie" "/wp-admin/comment.php?action=spamcomment&c=$comment&_wpnonce=$(jq_ "admin.nonces.delete-comment_$comment")")\"" )
	r+=( "\"P4_trash\":\"$(get "$acookie" "/wp-admin/comment.php?action=trashcomment&c=$comment&_wpnonce=$(jq_ "admin.nonces.delete-comment_$comment")")\"" )
	r+=( "\"P5_view\":\"$(get "$acookie" "/wp-admin/comment.php?action=editcomment&c=$note")\"" )
	r+=( "\"P5_save\":\"$(post_ "$acookie" /wp-admin/comment.php "action=editedcomment&comment_ID=$note&comment_post_ID=$(jq_ draft)&_wpnonce=$(jq_ "admin.nonces.update-comment_$note")&content=note-edited-$marker&comment_status=0&newcomment_author=admin&newcomment_author_email=admin@example.com")\"" )
	if [ "$review" != 0 ]; then
		r+=( "\"R1_view\":\"$(get "$acookie" "/wp-admin/comment.php?action=editcomment&c=$review")\"" )
	fi
	r+=( "\"R2\":\"$(get "$acookie" /wp-admin/options-discussion.php)\"" )
	kill "$pid" 2>/dev/null; wait "$pid" 2>/dev/null

	local rd
	rd="$(wpe "$site" eval-file "$HERE/read.php" "$post" "$comment" "$note" "$marker")"
	local IFS=,
	printf '{"marker":"%s","fixtures":%s,"http":{%s},"read":%s}\n' "$marker" "$fx" "${r[*]}" "${rd:-null}" > "$json"
}

i=0
for cell in $CELLS; do
	for side in base keel; do
		site="$LAB/$cell-$side"
		[ -d "$site" ] || { echo "missing $site: run comment-types-lab/setup.sh first" >&2; exit 2; }
		observe "$site" $((PORT + i)) "$OUT/$cell-$side.json" || exit 2
		i=$((i + 1))
	done
done

"$PHP" "$HERE/grade.php" "$OUT" "$(cat "$LAB/keel-build.sha" 2>/dev/null || echo unknown)" $CELLS
