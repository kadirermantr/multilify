<?php
/**
 * Runs the WP-CLI commands against a throwaway WordPress and reads what they print.
 *
 * Usage: php tests/cli.php <path-to-wordpress>
 *
 * Uses the wp-cli.phar beside WordPress, where tests/ci-setup.sh leaves it, or the
 * one WP_CLI_PHAR names.
 *
 * Every command is a real wp process. Its exit status, its output and what it
 * stored are checked, and the addresses it leads to are requested.
 *
 * @package Multilify
 */

// phpcs:disable WordPress, PluginCheck, Squiz, Generic -- A command line test, never part of the plugin zip.

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$phar = (string) getenv( 'WP_CLI_PHAR' );

// tests/ci-setup.sh leaves the phar it verified beside WordPress.
if ( '' === $phar && isset( $argv[1] ) && is_file( $argv[1] . '/wp-cli.phar' ) ) {
	$phar = $argv[1] . '/wp-cli.phar';
}

if ( '' === $phar && ! getenv( 'CI' ) ) {
	echo "skipped: no wp-cli.phar beside WordPress, and WP_CLI_PHAR names none\n";
	exit( 0 );
}

if ( ! is_file( $phar ) ) {
	fwrite( STDERR, "WP_CLI_PHAR has to name a WP-CLI phar, got \"$phar\".\n" );
	exit( 1 );
}

require __DIR__ . '/lib/harness.php';

// The commands start in another directory, and nothing of this machine's own WP-CLI setup may change what they do.
$phar = realpath( $phar );
putenv( 'WP_CLI_CONFIG_PATH=' . __DIR__ . '/no-config.yml' );
putenv( 'WP_CLI_DISABLE_AUTO_CHECK_UPDATE=1' );

/**
 * Run one wp command.
 *
 * @param array  $args  Its arguments.
 * @param string $stdin What it reads from STDIN.
 * @return array status, out and err.
 */
function run_wp( $args, $stdin = '' ) {
	// Files rather than pipes: on PHP 8.5 WP-CLI fills a pipe with notices of its own, and both sides would wait.
	$files = array( tmpfile(), tmpfile(), tmpfile() );
	fwrite( $files[0], $stdin );
	rewind( $files[0] );

	$command = array_merge( array( PHP_BINARY, '-d', 'display_errors=stderr', $GLOBALS['phar'], '--path=' . $GLOBALS['mlf_root'], '--skip-packages', '--no-color' ), $args );
	$status  = proc_close( proc_open( $command, $files, $pipes, sys_get_temp_dir() ) );

	// This process read the options before the command changed them, and restores them at the end.
	wp_cache_flush();

	// The command moved the position it shares with this process to the end.
	rewind( $files[1] );
	rewind( $files[2] );

	return array(
		'status' => $status,
		'out'    => stream_get_contents( $files[1] ),
		'err'    => stream_get_contents( $files[2] ),
	);
}

/**
 * Check that a command succeeds and prints exactly this.
 *
 * @param string $what  What is checked.
 * @param array  $args  Arguments of the command.
 * @param string $out   Output expected, without its last line break.
 * @param string $stdin What it reads from STDIN.
 */
function prints( $what, $args, $out, $stdin = '' ) {
	$got = run_wp( $args, $stdin );
	mlf_test_ok( 0 === $got['status'] && $out . "\n" === $got['out'], $what, json_encode( $got ) );
}

/**
 * Check that a command is refused with this sentence, prints nothing else and stores nothing.
 *
 * @param string $what    What is checked.
 * @param array  $args    Arguments of the command.
 * @param string $message Sentence expected.
 */
function refuses( $what, $args, $message ) {
	$before = stored();
	$got    = run_wp( $args );
	$lines  = explode( "\n", $got['err'] );

	mlf_test_ok( 0 !== $got['status'] && '' === $got['out'] && in_array( 'Error: ' . $message, $lines, true ), $what . ' is refused', json_encode( $got ) );
	mlf_test_ok( stored() === $before, $what . ' stores nothing', json_encode( array( $before, stored() ) ) );
}

/**
 * Everything the commands may write.
 *
 * @return array The list, the default and every translation.
 */
