<?php
/**
 * Checks the plugin's abilities against a throwaway WordPress.
 *
 * Usage: php tests/abilities.php <path-to-wordpress>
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

if ( ! file_exists( $wp_path . '/wp-includes/abilities-api.php' ) ) {
	echo "Skipped: this WordPress has no Abilities API, which came with 6.9.\n";
	exit( 0 );
}

$step    = isset( $argv[2] ) ? $argv[2] : '';
$args    = isset( $argv[3] ) ? json_decode( base64_decode( $argv[3] ), true ) : array();
$notices = array();

if ( 'without_api' === $step ) {
	// Before WordPress is loaded, because its functions cannot be taken away again.
	hand_back( step_without_api() );
}

if ( '' !== $step ) {
	define( 'DISABLE_WP_CRON', true );
	define( 'WP_HTTP_BLOCK_EXTERNAL', true );

	$_SERVER['HTTP_HOST']       = '127.0.0.1:8765';
	$_SERVER['REQUEST_METHOD']  = 'GET';
	$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
	$_SERVER['PHP_SELF']        = '/index.php';
	$_SERVER['REQUEST_URI']     = '/';

	require $wp_path . '/wp-load.php';

	// What core has to say about a registration or a schema.
	add_action(
		'doing_it_wrong_run',
		function ( $function_name, $message ) use ( &$notices ) {
			$notices[] = $function_name . ': ' . $message;
		},
		10,
		2
	);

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
 * Load the whole plugin where the functions of the Abilities API do not exist.
 *
 * Stands in for WordPress 5.8 to 6.8 with the few core functions the plugin
 * calls while it loads. A call to any other is a fatal error, which fails the step.
 *
 * @return array Whether the API is there, the class loaded, and every hook added.
 */
function step_without_api() {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['hooks'] = array();

	function add_action( $hook ) {
		$GLOBALS['hooks'][] = $hook;
	}
	function add_filter( $hook ) {
		$GLOBALS['hooks'][] = $hook;
	}
	function add_shortcode() {}
	function register_activation_hook() {}
	function register_deactivation_hook() {}
	function did_action() {
		return 0;
	}
	function plugin_dir_path( $file ) {
		return dirname( $file ) . '/';
	}
	function plugin_dir_url() {
		return 'http://127.0.0.1/';
	}

	require dirname( __DIR__ ) . '/multilify.php';

	return array(
		'api'    => function_exists( 'wp_register_ability' ),
		'loaded' => class_exists( 'Multilify_Abilities', false ) && multilify() instanceof Multilify,
		'hooks'  => $GLOBALS['hooks'],
	);
}

/**
 * Create the entries and the users, and hand back what to put back.
 *
 * @return array
 */
function step_setup() {
	$state = array();

	foreach ( array( 'multilify_languages', 'multilify_default_language' ) as $option ) {
		$state['options'][ $option ] = get_option( $option );
	}

	update_option( 'multilify_default_language', 'en' );
	update_option(
		'multilify_languages',
		array(
			array( 'code' => 'en', 'name' => 'English', 'flag' => 'EN' ),
			array( 'code' => 'tr', 'name' => 'Turkce', 'flag' => 'TR' ),
		)
	);

	$state['admin'] = (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0];

	foreach ( array( 'author', 'subscriber' ) as $role ) {
		$state[ $role ] = wp_insert_user(
			array(
				'user_login' => 'abilities_' . $role . '_' . wp_rand(),
				'user_pass'  => wp_generate_password(),
				'role'       => $role,
			)
		);
	}

	foreach ( array( 'entry' => 'admin', 'other' => 'admin', 'own' => 'author' ) as $name => $owner ) {
		$state[ $name ] = wp_insert_post(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Abilities ' . $name,
				'post_name'    => 'abilities-' . $name,
				'post_content' => 'Text',
				'post_author'  => $state[ $owner ],
			)
		);
	}

	$state['image'] = wp_insert_post( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => 'Abilities image' ) );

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

	foreach ( array( 'entry', 'other', 'own', 'image' ) as $name ) {
		wp_delete_post( $args[ $name ], true );
	}

	wp_delete_user( $args['author'] );
	wp_delete_user( $args['subscriber'] );

	// The default first: a list must never be without its default.
	foreach ( array_reverse( $args['options'] ) as $option => $value ) {
		if ( false === $value ) {
			delete_option( $option );
		} else {
			update_option( $option, $value );
		}
	}

	multilify()->request_rewrite_flush();

	return true;
}

