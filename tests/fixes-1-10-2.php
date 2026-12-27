<?php
/**
 * Checks the three fixes of 1.10.2 against a throwaway WordPress.
 *
 * Usage: php tests/fixes-1-10-2.php <path-to-wordpress>
 *
 * Every step that depends on a fresh request runs in a process of its own: the
 * script calls itself with a step name and reads one line of JSON back.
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
	$_SERVER['HTTP_HOST']      = '127.0.0.1:8765';
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['QUERY_STRING']   = '';
	$_SERVER['PHP_SELF']       = '/index.php';
	$_SERVER['REQUEST_URI']    = isset( $args['uri'] ) ? $args['uri'] : '/';

	$on_init = array();

	if ( isset( $args['places'] ) ) {
		$on_init[10][] = array(
			'accepted_args' => 0,
			'function'      => function () use ( $args ) {
				add_rewrite_endpoint( 'orders', $args['places'] );
			},
		);
	}

	if ( isset( $args['late'] ) ) {
		// A script that stores the list on init, after the plugin built this request's rules.
		$on_init[20][] = array(
			'accepted_args' => 0,
			'function'      => function () use ( $args ) {
				update_option( 'multilify_languages', $args['late'] );
			},
		);
	}

	if ( isset( $args['theme'] ) ) {
		// A theme's rules that carry the language, one registered before the plugin's own and one after.
		foreach ( array( 5 => 'early', 20 => 'late' ) as $priority => $name ) {
			$on_init[ $priority ][] = array(
				'accepted_args' => 0,
				'function'      => function () use ( $name ) {
					add_rewrite_rule( '^theme-' . $name . '/?$', 'index.php?page_id=1&lang=tr', 'top' );
				},
			);
		}
	}

	if ( $on_init ) {
		// WordPress turns hooks set before it loads into real ones.
		$GLOBALS['wp_filter'] = array( 'init' => $on_init );
	}

	require $wp_path . '/wp-load.php';

	echo "\n" . json_encode( call_user_func( 'step_' . $step, $args ) ) . "\n";
	exit( 0 );
}

/**
 * Whether a flush of the rewrite rules is waiting.
 *
 * @return bool
 */
function flush_waiting() {
	return (bool) get_option( 'multilify_flush_rewrite_rules' );
}

/**
 * Create the page and the author the steps work on.
 *
 * @return array State to put back and the IDs created.
 */
function step_setup() {
	$page = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'publish',
			'post_title'  => 'Fixes page',
			'post_name'   => 'fixes-page',
		)
	);
	update_post_meta( $page, '_multilang_slug_tr', 'duzeltme-sayfasi' );

	$author = wp_insert_user(
		array(
			'user_login' => 'fixes_author_' . wp_rand(),
			'user_pass'  => wp_generate_password(),
			'role'       => 'author',
		)
	);

	return array(
		'languages' => get_option( 'multilify_languages' ),
		'default'   => get_option( 'multilify_default_language' ),
		'page'      => $page,
		'author'    => $author,
		'admin'     => (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0],
	);
}

/**
 * Put the site back as it was.
 *
 * @param array $args State from step_setup().
 * @return bool
 */
function step_restore( $args ) {
	require_once ABSPATH . 'wp-admin/includes/user.php';

	update_option( 'multilify_default_language', $args['default'] );
	update_option( 'multilify_languages', $args['languages'] );
	wp_delete_post( $args['page'], true );
	wp_delete_user( $args['author'] );
	// Also drops the rules of the endpoint, which this process never registered.
	Multilify::get_instance()->request_rewrite_flush();

	// Read back: update_option() answers false for a value that was already there.
	return get_option( 'multilify_default_language' ) === $args['default']
		&& get_option( 'multilify_languages' ) === $args['languages']
		&& null === get_post( $args['page'] )
		&& false === get_userdata( $args['author'] );
}

/**
 * Add Italian the way a script does.
 *
 * @param array $args State from step_setup().
 * @return array
 */
