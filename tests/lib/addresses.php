<?php
/**
 * Child process: hand back the address the plugin prints for each entry in each language.
 *
 * Usage: php tests/lib/addresses.php <path-to-wordpress> <id,id,...>
 *
 * A process of its own, because the permalink structure is read while WordPress loads.
 *
 * @package Multilify
 */

require __DIR__ . '/bootstrap.php';

$_SERVER['HTTP_HOST']   = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/';

require $mlf_root . '/wp-load.php';

$mlf_addresses = array();

foreach ( explode( ',', $argv[2] ) as $mlf_id ) {
	foreach ( multilify()->get_languages() as $mlf_language ) {
		$mlf_addresses[ $mlf_id ][ $mlf_language['code'] ] = multilify()->get_language_url( $mlf_language['code'], (int) $mlf_id );
	}
}

mlf_test_hand_back( $mlf_addresses );
