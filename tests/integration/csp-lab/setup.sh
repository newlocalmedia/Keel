#!/usr/bin/env bash
#
# Build the Script Policy lab cells (docs/review/probes/437-script-policy.md):
# throwaway WordPress 6.8, 6.9 and 7.2 sites on SQLite, each with this Keel
# checkout symlinked in and the lab fixture as a must-use plugin.
#
#   LAB=/tmp/keel-csp-lab WP="wp" bash tests/integration/csp-lab/setup.sh
#
# Needs php (with pdo_sqlite), WP-CLI (WP, default `wp`), curl and unzip.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
KEEL="$(cd "$HERE/../../.." && pwd)"
LAB="${LAB:-/tmp/keel-csp-lab}"
WP="${WP:-wp}"
CELLS="${CELLS:-w68:6.8:8068 w69:6.9:8069 w72:7.2:8072 m72:7.2:8073:multi}"
mkdir -p "$LAB"

if [ ! -d "$LAB/sqlite-database-integration" ]; then
	curl -sSL -o "$LAB/sqlite.zip" https://downloads.wordpress.org/plugin/sqlite-database-integration.latest-stable.zip
	unzip -q -o "$LAB/sqlite.zip" -d "$LAB"
fi

for cell in $CELLS; do
	IFS=: read -r name version port kind <<<"$cell"
	d="$LAB/$name"
	w() { $WP --allow-root --path="$d" "$@"; }
	rm -rf "$d" && mkdir -p "$d"
	w core download --version="$version" --quiet
	cp -r "$LAB/sqlite-database-integration" "$d/wp-content/plugins/"
	sed "s#{SQLITE_IMPLEMENTATION_FOLDER_PATH}#$d/wp-content/plugins/sqlite-database-integration#; s#{SQLITE_PLUGIN}#sqlite-database-integration/load.php#" \
		"$LAB/sqlite-database-integration/db.copy" > "$d/wp-content/db.php"
	w config create --dbname=wp --dbuser=x --dbpass=x --skip-check --quiet
	w config set WP_DEBUG true --raw --quiet
	w config set WP_DEBUG_LOG true --raw --quiet
	w config set WP_DEBUG_DISPLAY false --raw --quiet
	if [ "${kind:-}" = "multi" ]; then
		w core multisite-install --url="http://127.0.0.1:$port" --title="Keel CSP lab" --admin_user=labadmin --admin_password=labpass \
			--admin_email=labadmin@example.test --skip-email --skip-config --quiet
		w config set MULTISITE true --raw --quiet
		w config set SUBDOMAIN_INSTALL false --raw --quiet
		w config set DOMAIN_CURRENT_SITE "127.0.0.1:$port" --quiet
		w config set PATH_CURRENT_SITE / --quiet
		w config set SITE_ID_CURRENT_SITE 1 --raw --quiet
		w config set BLOG_ID_CURRENT_SITE 1 --raw --quiet
		w site create --slug=two --title="Site two" --quiet
	else
		w core install --url="http://127.0.0.1:$port" --title="Keel CSP lab" --admin_user=labadmin --admin_password=labpass \
			--admin_email=labadmin@example.test --skip-email --quiet
	fi
	w rewrite structure '/%postname%/' --quiet
	ln -sfn "$KEEL" "$d/wp-content/plugins/keel"
	if [ "${kind:-}" = "multi" ]; then
		w plugin activate keel --network --quiet
	else
		w plugin activate keel --quiet
	fi
	mkdir -p "$d/wp-content/mu-plugins/keel-csp-lab"
	cp "$HERE/lab-plugin.php" "$HERE/lab-text-template.php" "$HERE/lab-bare-template.php" "$HERE/lab-local.js" "$HERE/lab-entry.js" "$d/wp-content/mu-plugins/keel-csp-lab/"
	printf '<?php\nrequire __DIR__ . "/keel-csp-lab/lab-plugin.php";\n' > "$d/wp-content/mu-plugins/keel-csp-lab.php"
	for i in 1 2 3 4; do
		w post create --post_title="Post $i" --post_name="post-$i" --post_content="Body $i" --post_status=publish --quiet
	done
	w post create --post_type=page --post_title="Query" --post_name=q --post_status=publish --quiet \
		--post_content='<!-- wp:query {"queryId":7,"query":{"perPage":1,"pages":0,"offset":0,"postType":"post","order":"desc","orderBy":"date","inherit":false},"enhancedPagination":true} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --><!-- wp:query-pagination --><!-- wp:query-pagination-next /--><!-- /wp:query-pagination --></div><!-- /wp:query -->'
	echo "$name: WordPress $(w core version) at http://127.0.0.1:$port ($d)"
done