function step_add( $args ) {
	$before      = flush_waiting();
	$languages   = $args['languages'];
	$languages[] = array(
		'code' => 'it',
		'name' => 'Italiano',
		'flag' => '',
	);
	update_option( 'multilify_languages', $languages );

	return array( $before, flush_waiting() );
}

/**
 * An ordinary front-end request.
 *
 * @return bool Whether a flush is still waiting after it.
 */
function step_request() {
	return flush_waiting();
}

/**
 * Count the stored rules of a language's addresses.
 *
 * @param array $args The language's code, Italian without one.
 * @return int
 */
function step_rules( $args ) {
	$code = isset( $args['code'] ) ? $args['code'] : 'it';

	return count( preg_grep( '#^\^?' . $code . '/#', array_keys( (array) get_option( 'rewrite_rules' ) ) ) );
}

/**
 * Where the stored rules hold a theme's two rules and the rules of a language.
 *
 * @param array $args The language's code.
 * @return array The place of each of the theme's rules, and of the language's first and last.
 */
function step_order( $args ) {
	$keys = array_keys( (array) get_option( 'rewrite_rules' ) );
	$own  = array_keys( preg_grep( '#^\^?' . $args['code'] . '/#', $keys ) );

	return array(
		'early' => array_search( '^theme-early/?$', $keys, true ),
		'first' => $own ? min( $own ) : false,
		'last'  => $own ? max( $own ) : false,
		'late'  => array_search( '^theme-late/?$', $keys, true ),
	);
}

/**
 * Which of the given patterns the stored rules hold.
 *
 * @param array $args The patterns.
 * @return array
 */
function step_stored( $args ) {
	return array_values( array_intersect( $args['patterns'], array_keys( (array) get_option( 'rewrite_rules' ) ) ) );
}

/**
 * What a request does with a flush that another request has dealt with since.
 *
 * A request reads its options when it starts. The flag and the list are
 * written here past that copy, straight to the table, the way another
 * request's write lands.
 *
 * @return array Whether each case flushed, and what the table holds after it.
 */
function step_overtaken() {
	global $wpdb;

	$plugin  = Multilify::get_instance();
	$flushes = 0;
	$during  = null;
	$between = null;
	$stored  = function ( $name = 'multilify_flush_rewrite_rules' ) use ( $wpdb ) {
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	};
	$another = function ( $value, $name = 'multilify_flush_rewrite_rules' ) use ( $wpdb ) {
		$wpdb->update( $wpdb->options, array( 'option_value' => $value ), array( 'option_name' => $name ) );
	};

	// WordPress passes the rules through this filter each time it builds them.
	add_filter(
		'rewrite_rules_array',
		function ( $rules ) use ( &$flushes, &$during ) {
			++$flushes;

			if ( $during ) {
				$during();
			}

			return $rules;
		}
	);

	// The request looks at the table twice before it flushes, for the ask
	// and then for the list, which it reads as a new request would: with
	// every option that loads by itself. Every query passes this filter
	// before it runs.
	add_filter(
		'query',
		function ( $query ) use ( &$between ) {
			if ( $between && 1 === preg_match( '/^SELECT option_name, option_value FROM \S+ WHERE autoload/', $query ) ) {
				$run     = $between;
				$between = null;
				$run();
			}

			return $query;
		}
	);

	$case = function ( $before, $while = null, $amid = null ) use ( $plugin, $stored, &$flushes, &$during, &$between ) {
		$plugin->request_rewrite_flush();

		if ( $before ) {
			$before();
		}

		$flushes = 0;
		$during  = $while;
		$between = $amid;
		$plugin->maybe_flush_rewrite_rules();
		$during  = null;
		$between = null;

		return array( $flushes > 0, $stored() );
	};

	$got = array(
		'flushed since' => $case(
			function () use ( $another ) {
				$another( '0' );
			}
		),
		'asked since'   => $case(
			function () use ( $another ) {
				$another( 'newer' );
			}
		),
		'asked during'  => $case(
			null,
			function () use ( $another ) {
				$another( 'newer' );
			}
		),
	);

	// The other request stored a list, flushed rules of its own and took its
	// own ask, all while this one was writing: these rules land on top.
	$list  = $stored( 'multilify_languages' );
	$newer = maybe_serialize(
		array_merge(
			(array) maybe_unserialize( $list ),
			array(
				array(
					'code' => 'nl',
					'name' => 'Nederlands',
					'flag' => '',
				),
			)
		)
	);

	$got['list during'] = $case(
		null,
		function () use ( $another, $newer ) {
			$another( $newer, 'multilify_languages' );
			$another( '0' );
		}
	);

	$another( $list, 'multilify_languages' );

	// The same, done between this request's two looks at the table: the list
	// it finds there is the newer one already, and nothing is waiting.
	$got['list between'] = $case(
		null,
		null,
		function () use ( $another, $newer ) {
			$another( $newer, 'multilify_languages' );
			$another( '0' );
		}
	);

	$another( $list, 'multilify_languages' );

	// A newer list stored after this request built its rules, with this
	// request's own ask the newest there is: the first request after an
	// update asks once its rules are built.
	$got['list before'] = $case(
		function () use ( $another, $newer ) {
			$another( $newer, 'multilify_languages' );
		}
	);

	$another( $list, 'multilify_languages' );

	$got['its own'] = $case( null );

	return $got;
}

