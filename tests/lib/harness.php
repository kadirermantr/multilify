<?php
/**
 * What a test starts with: WordPress loaded, and the helpers below.
 *
 *     require __DIR__ . '/lib/harness.php';
 *
 *     $ids = mlf_test_start( '/%postname%/' );
 *     ...
 *     mlf_test_finish();
 *
 * Whatever the test does, the content is removed and the settings are put back
 * at shutdown.
 *
 * @package Multilify
 */

require __DIR__ . '/bootstrap.php';

$_SERVER['HTTP_HOST']   = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/';

require $mlf_root . '/wp-load.php';

$GLOBALS['mlf_passed'] = 0;
$GLOBALS['mlf_failed'] = 0;

/**
 * Run a child script and read its result.
 *
 * WordPress can serve one request per process, and it reads the permalink
 * structure while it loads, so requests and addresses each get a process.
 *
 * @param string $script   File in tests/lib/.
 * @param string $argument Its argument after the WordPress path.
 * @return array
 * @throws RuntimeException When the process fails, or ends without a result.
 */
function mlf_test_child( $script, $argument ) {
	$pipes   = array();
	$process = proc_open( array( PHP_BINARY, __DIR__ . '/' . $script, $GLOBALS['mlf_root'], $argument ), array( 1 => array( 'pipe', 'w' ) ), $pipes );
	$output  = stream_get_contents( $pipes[1] );

	fclose( $pipes[1] );
	$status = proc_close( $process );

	// A fatal error in a later shutdown callback ends the process after the
	// result is printed, so a result alone does not say the request went well.
	if ( 0 !== $status ) {
		throw new RuntimeException( $script . ' ' . $argument . ' ended with status ' . $status . ': ' . substr( $output, 0, 500 ) );
	}

	$at     = strrpos( $output, "\nMLF " );
	$result = false === $at ? null : json_decode( strtok( substr( $output, $at + 5 ), "\n" ), true );

	if ( ! is_array( $result ) ) {
		throw new RuntimeException( $script . ' ' . $argument . ' gave no result: ' . substr( $output, 0, 500 ) );
	}

	return $result;
}

/**
 * Request one address of the site.
 *
 * @param string $address Absolute address, or a path from the site's root.
 * @return array status, redirect (target, or empty), id (entry, or 0), lang, title (of the page) and error (a fatal one, or empty).
 */
function mlf_test_request( $address ) {
	return mlf_test_child( 'request.php', '/' === $address[0] ? home_url( $address ) : $address );
}

/**
 * Ask the plugin for the address of entries in every language.
 *
 * @param array $ids Entry IDs.
 * @return array Entry ID => language code => absolute address.
 */
function mlf_test_addresses( $ids ) {
	return mlf_test_child( 'addresses.php', implode( ',', $ids ) );
}

/**
 * Say why a response is not the entry in the language, served without a redirect.
 *
 * @param array  $response What mlf_test_request() returned.
 * @param int    $id       Entry expected.
 * @param string $lang     Language expected.
 * @return string Empty when it is.
 */
function mlf_test_mismatch( $response, $id, $lang ) {
	// The page's own title shows the language that was printed, where the code alone repeats the address.
	$title = get_post( $id )->post_title;
	$title = 'en' === $lang ? $title : get_post_meta( $id, '_multilang_title_' . $lang, true );

	if ( 200 === $response['status'] && '' === $response['redirect'] && $id === $response['id'] && $lang === $response['lang'] && 0 === strpos( $response['title'], $title ) ) {
		return '';
	}

	return "expected entry $id in $lang titled \"$title\", got " . wp_json_encode( $response );
}

/**
 * Record and print one assertion.
 *
 * @param bool   $passed Whether it holds.
 * @param string $what   What was checked.
 * @param string $got    What was found instead.
 */
function mlf_test_ok( $passed, $what, $got = '' ) {
	++$GLOBALS[ $passed ? 'mlf_passed' : 'mlf_failed' ];
	echo $passed ? "ok $what\n" : "FAIL $what: $got\n";
}

