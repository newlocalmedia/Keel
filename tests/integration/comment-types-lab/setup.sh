#!/usr/bin/env bash
#
# Build the comment-types lab: WordPress 6.9 and 7.2, each with WooCommerce on
# HPOS and on posts storage, each as a baseline site (WordPress + WooCommerce)
# and a Keel site built the same way with Keel's comments-off default on.
#
#   LAB=/tmp/keel-comment-types WP=wp bash tests/integration/comment-types-lab/setup.sh
#
# KEEL_SRC (default: this repository) and KEEL_REF (default: HEAD) choose the
# Keel build; it is exported with `git archive`, so only committed code runs.
# Needs PHP with pdo_sqlite, WP-CLI, curl and unzip. Never point it at a real site.

set -euo pipefail

LAB="${LAB:-/tmp/keel-comment-types}"
WP="${WP:-wp}"
HERE="$(cd "$(dirname "$0")" && pwd)"
KEEL_SRC="${KEEL_SRC:-$(cd "$HERE/../../.." && pwd)}"
KEEL_REF="${KEEL_REF:-HEAD}"
CELLS="${CELLS:-w69-hpos w69-posts w72-hpos w72-posts}"
# DB=sqlite (default) or DB=mysql. For mysql, MYSQL_HOST (default
# 127.0.0.1:33306), MYSQL_USER (root) and MYSQL_PASS ('') name a scratch
# MariaDB or MySQL server; each site gets its own database, dropped first.
DB="${DB:-sqlite}"
MYSQL_HOST="${MYSQL_HOST:-127.0.0.1:33306}"
MYSQL_USER="${MYSQL_USER:-root}"
MYSQL_PASS="${MYSQL_PASS:-}"

# WooCommerce 11.1+ needs WordPress 7.1, so 6.9 cells run the last release that
# supports it.
WOO_69="${WOO_69:-11.0.2}"
WOO_72="${WOO_72:-11.4.1}"

mkdir -p "$LAB/dl"
fetch() { [ -s "$LAB/dl/$1" ] || curl -fsSL -o "$LAB/dl/$1" "$2"; }
fetch wordpress-6.9.zip https://wordpress.org/wordpress-6.9.zip
fetch wordpress-7.2.zip https://wordpress.org/wordpress-7.2.zip
fetch sqlite.zip https://downloads.wordpress.org/plugin/sqlite-database-integration.latest-stable.zip
fetch "woocommerce-$WOO_69.zip" "https://downloads.wordpress.org/plugin/woocommerce.$WOO_69.zip"
fetch "woocommerce-$WOO_72.zip" "https://downloads.wordpress.org/plugin/woocommerce.$WOO_72.zip"

rm -rf "$LAB/keel-build"
mkdir -p "$LAB/keel-build"
git -C "$KEEL_SRC" archive "$KEEL_REF" | tar -x -C "$LAB/keel-build"
git -C "$KEEL_SRC" rev-parse --short "$KEEL_REF" > "$LAB/keel-build.sha"

wpc() { "$WP" --path="$1" --allow-root --quiet "${@:2}" 2> >(grep -v -E 'Deprecated|^$' >&2 || true); }