/**
 * Change the list in ways that do and do not concern the rules.
 *
 * @return array Whether each change asked for a flush, and the PHP notices raised.
 */
function step_changes() {
	$languages = get_option( 'multilify_languages' );
	$notices   = array();
	$asked     = array();
	$renamed   = $languages;

	$renamed[0]['name'] = 'Renamed';
	$renamed[0]['flag'] = 'x';

	set_error_handler(
		function ( $level, $message ) use ( &$notices ) {
			$notices[] = $message;
			return true;
		}
	);

	$write = function ( $value ) {
		update_option( 'multilify_flush_rewrite_rules', 0 );
		update_option( 'multilify_languages', $value );
		return flush_waiting();
	};

	$asked['rename']  = $write( $renamed );
	$asked['reorder'] = $write( array_reverse( $renamed ) );
	$asked['string']  = $write( 'broken' );
	$asked['scalars'] = $write( array( 'en', 5, null ) );
	$asked['no code'] = $write( array( array( 'name' => 'x' ) ) );

	delete_option( 'multilify_languages' );
	$asked['new option'] = $write( $languages );

	delete_option( 'multilify_languages' );
	update_option( 'multilify_flush_rewrite_rules', 0 );
	Multilify::get_instance()->get_languages();
	$asked['starter language'] = flush_waiting();

	$write( $languages );
	// The list ends as it began, so nothing is left to flush.
	update_option( 'multilify_flush_rewrite_rules', 0 );
	restore_error_handler();

	return array(
		'asked'   => $asked,
		'notices' => $notices,
	);
}

/**
 * Route one address with the endpoint registered.
 *
 * @return array CPU seconds of parse_request, the entry found, the endpoint's value and whether it is a 404.
 */
function step_route() {
	global $wp, $wp_rewrite;

	$wp_rewrite->flush_rules( false );

	// CPU time, because a busy machine says nothing about the code.
	$start = getrusage();
	$wp->parse_request();
	$end = getrusage();

	$wp->query_posts();
	$wp->handle_404();

	return array(
		'cpu'    => $end['ru_utime.tv_sec'] - $start['ru_utime.tv_sec'] + ( $end['ru_utime.tv_usec'] - $start['ru_utime.tv_usec'] ) / 1e6,
		'id'     => is_404() ? 0 : get_queried_object_id(),
		'orders' => isset( $wp->query_vars['orders'] ) ? $wp->query_vars['orders'] : null,
		'404'    => is_404(),
	);
}

/**
 * Save the same block as an entry's content and as its translation.
 *
 * @param array $args User to save as.
 * @return array What was sent and what was stored.
 */