/**
 * Create the content set under a permalink structure, with English, German and Italian.
 *
 * @param string $structure Permalink structure.
 * @return array Name => entry ID.
 */
function mlf_test_start( $structure ) {
	$found = array();

	foreach ( array( 'permalink_structure', 'multilify_default_language', 'multilify_languages' ) as $option ) {
		$found[ $option ] = get_option( $option );
	}

	register_shutdown_function( 'mlf_test_restore', $found );

	// A run that was killed left its entries behind, and they hold the slugs.
	mlf_test_remove_content();

	update_option( 'multilify_default_language', 'en' );
	update_option(
		'multilify_languages',
		array(
			array( 'code' => 'en', 'name' => 'English', 'flag' => '' ),
			array( 'code' => 'de', 'name' => 'Deutsch', 'flag' => '' ),
			array( 'code' => 'it', 'name' => 'Italiano', 'flag' => '' ),
		)
	);
	mlf_test_use_structure( $structure );

	$ids                = array( 'post' => mlf_test_entry( 'post', 'mlf-harbor' ) );
	$ids['parent']      = mlf_test_entry( 'page', 'mlf-parent' );
	$ids['child']       = mlf_test_entry( 'page', 'mlf-child', $ids['parent'] );
	$ids['grandchild']  = mlf_test_entry( 'page', 'mlf-grandchild', $ids['child'] );
	$ids['place']       = mlf_test_entry( 'mlf_place', 'mlf-country' );
	$ids['place child'] = mlf_test_entry( 'mlf_place', 'mlf-city', $ids['place'] );
	$ids['event']       = mlf_test_entry( 'mlf_event', 'mlf-fair' );

	return $ids;
}

/**
 * Create one published entry, translated into German and Italian.
 *
 * @param string $type   Post type.
 * @param string $slug   Slug. Each translation gets its own, with the code in front.
 * @param int    $parent Parent entry.
 * @return int Entry ID.
 */
function mlf_test_entry( $type, $slug, $parent = 0 ) {
	$id = wp_insert_post(
		array(
			'post_type'    => $type,
			'post_status'  => 'publish',
			'post_title'   => 'Entry ' . $slug,
			'post_name'    => $slug,
			'post_content' => 'Text',
			'post_parent'  => $parent,
			'meta_input'   => array( '_mlf_test' => '1' ),
		)
	);

	foreach ( array( 'de', 'it' ) as $lang ) {
		update_post_meta( $id, '_multilang_title_' . $lang, "Entry $lang $slug" );
		update_post_meta( $id, '_multilang_content_' . $lang, "Text $lang" );
		update_post_meta( $id, '_multilang_slug_' . $lang, $lang . '-' . $slug );
	}

	return $id;
}

/**
 * Switch the site to a permalink structure.
 *
 * @param string $structure Permalink structure.
 */
function mlf_test_use_structure( $structure ) {
	update_option( 'permalink_structure', $structure );

	// Rebuilt by the next request. This process still carries the taxonomies
	// and types it registered under the structure it was loaded with.
	delete_option( 'rewrite_rules' );
}

/**
 * Delete every entry a test created.
 */
function mlf_test_remove_content() {
	$ids = get_posts(
		array(
			'post_type'   => array( 'post', 'page', 'mlf_place', 'mlf_event' ),
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
			'meta_key'    => '_mlf_test',
		)
	);

	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
}

/**
 * Remove the content and put the settings back.
 *
 * @param array $found Option => value before the test, false when it was absent.
 */
function mlf_test_restore( $found ) {
	mlf_test_remove_content();

	foreach ( $found as $option => $value ) {
		if ( false === $value ) {
			delete_option( $option );
		} else {
			update_option( $option, $value );
		}
	}

	delete_option( 'rewrite_rules' );
}

/**
 * Print the total and end the test.
 */
function mlf_test_finish() {
	echo $GLOBALS['mlf_passed'] . ' of ' . ( $GLOBALS['mlf_passed'] + $GLOBALS['mlf_failed'] ) . "\n";
	exit( $GLOBALS['mlf_failed'] || ! $GLOBALS['mlf_passed'] ? 1 : 0 );
}
