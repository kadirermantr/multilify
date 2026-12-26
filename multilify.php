<?php
/**
 * Plugin Name: Multilify
 * Plugin URI: https://multilify.com
 * Description: A powerful multilingual content management system for WordPress. Supports unlimited languages with custom slugs, SEO optimization, and performance caching.
 * Version: 1.10.2
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author: Kadir Erman
 * Author URI: https://kadirerman.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: multilify
 * Domain Path: /languages
 *
 * @package Multilify
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Define plugin constants.
define( 'MULTILIFY_VERSION', '1.10.2' );
define( 'MULTILIFY_PLUGIN_FILE', __FILE__ );
define( 'MULTILIFY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MULTILIFY_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'MULTILIFY_INCLUDES_DIR', MULTILIFY_PLUGIN_DIR . 'includes/' );
define( 'MULTILIFY_ASSETS_URL', MULTILIFY_PLUGIN_URL . 'assets/' );

/**
 * Load the main plugin class.
 */
require_once MULTILIFY_INCLUDES_DIR . 'class-multilify.php';
require_once MULTILIFY_INCLUDES_DIR . 'class-multilify-integrations.php';
require_once MULTILIFY_INCLUDES_DIR . 'class-multilify-woocommerce.php';
require_once MULTILIFY_INCLUDES_DIR . 'functions.php';
require_once MULTILIFY_INCLUDES_DIR . 'class-multilify-abilities.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once MULTILIFY_INCLUDES_DIR . 'class-multilify-cli.php';
	require_once MULTILIFY_INCLUDES_DIR . 'class-multilify-cli-language.php';
	require_once MULTILIFY_INCLUDES_DIR . 'class-multilify-cli-translation.php';

	WP_CLI::add_command( 'multilify', 'Multilify_CLI' );
	WP_CLI::add_command( 'multilify language', 'Multilify_CLI_Language' );
	WP_CLI::add_command( 'multilify translation', 'Multilify_CLI_Translation' );
}

/**
 * Initialize the plugin.
 */
function multilify() {
	return Multilify::get_instance();
}

// Start the plugin.
multilify();

/**
 * Point WordPress at the translations shipped in languages/.
 *
 * WordPress 6.8 reads every active plugin's Domain Path on its own. Before
 * that, just-in-time loading only looks in wp-content/languages, so on 5.8 to
 * 6.7 the bundled Turkish and German files were never found and the admin
 * stayed in English.
 */
function multilify_load_bundled_translations() {
	if ( version_compare( get_bloginfo( 'version' ), '6.8', '>=' ) ) {
		return;
	}

	// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Before WordPress 6.8 nothing else reads the Domain Path, so the bundled .mo files need this call.
	load_plugin_textdomain( 'multilify', false, dirname( plugin_basename( MULTILIFY_PLUGIN_FILE ) ) . '/languages' );
}
add_action( 'init', 'multilify_load_bundled_translations' );

/**
 * Fill what a WordPress.org language pack lacks from the plugin's own file.
 *
 * WordPress stops at the pack when there is one, so a pack with half of the
 * strings left the other half in English although languages/ holds them all.
 * The file loaded first wins, which keeps the wording the pack's translators
 * chose.
 *
 * @param bool        $override Whether something else has loaded the file.
 * @param string      $domain   Text domain.
 * @param string      $mofile   Path of the file WordPress is about to load.
 * @param string|null $locale   Locale. WordPress passes it since 6.2.
 * @return bool True when the pack and the plugin's file are loaded.
 */
function multilify_complete_language_pack( $override, $domain, $mofile, $locale = null ) {
	static $loading = false;

	if ( $override || $loading || 'multilify' !== $domain ) {
		return $override;
	}

	$pack = WP_LANG_DIR . '/plugins/' . basename( $mofile );
	$own  = MULTILIFY_PLUGIN_DIR . 'languages/' . basename( $mofile );

	// After a language switch WordPress asks for the file it loaded last, which
	// is the plugin's own. Any other path was picked by something else.
	if ( $mofile !== $pack && $mofile !== $own ) {
		return $override;
	}

	$loading = true;
	$loaded  = load_textdomain( $domain, $pack, $locale );

	if ( $loaded ) {
		load_textdomain( $domain, $own, $locale );
	}

	$loading = false;

	// Without a pack WordPress goes on by itself: 6.1 to 6.6 only remember the
	// plugin's folder for later language switches when the pack was not found.
	return $loaded;
}
add_filter( 'override_load_textdomain', 'multilify_complete_language_pack', 10, 4 );

