<?php
/**
 * Every address the plugin prints resolves to the same entry, in the same
 * language, without a redirect.
 *
 * Usage: php tests/roundtrip.php <path-to-wordpress>
 *
 * @package Multilify
 */

require __DIR__ . '/lib/harness.php';

$structures = array(
	'/%postname%/',
	'/%year%/%monthnum%/%postname%/',
	'/blog/%postname%/',
	'/%category%/%postname%/',
	'/archives/%post_id%',
	'/index.php/%postname%/',
);

$ids   = mlf_test_start( $structures[0] );
$right = 0;
$total = 0;

foreach ( $structures as $structure ) {
	mlf_test_use_structure( $structure );

	$addresses = mlf_test_addresses( $ids );
	$resolved  = 0;
	$asked     = 0;

	foreach ( $ids as $name => $id ) {
		foreach ( array( 'en', 'de', 'it' ) as $lang ) {
			$address  = $addresses[ $id ][ $lang ];
			$mismatch = mlf_test_mismatch( mlf_test_request( $address ), $id, $lang );
			++$asked;

			if ( '' === $mismatch ) {
				++$resolved;
			} else {
				echo "FAIL $structure $name $address: $mismatch\n";
			}
		}
	}

	echo ( $resolved === $asked ? 'ok' : 'FAIL' ) . " $structure: $resolved of $asked addresses resolve\n";

	$right += $resolved;
	$total += $asked;
}

echo "$right of $total\n";
exit( $right === $total ? 0 : 1 );
