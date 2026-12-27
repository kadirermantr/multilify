<?php
/**
 * Checks the one way in for every write, and the functions for themes, against a throwaway WordPress.
 *
 * Usage: php tests/services.php <path-to-wordpress>
 *
 * Every step runs in a process of its own: the script calls itself with a step
 * name and reads one line of JSON back.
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
	// Without one the request reads as a crawler's, which is never redirected by language.
	$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
	$_SERVER['PHP_SELF']        = '/index.php';
	$_SERVER['REQUEST_URI']     = isset( $args['uri'] ) ? $args['uri'] : '/';

	// Named apart, as a server hands the query over apart from the path.
	if ( isset( $args['query'] ) ) {
		$_SERVER['QUERY_STRING'] = $args['query'];
		$_SERVER['REQUEST_URI'] .= '?' . $args['query'];
		parse_str( $args['query'], $_GET );
	}

	if ( isset( $args['accept'] ) ) {
		$_SERVER['HTTP_ACCEPT_LANGUAGE'] = $args['accept'];
	}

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
 * The language list every step starts from.
 *
 * @return array
 */
function base_languages() {
	return array(
		array( 'code' => 'en', 'name' => 'English', 'flag' => 'EN' ),
		array( 'code' => 'tr', 'name' => 'Turkce', 'flag' => 'TR', 'tagline' => 'Slogan' ),
		array( 'code' => 'de', 'name' => 'Deutsch', 'flag' => 'DE' ),
	);
}

/**
 * Everything a language service may write.
 *
 * @return array
 */
function snapshot() {
	return array(
		'languages' => get_option( 'multilify_languages' ),
		'default'   => get_option( 'multilify_default_language' ),
		'redirect'  => get_option( 'multilify_browser_redirect', 'absent' ),
		'keep'      => get_option( 'multilify_keep_data', 'absent' ),
		// An ask for a flush stores a mark of its own each time: 1 says one is waiting.
		'flush'     => (int) (bool) get_option( 'multilify_flush_rewrite_rules' ),
		'cache'     => wp_cache_get( 'last_changed', 'multilify' ),
	);
}

/**
 * Put the options at the list every case starts from, with no flush waiting.
 *
 * @param string $default Default language.
 */
function start_over( $default = 'en' ) {
	update_option( 'multilify_default_language', $default );
	update_option( 'multilify_languages', base_languages() );
	update_option( 'multilify_browser_redirect', '1' );
	update_option( 'multilify_flush_rewrite_rules', 0 );
	delete_option( 'multilify_keep_data' );
	wp_cache_set( 'last_changed', 'before', 'multilify' );
}

/**
 * Have WordPress leave an option as it is, the way a database that takes no writes does.
 *
 * @param string $option Option name.
 */
function refuse_option( $option ) {
	add_filter(
		'pre_update_option_' . $option,
		function ( $value, $old ) {
			return $old;
		},
		10,
		2
	);
}

/**
 * Every row of an entry's translations, as stored.
 *
 * @param int $post_id Entry.
 * @return array
 */
function translation_rows( $post_id ) {
	global $wpdb;

	return $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s ORDER BY meta_id", $post_id, $wpdb->esc_like( '_multilang_' ) . '%' ), ARRAY_N );
}

/**
 * Create the entries and the author, and hand back what to put back.
 *
 * @return array
 */
function step_setup() {
	$state = array();

	foreach ( array( 'multilify_languages', 'multilify_default_language', 'multilify_browser_redirect', 'multilify_keep_data' ) as $option ) {
		$state['options'][ $option ] = get_option( $option );
	}

	start_over();

	foreach ( array( 'entry' => 'post', 'other' => 'post', 'taken' => 'page', 'page' => 'page' ) as $name => $type ) {
		$state[ $name ] = wp_insert_post(
			array(
				'post_type'    => $type,
				'post_status'  => 'publish',
				'post_title'   => 'Services ' . $name,
				'post_name'    => 'taken' === $name ? 'xyz' : 'services-' . $name,
				'post_content' => 'other' === $name ? 'One<!--nextpage-->Two' : 'Text',
			)
		);
	}

	$state['image']  = wp_insert_post( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => 'Services image' ) );
	$state['author'] = wp_insert_user(
		array(
			'user_login' => 'services_author_' . wp_rand(),
			'user_pass'  => wp_generate_password(),
			'role'       => 'author',
		)
	);
	$state['admin']  = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];

	return $state;
}

/**
 * Put the site back as it was.
 *
 * @param array $args State from step_setup().
 * @return bool
 */
function step_restore( $args ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';

	foreach ( array( 'entry', 'other', 'taken', 'page', 'image' ) as $name ) {
		wp_delete_post( $args[ $name ], true );
	}

	wp_delete_user( $args['author'] );

	// The default first: a list must never be without its default.
	foreach ( array_reverse( $args['options'] ) as $option => $value ) {
		if ( false === $value ) {
			delete_option( $option );
		} else {
			update_option( $option, $value );
		}
	}

	Multilify::get_instance()->request_rewrite_flush();

	return true;
}

/**
 * An ordinary request, which flushes when asked to.
 *
 * @return bool
 */
function step_request() {
	return true;
}

/**
 * Ask for the rules of the starting list, which the cases before left stale.
 *
 * @return bool
 */
function step_flush() {
	start_over();
	multilify()->request_rewrite_flush();

	return true;
}

/**
 * Call each service once per case, each from the same starting list.
 *
 * @param array $args Cases: name => default language, method and its arguments. With refuse, an option WordPress does not write.
 * @return array Result, error key and message, and the options before and after.
 */
