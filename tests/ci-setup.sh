#!/usr/bin/env bash
# Builds a throwaway WordPress on SQLite, with this plugin linked in and active.
#
#   bash tests/ci-setup.sh <new-directory> [wordpress-version]
#
# Needs curl, unzip and PHP with pdo_sqlite. No database server. WP_CLI_PHAR
# names a WP-CLI phar to use instead of downloading one, PHP the PHP to run.
set -euo pipefail

wp="${1:?usage: tests/ci-setup.sh <new-directory> [wordpress-version]}"
version="${2:-latest}"
php="${PHP:-php}"
plugin="$(cd "$(dirname "$0")/.." && pwd)"

if [ -e "$wp" ]; then
	echo "$wp exists already. Name a new directory." >&2
	exit 1
fi

mkdir -p "$wp"
wp="$(cd "$wp" && pwd)"
downloads="$(mktemp -d)"
trap 'rm -rf "$downloads"' EXIT

fetch() {
	curl -fsSL --retry 3 -o "$downloads/$2" "$1"
}

if [ -z "${WP_CLI_PHAR:-}" ]; then
	WP_CLI_PHAR="$downloads/wp-cli.phar"
	downloaded=1
	release="https://github.com/wp-cli/wp-cli/releases/download/v2.12.0/wp-cli-2.12.0.phar"
	fetch "$release" wp-cli.phar
	fetch "$release.sha512" wp-cli.phar.sha512

	expected="$(tr -d '[:space:]' < "$downloads/wp-cli.phar.sha512")"
	actual="$("$php" -r 'echo hash_file( "sha512", $argv[1] );' "$WP_CLI_PHAR")"

	if [ "$expected" != "$actual" ]; then
		echo "The WP-CLI download does not match its published SHA-512." >&2
		exit 1
	fi
fi

if [ "$version" = latest ]; then
	fetch https://wordpress.org/latest.tar.gz wordpress.tar.gz
else
	fetch "https://wordpress.org/wordpress-$version.tar.gz" wordpress.tar.gz
fi

tar -xzf "$downloads/wordpress.tar.gz" -C "$wp" --strip-components=1

fetch https://downloads.wordpress.org/plugin/sqlite-database-integration.latest-stable.zip sqlite.zip
unzip -q "$downloads/sqlite.zip" -d "$wp/wp-content/plugins"

# The same two replacements the SQLite plugin makes when it installs its drop-in.
sqlite="$wp/wp-content/plugins/sqlite-database-integration"
sed -e "s|{SQLITE_IMPLEMENTATION_FOLDER_PATH}|$sqlite|g" \
	-e "s|{SQLITE_PLUGIN}|sqlite-database-integration/load.php|g" \
	"$sqlite/db.copy" > "$wp/wp-content/db.php"

if grep -q '{SQLITE_' "$wp/wp-content/db.php"; then
	echo "db.copy has a placeholder this script does not know." >&2
	exit 1
fi

cat > "$wp/wp-config.php" <<'PHP'
<?php
define( 'DB_NAME', 'wordpress' );
define( 'DB_USER', '' );
define( 'DB_PASSWORD', '' );
define( 'DB_HOST', 'localhost' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

$table_prefix = 'wp_';

define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

require_once ABSPATH . 'wp-settings.php';
PHP

ln -s "$plugin" "$wp/wp-content/plugins/multilify"

# On PHP 8.5 WP-CLI 2.12.0 prints pages of deprecation notices of its own. They are harmless.
cli() {
	"$php" "$WP_CLI_PHAR" --path="$wp" "$@"
}

cli core install --url=http://127.0.0.1:8765 --title="Multilify Test" --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email
cli plugin activate multilify
# A test that sets no languages of its own finds these four.
cli option update multilify_languages --format=json '[{"code":"en","name":"English","flag":""},{"code":"de","name":"Deutsch","flag":""},{"code":"es","name":"Español","flag":""},{"code":"tr","name":"Türkçe","flag":""}]'
cli rewrite structure '/%postname%/'

# WordPress works out its own address from where the command's file lies.
# Installed from a phar inside the WordPress folder, or in a folder above it,
# it stored that folder's path in every address.
if ! cli option get home | grep -x 'http://127.0.0.1:8765' > /dev/null; then
	echo "WordPress did not store http://127.0.0.1:8765 as its address, but:" >&2
	cli option get home >&2 || true
	exit 1
fi

# The phar is left beside WordPress only now, where tests/cli.php looks for it.
if [ -n "${downloaded:-}" ]; then
	mv "$WP_CLI_PHAR" "$wp/wp-cli.phar"
fi

# What is logged from here on comes from the tests.
rm -f "$wp/wp-content/debug.log"
touch "$wp/wp-content/.multilify-test-install"
"$php" -r 'require $argv[1]; echo "WordPress $wp_version on PHP ", PHP_VERSION, " is ready in $argv[2]\n";' "$wp/wp-includes/version.php" "$wp"