function stored() {
	global $wpdb;

	return array(
		get_option( 'multilify_languages' ),
		get_option( 'multilify_default_language' ),
		$wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE %s ORDER BY meta_id", $wpdb->esc_like( '_multilang_' ) . '%' ), ARRAY_N ),
	);
}

/**
 * Check that an address answers in a language, without a redirect.
 *
 * @param string $what   What is checked.
 * @param string $path   Path from the site's root.
 * @param string $lang   Language expected.
 * @param int    $id     Entry expected, 0 for a home.
 * @param int    $status Status expected.
 */
function answers( $what, $path, $lang, $id = 0, $status = 200 ) {
	$got = mlf_test_request( $path );
	mlf_test_ok( $status === $got['status'] && '' === $got['redirect'] && $lang === $got['lang'] && $id === $got['id'], $what, json_encode( $got ) );
}

$ids   = mlf_test_start( '/%postname%/' );
$post  = (string) $ids['post'];
$page  = (string) $ids['parent'];
$home  = home_url( '/' );
$admin = '--user=' . get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->user_login;
$says  = array( multilify(), 'get_error_message' );

mlf_test_ok( 14 <= count( stored()[2] ), 'what a refusal must leave alone can be read', json_encode( stored() ) );

// 1. The languages. The first request also uses up the flush the start asked for, so what follows rests on the command's own.
answers( 'before it is added, /fr/ is not found', '/fr/', 'en', 0, 404 );
prints( 'language add takes name and flag from the catalog', array( 'multilify', 'language', 'add', 'fr' ), 'Success: Added the language fr.' );
mlf_test_ok( array( 'code' => 'fr', 'name' => 'Français', 'flag' => '🇫🇷' ) === get_option( 'multilify_languages' )[3], 'and stores them', json_encode( get_option( 'multilify_languages' ) ) );
answers( 'the next request answers at /fr/, without a flush', '/fr/', 'fr' );
answers( 'and so does an entry under it', '/fr/mlf-harbor/', 'fr', $ids['post'] );

prints( 'language add with a name and a flag', array( 'multilify', 'language', 'add', 'NL', '--name=Vlaams', '--flag=BE' ), 'Success: Added the language nl.' );
mlf_test_ok( array( 'code' => 'nl', 'name' => 'Vlaams', 'flag' => 'BE' ) === get_option( 'multilify_languages' )[4], 'and stores those', json_encode( get_option( 'multilify_languages' ) ) );
prints( 'language add of a code the catalog lacks', array( 'multilify', 'language', 'add', 'xx' ), 'Success: Added the language xx.' );
mlf_test_ok( array( 'code' => 'xx', 'name' => 'xx', 'flag' => '' ) === get_option( 'multilify_languages' )[5], 'and names it by its code', json_encode( get_option( 'multilify_languages' ) ) );
answers( 'a language added two commands ago answers as well', '/nl/', 'nl' );

refuses( 'language add of a code in the list', array( 'multilify', 'language', 'add', 'de' ), $says( 'duplicate_code' ) );
refuses( 'language add of a code that is none', array( 'multilify', 'language', 'add', 'german' ), $says( 'invalid_code' ) );
refuses( 'language add of a flag in the list', array( 'multilify', 'language', 'add', 'es', '--flag=BE' ), $says( 'duplicate_flag' ) );
refuses( 'language add of a word of WordPress', array( 'multilify', 'language', 'add', 'feed' ), $says( 'reserved_code' ) );

prints(
	'language list',
	array( 'multilify', 'language', 'list' ),
	"code\tname\tflag\tdefault\turl\nen\tEnglish\t\t1\t{$home}\nde\tDeutsch\t\t\t{$home}de/\nit\tItaliano\t\t\t{$home}it/\nfr\tFrançais\t🇫🇷\t\t{$home}fr/\nnl\tVlaams\tBE\t\t{$home}nl/\nxx\txx\t\t\t{$home}xx/"
);
$got = run_wp( array( 'multilify', 'language', 'list', '--fields=code,default', '--format=json' ) );
mlf_test_ok( 0 === $got['status'] && array( 'code' => 'en', 'default' => true ) === json_decode( $got['out'], true )[0] && array( 'code' => 'de', 'default' => false ) === json_decode( $got['out'], true )[1], 'language list, two fields as JSON', json_encode( $got ) );