function step_services( $args ) {
	$got = array();

	foreach ( $args['cases'] as $name => $case ) {
		start_over( $case[0] );

		if ( isset( $args['refuse'] ) ) {
			refuse_option( $args['refuse'] );
		}

		$before       = snapshot();
		$result       = call_user_func_array( array( multilify(), $case[1] ), $case[2] );
		$got[ $name ] = array(
			'result'  => is_wp_error( $result ) ? $result->get_error_code() : $result,
			'message' => is_wp_error( $result ) ? $result->get_error_message() : '',
			'before'  => $before,
			'after'   => snapshot(),
		);
	}

	return $got;
}

/**
 * Make a language default whose code a page uses, then try to move the default off it.
 *
 * @return array
 */
function step_default_in_use() {
	start_over( 'de' );

	$page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'de' ) );

	// The name is suffixed on the way in, because de is a language.
	$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_name' => 'de' ), array( 'ID' => $page ) );
	clean_post_cache( $page );
	wp_cache_set( 'last_changed', 'before', 'multilify' );

	$before = snapshot();
	$result = multilify()->set_default_language( 'en' );
	$after  = snapshot();
	wp_delete_post( $page, true );

	return array(
		'result'  => is_wp_error( $result ) ? $result->get_error_code() : $result,
		'message' => is_wp_error( $result ) ? $result->get_error_message() : '',
		'before'  => $before,
		'after'   => $after,
	);
}

/**
 * Post the settings form once and catch where it redirects.
 *
 * @param array $args User, fields and the default language to start from.
 * @return array Redirect and the options before and after, or no redirect at all.
 */
function step_form( $args ) {
	start_over( isset( $args['default'] ) ? $args['default'] : 'en' );
	wp_set_current_user( $args['user'] );

	if ( isset( $args['refuse'] ) ) {
		refuse_option( $args['refuse'] );
	}

	$before = snapshot();

	$_POST                = wp_slash( $args['fields'] );
	$_REQUEST['_wpnonce'] = isset( $args['nonce'] ) ? $args['nonce'] : wp_create_nonce( 'multilify_action' );

	$answer = function ( $redirect ) use ( $before ) {
		hand_back( array( 'redirect' => $redirect, 'before' => $before, 'after' => snapshot() ) );
	};

	add_filter( 'wp_redirect', $answer );
	add_filter(
		'wp_die_handler',
		function () use ( $answer ) {
			return function () use ( $answer ) {
				$answer( 'died' );
			};
		}
	);
	multilify()->handle_admin_actions();

	$answer( 'none' );
}

/**
 * Print the notice of an error on the settings screen.
 *
 * @param array $args User and error key.
 * @return string Its text.
 */
function step_notice( $args ) {
	start_over();
	wp_set_current_user( $args['user'] );
	require_once ABSPATH . 'wp-admin/includes/admin.php';

	$_GET['multilify_error'] = $args['key'];
	ob_start();
	multilify()->render_admin_page();

	return preg_match( '#notice-error[^>]*>\s*<p>(.*?)</p>#s', ob_get_clean(), $found ) ? html_entity_decode( $found[1], ENT_QUOTES ) : '';
}

/**
 * Write translations through the gate.
 *
 * @param array $args User, status of the entry and the calls, each an entry, a language and fields.
 * @return array For each call: result or error key, what the action received, the entry's rows before and after.
 */
function step_translate( $args ) {
	start_over();
	wp_set_current_user( $args['user'] );

	$fired = array();
	$got   = array();

	add_action(
		'multilify_translation_saved',
		function () use ( &$fired ) {
			$fired[] = func_get_args();
		},
		10,
		99
	);

	// A row WordPress does not write or remove, the way a database that takes no writes leaves it.
	if ( isset( $args['refuse'] ) ) {
		foreach ( array( 'add_post_metadata', 'update_post_metadata', 'delete_post_metadata' ) as $hook ) {
			add_filter(
				$hook,
				function ( $check, $post_id, $key ) use ( $args ) {
					return $args['refuse'] === $key ? false : $check;
				},
				10,
				3
			);
		}
	}

	// Another entry's save, landing the moment the first call's slug is written.
	$meanwhile = null;

	if ( isset( $args['meanwhile'] ) ) {
		add_action(
			'updated_post_meta',
			function ( $meta_id, $post_id, $key ) use ( $args, &$meanwhile ) {
				if ( null === $meanwhile && (int) $args['calls'][0][0] === (int) $post_id && '_multilang_slug_' . $args['calls'][0][1] === $key ) {
					$meanwhile = false;
					$meanwhile = multilify_set_translation( $args['meanwhile'][0], $args['meanwhile'][1], $args['meanwhile'][2] );
				}
			},
			10,
			3
		);
	}

	foreach ( $args['calls'] as $call ) {
		$fired  = array();
		$before = translation_rows( $call[0] );
		$result = multilify_set_translation( $call[0], $call[1], $call[2] );
		$got[]  = array(
			'result' => is_wp_error( $result ) ? $result->get_error_code() : $result,
			'data'   => is_wp_error( $result ) ? $result->get_error_data() : null,
			'fired'  => $fired,
			'before' => $before,
			'after'  => translation_rows( $call[0] ),
		);
	}

	if ( isset( $args['meanwhile'] ) ) {
		$got[0]['meanwhile'] = is_wp_error( $meanwhile ) ? $meanwhile->get_error_code() : $meanwhile;
	}

	return $got;
}

/**
 * Save the editor's form on an entry.
 *
 * @param array $args User, entry and fields of the form.
 * @return array The entry's rows, and how often the action fired.
 */
function step_meta_box( $args ) {
	start_over();
	wp_set_current_user( $args['user'] );

	$_POST = wp_slash( array_merge( $args['fields'], array( 'post_ID' => $args['entry'] ) ) );

	foreach ( $args['nonces'] as $lang ) {
		$_POST[ 'multilify_nonce_' . $lang ] = wp_create_nonce( 'multilify_save_' . $lang );
	}

	wp_update_post( array( 'ID' => $args['entry'] ) );

	return array(
		'rows'  => translation_rows( $args['entry'] ),
		'fired' => did_action( 'multilify_translation_saved' ),
	);
}

