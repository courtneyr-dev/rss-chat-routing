#!/usr/bin/env bash
#
# Installs a real network and checks this plugin on it: activation on one site and across the
# network, settings kept apart per site, and an uninstall that cleans every site.
# Every wp command is a new request, the way a site runs. PHPUnit loads the plugin only once.
#
# Usage: tests/multisite.sh <wordpress folder> <db name> <db user> <db password> [db host]
# RSS_CHAT_DIR  RSS Chat checkout (default: vendor/wordpress-rss-chat)
# WP_CLI        WP-CLI (default: wp)
# The network lives in a copy of the WordPress folder and in tables named msnet_*.

set -euo pipefail

core="${1:?Pass a WordPress folder}"
db_name="${2:?Pass the database name}"
db_user="${3:?Pass the database user}"
db_pass="${4?Pass the database password}"
db_host="${5:-localhost}"

slug=rss-chat-routing
root="$(cd "$(dirname "$0")/.." && pwd)"
parent="${RSS_CHAT_DIR:-$root/vendor/wordpress-rss-chat}"
work="$(mktemp -d)"
site="$work/site"
trap 'rm -rf "$work"' EXIT
main=http://example.org
second=http://example.org/second
third=http://example.org/third

network() { "${WP_CLI:-wp}" --path="$site" "$@"; }

cp -R "$core" "$site"
rm -f "$site/wp-config.php" "$site/wp-content/db.php"
# Uninstalling deletes the plugin's folder, so WordPress gets a copy.
mkdir "$site/wp-content/plugins/$slug"
cp -R "$root/$slug.php" "$root/uninstall.php" "$root/includes" "$root/assets" "$site/wp-content/plugins/$slug/"
mkdir "$site/wp-content/plugins/rss-chat"
(cd "$parent" && tar --exclude=.git -cf - .) | tar -xf - -C "$site/wp-content/plugins/rss-chat"

network config create --dbname="$db_name" --dbuser="$db_user" --dbpass="$db_pass" --dbhost="$db_host" \
	--dbprefix=msnet_ --skip-check --quiet --extra-php <<'PHP'
define( 'AUTOMATIC_UPDATER_DISABLED', true );
define( 'DISABLE_WP_CRON', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
PHP
if network core is-installed 2> /dev/null; then
	echo "::error::$db_name already holds a msnet_ network. Use an empty database."
	exit 1
fi
network core multisite-install --url="$main" --title=Network --admin_user=admin --admin_password=password \
	--admin_email=admin@example.org --skip-email --quiet
network site create --slug=second --quiet

failed=0
# same <what should be true> <expected> <command that prints it>
# A command that fails, fails the check, even when it prints what was expected.
same() {
	local label="$1" expected="$2" actual
	shift 2
	if ! actual="$("$@")"; then
		echo "::error::Not true: $label (the command failed: $*)"
		failed=1
	elif [ "$actual" = "$expected" ]; then
		echo "ok: $label"
	else
		echo "::error::Not true: $label (expected '$expected', got '$actual')"
		failed=1
	fi
}
# What the RSS Chat route column says about a plain published post, or "no column".
route() {
	# shellcheck disable=SC2016 # PHP, not the shell, expands these.
	network --url="$1" --user=admin eval '
		$columns = apply_filters( "manage_post_posts_columns", array() );
		if ( ! isset( $columns["rss-chat-route"] ) ) { echo "no column"; return; }
		ob_start();
		do_action( "manage_post_posts_custom_column", "rss-chat-route", get_posts( array( "numberposts" => 1 ) )[0]->ID );
		echo trim( wp_strip_all_tags( ob_get_clean() ) );'
}
# The plugin settings a site still stores.
stored() {
	network --url="$1" option list --search='rss_chat_routing*' --field=option_name | sort | paste -sd ' ' -
}
plugin_folder() { if [ -e "$site/wp-content/plugins/$slug" ]; then echo there; else echo gone; fi; }

echo "WordPress $(network core version) network"
no_rule='No site rule matches'
sends_all='Site includes posts by default'

network --url="$second" plugin activate rss-chat "$slug" --quiet
same "Activated on one site, it runs there" "$no_rule" route "$second"
same "Activated on one site, it stays off the main site" "no column" route "$main"

network --url="$second" plugin deactivate "$slug" rss-chat --quiet
same "Deactivated, it stops" "no column" route "$second"
network plugin activate rss-chat "$slug" --network --quiet
same "Activated for the network, it runs on the main site" "$no_rule" route "$main"
same "Activated for the network, it runs on the second site" "$no_rule" route "$second"
network site create --slug=third --quiet
same "Activated for the network, it runs on a site added later" "$no_rule" route "$third"

network --url="$second" option update rss_chat_routing '{"send_mode":"opt_out"}' --format=json --quiet
same "A setting saved on the second site applies there" "$sends_all" route "$second"
same "It doesn't change the main site" "$no_rule" route "$main"
same "It doesn't change the third site" "$no_rule" route "$third"

for url in "$main" "$second" "$third"; do
	network --url="$url" option update rss_chat_routing '{"send_mode":"opt_out"}' --format=json --quiet
	network --url="$url" option update rss_chat_routing_ability_set_route 1 --quiet
	same "Before the uninstall, $url stores both settings" "rss_chat_routing rss_chat_routing_ability_set_route" stored "$url"
done
choice="$(network --url="$second" post create --post_title=Chosen --porcelain)"
network --url="$second" post meta update "$choice" _rss_chat_routing exclude --quiet
network plugin deactivate "$slug" --network --quiet
network plugin uninstall "$slug" --quiet
same "The uninstall deleted the plugin" "gone" plugin_folder
for url in "$main" "$second" "$third"; do
	same "After the uninstall, $url still answers" "$url" network --url="$url" option get home
	same "After the uninstall, $url stores no settings" "" stored "$url"
done
same "The choice made for a post stays" "exclude" network --url="$second" post meta get "$choice" _rss_chat_routing

exit "$failed"