function step_save( $args ) {
	wp_set_current_user( $args['user'] );

	$content = '<!-- wp:paragraph {"className":"kept","style":{"css":"position:fixed"}} -->' . "\n" .
		'<p class="kept">C:\temp "quoted"</p>' . "\n" . '<!-- /wp:paragraph -->';
	$post    = wp_insert_post(
		array(
			'post_title'  => 'Fixes save',
			'post_status' => 'draft',
			'post_author' => $args['user'],
		)
	);

	$_POST = array(
		'post_ID'              => $post,
		'multilify_nonce_tr'   => wp_create_nonce( 'multilify_save_tr' ),
		'multilang_content_tr' => wp_slash( $content ),
	);
	wp_update_post(
		array(
			'ID'           => $post,
			'post_content' => wp_slash( $content ),
		)
	);

	$result = array(
		'sent'        => $content,
		'post'        => get_post( $post )->post_content,
		'translation' => get_post_meta( $post, '_multilang_content_tr', true ),
		'core strips' => function_exists( 'wp_strip_custom_css_from_blocks' ),
	);
	wp_delete_post( $post, true );

	return $result;
}

/**
 * Restore a revision that holds one translation, on an entry that has got a second since.
 *
 * @param array $args User who restores, and whether that user is kept from block CSS.
 * @return array The text both translations held, and what each holds after the restore.
 */
function step_revision( $args ) {
	$plugin = Multilify::get_instance();
	$codes  = array_values( array_diff( wp_list_pluck( $plugin->get_languages(), 'code' ), array( $plugin->get_default_language() ) ) );
	$text   = '<!-- wp:paragraph {"style":{"css":"position:fixed"}} -->' . "\n" .
		'<p>Kept</p><iframe src="https://example.com/"></iframe>' . "\n" . '<!-- /wp:paragraph -->';
	$post   = wp_insert_post(
		array(
			'post_title'   => 'Fixes revision',
			'post_content' => 'Original',
			'post_status'  => 'publish',
			'post_author'  => $args['user'],
		)
	);

	// As an administrator stored them, the second after the revision was taken.
	// The first is rewritten since, so only a restore that copies the
	// revision's own text back can end with it.
	update_post_meta( $post, '_multilang_content_' . $codes[0], wp_slash( $text ) );
	$revision = _wp_put_post_revision( $post );
	update_post_meta( $post, '_multilang_content_' . $codes[0], 'Rewritten since' );
	update_post_meta( $post, '_multilang_content_' . $codes[1], wp_slash( $text ) );

	if ( ! empty( $args['no css'] ) ) {
		add_filter(
			'map_meta_cap',
			function ( $caps, $cap ) {
				return 'edit_css' === $cap ? array( 'do_not_allow' ) : $caps;
			},
			10,
			2
		);
	}

	wp_set_current_user( $args['user'] );
	wp_restore_post_revision( $revision );

	$result = array(
		'supported'   => function_exists( 'wp_post_revision_meta_keys' ),
		'core strips' => function_exists( 'wp_strip_custom_css_from_blocks' ),
		'text'        => $text,
		'restored'    => get_post_meta( $post, '_multilang_content_' . $codes[0], true ),
		'untouched'   => get_post_meta( $post, '_multilang_content_' . $codes[1], true ),
	);
	wp_delete_post( $post, true );

	return $result;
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
	echo $passed ? 'ok ' . $what . "\n" : 'FAIL ' . $what . ': ' . substr( json_encode( $got ), 0, 300 ) . "\n";
}

$failed = false;
$state  = run( 'setup' );

if ( ! $state ) {
	exit( 1 );
}

$restored = false;
$restore  = function () use ( $state, &$restored ) {
	if ( $restored ) {
		return;
	}

	$restored = true;
	$got      = run( 'restore', $state );
	check( 'the site is put back as it was', true === $got, $got );
	// The request that rebuilds the rules of the original list.
	run( 'request' );
};

// A run that dies on the way still puts the site back.
register_shutdown_function( $restore );

