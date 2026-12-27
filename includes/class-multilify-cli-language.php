<?php
/**
 * WP-CLI commands: the languages of the site.
 *
 * Each command calls the public method the settings screen or the editor
 * calls and prints what it returns, so every rule stays in one place.
 *
 * @package Multilify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Lists, adds, changes and removes the languages of the site.
 *
 * ## EXAMPLES
 *
 *     # Add German with its name and flag from the built-in list.
 *     $ wp multilify language add de
 *     Success: Added the language de.
 *
 *     # List the languages with their addresses.
 *     $ wp multilify language list
 */
class Multilify_CLI_Language {

	/**
	 * Lists the languages in the order the switcher shows them.
	 *
	 * ## OPTIONS
	 *
	 * [--fields=<fields>]
	 * : Limit the output to specific fields.
	 * ---
	 * default: code,name,flag,default,url
	 * ---
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## AVAILABLE FIELDS
	 *
	 * * code
	 * * name
	 * * flag
	 * * default: 1 for the default language, blank for the others; true and false in JSON and YAML
	 * * url: address of the language's home
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp multilify language list --fields=code,default,url
	 *     +------+---------+-------------------------+
	 *     | code | default | url                     |
	 *     +------+---------+-------------------------+
	 *     | en   | 1       | https://example.com/    |
	 *     | de   |         | https://example.com/de/ |
	 *     +------+---------+-------------------------+
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional arguments. None.
	 * @param array $assoc_args Options.
	 * @return void
	 */
	public function list_( $args, $assoc_args ) {
		$languages = multilify()->get_language_list();

		foreach ( $languages as $index => $language ) {
			$languages[ $index ]['url'] = multilify()->get_language_url( $language['code'] );
		}

		WP_CLI\Utils\format_items( $assoc_args['format'], $languages, $assoc_args['fields'] );
	}

	/**
	 * Adds a language.
	 *
	 * Its address answers from the next request on. No rewrite flush is needed.
	 *
	 * ## OPTIONS
	 *
	 * <code>
	 * : Language code, 2 to 5 letters. It becomes the address prefix, such as /de/.
	 *
	 * [--name=<name>]
	 * : Name shown for the language. Taken from the built-in list when left out,
	 * or the code when the list does not have it.
	 *
	 * [--flag=<flag>]
	 * : Flag shown for the language, an emoji or any other symbol. No two
	 * languages can share one. Taken from the built-in list when left out.
	 *
	 * [--default]
	 * : Make it the default language as well.
	 *
	 * ## EXAMPLES
	 *
	 *     # Add German with its name and flag from the built-in list.
	 *     $ wp multilify language add de
	 *     Success: Added the language de.
	 *
	 *     # Add Austrian German, which the list does not have.
	 *     $ wp multilify language add deat --name="Deutsch (AT)" --flag=🇦🇹
	 *     Success: Added the language deat.
	 *
	 * @param array $args       Language code.
	 * @param array $assoc_args Options.
	 * @return void
	 */
	public function add( $args, $assoc_args ) {
		$catalog = multilify()->get_language_catalog();
		// The service cleans the code the same way, so DE finds German here too.
		$code   = sanitize_key( $args[0] );
		$listed = isset( $catalog[ $code ] ) ? $catalog[ $code ] : array();

		// What was typed comes before what the list knows.
		$result = multilify()->add_language( array( 'code' => $args[0] ) + $assoc_args + $listed );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result );
		}

		// Said before the default is set: when that is refused, the language is in the list all the same.
		WP_CLI::success( "Added the language {$code}." );

		if ( WP_CLI\Utils\get_flag_value( $assoc_args, 'default' ) ) {
			$this->default_( array( $code ) );
		}
	}

	/**
	 * Changes a language's name, flag, site title or tagline.
	 *
	 * An option left out keeps what the language has. The code cannot be changed,
	 * because the translations are stored under it.
	 *
	 * ## OPTIONS
	 *
	 * <code>
	 * : Code of the language to change.
	 *
	 * [--name=<name>]
	 * : Name shown for the language. A blank one becomes the code.
	 *
	 * [--flag=<flag>]
	 * : Flag shown for the language, which no other language may use.
	 *
	 * [--site-title=<text>]
	 * : Site title in the language. A blank one falls back to the site's own.
	 *
	 * [--tagline=<text>]
	 * : Tagline in the language. A blank one falls back to the site's own.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp multilify language update de --site-title="Mein Blog" --tagline="Notizen vom Hafen"
	 *     Success: Updated the language de.
	 *
	 * @param array $args       Language code.
	 * @param array $assoc_args Options.
	 * @return void
	 */
	public function update( $args, $assoc_args ) {
		if ( ! $assoc_args ) {
			WP_CLI::error( 'Nothing to change. Give at least one of --name, --flag, --site-title and --tagline.' );
		}

		if ( isset( $assoc_args['site-title'] ) ) {
			$assoc_args['site_title'] = $assoc_args['site-title'];
		}

		$result = multilify()->update_language( $args[0], $assoc_args );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result );
		}

		WP_CLI::success( $result ? "Updated the language {$args[0]}." : "The language {$args[0]} is like that already." );
	}

	/**
	 * Removes a language from the list.
	 *
	 * Its translations stay in the database and show again when the language is
	 * added back. The default language cannot be removed.
	 *
	 * ## OPTIONS
	 *
	 * <code>
	 * : Code of the language to remove.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp multilify language delete de
	 *     Success: Removed the language de. Its translations are kept.
	 *
	 * @param array $args Language code.
	 * @return void
	 */
	public function delete( $args ) {
		$result = multilify()->delete_language( $args[0] );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result );
		}

		WP_CLI::success( "Removed the language {$args[0]}. Its translations are kept." );
	}

	/**
	 * Makes a language the default one.
	 *
	 * The default language is served without a prefix, and the one that was the
	 * default gets its own.
	 *
	 * ## OPTIONS
	 *
	 * <code>
	 * : Code of a language in the list.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp multilify language default de
	 *     Success: The default language is de now.
	 *
	 * @subcommand default
	 *
	 * @param array $args Language code.
	 * @return void
	 */
	public function default_( $args ) {
		$result = multilify()->set_default_language( $args[0] );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result );
		}

		WP_CLI::success( $result ? "The default language is {$args[0]} now." : "The default language is {$args[0]} already." );
	}
}
