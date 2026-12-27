<?php
/**
 * Checks the first ten minutes with the plugin, and what deleting it leaves, against a throwaway WordPress.
 *
 * Usage: php tests/first-run.php <path-to-wordpress>
 *
 * Every step runs in a process of its own: the script calls itself with a step
 * name and reads one line of JSON back. The last part runs uninstall.php, so
 * every option and translation row is written to a file first and put back.
 *
 * @package Multilify
 */

// phpcs:disable WordPress, PluginCheck, Squiz, Generic -- A command line test, never part of the plugin zip.

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$wp_path = isset( $argv[1] ) ? rtrim( $argv[1], '/' ) : '';

if ( '' === $wp_path || ! file_exists( $wp_path . '/wp-content/.multilify-test-install' ) ) {
	fwrite( STDERR, "Refusing to run: no wp-content/.multilify-test-install marker. This test changes options and content.\n" );
	exit( 2 );
}

$step = isset( $argv[2] ) ? $argv[2] : '';
$args = isset( $argv[3] ) ? json_decode( base64_decode( $argv[3] ), true ) : array();

if ( '' !== $step ) {
	define( 'DISABLE_WP_CRON', true );
	define( 'WP_HTTP_BLOCK_EXTERNAL', true );

	$_SERVER['HTTP_HOST']       = '127.0.0.1:8765';
	$_SERVER['REQUEST_METHOD']  = 'GET';
	$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
	$_SERVER['QUERY_STRING']    = '';
	$_SERVER['PHP_SELF']        = '/index.php';
	$_SERVER['REQUEST_URI']     = '/';
	// A visitor with a German browser. Without an agent the request reads as a crawler's.
	$_SERVER['HTTP_USER_AGENT']      = 'Mozilla/5.0';
	$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'de';

	require $wp_path . '/wp-load.php';

	hand_back( call_user_func( 'step_' . $step, $args ) );
}

/**
 * Print a step's result and end its process.
 *
 * @param mixed $result Result.
 */
function hand_back( $result ) {
	echo "\n" . json_encode( $result ) . "\n";
	exit( 0 );
}

/**
 * The language list most steps start from: German with files, the invented Quux without.
 *
 * @return array
 */
function base_languages() {
	return array(
		array( 'code' => 'en', 'name' => 'English', 'flag' => 'EN' ),
		array( 'code' => 'de', 'name' => 'Deutsch', 'flag' => 'DE' ),
		array( 'code' => 'qx', 'name' => 'Quux', 'flag' => 'QX' ),
	);
}

/**
 * Whether the lookup index is on the meta table.
 *
 * @return bool
 */
function index_exists() {
	global $wpdb;

	return in_array( 'multilify_slug_lookup', $wpdb->get_col( "SHOW INDEX FROM {$wpdb->postmeta}", 2 ), true );
}

/**
 * Everything the test may change, as the database holds it.
 *
 * @return array The plugin's options and the site's, the translation rows of entries and terms, and the index.
 */
function database_state() {
	global $wpdb;

	$own  = $wpdb->esc_like( 'multilify_' ) . '%';
	$meta = $wpdb->esc_like( '_multilang_' ) . '%';

	return array(
		'options'  => $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name IN ( 'permalink_structure', 'show_on_front', 'page_on_front', 'WPLANG', 'rewrite_rules' ) ORDER BY option_name", $own ), ARRAY_A ),
		'postmeta' => $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE %s ORDER BY meta_id", $meta ), ARRAY_A ),
		'termmeta' => $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, term_id, meta_key, meta_value FROM {$wpdb->termmeta} WHERE meta_key LIKE %s ORDER BY meta_id", $meta ), ARRAY_A ),
		'index'    => index_exists(),
	);
}

/**
 * Write the state to a file, before anything else is touched.
 *
 * @param array $args File.
 * @return bool
 */
function step_snapshot( $args ) {
	return false !== file_put_contents( $args['file'], serialize( database_state() ) );
}

/**
 * Create the entries: a page for the front, a named and a nameless draft, and the newest published post.
 *
 * @return array Name => ID, with the administrator's.
 */