/**
 * Helper function for language switcher.
 *
 * @param array $args {
 *     Optional. Display arguments.
 *
 *     @type bool $show_flag Whether to show the flag. Default true.
 *     @type bool $show_name Whether to show the language name. Default true.
 * }
 */
function multilify_switcher( $args = array() ) {
	// Output is already escaped in get_language_switcher method.
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	echo multilify()->get_language_switcher( $args );
}

/**
 * Activation hook.
 *
 * A network activation reaches every site, where it used to set up the main
 * site only and leave the others 404ing on /tr/ until an administrator opened
 * their dashboard.
 *
 * @param bool $network_wide Whether the plugin is being activated for the whole network.
 */
function multilify_activate( $network_wide = false ) {
	multilify_for_each_site( 'multilify_activate_site', $network_wide );
}
register_activation_hook( __FILE__, 'multilify_activate' );

/**
 * Set one site up.
 */
function multilify_activate_site() {
	// Setup rewrite rules before flushing. A site without languages gets its
	// own as the first one on the way.
	$multilify = multilify();
	$multilify->setup_rewrite_rules();

	// Flush rewrite rules on activation.
	flush_rewrite_rules();

	// The flag lives as an autoloaded option from the start, so checking it
	// never costs a query. Activation already flushed, so it starts at 0.
	update_option( 'multilify_flush_rewrite_rules', 0, true );

	$multilify->maybe_create_db_indexes();
	update_option( 'multilify_version', MULTILIFY_VERSION, true );

	// Entries renamed while the plugin was off left routes in a persistent
	// object cache that pointed at their old addresses.
	$multilify->forget_cached();
}

/**
 * Deactivation hook.
 *
 * @param bool $network_wide Whether the plugin is being deactivated for the whole network.
 */
function multilify_deactivate( $network_wide = false ) {
	multilify_for_each_site( 'multilify_deactivate_site', $network_wide );
}
register_deactivation_hook( __FILE__, 'multilify_deactivate' );

/**
 * Rebuild one site's rewrite rules without the plugin's own.
 *
 * By the time this runs, init has already registered them, so a plain flush
 * wrote them back and /tr/ kept answering, with the default text, after the
 * plugin was switched off.
 */
function multilify_deactivate_site() {
	multilify()->remove_rewrite_rules();
	flush_rewrite_rules();
}

/**
 * Run a setup step on this site, or on every site of the network.
 *
 * @param callable $callback     Step to run.
 * @param bool     $network_wide Whether to walk the whole network.
 */
function multilify_for_each_site( $callback, $network_wide ) {
	global $wp_rewrite;

	if ( ! $network_wide || ! is_multisite() ) {
		call_user_func( $callback );

		return;
	}

	$site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $site_ids as $site_id ) {
		switch_to_blog( $site_id );
		// The rewrite object still holds the previous site's permalink settings.
		$wp_rewrite->init();
		call_user_func( $callback );
		restore_current_blog();
	}

	$wp_rewrite->init();
}

/**
 * Add plugin action links (Settings, View details).
 *
 * @param array  $links Existing plugin action links.
 * @param string $file  Plugin file path relative to the plugins directory.
 * @return array Filtered plugin action links.
 */
function multilify_plugin_action_links( $links, $file ) {
	if ( plugin_basename( __FILE__ ) === $file ) {
		$settings_link = '<a href="' . esc_url( admin_url( 'admin.php?page=multilify' ) ) . '">' . esc_html__( 'Settings', 'multilify' ) . '</a>';
		array_unshift( $links, $settings_link );
	}
	return $links;
}
add_filter( 'plugin_action_links', 'multilify_plugin_action_links', 10, 2 );
