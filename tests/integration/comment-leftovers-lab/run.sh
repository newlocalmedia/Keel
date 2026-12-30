#!/usr/bin/env bash
#
# Run the comment-leftovers probes on the comment-types lab's sites and grade them.
#
#   LAB=/tmp/keel-comment-types WP=wp bash tests/integration/comment-types-lab/setup.sh
#   LAB=/tmp/keel-comment-types WP=wp bash tests/integration/comment-leftovers-lab/run.sh
#
# Probe files: docs/review/probes/comment-leftovers.md and
# comment-leftovers-review.md. Reuses the sites that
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
# PHP that turns the plugin's comments-off setting off and on (P17).
SETTING_OFF="${SETTING_OFF:-\$s = get_option( 'keel_settings', array() ); \$s['disable_comments'] = 'no'; update_option( 'keel_settings', \$s );}"
SETTING_ON="${SETTING_ON:-\$s = get_option( 'keel_settings', array() ); \$s['disable_comments'] = 'yes'; update_option( 'keel_settings', \$s );}"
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
	mkdir -p "$site/wp-content/mu-plugins"
	cat > "$site/wp-content/mu-plugins/lab-sidebar.php" <<'PHPM'
<?php
// Comment-leftovers lab: a sidebar for P17's widget placement.
add_action( 'widgets_init', static function () { register_sidebar( array( 'id' => 'lab-sidebar', 'name' => 'Lab sidebar' ) ); } );
PHPM
	local log="$site/wp-content/debug.log"
	local log_from=0
	[ -f "$log" ] && log_from="$(wc -c < "$log")"

	"$PHP" -d opcache.enable=0 -d realpath_cache_size=0 -S "127.0.0.1:$port" -t "$site" "$router" >"$OUT/server-$port.log" 2>&1 &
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
	# get <cookie|-> <path> [post data] -> "status leak(0|1) note(0|1) review(0|1) redirect-path"
	# A leak is any hidden comment's marker text (every hidden fixture has one).
	get() {
		local ck=() data=() body
		[ "$1" != - ] && ck=( -H "Cookie: $1" )
		[ -n "${3:-}" ] && data=( --data "$3" )
		body="$(curl -s -o - -w '\n%{http_code} %{redirect_url}' -H "$H" "${ck[@]}" "${data[@]}" "$U$2")"
		local tail="${body##*$'\n'}"
		body="${body%$'\n'*}"
		local status="${tail%% *}" redir="${tail#* }"
		redir="$(sed -E 's#^https?://[^/]+##; s#\?.*##' <<<"$redir")"
		printf '%s %d %d %d %s' "$status" \
			"$( (grep -c "comment-$marker" <<<"$body") || true)" "$( (grep -c "note-$marker" <<<"$body") || true)" "$( (grep -c "review-$marker" <<<"$body") || true)" "${redir:--}"
	}
	post_() { local o; o="$(get "$1" "$2" "$3")"; printf '%s 0 0 0 %s' "${o%% *}" "${o##* }"; }
	n_() { jq_ "admin.nonces.$1"; }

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
	local su ss st
	su="$(jq_ single.unapprove)"; ss="$(jq_ single.spam)"; st="$(jq_ single.trash)"
	r+=( "\"P4_unapprove\":\"$(get "$acookie" "/wp-admin/comment.php?action=unapprovecomment&c=$su&_wpnonce=$(n_ "approve-comment_$su")")\"" )
	r+=( "\"P4_spam\":\"$(get "$acookie" "/wp-admin/comment.php?action=spamcomment&c=$ss&_wpnonce=$(n_ "delete-comment_$ss")")\"" )
	r+=( "\"P4_trash\":\"$(get "$acookie" "/wp-admin/comment.php?action=trashcomment&c=$st&_wpnonce=$(n_ "delete-comment_$st")")\"" )
	r+=( "\"P5_view\":\"$(get "$acookie" "/wp-admin/comment.php?action=editcomment&c=$note")\"" )
	r+=( "\"P5_save\":\"$(post_ "$acookie" /wp-admin/comment.php "action=editedcomment&comment_ID=$note&comment_post_ID=$(jq_ draft)&_wpnonce=$(jq_ "admin.nonces.update-comment_$note")&content=note-edited-$marker&comment_status=0&newcomment_author=admin&newcomment_author_email=admin@example.com")\"" )
	# P12: bulk actions, under each comment_type and with none.
	local bn a t
	bn="$(n_ bulk-comments)"
	for a in unapprove approve spam trash delete; do
		r+=( "\"P12_typed_$a\":\"$(get "$acookie" "/wp-admin/edit-comments.php?comment_type=note&action=$a&delete_comments%5B%5D=$(jq_ "bulk.typed.$a")&_wpnonce=$bn")\"" )
		r+=( "\"P12_untyped_$a\":\"$(get "$acookie" "/wp-admin/edit-comments.php?action=$a&delete_comments%5B%5D=$(jq_ "bulk.untyped.$a")&_wpnonce=$bn")\"" )
	done
	# P14: comment_type values core ignores or honours, and POST overriding GET.
	for t in note reaction 0 order_note; do
		r+=( "\"P14_$t\":\"$(get "$acookie" "/wp-admin/edit-comments.php?comment_type=$t")\"" )
	done
	r+=( "\"P14_post\":\"$(get "$acookie" "/wp-admin/edit-comments.php?comment_type=note" "comment_type=")\"" )
	# P15: c and comment_ID disagree; P16: the reverse, for a Note.
	local p15 note2 v
	p15="$(jq_ p15)"; note2="$(jq_ note2)"
	for v in "note:c=$note" "zero:c=0" "abc:c=abc" "array:c%5B%5D=1"; do
		r+=( "\"P15_${v%%:*}\":\"$(post_ "$acookie" "/wp-admin/comment.php?${v#*:}" "action=editedcomment&comment_ID=$p15&comment_post_ID=$post&_wpnonce=$(n_ "update-comment_$p15")&content=edited2-${v%%:*}-$marker&comment_status=1&newcomment_author=Visitor&newcomment_author_email=v@example.com")\"" )
	done
	r+=( "\"P16\":\"$(post_ "$acookie" "/wp-admin/comment.php?c=$p15" "action=editedcomment&comment_ID=$note2&comment_post_ID=$(jq_ draft)&_wpnonce=$(n_ "update-comment_$note2")&content=note2-edited-$marker&comment_status=0&newcomment_author=admin&newcomment_author_email=admin@example.com")\"" )
	# P13: Empty Trash and Empty Spam under an admitted type (last: it deletes rows).
	local later
	later="$(jq_ later | sed 's/ /%20/')"
	r+=( "\"P13_trash\":\"$(get "$acookie" "/wp-admin/edit-comments.php?comment_type=note&comment_status=trash&delete_all=1&pagegen_timestamp=$later&_wpnonce=$bn")\"" )
	r+=( "\"P13_spam\":\"$(get "$acookie" "/wp-admin/edit-comments.php?comment_type=note&comment_status=spam&delete_all=1&pagegen_timestamp=$later&_wpnonce=$bn")\"" )
	# P17: widget placement across a load of the widget screens, setting off, setting on.
	place() { "$WP" --path="$site" --allow-root eval '$s = get_option( "sidebars_widgets" ); echo in_array( "recent-comments-2", (array) ( $s["lab-sidebar"] ?? array() ), true ) ? "kept" : ( in_array( "recent-comments-2", (array) ( $s["wp_inactive_widgets"] ?? array() ), true ) ? "inactive" : "gone" );' 2>/dev/null | tail -1; }
	local w1 w2 w3 wr
	get "$acookie" /wp-admin/widgets.php >/dev/null
	wr="$(get "$acookie" "/?rest_route=/wp/v2/sidebars&context=edit&_wpnonce=$(n_ wp_rest)")"
	w1="$(place)"
	"$WP" --path="$site" --allow-root eval "$SETTING_OFF" >/dev/null 2>&1
	get "$acookie" /wp-admin/widgets.php >/dev/null
	w2="$(place)"
	"$WP" --path="$site" --allow-root eval "$SETTING_ON" >/dev/null 2>&1
	get "$acookie" /wp-admin/widgets.php >/dev/null
	w3="$(place)"
	r+=( "\"P17\":\"${wr%% *} $w1 $w2 $w3\"" )

	if [ "$review" != 0 ]; then
		r+=( "\"R1_view\":\"$(get "$acookie" "/wp-admin/comment.php?action=editcomment&c=$review")\"" )
	fi
	r+=( "\"R2\":\"$(get "$acookie" /wp-admin/options-discussion.php)\"" )
	kill "$pid" 2>/dev/null; wait "$pid" 2>/dev/null

	local rd
	local ids
	ids="$("$PHP" -r '$d=json_decode($argv[1],true); $i=array($d["p15"],$d["note2"],$d["in_trash"],$d["in_spam"]); foreach(array("single","odd") as $k){$i=array_merge($i,array_values($d[$k]));} foreach($d["bulk"] as $v){$i=array_merge($i,array_values($v));} echo implode(",",$i);' "$fx")"
	rd="$(wpe "$site" eval-file "$HERE/read.php" "$post" "$comment" "$note" "$marker" "$ids")"
	local fatals=0
	[ -f "$log" ] && fatals="$(tail -c +$((log_from + 1)) "$log" | grep -c 'PHP Fatal error' || true)"
	r+=( "\"P18\":\"$fatals\"" )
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
graded=$?
# The grader must also fail broken observations (Codex review of #459, finding 5).
"$PHP" "$HERE/grade-selftest.php" "$OUT" "${CELLS%% *}" || graded=1
exit $graded