// 1. A language list written outside the settings screen.
$got = run( 'add', $state );
check( 'a language added with update_option() asks for a flush', array( false, true ) === $got, $got );
$got = run( 'request' );
check( 'the next request flushes once', false === $got, $got );
$got = run( 'rules' );
check( 'the stored rules hold the new language', $got > 0, $got );

// The same list written on init, after the plugin built the rules of that
// request: its own flush wrote the rules of the list before, and took the
// flag. The flush now waits for the next request, which builds the rules of
// the new list on init, in their turn among the rules of everyone else.
$late = array_merge(
	$state['languages'],
	array(
		array(
			'code' => 'it',
			'name' => 'Italiano',
			'flag' => '',
		),
		array(
			'code' => 'pt',
			'name' => 'Português',
			'flag' => '',
		),
	)
);
$got  = run( 'request', array( 'late' => $late ) );
check( 'a list stored on init, after the rules were built, leaves the flush waiting', true === $got, $got );
// Every step loads WordPress, so the one after it is that next request.
$got = run( 'request' );
check( 'the next request flushes', false === $got, $got );
$got = run( 'rules', array( 'code' => 'pt' ) );
check( 'and the stored rules hold its new language', $got > 0, $got );

// Building the rules takes out the plugin's own and nobody else's. Every rule
// with lang= in its query went, and a flush then stored the rules without a
// theme's that was registered before the plugin's.
$theme = array( '^theme-early/?$', '^theme-late/?$' );
$got   = run(
	'request',
	array(
		'late'  => array_slice( $late, 0, -1 ),
		'theme' => true,
	)
);
check( 'a list stored beside a theme\'s rules leaves the flush waiting', true === $got, $got );
$got = run( 'request', array( 'theme' => true ) );
check( 'and the next request flushes', false === $got, $got );
$got = run( 'stored', array( 'patterns' => $theme ) );
check( 'the flush keeps a theme\'s rules that carry lang=', $theme === $got, $got );
$got = run( 'rules', array( 'code' => 'pt' ) );
check( 'and drops the rules of the language taken off the list', 0 === $got, $got );
$got = run( 'rules' );
check( 'and keeps the rules of the one still on it', $got > 0, $got );
// The first rule that matches decides a request, so the plugin's rules stand
// in their turn: after a rule registered before them, ahead of one registered after.
$got = run( 'order', array( 'code' => 'it' ) );
check( 'and leaves the plugin\'s rules between the theme\'s two', is_int( $got['early'] ) && is_int( $got['first'] ) && is_int( $got['late'] ) && $got['early'] < $got['first'] && $got['last'] < $got['late'], $got );

$got = run( 'changes' );
foreach ( array(
	'rename'           => false,
	'reorder'          => true,
	'string'           => true,
	'scalars'          => false,
	'no code'          => false,
	'new option'       => true,
	'starter language' => true,
) as $change => $expected ) {
	check( 'language list, ' . $change . ': ' . ( $expected ? 'flush' : 'no flush' ), $expected === $got['asked'][ $change ], $got['asked'][ $change ] );
}
check( 'a malformed list raises no notice', array() === $got['notices'], $got['notices'] );

// Two requests can be on their way at once. One that read the flag at its
// start, and whose flush another request has dealt with since, wrote its own
// rules over the newer ones and cleared an ask it had never seen.
$got = run( 'overtaken' );
check( 'a flush another request has made since is not made again', array( false, '0' ) === $got['flushed since'], $got['flushed since'] );
check( 'a flush asked for again since is left to a later request', array( false, 'newer' ) === $got['asked since'], $got['asked since'] );
check( 'a flush asked for again during the flush stays asked for', array( true, 'newer' ) === $got['asked during'], $got['asked during'] );
check( 'a list another request stored and flushed during the flush is asked for again', true === $got['list during'][0] && 1 === preg_match( '/^[0-9a-f-]{36}$/', (string) $got['list during'][1] ), $got['list during'] );
check( 'a list another request stored and flushed between this request\'s two reads is not flushed over', array( false, '0' ) === $got['list between'], $got['list between'] );
check( 'a newer list stored after this request built its rules is not flushed over, though its own ask is the newest', false === $got['list before'][0] && 1 === preg_match( '/^[0-9a-f-]{36}$/', (string) $got['list before'][1] ), $got['list before'] );
check( 'a flush nobody else has touched is made and cleared', array( true, '0' ) === $got['its own'], $got['its own'] );

