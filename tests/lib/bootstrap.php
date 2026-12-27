<?php
/**
 * Shared by every test and by the child processes: the guard, and the two
 * custom types the content set needs.
 *
 * @package Multilify
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$mlf_root = isset( $argv[1] ) ? realpath( $argv[1] ) : false;

// The tests change options and content, so they run on an install marked for it and nowhere else.
if ( ! $mlf_root || ! file_exists( $mlf_root . '/wp-content/.multilify-test-install' ) ) {
	fwrite( STDERR, "Usage: php tests/<name>.php <path-to-wordpress>\nThe install needs the marker file wp-content/.multilify-test-install, because tests change its options and content.\n" );
	exit( 2 );
}

define( 'DISABLE_WP_CRON', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
// A fatal error is reported by the test. WordPress' handler would also mail the administrator.
define( 'WP_DISABLE_FATAL_ERROR_HANDLER', true );

// WordPress picks up hooks that are set before it loads.
$GLOBALS['wp_filter'] = array(
	'init'                 => array( 5 => array( 'mlf_test_types' => array( 'function' => 'mlf_test_register_types', 'accepted_args' => 0 ) ) ),
	'multilify_post_types' => array( 10 => array( 'mlf_test_types' => array( 'function' => 'mlf_test_translate_types', 'accepted_args' => 1 ) ) ),
);

/**
 * Register one hierarchical and one flat custom type, each with a base of its own.
 */
function mlf_test_register_types() {
	register_post_type(
		'mlf_place',
		array(
			'public'       => true,
			'hierarchical' => true,
			'label'        => 'Places',
			'rewrite'      => array( 'slug' => 'place' ),
		)
	);
	register_post_type(
		'mlf_event',
		array(
			'public'  => true,
			'label'   => 'Events',
			'rewrite' => array( 'slug' => 'event' ),
		)
	);
}

/**
 * Hand both custom types to Multilify, as a site would.
 *
 * @param array $post_types Translated post types.
 * @return array
 */
function mlf_test_translate_types( $post_types ) {
	return array_merge( $post_types, array( 'mlf_place', 'mlf_event' ) );
}

/**
 * Print a child process' result where the parent finds it among other output.
 *
 * @param array $result Result.
 */
function mlf_test_hand_back( $result ) {
	echo "\nMLF " . json_encode( $result, JSON_PARTIAL_OUTPUT_ON_ERROR ) . "\n";
}
