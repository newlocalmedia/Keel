#!/usr/bin/env bash
#
# Run the Script Policy probes against the cells setup.sh built.
#
#   LAB=/tmp/keel-csp-lab WP="wp" bash tests/integration/csp-lab/run.sh [output-dir]
#
# Starts php -S for each cell and for the cdn (:9998) and evil (:9999) hosts,
# runs probes.cjs (Node with Playwright and Chromium), and stops the servers.
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
LAB="${LAB:-/tmp/keel-csp-lab}"
OUT="${1:-$LAB/results}"
CELLS="${CELLS:-w68:6.8:8068 w69:6.9:8069 w72:7.2:8072 m72:7.2:8073:multi}"
mkdir -p "$OUT"
pids=()
for cell in $CELLS; do
	IFS=: read -r name version port kind <<<"$cell"
	[ -d "$LAB/$name" ] || continue
	: > "$LAB/$name/wp-content/debug.log"
	: > "$LAB/$name/wp-content/lab-writes.log"
	(cd "$LAB/$name" && PHP_CLI_SERVER_WORKERS=4 exec php -S "127.0.0.1:$port" >"$OUT/server-$name.log" 2>&1) & pids+=($!)
done
php -S 127.0.0.1:9998 "$HERE/origin-router.php" >"$OUT/server-cdn.log" 2>&1 & pids+=($!)
php -S 127.0.0.1:9999 "$HERE/origin-router.php" >"$OUT/server-evil.log" 2>&1 & pids+=($!)
for port in 9998 9999 $(for c in $CELLS; do echo "$c" | cut -d: -f3; done); do
	for _ in $(seq 1 100); do curl -s -o /dev/null "http://127.0.0.1:$port/" && break; done
done
LAB="$LAB" CELLS="$CELLS" node "$HERE/probes.cjs" "$OUT"
status=$?
kill "${pids[@]}" 2>/dev/null
wait 2>/dev/null
exit $status