build_site() {
	local dir="$1" ver="$2" woo="$3" storage="$4" keel="$5"
	rm -rf "$dir"
	mkdir -p "$dir"
	unzip -q "$LAB/dl/wordpress-$ver.zip" -d "$dir.tmp"
	mv "$dir.tmp/wordpress/"* "$dir/"
	rm -rf "$dir.tmp"
	unzip -q "$LAB/dl/woocommerce-$woo.zip" -d "$dir/wp-content/plugins"
	if [ "$DB" = mysql ]; then
		local dbname
		dbname="lab_$(basename "$dir" | tr -c 'a-z0-9\n' '_')"
		mariadb -h "${MYSQL_HOST%%:*}" -P "${MYSQL_HOST##*:}" -u "$MYSQL_USER" ${MYSQL_PASS:+-p"$MYSQL_PASS"} \
			-e "DROP DATABASE IF EXISTS \`$dbname\`; CREATE DATABASE \`$dbname\`;"
		wpc "$dir" config create --dbname="$dbname" --dbuser="$MYSQL_USER" --dbpass="$MYSQL_PASS" --dbhost="$MYSQL_HOST" --skip-check
	else
		unzip -q "$LAB/dl/sqlite.zip" -d "$dir/wp-content/plugins"
		sed -e "s#{SQLITE_IMPLEMENTATION_FOLDER_PATH}#$dir/wp-content/plugins/sqlite-database-integration#" \
			-e "s#{SQLITE_PLUGIN}#sqlite-database-integration/load.php#" \
			"$dir/wp-content/plugins/sqlite-database-integration/db.copy" > "$dir/wp-content/db.php"
		wpc "$dir" config create --dbname=lab --dbuser=lab --dbpass=lab --skip-check
	fi
	wpc "$dir" config set WP_DEBUG true --raw
	wpc "$dir" config set WP_DEBUG_LOG true --raw
	wpc "$dir" config set WP_DEBUG_DISPLAY false --raw
	wpc "$dir" core install --url=http://lab.test --title=Lab --admin_user=admin --admin_password=pw --admin_email=admin@example.com --skip-email
	wpc "$dir" option update woocommerce_custom_orders_table_enabled "$([ "$storage" = hpos ] && echo yes || echo no)"
	wpc "$dir" plugin activate woocommerce || true
	wpc "$dir" option update woocommerce_custom_orders_table_enabled "$([ "$storage" = hpos ] && echo yes || echo no)"
	wpc "$dir" option update woocommerce_coming_soon no
	# On SQLite, WooCommerce's installer does not create the HPOS tables, and an
	# HPOS site without them cannot load an order. Create them in both storages
	# so the two differ only in the storage option.
	wpc "$dir" eval 'wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();'
	wpc "$dir" option update woocommerce_custom_orders_table_data_sync_enabled no
	"$WP" --path="$dir" --allow-root eval 'global $wpdb; exit( null === $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders" ) ? 1 : 0 );' 2>/dev/null \
		|| { echo "setup: no wc_orders table in $dir" >&2; exit 1; }
	if [ "$keel" = yes ]; then
		cp -r "$LAB/keel-build" "$dir/wp-content/plugins/keel-defaults"
	fi
	wpc "$dir" user create editor editor@example.com --role=editor --user_pass=pw
	wpc "$dir" user create sub sub@example.com --role=subscriber --user_pass=pw
	wpc "$dir" user create shopmgr shopmgr@example.com --role=shop_manager --user_pass=pw
	wpc "$dir" user create cust1 cust1@example.com --role=customer --user_pass=pw
	wpc "$dir" user create cust2 cust2@example.com --role=customer --user_pass=pw
	# With WooCommerce just activated, the first activation of another plugin can
	# silently not stick on SQLite, so activate and then check.
	local want="woocommerce"
	[ "$keel" = yes ] && want="woocommerce keel-defaults"
	for _ in 1 2 3; do
		for p in $want; do wpc "$dir" plugin activate "$p" >/dev/null || true; done
		local missing=""
		for p in $want; do "$WP" --path="$dir" --allow-root plugin is-active "$p" 2>/dev/null || missing="$missing $p"; done
		[ -z "$missing" ] && break
	done
	for p in $want; do
		"$WP" --path="$dir" --allow-root plugin is-active "$p" 2>/dev/null || { echo "setup: $p is not active in $dir" >&2; exit 1; }
	done
	# WooCommerce's first-load install routine switches a new site to HPOS, so
	# set the storage last and check it took.
	local want_hpos=0
	[ "$storage" = hpos ] && want_hpos=1
	wpc "$dir" option update woocommerce_custom_orders_table_enabled "$([ "$storage" = hpos ] && echo yes || echo no)"
	"$WP" --path="$dir" --allow-root eval "exit( (int) \\Automattic\\WooCommerce\\Utilities\\OrderUtil::custom_orders_table_usage_is_enabled() === $want_hpos ? 0 : 1 );" 2>/dev/null \
		|| { echo "setup: order storage in $dir is not $storage" >&2; exit 1; }
	echo "built $dir (WP $ver, WooCommerce $woo, $storage, keel=$keel, $DB)"
}

for cell in $CELLS; do
	case "$cell" in
		w69-*) ver=6.9; woo="$WOO_69" ;;
		w72-*) ver=7.2; woo="$WOO_72" ;;
		*) echo "unknown cell $cell" >&2; exit 1 ;;
	esac
	storage="${cell#*-}"
	build_site "$LAB/$cell-base" "$ver" "$woo" "$storage" no
	build_site "$LAB/$cell-keel" "$ver" "$woo" "$storage" yes
done
echo "Keel build $(cat "$LAB/keel-build.sha") from $KEEL_SRC"
