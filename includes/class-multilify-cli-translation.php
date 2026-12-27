<?php
/**
 * WP-CLI commands: the translations of an entry.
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
 * Reads and stores the translations of an entry.
 *
 * ## EXAMPLES
 *
 *     # Translate the post "Hello world" into German.
 *     $ wp multilify translation set 1 de --title="Hallo Welt" --slug=hallo-welt
 *     Success: Stored the translation: https://example.com/de/hallo-welt/
 *
 *     # Read its German title back.
 *     $ wp multilify translation get 1 de --field=title
 *     Hallo Welt
 */
class Multilify_CLI_Translation {

	/**
	 * Shows an entry's translation into a language.
	 *
	 * A field without a translation is blank. Visitors see the original there.
	 *
	 * ## OPTIONS
	 *
	 * <post-id>
	 * : ID of the post, page or other translated entry.
	 *
	 * <language>
	 * : Language code.
	 *
	 * [--field=<field>]
	 * : Print the value of a single field.
	 * ---
	 * options:
	 *   - title
	 *   - slug
	 *   - content
	 *   - excerpt
	 *   - url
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
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Read the German title of the post "Hello world".
	 *     $ wp multilify translation get 1 de --field=title
	 *     Hallo Welt
	 *
	 *     # Save its German content to a file.
	 *     $ wp multilify translation get 1 de --field=content > hallo-welt.html
	 *
	 * @param array $args       Entry and language code.
	 * @param array $assoc_args Options.
	 * @return void
	 */
	public function get( $args, $assoc_args ) {
		// Without a field it stores nothing and still says what is wrong with the entry or the language.
		$result = multilify()->set_translation( $args[0], $args[1], array() );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result );
		}

		$post_id     = (int) $args[0];
		$translation = array();

		foreach ( array( 'title', 'slug', 'content', 'excerpt' ) as $field ) {
			$translation[ $field ] = multilify()->get_translation( $post_id, $field, $args[1] );
		}

		$translation['url'] = multilify()->get_language_url( $args[1], $post_id );

		$formatter = new WP_CLI\Formatter( $assoc_args, array_keys( $translation ) );
		$formatter->display_item( $translation );
	}

	/**
	 * Stores an entry's translation into a language.
	 *
	 * A part left out keeps what it has, and a blank one is removed. A slug that
	 * is taken in the language gets a suffix, so read the address that is printed.
	 *
	 * The text is filtered as WordPress filters a post for the current user, and
	 * a command runs without a user unless one is named. Give --user=<login> with
	 * an administrator to keep markup such as an iframe, which is removed otherwise.
	 *
	 * ## OPTIONS
	 *
	 * <post-id>
	 * : ID of the post, page or other translated entry.
	 *
	 * <language>
	 * : Language code.
	 *
	 * [<file>]
	 * : Read the content from this file. Pass - to read it from STDIN. An empty
	 * file or pipe is refused: --content="" removes the content.
	 *
	 * [--title=<text>]
	 * : Translated title.
	 *
	 * [--slug=<slug>]
	 * : Translated slug.
	 *
	 * [--content=<text>]
	 * : Translated content. Not together with a file.
	 *
	 * [--excerpt=<text>]
	 * : Translated excerpt.
	 *
	 * [--porcelain]
	 * : Print only the address of the translation.
	 *
	 * ## EXAMPLES
	 *
	 *     # Translate the title and slug of the post "Hello world" into German.
	 *     $ wp multilify translation set 1 de --title="Hallo Welt" --slug=hallo-welt
	 *     Success: Stored the translation: https://example.com/de/hallo-welt/
	 *
	 *     # Store its German content from a file, markup kept as it is.
	 *     $ wp multilify translation set 1 de hallo-welt.html --user=admin
	 *     Success: Stored the translation: https://example.com/de/hallo-welt/
	 *
	 *     # Store it from STDIN and print the address alone.
	 *     $ cat hallo-welt.html | wp multilify translation set 1 de - --porcelain
	 *     https://example.com/de/hallo-welt/
	 *
	 * @param array $args       Entry, language code and optionally a file.
	 * @param array $assoc_args Options.
	 * @return void
	 */
	public function set( $args, $assoc_args ) {
		$fields = array_intersect_key( $assoc_args, array_flip( array( 'title', 'slug', 'content', 'excerpt' ) ) );

		if ( isset( $args[2] ) ) {
			if ( isset( $fields['content'] ) ) {
				WP_CLI::error( 'Give the content as a file or with --content, not both.' );
			}

			$fields['content'] = $this->read( $args[2] );
		}

		if ( ! $fields ) {
			WP_CLI::error( 'Nothing to store. Give a file or at least one of --title, --slug, --content and --excerpt.' );
		}

		$result = multilify()->set_translation( $args[0], $args[1], $fields );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result );
		}

		$url = multilify()->get_language_url( $args[1], (int) $args[0] );

		if ( WP_CLI\Utils\get_flag_value( $assoc_args, 'porcelain' ) ) {
			WP_CLI::line( $url );
		} else {
			WP_CLI::success( "Stored the translation: {$url}" );
		}
	}

	/**
	 * Read content from a file or from STDIN.
	 *
	 * @param string $file Path, or - for STDIN.
	 * @return string Content, unchanged.
	 */
	private function read( $file ) {
		if ( '-' === $file ) {
			$content = file_get_contents( 'php://stdin' );
			$source  = 'STDIN';
		} else {
			$content = is_readable( $file ) && ! is_dir( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file named on the command line.
			$source  = "'{$file}'";
		}

		if ( false === $content ) {
			WP_CLI::error( "Unable to read content from {$source}." );
		}

		// An empty file or pipe is what a command that failed leaves behind,
		// and stored, it would take the translation's content away. Removing
		// it on purpose takes the option.
		if ( '' === trim( $content ) ) {
			WP_CLI::error( "No content came from {$source}. To remove the content, pass --content=\"\"." );
		}

		return $content;
	}
}