// 2. A long path. 4096 is EP_PAGES, 64 is EP_ROOT: WordPress is not loaded here.
$long = str_repeat( 'orders/', 1150 );
foreach ( array( '/tr/', '/' ) as $prefix ) {
	$got = run( 'route', array( 'uri' => $prefix . $long, 'places' => 4096 ) );
	check( sprintf( '%sorders/ x 1150, pages endpoint: %.3f s of CPU, under 1', $prefix, $got['cpu'] ), $got['cpu'] < 1.0, $got['cpu'] );
	check( $prefix . 'orders/ x 1150, pages endpoint: 404', true === $got['404'], $got );
}
$got = run( 'route', array( 'uri' => '/tr/' . $long, 'places' => 4096 | 64 ) );
check( sprintf( '/tr/orders/ x 1150, root and pages endpoint: %.3f s of CPU, under 1', $got['cpu'] ), $got['cpu'] < 1.0, $got['cpu'] );
check( '/tr/orders/ x 1150, root and pages endpoint: the rest is the value', rtrim( substr( $long, 7 ), '/' ) === $got['orders'], $got );

$deep = rtrim( str_repeat( 'a/', 30 ), '/' );
foreach ( array(
	'/tr/duzeltme-sayfasi/orders/'                => '',
	'/fixes-page/orders/'                         => '',
	'/tr/duzeltme-sayfasi/orders/' . $deep . '/' => $deep,
	'/fixes-page/orders/' . $deep . '/'          => $deep,
) as $uri => $value ) {
	$got = run( 'route', array( 'uri' => $uri, 'places' => 4096 | 64 ) );
	check( $uri . ' is the page with its endpoint', $state['page'] === $got['id'] && $value === $got['orders'], $got );
}

// 3. Custom CSS in a translated block.
$got = run( 'save', array( 'user' => $state['author'] ) );
check( 'an author\'s translation is stored as the same author\'s post', '' !== $got['post'] && $got['post'] === $got['translation'], $got );
check( 'and without the custom CSS', ! $got['core strips'] || false === strpos( $got['translation'], 'position:fixed' ), $got['translation'] );
$got = run( 'save', array( 'user' => $state['admin'] ) );
check( 'an administrator\'s translation is stored as typed', $got['sent'] === $got['translation'], $got );

// A restore filters what it brought back, for a user who could not have saved
// it, and leaves a translation the revision does not hold as it was written.
$got = run( 'revision', array( 'user' => $state['author'] ) );

if ( $got && $got['supported'] ) {
	check( 'a revision restored by an author has its translation filtered', false !== strpos( $got['restored'], 'Kept' ) && false === strpos( $got['restored'], '<iframe' ) && ( ! $got['core strips'] || false === strpos( $got['restored'], 'position:fixed' ) ), $got['restored'] );
	check( 'and a translation that revision does not hold stays as it was', $got['text'] === $got['untouched'], $got['untouched'] );

	$got = run(
		'revision',
		array(
			'user'   => $state['admin'],
			'no css' => true,
		)
	);
	check( 'restored by a user trusted with markup and not with CSS, it keeps the markup and loses the CSS', false !== strpos( $got['restored'], '<iframe' ) && ( ! $got['core strips'] || false === strpos( $got['restored'], 'position:fixed' ) ), $got['restored'] );
	check( 'and the translation that revision does not hold stays as it was', $got['text'] === $got['untouched'], $got['untouched'] );
} elseif ( $got ) {
	echo "skip the revision checks: this WordPress keeps no meta in a revision\n";
}

// Before the status is read: a restore that fails has to fail the run, and a
// shutdown function runs after exit() has taken the status.
$restore();

exit( $failed ? 1 : 0 );
