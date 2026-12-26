<?php
/**
 * Addresses that must redirect, must not resolve, or must stay as they are.
 *
 * Usage: php tests/negatives.php <path-to-wordpress>
 *
 * @package Multilify
 */

require __DIR__ . '/lib/harness.php';

$ids = mlf_test_start( '/%postname%/' );

// The default language has no prefix: one redirect to the bare address, which answers.
foreach ( array( 'post' => '/mlf-harbor/', 'grandchild' => '/mlf-parent/mlf-child/mlf-grandchild/' ) as $name => $bare ) {
	$response = mlf_test_request( '/en' . $bare );

	mlf_test_ok( 301 === $response['status'] && home_url( $bare ) === $response['redirect'], "/en$bare redirects to $bare", wp_json_encode( $response ) );

	$mismatch = mlf_test_mismatch( mlf_test_request( $bare ), $ids[ $name ], 'en' );

	mlf_test_ok( '' === $mismatch, "$bare answers without another redirect", $mismatch );
}

// Unknown addresses, one of them an entry's address under the wrong language.
foreach ( array( '/mlf-nothing/', '/de/mlf-nothing/', '/de/mlf-nothing/at/all/', '/de/it-mlf-harbor/' ) as $unknown ) {
	$response = mlf_test_request( $unknown );

	mlf_test_ok( 404 === $response['status'] && '' === $response['redirect'], "$unknown is a 404", wp_json_encode( $response ) );
}

// The address decides the language, never the query variable.
$mismatch = mlf_test_mismatch( mlf_test_request( '/mlf-harbor/?lang=de' ), $ids['post'], 'en' );
mlf_test_ok( '' === $mismatch, '/mlf-harbor/?lang=de stays in English', $mismatch );

$mismatch = mlf_test_mismatch( mlf_test_request( '/de/de-mlf-harbor/?lang=it' ), $ids['post'], 'de' );
mlf_test_ok( '' === $mismatch, '/de/de-mlf-harbor/?lang=it stays in German', $mismatch );

// A bare number is a year's archive. WordPress numbers a page that asks for one,
// the plugin does the same to a translated slug, and both addresses answer.
$year = mlf_test_entry( 'page', '2024' );
update_post_meta( $year, '_multilang_slug_de', '2024' );

$addresses = mlf_test_addresses( array( $year ) );

foreach ( array( 'en' => '/2024-2/', 'de' => '/de/2024-2/' ) as $lang => $numbered ) {
	$address  = $addresses[ $year ][ $lang ];
	$mismatch = home_url( $numbered ) === $address ? mlf_test_mismatch( mlf_test_request( $address ), $year, $lang ) : "printed as $address";

	mlf_test_ok( '' === $mismatch, "a page named 2024 answers at $numbered", $mismatch );
}

mlf_test_finish();