function step_setup() {
	start_over();

	$ids = array( 'admin' => (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );

	foreach ( array( 'front' => array( 'page', 'publish' ), 'newest' => array( 'post', 'publish' ), 'draft' => array( 'post', 'draft' ), 'nameless' => array( 'post', 'draft' ) ) as $name => $kind ) {
		$ids[ $name ] = wp_insert_post(
			array(
				'post_type'    => $kind[0],
				'post_status'  => $kind[1],
				'post_title'   => 'First run ' . $name,
				'post_name'    => 'nameless' === $name ? '' : 'first-run-' . $name,
				'post_content' => 'Text',
				// An hour older: of two entries published in one second, MySQL and SQLite each call another the newest.
				'post_date'    => 'front' === $name ? wp_date( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) : '',
			)
		);
	}

	foreach ( array( 'newest', 'draft' ) as $name ) {
		multilify_set_translation( $ids[ $name ], 'de', array( 'title' => 'Hafen', 'slug' => 'hafen-' . $name ) );
		// A slug alone is no translation.
		multilify_set_translation( $ids[ $name ], 'qx', array( 'slug' => 'quux-' . $name ) );
	}

	return $ids;
}

/**
 * Remove the entries and put every option, row and the index back.
 *
 * @param array $args Entries and the snapshot's file.
 * @return bool Whether the database holds what it held.
 */
function step_restore( $args ) {
	global $wpdb;

	$found = unserialize( file_get_contents( $args['file'] ) );

	foreach ( array( 'front', 'newest', 'draft', 'nameless' ) as $name ) {
		if ( ! empty( $args['ids'][ $name ] ) ) {
			wp_delete_post( $args['ids'][ $name ], true );
		}
	}

	foreach ( array( 'postmeta', 'termmeta' ) as $table ) {
		foreach ( $found[ $table ] as $row ) {
			$wpdb->replace( $wpdb->$table, $row );
		}
	}

	if ( $found['index'] && ! index_exists() ) {
		delete_option( 'multilify_db_indexes_created' );
		multilify()->maybe_create_db_indexes();
	}

	// The options last and as they were, their autoload flag included: the steps above write some.
	foreach ( database_state()['options'] as $row ) {
		delete_option( $row['option_name'] );
	}
	foreach ( $found['options'] as $row ) {
		$wpdb->insert( $wpdb->options, $row );
	}

	wp_cache_flush();

	return $found === database_state();
}

/**
 * Put the options at the list and the settings most cases start from.
 *
 * @param array $options Options that differ: name => value, null to delete it.
 */
function start_over( $options = array() ) {
	$options += array(
		'multilify_default_language' => 'en',
		'multilify_languages'        => base_languages(),
		'permalink_structure'        => '/%postname%/',
		'show_on_front'              => 'posts',
		'page_on_front'              => 0,
		'WPLANG'                     => '',
	);

	foreach ( $options as $name => $value ) {
		if ( null === $value ) {
			delete_option( $name );
		} else {
			update_option( $name, $value );
		}
	}
}

/**
 * Store options for the next request to find.
 *
 * @param array $args Options.
 * @return bool
 */
function step_store( $args ) {
	start_over( $args['options'] );

	return true;
}

/**
 * Open the home page as a visitor and see whether it redirects.
 *
 * @param array $args Services to call first: method => arguments.
 * @return array Redirect, and the setting as this request found it.
 */
function step_visit( $args ) {
	$stored = get_option( 'multilify_browser_redirect', 'absent' );

	foreach ( $args as $method => $arguments ) {
		call_user_func_array( array( multilify(), $method ), $arguments );
	}

	add_filter(
		'wp_redirect',
		function ( $redirect ) use ( $stored ) {
			hand_back( array( 'redirect' => $redirect, 'stored' => $stored ) );
		}
	);

	wp();
	do_action( 'template_redirect' );

	return array( 'redirect' => '', 'stored' => $stored );
}

/**
 * Draw the settings screen or the translations box, once per case.
 *
 * @param array $args User and cases: name => options, query arguments, translated types and entry (for the box).
 * @return array Case name => HTML.
 */
function step_draw( $args ) {
	require_once ABSPATH . 'wp-admin/includes/admin.php';
	wp_set_current_user( $args['user'] );

	// The packs differ from one test install to the next.
	add_filter(
		'get_available_languages',
		function () {
			return array( 'de_DE' );
		}
	);

	$types = array();
	add_filter(
		'multilify_post_types',
		function () use ( &$types ) {
			return $types;
		}
	);

	$drawn = array();

	foreach ( $args['cases'] as $name => $case ) {
		start_over( isset( $case['options'] ) ? $case['options'] : array() );

		$types = isset( $case['types'] ) ? $case['types'] : array( 'post', 'page' );
		$_GET  = isset( $case['get'] ) ? wp_slash( $case['get'] ) : array();

		ob_start();
		if ( isset( $case['entry'] ) ) {
			multilify()->render_translations_meta_box( get_post( $case['entry'] ) );
		} else {
			multilify()->render_admin_page();
		}
		$drawn[ $name ] = ob_get_clean();
	}

	return $drawn;
}

/**
 * Post the settings form once and catch where it redirects.
 *
 * @param array $args User, fields and options.
 * @return array Redirect, and the keep setting after it.
 */
function step_form( $args ) {
	start_over( $args['options'] );
	wp_set_current_user( $args['user'] );

	$_POST                = wp_slash( $args['fields'] );
	$_REQUEST['_wpnonce'] = wp_create_nonce( 'multilify_action' );

	add_filter(
		'wp_redirect',
		function ( $redirect ) {
			hand_back( array( 'redirect' => $redirect, 'keep' => get_option( 'multilify_keep_data', 'absent' ) ) );
		}
	);
	multilify()->handle_admin_actions();

	return array( 'redirect' => 'none' );
}

/**
 * Turn the keep setting on, on again and off.
 *
 * @return array Each answer with what is stored after it.
 */
function step_keep() {
	delete_option( 'multilify_keep_data' );

	$got = array();

	foreach ( array( false, true, true, false ) as $on ) {
		$got[] = array( multilify()->set_keep_data( $on ), get_option( 'multilify_keep_data', 'absent' ) );
	}

	return $got;
}

/**
 * Run uninstall.php as WordPress does when the plugin is deleted.
 *
 * @param array $args The keep setting.
 * @return array The database before and after.
 */
function step_uninstall( $args ) {
	start_over( array( 'multilify_keep_data' => $args['keep'] ) );
	add_term_meta( (int) get_option( 'default_category' ), '_multilang_name_qx', 'Quux' );

	$before = database_state();

	define( 'WP_UNINSTALL_PLUGIN', 'multilify/multilify.php' );
	require dirname( __DIR__ ) . '/uninstall.php';

	$after = database_state();
	delete_term_meta( (int) get_option( 'default_category' ), '_multilang_name_qx', 'Quux' );

	return array( 'before' => $before, 'after' => $after );
}

/**
 * Run a step in a process of its own.
 *
 * @param string $step Step name.
 * @param array  $args Arguments of the step.
 * @return mixed What the step returned.
 */
function run( $step, $args = array() ) {
	global $wp_path;

	$command = array( PHP_BINARY, __FILE__, $wp_path, $step, base64_encode( json_encode( $args ) ) );
	$lines   = array();
	exec( implode( ' ', array_map( 'escapeshellarg', $command ) ), $lines, $status );

	if ( 0 !== $status || ! $lines ) {
		check( 'step ' . $step . ' runs', false, implode( "\n", $lines ) );
		return null;
	}

	return json_decode( end( $lines ), true );
}

/**
 * Print one assertion.
 *
 * @param string $what   What is asserted.
 * @param bool   $passed Whether it holds.
 * @param mixed  $got    Value to show.
 */
function check( $what, $passed, $got ) {
	global $failed;

	$failed = $failed || ! $passed;
	echo $passed ? 'ok ' . $what . "\n" : 'FAIL ' . $what . ': ' . substr( json_encode( $got ), 0, 600 ) . "\n";
}

/**
 * The address line of one language in a drawn box.
 *
 * @param string $html Box.
 * @param string $lang Language code.
 * @return array|null Address shown and address linked (empty when it is no link), or null without a line.
 */
function address_line( $html, $lang ) {
	$panel = explode( 'role="tabpanel"', substr( $html, (int) strpos( $html, 'id="mfy-panel-' . $lang . '"' ) ) )[0];

	if ( ! preg_match( '#<p class="description multilify-address">(.*?)</p>#s', $panel, $line ) ) {
		return null;
	}

	preg_match( '#<span dir="ltr">(.*?)</span>#', $line[1], $shown );
	preg_match( '#<a href="([^"]+)" target="_blank">#', $line[1], $linked );

	return array( $shown[1], isset( $linked[1] ) ? $linked[1] : '' );
}

/**
 * The language whose tab and panel a drawn box opens on.
 *
 * @param string $html Box.
 * @return string Code, or what is wrong.
 */
function open_tab( $html ) {
	preg_match_all( '#id="mfy-tab-([a-z]+)"[^>]*aria-selected="true"#', $html, $tabs );
	preg_match_all( '#mfy-tr__panel is-active"\s+id="mfy-panel-([a-z]+)"#', $html, $panels );

	return 1 === count( $tabs[1] ) && $tabs[1] === $panels[1] ? $tabs[1][0] : json_encode( array( $tabs[1], $panels[1] ) );
}

/**
 * The text of the notices of one kind on a drawn screen.
 *
 * @param string $html Screen.
 * @param string $kind error or success.
 * @return string Their HTML.
 */
function notices( $html, $kind ) {
	preg_match_all( '#<div class="notice notice-' . $kind . '[^"]*">(.*?)</div>#s', $html, $found );

	return implode( '', $found[1] );
}

$failed = false;
$file   = tempnam( sys_get_temp_dir(), 'multilify-first-run-' );
$ids    = array();
$home   = 'http://127.0.0.1:8765';

if ( true !== run( 'snapshot', array( 'file' => $file ) ) ) {
	exit( 1 );
}

$restored = false;
$restore  = function () use ( &$restored, &$ids, $file ) {
	if ( $restored ) {
		return true;
	}

	$restored = true === run( 'restore', array( 'file' => $file, 'ids' => $ids ) );

	if ( $restored ) {
		unlink( $file );
	} else {
		fwrite( STDERR, "The database is not as it was. Its options and translation rows are in $file.\n" );
	}

	return $restored;
};
register_shutdown_function( $restore );

$ids   = run( 'setup' );
$admin = $ids['admin'];

// 1. A new site starts with the redirect off, an older one keeps what it has.
$gone = array( 'multilify_languages' => null, 'multilify_default_language' => null, 'multilify_browser_redirect' => null, 'multilify_version' => null );

run( 'store', array( 'options' => $gone ) );
// The request that sets the site up, with the language added in the next one.
run( 'visit' );
$got = run( 'visit', array( 'add_language' => array( array( 'code' => 'de', 'name' => 'Deutsch', 'flag' => 'DE' ) ) ) );
check( 'a new site stores the redirect as off', '0' === $got['stored'], $got );
check( 'and a German browser stays at the root once German is added', '' === $got['redirect'], $got );
$got = run( 'visit', array( 'set_browser_redirect' => array( true ) ) );
check( 'and is redirected when the owner turns it on', $home . '/de/' === $got['redirect'], $got );

foreach ( array(
	'with none stored'                  => array( null, 'absent', '/de/' ),
	'with the redirect on'              => array( '1', '1', '/de/' ),
	'with the redirect off'             => array( '0', '0', '' ),
) as $name => $case ) {
	run( 'store', array( 'options' => array( 'multilify_browser_redirect' => $case[0], 'multilify_version' => '1.0.0' ) ) );
	run( 'visit' );
	$got = run( 'visit' );
	check( 'an older site ' . $name . ' keeps it: ' . $case[1], $case[1] === $got['stored'], $got );
	check( 'and a German browser ' . ( $case[2] ? 'is redirected' : 'stays at the root' ), ( $case[2] ? $home . $case[2] : '' ) === $got['redirect'], $got );
}

run( 'store', array( 'options' => array( 'multilify_browser_redirect' => null, 'multilify_languages' => null ) ) );
run( 'visit' );
$got = run( 'visit' );
check( 'an older site that lost its list is not taken for a new one', 'absent' === $got['stored'], $got );

// 2. The settings screen: what cannot work, and what was just added.
$plain  = array( 'permalink_structure' => '' );
$front  = array( 'show_on_front' => 'page', 'page_on_front' => $ids['front'] );
$quux   = array( 'multilify_default_language' => 'qx' );
$forged = 'zzforged"><script>alert(1)</script>';
$got    = run(
	'draw',
	array(
		'user'  => $admin,
		'cases' => array(
			'pretty'     => array( 'options' => array( 'multilify_keep_data' => null ) ),
			'plain'      => array( 'options' => $plain ),
			'plain add'  => array( 'get' => array( 'multilify_added' => 'de' ), 'options' => $plain ),
			'default'    => array( 'options' => $quux ),
			'added'      => array( 'get' => array( 'multilify_added' => 'de' ) ),
			'front'      => array( 'get' => array( 'multilify_added' => 'qx' ), 'options' => $front ),
			'front type' => array( 'get' => array( 'multilify_added' => 'de' ), 'options' => $front, 'types' => array( 'post' ) ),
			'no types'   => array( 'get' => array( 'multilify_added' => 'de' ), 'types' => array() ),
			'forged'     => array( 'get' => array( 'multilify_added' => $forged ) ),
			'list'       => array( 'get' => array( 'multilify_added' => array( 'de' ) ) ),
			'keep'       => array( 'options' => array( 'multilify_keep_data' => '1' ) ),
		),
	)
);

$error = notices( $got['plain'], 'error' );
check( 'plain permalinks: an error notice with a link to the permalink settings', false !== strpos( $error, 'Your site uses plain permalinks' ) && false !== strpos( $error, '/wp-admin/options-permalink.php"' ), $error );
$said = notices( $got['plain add'], 'success' );
check( 'plain permalinks: a language added there gets the plain notice, which names no address', false !== strpos( $said, 'Changes saved.' ) && false === strpos( $said, 'was added' ), $said );
check( 'pretty permalinks: no error notice', '' === notices( $got['pretty'], 'error' ), notices( $got['pretty'], 'error' ) );

$rows = explode( '<tr>', explode( '</tbody>', $got['pretty'] )[0] );
$line = 'To install them, choose it once as Site Language in';
check( 'the row of a language without files says so and links to the general settings', false !== strpos( $rows[4], '>Quux<' ) && false !== strpos( $rows[4], $line ) && false !== strpos( $rows[4], '/wp-admin/options-general.php"' ), $rows[4] );
check( 'the rows of the default and of a language with files do not', false !== strpos( $rows[3], '>Deutsch<' ) && false === strpos( $rows[2] . $rows[3], $line ), array( $rows[2], $rows[3] ) );
check( 'neither does a default without files, nor English', false === strpos( $got['default'], $line ), $got['default'] );

$link = '/wp-admin/post.php?post=%d&#038;action=edit&#038;multilify_tab=%s"';
$said = notices( $got['added'], 'success' );
check( 'after adding: the notice names the language and its address', false !== strpos( $said, 'Deutsch was added, at 127.0.0.1:8765/de/. Your pages are unchanged' ), $said );
check( 'and links to the newest published entry, on its tab', false !== strpos( $said, sprintf( $link, $ids['newest'], 'de' ) ), $said );
$said = notices( $got['front'], 'success' );
check( 'or to the static front page', false !== strpos( $said, 'Quux was added' ) && false !== strpos( $said, sprintf( $link, $ids['front'], 'qx' ) ), $said );
$said = notices( $got['front type'], 'success' );
check( 'but not to a front page of an untranslated type', false !== strpos( $said, sprintf( $link, $ids['newest'], 'de' ) ), $said );
$said = notices( $got['no types'], 'success' );
check( 'and to nothing when nothing can be translated', false !== strpos( $said, 'Deutsch was added' ) && false === strpos( $said, '<a ' ), $said );
check( 'a forged code prints no notice and nothing of itself', '' === notices( $got['forged'], 'success' ) && false === strpos( $got['forged'], 'zzforged' ) && false === strpos( $got['forged'], 'alert(1)' ), $got['forged'] );
check( 'neither does a list', '' === notices( $got['list'], 'success' ), notices( $got['list'], 'success' ) );

$box = '#name="keep_data"[^>]*?( checked=\'checked\')?>#';
preg_match( $box, $got['pretty'], $off );
preg_match( $box, $got['keep'], $on );
check( 'the keep checkbox is off until it is turned on', $off && ! isset( $off[1] ) && isset( $on[1] ), array( $off, $on ) );

// 3. The translations box: the address under each slug, and the tab it opens on.
$got = run(
	'draw',
	array(
		'user'  => $admin,
		'cases' => array(
			'published' => array( 'entry' => $ids['newest'] ),
			'draft'     => array( 'entry' => $ids['draft'] ),
			'nameless'  => array( 'entry' => $ids['nameless'] ),
			'front'     => array( 'entry' => $ids['front'], 'options' => $front ),
			'plain'     => array( 'entry' => $ids['newest'], 'options' => $plain ),
			'named'     => array( 'entry' => $ids['newest'], 'get' => array( 'multilify_tab' => 'qx' ) ),
			'original'  => array( 'entry' => $ids['newest'], 'get' => array( 'multilify_tab' => 'en' ) ),
			'unknown'   => array( 'entry' => $ids['newest'], 'get' => array( 'multilify_tab' => $forged ) ),
			'list'      => array( 'entry' => $ids['newest'], 'get' => array( 'multilify_tab' => array( 'qx' ) ) ),
		),
	)
);

foreach ( array(
	array( 'published', 'de', array( $home . '/de/hafen-newest/', $home . '/de/hafen-newest/' ), 'published and translated: a link' ),
	array( 'published', 'qx', array( $home . '/qx/quux-newest/', '' ), 'published, with a slug alone: no link' ),
	array( 'published', 'en', array( $home . '/first-run-newest/', $home . '/first-run-newest/' ), 'the original: its own address, a link' ),
	array( 'draft', 'de', array( $home . '/de/hafen-draft/', '' ), 'a translated draft: no link' ),
	array( 'nameless', 'de', null, 'a draft without a name: no address yet' ),
	array( 'front', 'de', array( $home . '/de/', '' ), 'the front page: the language home' ),
	array( 'plain', 'de', null, 'plain permalinks: no address that works' ),
) as $case ) {
	$found = address_line( $got[ $case[0] ], $case[1] );
	check( 'address, ' . $case[3], $case[2] === $found, $found );
}

foreach ( array( 'published' => 'de', 'named' => 'qx', 'original' => 'en', 'unknown' => 'de', 'list' => 'de' ) as $name => $code ) {
	check( 'the box opens on ' . $code . ', ' . $name, $code === open_tab( $got[ $name ] ), open_tab( $got[ $name ] ) );
}
check( 'and prints nothing of a forged code', false === strpos( $got['unknown'], 'zzforged' ) && false === strpos( $got['unknown'], 'alert(1)' ), '' );

// 4. The forms: the redirect names what was added, and the keep setting has an action of its own.
$french = array( 'multilify_action' => 'add_language', 'lang_code' => 'FR', 'lang_name' => 'Francais', 'lang_flag' => 'FR' );
$got    = run( 'form', array( 'user' => $admin, 'fields' => $french, 'options' => array() ) );
check( 'form, add: the redirect carries the code as stored', '/admin.php?page=multilify&multilify_added=fr' === substr( $got['redirect'], -44 ), $got );

foreach ( array(
	'on'            => array( null, array( 'keep_data' => '1' ), '1', '&multilify_updated=1' ),
	'on when it is' => array( '1', array( 'keep_data' => '1' ), '1', '' ),
	'off'           => array( '1', array(), '0', '&multilify_updated=1' ),
) as $name => $case ) {
	$got = run( 'form', array( 'user' => $admin, 'fields' => array( 'multilify_action' => 'save_keep_data' ) + $case[1], 'options' => array( 'multilify_keep_data' => $case[0] ) ) );
	$to  = '/admin.php?page=multilify' . $case[3];
	check( 'form, keep ' . $name, $case[2] === $got['keep'] && substr( $got['redirect'], -strlen( $to ) ) === $to, $got );
}

$got = run( 'keep' );
check( 'set_keep_data() says whether it changed', array( array( false, 'absent' ), array( true, '1' ), array( false, '1' ), array( true, '0' ) ) === $got, $got );

// 5. Deleting the plugin: everything stays with the setting on, everything goes with it off.
$got = run( 'uninstall', array( 'keep' => '1' ) );
check( 'uninstall, keep on: there is something to keep', $got['before']['postmeta'] && $got['before']['termmeta'] && $got['before']['index'], $got['before'] );
check( 'uninstall, keep on: every option, row and the index stay', $got['before'] === $got['after'], $got['after'] );

$got = run( 'uninstall', array( 'keep' => '0' ) );
check( 'uninstall, keep off: there is something to remove', $got['before']['postmeta'] && $got['before']['termmeta'] && $got['before']['index'], $got['before'] );

$left = array_filter(
	$got['after']['options'],
	function ( $row ) {
		return 0 === strpos( $row['option_name'], 'multilify_' );
	}
);
check( 'uninstall, keep off: no option, row or index is left', ! $left && ! $got['after']['postmeta'] && ! $got['after']['termmeta'] && ! $got['after']['index'], $got['after'] );

check( 'every option and translation row is back as it was', $restore(), $file );

exit( $failed ? 1 : 0 );
