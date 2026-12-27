<?php
/**
 * Child process: serve one front-end request and hand back what it resolved to.
 *
 * Usage: php tests/lib/request.php <path-to-wordpress> <absolute address>
 *
 * shortcut: outside an /index.php/ address SCRIPT_NAME is always /index.php,
 * also on an install in a folder, where a server names the folder too. The
 * round trips resolve there as they are. Derive it from the home address when
 * a test comes to depend on it.
 *
 * @package Multilify
 */

require __DIR__ . '/bootstrap.php';

$mlf_address = parse_url( $argv[2] );
$mlf_path    = isset( $mlf_address['path'] ) ? $mlf_address['path'] : '/';
$mlf_query   = isset( $mlf_address['query'] ) ? $mlf_address['query'] : '';
// The scheme sets the default port, and is_ssl() reads HTTPS before the port.
$mlf_https   = isset( $mlf_address['scheme'] ) && 'https' === $mlf_address['scheme'];
$mlf_default = $mlf_https ? 443 : 80;
$mlf_port    = isset( $mlf_address['port'] ) ? $mlf_address['port'] : $mlf_default;

$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['REQUEST_URI']     = $mlf_path . ( '' !== $mlf_query ? '?' . $mlf_query : '' );
$_SERVER['QUERY_STRING']    = $mlf_query;
$_SERVER['HTTP_HOST']       = $mlf_address['host'] . ( $mlf_default === $mlf_port ? '' : ':' . $mlf_port );
$_SERVER['SERVER_NAME']     = $mlf_address['host'];
$_SERVER['SERVER_PORT']     = (string) $mlf_port;
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REMOTE_ADDR']     = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
$_SERVER['SCRIPT_NAME']     = '/index.php';
$_SERVER['PHP_SELF']        = '/index.php';

if ( $mlf_https ) {
	$_SERVER['HTTPS'] = 'on';
}

// A web server sets PATH_INFO for /index.php/entry/, and WordPress matches its
// rules against it. Without it every such address looks like a 404. On an
// install in a folder the script is that folder's index.php.
$mlf_index = strpos( $mlf_path, '/index.php/' );

if ( false !== $mlf_index ) {
	$_SERVER['SCRIPT_NAME'] = substr( $mlf_path, 0, $mlf_index ) . '/index.php';
	$_SERVER['PATH_INFO']   = substr( $mlf_path, $mlf_index + strlen( '/index.php' ) );
	$_SERVER['PHP_SELF']    = $mlf_path;
}

parse_str( $mlf_query, $_GET );
$_REQUEST = $_GET;

$GLOBALS['mlf_status']   = 200;
$GLOBALS['mlf_redirect'] = '';

$GLOBALS['wp_filter']['status_header'] = array( PHP_INT_MAX => array( 'mlf_test' => array( 'function' => 'mlf_test_note_status', 'accepted_args' => 2 ) ) );
$GLOBALS['wp_filter']['wp_redirect']   = array( PHP_INT_MAX => array( 'mlf_test' => array( 'function' => 'mlf_test_note_redirect', 'accepted_args' => 1 ) ) );

/**
 * Note the status the response is sent with.
 *
 * @param string $header Status line.
 * @param int    $code   Status code.
 * @return string
 */
function mlf_test_note_status( $header, $code ) {
	$GLOBALS['mlf_status'] = (int) $code;

	return $header;
}

/**
 * Note where the response redirects to.
 *
 * @param string $location Target.
 * @return string
 */
function mlf_test_note_redirect( $location ) {
	$GLOBALS['mlf_redirect'] = (string) $location;

	return $location;
}

/**
 * Hand the outcome back. Runs at shutdown, because a redirect ends in exit.
 */
function mlf_test_report_request() {
	$html = '';

	for ( $level = ob_get_level(); $level > 0; $level-- ) {
		$html = ob_get_clean() . $html;
	}

	$last  = error_get_last();
	$fatal = $last && ( $last['type'] & ( E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR ) );

	if ( $fatal ) {
		mlf_test_hand_back( array( 'status' => 500, 'redirect' => '', 'id' => 0, 'lang' => '', 'title' => '', 'error' => $last['message'] ) );
		return;
	}

	mlf_test_hand_back(
		array(
			'status'   => $GLOBALS['mlf_status'],
			'redirect' => $GLOBALS['mlf_redirect'],
			// A term can carry the same number as an entry.
			'id'       => is_singular() ? get_queried_object_id() : 0,
			'lang'     => multilify()->get_current_language(),
			'title'    => preg_match( '#<title>(.*?)</title>#s', $html, $title ) ? trim( $title[1] ) : '',
			'error'    => '',
		)
	);
}
register_shutdown_function( 'mlf_test_report_request' );

ob_start();
define( 'WP_USE_THEMES', true );
require $mlf_root . '/wp-blog-header.php';