prints( 'language update', array( 'multilify', 'language', 'update', 'fr', '--name=Le français', '--flag=FR', '--site-title=Mon site', '--tagline=Au port' ), 'Success: Updated the language fr.' );
mlf_test_ok( array( 'code' => 'fr', 'name' => 'Le français', 'flag' => 'FR', 'site_title' => 'Mon site', 'tagline' => 'Au port' ) === get_option( 'multilify_languages' )[3], 'and stores every field', json_encode( get_option( 'multilify_languages' ) ) );
prints( 'language update to what it is', array( 'multilify', 'language', 'update', 'fr', '--name=Le français' ), 'Success: The language fr is like that already.' );
prints( 'language update with a blank tagline', array( 'multilify', 'language', 'update', 'fr', '--tagline=' ), 'Success: Updated the language fr.' );
mlf_test_ok( array( 'code' => 'fr', 'name' => 'Le français', 'flag' => 'FR', 'site_title' => 'Mon site' ) === get_option( 'multilify_languages' )[3], 'and removes that alone', json_encode( get_option( 'multilify_languages' ) ) );
refuses( 'language update without an option', array( 'multilify', 'language', 'update', 'fr' ), 'Nothing to change. Give at least one of --name, --flag, --site-title and --tagline.' );
refuses( 'language update of a missing one', array( 'multilify', 'language', 'update', 'es', '--name=x' ), $says( 'not_found' ) );
refuses( 'language update to a flag in the list', array( 'multilify', 'language', 'update', 'fr', '--flag=BE' ), $says( 'duplicate_flag' ) );

// 2. The figures, in a language no entry has text in yet.
$total = (int) wp_count_posts( 'post' )->publish + (int) wp_count_posts( 'page' )->publish;
$row   = function ( $code ) {
	$got = run_wp( array( 'multilify', 'status', '--format=json' ) );

	return array_column( (array) json_decode( $got['out'], true ), null, 'code' )[ $code ];
};
$got   = run_wp( array( 'multilify', 'status' ) );
mlf_test_ok( 0 === $got['status'] && 0 === strpos( $got['out'], "code\tname\ttranslated\ttotal\tshare\nen\tEnglish\t0\t$total\toriginal\nde\tDeutsch\t" ) && 7 === substr_count( $got['out'], "\n" ), 'status prints a row per language', json_encode( $got ) );
mlf_test_ok( array( 'code' => 'fr', 'name' => 'Le français', 'translated' => 0, 'total' => $total, 'share' => '0%' ) === $row( 'fr' ), 'status of a language without translations', json_encode( $row( 'fr' ) ) );

// 3. A translation.
prints( 'translation set', array( 'multilify', 'translation', 'set', $post, 'fr', '--title=Le port à 50 %n', '--slug=Le Port', '--excerpt=Court', '--content=Texte' ), "Success: Stored the translation: {$home}fr/le-port/" );
answers( 'its address answers', '/fr/le-port/', 'fr', $ids['post'] );
prints( 'translation get --field=title', array( 'multilify', 'translation', 'get', $post, 'fr', '--field=title' ), 'Le port à 50 %n' );
prints( 'translation get', array( 'multilify', 'translation', 'get', $post, 'fr' ), "Field\tValue\ntitle\tLe port à 50 %n\nslug\tle-port\ncontent\tTexte\nexcerpt\tCourt\nurl\t{$home}fr/le-port/" );
$got = run_wp( array( 'multilify', 'translation', 'get', $post, 'fr', '--format=json' ) );
mlf_test_ok( array( 'title' => 'Le port à 50 %n', 'slug' => 'le-port', 'content' => 'Texte', 'excerpt' => 'Court', 'url' => $home . 'fr/le-port/' ) === json_decode( $got['out'], true ), 'translation get as JSON', json_encode( $got ) );
mlf_test_ok( array( 'code' => 'fr', 'name' => 'Le français', 'translated' => 1, 'total' => $total, 'share' => round( 100 / $total ) . '%' ) === $row( 'fr' ), 'status counts it', json_encode( $row( 'fr' ) ) );

