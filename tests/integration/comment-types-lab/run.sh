#!/usr/bin/env bash
#
# Run the comment-types probes on every cell setup.sh built and grade them.
#
#   LAB=/tmp/keel-comment-types WP=wp bash tests/integration/comment-types-lab/run.sh
#
# Writes $LAB/results/<cell>-{base,keel}.json, results.txt and results.json.
# Exits 1 when any graded probe fails.

set -uo pipefail

LAB="${LAB:-/tmp/keel-comment-types}"
WP="${WP:-wp}"
PHP="${PHP:-php}"
HERE="$(cd "$(dirname "$0")" && pwd)"
CELLS="${CELLS:-w69-hpos w69-posts w72-hpos w72-posts}"

mkdir -p "$LAB/results"
for cell in $CELLS; do
	for side in base keel; do
		site="$LAB/$cell-$side"
		[ -d "$site" ] || { echo "missing $site: run setup.sh first" >&2; exit 2; }
		: > "$site/wp-content/debug.log"
		"$WP" --path="$site" --allow-root eval-file "$HERE/observe.php" 2>"$LAB/results/$cell-$side.stderr" \
			| sed -n '/^{/,$p' > "$LAB/results/$cell-$side.json"
		cp "$site/wp-content/debug.log" "$LAB/results/$cell-$side.debug.log" 2>/dev/null || true
		[ -s "$LAB/results/$cell-$side.json" ] || { echo "no observations from $site; see $LAB/results/$cell-$side.stderr" >&2; exit 2; }
	done
done

"$PHP" "$HERE/grade.php" "$LAB/results" "$(cat "$LAB/keel-build.sha" 2>/dev/null || echo unknown)" $CELLS