/**
 * Serve an address up to the template and read what a theme would print.
 *
 * @param array $args Address, and optionally a static front page and the filter to add, named by what it returns.
 * @return array Redirect, or the entry, the functions' answers and the addresses printed.
 */
function step_page( $args ) {
	if ( isset( $args['filter'] ) ) {
		add_filter(
			'multilify_language_url',
			function ( $url, $lang, $post_id ) use ( $args ) {
				$changed = array(
					'host'       => 'https://' . $lang . '.example.com/' . $post_id . '/',
					'query'      => untrailingslashit( $url ) . '?from=' . $lang,
					'root'       => home_url( '/' ),
					'root query' => home_url( '/' ) . '?lang=' . $lang,
					'root path'  => '/?lang=' . $lang,
					'fragment'   => $url . '#start',
					'nothing'    => null,
					'blank'      => ' ',
					'list'       => array( $url ),
					'script'     => 'javascript:alert(1)',
				);

				return $changed[ $args['filter'] ];
			},
			10,
			3
		);
	}

	if ( isset( $args['front'] ) ) {
		add_filter(
			'pre_option_show_on_front',
			function () {
				return 'page';
			}
		);
		add_filter(
			'pre_option_page_on_front',
			function () use ( $args ) {
				return $args['front'];
			}
		);
	}

	add_filter(
		'wp_redirect',
		function ( $redirect ) {
			hand_back( array( 'redirect' => $redirect ) );
		}
	);

	wp();
	do_action( 'template_redirect' );

	ob_start();
	multilify()->render_hreflang_tags();
	$head = ob_get_clean();

	preg_match_all( '#hreflang="([^"]+)" href="([^"]+)"#', $head, $alternates );
	preg_match_all( '#<a href="([^"]+)"#', multilify()->get_language_switcher(), $links );

	return array(
		'redirect'  => '',
		'id'        => is_404() ? 0 : get_queried_object_id(),
		'languages' => multilify_get_languages(),
		'current'   => multilify_get_current_language(),
		'title'     => multilify_get_translation( $args['entry'], 'title' ),
		'title de'  => multilify_get_translation( $args['entry'], 'title', 'de' ),
		'none'      => multilify_get_translation( $args['entry'], 'excerpt' ),
		'here'      => multilify_get_language_url( 'tr' ),
		'entry'     => multilify_get_language_url( 'tr', $args['entry'] ),
		'canonical' => wp_get_canonical_url( $args['entry'] ),
		'switcher'  => array_map( 'html_entity_decode', $links[1] ),
		'hreflang'  => $alternates[1] ? array_combine( $alternates[1], array_map( 'html_entity_decode', $alternates[2] ) ) : array(),
		'home'      => home_url(),
		// What an SEO plugin's canonical of the home becomes. No such plugin runs here, so the bridge is built by hand.
		'bridge'    => ( new Multilify_Integrations( multilify() ) )->fix_url( home_url( '/' ) ),
	);
}

/**
 * Add each tail to its address.
 *
 * @param array $args Pairs of an address and a tail.
 * @return array The joined addresses, in the same order.
 */