prints( 'translation set --porcelain, with a slug that is taken', array( 'multilify', 'translation', 'set', $page, 'fr', '--slug=le-port', '--porcelain' ), $home . 'fr/le-port-2/' );
answers( 'the suffixed address answers', '/fr/le-port-2/', 'fr', $ids['parent'] );
prints( 'translation set of a blank excerpt', array( 'multilify', 'translation', 'set', $post, 'fr', '--excerpt=' ), "Success: Stored the translation: {$home}fr/le-port/" );
mlf_test_ok( ! metadata_exists( 'post', $ids['post'], '_multilang_excerpt_fr' ) && 'Texte' === get_post_meta( $ids['post'], '_multilang_content_fr', true ), 'removes that alone', json_encode( get_post_meta( $ids['post'] ) ) );

$none = 'Nothing to store. Give a file or at least one of --title, --slug, --content and --excerpt.';
refuses( 'translation set without a field', array( 'multilify', 'translation', 'set', $post, 'fr' ), $none );
refuses( 'translation set --porcelain alone', array( 'multilify', 'translation', 'set', $post, 'fr', '--porcelain' ), $none );
refuses( 'translation set of a missing entry', array( 'multilify', 'translation', 'set', '99999999', 'fr', '--title=x' ), 'That entry does not exist.' );
refuses( 'translation set into a missing language', array( 'multilify', 'translation', 'set', $post, 'es', '--title=x' ), $says( 'not_found' ) );
refuses( 'translation set with a file that is not there', array( 'multilify', 'translation', 'set', $post, 'fr', '/no/such/file' ), "Unable to read content from '/no/such/file'." );
refuses( 'translation set with a file and --content', array( 'multilify', 'translation', 'set', $post, 'fr', '-', '--content=x' ), 'Give the content as a file or with --content, not both.' );

// A pipe whose command failed, or a file that came out empty, would remove the content.
$empty = tempnam( sys_get_temp_dir(), 'mlf' );
refuses( 'translation set with nothing on STDIN', array( 'multilify', 'translation', 'set', $post, 'fr', '-' ), 'No content came from STDIN. To remove the content, pass --content="".' );
refuses( 'translation set with an empty file', array( 'multilify', 'translation', 'set', $post, 'fr', $empty ), "No content came from '{$empty}'. To remove the content, pass --content=\"\"." );
unlink( $empty );
refuses( 'translation get of a missing entry', array( 'multilify', 'translation', 'get', '99999999', 'fr' ), 'That entry does not exist.' );
refuses( 'translation get in a missing language', array( 'multilify', 'translation', 'get', $post, 'es' ), $says( 'not_found' ) );

// 4. Content from a file and from STDIN, with what a shell, a slash or a filter could change.
$raw  = "\n<p onclick=\"x()\">It's \\ C:\\new \\\\ %50 &amp; & çğış 🇫🇷</p>\r\n\t<iframe src=\"https://example.com/?a=1&b=2\"></iframe>\n<script>if ( 1 < 2 ) { y(); }</script>\n\n";
$file = tempnam( sys_get_temp_dir(), 'mlf' );
file_put_contents( $file, $raw );

foreach ( array( 'a file' => array( $file, '' ), 'STDIN' => array( '-', $raw ) ) as $from => $source ) {
	delete_post_meta( $ids['post'], '_multilang_content_fr' );
	prints( 'translation set from ' . $from, array( 'multilify', 'translation', 'set', $post, 'fr', $source[0], $admin, '--porcelain' ), $home . 'fr/le-port/', $source[1] );
	mlf_test_ok( $raw === get_post_meta( $ids['post'], '_multilang_content_fr', true ), 'content from ' . $from . ' is stored byte for byte', json_encode( get_post_meta( $ids['post'], '_multilang_content_fr', true ) ) );
	prints( 'and translation get prints it so', array( 'multilify', 'translation', 'get', $post, 'fr', '--field=content' ), $raw );
}

unlink( $file );

