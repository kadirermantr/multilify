<?php
/**
 * WP-CLI commands: the site's translation status.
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
 * Manages languages and translations from the command line.
 *
 * ## EXAMPLES
 *
 *     # Add German, then translate the post "Hello world" into it.
 *     $ wp multilify language add de
 *     $ wp multilify translation set 1 de --title="Hallo Welt" --slug=hallo-welt
 *
 *     # See how far each language is.
 *     $ wp multilify status
 */
class Multilify_CLI {

	/**
	 * Shows how much of the site is translated into each language.
	 *
	 * Counts published entries, as the settings screen does. An entry is
	 * translated when it has a title or content of its own in the language. The
	 * default language is what the others are translated from, so its share reads
	 * "original".
	 *
	 * ## OPTIONS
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
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp multilify status
	 *     +------+---------+------------+-------+----------+
	 *     | code | name    | translated | total | share    |
	 *     +------+---------+------------+-------+----------+
	 *     | en   | English | 0          | 2     | original |
	 *     | de   | Deutsch | 1          | 2     | 50%      |
	 *     +------+---------+------------+-------+----------+
	 *
	 * @param array $args       Positional arguments. None.
	 * @param array $assoc_args Options.
	 * @return void
	 */
	public function status( $args, $assoc_args ) {
		$total = multilify()->count_translatable_entries();
		$done  = multilify()->get_translation_progress( multilify()->get_languages() );
		$rows  = array();

		foreach ( multilify()->get_language_list() as $language ) {
			$count = isset( $done[ $language['code'] ] ) ? $done[ $language['code'] ] : 0;
			$share = $total > 0 ? min( 100, round( ( $count / $total ) * 100 ) ) : 0;

			$rows[] = array(
				'code'       => $language['code'],
				'name'       => $language['name'],
				'translated' => $count,
				'total'      => $total,
				'share'      => $language['default'] ? 'original' : $share . '%',
			);
		}

		WP_CLI\Utils\format_items( $assoc_args['format'], $rows, array( 'code', 'name', 'translated', 'total', 'share' ) );
	}
}