/**
 * An ordinary request, which rebuilds the rewrite rules when asked to.
 *
 * @return bool
 */
function step_request() {
	return true;
}

/**
 * Read how each ability is registered.
 *
 * @param array $args Names.
 * @return array Registration by name, the category, and core's notices.
 */
function step_registered( $args ) {
	global $notices;

	$got = array();

	foreach ( $args['names'] as $name ) {
		$ability      = wp_get_ability( $name );
		$got[ $name ] = $ability ? array(
			'label'       => $ability->get_label(),
			'description' => $ability->get_description(),
			'category'    => $ability->get_category(),
			'input'       => $ability->get_input_schema(),
			'output'      => $ability->get_output_schema(),
			'meta'        => $ability->get_meta(),
			'required'    => method_exists( $ability, 'get_required_capabilities' ) ? $ability->get_required_capabilities() : null,
		) : null;
	}

	$category = wp_get_ability_category( 'multilify' );

	return array(
		'abilities' => $got,
		'category'  => $category ? array( $category->get_label(), $category->get_description() ) : null,
		'notices'   => $notices,
	);
}

/**
 * Every row of the test entries' translations, as stored.
 *
 * @return array
 */
function translation_rows() {
	global $wpdb;

	return $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE %s ORDER BY meta_id", $wpdb->esc_like( '_multilang_' ) . '%' ), ARRAY_N );
}

/**
 * Execute abilities in one process, each as the user it names.
 *
 * @param array $args Calls: name => user, ability and input.
 * @return array For each call: result or error, whether core accepts the result, whether rows changed, how often the save action fired.
 */
function step_execute( $args ) {
	global $notices;

	$got = array();

	foreach ( $args['calls'] as $name => $call ) {
		wp_set_current_user( $call[0] );

		$ability = wp_get_ability( $call[1] );
		$before  = translation_rows();
		$fired   = did_action( 'multilify_translation_saved' );
		$notices = array();
		$result  = $ability->execute( $call[2] );

		$got[ $name ] = array(
			'result'  => is_wp_error( $result ) ? $result->get_error_code() : $result,
			'message' => is_wp_error( $result ) ? $result->get_error_message() : '',
			'valid'   => ! is_wp_error( $result ) && true === rest_validate_value_from_schema( $result, $ability->get_output_schema(), 'output' ),
			'written' => translation_rows() !== $before,
			'fired'   => did_action( 'multilify_translation_saved' ) - $fired,
			'notices' => $notices,
		);
	}

	$got['home'] = home_url();
	$got['rows'] = translation_rows();

	return $got;
}

/**
 * Send requests to the REST API in one process, each as the user it names.
 *
 * @param array $args Calls: name => user, method, route and input.
 * @return array For each call: status, data and whether rows changed.
 */