$markup = '<p>Kept</p><iframe src="https://example.com/"></iframe>';
run_wp( array( 'multilify', 'translation', 'set', $post, 'fr', '-' ), $markup );
mlf_test_ok( '<p>Kept</p>' === get_post_meta( $ids['post'], '_multilang_content_fr', true ), 'without --user the iframe is filtered', json_encode( get_post_meta( $ids['post'], '_multilang_content_fr', true ) ) );
run_wp( array( 'multilify', 'translation', 'set', $post, 'fr', '--content=' . $markup, $admin ) );
mlf_test_ok( $markup === get_post_meta( $ids['post'], '_multilang_content_fr', true ), 'with an administrator it is kept', json_encode( get_post_meta( $ids['post'], '_multilang_content_fr', true ) ) );

// 5. The default language, and the removal of one.
prints( 'language default', array( 'multilify', 'language', 'default', 'de' ), 'Success: The default language is de now.' );
answers( 'the next request answers German at the root', '/', 'de' );
answers( 'and English under its prefix', '/en/', 'en' );
prints( 'language default of the one it is', array( 'multilify', 'language', 'default', 'de' ), 'Success: The default language is de already.' );
refuses( 'language default of a missing one', array( 'multilify', 'language', 'default', 'es' ), $says( 'not_found' ) );
refuses( 'language delete of the default', array( 'multilify', 'language', 'delete', 'de' ), $says( 'delete_default' ) );
refuses( 'language delete of a missing one', array( 'multilify', 'language', 'delete', 'es' ), $says( 'not_found' ) );

prints( 'language delete', array( 'multilify', 'language', 'delete', 'fr' ), 'Success: Removed the language fr. Its translations are kept.' );
mlf_test_ok( array( 'en', 'de', 'it', 'nl', 'xx' ) === array_column( get_option( 'multilify_languages' ), 'code' ) && $markup === get_post_meta( $ids['post'], '_multilang_content_fr', true ), 'takes it off the list and keeps its translations', json_encode( get_option( 'multilify_languages' ) ) );
answers( 'the next request does not find /fr/', '/fr/', 'de', 0, 404 );

prints( 'language add --default', array( 'multilify', 'language', 'add', 'fr', '--default' ), "Success: Added the language fr.\nSuccess: The default language is fr now." );
answers( 'the next request answers French at the root', '/', 'fr' );
answers( 'and German under its prefix', '/de/', 'de' );

// A page that already has the address the default would move to. WordPress is given the name past the plugin, which suffixes it.
$taken = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Taken', 'meta_input' => array( '_mlf_test' => '1' ) ) );
$wpdb->update( $wpdb->posts, array( 'post_name' => 'fr' ), array( 'ID' => $taken ) );
clean_post_cache( $taken );
refuses( 'language default away from an address in use', array( 'multilify', 'language', 'default', 'en' ), $says( 'default_in_use' ) );

$got = run_wp( array( 'multilify', 'language', 'add', 'es', '--default' ) );
mlf_test_ok( 0 !== $got['status'] && "Success: Added the language es.\n" === $got['out'] && false !== strpos( $got['err'], 'Error: ' . $says( 'default_in_use' ) ), 'language add --default says what went through and what did not', json_encode( $got ) );
mlf_test_ok( 'fr' === get_option( 'multilify_default_language' ) && in_array( 'es', array_column( get_option( 'multilify_languages' ), 'code' ), true ), 'and the site is as it says', json_encode( stored()[0] ) );

$wpdb->update( $wpdb->posts, array( 'post_name' => 'pt' ), array( 'ID' => $taken ) );
clean_post_cache( $taken );
refuses( 'language add of an address in use', array( 'multilify', 'language', 'add', 'pt' ), $says( 'code_in_use' ) );

// 6. The help is read from the comments, and a slip in their format empties it.
foreach ( array(
	'multilify'                      => 'language',
	'multilify status'               => '--format=<format>',
	'multilify language list'        => '--fields=<fields>',
	'multilify language add'         => '--default',
	'multilify language update'      => '--site-title=<text>',
	'multilify language delete'      => '<code>',
	'multilify language default'     => '<code>',
	'multilify translation get'      => '--field=<field>',
	'multilify translation set'      => '--user=<login>',
) as $command => $part ) {
	$got = run_wp( array_merge( array( 'help' ), explode( ' ', $command ) ) );
	mlf_test_ok( 0 === $got['status'] && false !== strpos( $got['out'], $part ) && false !== strpos( $got['out'], 'EXAMPLES' ), 'help ' . $command, json_encode( $got ) );
}

mlf_test_finish();