function step_append( $args ) {
	return array_map(
		function ( $pair ) {
			return multilify()->append_to_url( $pair[0], $pair[1] );
		},
		$args['pairs']
	);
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
 * The values stored under a meta key.
 *
 * @param array  $rows Rows from translation_rows().
 * @param string $key  Meta key.
 * @return array
 */
function values( $rows, $key ) {
	$found = array();

	foreach ( $rows as $row ) {
		if ( $key === $row[0] ) {
			$found[] = $row[1];
		}
	}

	return $found;
}

$failed = false;
$state  = run( 'setup' );

if ( ! $state ) {
	exit( 1 );
}

register_shutdown_function(
	function () use ( $state ) {
		run( 'restore', $state );
		// The request that rebuilds the rules of the original list.
		run( 'request' );
	}
);

$base  = base_languages();
$admin = $state['admin'];
$long  = array( 'code' => 'FR', 'name' => ' <b>Francais</b> ', 'flag' => ' FR ', 'site_title' => ' Mon <i>site</i> ', 'tagline' => '  ' );

// 1. The language services. Each case: default language, method, arguments, result expected.
$cases = array(
	'add'                             => array( 'en', 'add_language', array( $long ), true ),
	'add with a code alone'           => array( 'en', 'add_language', array( array( 'code' => 'fr' ) ), true ),
	'add without a code'              => array( 'en', 'add_language', array( array() ), 'invalid_code' ),
	'add a code too long'             => array( 'en', 'add_language', array( array( 'code' => 'french' ) ), 'invalid_code' ),
	'add a code in the list'          => array( 'en', 'add_language', array( array( 'code' => 'tr', 'flag' => 'DE' ) ), 'duplicate_code' ),
	'add a flag in the list'          => array( 'en', 'add_language', array( array( 'code' => 'feed', 'flag' => 'DE' ) ), 'duplicate_flag' ),
	'add a code of WordPress'         => array( 'en', 'add_language', array( array( 'code' => 'feed', 'flag' => 'F' ) ), 'reserved_code' ),
	'add a code of a page'            => array( 'en', 'add_language', array( array( 'code' => 'xyz', 'flag' => 'F' ) ), 'code_in_use' ),
	'update'                          => array( 'en', 'update_language', array( 'tr', array( 'name' => 'Turkish', 'flag' => 'T', 'site_title' => 'Site', 'tagline' => '' ) ), true ),
	'update the name alone'           => array( 'en', 'update_language', array( 'tr', array( 'name' => '' ) ), true ),
	'update to what it is'            => array( 'en', 'update_language', array( 'tr', array( 'name' => 'Turkce', 'flag' => 'TR', 'tagline' => 'Slogan' ) ), false ),
	'update to a flag in the list'    => array( 'en', 'update_language', array( 'tr', array( 'flag' => 'DE' ) ), 'duplicate_flag' ),
	'update a missing language'       => array( 'en', 'update_language', array( 'fr', array( 'name' => 'x', 'flag' => 'F' ) ), 'not_found' ),
	'update a missing one, flag used' => array( 'en', 'update_language', array( 'fr', array( 'flag' => 'DE' ) ), 'not_found' ),
	'delete'                          => array( 'en', 'delete_language', array( 'tr' ), true ),
	'delete the default'              => array( 'en', 'delete_language', array( 'en' ), 'delete_default' ),
	'delete a missing language'       => array( 'en', 'delete_language', array( 'fr' ), 'not_found' ),
	'set default'                     => array( 'en', 'set_default_language', array( 'de' ), true ),
	'set default to what it is'       => array( 'en', 'set_default_language', array( 'en' ), false ),
	'set default to a missing one'    => array( 'en', 'set_default_language', array( 'fr' ), 'not_found' ),
	'turn the redirect off'           => array( 'en', 'set_browser_redirect', array( false ), true ),
	'turn the redirect on when it is' => array( 'en', 'set_browser_redirect', array( true ), false ),
);
$stored = array(
	'add'                   => array_merge( $base, array( array( 'code' => 'fr', 'name' => 'Francais', 'flag' => 'FR', 'site_title' => 'Mon &lt;i&gt;site&lt;/i&gt;' ) ) ),
	'add with a code alone' => array_merge( $base, array( array( 'code' => 'fr', 'name' => 'fr', 'flag' => '' ) ) ),
	'update'                => array( $base[0], array( 'code' => 'tr', 'name' => 'Turkish', 'flag' => 'T', 'site_title' => 'Site' ), $base[2] ),
	'update the name alone' => array( $base[0], array( 'code' => 'tr', 'name' => 'tr', 'flag' => 'TR', 'tagline' => 'Slogan' ), $base[2] ),
	'delete'                => array( $base[0], $base[2] ),
);
$flushes = array( 'add', 'add with a code alone', 'delete', 'set default' );
$got     = run( 'services', array( 'cases' => $cases ) );
$messages = array();

foreach ( $cases as $name => $case ) {
	$one = $got[ $name ];

	check( $name . ': ' . json_encode( $case[3] ), $case[3] === $one['result'], $one );

	if ( is_string( $case[3] ) ) {
		$messages[ $case[3] ] = $one['message'];
		check( $name . ': nothing written, no flush, cache kept', $one['before'] === $one['after'], $one );
		continue;
	}

	check( $name . ': the list is as expected', ( isset( $stored[ $name ] ) ? $stored[ $name ] : $base ) === $one['after']['languages'], $one['after'] );
	check( $name . ': ' . ( in_array( $name, $flushes, true ) ? 'a flush' : 'no flush' ), (int) in_array( $name, $flushes, true ) === $one['after']['flush'], $one['after'] );
	check( $name . ': the cache is forgotten', 'before' !== $one['after']['cache'], $one['after'] );
}

check( 'set default: stored', 'de' === $got['set default']['after']['default'], $got['set default'] );
check( 'turn the redirect off: stored', '0' === $got['turn the redirect off']['after']['redirect'], $got['turn the redirect off'] );

// A write WordPress does not store is an error, and nothing else happens. Each case ends with the option refused.
$refused = array(
	'add'                   => array( 'en', 'add_language', array( array( 'code' => 'fr' ) ), 'multilify_languages' ),
	'update'                => array( 'en', 'update_language', array( 'tr', array( 'name' => 'Turkish' ) ), 'multilify_languages' ),
	'delete'                => array( 'en', 'delete_language', array( 'tr' ), 'multilify_languages' ),
	'set default'           => array( 'en', 'set_default_language', array( 'de' ), 'multilify_default_language' ),
	'turn the redirect off' => array( 'en', 'set_browser_redirect', array( false ), 'multilify_browser_redirect' ),
	'keep the data'         => array( 'en', 'set_keep_data', array( true ), 'multilify_keep_data' ),
);

foreach ( $refused as $name => $case ) {
	$got = run( 'services', array( 'cases' => array( $name => $case ), 'refuse' => $case[3] ) );
	$one = $got[ $name ];

	check( $name . ', not stored: "not_saved", nothing written, no flush, cache kept', 'not_saved' === $one['result'] && $one['before'] === $one['after'], $one );
	$messages['not_saved'] = $one['message'];
}

$got = run( 'services', array( 'cases' => array( 'keep' => array( 'en', 'set_keep_data', array( true ) ) ) ) );
check( 'keep the data: true, stored', true === $got['keep']['result'] && 'absent' === $got['keep']['before']['keep'] && '1' === $got['keep']['after']['keep'], $got );

// default_in_use needs a default whose code the site already uses: a page named de.
$got = run( 'default_in_use' );
check( 'set default away from a code in use: default_in_use, nothing written', 'default_in_use' === $got['result'] && $got['before'] === $got['after'], $got );
check( 'and its sentence names the prefix', false !== strpos( $got['message'], '/de/' ), $got );
$messages['default_in_use'] = '';

foreach ( $messages as $key => $message ) {
	$got = run( 'notice', array( 'user' => $admin, 'key' => $key ) );
	check( 'the settings screen explains ' . $key . ( $message ? ' in the same words' : '' ), '' !== $got && ( '' === $message || $message === $got ), array( $got, $message ) );
}
check( 'every key has a sentence of its own', count( $messages ) === count( array_unique( $messages ) ), $messages );

// 2. The settings form keeps its redirects.
$form = array( 'lang_code' => 'fr', 'lang_name' => "L'autre", 'lang_flag' => 'FR' );
$tr   = array( 'lang_code' => 'tr', 'lang_name' => 'Turkce', 'lang_flag' => 'TR' );

foreach ( array(
	'add'                             => array( 'add_language', $form, 'added' ),
	'add without fields'              => array( 'add_language', array(), 'updated' ),
	'add a code in use'               => array( 'add_language', array_merge( $form, array( 'lang_code' => 'tr' ) ), 'duplicate_code' ),
	'add with a list for a code'      => array( 'add_language', array_merge( $form, array( 'lang_code' => array( 'fr' ) ) ), 'invalid_code' ),
	'edit'                            => array( 'edit_language', array_merge( $tr, array( 'lang_name' => 'New' ) ), 'updated' ),
	'edit nothing'                    => array( 'edit_language', $tr, '' ),
	'edit without fields'             => array( 'edit_language', array( 'lang_code' => 'tr' ), 'updated' ),
	'edit a missing language'         => array( 'edit_language', $form, 'not_found' ),
	'delete'                          => array( 'delete_language', array( 'lang_code' => 'tr' ), 'updated' ),
	'delete without fields'           => array( 'delete_language', array(), 'updated' ),
	'delete the default'              => array( 'delete_language', array( 'lang_code' => 'en' ), 'delete_default' ),
	'set default'                     => array( 'set_default', array( 'default_language' => 'de' ), 'updated' ),
	'set default to what it is'       => array( 'set_default', array( 'default_language' => 'en' ), 'updated' ),
	'set default without fields'      => array( 'set_default', array(), 'updated' ),
	'set default to a missing one'    => array( 'set_default', array( 'default_language' => 'fr' ), 'not_found' ),
	'settings, off'                   => array( 'save_settings', array(), 'updated' ),
	'settings, on as it was'          => array( 'save_settings', array( 'browser_redirect' => '1' ), '' ),
	'keep the data'                   => array( 'save_keep_data', array( 'keep_data' => '1' ), 'updated' ),
	'keep the data, off as it was'    => array( 'save_keep_data', array(), '' ),
	'an unknown action'               => array( 'nothing', array(), 'updated' ),
) as $name => $case ) {
	$got    = run( 'form', array( 'user' => $admin, 'fields' => array( 'multilify_action' => $case[0] ) + $case[1] ) );
	$query  = array( '' => '', 'updated' => '&multilify_updated=1', 'added' => '&multilify_added=fr' );
	$expect = '/wp-admin/admin.php?page=multilify' . ( isset( $query[ $case[2] ] ) ? $query[ $case[2] ] : '&multilify_error=' . $case[2] );

	check( 'form, ' . $name . ': ' . ( $case[2] ? $case[2] : 'no argument' ), substr( $got['redirect'], -strlen( $expect ) ) === $expect, $got );

	if ( 'add' === $name ) {
		check( 'form, add: the name is stored unslashed', "L'autre" === $got['after']['languages'][3]['name'], $got );
	}
	if ( 'edit nothing' === $name ) {
		check( 'form, edit: a tagline the form did not send stays', $base === $got['after']['languages'], $got );
	}
	if ( false !== strpos( $name, 'without fields' ) ) {
		check( 'form, ' . $name . ': the list stays', $base === $got['after']['languages'] && 0 === $got['after']['flush'], $got );
	}
}

$post = array( 'multilify_action' => 'add_language' ) + $form;
$got  = run( 'form', array( 'user' => $state['author'], 'fields' => $post ) );
check( 'form, an author is ignored', 'none' === $got['redirect'] && $got['before'] === $got['after'], $got );
$got = run( 'form', array( 'user' => $admin, 'fields' => $post, 'nonce' => 'wrong' ) );
check( 'form, a wrong nonce is refused', 'died' === $got['redirect'] && $got['before'] === $got['after'], $got );

// Deleting the plugin acts on what is stored, so a choice WordPress did not store is never confirmed.
$post = array( 'multilify_action' => 'save_keep_data', 'keep_data' => '1' );
$got  = run( 'form', array( 'user' => $admin, 'fields' => $post, 'refuse' => 'multilify_keep_data' ) );
check( 'form, keep the data when it is not stored: an error and no confirmation', '&multilify_error=not_saved' === substr( $got['redirect'], -26 ) && false === strpos( $got['redirect'], 'multilify_updated' ) && 'absent' === $got['after']['keep'], $got );

// 3. The gate for a translation. The pages requested from here on need the rules of the starting list.
run( 'flush' );
run( 'request' );

$entry = $state['entry'];
$raw   = array(
	'title'   => ' %50 <em>C:\temp</em> <script>x</script> ',
	'content' => " <p onclick=\"x()\">It's \\ here</p>\n<iframe src=\"https://example.com/\"></iframe> ",
	'excerpt' => " <strong>Short</strong> <form>y</form>\n",
	'slug'    => ' Liman Yazısı ',
);
$typed = array( 'title' => trim( $raw['title'] ), 'content' => $raw['content'], 'excerpt' => trim( $raw['excerpt'] ), 'slug' => 'liman-yazisi' );

list( $first, $same, $part ) = run( 'translate', array( 'user' => $admin, 'calls' => array( array( $entry, 'tr', $raw ), array( $entry, 'tr', $raw ), array( $entry, 'tr', array( 'slug' => 'rihtim', 'excerpt' => ' ' ) ) ) ) );

foreach ( $typed as $field => $value ) {
	check( 'an administrator\'s ' . $field . ' is stored as typed', array( $value ) === values( $first['after'], '_multilang_' . $field . '_tr' ), $first );
}
check( 'the call returns what is stored', $typed === $first['result'], $first['result'] );
check( 'the action fires once with it', array( array( $entry, 'tr', $typed ) ) === $first['fired'], $first['fired'] );
check( 'a call that changes nothing returns the same and fires nothing', $typed === $same['result'] && array() === $same['fired'] && $same['before'] === $same['after'], $same );
check( 'a blank field is removed and the others stay', array() === values( $part['after'], '_multilang_excerpt_tr' ) && array( $typed['title'] ) === values( $part['after'], '_multilang_title_tr' ), $part );
check( 'the action names the fields of the call alone', 1 === count( $part['fired'] ) && array( 'excerpt' => '', 'slug' => 'rihtim' ) === $part['fired'][0][2], $part['fired'] );
check( 'a renamed slug is kept as the old one', array( 'liman-yazisi' ) === values( $part['after'], '_multilang_old_slug_tr' ), $part );

$got = run( 'page', array( 'uri' => '/tr/liman-yazisi/', 'entry' => $entry ) );
check( 'the old address redirects to the new one', '/tr/rihtim/' === substr( (string) $got['redirect'], -11 ), $got );

list( $clean ) = run( 'translate', array( 'user' => $state['author'], 'calls' => array( array( $state['other'], 'tr', $raw ) ) ) );
check( 'an author\'s title loses its script', 0 === strpos( $clean['result']['title'], '%50 <em>C:\temp</em> ' ) && false === strpos( $clean['result']['title'], '<script' ), $clean['result'] );
check( 'an author\'s content loses its iframe and handler', " <p>It's \\ here</p>\n " === $clean['result']['content'], $clean['result'] );
check( 'an author\'s excerpt loses its form', '<strong>Short</strong> y' === $clean['result']['excerpt'], $clean['result'] );
check( 'a slug another entry had gets a suffix', 'liman-yazisi-2' === $clean['result']['slug'], $clean['result'] );

$calls = array(
	'an unknown field'          => array( $entry, 'tr', array( 'title' => 'New', 'status' => 'x' ), 'invalid_field' ),
	'a field that is no string' => array( $entry, 'tr', array( 'title' => 'New', 'slug' => array( 'x' ) ), 'invalid_field' ),
	'an unknown language'       => array( $entry, 'fr', array( 'title' => 'New' ), 'not_found' ),
	'a missing entry'           => array( 99999999, 'tr', array( 'title' => 'New' ), 'invalid_post' ),
	'entry 0'                   => array( 0, 'tr', array( 'title' => 'New' ), 'invalid_post' ),
	'an untranslated type'      => array( $state['image'], 'tr', array( 'title' => 'New' ), 'invalid_post_type' ),
	'no field'                  => array( $entry, 'tr', array(), array() ),
);
$got   = run( 'translate', array( 'user' => $admin, 'calls' => array_values( $calls ) ) );

foreach ( array_keys( $calls ) as $index => $name ) {
	check( $name . ': ' . json_encode( $calls[ $name ][3] ) . ', nothing written, no action', $calls[ $name ][3] === $got[ $index ]['result'] && array() === $got[ $index ]['fired'] && $got[ $index ]['before'] === $got[ $index ]['after'], $got[ $index ] );
}

// A field WordPress does not store, beside one it does. The second call takes the title away again.
$calls = array( array( $entry, 'de', array( 'title' => 'Halb', 'content' => 'Nie gespeichert' ) ), array( $entry, 'de', array( 'title' => '' ) ) );

list( $half, $undo ) = run( 'translate', array( 'user' => $admin, 'refuse' => '_multilang_content_de', 'calls' => $calls ) );

check( 'a field that was not stored: "not_saved", and the error names it', 'not_saved' === $half['result'] && array( 'content' ) === $half['data']['failed'], $half );
check( 'and says what is stored now', array( 'title' => 'Halb', 'content' => '' ) === $half['data']['stored'] && array( 'Halb' ) === values( $half['after'], '_multilang_title_de' ) && array() === values( $half['after'], '_multilang_content_de' ), $half );
check( 'the field that was stored still fires the action', 1 === count( $half['fired'] ) && array( 'title' => 'Halb', 'content' => '' ) === $half['fired'][0][2], $half['fired'] );
check( 'a removal WordPress carries out is no error', array( 'title' => '' ) === $undo['result'] && array() === values( $undo['after'], '_multilang_title_de' ), $undo );

// A removal WordPress does not carry out.
list( $kept ) = run( 'translate', array( 'user' => $admin, 'refuse' => '_multilang_title_tr', 'calls' => array( array( $entry, 'tr', array( 'title' => '' ) ) ) ) );
check( 'a field that was not removed: "not_saved", named, with what is still stored', 'not_saved' === $kept['result'] && array( 'title' ) === $kept['data']['failed'] && array( 'title' => $typed['title'] ) === $kept['data']['stored'] && $kept['before'] === $kept['after'], $kept );

// A slug WordPress does not store moves no old address. The entry lives at rihtim, and liman-yazisi redirects there.
list( $back ) = run( 'translate', array( 'user' => $admin, 'refuse' => '_multilang_slug_tr', 'calls' => array( array( $entry, 'tr', array( 'slug' => 'liman-yazisi' ) ) ) ) );
check( 'a slug that was not stored: "not_saved", and the entry keeps the slug it had', 'not_saved' === $back['result'] && array( 'slug' ) === $back['data']['failed'] && array( 'slug' => 'rihtim' ) === $back['data']['stored'], $back );
check( 'and its old addresses stay as they were', $back['before'] === $back['after'] && array( 'liman-yazisi' ) === values( $back['after'], '_multilang_old_slug_tr' ), $back );
$got = run( 'page', array( 'uri' => '/tr/liman-yazisi/', 'entry' => $entry ) );
check( 'so the old address still redirects', '/tr/rihtim/' === substr( (string) $got['redirect'], -11 ), $got );

// Stored, the same change takes the old address back and keeps the one it left. The second call puts the slug back.
list( $back, $again ) = run( 'translate', array( 'user' => $admin, 'calls' => array( array( $entry, 'tr', array( 'slug' => 'liman-yazisi' ) ), array( $entry, 'tr', array( 'slug' => 'rihtim' ) ) ) ) );
check( 'an old address taken back is the entry\'s own again, and the one it left is kept', array( 'slug' => 'liman-yazisi' ) === $back['result'] && array( 'rihtim' ) === values( $back['after'], '_multilang_old_slug_tr' ), $back );
check( 'and so the other way round', array( 'slug' => 'rihtim' ) === $again['result'] && array( 'liman-yazisi' ) === values( $again['after'], '_multilang_old_slug_tr' ), $again );

// The address a translation leaves is held before its slug moves. Another entry, saved in that moment, asks for it. The second call puts the slug back.
$calls = array( array( $entry, 'tr', array( 'slug' => 'iskele' ) ), array( $entry, 'tr', array( 'slug' => 'rihtim' ) ) );

list( $moved, $again ) = run( 'translate', array( 'user' => $admin, 'meanwhile' => array( $state['other'], 'tr', array( 'slug' => 'rihtim' ) ), 'calls' => $calls ) );

check( 'an entry saved the moment a slug moves does not get the address it left', array( 'slug' => 'rihtim-2' ) === $moved['meanwhile'], $moved );
check( 'which stays the old address of the entry that left it', array( 'slug' => 'iskele' ) === $moved['result'] && array( 'liman-yazisi', 'rihtim' ) === values( $moved['after'], '_multilang_old_slug_tr' ), $moved );
check( 'and is that entry\'s own again when it moves back', array( 'slug' => 'rihtim' ) === $again['result'] && array( 'liman-yazisi', 'iskele' ) === values( $again['after'], '_multilang_old_slug_tr' ), $again );

// An address that cannot be held is not left: moved anyway, it would redirect nowhere and another entry could take it.
list( $stuck ) = run( 'translate', array( 'user' => $admin, 'refuse' => '_multilang_old_slug_tr', 'calls' => array( array( $entry, 'tr', array( 'slug' => 'mendirek' ) ) ) ) );
check( 'a slug whose old address was not held: "not_saved", and the entry keeps the slug it had', 'not_saved' === $stuck['result'] && array( 'slug' ) === $stuck['data']['failed'] && array( 'slug' => 'rihtim' ) === $stuck['data']['stored'], $stuck );
check( 'and nothing is written, no action', $stuck['before'] === $stuck['after'] && array() === $stuck['fired'], $stuck );

// 4. The editor's form goes through the gate, each language behind its own nonce.
$box = array( 'multilang_title_de' => $raw['title'], 'multilang_content_de' => $raw['content'], 'multilang_excerpt_de' => $raw['excerpt'], 'multilang_slug_de' => $raw['slug'], 'multilang_title_tr' => 'Unsigned' );
$got = run( 'meta_box', array( 'user' => $admin, 'entry' => $entry, 'fields' => $box, 'nonces' => array( 'de' ) ) );

foreach ( $typed as $field => $value ) {
	check( 'the editor stores the ' . $field . ' as typed', array( $value ) === values( $got['rows'], '_multilang_' . $field . '_de' ), $got );
}
check( 'and leaves a language without its nonce alone', array( $typed['title'] ) === values( $got['rows'], '_multilang_title_tr' ), $got );
check( 'and fires the action once', 1 === $got['fired'], $got );

// 5. The functions, and the filter on the addresses.
$got  = run( 'page', array( 'uri' => '/tr/rihtim/', 'entry' => $entry ) );
$home = $got['home'];
$own  = array( 'en' => $home . '/services-entry/', 'tr' => $home . '/tr/rihtim/', 'de' => $home . '/de/liman-yazisi/' );

check( 'multilify_get_languages()', array( 'code' => 'en', 'name' => 'English', 'flag' => 'EN', 'default' => true ) === $got['languages'][0] && array( 'code' => 'tr', 'name' => 'Turkce', 'flag' => 'TR', 'default' => false ) === $got['languages'][1] && 3 === count( $got['languages'] ), $got['languages'] );
check( 'multilify_get_current_language()', 'tr' === $got['current'], $got );
check( 'multilify_get_translation(), current, named and missing', $typed['title'] === $got['title'] && $typed['title'] === $got['title de'] && '' === $got['none'], $got );
check( 'multilify_get_language_url(), the entry and the page served', $own['tr'] === $got['entry'] && $own['tr'] === $got['here'], $got );
check( 'the switcher and the hreflang tags link the same', array_values( $own ) === $got['switcher'] && $own + array( 'x-default' => $own['en'] ) === $got['hreflang'], $got );

$got = run( 'page', array( 'uri' => '/tr/', 'entry' => $entry ) );
check( 'multilify_get_language_url() of the home served', $home . '/tr/' === $got['here'], $got );
$got = run( 'page', array( 'uri' => '/tr/category/uncategorized/', 'entry' => $entry ) );
check( 'multilify_get_language_url() of an archive is what the switcher links', $got['here'] === $got['switcher'][1] && false !== strpos( $got['here'], '/tr/category/' ), $got );

$got = run( 'page', array( 'uri' => '/tr/rihtim/', 'entry' => $entry, 'filter' => 'host' ) );
$to  = array( 'en' => "https://en.example.com/$entry/", 'tr' => "https://tr.example.com/$entry/", 'de' => "https://de.example.com/$entry/" );
check( 'a filtered address reaches the switcher', '' === $got['redirect'] && array_values( $to ) === $got['switcher'], $got );
check( 'and the hreflang tags', $to + array( 'x-default' => $to['en'] ) === $got['hreflang'], $got );
check( 'and the function', $to['tr'] === $got['entry'] && $to['tr'] === $got['here'], $got );

foreach ( array( 'host', 'query', 'root', 'root query', 'root path' ) as $filter ) {
	$got = run( 'page', array( 'uri' => '/tr/rihtim/', 'entry' => $entry, 'filter' => $filter ) );
	check( 'filter ' . $filter . ': the entry answers without a redirect', '' === $got['redirect'] && $entry === $got['id'], $got );
	$got = run( 'page', array( 'uri' => '/tr/liman-yazisi/', 'entry' => $entry, 'filter' => $filter ) );
	check( 'filter ' . $filter . ': an old address still redirects', $own['tr'] === $got['redirect'], $got );
	$got = run( 'page', array( 'uri' => '/tr/services-entry/', 'entry' => $entry, 'filter' => $filter ) );
	check( 'filter ' . $filter . ': the entry\'s own name still redirects', $own['tr'] === $got['redirect'], $got );
	$got = run( 'page', array( 'uri' => '/tr/', 'entry' => $entry, 'filter' => $filter, 'front' => $state['page'] ) );
	check( 'filter ' . $filter . ': a static front page answers without a redirect', '' === $got['redirect'] && $state['page'] === $got['id'], $got );
	$got = run( 'page', array( 'uri' => '/', 'entry' => $entry, 'filter' => $filter, 'accept' => 'tr' ) );
	check( 'filter ' . $filter . ': a first visitor lands on the language home', ( 'query' === $filter ? $home . '/tr?from=tr' : $home . '/tr/' ) === $got['redirect'], $got );
}

// A callback that returns nothing, or something that is no address.
foreach ( array( 'nothing', 'blank', 'list', 'script' ) as $filter ) {
	$got = run( 'page', array( 'uri' => '/tr/rihtim/', 'entry' => $entry, 'filter' => $filter ) );
	check( 'filter ' . $filter . ': the switcher and the function keep the plugin\'s own addresses', '' === $got['redirect'] && array_values( $own ) === $got['switcher'] && $own['tr'] === $got['entry'], $got );
	$got = run( 'page', array( 'uri' => '/', 'entry' => $entry, 'filter' => $filter, 'accept' => 'tr' ) );
	check( 'filter ' . $filter . ': a first visitor lands on the language home', $home . '/tr/' === $got['redirect'], $got );
}

$got = run( 'page', array( 'uri' => '/de/services-other/2/', 'entry' => $state['other'], 'filter' => 'query' ) );
check( 'a filtered canonical keeps the page number before its query', $home . '/services-other/2/?from=en' === $got['canonical'], $got );

// A query goes before a fragment, whichever side brings which. Each case: address, tail, result.
$got = run( 'page', array( 'uri' => '/', 'query' => 'utm_source=x', 'entry' => $entry, 'filter' => 'fragment', 'accept' => 'tr' ) );
check( 'a first visitor\'s query goes before the fragment of a filtered address', $home . '/tr/?utm_source=x#start' === $got['redirect'], $got );

$pairs = array(
	array( 'https://example.com/de/', '?a=1', 'https://example.com/de/?a=1' ),
	array( 'https://example.com/de/?b=2', '?a=1', 'https://example.com/de/?b=2&a=1' ),
	array( 'https://example.com/de/#start', '?a=1', 'https://example.com/de/?a=1#start' ),
	array( 'https://example.com/de/?b=2#start', '?a=1', 'https://example.com/de/?b=2&a=1#start' ),
	array( 'https://example.com/de/#/route?x=1', '?a=1', 'https://example.com/de/?a=1#/route?x=1' ),
	array( 'https://example.com/de', 'page/2/', 'https://example.com/de/page/2/' ),
	array( 'https://example.com/de/?b=2#start', 'page/2/', 'https://example.com/de/page/2/?b=2#start' ),
	array( 'https://example.com/entry/?b=2', '2/?a=1', 'https://example.com/entry/2/?b=2&a=1' ),
	array( 'https://example.com/entry/#start', 'comment-page-2/#comments', 'https://example.com/entry/comment-page-2/#comments' ),
	array( 'https://example.com/entry/#start', '#comments', 'https://example.com/entry/#comments' ),
	array( 'https://example.com/entry/', '&cpage=2', 'https://example.com/entry/?cpage=2' ),
	array( '/de/hafen', '2/', '/de/hafen/2/' ),
	array( 'https://example.com/de/', '', 'https://example.com/de/' ),
);
$got   = run( 'append', array( 'pairs' => $pairs ) );

foreach ( $pairs as $index => $pair ) {
	check( 'append ' . json_encode( $pair[1] ) . ' to ' . $pair[0], $pair[2] === $got[ $index ], $got[ $index ] );
}

// What an SEO plugin's canonical of the home becomes, under a filter that moves every address to another host.
$got = run( 'page', array( 'uri' => '/tr/', 'entry' => $entry, 'filter' => 'host' ) );
check( 'bridge: the home of a language keeps the plugin\'s address', $home . '/tr/' === $got['bridge'], $got['bridge'] );
$got = run( 'page', array( 'uri' => '/tr/', 'entry' => $entry, 'filter' => 'host', 'front' => $state['page'] ) );
check( 'bridge: a front page nobody translated points at the filtered default home, as the entry it is', 'https://en.example.com/' . $state['page'] . '/' === $got['bridge'], $got['bridge'] );
run( 'translate', array( 'user' => $admin, 'calls' => array( array( $state['page'], 'tr', array( 'title' => 'Ana sayfa' ) ) ) ) );
$got = run( 'page', array( 'uri' => '/tr/', 'entry' => $entry, 'filter' => 'host', 'front' => $state['page'] ) );
check( 'bridge: a translated front page keeps the plugin\'s address', $home . '/tr/' === $got['bridge'], $got['bridge'] );
run( 'translate', array( 'user' => $admin, 'calls' => array( array( $state['page'], 'tr', array( 'title' => '' ) ) ) ) );

exit( $failed ? 1 : 0 );