function step_rest( $args ) {
	global $notices;

	$got = array();

	foreach ( $args['calls'] as $name => $call ) {
		wp_set_current_user( $call[0] );

		$request = new WP_REST_Request( $call[1], '/wp-abilities/v1/abilities/' . $call[2] );

		if ( null !== $call[3] && 'POST' === $call[1] ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( json_encode( array( 'input' => $call[3] ) ) );
		} elseif ( null !== $call[3] ) {
			// Every value arrives as a string, as from an address.
			$request->set_query_params( array( 'input' => array_map( 'strval', $call[3] ) ) );
		}

		$before       = translation_rows();
		$notices      = array();
		$response     = rest_do_request( $request );
		$got[ $name ] = array(
			'status'  => $response->get_status(),
			'data'    => $response->get_data(),
			'written' => translation_rows() !== $before,
			'notices' => $notices,
		);
	}

	return $got;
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
 * Find the parts of a schema that do not say their type or what they are.
 *
 * @param array  $schema Schema of an object.
 * @param string $path   Where it sits.
 * @return array Paths.
 */
function undescribed( $schema, $path = '' ) {
	$found = array();

	foreach ( isset( $schema['properties'] ) ? $schema['properties'] : array() as $name => $property ) {
		if ( empty( $property['type'] ) || empty( $property['description'] ) ) {
			$found[] = $path . $name;
		}

		$found = array_merge( $found, undescribed( isset( $property['items'] ) ? $property['items'] : $property, $path . $name . '.' ) );
	}

	return $found;
}

$failed = false;

// 1. A WordPress without the API.
$got = run( 'without_api' );
check( 'without the API the plugin loads and adds its other hooks', $got && ! $got['api'] && $got['loaded'] && in_array( 'the_content', $got['hooks'], true ), $got );
check( 'and none on the API', $got && array() === preg_grep( '/abilities/', $got['hooks'] ), $got );

$state = run( 'setup' );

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

// The rules of the two languages above.
run( 'request' );

$admin  = $state['admin'];
$author = $state['author'];
$entry  = $state['entry'];
$other  = $state['other'];
$own    = $state['own'];
$list   = 'multilify/list-languages';
$get    = 'multilify/get-translation';
$set    = 'multilify/set-translation';
$status = 'multilify/get-translation-status';

// 2. The registration.
$reads  = array( 'readonly' => true, 'destructive' => false, 'idempotent' => true );
$expect = array(
	$list   => array( $reads, array( 'edit_posts' ), array() ),
	$get    => array( $reads, array(), array( 'post_id', 'language' ) ),
	// Not called idempotent, or REST would take the writer as a DELETE and its input from the address.
	$set    => array( array( 'readonly' => false, 'destructive' => true, 'idempotent' => null ), array(), array( 'post_id', 'language', 'title', 'slug', 'content', 'excerpt' ) ),
	$status => array( $reads, array( 'edit_posts' ), array() ),
);
$got    = run( 'registered', array( 'names' => array_keys( $expect ) ) );

check( 'the category has a label and a description', $got['category'] && '' !== $got['category'][0] && '' !== $got['category'][1], $got['category'] );
check( 'core has no complaint about the registration', array() === $got['notices'], $got['notices'] );

foreach ( $expect as $name => $case ) {
	$one = $got['abilities'][ $name ];

	check( $name . ' is registered in its category', $one && 'multilify' === $one['category'] && '' !== $one['label'] && '' !== $one['description'], $one );
	check( $name . ': annotations', $case[0] === $one['meta']['annotations'], $one['meta'] );
	check( $name . ': public and in REST', true === $one['meta']['public'] && true === $one['meta']['show_in_rest'], $one['meta'] );
	check( $name . ': required capabilities', null === $one['required'] || $case[1] === $one['required'], $one['required'] );
	check( $name . ': the input it takes, and nothing else', $case[2] === array_keys( isset( $one['input']['properties'] ) ? $one['input']['properties'] : array() ) && false === $one['input']['additionalProperties'], $one['input'] );
	check( $name . ': every field says its type and what it is', array() === undescribed( $one['input'] ) && array() === undescribed( $one['output'] ) && $one['output']['properties'], array( $one['input'], $one['output'] ) );
}

// 3. Each ability as an administrator, in order: what one call stores the next one reads.
$typed = array(
	'title'   => '%50 <em>C:\temp</em>',
	'slug'    => 'Liman Yazısı',
	'content' => "<!-- wp:paragraph -->\n<p onclick=\"x()\">It's \\ here</p>\n<!-- /wp:paragraph --><iframe src=\"https://example.com/\"></iframe>",
	'excerpt' => '<strong>Short</strong>',
);
$tr    = array( 'post_id' => $entry, 'language' => 'tr' );
$calls = array(
	'list'               => array( $admin, $list, null ),
	'list, empty object' => array( $admin, $list, array() ),
	'status before'      => array( $admin, $status, null ),
	'get nothing'        => array( $admin, $get, $tr ),
	'set'                => array( $admin, $set, $tr + $typed ),
	'set again'          => array( $admin, $set, $tr + $typed ),
	'get'                => array( $admin, $get, $tr ),
	'status after'       => array( $admin, $status, null ),
	'duplicate slug'     => array( $admin, $set, array( 'post_id' => $other, 'language' => 'tr', 'slug' => 'liman-yazisi' ) ),
	'same slug again'    => array( $admin, $set, array( 'post_id' => $other, 'language' => 'tr', 'slug' => 'liman-yazisi' ) ),
	'blank and rename'   => array( $admin, $set, $tr + array( 'excerpt' => '', 'slug' => 'rihtim' ) ),
	'default language'   => array( $admin, $get, array( 'post_id' => $entry, 'language' => 'en' ) ),
	'markup'             => array( $author, $set, array( 'post_id' => $own, 'language' => 'tr' ) + $typed ),
);
$got    = run( 'execute', array( 'calls' => $calls ) );
$home   = $got['home'];
$stored = array( 'title' => $typed['title'], 'slug' => 'liman-yazisi', 'content' => $typed['content'], 'excerpt' => $typed['excerpt'], 'url' => $home . '/tr/liman-yazisi/', 'translated' => true );
$empty  = array( 'title' => '', 'slug' => '', 'content' => '', 'excerpt' => '' );
$counts = array( $got['status before']['result']['languages'], $got['status after']['result']['languages'] );

foreach ( array_keys( $calls ) as $name ) {
	check( $name . ': succeeds, core accepts what comes back', is_array( $got[ $name ]['result'] ) && $got[ $name ]['valid'] && array() === $got[ $name ]['notices'], $got[ $name ] );
}

check(
	'list: the languages with their home addresses',
	array(
		array( 'code' => 'en', 'name' => 'English', 'flag' => 'EN', 'default' => true, 'url' => $home . '/' ),
		array( 'code' => 'tr', 'name' => 'Turkce', 'flag' => 'TR', 'default' => false, 'url' => $home . '/tr/' ),
	) === $got['list']['result']['languages'] && $got['list']['result'] === $got['list, empty object']['result'],
	$got['list']
);
check( 'get: an untranslated entry has empty fields and an address', $empty + array( 'url' => $home . '/tr/abilities-entry/', 'translated' => false ) === $got['get nothing']['result'], $got['get nothing'] );
check( 'set: returns what is stored', $stored === $got['set']['result'] && $got['set']['written'] && 1 === $got['set']['fired'], $got['set'] );
check( 'set again: the same state, nothing written', $stored === $got['set again']['result'] && ! $got['set again']['written'] && 0 === $got['set again']['fired'], $got['set again'] );
check( 'get: returns the same', $stored === $got['get']['result'], $got['get'] );
check( 'get: writes nothing', ! $got['get']['written'] && ! $got['get nothing']['written'] && 0 === $got['get']['fired'], $got['get'] );
check( 'status: one more translated entry in that language alone', $counts[0][1]['translated'] + 1 === $counts[1][1]['translated'] && $counts[0][0] === $counts[1][0], $counts );
check( 'status: the default is marked and the total covers the entries', array( true, false ) === array_column( $counts[1], 'default' ) && $counts[1][1]['total'] >= 3 && $counts[1][0]['total'] === $counts[1][1]['total'], $counts );
check( 'a duplicate slug gets its suffix', 'liman-yazisi-2' === $got['duplicate slug']['result']['slug'] && $home . '/tr/liman-yazisi-2/' === $got['duplicate slug']['result']['url'], $got['duplicate slug'] );
check( 'and keeps it when asked again', 'liman-yazisi-2' === $got['same slug again']['result']['slug'] && ! $got['same slug again']['written'], $got['same slug again'] );
check( 'a slug alone does not count as translated', false === $got['duplicate slug']['result']['translated'], $got['duplicate slug'] );
check( 'a blank field is removed and one left out stays', array_merge( $stored, array( 'excerpt' => '', 'slug' => 'rihtim', 'url' => $home . '/tr/rihtim/' ) ) === $got['blank and rename']['result'], $got['blank and rename'] );
check( 'a renamed slug is kept as the old one', in_array( array( (string) $entry, '_multilang_old_slug_tr', 'liman-yazisi' ), $got['rows'], false ), $got['rows'] );
check( 'the default language answers with the entry\'s own address', $empty + array( 'url' => $home . '/abilities-entry/', 'translated' => false ) === $got['default language']['result'], $got['default language'] );
check( 'an author\'s markup is filtered', false === strpos( $got['markup']['result']['content'], '<iframe' ) && false === strpos( $got['markup']['result']['content'], 'onclick' ) && false !== strpos( $got['markup']['result']['content'], "<p>It's \\ here</p>" ), $got['markup'] );
check( 'and the block comments stay', 0 === strpos( $got['markup']['result']['content'], "<!-- wp:paragraph -->\n" ), $got['markup'] );

// 4. What is refused. The third value is the error expected.
$new     = $tr + array( 'title' => 'New' );
$denied  = 'ability_invalid_permissions';
$invalid = 'ability_invalid_input';
$calls   = array(
	'set an unknown language'                => array( $admin, $set, array( 'language' => 'fr' ) + $new, 'not_found' ),
	'get an unknown language'                => array( $admin, $get, array( 'language' => 'fr' ) + $tr, 'not_found' ),
	'set an unknown field'                   => array( $admin, $set, $new + array( 'status' => 'draft' ), $invalid ),
	'set a field that is no text'            => array( $admin, $set, $tr + array( 'title' => array( 'New' ) ), $invalid ),
	'set without a language'                 => array( $admin, $set, array( 'post_id' => $entry, 'title' => 'New' ), $invalid ),
	'set entry 0'                            => array( $admin, $set, array( 'post_id' => 0 ) + $new, $invalid ),
	'set an untranslated type'               => array( $admin, $set, array( 'post_id' => $state['image'] ) + $new, 'invalid_post_type' ),
	'get an untranslated type'               => array( $admin, $get, array( 'post_id' => $state['image'] ) + $tr, 'invalid_post_type' ),
	'set a missing entry'                    => array( $admin, $set, array( 'post_id' => 99999999 ) + $new, $denied ),
	'get a missing entry'                    => array( $admin, $get, array( 'post_id' => 99999999 ) + $tr, $denied ),
	'an author sets somebody else\'s'        => array( $author, $set, $new, $denied ),
	'an author gets somebody else\'s'        => array( $author, $get, $tr, $denied ),
	'an author sets a missing entry'         => array( $author, $set, array( 'post_id' => 99999999 ) + $new, $denied ),
	'an author gets a missing entry'         => array( $author, $get, array( 'post_id' => 99999999 ) + $tr, $denied ),
);

foreach ( array( 'anonymous' => 0, 'a subscriber' => $state['subscriber'] ) as $who => $user ) {
	$calls[ $who . ' lists' ]               = array( $user, $list, null, $denied );
	$calls[ $who . ' gets' ]                = array( $user, $get, $tr, $denied );
	$calls[ $who . ' sets' ]                = array( $user, $set, $new, $denied );
	$calls[ $who . ' asks for the status' ] = array( $user, $status, null, $denied );
}

$got = run( 'execute', array( 'calls' => $calls ) );

foreach ( $calls as $name => $call ) {
	check( $name . ': ' . $call[3] . ', nothing written', $call[3] === $got[ $name ]['result'] && ! $got[ $name ]['written'] && 0 === $got[ $name ]['fired'] && array() === $got[ $name ]['notices'], $got[ $name ] );
}

check( 'a missing entry is refused in the words of somebody else\'s', $got['an author sets a missing entry']['message'] === $got['an author sets somebody else\'s']['message'] && $got['an author gets a missing entry']['message'] === $got['an author gets somebody else\'s']['message'], $got );
check( 'an unknown language is explained by the plugin', '' !== $got['set an unknown language']['message'] && $got['set an unknown language']['message'] === $got['get an unknown language']['message'], $got['set an unknown language'] );

$mine  = array( 'post_id' => $own, 'language' => 'tr' );
$calls = array(
	'an author lists'               => array( $author, $list, null ),
	'an author sets their own'      => array( $author, $set, $mine + array( 'title' => 'Mine' ) ),
	'an author gets their own'      => array( $author, $get, $mine ),
	'an author asks for the status' => array( $author, $status, null ),
);
$got   = run( 'execute', array( 'calls' => $calls ) );

foreach ( array_keys( $calls ) as $name ) {
	check( $name . ': allowed', is_array( $got[ $name ]['result'] ) && $got[ $name ]['valid'], $got[ $name ] );
}
check( 'and reads back the title stored', 'Mine' === $got['an author gets their own']['result']['title'], $got );

// 5. Over REST, with the method core derives from the annotations.
$over  = $tr + array( 'title' => 'C:\rest', 'content' => '<p>Over REST</p>' );
$cases = array(
	$list   => array( 'GET', null ),
	$get    => array( 'GET', $tr ),
	$set    => array( 'POST', $over ),
	$status => array( 'GET', null ),
);
$calls = array();

foreach ( $cases as $name => $case ) {
	$calls[ $name . ', described' ]      = array( $admin, 'GET', $name, null, 200 );
	$calls[ $name . ', anonymous' ]      = array( 0, $case[0], $name . '/run', $case[1], 401 );
	$calls[ $name . ', a subscriber' ]   = array( $state['subscriber'], $case[0], $name . '/run', $case[1], 403 );
	$wrong                               = 'GET' === $case[0] ? 'POST' : 'DELETE';
	$calls[ $name . ', with ' . $wrong ] = array( $admin, $wrong, $name . '/run', $case[1], 405 );
	$calls[ $name . ', administrator' ]  = array( $admin, $case[0], $name . '/run', $case[1], 200 );
}

// Longer than an address may be, which is why the writer is a POST.
$page = '<p>' . str_repeat( 'Der Hafen im Oktober. ', 1200 ) . '</p>';

$calls['an author on somebody else\'s'] = array( $author, 'POST', $set . '/run', $over, 403 );
$calls['an author on a missing entry']  = array( $author, 'POST', $set . '/run', array( 'post_id' => 99999999 ) + $over, 403 );
$calls['an unknown field']              = array( $admin, 'POST', $set . '/run', $over + array( 'status' => 'draft' ), 400 );
$calls['an unknown language']           = array( $admin, 'POST', $set . '/run', array( 'language' => 'fr' ) + $over, 400 );
$calls['a page of content']             = array( $admin, 'POST', $set . '/run', $tr + array( 'content' => $page ), 200 );
$got                                    = run( 'rest', array( 'calls' => $calls ) );

foreach ( $calls as $name => $call ) {
	$writes = in_array( $name, array( $set . ', administrator', 'a page of content' ), true );
	check( 'REST, ' . $name . ', ' . $call[1] . ': ' . $call[4] . ( $writes ? ', written' : ', nothing written' ), $call[4] === $got[ $name ]['status'] && $writes === $got[ $name ]['written'] && array() === $got[ $name ]['notices'], $got[ $name ] );
}

$answer = $got[ $set . ', administrator' ]['data'];
check( 'REST, set: returns what is stored, the backslash kept', 'C:\rest' === $answer['title'] && '<p>Over REST</p>' === $answer['content'] && 'rihtim' === $answer['slug'] && true === $answer['translated'], $answer );
check( 'REST, list and status: one row per language', 2 === count( $got[ $list . ', administrator' ]['data']['languages'] ) && 2 === count( $got[ $status . ', administrator' ]['data']['languages'] ), $got );
check( 'REST, a missing entry answers like somebody else\'s', $got['an author on a missing entry']['data'] === $got['an author on somebody else\'s']['data'], $got );
check( 'REST, a page of content arrives whole', strlen( $page ) > 20000 && $page === $got['a page of content']['data']['content'], strlen( $got['a page of content']['data']['content'] ) );
check( 'REST, an unknown language is the caller\'s mistake and says which', 'not_found' === $got['an unknown language']['data']['code'], $got['an unknown language']['data'] );

exit( $failed ? 1 : 0 );
