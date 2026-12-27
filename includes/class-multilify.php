<?php
/**
 * Multilify - Multilingual System for WordPress
 *
 * A powerful multilingual content management system
 * Supports unlimited languages with custom slugs per language
 *
 * @package Multilify
 * @author Kadir Erman
 * @link https://kadirerman.com
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Core plugin class handling languages, routing and translated content.
 */
class Multilify {

	/**
	 * Most segments an entry's own path can have: the entry under twenty ancestors.
	 *
	 * The plugin prints no deeper path (build_translated_path_for()), so a
	 * longer one is never looked up as an entry.
	 *
	 * @var int
	 */
	private const MAX_PATH_SEGMENTS = 21;

	/**
	 * Fields a translation holds, in the order they are stored.
	 *
	 * @var string[]
	 */
	private const TRANSLATION_FIELDS = array( 'title', 'content', 'excerpt', 'slug' );

	/**
	 * Singleton instance.
	 *
	 * @var Multilify|null
	 */
	private static $instance = null;

	/**
	 * Language code detected for the current request.
	 *
	 * @var string|null
	 */
	private $current_language = null;

	/**
	 * Address the request arrived at, kept while it is rewritten for matching.
	 *
	 * @var array|null
	 */
	private $original_request = null;

	/**
	 * Revision being restored, while WordPress copies its meta back.
	 *
	 * @var int|null
	 */
	private $restoring_revision = null;

	/**
	 * Rewrite rules this plugin registered, query by pattern.
	 *
	 * @var array
	 */
	private $own_rules = array();

	/**
	 * Whether the languages changed after this request built its rewrite rules.
	 *
	 * Null until the rules are built.
	 *
	 * @var bool|null
	 */
	private $rules_outdated = null;

	/**
	 * The languages and the default this request's rewrite rules were built from.
	 *
	 * @var array|null
	 */
	private $rules_built_from = null;

	/**
	 * Get singleton instance
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		// Translations.

		// Admin hooks.
		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
		// Handle form submissions before any output so redirects work (avoids "headers already sent").
		add_action( 'admin_init', array( $this, 'handle_admin_actions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		// The Posts and Pages lists show which languages each entry already has.
		add_action( 'admin_init', array( $this, 'register_language_columns' ) );

		// Meta boxes for posts and pages.
		add_action( 'add_meta_boxes', array( $this, 'add_translation_meta_boxes' ), 10, 2 );
		add_action( 'save_post', array( $this, 'save_translation_meta' ) );

		// Revisions carry post meta since WordPress 6.4. Before that the filter
		// never runs, so older versions keep revisions of the original alone.
		if ( function_exists( 'wp_post_revision_meta_keys' ) ) {
			add_filter( 'wp_post_revision_meta_keys', array( $this, 'add_revisioned_translation_keys' ), 10, 2 );
			add_action( 'wp_restore_post_revision', array( $this, 'note_restored_revision' ), 9, 2 );
			add_action( 'wp_restore_post_revision', array( $this, 'filter_restored_translations' ), 11, 2 );
		}

		add_filter( 'wp_unique_post_slug', array( $this, 'reserve_translated_slugs' ), 10, 5 );
		add_action( 'added_post_meta', array( $this, 'keep_translated_slug_unique' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'keep_translated_slug_unique' ), 10, 4 );
		add_action( 'template_redirect', array( $this, 'redirect_old_translated_slug' ), 9 );

		// Cached routes and figures are keyed to a timestamp (see cache_key()),
		// which a translation written by any path moves on: the meta boxes,
		// WP-CLI, an importer or delete_post_meta_by_key().
		add_action( 'added_post_meta', array( $this, 'forget_translation_meta' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'forget_translation_meta' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'forget_translation_meta' ), 10, 3 );

		// Frontend hooks.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_assets' ) );
		add_shortcode( 'multilify_switcher', array( $this, 'switcher_shortcode' ) );
		// After the bundled translations load on init, so the block's title and
		// description are not registered in English on WordPress 5.8 to 6.7.
		add_action( 'init', array( $this, 'register_switcher_block' ), 20 );
		add_action( 'init', array( $this, 'setup_rewrite_rules' ) );
		// An update never runs the activation hook, so the version is checked on
		// every request. It is one autoloaded option, and the flush it asks for
		// runs in the same request, below.
		add_action( 'init', array( $this, 'maybe_upgrade' ) );
		// wp_loaded, after every init callback: a theme or plugin registering a
		// post type on init at the default priority ran after the flush, so its
		// addresses were missing from the rules until the next flush.
		add_action( 'wp_loaded', array( $this, 'maybe_flush_rewrite_rules' ) );
		// Every language but the default has rules, so they change with it, also
		// when a default is stored for the first time.
		add_action( 'add_option_multilify_default_language', array( $this, 'flush_for_changed_languages' ), 10, 0 );
		add_action( 'update_option_multilify_default_language', array( $this, 'flush_for_changed_languages' ), 10, 0 );
		// And with the list itself. The settings screen asks for a flush, but a
		// language added with update_option() or WP-CLI answered 404 without one.
		add_action( 'add_option_multilify_languages', array( $this, 'flush_for_changed_language_codes' ), 10, 2 );
		add_action( 'update_option_multilify_languages', array( $this, 'flush_for_changed_language_codes' ), 10, 2 );
		add_action( 'init', array( $this, 'register_sitemap_provider' ) );
		// Schema work waits for an administrator: admin_init also fires for an
		// anonymous admin-ajax.php request, and an ALTER TABLE has no place there.
		add_action( 'admin_init', array( $this, 'maybe_create_db_indexes_for_admin' ) );
		add_filter( 'query_vars', array( $this, 'add_query_vars' ) );
		// Runs before core matches rewrite rules, because verbose page rules
		// validate pagename against get_page_by_path() and would reject a
		// translated path outright.
		add_filter( 'do_parse_request', array( $this, 'resolve_translated_request' ), 10, 3 );
		// And puts the real address back once matching is done.
		add_action( 'parse_request', array( $this, 'restore_request_uri' ) );
		add_filter( 'request', array( $this, 'filter_request' ), 10, 1 );
		add_filter( 'pre_get_posts', array( $this, 'detect_language' ) );
		// Archive links printed on a language page lead to that language's
		// archive, which core's canonical redirect also builds its target from.
		foreach ( array( 'term_link', 'author_link', 'year_link', 'month_link', 'day_link', 'post_type_archive_link', 'category_feed_link', 'tag_feed_link' ) as $archive_link ) {
			add_filter( $archive_link, array( $this, 'filter_feed_link' ) );
		}
		// Term names and descriptions in the language being viewed, wherever
		// core reads a term: archive titles, term lists, the tag cloud.
		add_filter( 'get_term', array( $this, 'filter_term' ) );
		add_action( 'admin_init', array( $this, 'register_term_fields' ) );
		add_action( 'created_term', array( $this, 'save_term_translations' ) );
		add_action( 'edited_term', array( $this, 'save_term_translations' ) );
		add_filter( 'posts_search', array( $this, 'filter_search' ), 10, 2 );
		// Search forms post to the bare home, which searched the default language.
		add_filter( 'get_search_form', array( $this, 'filter_search_form_action' ) );
		add_filter( 'render_block_core/search', array( $this, 'filter_search_form_action' ) );
		// Lists core builds without post meta made one query per link, because
		// every link reads the entry's translated slug.
		add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'filter_sitemap_posts_query_args' ), 10, 2 );
		add_filter( 'get_pages', array( $this, 'filter_pages' ) );
		// The Page List block prints post_title without the_title.
		add_filter( 'register_block_type_args', array( $this, 'filter_page_list_block_args' ), 10, 2 );
		// Navigation blocks print the label and address stored in the default
		// language, and the home links the bare home.
		add_filter( 'render_block_core/navigation-link', array( $this, 'filter_navigation_link_block' ), 10, 2 );
		add_filter( 'render_block_core/navigation-submenu', array( $this, 'filter_navigation_link_block' ), 10, 2 );
		add_filter( 'render_block_core/home-link', array( $this, 'filter_home_link_block' ) );
		add_filter( 'render_block_core/site-title', array( $this, 'filter_home_link_block' ) );
		add_filter( 'render_block_core/site-logo', array( $this, 'filter_home_link_block' ) );
		add_filter( 'the_title', array( $this, 'filter_title' ), 10, 2 );
		// Ahead of do_blocks, wpautop, wptexturize and the embeds, so a
		// translation goes through the same pipeline as the post's own content.
		// At the default priority it ran after them and came out unformatted.
		add_filter( 'the_content', array( $this, 'filter_content' ), 1 );
		// Ahead of wp_trim_excerpt (priority 10), which builds the automatic
		// excerpt only when the text it receives is empty.
		add_filter( 'get_the_excerpt', array( $this, 'filter_excerpt' ), 9, 2 );

		// Permalink filters - multiple hooks for all link types.
		add_filter( 'post_link', array( $this, 'filter_permalink' ), 10, 2 );
		add_filter( 'page_link', array( $this, 'filter_permalink' ), 10, 2 );
		add_filter( 'post_type_link', array( $this, 'filter_permalink' ), 10, 2 );
		add_filter( 'attachment_link', array( $this, 'filter_attachment_link' ), 10, 2 );

		// Title filter for the <title> tag. wp_title() and, for themes with
		// title-tag support, wp_get_document_title() build it from single_post_title.
		add_filter( 'single_post_title', array( $this, 'filter_single_post_title' ), 10, 2 );

		// SEO and accessibility: document language, alternates and content negotiation.
		add_filter( 'language_attributes', array( $this, 'filter_language_attributes' ), 10, 2 );
		add_action( 'wp', array( $this, 'switch_to_language_locale' ) );
		add_action( 'wp_head', array( $this, 'render_hreflang_tags' ), 1 );
		add_filter( 'get_canonical_url', array( $this, 'filter_canonical_url' ), 10, 2 );
		add_filter( 'wp_headers', array( $this, 'filter_content_language_header' ) );
		add_filter( 'oembed_request_post_id', array( $this, 'resolve_oembed_post_id' ), 10, 2 );
		// The translation enters where WordPress splits an entry into pages, so
		// the more tag, paged entries, excerpts and feeds all read it.
		add_filter( 'content_pagination', array( $this, 'filter_content_pagination' ), 10, 2 );
		add_filter( 'feed_link', array( $this, 'filter_feed_link' ) );
		// A comment posted from a language page returns to that page.
		add_action( 'comment_form', array( $this, 'render_comment_language_field' ) );
		add_filter( 'comment_post_redirect', array( $this, 'filter_comment_post_redirect' ), 10, 2 );

		// The default language has no prefix of its own, so an address carrying
		// one is sent to the address without it. WordPress finds nothing there,
		// and plugins that send every 404 to the home page act on wp too.
		add_action( 'wp', array( $this, 'redirect_default_language_prefix' ), 0 );
		// Redirect first-time visitors to the language their browser asks for.
		add_action( 'template_redirect', array( $this, 'maybe_redirect_to_browser_language' ) );
		// A language may carry a site title and tagline of its own.
		add_filter( 'option_blogname', array( $this, 'filter_site_identity' ), 10, 2 );
		add_filter( 'option_blogdescription', array( $this, 'filter_site_identity' ), 10, 2 );
		// What the plugin keeps about visitors, and whether its addresses can work.
		add_action( 'admin_init', array( $this, 'add_privacy_policy_content' ) );
		add_filter( 'site_status_tests', array( $this, 'add_site_health_tests' ) );
		// And send an entry's own name to the address its default language gave it.
		add_action( 'template_redirect', array( $this, 'redirect_to_translated_permalink' ) );
		// Core sends a front page query to the bare home, which stripped the
		// prefix from /{lang}/ on a site with a static front page.
		add_filter( 'redirect_canonical', array( $this, 'filter_front_page_canonical' ), 10, 2 );

		// SEO plugins build their own title, canonical and sitemap from the default language.
		new Multilify_Integrations( $this );

		// What an agent or an automation tool may ask the plugin to do.
		new Multilify_Abilities( $this );

		// A shop plugin builds its own addresses and reads product fields on its own.
		new Multilify_Woocommerce( $this );
	}

	/**
	 * The language a site without any starts with: its own.
	 *
	 * The entries already there are written in it. Starting every site with
	 * English marked a German site's pages as English until somebody changed
	 * the default, with the theme's own words in English around them.
	 *
	 * @return array Language record.
	 */
	private function starter_language() {
		// A default that outlived its list names the language the site is in.
		$locale = (string) get_option( 'multilify_default_language' );

		if ( '' === $locale ) {
			// The setting itself, because get_locale() answers for the request: a
			// plugin that shows the admin or a visitor another language filters
			// it, and a network activation, which walks every site in one
			// request, gets the language of the site it began on.
			$locale = get_option( 'WPLANG', is_multisite() ? get_site_option( 'WPLANG' ) : false );

			// Empty is English. Never saved, the language is the one in
			// wp-config.php or of a localized download, as in get_locale().
			if ( false === $locale ) {
				$locale = defined( 'WPLANG' ) ? WPLANG : ( $GLOBALS['wp_local_package'] ?? '' );
			}
		}

		// de_CH is German from Switzerland. WordPress runs in en_US until a
		// language is chosen, so that one names no country.
		$parts   = array();
		$code    = preg_match( '/^([a-z]{2,5})(?:_([A-Z]{2}))?(?:_|$)/', $locale, $parts ) ? $parts[1] : 'en';
		$country = isset( $parts[2] ) && 'en_US' !== $locale ? $parts[2] : '';
		$catalog = $this->get_language_catalog();

		if ( isset( $catalog[ $code ] ) ) {
			$name = $catalog[ $code ]['name'];
			$flag = $catalog[ $code ]['flag'];
		} else {
			// The function comes with PHP's intl alone. The Locale class can be a
			// plugin's stand-in, which throws when asked for a name.
			$name = function_exists( 'locale_get_display_language' ) ? ucfirst( (string) locale_get_display_language( $code, $code ) ) : $code;
			$flag = '';
		}

		// The country's flag, 🇧🇷 for pt_BR: its two letters as regional
		// indicators. Not one the catalog gives to a language, because the Add
		// dialog offers no language whose flag is taken: a Galician site,
		// gl_ES, could not have picked Spanish.
		if ( '' !== $country ) {
			$country_flag = "\xF0\x9F\x87" . chr( ord( $country[0] ) + 101 ) . "\xF0\x9F\x87" . chr( ord( $country[1] ) + 101 );
			$flag         = in_array( $country_flag, wp_list_pluck( $catalog, 'flag' ), true ) ? $flag : $country_flag;
		}

		return array(
			'code' => $code,
			'name' => $name,
			'flag' => $flag,
		);
	}

	/**
	 * Get all configured languages
	 *
	 * A site without any gets its own language here, stored as the default as
	 * well, so the default can never be a language with no entry of its own.
	 */
	public function get_languages() {
		$languages = get_option( 'multilify_languages', array() );

		if ( empty( $languages ) ) {
			$languages = array( $this->starter_language() );

			// Neither stored is a new site. It starts with the redirect off, or
			// the first language added would send visitors to a home nobody has
			// translated yet. An older site keeps what it has, stored or not.
			// Written first, so a request cut off below leaves it in place.
			if ( false === get_option( 'multilify_default_language' ) ) {
				add_option( 'multilify_browser_redirect', '0' );
			}

			// The default first: a request cut off in between leaves one the next
			// request starts from, where a list alone was read as English.
			update_option( 'multilify_default_language', $languages[0]['code'] );
			update_option( 'multilify_languages', $languages );
		}

		return $languages;
	}

	/**
	 * Get default language
	 */
	public function get_default_language() {
		$default = get_option( 'multilify_default_language' );

		if ( false === $default ) {
			// Stores both on a site that has neither.
			$this->get_languages();
			// A list stored without a default is from before 1.10.0, on a site
			// of a network that was never activated by itself. It was served
			// with English as the default, and its addresses follow from that.
			$default = get_option( 'multilify_default_language', 'en' );
		}

		return $default;
	}

	/**
	 * Get current language
	 */
	public function get_current_language() {
		if ( null !== $this->current_language ) {
			return $this->current_language;
		}

		$path_parts = $this->get_request_path_segments();

		$languages      = $this->get_languages();
		$language_codes = wp_list_pluck( $languages, 'code' );

		// Validate language code format (2-5 lowercase letters).
		if ( ! empty( $path_parts[0] ) &&
			preg_match( '/^[a-z]{2,5}$/', $path_parts[0] ) &&
			in_array( $path_parts[0], $language_codes, true ) ) {
			$this->current_language = sanitize_key( $path_parts[0] );
		} else {
			$this->current_language = $this->get_default_language();
		}

		return $this->current_language;
	}

	/**
	 * Read the language off the request path.
	 *
	 * The default language has no prefix. An address that opens with its code
	 * is the site's own: the /de/ section of a German site, for one.
	 *
	 * @return array Whether the address carries a prefix, and the language code.
	 */
	private function request_language() {
		$segments = $this->get_request_path_segments();
		$default  = $this->get_default_language();
		$codes    = array_diff( wp_list_pluck( $this->get_languages(), 'code' ), array( $default ) );
		$prefixed = ! empty( $segments[0] ) && in_array( $segments[0], $codes, true );

		return array( $prefixed, $prefixed ? $segments[0] : $default );
	}

	/**
	 * Split the current request path into segments, relative to the WordPress root.
	 *
	 * On a subdirectory install the request path carries the install directory
	 * (e.g. /blog/tr/post/), so that prefix is removed before the first segment
	 * is treated as a language code. Under PATHINFO permalinks the address
	 * starts with /index.php/, which is removed the same way: otherwise
	 * /index.php/tr/entry/ read index.php as its language and answered 404.
	 *
	 * While resolve_translated_request() has the address rewritten for rule
	 * matching, the address the visitor asked for is read instead, because a
	 * rewritten address can lose the language prefix.
	 *
	 * @return array List of path segments.
	 */
	private function get_request_path_segments() {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Sanitized below, once the source is chosen.

		if ( null !== $this->original_request && isset( $this->original_request['REQUEST_URI'] ) ) {
			$request_uri = $this->original_request['REQUEST_URI'];
		}

		$request_uri = esc_url_raw( wp_unslash( $request_uri ) );
		$url_path    = (string) wp_parse_url( $request_uri, PHP_URL_PATH );

		// Drop the subdirectory WordPress is installed in, when there is one.
		$home_path = (string) wp_parse_url( home_url(), PHP_URL_PATH );
		$home_path = trim( $home_path, '/' );

		if ( '' !== $home_path ) {
			$trimmed = ltrim( $url_path, '/' );

			if ( 0 === strpos( $trimmed, $home_path . '/' ) ) {
				$url_path = substr( $trimmed, strlen( $home_path ) );
			} elseif ( $trimmed === $home_path ) {
				$url_path = '';
			}
		}

		$segments = explode( '/', trim( $url_path, '/' ) );

		if ( 'index.php' === $segments[0] && count( $segments ) > 1 ) {
			array_shift( $segments );
		}

		return $segments;
	}

	/**
	 * Add admin menu
	 */
	public function add_admin_menu() {
		add_menu_page(
			__( 'Multilify - Language Management', 'multilify' ),
			__( 'Multilify', 'multilify' ),
			'manage_options',
			'multilify',
			array( $this, 'render_admin_page' ),
			'dashicons-translation',
			30
		);
	}

	/**
	 * Enqueue admin assets
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_admin_assets( $hook ) {
		// An entry list only needs the stylesheet, for the language badges.
		if ( 'edit.php' === $hook ) {
			$screen = get_current_screen();

			if ( $screen instanceof WP_Screen && count( $this->get_languages() ) > 1 && in_array( $screen->post_type, $this->get_translatable_post_types(), true ) ) {
				wp_enqueue_style( 'multilify-admin', MULTILIFY_ASSETS_URL . 'css/multilify-admin.css', array(), MULTILIFY_VERSION );
			}

			return;
		}

		$editor = in_array( $hook, array( 'post.php', 'post-new.php' ), true );

		// An editor without translation panels has nothing for these to do.
		if ( $editor ) {
			$screen = get_current_screen();

			if ( ! $screen instanceof WP_Screen || ! in_array( $screen->post_type, $this->get_translatable_post_types(), true ) ) {
				return;
			}
		}

		if ( 'toplevel_page_multilify' === $hook || $editor ) {
			wp_enqueue_style( 'multilify-admin', MULTILIFY_ASSETS_URL . 'css/multilify-admin.css', array(), MULTILIFY_VERSION );
			wp_enqueue_script( 'multilify-admin', MULTILIFY_ASSETS_URL . 'js/multilify-admin.js', array( 'jquery' ), MULTILIFY_VERSION, true );
			wp_localize_script(
				'multilify-admin',
				'multilifyAdmin',
				array(
					/* translators: %s: language name. */
					'confirmDeleteTitle' => __( 'Delete %s?', 'multilify' ),
					'copied'             => __( 'Copied', 'multilify' ),
					'copyFailed'         => __( 'Press Ctrl+C to copy', 'multilify' ),
					// Worded without a plural, which the script could not pick per language.
					/* translators: %d: number of languages the search matches. */
					'searchCount'        => __( 'Matching languages: %d', 'multilify' ),
				)
			);
		}
	}

	/**
	 * Enqueue frontend assets (language switcher styles).
	 *
	 * The stylesheet is a kilobyte, so WordPress prints it inline in the head
	 * (wp_maybe_inline_styles reads the path set below) instead of costing every
	 * page a render-blocking request. It stays in the head because a switcher
	 * printed by a theme template has to be styled from its first paint. The
	 * script only remembers a choice made in the switcher, so it is enqueued by
	 * the switcher itself and pages without one never load it.
	 */
	public function enqueue_frontend_assets() {
		wp_register_style( 'multilify', MULTILIFY_ASSETS_URL . 'css/multilify.css', array(), MULTILIFY_VERSION );
		wp_style_add_data( 'multilify', 'path', MULTILIFY_PLUGIN_DIR . 'assets/css/multilify.css' );

		// A site with one language rarely has a switcher to style, so there the
		// switcher asks for it itself.
		if ( count( $this->get_languages() ) > 1 ) {
			wp_enqueue_style( 'multilify' );
		}
	}

	/**
	 * Render admin settings page
	 */
	public function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$languages        = $this->get_languages();
		$default_language = $this->get_default_language();
		$translatable     = $this->count_translatable_entries();
		$progress         = $this->get_translation_progress( $languages );
		$flag_choices     = $this->get_flag_choices();
		$catalog          = $this->get_language_catalog();
		$added            = $this->language_in_query( 'multilify_added' );
		$translate_url    = $added ? $this->translate_entry_url( $added['code'] ) : '';

		include MULTILIFY_INCLUDES_DIR . 'views/admin-page.php';
	}

	/**
	 * Read a configured language off a query argument of an admin screen.
	 *
	 * @param string $name Query argument holding the code.
	 * @return array|null Language record, null for a missing or unknown code.
	 */
	private function language_in_query( $name ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, it only picks what the screen shows.
		$code = isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? sanitize_key( wp_unslash( $_GET[ $name ] ) ) : '';

		foreach ( $this->get_languages() as $language ) {
			if ( $language['code'] === $code ) {
				return $language;
			}
		}

		return null;
	}

	/**
	 * Address of the editor where translating into a new language can start.
	 *
	 * The static front page, which is what a visitor of the language sees
	 * first, else the newest published entry of a translated type.
	 *
	 * @param string $lang_code Language the translations box opens on.
	 * @return string Unescaped address, empty when there is no entry to translate.
	 */
	private function translate_entry_url( $lang_code ) {
		$post_types = $this->get_translatable_post_types();
		$entry      = $this->front_page_id();

		if ( ! $entry || ! in_array( get_post_type( $entry ), $post_types, true ) ) {
			$newest = $post_types ? get_posts(
				array(
					'post_type'   => $post_types,
					'post_status' => 'publish',
					'numberposts' => 1,
					'fields'      => 'ids',
				)
			) : array();
			$entry  = $newest ? $newest[0] : 0;
		}

		$url = $entry ? (string) get_edit_post_link( $entry, 'raw' ) : '';

		return '' !== $url ? add_query_arg( 'multilify_tab', $lang_code, $url ) : '';
	}

	/**
	 * Whether another language already shows a flag.
	 *
	 * @param string $flag      Flag being saved.
	 * @param array  $languages Configured languages.
	 * @param string $except    Code of the language being edited, which may keep its own flag.
	 * @return bool True when a different language uses the same flag.
	 */
	public function flag_in_use( $flag, $languages, $except = '' ) {
		if ( '' === trim( (string) $flag ) ) {
			return false;
		}

		foreach ( $languages as $language ) {
			if ( $language['code'] !== $except && isset( $language['flag'] ) && $language['flag'] === $flag ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Languages offered when adding one: code, name in that language, flag, and
	 * the English name, which the search also matches.
	 *
	 * Picking one fills the add form; the fields stay editable, so a language
	 * that is not listed is still typed in by hand.
	 *
	 * @return array Map of language code to an array with "name", "flag" and "english".
	 */
	public function get_language_catalog() {
		$catalog = array(
			'en' => array( 'English', '🇬🇧', 'English' ),
			'de' => array( 'Deutsch', '🇩🇪', 'German' ),
			'fr' => array( 'Français', '🇫🇷', 'French' ),
			'es' => array( 'Español', '🇪🇸', 'Spanish' ),
			'it' => array( 'Italiano', '🇮🇹', 'Italian' ),
			'pt' => array( 'Português', '🇵🇹', 'Portuguese' ),
			'nl' => array( 'Nederlands', '🇳🇱', 'Dutch' ),
			'tr' => array( 'Türkçe', '🇹🇷', 'Turkish' ),
			'ar' => array( 'العربية', '🇸🇦', 'Arabic' ),
			'ru' => array( 'Русский', '🇷🇺', 'Russian' ),
			'ja' => array( '日本語', '🇯🇵', 'Japanese' ),
			'zh' => array( '中文', '🇨🇳', 'Chinese' ),
			'ko' => array( '한국어', '🇰🇷', 'Korean' ),
			'pl' => array( 'Polski', '🇵🇱', 'Polish' ),
			'uk' => array( 'Українська', '🇺🇦', 'Ukrainian' ),
			'el' => array( 'Ελληνικά', '🇬🇷', 'Greek' ),
			'sv' => array( 'Svenska', '🇸🇪', 'Swedish' ),
			'nb' => array( 'Norsk', '🇳🇴', 'Norwegian' ),
			'da' => array( 'Dansk', '🇩🇰', 'Danish' ),
			'fi' => array( 'Suomi', '🇫🇮', 'Finnish' ),
			'cs' => array( 'Čeština', '🇨🇿', 'Czech' ),
			'ro' => array( 'Română', '🇷🇴', 'Romanian' ),
			'hu' => array( 'Magyar', '🇭🇺', 'Hungarian' ),
			'bg' => array( 'Български', '🇧🇬', 'Bulgarian' ),
			'he' => array( 'עברית', '🇮🇱', 'Hebrew' ),
			'fa' => array( 'فارسی', '🇮🇷', 'Persian' ),
			'hi' => array( 'हिन्दी', '🇮🇳', 'Hindi' ),
			'id' => array( 'Bahasa Indonesia', '🇮🇩', 'Indonesian' ),
			'th' => array( 'ไทย', '🇹🇭', 'Thai' ),
			'vi' => array( 'Tiếng Việt', '🇻🇳', 'Vietnamese' ),
			'az' => array( 'Azərbaycanca', '🇦🇿', 'Azerbaijani' ),
			'ka' => array( 'ქართული', '🇬🇪', 'Georgian' ),
		);

		$list = array();

		foreach ( $catalog as $code => $entry ) {
			$list[ $code ] = array(
				'name'    => $entry[0],
				'flag'    => $entry[1],
				'english' => $entry[2],
			);
		}

		return $list;
	}

	/**
	 * Handle admin actions (add, edit, delete languages)
	 *
	 * Reads the form, hands it to a service and redirects. The rules live in
	 * the services, which every other way in goes through as well.
	 */
	public function handle_admin_actions() {
		// Only act on our own form submissions; this runs on every admin_init.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST['multilify_action'] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		check_admin_referer( 'multilify_action' );

		$action = sanitize_text_field( wp_unslash( $_POST['multilify_action'] ) );
		$added  = '';
		// A form that lacks its fields changes nothing and reports no error.
		$result = true;

		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The services take raw values and clean each one themselves.
		switch ( $action ) {
			case 'add_language':
			case 'edit_language':
				if ( ! isset( $_POST['lang_code'], $_POST['lang_name'], $_POST['lang_flag'] ) ) {
					break;
				}

				$code   = wp_unslash( $_POST['lang_code'] );
				$fields = array(
					'name' => wp_unslash( $_POST['lang_name'] ),
					'flag' => wp_unslash( $_POST['lang_flag'] ),
				);

				// Only the fields the form sent: the default language's dialog has
				// none, and saving it must keep what it holds.
				foreach ( $this->site_identity_keys() as $key ) {
					if ( isset( $_POST[ 'lang_' . $key ] ) ) {
						$fields[ $key ] = wp_unslash( $_POST[ 'lang_' . $key ] );
					}
				}

				$result = 'add_language' === $action
					? $this->add_language( array_merge( array( 'code' => $code ), $fields ) )
					: $this->update_language( $code, $fields );

				if ( 'add_language' === $action && true === $result ) {
					$added = sanitize_key( $code );
				}
				break;

			case 'delete_language':
				if ( isset( $_POST['lang_code'] ) ) {
					$result = $this->delete_language( wp_unslash( $_POST['lang_code'] ) );
				}
				break;

			case 'set_default':
				if ( isset( $_POST['default_language'] ) ) {
					$result = $this->set_default_language( wp_unslash( $_POST['default_language'] ) );
					// Picking the language that is the default already is confirmed like any other choice.
					$result = is_wp_error( $result ) ? $result : true;
				}
				break;

			case 'save_settings':
				// An unticked checkbox is not posted at all, so its absence means off.
				$result = $this->set_browser_redirect( isset( $_POST['browser_redirect'] ) );
				break;

			case 'save_keep_data':
				$result = $this->set_keep_data( isset( $_POST['keep_data'] ) );
				break;
		}
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		// The services do this themselves; a form that reached none still does.
		if ( ! is_wp_error( $result ) ) {
			$this->forget_cached();
		}

		// Redirect to prevent form resubmission.
		$redirect = admin_url( 'admin.php?page=multilify' );

		if ( is_wp_error( $result ) ) {
			$redirect = add_query_arg( 'multilify_error', $result->get_error_code(), $redirect );
		} elseif ( '' !== $added ) {
			$redirect = add_query_arg( 'multilify_added', $added, $redirect );
		} elseif ( $result ) {
			$redirect = add_query_arg( 'multilify_updated', '1', $redirect );
		}

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Add a language.
	 *
	 * Takes raw, unslashed values and cleans them. The caller checks who may do this.
	 *
	 * @since 1.11.0
	 *
	 * @param array $language {
	 *     The language.
	 *
	 *     @type string $code       Language code, 2 to 5 letters.
	 *     @type string $name       Optional. Name shown for it. Default the code.
	 *     @type string $flag       Optional. Flag shown for it, which no other language may use.
	 *     @type string $site_title Optional. Site title in the language.
	 *     @type string $tagline    Optional. Tagline in the language.
	 * }
	 * @return true|WP_Error True when it was added, else the reason it was not.
	 */
	public function add_language( array $language ) {
		$languages = $this->get_languages();
		$new_lang  = array(
			'code' => sanitize_key( isset( $language['code'] ) ? $language['code'] : '' ),
			'name' => trim( sanitize_text_field( isset( $language['name'] ) ? $language['name'] : '' ) ),
			'flag' => sanitize_text_field( isset( $language['flag'] ) ? $language['flag'] : '' ),
		);

		// Name is optional; fall back to the code so it is never an empty/whitespace string.
		if ( '' === $new_lang['name'] ) {
			$new_lang['name'] = $new_lang['code'];
		}

		// Validate language code.
		if ( ! preg_match( '/^[a-z]{2,5}$/', $new_lang['code'] ) ) {
			return $this->language_error( 'invalid_code' );
		}

		// Reject duplicates: a language code must be unique.
		if ( $this->language_code_exists( $new_lang['code'], $languages ) ) {
			return $this->language_error( 'duplicate_code' );
		}

		// Two languages with one flag cannot be told apart in the switcher.
		if ( $this->flag_in_use( $new_lang['flag'], $languages ) ) {
			return $this->language_error( 'duplicate_flag' );
		}

		// A code becomes a top level URL prefix whose rewrite rules sit
		// above the core ones, so a code WordPress already answers to
		// would quietly take that address over.
		$conflict = $this->language_code_conflict( $new_lang['code'] );

		if ( '' !== $conflict ) {
			return $this->language_error( $conflict );
		}

		// A blank field means the site's own, so it is not stored at all.
		$languages[] = array_merge( $new_lang, array_filter( $this->clean_site_identity( $language ), 'strlen' ) );

		if ( ! $this->store_option( 'multilify_languages', $languages ) ) {
			return $this->language_error( 'not_saved' );
		}

		$this->request_rewrite_flush();
		$this->forget_cached();

		return true;
	}

	/**
	 * Change a language's name, flag, site title or tagline.
	 *
	 * Takes raw, unslashed values and cleans them. A field left out keeps what
	 * it holds. The code is immutable, because translation meta is keyed by it,
	 * so one among the fields is ignored. The caller checks who may do this.
	 *
	 * @since 1.11.0
	 *
	 * @param string $code   Code of the language to change.
	 * @param array  $fields Any of name, flag, site_title and tagline. A blank name becomes the code, a blank title or tagline the site's own.
	 * @return bool|WP_Error True when something changed, false when it was saved as it was, else the reason it was not saved.
	 */
	public function update_language( $code, array $fields ) {
		$code      = sanitize_key( $code );
		$languages = $this->get_languages();
		$at        = null;

		foreach ( $languages as $index => $language ) {
			if ( isset( $language['code'] ) && $language['code'] === $code ) {
				$at = $index;
				break;
			}
		}

		if ( null === $at ) {
			return $this->language_error( 'not_found' );
		}

		$saved  = $languages[ $at ];
		$edited = $saved;

		if ( isset( $fields['name'] ) ) {
			$name = trim( sanitize_text_field( $fields['name'] ) );
			// Name is optional; fall back to the code.
			$edited['name'] = '' !== $name ? $name : $code;
		}

		if ( isset( $fields['flag'] ) ) {
			$saved_flag     = isset( $saved['flag'] ) ? $saved['flag'] : '';
			$edited['flag'] = sanitize_text_field( $fields['flag'] );

			// Only a new flag is checked: an install from before 1.8.0 may already
			// share one between two languages, and renaming either must still work.
			if ( $edited['flag'] !== $saved_flag && $this->flag_in_use( $edited['flag'], $languages, $code ) ) {
				return $this->language_error( 'duplicate_flag' );
			}
		}

		foreach ( $this->clean_site_identity( $fields ) as $key => $value ) {
			if ( '' === $value ) {
				unset( $edited[ $key ] );
			} else {
				$edited[ $key ] = $value;
			}
		}

		// Saved as it was: nothing to write, and nothing to report.
		$changed = $saved !== $edited;

		if ( $changed ) {
			$languages[ $at ] = $edited;

			if ( ! $this->store_option( 'multilify_languages', $languages ) ) {
				return $this->language_error( 'not_saved' );
			}
		}

		$this->forget_cached();

		return $changed;
	}

	/**
	 * Remove a language from the list. Its translations stay in the database.
	 *
	 * The caller checks who may do this.
	 *
	 * @since 1.11.0
	 *
	 * @param string $code Code of the language to remove.
	 * @return true|WP_Error True when it was removed, else the reason it was not.
	 */
	public function delete_language( $code ) {
		$code      = sanitize_key( $code );
		$languages = $this->get_languages();

		// The default language must always resolve to a real entry.
		if ( $code === $this->get_default_language() ) {
			return $this->language_error( 'delete_default' );
		}

		if ( ! $this->language_code_exists( $code, $languages ) ) {
			return $this->language_error( 'not_found' );
		}

		$languages = array_filter(
			$languages,
			function ( $lang ) use ( $code ) {
				return $lang['code'] !== $code;
			}
		);

		if ( ! $this->store_option( 'multilify_languages', array_values( $languages ) ) ) {
			return $this->language_error( 'not_saved' );
		}

		$this->request_rewrite_flush();
		// Completion figures, sitemaps and routes all depend on the language
		// list, and a language that comes back must not inherit what it had.
		$this->forget_cached();

		return true;
	}

	/**
	 * Make a language the default one.
	 *
	 * The caller checks who may do this. Storing the option asks for the
	 * rewrite flush, through the hooks set in the constructor.
	 *
	 * @since 1.11.0
	 *
	 * @param string $code Code of the language.
	 * @return bool|WP_Error True when the default changed, false when it was the default already, else the reason it was not set.
	 */
	public function set_default_language( $code ) {
		$code      = sanitize_key( $code );
		$languages = $this->get_languages();

		// Only an existing language may become the default.
		if ( ! $this->language_code_exists( $code, $languages ) ) {
			return $this->language_error( 'not_found' );
		}

		$current = $this->get_default_language();

		// The language that stops being the default gets a prefix now, and
		// the /de/ section of a German site would go quiet under it.
		if ( $current !== $code && $this->language_code_exists( $current, $languages ) && '' !== $this->language_code_conflict( $current ) ) {
			return $this->language_error( 'default_in_use' );
		}

		// Written even when it is the default already: a site from before 1.10.0
		// may have none stored, and get_default_language() only assumes one.
		if ( ! $this->store_option( 'multilify_default_language', $code ) ) {
			return $this->language_error( 'not_saved' );
		}

		$this->forget_cached();

		return $current !== $code;
	}

	/**
	 * Turn the redirect of first-time visitors to their browser's language on or off.
	 *
	 * The caller checks who may do this.
	 *
	 * @since 1.11.0
	 *
	 * @param bool $on Whether the site root redirects.
	 * @return bool|WP_Error True when the setting changed, false when it was that way already, else the reason it was not saved.
	 */
	public function set_browser_redirect( $on ) {
		$redirect_on = $on ? '1' : '0';
		$changed     = ( get_option( 'multilify_browser_redirect', '1' ) !== $redirect_on );

		if ( $changed && ! $this->store_option( 'multilify_browser_redirect', $redirect_on, true ) ) {
			return $this->language_error( 'not_saved' );
		}

		$this->forget_cached();

		return $changed;
	}

	/**
	 * Keep the languages and translations when the plugin is deleted, or let them go with it.
	 *
	 * The caller checks who may do this. Read by uninstall.php alone.
	 *
	 * @since 1.11.0
	 *
	 * @param bool $on Whether deleting the plugin leaves its data in the database.
	 * @return bool|WP_Error True when the setting changed, false when it was that way already, else the reason it was not saved.
	 */
	public function set_keep_data( $on ) {
		$keep    = $on ? '1' : '0';
		$changed = ( get_option( 'multilify_keep_data', '0' ) !== $keep );

		// Not autoloaded: no page of the site reads it. Deleting the plugin acts
		// on what is stored, so a choice that was not stored is never confirmed.
		if ( $changed && ! $this->store_option( 'multilify_keep_data', $keep, false ) ) {
			return $this->language_error( 'not_saved' );
		}

		return $changed;
	}

	/**
	 * The sentence that explains why a language was not saved.
	 *
	 * The settings screen and the errors of the services both read it here.
	 *
	 * @since 1.11.0
	 *
	 * @param string $key Error key.
	 * @return string Sentence, a general one for a key that is not known.
	 */
	public function get_error_message( $key ) {
		$messages = array(
			'duplicate_code' => __( 'That language code is already in use. Pick a code no other language uses.', 'multilify' ),
			'invalid_code'   => __( 'Use 2 to 5 lowercase letters for a language code, such as tr, en or de.', 'multilify' ),
			'not_found'      => __( 'That language is not in the list.', 'multilify' ),
			'delete_default' => __( 'Set another language as the default before deleting this one.', 'multilify' ),
			'reserved_code'  => __( 'WordPress already serves that address, so a language cannot take it. Pick another code.', 'multilify' ),
			'code_in_use'    => __( 'A post or page already lives at that address. Change its slug first, or pick another code.', 'multilify' ),
			/* translators: %s: address prefix, such as /de/. */
			'default_in_use' => sprintf( __( 'The current default would move to %s, but your site already uses that address. Change that address first.', 'multilify' ), '/' . $this->get_default_language() . '/' ),
			'duplicate_flag' => __( 'Another language already uses that flag. Pick a different one.', 'multilify' ),
		);

		return isset( $messages[ $key ] ) ? $messages[ $key ] : __( 'That did not go through. Try again.', 'multilify' );
	}

	/**
	 * Build the error a language or settings service returns.
	 *
	 * @param string $key Error key.
	 * @return WP_Error The key as its code, with the sentence the settings screen shows for it.
	 */
	private function language_error( $key ) {
		return new WP_Error( $key, $this->get_error_message( $key ) );
	}

	/**
	 * Write an option and tell whether the site holds that value now.
	 *
	 * WordPress answers false from update_option() for a value stored that way
	 * already and for a write that failed alike, so what is stored is read back.
	 *
	 * @param string    $option   Option name.
	 * @param mixed     $value    Value to store.
	 * @param bool|null $autoload Optional. Whether WordPress loads it on every request. Default null, which leaves that to WordPress.
	 * @return bool Whether the option holds the value.
	 */
	private function store_option( $option, $value, $autoload = null ) {
		update_option( $option, $value, $autoload );

		return get_option( $option ) === $value;
	}

	/**
	 * Clean a language's own site title and tagline the way core cleans the site's.
	 *
	 * @param array $fields Raw fields of a language.
	 * @return array The cleaned ones that were given, by record key.
	 */
	private function clean_site_identity( $fields ) {
		$identity = array();

		foreach ( $this->site_identity_keys() as $option => $key ) {
			if ( isset( $fields[ $key ] ) && is_string( $fields[ $key ] ) ) {
				$identity[ $key ] = trim( (string) sanitize_option( $option, $fields[ $key ] ) );
			}
		}

		return $identity;
	}

	/**
	 * List the configured languages for a theme or another plugin.
	 *
	 * @since 1.11.0
	 *
	 * @return array[] Languages in their order, each with code, name, flag and default (bool).
	 */
	public function get_language_list() {
		$default = $this->get_default_language();
		$list    = array();

		foreach ( $this->get_languages() as $language ) {
			$name = isset( $language['name'] ) ? trim( (string) $language['name'] ) : '';

			$list[] = array(
				'code'    => $language['code'],
				// Name is optional; the switcher falls back to the code as well.
				'name'    => '' !== $name ? $name : $language['code'],
				'flag'    => isset( $language['flag'] ) ? trim( (string) $language['flag'] ) : '',
				'default' => $language['code'] === $default,
			);
		}

		return $list;
	}

	/**
	 * Check whether a language code already exists.
	 *
	 * @param string $code      Language code to look for.
	 * @param array  $languages Existing languages list.
	 * @return bool
	 */
	private function language_code_exists( $code, $languages ) {
		foreach ( $languages as $language ) {
			if ( isset( $language['code'] ) && $language['code'] === $code ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Find what a language code would take the address of.
	 *
	 * The per-language rewrite rules are registered at the top, so /{code}/ wins
	 * over whatever WordPress served there before. Both cases are refused rather
	 * than warned about, because the loser goes quiet with no sign of why.
	 *
	 * @param string $code Language code about to become a prefix.
	 * @return string Error key, or an empty string when the code is free.
	 */
	private function language_code_conflict( $code ) {
		global $wp_rewrite;

		// The words WordPress itself answers to at the top level. A code of
		// atom took the Atom feed's address, and admin or login the shortcut
		// WordPress sends to the dashboard or the login screen.
		$reserved = array_merge(
			array( 'page', 'wp', 'index', 'tag', 'date', 'type', 'order', 'paged', 'cpage', 'rest', 'admin', 'login', 'dashboard' ),
			$this->reserved_slugs()
		);

		if ( in_array( $code, $reserved, true ) ) {
			return 'reserved_code';
		}

		// And the addresses this site adds: posts at /de/%postname%/, a type or
		// its archive at /de/, a category shown without its base. Built afresh:
		// the stored rules can be older than a plugin that came or went.
		foreach ( (array) $wp_rewrite->rewrite_rules() as $regex => $query ) {
			if ( preg_match( '#^\^?(' . preg_quote( $wp_rewrite->root, '#' ) . ')?\(?' . $code . '[/$)]#', $regex ) && ! preg_match( '/[?&]lang=/', $query ) ) {
				return 'reserved_code';
			}
		}

		// Under /%category%/%postname%/ a category opens its posts' addresses.
		$category = get_category_by_slug( $code );

		if ( $category && ! $category->parent && 0 === strpos( $wp_rewrite->permalink_structure, '/' . $wp_rewrite->root . '%category%' ) ) {
			return 'reserved_code';
		}

		foreach ( $this->get_translatable_post_types() as $post_type ) {
			if ( get_page_by_path( $code, OBJECT, $post_type ) instanceof WP_Post ) {
				return 'code_in_use';
			}
		}

		return '';
	}

	/**
	 * Flags offered by the picker, keyed by the language code they suit.
	 *
	 * A starting point rather than a closed list; the picker keeps a free text
	 * field so any other emoji or symbol can still be used.
	 *
	 * @return array Map of language code to flag emoji.
	 */
	public function get_flag_choices() {
		$choices = array(
			'en' => '🇬🇧',
			'us' => '🇺🇸',
			'tr' => '🇹🇷',
			'de' => '🇩🇪',
			'fr' => '🇫🇷',
			'es' => '🇪🇸',
			'it' => '🇮🇹',
			'pt' => '🇵🇹',
			'br' => '🇧🇷',
			'nl' => '🇳🇱',
			'pl' => '🇵🇱',
			'ru' => '🇷🇺',
			'ua' => '🇺🇦',
			'ar' => '🇸🇦',
			'zh' => '🇨🇳',
			'ja' => '🇯🇵',
			'ko' => '🇰🇷',
			'hi' => '🇮🇳',
			'id' => '🇮🇩',
			'gr' => '🇬🇷',
			'se' => '🇸🇪',
			'no' => '🇳🇴',
			'dk' => '🇩🇰',
			'fi' => '🇫🇮',
			'cz' => '🇨🇿',
			'ro' => '🇷🇴',
			'hu' => '🇭🇺',
			'bg' => '🇧🇬',
			'il' => '🇮🇱',
			'th' => '🇹🇭',
			'vn' => '🇻🇳',
			'az' => '🇦🇿',
		);

		/**
		 * Filter the flags offered in the language picker.
		 *
		 * @param array $choices Map of language code to flag emoji.
		 */
		return apply_filters( 'multilify_flag_choices', $choices );
	}

	/**
	 * Post types that get translation meta boxes.
	 *
	 * Filterable so custom post types, including WooCommerce products, can opt in.
	 *
	 * @return array List of post type slugs.
	 */
	public function get_translatable_post_types() {
		/**
		 * Filter which post types Multilify adds translation meta boxes to.
		 *
		 * @param array $post_types Post type slugs. Defaults to post and page.
		 */
		$post_types = apply_filters( 'multilify_post_types', array( 'post', 'page' ) );

		return array_values( array_filter( array_map( 'sanitize_key', (array) $post_types ) ) );
	}

	/**
	 * Count the published entries that can carry a translation.
	 *
	 * @return int Number of translatable entries.
	 */
	public function count_translatable_entries() {
		$cache_key = $this->cache_key( 'translatable_total' );
		$cached    = wp_cache_get( $cache_key, 'multilify' );

		if ( false !== $cached ) {
			return (int) $cached;
		}

		$total = 0;

		foreach ( $this->get_translatable_post_types() as $post_type ) {
			$counts = wp_count_posts( $post_type );

			if ( isset( $counts->publish ) ) {
				$total += (int) $counts->publish;
			}
		}

		wp_cache_set( $cache_key, $total, 'multilify', 5 * MINUTE_IN_SECONDS );

		return $total;
	}

	/**
	 * Count how many entries are translated per language.
	 *
	 * Gives the settings page a real completion figure instead of asking the
	 * user to open every post to find out. Translated means what it means
	 * everywhere else: a title or content of its own (has_translated_text()).
	 *
	 * @param array $languages Languages to report on.
	 * @return array Map of language code to translated entry count.
	 */
	public function get_translation_progress( $languages ) {
		global $wpdb;

		$cache_key = $this->cache_key( 'translation_progress' );
		$cached    = wp_cache_get( $cache_key, 'multilify' );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$progress   = array();
		$post_types = $this->get_translatable_post_types();

		if ( empty( $post_types ) ) {
			return $progress;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );

		foreach ( $languages as $language ) {
			$query_args = array_merge( array( '_multilang_title_' . $language['code'], '_multilang_content_' . $language['code'] ), $post_types );

			// A per-language count over indexed meta; cached for five minutes.
			// The type placeholders are built above, one %s per type.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$count = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT p.ID)
					FROM {$wpdb->postmeta} pm
					INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
					WHERE pm.meta_key IN ( %s, %s )
					AND TRIM(pm.meta_value) <> ''
					AND p.post_status = 'publish'
					AND p.post_type IN ( {$placeholders} )",
					$query_args
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

			$progress[ $language['code'] ] = (int) $count;
		}

		wp_cache_set( $cache_key, $progress, 'multilify', 5 * MINUTE_IN_SECONDS );

		return $progress;
	}

	/**
	 * Add translation meta boxes
	 *
	 * @param string       $post_type Post type of the screen being built. Unused; every
	 *                                translatable type is registered in one pass.
	 * @param WP_Post|null $post      Entry being edited, when there is one.
	 */
	public function add_translation_meta_boxes( $post_type = '', $post = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature set by the add_meta_boxes action.
		$post_types = $this->get_translatable_post_types();
		$languages  = $this->get_languages();
		$default    = $this->get_default_language();

		// With no other language the box would only ask for the original a second
		// time. An entry that already holds something in it keeps the box.
		if ( ! array_diff( wp_list_pluck( $languages, 'code' ), array( $default ) ) ) {
			$held = '';

			foreach ( $post instanceof WP_Post ? array( 'title', 'slug', 'content', 'excerpt' ) : array() as $field ) {
				$held .= $this->get_translation( $post->ID, $field, $default );
			}

			if ( '' === $held ) {
				return;
			}
		}

		// One panel for every language, switched with tabs: a box per language
		// stacked four or more panels under the editor.
		foreach ( $post_types as $type ) {
			add_meta_box(
				'multilify_translations',
				__( 'Translations', 'multilify' ),
				array( $this, 'render_translations_meta_box' ),
				$type,
				'normal',
				'high'
			);
		}
	}

	/**
	 * Add a Languages column to the list of every translatable post type.
	 *
	 * The settings screen counts translations per language; this is the same
	 * fact per entry, where an editor decides what to translate next. With one
	 * language there is nothing to compare, so the column stays away.
	 */
	public function register_language_columns() {
		if ( count( $this->get_languages() ) < 2 ) {
			return;
		}

		foreach ( $this->get_translatable_post_types() as $post_type ) {
			add_filter( 'manage_' . $post_type . '_posts_columns', array( $this, 'add_languages_column' ) );
			add_action( 'manage_' . $post_type . '_posts_custom_column', array( $this, 'render_languages_column' ), 10, 2 );
		}
	}

	/**
	 * Place the column right after the title, ahead of the dates and counts.
	 *
	 * @param array $columns Columns of the list, keyed by name.
	 * @return array Columns with the language column added.
	 */
	public function add_languages_column( $columns ) {
		$label = __( 'Languages', 'multilify' );
		$added = array();

		foreach ( $columns as $name => $heading ) {
			$added[ $name ] = $heading;

			if ( 'title' === $name ) {
				$added['multilify_languages'] = $label;
			}
		}

		// A list without a title column takes it last.
		if ( ! isset( $added['multilify_languages'] ) ) {
			$added['multilify_languages'] = $label;
		}

		return $added;
	}

	/**
	 * Print one badge per language, filled in once the entry has text in it.
	 *
	 * The list query primes the post meta cache, so these reads cost no query.
	 * The default language is left out: the entry itself is that language.
	 *
	 * @param string $column  Column being printed.
	 * @param int    $post_id Entry of the row.
	 */
	public function render_languages_column( $column, $post_id ) {
		if ( 'multilify_languages' !== $column ) {
			return;
		}

		$default = $this->get_default_language();

		echo '<ul class="multilify-langs">';

		foreach ( $this->get_languages() as $language ) {
			if ( $default === $language['code'] ) {
				continue;
			}

			$name       = '' !== trim( (string) $language['name'] ) ? $language['name'] : $language['code'];
			$translated = $this->has_translated_text( $post_id, $language['code'] );

			if ( $translated ) {
				/* translators: %s: language name. */
				$state = sprintf( __( '%s: translated', 'multilify' ), $name );
			} else {
				/* translators: %s: language name. */
				$state = sprintf( __( '%s: not translated', 'multilify' ), $name );
			}

			printf(
				'<li class="multilify-langs__code%1$s" title="%2$s"><span aria-hidden="true">%3$s</span><span class="screen-reader-text">%2$s</span></li>',
				esc_attr( $translated ? ' is-translated' : '' ),
				esc_attr( $state ),
				esc_html( $language['code'] )
			);
		}

		echo '</ul>';
	}

	/**
	 * Render the translations box: one tab and one panel per language.
	 *
	 * @param WP_Post $post Post being edited.
	 */
	public function render_translations_meta_box( $post ) {
		$languages = $this->get_languages();
		$default   = $this->get_default_language();
		$active    = $default;
		$asked     = $this->language_in_query( 'multilify_tab' );

		// Open on the first language a translator works in, not the original.
		foreach ( $languages as $language ) {
			if ( $language['code'] !== $default ) {
				$active = $language['code'];
				break;
			}
		}

		// Unless the link here named one, as the notice after adding a language does.
		if ( $asked ) {
			$active = $asked['code'];
		}

		include MULTILIFY_INCLUDES_DIR . 'views/translations-box.php';
	}

	/**
	 * Render one language's fields inside the translations box.
	 *
	 * @param WP_Post $post    Entry being edited.
	 * @param array   $metabox Array with an "args" entry holding the language.
	 */
	public function render_translation_meta_box( $post, $metabox ) {
		$language  = $metabox['args']['language'];
		$lang_code = $language['code'];

		// Get saved translations.
		$title   = get_post_meta( $post->ID, '_multilang_title_' . $lang_code, true );
		$content = get_post_meta( $post->ID, '_multilang_content_' . $lang_code, true );
		$slug    = get_post_meta( $post->ID, '_multilang_slug_' . $lang_code, true );

		// An entry without a name yet has no address, and plain permalinks have
		// no place for a language's: the one built for them answers 404.
		$address = '' !== $this->entry_slug( $post, $lang_code ) && '' !== (string) get_option( 'permalink_structure' ) ? $this->get_language_url( $lang_code, $post->ID ) : '';

		wp_nonce_field( 'multilify_save_' . $lang_code, 'multilify_nonce_' . $lang_code );

		include MULTILIFY_INCLUDES_DIR . 'views/meta-box.php';
	}

	/**
	 * Keep the translations in every revision of a translatable entry.
	 *
	 * WordPress 6.4 and later copy the meta keys listed here into each revision
	 * and back when a revision is restored, so restoring an older version
	 * brings back the translations written beside it. Slugs stay out:
	 * restoring one would move a live address without its redirect.
	 *
	 * The keys are listed only while WordPress copies the entry's saved
	 * translations into a revision, compares them with the last revision, or
	 * restores them. Everywhere else they stay out: an autosave (classic or
	 * REST) stores the request's meta as sent, and restoring that autosave
	 * copied unfiltered markup onto the entry past the save rule of
	 * save_translation_meta(). A preview read stale translations from the
	 * user's autosave the same way.
	 *
	 * A restore brings back only the languages the revision holds. A language
	 * translated after it, or every language when it holds none (a revision
	 * from before 1.9.0, or an autosave), keeps its current translation;
	 * restoring deleted it.
	 *
	 * @param string[] $keys      Meta keys WordPress revisions for this post type.
	 * @param string   $post_type Post type of the entry.
	 * @return string[] The keys, with the translation keys of the languages concerned.
	 */
	public function add_revisioned_translation_keys( $keys, $post_type ) {
		if ( ! in_array( $post_type, $this->get_translatable_post_types(), true ) ) {
			return $keys;
		}

		$restoring = doing_action( 'wp_restore_post_revision' );

		if ( ! $restoring && ! doing_action( '_wp_put_post_revision' ) && ! doing_filter( 'wp_save_post_revision_post_has_changed' ) ) {
			return $keys;
		}

		$codes = wp_list_pluck( $this->get_languages(), 'code' );

		if ( $restoring ) {
			if ( null === $this->restoring_revision || wp_is_post_autosave( $this->restoring_revision ) ) {
				return $keys;
			}

			$codes = $this->revision_languages( $this->restoring_revision, $codes );
		}

		foreach ( $codes as $code ) {
			foreach ( array( 'title', 'content', 'excerpt' ) as $field ) {
				$keys[] = '_multilang_' . $field . '_' . $code;
			}
		}

		return array_values( array_unique( $keys ) );
	}

	/**
	 * Remember which revision is being restored, for add_revisioned_translation_keys().
	 *
	 * Runs just before WordPress copies the revision's meta back.
	 *
	 * @param int $post_id     Entry being restored. Unused.
	 * @param int $revision_id Revision it is restored from.
	 */
	public function note_restored_revision( $post_id, $revision_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Signature set by the wp_restore_post_revision action.
		$this->restoring_revision = (int) $revision_id;
	}

	/**
	 * Languages a revision holds a translated title, content or excerpt for.
	 *
	 * @param int      $revision_id Revision.
	 * @param string[] $codes       Language codes to look for.
	 * @return string[] The codes the revision carries at least one key of.
	 */
	private function revision_languages( $revision_id, $codes ) {
		$keys = array_keys( get_post_meta( $revision_id ) );

		return array_values(
			array_filter(
				$codes,
				function ( $code ) use ( $keys ) {
					return (bool) array_intersect( array( '_multilang_title_' . $code, '_multilang_content_' . $code, '_multilang_excerpt_' . $code ), $keys );
				}
			)
		);
	}

	/**
	 * Filter restored translations with the save rule of set_translation().
	 *
	 * Runs after WordPress copied the revision's meta back. A revision holds
	 * what the entry held, which was filtered when it was saved; this keeps a
	 * restore by a user without unfiltered HTML from ever placing markup that
	 * user could not have saved, the way core filters a restored post_content.
	 *
	 * Only the languages the revision holds are filtered, which are the ones
	 * the restore brought back. A language translated since kept its text, and
	 * filtering that took an administrator's markup out of a translation this
	 * restore never placed.
	 *
	 * @param int $post_id     Entry restored.
	 * @param int $revision_id Revision it was restored from.
	 */
	public function filter_restored_translations( $post_id, $revision_id ) {
		$this->restoring_revision = null;

		// Core keeps block CSS by edit_css alone, so a user trusted with markup
		// and not with CSS still has a restored content filtered.
		$trusted = current_user_can( 'unfiltered_html' ) && current_user_can( 'edit_css' );

		// An autosave restores no translation, see add_revisioned_translation_keys().
		if ( $trusted || wp_is_post_autosave( $revision_id ) || ! in_array( get_post_type( $post_id ), $this->get_translatable_post_types(), true ) ) {
			return;
		}

		foreach ( $this->revision_languages( $revision_id, wp_list_pluck( $this->get_languages(), 'code' ) ) as $code ) {
			foreach ( array( 'title', 'content', 'excerpt' ) as $field ) {
				$value = get_post_meta( $post_id, '_multilang_' . $field . '_' . $code, true );

				if ( ! is_string( $value ) || '' === $value ) {
					continue;
				}

				$filtered = $this->filter_translation_value( $field, $value );

				if ( $filtered !== $value ) {
					$this->save_translation_field( $post_id, $field, $code, $filtered );
				}
			}
		}
	}

	/**
	 * A translated title, content or excerpt as the current user may store it.
	 *
	 * Core's own rule for post_title, post_content and post_excerpt: markup is
	 * kept as typed for a user trusted with unfiltered HTML and filtered for
	 * everybody else. An administrator's iframe or form vanished otherwise.
	 * Core filters post_excerpt with the content's rule (excerpt_save_pre), so
	 * links and emphasis in it are kept.
	 *
	 * @param string $field title, content or excerpt.
	 * @param string $value Value as typed, unslashed.
	 * @return string The value to store.
	 */
	private function filter_translation_value( $field, $value ) {
		// Since WordPress 7.0 a block's custom CSS is dropped from post_content for
		// a user without edit_css, ahead of the markup filter, which keeps it.
		// Core's function takes slashed text and returns it slashed.
		if ( 'content' === $field && function_exists( 'wp_strip_custom_css_from_blocks' ) && ! current_user_can( 'edit_css' ) ) {
			$value = wp_unslash( wp_strip_custom_css_from_blocks( wp_slash( $value ) ) );
		}

		if ( current_user_can( 'unfiltered_html' ) ) {
			return $value;
		}

		return 'title' === $field ? wp_kses( $value, 'title_save_pre' ) : wp_kses_post( $value );
	}

	/**
	 * The language a language name is written in, when the catalog wrote it.
	 *
	 * A screen reader reads "Français" with the admin's voice unless the name
	 * carries its own language. Only the catalog's names are tagged: a name the
	 * admin typed may be in any language, and tagging it with the code would
	 * have it read with the wrong voice.
	 *
	 * @param string $code Language code.
	 * @param string $name Name shown for the language.
	 * @return string The code for a name taken from the catalog, an empty string otherwise.
	 */
	public function catalog_name_language( $code, $name ) {
		$catalog = $this->get_language_catalog();

		if ( isset( $catalog[ $code ] ) && $catalog[ $code ]['name'] === $name ) {
			return $code;
		}

		return '';
	}

	/**
	 * Save translation meta
	 *
	 * @param int $post_id Post being saved.
	 */
	public function save_translation_meta( $post_id ) {
		// Check if autosave.
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		// Check user permissions.
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// Revisions carry no meta boxes of their own.
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}

		if ( ! in_array( get_post_type( $post_id ), $this->get_translatable_post_types(), true ) ) {
			return;
		}

		// Only the entry the form belongs to is saved. A save_post callback that
		// saved another entry in the same request wrote this form's translations
		// into that entry too. Every write below verifies its own nonce.
		if ( ! isset( $_POST['post_ID'] ) || (int) $_POST['post_ID'] !== (int) $post_id ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only compared; each language's fields are saved after its nonce is verified.
			return;
		}

		$languages = $this->get_languages();

		foreach ( $languages as $language ) {
			$lang_code = $language['code'];

			// Verify nonce.
			if ( ! isset( $_POST[ 'multilify_nonce_' . $lang_code ] ) ||
				! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ 'multilify_nonce_' . $lang_code ] ) ), 'multilify_save_' . $lang_code ) ) {
				continue;
			}

			$fields = array();

			foreach ( self::TRANSLATION_FIELDS as $field ) {
				$name = 'multilang_' . $field . '_' . $lang_code;

				if ( isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ) {
					$fields[ $field ] = wp_unslash( $_POST[ $name ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- set_translation() filters it with core's own rule for the field.
				}
			}

			$this->set_translation( $post_id, $lang_code, $fields );
		}
	}

	/**
	 * Store an entry's translation into one language.
	 *
	 * The editor and every other caller store through here. The text is filtered as core
	 * filters the entry's own for the current user, so without a user who may
	 * write unfiltered HTML, on the command line too, markup is filtered. The
	 * caller checks who may edit the entry.
	 *
	 * Nothing is written when any part of the call is refused. A field WordPress
	 * did not store is another matter: the error is not_saved, and its data names
	 * the fields under failed and what is stored now under stored.
	 *
	 * @since 1.11.0
	 *
	 * @param int    $post_id Entry of a translated type.
	 * @param string $lang    Code of a configured language.
	 * @param array  $fields  Any of title, content, excerpt and slug, as raw, unslashed strings. A blank one removes that part of the translation.
	 * @return array|WP_Error What is stored now for each field given, an empty string for a removed one, or the reason nothing was written, or the fields that were not stored.
	 */
	public function set_translation( $post_id, $lang, array $fields ) {
		// The messages below name a caller's mistake and no visitor or editor
		// sees them, so they are not translated.
		foreach ( $fields as $field => $value ) {
			if ( ! in_array( $field, self::TRANSLATION_FIELDS, true ) || ! is_string( $value ) ) {
				return new WP_Error( 'invalid_field', sprintf( 'A translation holds title, content, excerpt and slug, each a string. Refused: %s.', $field ) );
			}
		}

		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;

		// get_post( 0 ) would read the global post instead.
		if ( $post_id < 1 || ! get_post( $post_id ) instanceof WP_Post ) {
			return new WP_Error( 'invalid_post', 'That entry does not exist.' );
		}

		if ( ! in_array( get_post_type( $post_id ), $this->get_translatable_post_types(), true ) ) {
			return new WP_Error( 'invalid_post_type', 'Entries of that type are not translated.' );
		}

		if ( ! $this->language_code_exists( $lang, $this->get_languages() ) ) {
			return $this->language_error( 'not_found' );
		}

		$stored  = array();
		$failed  = array();
		$written = false;

		// In the class's order, not the caller's, so every caller sets off the meta hooks alike.
		foreach ( self::TRANSLATION_FIELDS as $field ) {
			if ( ! isset( $fields[ $field ] ) ) {
				continue;
			}

			if ( 'slug' === $field ) {
				$previous = $this->get_translation( $post_id, 'slug', $lang );
				$value    = $this->prepare_translated_slug( $post_id, $lang, $fields[ $field ] );
				$held     = $this->hold_old_translated_slug( $post_id, $lang, $previous, $value );

				// Moved without the hold, the address it left would redirect
				// nowhere and be anybody's, so the slug stays.
				if ( false === $held ) {
					$failed[]         = $field;
					$stored[ $field ] = $previous;

					continue;
				}
			} else {
				// sanitize_text_field() is not used: it removed %50 from
				// "%50 indirim", the way Turkish writes a percentage.
				$value = 'content' === $field ? $fields[ $field ] : trim( $fields[ $field ] );
				$value = $this->filter_translation_value( $field, $value );
			}

			// The meta hooks drop the cached routes of both the old and the new slug.
			$written          = $this->save_translation_field( $post_id, $field, $lang, $value ) || $written;
			$stored[ $field ] = $this->get_translation( $post_id, $field, $lang );

			// WordPress answers false for a row that is that way already and
			// for a write that failed alike, so what is stored is compared.
			if ( ( '' === trim( $value ) ? '' : $value ) !== $stored[ $field ] ) {
				$failed[] = $field;

				// The slug stayed where it was, so the address held for it is
				// the entry's own and no old one.
				if ( 'slug' === $field && $held && $previous === $stored[ $field ] ) {
					delete_metadata_by_mid( 'post', $held );
				}
			} elseif ( 'slug' === $field && '' !== $value ) {
				// An old address taken back is the entry's own again. Only now:
				// dropped before the write, it stopped redirecting for a slug
				// WordPress did not store.
				delete_post_meta( $post_id, '_multilang_old_slug_' . $lang, $value );
			}
		}

		if ( $written ) {
			/**
			 * Fires after an entry's translation into one language was written.
			 *
			 * Once per call, however many fields it held, and not when every
			 * field was stored that way already.
			 *
			 * @since 1.11.0
			 *
			 * @param int    $post_id Entry.
			 * @param string $lang    Language code.
			 * @param array  $stored  What is stored now for each field of the call, an empty string for a removed one.
			 */
			do_action( 'multilify_translation_saved', $post_id, $lang, $stored );
		}

		// Said after the action, which a field that was stored has still earned.
		if ( $failed ) {
			return new WP_Error(
				'not_saved',
				sprintf( 'WordPress did not store: %s.', implode( ', ', $failed ) ),
				array(
					'failed' => $failed,
					'stored' => $stored,
				)
			);
		}

		return $stored;
	}

	/**
	 * Clean a translated slug and make it unique.
	 *
	 * @param int    $post_id Entry.
	 * @param string $lang    Language code.
	 * @param string $slug    Slug as typed.
	 * @return string Slug to store, empty when the translation gets none.
	 */
	private function prepare_translated_slug( $post_id, $lang, $slug ) {
		$new_slug = sanitize_title( $slug );

		return '' !== $new_slug ? $this->unique_translated_slug( $new_slug, $lang, $post_id ) : '';
	}

	/**
	 * Hold the address a translation is about to move away from.
	 *
	 * A published translation that moves keeps its old address, which
	 * redirect_old_translated_slug() sends on. A renamed translation's
	 * indexed link answered with a 404, while WordPress redirects a
	 * renamed post the same way.
	 *
	 * Held before the new slug is written. Kept only afterwards, the address
	 * was nobody's for a moment, and an entry saved in that moment took it.
	 *
	 * @param int    $post_id  Entry.
	 * @param string $lang     Language code.
	 * @param string $previous Slug the translation has.
	 * @param string $new_slug Slug it is about to get, empty when it gets none.
	 * @return int|false Row that holds the address, 0 when there is none to hold, false when WordPress did not store it.
	 */
	private function hold_old_translated_slug( $post_id, $lang, $previous, $new_slug ) {
		$old_key = '_multilang_old_slug_' . $lang;

		if ( '' === $previous || $previous === $new_slug || 'publish' !== get_post_status( $post_id ) || in_array( $previous, get_post_meta( $post_id, $old_key, false ), true ) ) {
			return 0;
		}

		$held = add_post_meta( $post_id, $old_key, $previous );

		return false === $held ? false : (int) $held;
	}

	/**
	 * Make a translated slug unique within its language.
	 *
	 * Two entries sharing one translated slug leave the second unreachable,
	 * because the lookup answers with the first row it finds. WordPress
	 * disambiguates a duplicate post slug the same way.
	 *
	 * Another entry's own name counts as taken too. An entry with no slug in a
	 * language answers under its own name there, and a translated slug wins
	 * over that, so an author could otherwise move somebody else's address.
	 *
	 * Another entry's old slug in the language is taken as well, so it keeps
	 * redirecting to that entry. So are the words WordPress answers to first
	 * (reserved_slugs()), the language codes and a number, which reads as a
	 * year: a translated slug of feed sent the entry's link to the feed.
	 *
	 * @param string $slug    Slug the editor asked for.
	 * @param string $lang    Language the slug belongs to.
	 * @param int    $post_id Entry being saved.
	 * @return string Slug no other entry uses in this language.
	 */
	private function unique_translated_slug( $slug, $lang, $post_id ) {
		global $wpdb;

		// Cut short, so a suffixed slug cut back to fit 200 characters is
		// still among the candidates read here.
		$like = $wpdb->esc_like( substr( $slug, 0, 190 ) ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$taken = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ( %s, %s ) AND post_id <> %d AND meta_value LIKE %s",
				'_multilang_slug_' . $lang,
				'_multilang_old_slug_' . $lang,
				$post_id,
				$like
			)
		);

		foreach ( $this->get_translatable_post_types() as $post_type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$names = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_name FROM {$wpdb->posts} WHERE ID <> %d AND post_type = %s AND post_status NOT IN ( 'trash', 'auto-draft' ) AND post_name LIKE %s",
					$post_id,
					$post_type,
					$like
				)
			);

			$taken = array_merge( $taken, $names );
		}

		$taken = array_merge( $taken, $this->reserved_slugs(), wp_list_pluck( $this->get_languages(), 'code' ) );

		return $this->suffix_slug( $slug, $taken );
	}

	/**
	 * Add the first free -2, -3... suffix to a slug that is taken.
	 *
	 * The slug is cut before the suffix goes on, as WordPress does, so it never
	 * grows past the 200 characters the router reads back. A suffix added past
	 * that limit was cut off again on the request, and the link served the
	 * entry that held the unsuffixed slug.
	 *
	 * @param string   $slug  Slug asked for.
	 * @param string[] $taken Slugs that are not free.
	 * @return string The slug itself when it is free, else the suffixed one.
	 */
	private function suffix_slug( $slug, $taken ) {
		$unique = $slug;
		$suffix = 2;

		// A slug of digits alone reads as a year or a page number.
		while ( in_array( $unique, $taken, true ) || preg_match( '/^[0-9]+$/', $unique ) ) {
			$length = 200 - ( strlen( (string) $suffix ) + 1 );
			// WordPress 7.2 renamed the function and logs a notice for the old name.
			$unique = ( function_exists( 'wp_truncate_slug' ) ? wp_truncate_slug( $slug, $length ) : _truncate_post_slug( $slug, $length ) ) . '-' . $suffix;
			++$suffix;
		}

		return $unique;
	}

	/**
	 * Words WordPress answers to before any entry: feeds, the rewrite bases,
	 * the taxonomy bases, the REST prefix and its own directories.
	 *
	 * @return string[]
	 */
	private function reserved_slugs() {
		global $wp_rewrite;

		$reserved = array( 'feed', 'embed', 'trackback', 'wp-admin', 'wp-content', 'wp-includes', rest_get_url_prefix() );

		if ( $wp_rewrite instanceof WP_Rewrite ) {
			$reserved = array_merge(
				$reserved,
				(array) $wp_rewrite->feeds,
				array(
					$wp_rewrite->author_base,
					$wp_rewrite->search_base,
					$wp_rewrite->comments_base,
					$wp_rewrite->pagination_base,
					$wp_rewrite->feed_base,
				)
			);
		}

		// The category and tag bases, a custom base included.
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			if ( is_array( $taxonomy->rewrite ) && ! empty( $taxonomy->rewrite['slug'] ) ) {
				$reserved[] = strtok( trim( $taxonomy->rewrite['slug'], '/' ), '/' );
			}
		}

		return array_values( array_filter( $reserved ) );
	}

	/**
	 * Store one field of a translation, or delete it when it is blank.
	 *
	 * A field of nothing but whitespace blanked the title or the whole page,
	 * and every save left an empty row for each language without a
	 * translation. The value is slashed because update_post_meta() unslashes
	 * it: a backslash in a title or content was lost otherwise.
	 *
	 * @param int    $post_id Entry.
	 * @param string $field   Field name: title, content, excerpt or slug.
	 * @param string $lang    Language code.
	 * @param string $value   Value to store.
	 * @return bool Whether the database changed.
	 */
	private function save_translation_field( $post_id, $field, $lang, $value ) {
		$key = '_multilang_' . $field . '_' . $lang;

		if ( '' === trim( $value ) ) {
			return delete_post_meta( $post_id, $key );
		}

		return (bool) update_post_meta( $post_id, $key, wp_slash( $value ) );
	}

	/**
	 * Keep an entry's name off the addresses translations already use.
	 *
	 * An entry created, renamed or restored later with a name equal to
	 * another entry's translated slug took that address, or lost its own,
	 * because the translated slug wins. A top-level entry named like a
	 * language code had the language home's address and was never reached.
	 * Every stored translated slug and old slug, in every language, is taken
	 * except by the entry that owns it.
	 *
	 * @param string $slug        Slug WordPress settled on.
	 * @param int    $post_id     Entry being saved.
	 * @param string $post_status Its status. Unused.
	 * @param string $post_type   Its type.
	 * @param int    $post_parent Its parent.
	 * @return string Slug, suffixed when a translation uses it.
	 */
	public function reserve_translated_slugs( $slug, $post_id, $post_status, $post_type, $post_parent ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Signature set by the wp_unique_post_slug filter.
		global $wpdb;

		if ( '' === (string) $slug || ! in_array( $post_type, $this->get_translatable_post_types(), true ) ) {
			return $slug;
		}

		// A published entry keeps the name it already answers under: renaming
		// it on a routine save would move a live address. A new entry has no ID
		// yet, and get_post( 0 ) would read the global post instead.
		$post = $post_id ? get_post( $post_id ) : null;

		if ( $post instanceof WP_Post && 'publish' === $post->post_status && $post->post_name === $slug ) {
			return $slug;
		}

		$like = $wpdb->esc_like( substr( $slug, 0, 190 ) ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$taken = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE %s AND post_id <> %d AND meta_value LIKE %s",
				$wpdb->esc_like( '_multilang_' ) . '%' . $wpdb->esc_like( 'slug_' ) . '%',
				$post_id,
				$like
			)
		);

		if ( 0 === (int) $post_parent ) {
			$taken = array_merge( $taken, wp_list_pluck( $this->get_languages(), 'code' ) );
		}

		if ( ! in_array( $slug, $taken, true ) ) {
			return $slug;
		}

		// The suffixed name must stay unique among the entries of its type, as
		// WordPress made the name asked for. Pages under another parent count
		// too, which at worst skips a number.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_name FROM {$wpdb->posts} WHERE post_type = %s AND ID <> %d AND post_name LIKE %s",
				$post_type,
				$post_id,
				$like
			)
		);

		return $this->suffix_slug( $slug, array_merge( $taken, $names ) );
	}

	/**
	 * Make a translated slug unique when it is written by another path.
	 *
	 * A plugin that duplicates an entry copies every meta row, so the copy
	 * shared the original's translated slugs and was unreachable in those
	 * languages. The copy's slug is suffixed and the original keeps its own.
	 * A slug the Translations box saved is unique already and is left as is.
	 *
	 * The copy's old slugs are dropped when another entry holds them in that
	 * language: the original's old address redirected to the copy otherwise.
	 *
	 * @param int    $meta_id    Row written.
	 * @param int    $post_id    Entry the meta belongs to.
	 * @param string $meta_key   Meta key written.
	 * @param mixed  $meta_value Value written.
	 */
	public function keep_translated_slug_unique( $meta_id, $post_id, $meta_key, $meta_value ) {
		global $wpdb;

		$prefix     = '_multilang_slug_';
		$old_prefix = '_multilang_old_slug_';

		if ( ! is_string( $meta_value ) || '' === $meta_value ) {
			return;
		}

		if ( 0 === strpos( (string) $meta_key, $old_prefix ) ) {
			$lang = substr( $meta_key, strlen( $old_prefix ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$owner = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ( %s, %s ) AND post_id <> %d AND meta_value = %s LIMIT 1",
					$prefix . $lang,
					$old_prefix . $lang,
					$post_id,
					$meta_value
				)
			);

			if ( $owner ) {
				delete_metadata_by_mid( 'post', $meta_id );
			}

			return;
		}

		if ( 0 !== strpos( (string) $meta_key, $prefix ) ) {
			return;
		}

		$unique = $this->unique_translated_slug( $meta_value, substr( $meta_key, strlen( $prefix ) ), (int) $post_id );

		if ( $unique !== $meta_value ) {
			update_post_meta( $post_id, $meta_key, $unique );
		}
	}

	/**
	 * Send an old translated address on to the entry's current one.
	 *
	 * A renamed translation's indexed and shared links answered with a 404,
	 * while WordPress redirects a renamed post's old name. Only a request
	 * that found nothing is looked at, and only a GET or HEAD.
	 */
	public function redirect_old_translated_slug() {
		global $wpdb;

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';

		if ( ! is_404() || ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return;
		}

		list( $prefixed, $lang ) = $this->request_language();
		$segments                = array_values( array_filter( array_map( 'sanitize_title', $this->get_request_path_segments() ) ) );

		if ( $prefixed ) {
			array_shift( $segments );
		}

		if ( empty( $segments ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$post_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT pm.post_id FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
				WHERE pm.meta_key = %s AND pm.meta_value = %s AND p.post_status = 'publish'
				ORDER BY pm.meta_id ASC LIMIT 1",
				'_multilang_old_slug_' . $lang,
				end( $segments )
			)
		);

		if ( ! $post_id ) {
			return;
		}

		// Only the old name is replaced: the path before it must be the one the
		// entry answers under, and the target must be another address. A
		// missing category, author or date path that merely ended in an old
		// slug was sent to an unrelated entry. The query vars cannot tell them
		// apart: a nested page's old address fails to parse just like those.
		// Compared with the request, so read as this class routes it, without the filter.
		$target = $this->get_unfiltered_language_url( $lang, $post_id );
		$path   = array_values( array_filter( explode( '/', (string) wp_parse_url( $target, PHP_URL_PATH ) ) ) );
		$own    = array_slice( $path, count( array_filter( explode( '/', (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ) ) ) );

		if ( $lang !== $this->get_default_language() ) {
			array_shift( $own );
		}

		// A request shorter or longer than the entry's own path was never one of its addresses.
		if ( count( $own ) !== count( $segments ) || array_slice( $own, 0, -1 ) !== array_slice( $segments, 0, -1 ) || end( $own ) === end( $segments ) ) {
			return;
		}

		wp_safe_redirect( $target, 301 );
		exit;
	}

	/**
	 * Key a cached value to the current state of the site's entries.
	 *
	 * A write that can change an answer moves a timestamp on instead of
	 * deleting the keys it knows about, so nothing written past the plugin's
	 * own hooks can leave a stale route behind: a rename while the plugin was
	 * inactive, delete_post_meta_by_key() or an uninstall and reinstall.
	 * WordPress moves the posts timestamp on every change to an entry, which
	 * covers renames, trash, status, type and password changes.
	 *
	 * @param string $key Cache key.
	 * @return string Key that changes whenever the answer may have changed.
	 */
	public function cache_key( $key ) {
		return $key . ':' . wp_cache_get_last_changed( 'multilify' ) . ':' . wp_cache_get_last_changed( 'posts' );
	}

	/**
	 * Invalidate every value the plugin keeps in the object cache.
	 */
	public function forget_cached() {
		wp_cache_set( 'last_changed', microtime(), 'multilify' );
	}

	/**
	 * Invalidate the cache when a translation is written, by any path.
	 *
	 * @param int|array $meta_ids Rows affected. Unused.
	 * @param int       $post_id  Entry the meta belongs to. Unused.
	 * @param string    $meta_key Meta key written or deleted.
	 */
	public function forget_translation_meta( $meta_ids, $post_id, $meta_key ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Signature set by the post meta actions.
		if ( 0 === strpos( (string) $meta_key, '_multilang_' ) ) {
			$this->forget_cached();
		}
	}

	/**
	 * Read one field of an entry's translation.
	 *
	 * A value of nothing but whitespace counts as no translation: shown, it
	 * blanked the title or the whole page.
	 *
	 * @param int    $post_id Entry.
	 * @param string $field   Field name: title, content, excerpt or slug.
	 * @param string $lang    Language code.
	 * @return string Stored value, or an empty string when there is none.
	 */
	public function get_translation( $post_id, $field, $lang ) {
		$value = get_post_meta( $post_id, '_multilang_' . $field . '_' . $lang, true );

		return is_string( $value ) && '' !== trim( $value ) ? $value : '';
	}

	/**
	 * Add custom query vars
	 *
	 * @param array $vars Registered public query variables.
	 * @return array Query variables including the language variable.
	 */
	public function add_query_vars( $vars ) {
		$vars[] = 'lang';
		return $vars;
	}

	/**
	 * Swap a translated path for the real one before rewrite rules are matched.
	 *
	 * With verbose page rules WordPress validates a pagename rule against
	 * get_page_by_path() while matching, so a translated path has to be
	 * resolved before that check rather than on the request filter.
	 *
	 * @param bool         $continue Whether WordPress should parse the request.
	 * @param WP           $wp       Current WordPress environment instance.
	 * @param array|string $extra_query_vars Extra query variables.
	 * @return bool Unchanged $continue value.
	 */
	public function resolve_translated_request( $continue, $wp = null, $extra_query_vars = '' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature required by the do_parse_request filter.
		// Nothing is about to be matched, so there is nothing to steer, and the
		// parse_request action that puts the address back would never fire.
		if ( ! $continue ) {
			return $continue;
		}

		// The filter also fires on admin screens, where the list tables paid
		// two slug lookups for the address wp-admin/edit.php on every load.
		if ( is_admin() ) {
			return $continue;
		}

		$segments = $this->get_request_path_segments();

		list( $prefixed, $lang ) = $this->request_language();

		if ( $prefixed ) {
			array_shift( $segments );
		}

		// A category, tag, author, date or post type archive under a prefix is
		// WordPress' own address with the language in front, so core's own
		// rules match it once the prefix is out of the way. The plugin's
		// catch-all rule read /tr/category/news/ as a page and answered 404.
		$archive = $prefixed && $this->is_archive_route( $segments );

		// A rewrite endpoint (an account page's /orders/5/) is set aside while
		// the entry's own path is mapped. Under a prefix it has no rule, so it
		// is put back on the request filter; without one it goes back on the
		// address below, where core's own endpoint rules read it.
		$endpoint = $archive ? null : $this->split_endpoint_tail( $lang, $segments );

		if ( $endpoint ) {
			$segments = $endpoint['segments'];
		}

		$path = $archive ? implode( '/', array_filter( $segments, 'strlen' ) ) : '';

		// Only a nested path needs this; a single segment is resolved later on
		// the request filter, and rewriting it here would fight the canonical
		// redirect and loop. Archives, feeds and the REST API are WordPress' own
		// addresses: every segment of one cost a postmeta lookup on each
		// request, a REST call from the block editor included, and none of them
		// can be an entry.
		if ( ! $archive && count( $segments ) > 1 && ! $this->is_core_route_segment( $segments[0] ) ) {
			$requested = implode( '/', array_map( 'sanitize_title', $segments ) );
			$path      = $this->translate_request_path( $lang, $requested, $prefixed );
		}

		if ( '' === $path && $endpoint && $prefixed ) {
			$path = trim( $lang . '/' . implode( '/', $segments ), '/' );
		}

		if ( '' === $path ) {
			return $continue;
		}

		if ( $endpoint && ! $prefixed ) {
			$path .= '/' . $endpoint['name'] . ( '' !== $endpoint['value'] ? '/' . $endpoint['value'] : '' );
		}

		// Rewrite what core is about to match. PATH_INFO takes precedence over
		// REQUEST_URI, so both have to move.
		$translated = '/' . $path . '/';

		// On a subdirectory install core strips the directory from the front
		// of REQUEST_URI by pattern, so a path handed over without it loses
		// its own first letters whenever they spell the directory's name.
		$home_path = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );

		$this->original_request = array(
			'REQUEST_URI' => isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : null, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Kept verbatim to be restored; sanitising would corrupt the address.
			'PATH_INFO'   => isset( $_SERVER['PATH_INFO'] ) ? $_SERVER['PATH_INFO'] : null, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- As above.
		);

		if ( ! empty( $_SERVER['PATH_INFO'] ) ) {
			$_SERVER['PATH_INFO'] = $translated;
		}

		$_SERVER['REQUEST_URI'] = ( '' !== $home_path ? '/' . $home_path : '' ) . $translated;

		return $continue;
	}

	/**
	 * Whether a first path segment opens an address WordPress itself serves.
	 *
	 * @param string $segment First segment of the request path, after any language prefix.
	 * @return bool
	 */
	private function is_core_route_segment( $segment ) {
		global $wp_rewrite;

		$segment = (string) $segment;

		// A year opens the date archives.
		if ( preg_match( '/^[0-9]{4}$/', $segment ) ) {
			return true;
		}

		$bases = array(
			rest_get_url_prefix(),
			get_option( 'category_base' ) ? get_option( 'category_base' ) : 'category',
			get_option( 'tag_base' ) ? get_option( 'tag_base' ) : 'tag',
			'type',
		);

		if ( $wp_rewrite instanceof WP_Rewrite ) {
			$bases = array_merge(
				$bases,
				array(
					$wp_rewrite->author_base,
					$wp_rewrite->search_base,
					$wp_rewrite->comments_base,
					$wp_rewrite->pagination_base,
					$wp_rewrite->feed_base,
				)
			);
		}

		// Custom taxonomies and post types that are not translated keep their
		// own base, /genre/ or /product/, so that is never an entry either.
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			if ( ! empty( $taxonomy->rewrite['slug'] ) ) {
				$bases[] = $taxonomy->rewrite['slug'];
			}
		}

		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $post_type ) {
			if ( ! empty( $post_type->rewrite['slug'] ) && ! in_array( $post_type->name, $this->get_translatable_post_types(), true ) ) {
				$bases[] = $post_type->rewrite['slug'];
			}
		}

		// A base can carry its own slashes, "/topics" or "shop/category", and
		// only its first segment can match the first segment of a request.
		$first = array();

		foreach ( array_filter( $bases ) as $base ) {
			$parts   = explode( '/', trim( (string) $base, '/' ) );
			$first[] = $parts[0];
		}

		return in_array( $segment, $first, true );
	}

	/**
	 * Whether a path after the language prefix is one of WordPress' own archives.
	 *
	 * A taxonomy or author base needs a name after it, so a page that shares
	 * the base's name, /tr/category/, is still a page. A post type archive is
	 * only its slug with an optional page number or feed, because the same
	 * slug opens the post type's entries. A year is a date archive only when
	 * numbers, page numbers and feeds follow it: under /%year%/%monthnum%/%postname%/
	 * /tr/2026/08/entry/ is an entry.
	 *
	 * @param array $segments Path segments after the language prefix.
	 * @return bool
	 */
	private function is_archive_route( $segments ) {
		global $wp_rewrite;

		$segments = array_values( array_filter( $segments, 'strlen' ) );

		if ( ! $wp_rewrite instanceof WP_Rewrite || ! $wp_rewrite->using_permalinks() || empty( $segments ) ) {
			return false;
		}

		$tails = array( $wp_rewrite->pagination_base, $wp_rewrite->feed_base, 'feed', 'rdf', 'rss', 'rss2', 'atom' );
		$named = array( $wp_rewrite->author_base );
		$bare  = array();

		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			if ( ! empty( $taxonomy->rewrite['slug'] ) ) {
				$named[] = $taxonomy->rewrite['slug'];
			}
		}

		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $post_type ) {
			// Core adds no archive rules for a type registered without rewrites.
			if ( $post_type->has_archive && is_array( $post_type->rewrite ) ) {
				$bare[] = true === $post_type->has_archive ? $post_type->rewrite['slug'] : $post_type->has_archive;
			}
		}

		// A base may sit after the structure's front, /blog/category/news/, or
		// not, when it was registered without it.
		$front     = array_values( array_filter( explode( '/', $wp_rewrite->front ), 'strlen' ) );
		$readings  = array( $segments );
		$has_front = $front && array_slice( $segments, 0, count( $front ) ) === $front;

		if ( $has_front ) {
			$readings[] = array_slice( $segments, count( $front ) );
		}

		foreach ( $readings as $reading ) {
			if ( empty( $reading ) ) {
				continue;
			}

			if ( preg_match( '/^[0-9]{4}$/', $reading[0] ) ) {
				$rest = array_slice( $reading, 1 );

				if ( count( $rest ) === count( preg_grep( '/^[0-9]+$/', $rest ) ) + count( array_intersect( $rest, $tails ) ) ) {
					return true;
				}

				continue;
			}

			foreach ( array_filter( array_merge( $named, $bare ) ) as $base ) {
				$parts = array_values( array_filter( explode( '/', (string) $base ), 'strlen' ) );
				$after = array_slice( $reading, count( $parts ) );

				if ( array_slice( $reading, 0, count( $parts ) ) !== $parts ) {
					continue;
				}

				if ( in_array( $base, $named, true ) ? ! empty( $after ) : ( empty( $after ) || in_array( $after[0], $tails, true ) ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Put the address the visitor asked for back, once matching is done.
	 *
	 * The rewrite above exists only to steer rule matching. Everything after it
	 * reads REQUEST_URI as the real address, and redirect_canonical() in
	 * particular compares it against the permalink it builds, which is the
	 * translated one. Leaving the rewritten value in place therefore sends a
	 * paged entry into a redirect loop with itself, and hands every other plugin
	 * an address the visitor never asked for.
	 *
	 * The request path core kept is put back too: it was computed from the
	 * rewritten address, so a plugin building the current address from it,
	 * such as the og:url of a nested translated page, named a path that only
	 * redirects.
	 *
	 * @param WP $wp Request WordPress is parsing.
	 */
	public function restore_request_uri( $wp = null ) {
		if ( null === $this->original_request ) {
			return;
		}

		if ( $wp instanceof WP ) {
			$wp->request = implode( '/', $this->get_request_path_segments() );
		}

		foreach ( $this->original_request as $key => $value ) {
			if ( null === $value ) {
				unset( $_SERVER[ $key ] );

				continue;
			}

			$_SERVER[ $key ] = $value;
		}

		$this->original_request = null;
	}

	/**
	 * Work out the real path a translated request should be matched against.
	 *
	 * A page keeps the language prefix and is matched by the plugin's own
	 * rules. Any other hierarchical type is handed over at its own default
	 * address, /guides/parent/child/, because only pages are validated while
	 * rules are matched and the prefixed catch-all rule turned every child of
	 * such a type into a 404. The language is still read from the address the
	 * visitor asked for.
	 *
	 * @param string $lang      Language the path is written in.
	 * @param string $requested Requested path, without surrounding slashes.
	 * @param bool   $prefixed  Whether the address carried a language prefix.
	 * @return string Path to match instead, without surrounding slashes, or an empty string to leave the request alone.
	 */
	private function translate_request_path( $lang, $requested, $prefixed ) {
		global $wp_rewrite;

		foreach ( $this->request_path_readings( $requested ) as $reading ) {
			list( $head, $tail ) = $reading;

			$resolved  = $this->resolve_translated_path( $lang, $head );
			$unchanged = $resolved['path'] === $head;

			// An unprefixed path nothing maps is core's own address.
			if ( '' === $resolved['path'] || ( $unchanged && ! $prefixed ) ) {
				continue;
			}

			if ( $resolved['entry'] ) {
				$post_type = $resolved['entry']->post_type;

				if ( ! is_post_type_hierarchical( $post_type ) ) {
					continue;
				}
			} else {
				// Only ancestors were mapped back, so the result is a guess until
				// a real page answers to it.
				$post_type = $this->path_names_a_page( $resolved['path'] );

				if ( '' === $post_type ) {
					continue;
				}
			}

			// A page at its own path is matched by the prefixed page rule as it
			// stands. Any other type is not: a guide with no translated segment
			// at all, /tr/guide/child/, was a 404 under the prefix.
			if ( $unchanged && 'page' === $post_type ) {
				continue;
			}

			// Without a prefix the address belongs to the default language, so an
			// entry that answers to it under its own name keeps it.
			$own_id = $resolved['entry'] ? (int) $resolved['entry']->ID : 0;

			if ( ! $prefixed && $this->slug_belongs_to_an_entry( $resolved['slug'], $own_id ) ) {
				continue;
			}

			$path      = $resolved['path'] . ( '' !== $tail ? '/' . $tail : '' );
			$permalink = 'page' !== $post_type && $wp_rewrite instanceof WP_Rewrite ? $wp_rewrite->get_extra_permastruct( $post_type ) : false;

			if ( $permalink ) {
				return trim( str_replace( '%' . $post_type . '%', $path, $permalink ), '/' );
			}

			return ( $prefixed ? $lang . '/' : '' ) . $path;
		}

		return '';
	}

	/**
	 * The ways a request path can be read, most literal first.
	 *
	 * Pagination, feeds and embeds sit after the entry's own path, so they are
	 * set aside before it is mapped and put back afterward. Without that,
	 * /{lang}/parent/entry/page/2/ reads page as an ancestor segment.
	 *
	 * A bare trailing number is the harder case, because /{lang}/parent/entry/2/
	 * is both how WordPress addresses the second page of an entry and how a
	 * child page called 2 would be addressed. The whole path is therefore tried
	 * first, and the number is only read as pagination once nothing answers to
	 * the literal reading. Only a nested head qualifies: a flat one is already
	 * routed by its own rewrite rule and rewriting it here would send a page
	 * through the rule meant for posts.
	 *
	 * @param string $requested Requested path, without surrounding slashes.
	 * @return array List of head and tail pairs.
	 */
	private function request_path_readings( $requested ) {
		$readings = array( $this->split_request_tail( $requested ) );

		if ( preg_match( '#^(.+/.+)/([0-9]+)$#', $requested, $matches ) ) {
			$readings[] = array( $matches[1], $matches[2] );
		}

		return $readings;
	}

	/**
	 * Filter request to convert custom slugs to real post slugs
	 *
	 * @param array $query_vars Query variables for the current request.
	 * @return array Query variables with translated slugs resolved.
	 */
	public function filter_request( $query_vars ) {
		// The address decides the language, never the lang query variable:
		// that one is public, so ?lang=de on a Turkish address arrived here and
		// looked the Turkish slug up in German, which was a 404, and /tr/?lang=
		// listed the latest posts where the static front page belonged.
		list( $prefixed, $lang ) = $this->request_language();

		if ( $prefixed ) {
			$query_vars['lang'] = $lang;
			$query_vars         = $this->add_endpoint_query_var( $query_vars, $lang );
		} else {
			unset( $query_vars['lang'] );
		}

		if ( ! isset( $query_vars['name'] ) && ! isset( $query_vars['pagename'] ) ) {
			return $this->route_language_front_page( $query_vars );
		}

		$path = isset( $query_vars['name'] ) ? $query_vars['name'] : $query_vars['pagename'];

		// Public query vars arrive from the query string as they were sent, so
		// ?name[]= is an array here, and casting it raised a PHP warning.
		if ( ! is_scalar( $path ) ) {
			return $query_vars;
		}

		$path = trim( (string) $path, '/' );

		if ( '' === $path ) {
			return $query_vars;
		}

		// /tr/wp-json/ and /tr/2026/ match the flat rule as an entry called
		// wp-json or 2026. Neither can be one, so the translated lookups are
		// skipped, but an untranslated page that really carries such a name,
		// /tr/category/, still answers.
		if ( $prefixed && $this->is_core_route_segment( strtok( $path, '/' ) ) ) {
			return isset( $query_vars['name'] ) ? $this->route_untranslated_entry( $query_vars, $path ) : $query_vars;
		}

		// Without verbose page rules core never checks a page path while
		// matching, so the catch-all rule wins over the /{lang}/entry/N/ rules
		// and page 2 of an entry arrived as a child page called 2, which then
		// redirected to an unrelated page. A real page at the whole path wins.
		if ( isset( $query_vars['pagename'] ) && empty( $query_vars['page'] ) && preg_match( '#^(.+)/([0-9]+)$#', $path, $numbered ) ) {
			$literal = $this->resolve_translated_path( $lang, $path );

			if ( ! $literal['entry'] && '' === $this->path_names_a_page( $literal['path'] ) ) {
				$path               = $numbered[1];
				$query_vars['page'] = $numbered[2];

				// A flat entry goes through name, as its own rule would send it.
				if ( false === strpos( $path, '/' ) ) {
					$query_vars['name'] = $path;
					unset( $query_vars['pagename'] );
				} else {
					$query_vars['pagename'] = $path;
				}
			}
		}

		$resolved = $this->resolve_translated_path( $lang, $path );
		$entry    = $resolved['entry'];

		if ( ! $entry ) {
			// A partially translated tree keeps an untranslated entry under
			// translated ancestors, so only the ancestors are mapped back. A
			// posts page nested under a parent lands here too, and its list
			// pages redirected to the first one without the page to paged swap.
			if ( isset( $query_vars['pagename'] ) ) {
				$query_vars = $this->aim_at_hierarchical_entry( $query_vars, 'page', $resolved['path'] );
			}

			// The flat rule asks for a post by this name, so an untranslated
			// page or entry of another type under a prefix was a 404, against
			// the promise that an empty field shows the default language.
			if ( $prefixed && isset( $query_vars['name'] ) ) {
				$query_vars = $this->route_untranslated_entry( $query_vars, $resolved['path'] );
			}

			return $query_vars;
		}

		// An entry that answers to this address under its own name keeps it.
		if ( ! $prefixed && $this->slug_belongs_to_an_entry( $resolved['slug'], (int) $entry->ID ) ) {
			return $query_vars;
		}

		if ( is_post_type_hierarchical( $entry->post_type ) ) {
			$query_vars = $this->aim_at_hierarchical_entry( $query_vars, $entry->post_type, $resolved['path'] );
		} else {
			$query_vars['name'] = $entry->post_name;
			unset( $query_vars['pagename'] );

			if ( 'post' !== $entry->post_type ) {
				$query_vars['post_type'] = $entry->post_type;
			}
		}

		return $query_vars;
	}

	/**
	 * Point a bare language home at the static front page.
	 *
	 * WordPress swaps an empty request for the page set under Settings,
	 * Reading, but /tr/ carries lang, so that swap never ran and the language
	 * home listed the latest posts where the front page belonged.
	 *
	 * @param array $query_vars Query variables for the current request.
	 * @return array Query variables, aimed at the front page on a language home.
	 */
	private function route_language_front_page( $query_vars ) {
		$front_page = $this->front_page_id();

		if ( ! $front_page || empty( $query_vars['lang'] ) ) {
			return $query_vars;
		}

		// The same keys core lets through on its own front page swap.
		if ( array_diff( array_keys( $query_vars ), array( 'lang', 'page', 'paged', 'cpage', 'preview' ) ) ) {
			return $query_vars;
		}

		list( $prefixed ) = $this->request_language();

		if ( ! $prefixed ) {
			return $query_vars;
		}

		$query_vars['page_id'] = $front_page;

		// A page number on the front page is a <!--nextpage--> part, as in core.
		if ( ! empty( $query_vars['paged'] ) ) {
			$query_vars['page'] = $query_vars['paged'];
			unset( $query_vars['paged'] );
		}

		return $query_vars;
	}

	/**
	 * Keep a language's front page at the language home.
	 *
	 * Core's redirect_canonical() sends a request for the static front page to
	 * home_url( '/' ), so /tr/ bounced to / and the language was lost. The
	 * language home stays put, and the page's own slug under a prefix goes
	 * to the language home, as /front-page/ goes to / in core.
	 *
	 * @param string|false $redirect_url  Address core would redirect to.
	 * @param string       $requested_url Address that was requested.
	 * @return string|false Address to redirect to, or false to stay.
	 */
	public function filter_front_page_canonical( $redirect_url, $requested_url = '' ) {
		$front_page = $this->front_page_id();

		if ( ! $redirect_url || ! $front_page || get_queried_object_id() !== $front_page ) {
			return $redirect_url;
		}

		list( $prefixed, $lang ) = $this->request_language();

		if ( ! $prefixed ) {
			return $redirect_url;
		}

		// Compared with the request: a filtered address that never equals it
		// would redirect for ever.
		$home           = $this->get_unfiltered_language_url( $lang );
		$home_path      = trailingslashit( (string) wp_parse_url( $home, PHP_URL_PATH ) );
		$requested_path = trailingslashit( (string) wp_parse_url( $requested_url, PHP_URL_PATH ) );

		$target = $home;

		// /{lang}/page/2/ is the second part of a front page split with
		// <!--nextpage-->, and keeps its page number.
		if ( 0 === strpos( $requested_path, $home_path ) && preg_match( '#^page/[0-9]+/$#', substr( $requested_path, strlen( $home_path ) ), $tail ) ) {
			$target = $home . $tail[0];
		}

		$query = (string) wp_parse_url( $requested_url, PHP_URL_QUERY );

		if ( '' !== $query ) {
			$target .= '?' . $query;
		}

		// Already the right address: stay. Otherwise core's host and
		// trailing slash corrections still apply, with the prefix kept.
		return $target === $requested_url ? false : $target;
	}

	/**
	 * Read the static front page set under Settings, Reading.
	 *
	 * @return int Page ID, or 0 when the front page lists the latest posts.
	 */
	private function front_page_id() {
		if ( 'page' !== get_option( 'show_on_front' ) ) {
			return 0;
		}

		return (int) get_option( 'page_on_front' );
	}

	/**
	 * Point a single-segment request with no translation at the entry it names.
	 *
	 * Pages are tried first, which is the order WordPress resolves an
	 * unprefixed address in when a post and a page share a name.
	 *
	 * @param array  $query_vars Query variables for the current request.
	 * @param string $path       Requested slug, without surrounding slashes.
	 * @return array Query variables, aimed at the entry when one answers to the slug.
	 */
	private function route_untranslated_entry( $query_vars, $path ) {
		$types = $this->get_translatable_post_types();

		usort(
			$types,
			function ( $a, $b ) {
				return (int) is_post_type_hierarchical( $b ) - (int) is_post_type_hierarchical( $a );
			}
		);

		foreach ( $types as $type ) {
			// The rule already asks for a post by this name.
			if ( 'post' === $type ) {
				continue;
			}

			$entry = get_page_by_path( $path, OBJECT, $type );

			if ( ! $entry instanceof WP_Post || ! in_array( $entry->post_status, array( 'publish', 'private' ), true ) ) {
				continue;
			}

			if ( is_post_type_hierarchical( $type ) ) {
				return $this->aim_at_hierarchical_entry( $query_vars, $type, $path );
			}

			$query_vars['post_type'] = $type;

			return $query_vars;
		}

		return $query_vars;
	}

	/**
	 * Map a path written in one language back to the path WordPress stores.
	 *
	 * The entry is resolved from its own translated slug when it has one, which
	 * is authoritative. A partially translated tree has no such anchor on its
	 * last segment, so every segment is mapped on its own and the ancestors that
	 * do carry a translation still resolve.
	 *
	 * @param string $lang Language the path is written in.
	 * @param string $path Requested path, without surrounding slashes.
	 * @return array Resolved path, the matched entry when there is one, and the last segment.
	 */
	private function resolve_translated_path( $lang, $path ) {
		$segments = array_values( array_filter( array_map( 'sanitize_title', explode( '/', trim( $path, '/' ) ) ) ) );
		$slug     = $segments ? end( $segments ) : '';
		$resolved = array(
			'path'  => implode( '/', $segments ),
			'entry' => null,
			'slug'  => $slug,
		);

		// Every segment costs a lookup, so one request with a thousand segments
		// ran a thousand queries. The plugin never prints a path deeper than an
		// entry under twenty ancestors (build_translated_path_for()), so a
		// longer one is not a translated path.
		if ( '' === $slug || count( $segments ) > self::MAX_PATH_SEGMENTS ) {
			return $resolved;
		}

		$entry = $this->lookup_translated_slug( $lang, $slug );

		// A language with no slug of its own for an entry links it by the
		// default language's public slug, so that address has to answer too,
		// unless another entry carries that slug as its own name: that entry
		// keeps /tr/name/ as it keeps /name/.
		if ( ! $entry && $lang !== $this->get_default_language() ) {
			$entry = $this->lookup_translated_slug( $this->get_default_language(), $slug );

			if ( $entry && ( '' !== $this->get_translation( $entry->ID, 'slug', $lang ) || $this->slug_belongs_to_an_entry( $slug, (int) $entry->ID ) ) ) {
				$entry = null;
			}
		}

		if ( $entry ) {
			$real_path = is_post_type_hierarchical( $entry->post_type )
				? (string) get_page_uri( $entry->ID )
				: (string) $entry->post_name;

			$resolved['entry'] = $entry;
			$resolved['path']  = '' !== $real_path ? $real_path : $resolved['path'];

			return $resolved;
		}

		// A single segment has no ancestry to map back.
		if ( count( $segments ) < 2 ) {
			return $resolved;
		}

		$mapped = array();
		$last   = count( $segments ) - 1;

		foreach ( $segments as $index => $segment ) {
			if ( $index === $last ) {
				$mapped[] = $segment;
				continue;
			}

			$ancestor = $this->lookup_translated_slug( $lang, $segment );
			$mapped[] = $ancestor ? $ancestor->post_name : $segment;
		}

		$resolved['path'] = implode( '/', $mapped );

		return $resolved;
	}

	/**
	 * Split a request path into the entry's own path and the tail WordPress adds.
	 *
	 * Pagination, feeds and embeds come after the entry, so they must not be
	 * mistaken for ancestry when a translated path is mapped back.
	 *
	 * @param string $path Path without surrounding slashes.
	 * @return array Entry path first, tail second, both without surrounding slashes.
	 */
	private function split_request_tail( $path ) {
		$tail = 'page/[0-9]+|comment-page-[0-9]+|feed(?:/(?:feed|rdf|rss|rss2|atom))?|embed|trackback';

		if ( preg_match( '#^(.+?)/(' . $tail . ')$#', $path, $matches ) ) {
			return array( $matches[1], $matches[2] );
		}

		return array( $path, '' );
	}

	/**
	 * Find which hierarchical type has a real entry at this path.
	 *
	 * @param string $path Path without surrounding slashes.
	 * @return string Post type of the entry, or an empty string when none lives there.
	 */
	private function path_names_a_page( $path ) {
		// Deeper than resolve_translated_path() looks up, so not an entry the
		// plugin prints; this also keeps a thousand-segment request from
		// reaching get_page_by_path() once per hierarchical type.
		if ( '' === $path || substr_count( $path, '/' ) >= self::MAX_PATH_SEGMENTS ) {
			return '';
		}

		foreach ( $this->get_translatable_post_types() as $post_type ) {
			if ( ! is_post_type_hierarchical( $post_type ) ) {
				continue;
			}

			if ( get_page_by_path( $path, OBJECT, $post_type ) instanceof WP_Post ) {
				return $post_type;
			}
		}

		return '';
	}

	/**
	 * Whether a published entry already answers to this slug under its own name.
	 *
	 * Consulted for an address with no language prefix, and for the default
	 * slug a prefixed address falls back to, so an entry never loses its own
	 * URL to another entry's translated slug.
	 *
	 * Only types with an address of their own count: a navigation menu or a
	 * reusable block named like a default-language slug turned that slug into
	 * a 404. The entry the address resolved to never counts against itself,
	 * or a child page whose default slug is its own name had no address.
	 *
	 * @param string $slug       Slug taken from the request.
	 * @param int    $exclude_id Entry the address resolved to, or 0.
	 * @return bool
	 */
	private function slug_belongs_to_an_entry( $slug, $exclude_id = 0 ) {
		global $wpdb;

		if ( '' === $slug ) {
			return false;
		}

		$post_types = array_values( get_post_types( array( 'public' => true ) ) );
		$cache_key  = $this->cache_key( 'own_slug_' . md5( $slug . '|' . (int) $exclude_id . '|' . implode( ',', $post_types ) ) );
		$cached     = wp_cache_get( $cache_key, 'multilify' );

		if ( false === $cached ) {
			$type_placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One %s per public post type, built above, and their values passed as one array.
			$cached = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(1) FROM {$wpdb->posts} WHERE post_name = %s AND post_status = 'publish' AND ID <> %d AND post_type IN ( {$type_placeholders} ) LIMIT 1",
					array_merge( array( $slug, (int) $exclude_id ), $post_types )
				)
			);
			// phpcs:enable

			// Any visitor can mint a miss, so a miss is kept for minutes, not an hour.
			wp_cache_set( $cache_key, $cached, 'multilify', $cached > 0 ? HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
		}

		return $cached > 0;
	}

	/**
	 * Find the post a translated slug belongs to.
	 *
	 * Results are cached for an hour, misses included, so an unknown slug does
	 * not hit the database on every request.
	 *
	 * @param string $lang Language the slug belongs to.
	 * @param string $slug Translated slug.
	 * @return object|null Row with ID, post_name and post_type, or null when unmatched.
	 */
	private function lookup_translated_slug( $lang, $slug ) {
		global $wpdb;

		$cache_key   = $this->cache_key( 'slug_' . md5( $lang . '_' . $slug ) );
		$cached_data = wp_cache_get( $cache_key, 'multilify' );

		if ( false === $cached_data ) {
			// Private entries resolve too, as their untranslated addresses do;
			// WP_Query still decides who may see one.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$result = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT p.ID, p.post_name, p.post_type, p.post_status
					FROM {$wpdb->postmeta} pm
					INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
					WHERE pm.meta_key = %s AND pm.meta_value = %s
					AND p.post_status IN ( 'publish', 'private' )
					LIMIT 1",
					'_multilang_slug_' . $lang,
					$slug
				)
			);

			// A hit is kept for an hour. A miss is kept for minutes: any
			// visitor can mint one per address, and a persistent cache full of
			// them evicts real entries.
			$cached_data = $result ? $result : 'not_found';
			wp_cache_set( $cache_key, $cached_data, 'multilify', $result ? HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
		}

		// Handle cached "not found".
		if ( 'not_found' === $cached_data ) {
			return null;
		}

		return $cached_data ? $cached_data : null;
	}

	/**
	 * Aim the query variables at a hierarchical entry by its real path.
	 *
	 * A page goes through pagename. Any other hierarchical type is asked for
	 * the way core's own rule for that type asks for it, by name and its own
	 * query variable: through pagename it was treated as a page.
	 *
	 * The posts page lists entries, so /{lang}/posts-page/page/2/ is page 2 of
	 * the list, as on core's own posts page, and not the second part of a
	 * page. Read as a part, it redirected back to the first page.
	 *
	 * @param array  $query_vars Query variables for the current request.
	 * @param string $post_type  Post type of the entry.
	 * @param string $path       Real path of the entry, without surrounding slashes.
	 * @return array Query variables aimed at the entry.
	 */
	private function aim_at_hierarchical_entry( $query_vars, $post_type, $path ) {
		if ( 'page' === $post_type ) {
			$query_vars['pagename'] = $path;
			unset( $query_vars['name'] );

			$posts_page = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_for_posts' ) : 0;

			if ( ! empty( $query_vars['page'] ) && $posts_page && get_page_uri( $posts_page ) === $path ) {
				$segments        = $this->get_request_path_segments();
				$pagination_base = $GLOBALS['wp_rewrite'] instanceof WP_Rewrite ? $GLOBALS['wp_rewrite']->pagination_base : 'page';

				if ( count( $segments ) > 2 && $pagination_base === $segments[ count( $segments ) - 2 ] ) {
					$query_vars['paged'] = $query_vars['page'];
					unset( $query_vars['page'] );
				}
			}

			return $query_vars;
		}

		$query_vars['post_type'] = $post_type;
		$query_vars['name']      = $path;
		unset( $query_vars['pagename'] );

		$post_type_object = get_post_type_object( $post_type );

		if ( $post_type_object && $post_type_object->query_var ) {
			$query_vars[ $post_type_object->query_var ] = $path;
		}

		return $query_vars;
	}

	/**
	 * Find a rewrite endpoint at the end of a request path.
	 *
	 * Endpoints such as an account page's /orders/5/ are registered for the
	 * unprefixed addresses only, so under a prefix the entry has to be
	 * resolved without them and the endpoint added back afterward. A
	 * translated path carries them too, and core cannot read one before the
	 * path is mapped back.
	 *
	 * An entry at the whole path keeps it: a page whose Turkish slug is
	 * orders was answered by its parent with an empty endpoint. The endpoint
	 * must also be registered for the kind of entry before it, or a posts-only
	 * endpoint answered on pages, which the default language refuses.
	 *
	 * @param string $lang     Language the path is written in.
	 * @param array  $segments Path segments after the language prefix.
	 * @return array|null The segments before the endpoint, its name, query variable and value, or null when the path carries none.
	 */
	private function split_endpoint_tail( $lang, $segments ) {
		global $wp_rewrite;

		$segments = array_values( array_filter( $segments, 'strlen' ) );

		if ( ! $wp_rewrite instanceof WP_Rewrite || empty( $wp_rewrite->endpoints ) || ! array_intersect( $segments, wp_list_pluck( $wp_rewrite->endpoints, 1 ) ) ) {
			return null;
		}

		// Every endpoint name in the path costs a lookup of all that comes before
		// it, so /tr/orders/orders/... a thousand segments long took seconds. No
		// entry is deeper than the limit, so an endpoint further along belongs to
		// none. The value after an endpoint is not capped: it can hold slashes.
		$reachable = array_slice( $segments, 0, self::MAX_PATH_SEGMENTS + 1 );

		if ( count( $segments ) <= self::MAX_PATH_SEGMENTS && '' !== $this->request_path_post_type( $lang, implode( '/', $segments ) ) ) {
			return null;
		}

		// /tr/search/orders/ is a search, not an endpoint of an entry.
		$core_route = $this->is_core_route_segment( $segments[0] );

		foreach ( $reachable as $index => $segment ) {
			if ( $index > 0 && $core_route ) {
				return null;
			}

			foreach ( $wp_rewrite->endpoints as $endpoint ) {
				list( $places, $name, $query_var ) = $endpoint;

				if ( $name !== $segment || ! $query_var ) {
					continue;
				}

				// The masks core gives a page and a post type's own permastruct.
				$mask      = EP_ROOT;
				$post_type = 0 === $index ? '' : $this->request_path_post_type( $lang, implode( '/', array_slice( $segments, 0, $index ) ) );

				if ( 'page' === $post_type ) {
					$mask = EP_PAGES;
				} elseif ( '' !== $post_type ) {
					$object = get_post_type_object( $post_type );
					$mask   = $object && is_array( $object->rewrite ) && isset( $object->rewrite['ep_mask'] ) ? (int) $object->rewrite['ep_mask'] : EP_PERMALINK;
				} elseif ( 0 !== $index ) {
					$mask = 0;
				}

				if ( ! ( $places & $mask ) ) {
					continue;
				}

				return array(
					'segments'  => array_slice( $segments, 0, $index ),
					'name'      => $name,
					'query_var' => $query_var,
					'value'     => implode( '/', array_slice( $segments, $index + 1 ) ),
				);
			}
		}

		return null;
	}

	/**
	 * Put a rewrite endpoint set aside by resolve_translated_request() back.
	 *
	 * @param array  $query_vars Query variables for the current request.
	 * @param string $lang       Language of the request.
	 * @return array Query variables with the endpoint's variable when the address carries one.
	 */
	private function add_endpoint_query_var( $query_vars, $lang ) {
		$segments = $this->get_request_path_segments();

		array_shift( $segments );

		$endpoint = $this->split_endpoint_tail( $lang, $segments );

		if ( $endpoint && ! isset( $query_vars[ $endpoint['query_var'] ] ) ) {
			$query_vars[ $endpoint['query_var'] ] = $endpoint['value'];
		}

		return $query_vars;
	}

	/**
	 * Find the post type of the entry a request path names in a language.
	 *
	 * @param string $lang Language the path is written in.
	 * @param string $path Path without surrounding slashes.
	 * @return string Post type of the entry, or an empty string when none lives there.
	 */
	private function request_path_post_type( $lang, $path ) {
		if ( '' === $path ) {
			return '';
		}

		$resolved = $this->resolve_translated_path( $lang, $path );

		// The last segment finds a translated entry wherever it sits, so the
		// entry only lives here when what comes before it maps to its parent.
		// Otherwise /tr/book/orders/ read as the page translated as orders.
		if ( $resolved['entry'] ) {
			$parent      = false !== strrpos( $path, '/' ) ? substr( $path, 0, strrpos( $path, '/' ) ) : '';
			$real_parent = false !== strrpos( $resolved['path'], '/' ) ? substr( $resolved['path'], 0, strrpos( $resolved['path'], '/' ) ) : '';
			$mapped      = '' !== $parent ? $this->resolve_translated_path( $lang, $parent ) : array( 'path' => '' );

			return $mapped['path'] === $real_parent ? $resolved['entry']->post_type : '';
		}

		$post_type = $this->path_names_a_page( $resolved['path'] );

		if ( '' !== $post_type || false !== strpos( $resolved['path'], '/' ) ) {
			return $post_type;
		}

		// A flat entry with no translated slug, a post under its own name.
		foreach ( $this->get_translatable_post_types() as $type ) {
			if ( is_post_type_hierarchical( $type ) ) {
				continue;
			}

			$entry = get_page_by_path( $resolved['path'], OBJECT, $type );

			if ( $entry instanceof WP_Post && in_array( $entry->post_status, array( 'publish', 'private' ), true ) ) {
				return $type;
			}
		}

		return '';
	}

	/**
	 * Setup rewrite rules
	 */
	public function setup_rewrite_rules() {
		global $wp_rewrite;

		$languages     = $this->get_languages();
		$default       = $this->get_default_language();
		$comments_base = $wp_rewrite instanceof WP_Rewrite && $wp_rewrite->comments_base ? preg_quote( $wp_rewrite->comments_base, '#' ) : 'comments';

		// Rules from an earlier call, on another site of a network for one,
		// would otherwise be written into this site's stored rules.
		$this->remove_rewrite_rules();

		$others = $wp_rewrite instanceof WP_Rewrite ? $wp_rewrite->extra_rules_top : array();

		foreach ( $languages as $language ) {
			$lang_code = $language['code'];

			// The default language has no prefix, see request_language().
			if ( $default === $lang_code ) {
				continue;
			}

			// Home page with language.
			add_rewrite_rule(
				'^' . $lang_code . '/?$',
				'index.php?lang=' . $lang_code,
				'top'
			);

			// Paged front page: /{lang}/page/2/.
			add_rewrite_rule(
				'^' . $lang_code . '/page/([0-9]{1,})/?$',
				'index.php?paged=$matches[1]&lang=' . $lang_code,
				'top'
			);

			// Front page feed: /{lang}/feed/.
			add_rewrite_rule(
				'^' . $lang_code . '/feed/(feed|rdf|rss|rss2|atom)/?$',
				'index.php?feed=$matches[1]&lang=' . $lang_code,
				'top'
			);
			add_rewrite_rule(
				'^' . $lang_code . '/feed/?$',
				'index.php?feed=feed&lang=' . $lang_code,
				'top'
			);

			// The site's comment feed: /{lang}/comments/feed/ and its typed
			// forms, as core routes them. Without these the entry feed rules
			// below read comments as an entry's name and answered with an
			// empty feed for an entry that does not exist.
			add_rewrite_rule(
				'^' . $lang_code . '/' . $comments_base . '/feed/(feed|rdf|rss|rss2|atom)/?$',
				'index.php?feed=$matches[1]&withcomments=1&lang=' . $lang_code,
				'top'
			);
			add_rewrite_rule(
				'^' . $lang_code . '/' . $comments_base . '/(feed|rdf|rss|rss2|atom)/?$',
				'index.php?feed=$matches[1]&withcomments=1&lang=' . $lang_code,
				'top'
			);

			// Search: /{lang}/?s=term keeps working, /{lang}/search/term/ is routed
			// here, with its pages and feeds split off the way core splits them.
			// A greedy term swallowed /page/2/ and searched for "term/page/2".
			add_rewrite_rule(
				'^' . $lang_code . '/search/(.+?)/page/?([0-9]{1,})/?$',
				'index.php?s=$matches[1]&paged=$matches[2]&lang=' . $lang_code,
				'top'
			);
			add_rewrite_rule(
				'^' . $lang_code . '/search/(.+?)/feed/(feed|rdf|rss|rss2|atom)/?$',
				'index.php?s=$matches[1]&feed=$matches[2]&lang=' . $lang_code,
				'top'
			);
			add_rewrite_rule(
				'^' . $lang_code . '/search/(.+?)/(feed|rdf|rss|rss2|atom)/?$',
				'index.php?s=$matches[1]&feed=$matches[2]&lang=' . $lang_code,
				'top'
			);
			add_rewrite_rule(
				'^' . $lang_code . '/search/(.+?)/?$',
				'index.php?s=$matches[1]&lang=' . $lang_code,
				'top'
			);

			// Paged single entry: /{lang}/slug/page/2/.
			//
			// Two things core gets right here and an earlier single rule did not.
			// A single entry paginates on page, not on paged, which is the
			// archive's variable and leaves a post querying past its own only
			// row. And a flat slug has to go through name: with verbose page
			// rules a pagename rule is validated against get_page_by_path() while
			// matching, so a post is rejected and the request falls through to a
			// 404. Only a nested path, which can only be hierarchical, uses
			// pagename.
			add_rewrite_rule(
				'^' . $lang_code . '/([^/]+)/page/([0-9]{1,})/?$',
				'index.php?name=$matches[1]&page=$matches[2]&lang=' . $lang_code,
				'top'
			);
			add_rewrite_rule(
				'^' . $lang_code . '/(.+)/page/([0-9]{1,})/?$',
				'index.php?pagename=$matches[1]&page=$matches[2]&lang=' . $lang_code,
				'top'
			);

			// Single entry feed: /{lang}/slug/feed/ and /{lang}/slug/feed/atom/,
			// split the same way. Without the typed form a flat one fell through
			// to core's attachment rule and answered with an empty feed.
			add_rewrite_rule(
				'^' . $lang_code . '/([^/]+)/feed/(feed|rdf|rss|rss2|atom)/?$',
				'index.php?name=$matches[1]&feed=$matches[2]&lang=' . $lang_code,
				'top'
			);
			add_rewrite_rule(
				'^' . $lang_code . '/(.+?)/feed/(feed|rdf|rss|rss2|atom)/?$',
				'index.php?pagename=$matches[1]&feed=$matches[2]&lang=' . $lang_code,
				'top'
			);
			add_rewrite_rule(
				'^' . $lang_code . '/([^/]+)/feed/?$',
				'index.php?name=$matches[1]&feed=feed&lang=' . $lang_code,
				'top'
			);
			add_rewrite_rule(
				'^' . $lang_code . '/(.+)/feed/?$',
				'index.php?pagename=$matches[1]&feed=feed&lang=' . $lang_code,
				'top'
			);

			// Embeds, comment pages and trackbacks of an entry, split the same
			// way. Without these the catch-all below took the tail as part of
			// the path, and core then read /{lang}/entry/embed/ as an
			// attachment called entry: all three answered 404.
			$tails = array(
				'embed/?'                    => 'embed=true',
				'comment-page-([0-9]{1,})/?' => 'cpage=$matches[2]',
				'trackback/?'                => 'tb=1',
			);

			foreach ( $tails as $tail => $query ) {
				add_rewrite_rule(
					'^' . $lang_code . '/([^/]+)/' . $tail . '$',
					'index.php?name=$matches[1]&' . $query . '&lang=' . $lang_code,
					'top'
				);
				add_rewrite_rule(
					'^' . $lang_code . '/(.+?)/' . $tail . '$',
					'index.php?pagename=$matches[1]&' . $query . '&lang=' . $lang_code,
					'top'
				);
			}

			// Single level slugs (posts) with language prefix.
			add_rewrite_rule(
				'^' . $lang_code . '/([^/]+)/?$',
				'index.php?name=$matches[1]&lang=' . $lang_code,
				'top'
			);

			// Multi-level slugs (pages/hierarchical) with language prefix.
			add_rewrite_rule(
				'^' . $lang_code . '/(.+)/?$',
				'index.php?pagename=$matches[1]&lang=' . $lang_code,
				'top'
			);

			// /{lang}/slug/2/, which is the address WordPress itself considers
			// canonical for a paged entry and where it redirects /page/2/ to.
			// Both come after the rule above so a child page whose own slug is a
			// number still wins: that rule is validated while matching and only
			// falls through to these when no such page exists.
			add_rewrite_rule(
				'^' . $lang_code . '/([^/]+)/([0-9]{1,})/?$',
				'index.php?name=$matches[1]&page=$matches[2]&lang=' . $lang_code,
				'top'
			);
			add_rewrite_rule(
				'^' . $lang_code . '/(.+)/([0-9]{1,})/?$',
				'index.php?pagename=$matches[1]&page=$matches[2]&lang=' . $lang_code,
				'top'
			);
		}

		// What this call added is the plugin's own, and only that is taken out
		// again: a theme's rule may carry lang= as well.
		$this->own_rules = $wp_rewrite instanceof WP_Rewrite ? array_diff_assoc( $wp_rewrite->extra_rules_top, $others ) : array();

		// These rules are the current list's.
		$this->rules_outdated   = false;
		$this->rules_built_from = array( $languages, $default );

		// Add lang query var.
		add_rewrite_tag( '%lang%', '([^&]+)' );
	}

	/**
	 * Take the plugin's rules out of the rewrite object before a flush.
	 *
	 * Deactivation flushes after init has already registered the rules, so a
	 * plain flush wrote them back into the stored rules and /tr/ kept answering,
	 * with the default text, after the plugin was switched off.
	 *
	 * Only the rules setup_rewrite_rules() registered go. Every rule with lang=
	 * in its query went before, and with them one a theme or another plugin had
	 * registered for an address of its own.
	 */
	public function remove_rewrite_rules() {
		global $wp_rewrite;

		$own             = $this->own_rules;
		$this->own_rules = array();

		if ( ! $wp_rewrite instanceof WP_Rewrite ) {
			return;
		}

		foreach ( $own as $regex => $query ) {
			// A pattern registered again since, with another query, is not the plugin's any more.
			if ( isset( $wp_rewrite->extra_rules_top[ $regex ] ) && $query === $wp_rewrite->extra_rules_top[ $regex ] ) {
				unset( $wp_rewrite->extra_rules_top[ $regex ] );
			}
		}
	}

	/**
	 * Ask for the rewrite rules to be rebuilt on the next request.
	 *
	 * The flag is an autoloaded option that stays in place at 0 once used.
	 * WordPress serves autoloaded options from memory, so checking it costs
	 * nothing, where the transient this replaced cost every request a query.
	 * Each ask stores a mark of its own, so the request that flushes can tell
	 * the ask it read from one made since.
	 */
	public function request_rewrite_flush() {
		update_option( 'multilify_flush_rewrite_rules', wp_generate_uuid4(), true );
	}

	/**
	 * Read the ask for a flush as the database holds it now.
	 *
	 * A request reads its options when it starts, and another request may
	 * have flushed, or asked again, since.
	 *
	 * @return string The mark of the ask that is waiting, '0' or nothing when none is.
	 */
	private function waiting_flush() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The cache holds this request's own copy, which is what this read has to get past.
		return (string) $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'multilify_flush_rewrite_rules' )
		);
	}

	/**
	 * Take the ask this request read, unless another has been made since.
	 *
	 * One statement compares and clears. Between a read and a write of its
	 * own, another request's ask could arrive and be cleared unseen.
	 *
	 * @param string $asked The mark this request read when it started.
	 */
	private function take_flush( $asked ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- update_option() writes by name alone, whatever the option holds by then.
		$taken = $wpdb->query(
			$wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = '0' WHERE option_name = %s AND option_value = %s", 'multilify_flush_rewrite_rules', $asked )
		);

		// The cache still holds the mark, and a persistent one would hand it to every later request.
		if ( $taken ) {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'multilify_flush_rewrite_rules', 'options' );
		}
	}

	/**
	 * Read the languages and the default as a request starting now would.
	 *
	 * This request's own copies are dropped first, so both come from the
	 * database, through the same filters as the ones the rules were built from.
	 *
	 * @return array The list and the default.
	 */
	private function languages_now() {
		foreach ( array( 'alloptions', 'notoptions', 'multilify_languages', 'multilify_default_language' ) as $key ) {
			wp_cache_delete( $key, 'options' );
		}

		return array( $this->get_languages(), $this->get_default_language() );
	}

	/**
	 * Ask for new rewrite rules when a stored language list has other codes.
	 *
	 * The rules are built from the codes, in their order, so a new name or flag
	 * leaves them as they are. The list can come from any script, so a value
	 * that is not a list of languages counts as one without codes.
	 *
	 * @param mixed $old_value List before the change. The option's name when the option is new, which holds no codes.
	 * @param mixed $value     List after the change.
	 */
	public function flush_for_changed_language_codes( $old_value, $value ) {
		$old_codes = is_array( $old_value ) ? array_column( $old_value, 'code' ) : array();
		$new_codes = is_array( $value ) ? array_column( $value, 'code' ) : array();

		if ( $old_codes !== $new_codes ) {
			$this->flush_for_changed_languages();
		}
	}

	/**
	 * Ask for new rewrite rules after the list of languages or the default changed.
	 *
	 * Rules this request has already built are the ones of the list before.
	 * They are not registered a second time: the plugin's rules would lose
	 * their turn among the rules of others, or take back a pattern a theme
	 * registered since, and the first rule that matches decides a request.
	 * The flush waits for the next request, which builds the rules on init
	 * like any other.
	 */
	public function flush_for_changed_languages() {
		if ( false === $this->rules_outdated ) {
			$this->rules_outdated = true;
		}

		$this->request_rewrite_flush();
	}

	/**
	 * Flush the rewrite rules when a change has asked for it.
	 */
	public function maybe_flush_rewrite_rules() {
		$asked = (string) get_option( 'multilify_flush_rewrite_rules' );

		// A list or a default stored on init, after this request built its
		// rules, was flushed with the rules of the one before it: the flush
		// took the flag, and the new language answered 404 until another one.
		// The flag stays, and the next request flushes rules of its own.
		if ( $this->rules_outdated || ! $asked ) {
			return;
		}

		// This request read the ask, and the list its rules are built from,
		// when it started. Another request may have flushed since, or stored
		// a newer list: these rules written over that list's would take its
		// new language's addresses away. Holding the newest ask is no proof,
		// since the first request after an update makes its own once its
		// rules are built. So it flushes only while the list it built from
		// is the one stored, and leaves the ask to the next request otherwise.
		if ( $this->waiting_flush() !== $asked || $this->languages_now() !== $this->rules_built_from ) {
			return;
		}

		flush_rewrite_rules();

		// An ask made while the rules were being written is a later request's.
		$this->take_flush( $asked );

		// A request held up here writes its rules after those of a list
		// stored in the meantime, whose own flush has come and gone. Nothing
		// is waiting by then, so it asks again.
		if ( $this->languages_now() !== $this->rules_built_from ) {
			$this->request_rewrite_flush();
		}
	}

	/**
	 * Bring a site up to the running version once, after an update.
	 *
	 * A plugin update never runs the activation hook, so new rewrite rules
	 * would wait for someone to save the permalinks. Runs on init, in the first
	 * request after the update, so a route the new version added never 404s
	 * until an administrator happens to log in. A site a network activation
	 * never reached is brought up the same way on its first request.
	 */
	public function maybe_upgrade() {
		if ( MULTILIFY_VERSION === get_option( 'multilify_version' ) ) {
			return;
		}

		// A failed attempt from an earlier version gets one more try.
		if ( 'failed' === get_option( 'multilify_db_indexes_created' ) ) {
			delete_option( 'multilify_db_indexes_created' );
		}

		$this->request_rewrite_flush();

		// The rewrite flag replaced a transient; an old one would just expire.
		delete_transient( 'multilify_flush_rewrite_rules' );

		update_option( 'multilify_version', MULTILIFY_VERSION, true );
	}

	/**
	 * Create the lookup index, in an administrator's own request.
	 *
	 * The admin_init action also fires for anonymous admin-ajax.php and
	 * admin-post.php requests, and an ALTER TABLE has no place in a visitor's.
	 */
	public function maybe_create_db_indexes_for_admin() {
		if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->maybe_create_db_indexes();
	}

	/**
	 * Create database indexes for better performance.
	 *
	 * Runs from activation and from the admin, once per version. A
	 * failure is recorded rather than retried: it used to run on every init
	 * and repeat a failing ALTER TABLE on every request of the site.
	 */
	public function maybe_create_db_indexes() {
		global $wpdb;

		// Check if indexes already created, or already tried and failed.
		if ( get_option( 'multilify_db_indexes_created' ) ) {
			return;
		}

		// Create index on meta_key and meta_value for faster slug lookups.
		$index_name = 'multilify_slug_lookup';

		// Check if index exists.
		// Schema information queries must access INFORMATION_SCHEMA directly.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
		$index_exists = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(1) FROM INFORMATION_SCHEMA.STATISTICS
			WHERE table_schema = DATABASE()
			AND table_name = %s
			AND index_name = %s',
				$wpdb->postmeta,
				$index_name
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $index_exists ) {
			// Create composite index for meta_key and meta_value (first 191 chars for utf8mb4).
			// Sanitize index name (alphanumeric and underscore only).
			$safe_index_name = preg_replace( '/[^a-zA-Z0-9_]/', '', $index_name );

			// Index name is manually sanitized above (only alphanumeric and underscore allowed).
			// Schema changes require direct queries and cannot use prepared statements for DDL.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->query(
				"ALTER TABLE {$wpdb->postmeta} ADD INDEX {$safe_index_name} (meta_key(191), meta_value(191))"
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.SchemaChange
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter

			update_option( 'multilify_db_indexes_created', $wpdb->last_error ? 'failed' : true );
		} else {
			// Index already exists, mark as created.
			update_option( 'multilify_db_indexes_created', true );
		}
	}

	/**
	 * Detect language from URL
	 *
	 * @param WP_Query $query Query being prepared.
	 * @return WP_Query Query adjusted for the detected language.
	 */
	public function detect_language( $query ) {
		if ( is_admin() || ! $query->is_main_query() ) {
			return $query;
		}

		$lang = $query->get( 'lang' );

		// lang is a public query variable, so any value at all can arrive on any
		// address. The address decides: a prefix sets the language, and without
		// one the variable is dropped rather than carried into the document
		// language and the Content-Language header.
		list( $prefixed, $path_lang ) = $this->request_language();

		if ( ! $prefixed ) {
			if ( $lang ) {
				$query->set( 'lang', '' );
			}

			return $query;
		}

		if ( $lang !== $path_lang ) {
			$query->set( 'lang', $path_lang );
			$lang = $path_lang;
		}

		$this->current_language = $lang;

		// Only a bare language home stands in for the front page. A language in
		// front of a search, an archive or a taxonomy is still that archive, and
		// forcing is_home there sends themes to the wrong template.
		$carried = array_diff( array_keys( (array) $query->query ), array( 'lang', 'paged', 'page', 'feed' ) );

		if ( empty( $carried ) ) {
			$query->is_home = true;
			$query->is_404  = false;
		}

		return $query;
	}

	/**
	 * Show a term's name and description in the language being viewed.
	 *
	 * Every term core prints passes through get_term(): the archive title, the
	 * document title, category lists, the tag cloud and a post's terms. Core
	 * sanitizes the term for display after this filter. A term
	 * without a translation keeps the default language's text.
	 *
	 * Only on a page being read: wp_update_term() reads the term through
	 * get_term() and writes it back, so a category saved through
	 * /tr/?rest_route= stored its Turkish name as the default one. REST
	 * answers in the default language, as it does under /wp-json/.
	 *
	 * @param WP_Term|mixed $term Term being read.
	 * @return WP_Term|mixed The term, with translated text where it has some.
	 */
	public function filter_term( $term ) {
		if ( ! $term instanceof WP_Term || is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! $this->is_redirectable_request() ) {
			return $term;
		}

		$lang = $this->get_current_language();

		if ( $lang === $this->get_default_language() ) {
			return $term;
		}

		foreach ( array( 'name', 'description' ) as $field ) {
			$value = trim( (string) get_term_meta( $term->term_id, '_multilang_' . $field . '_' . $lang, true ) );

			if ( '' !== $value ) {
				$term->$field = $value;
			}
		}

		return $term;
	}

	/**
	 * Add the translation fields to the term screens of every public taxonomy.
	 */
	public function register_term_fields() {
		$taxonomies = get_taxonomies(
			array(
				'public'  => true,
				'show_ui' => true,
			)
		);

		foreach ( $taxonomies as $taxonomy ) {
			add_action( $taxonomy . '_add_form_fields', array( $this, 'render_term_add_fields' ) );
			add_action( $taxonomy . '_edit_form_fields', array( $this, 'render_term_edit_fields' ) );
		}
	}

	/**
	 * Print the translation fields on the Add New term form.
	 */
	public function render_term_add_fields() {
		$this->render_term_fields( null );
	}

	/**
	 * Print the translation fields on the Edit term screen.
	 *
	 * @param WP_Term $term Term being edited.
	 */
	public function render_term_edit_fields( $term ) {
		$this->render_term_fields( $term );
	}

	/**
	 * Print a name and a description field for each non-default language.
	 *
	 * The Add New form lays its fields out as blocks and the Edit screen as
	 * table rows, so the same fields are wrapped for each.
	 *
	 * @param WP_Term|null $term Term being edited, or null on the Add New form.
	 */
	private function render_term_fields( $term ) {
		$default = $this->get_default_language();
		$rows    = $term instanceof WP_Term;

		wp_nonce_field( 'multilify_term_translations', 'multilify_term_nonce' );

		foreach ( $this->get_languages() as $language ) {
			$code = $language['code'];

			if ( $code === $default ) {
				continue;
			}

			$name = isset( $language['name'] ) && '' !== trim( (string) $language['name'] ) ? $language['name'] : $code;
			$dir  = $this->is_rtl_language( $code ) ? 'rtl' : 'ltr';

			$fields = array(
				'name'        => array(
					/* translators: %s: Language name, e.g. Deutsch. */
					'label' => sprintf( __( 'Name in %s', 'multilify' ), $name ),
					'value' => $rows ? (string) get_term_meta( $term->term_id, '_multilang_name_' . $code, true ) : '',
				),
				'description' => array(
					/* translators: %s: Language name, e.g. Deutsch. */
					'label' => sprintf( __( 'Description in %s', 'multilify' ), $name ),
					'value' => $rows ? (string) get_term_meta( $term->term_id, '_multilang_description_' . $code, true ) : '',
				),
			);

			foreach ( $fields as $field => $attributes ) {
				$id      = 'multilify-term-' . $field . '-' . $code;
				$control = 'name' === $field
					? sprintf( '<input type="text" id="%1$s" name="multilify_term[%2$s][name]" value="%3$s" lang="%2$s" dir="%4$s" />', esc_attr( $id ), esc_attr( $code ), esc_attr( $attributes['value'] ), esc_attr( $dir ) )
					: sprintf( '<textarea id="%1$s" name="multilify_term[%2$s][description]" rows="3" lang="%2$s" dir="%4$s">%3$s</textarea>', esc_attr( $id ), esc_attr( $code ), esc_textarea( $attributes['value'] ), esc_attr( $dir ) );
				$label   = sprintf( '<label for="%1$s">%2$s</label>', esc_attr( $id ), esc_html( $attributes['label'] ) );

				if ( $rows ) {
					printf( '<tr class="form-field"><th scope="row">%1$s</th><td>%2$s</td></tr>', $label, $control ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Both parts are escaped as they are built above.
				} else {
					printf( '<div class="form-field">%1$s%2$s</div>', $label, $control ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Both parts are escaped as they are built above.
				}
			}
		}
	}

	/**
	 * Store the translated names and descriptions posted from a term screen.
	 *
	 * Quick Edit saves a term without these fields and without the nonce, so
	 * it leaves the translations alone rather than clearing them.
	 *
	 * @param int $term_id Term being saved.
	 */
	public function save_term_translations( $term_id ) {
		if ( ! isset( $_POST['multilify_term_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['multilify_term_nonce'] ) ), 'multilify_term_translations' ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_term', $term_id ) ) {
			return;
		}

		$posted  = isset( $_POST['multilify_term'] ) && is_array( $_POST['multilify_term'] ) ? wp_unslash( $_POST['multilify_term'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value is sanitized below, by field.
		$default = $this->get_default_language();

		foreach ( $this->get_languages() as $language ) {
			$code = $language['code'];

			if ( $code === $default || ! isset( $posted[ $code ] ) || ! is_array( $posted[ $code ] ) ) {
				continue;
			}

			$values = array(
				'name'        => isset( $posted[ $code ]['name'] ) && is_scalar( $posted[ $code ]['name'] ) ? sanitize_text_field( $posted[ $code ]['name'] ) : '',
				'description' => isset( $posted[ $code ]['description'] ) && is_scalar( $posted[ $code ]['description'] ) ? wp_kses_post( trim( (string) $posted[ $code ]['description'] ) ) : '',
			);

			foreach ( $values as $field => $value ) {
				$key = '_multilang_' . $field . '_' . $code;

				if ( '' === $value ) {
					delete_term_meta( $term_id, $key );
				} else {
					// update_term_meta() unslashes again, which dropped a backslash.
					update_term_meta( $term_id, $key, wp_slash( $value ) );
				}
			}
		}
	}

	/**
	 * Build the address of the archive being viewed in another language.
	 *
	 * An archive's address is WordPress' own with the language in front, so
	 * its path after the prefix moves to the other language unchanged, page
	 * number and all.
	 *
	 * @param string $lang_code Language to build the address for.
	 * @return string Absolute URL.
	 */
	private function archive_language_url( $lang_code ) {
		global $wp_rewrite;

		$path = (string) $this->archive_path();

		if ( $lang_code !== $this->get_default_language() ) {
			/**
			 * Filters the path of the archive being viewed in a translated language.
			 *
			 * Lets a plugin whose archive has a translated address, such as a shop page's
			 * translated slug, name it instead of the viewed language's own path.
			 *
			 * @param string $path      Path after the prefix, without surrounding slashes.
			 * @param string $lang_code Language the address is built for.
			 */
			$path = (string) apply_filters( 'multilify_archive_path', $path, $lang_code );

			return $this->prefixed_url( $lang_code, $path );
		}

		$root = $wp_rewrite instanceof WP_Rewrite ? $wp_rewrite->root : '';

		return home_url( '' !== $path ? user_trailingslashit( '/' . $root . $path ) : '/' );
	}

	/**
	 * Path after the language prefix of the archive being viewed.
	 *
	 * Built from the queried term, author, date or post type, not from the
	 * request: /tr/?cat=3 has no path, and its hreflang declared the language
	 * homes as the category's alternates. A path such as /category/x/news/
	 * that WordPress also answers is not repeated either.
	 *
	 * @return string|false Path without surrounding slashes, or false when the archive has no address of its own.
	 */
	private function archive_path() {
		global $wp_rewrite;

		$year  = (int) get_query_var( 'year' );
		$month = (int) get_query_var( 'monthnum' );
		$url   = false;

		if ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			$url  = $term instanceof WP_Term ? get_term_link( $term ) : false;
		} elseif ( is_author() ) {
			// An unknown author name still lists posts, under no address of its own.
			$url = get_queried_object() instanceof WP_User ? get_author_posts_url( get_queried_object_id() ) : false;
		} elseif ( is_post_type_archive() ) {
			$type = get_query_var( 'post_type' );
			$url  = get_post_type_archive_link( is_array( $type ) ? reset( $type ) : $type );
		} elseif ( is_day() && $year ) {
			$url = get_day_link( $year, $month, (int) get_query_var( 'day' ) );
		} elseif ( is_month() && $year ) {
			$url = get_month_link( $year, $month );
		} elseif ( is_year() && $year ) {
			$url = get_year_link( $year );
		}

		if ( ! is_string( $url ) || '' === $url ) {
			return false;
		}

		// The link functions above already carry the current language's prefix.
		$start = home_url( '/' . ( $wp_rewrite instanceof WP_Rewrite ? $wp_rewrite->root : '' ) );
		$lang  = $this->get_current_language();

		if ( $lang !== $this->get_default_language() ) {
			$start .= $lang . '/';
		}

		if ( 0 !== strpos( $url, $start ) ) {
			return false;
		}

		$path  = trim( substr( $url, strlen( $start ) ), '/' );
		$paged = (int) get_query_var( 'paged' );

		return $paged > 1 ? ltrim( $path . '/' . $wp_rewrite->pagination_base . '/' . $paged, '/' ) : $path;
	}

	/**
	 * Whether the page being viewed is an archive with an address per language.
	 *
	 * A feed is left out: a switcher inside a feed item linked each language
	 * to the feed instead of to a page.
	 *
	 * @return bool
	 */
	private function is_language_archive() {
		return is_archive() && ! is_feed() && '' !== (string) get_option( 'permalink_structure' ) && false !== $this->archive_path();
	}

	/**
	 * Filter post title
	 *
	 * @param string   $title   Original post title.
	 * @param int|null $post_id Post the title belongs to.
	 * @return string Translated title when available, original title otherwise.
	 */
	public function filter_title( $title, $post_id = null ) {
		if ( ! $post_id || is_admin() ) {
			return $title;
		}

		$translated_title = $this->translated_title( $post_id, $title );

		if ( '' !== $translated_title ) {
			return $this->format_title_like_core( $translated_title, $post_id );
		}

		return $title;
	}

	/**
	 * Mark a translated title the way WordPress marks the post's own one.
	 *
	 * WordPress prefixes a password-protected or private entry in get_the_title()
	 * before the the_title filter runs, so replacing the title dropped
	 * "Protected:" from every translation of such an entry.
	 *
	 * @param string $title   Translated title.
	 * @param int    $post_id Post the title belongs to.
	 * @return string Title carrying the same prefix the original would have.
	 */
	private function format_title_like_core( $title, $post_id ) {
		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post ) {
			return $title;
		}

		if ( ! empty( $post->post_password ) ) {
			/* translators: %s: Protected post title. */
			$prepend = __( 'Protected: %s' ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- WordPress' own string, so the prefix reads the same as on the original title.

			/** This filter is documented in wp-includes/post-template.php */
			return sprintf( apply_filters( 'protected_title_format', $prepend, $post ), $title );
		}

		if ( 'private' === $post->post_status ) {
			/* translators: %s: Private post title. */
			$prepend = __( 'Private: %s' ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- WordPress' own string, as above.

			/** This filter is documented in wp-includes/post-template.php */
			return sprintf( apply_filters( 'private_title_format', $prepend, $post ), $title );
		}

		return $title;
	}

	/**
	 * Translate the current entry's text when it reaches the_content unsplit.
	 *
	 * The translation normally enters through content_pagination (see
	 * filter_content_pagination()), so the_content already receives the
	 * translated part. This covers code that passes the entry's stored text to
	 * the_content itself. Any other text is left alone: replacing every string
	 * while a translated entry was the global post printed that entry's text
	 * in a related-posts section or a theme section showing another page.
	 *
	 * @param string $content Content being filtered.
	 * @return string Translated content when it is the current entry's own text.
	 */
	public function filter_content( $content ) {
		if ( is_admin() ) {
			return $content;
		}

		$post = get_post();

		// A protected entry hands this filter WordPress' password form in
		// place of its content. Returning the translation instead served the
		// full text in every other language without the password.
		if ( ! $post instanceof WP_Post || $content !== $post->post_content || post_password_required( $post ) ) {
			return $content;
		}

		$translated_content = $this->translated_content( $post );

		return '' !== $translated_content ? $translated_content : $content;
	}

	/**
	 * Show an entry's excerpt in the language being viewed.
	 *
	 * The entry is the one WordPress passes, never the global post: inside a
	 * related-posts list the global post is the page around it, and its
	 * excerpt was printed under every other entry's title.
	 *
	 * Without an excerpt translation, a hand-written excerpt is text in the
	 * default language. An entry with translated content then gets the
	 * automatic excerpt instead, which WordPress builds from the translated
	 * content, so an English summary no longer sits under a Turkish title.
	 *
	 * @param string       $excerpt Excerpt WordPress is about to show, post_excerpt so far.
	 * @param WP_Post|null $post    Entry the excerpt belongs to (passed since WordPress 4.5).
	 * @return string Excerpt translation, an empty string to have WordPress build one, or the excerpt as given.
	 */
	public function filter_excerpt( $excerpt, $post = null ) {
		if ( is_admin() || ! $post instanceof WP_Post ) {
			return $excerpt;
		}

		$lang        = $this->get_current_language();
		$translation = $this->get_translation( $post->ID, 'excerpt', $lang );

		if ( '' !== $translation ) {
			return $translation;
		}

		// Only the entry's own excerpt: one another filter wrote is left to it.
		if ( $lang !== $this->get_default_language() && '' !== trim( $excerpt ) && $excerpt === $post->post_excerpt && '' !== $this->translated_content( $post ) ) {
			return '';
		}

		return $excerpt;
	}

	/**
	 * Filter permalink
	 *
	 * @param string      $url  Original post permalink.
	 * @param WP_Post|int $post Post the permalink belongs to. The page_link filter passes an ID.
	 * @return string Language-aware permalink.
	 */
	public function filter_permalink( $url, $post ) {
		if ( is_admin() ) {
			return $url;
		}

		// page_link passes a post ID while post_link and post_type_link pass a WP_Post.
		$post = get_post( $post );

		if ( ! $post instanceof WP_Post ) {
			return $url;
		}

		// Only a translated type has an address under a prefix. Rebuilt from
		// the bare slug, any other type lost its base, so a WooCommerce
		// product linked from a Turkish page went to a 404 at /tr/<slug>/.
		if ( ! in_array( $post->post_type, $this->get_translatable_post_types(), true ) ) {
			return $url;
		}

		$lang = $this->get_current_language();

		// The front page lives at the language home, never under its own slug.
		if ( $post->ID === $this->front_page_id() ) {
			return $lang === $this->get_default_language() ? $url : $this->get_unfiltered_language_url( $lang );
		}

		return $this->translated_permalink( $post, $lang, $url );
	}

	/**
	 * Build the path for a post in an explicit language.
	 *
	 * Keeps the ancestor segments of a hierarchical post so that a child page
	 * resolves, each in the language's own form when it has one.
	 *
	 * @param WP_Post $post        Post the path is built for.
	 * @param string  $custom_slug Translated slug, empty when the post has none in this language.
	 * @param string  $lang_code   Language the ancestors should be resolved in.
	 * @return string Path without surrounding slashes.
	 */
	private function build_translated_path_for( $post, $custom_slug, $lang_code ) {
		$slug = '' !== (string) $custom_slug ? (string) $custom_slug : $this->entry_slug( $post, $lang_code );

		if ( '' === $slug ) {
			return '';
		}

		if ( ! is_post_type_hierarchical( $post->post_type ) ) {
			return $slug;
		}

		$segments = array( $slug );
		$parent   = (int) $post->post_parent;
		$guard    = 0;

		// Walk up the tree, keeping ancestors in their own translated form when there is one.
		while ( $parent > 0 && $guard < 20 ) {
			$ancestor = get_post( $parent );

			if ( ! $ancestor instanceof WP_Post ) {
				break;
			}

			array_unshift( $segments, $this->entry_slug( $ancestor, $lang_code ) );

			$parent = (int) $ancestor->post_parent;
			++$guard;
		}

		return implode( '/', $segments );
	}

	/**
	 * The slug an entry answers to in a language.
	 *
	 * A language without a slug of its own uses the one the default language
	 * gave the entry, which is its public name: #105 internal-name renamed
	 * public-name was linked as /tr/internal-name/ under every other language.
	 *
	 * @param WP_Post $post      Entry the slug belongs to.
	 * @param string  $lang_code Language code.
	 * @return string Slug, the entry's post_name when no language renamed it.
	 */
	private function entry_slug( $post, $lang_code ) {
		$slug = $this->get_translation( $post->ID, 'slug', $lang_code );

		if ( '' === $slug && $lang_code !== $this->get_default_language() ) {
			$slug = $this->get_translation( $post->ID, 'slug', $this->get_default_language() );
		}

		return '' !== $slug ? $slug : (string) $post->post_name;
	}

	/**
	 * Build an entry's address in a language.
	 *
	 * Every translated address the plugin prints or redirects to comes from
	 * here, so they all follow the permalink structure: its trailing slash
	 * (on /%postname% each slashed link answered 301), and index.php/ under
	 * PATHINFO permalinks. A prefixed language keeps the flat
	 * /{lang}/{path}/ form its rewrite rules expect.
	 *
	 * @param WP_Post $post     Entry of a translated post type.
	 * @param string  $lang     Language code.
	 * @param string  $core_url WordPress' own permalink for the entry, empty to fall back on the language home.
	 * @return string Absolute URL.
	 */
	private function translated_permalink( $post, $lang, $core_url ) {
		$own_slug = $this->get_translation( $post->ID, 'slug', $lang );

		// Without a slug of its own the default language keeps WordPress'
		// address. A child renamed only through its parent was printed as
		// /about-us/kid-b/, which nothing resolves without a prefix.
		if ( $lang === $this->get_default_language() ) {
			return '' === $own_slug ? $core_url : $this->swap_entry_path( $post, $core_url, $this->build_translated_path_for( $post, $own_slug, $lang ) );
		}

		$path = $this->build_translated_path_for( $post, $own_slug, $lang );

		// A draft never given a name has no path, and its preview link led to the language home.
		if ( '' === $path ) {
			return '' !== $core_url ? $core_url : $this->prefixed_url( $lang );
		}

		return $this->prefixed_url( $lang, $path, is_post_type_hierarchical( $post->post_type ) ? 'page' : 'single' );
	}

	/**
	 * Build an address under a language prefix.
	 *
	 * @param string $lang_code Language code.
	 * @param string $path      Path after the prefix, without surrounding slashes. Empty for the language home.
	 * @param string $type      Kind of address, passed to user_trailingslashit().
	 * @return string Absolute URL.
	 */
	private function prefixed_url( $lang_code, $path = '', $type = '' ) {
		global $wp_rewrite;

		// index.php/ under PATHINFO permalinks, where a server without rewrites
		// can only reach WordPress through it.
		$root = $wp_rewrite instanceof WP_Rewrite ? $wp_rewrite->root : '';
		$base = '/' . $root . $lang_code . '/';

		// The bare language home keeps its slash, as the bare site home does.
		if ( '' === $path ) {
			return home_url( $base );
		}

		return home_url( user_trailingslashit( $base . $path, $type ) );
	}

	/**
	 * Put a translated path in place of the entry's own one inside its permalink.
	 *
	 * The default language has no prefix, so its address stays inside the
	 * permalink structure. Built from the bare slug, it lost the structure's
	 * front or %category%: under /blog/%postname%/ a renamed entry was printed
	 * as /public-name/, a 404, and its real address redirected there.
	 *
	 * @param WP_Post $post     Entry the address belongs to.
	 * @param string  $core_url WordPress' own permalink for the entry.
	 * @param string  $path     Path the entry answers to, without surrounding slashes.
	 * @return string The permalink with the path swapped, or the flat address when the structure does not carry the entry's name.
	 */
	private function swap_entry_path( $post, $core_url, $path ) {
		global $wp_rewrite;

		$hierarchical = is_post_type_hierarchical( $post->post_type );
		$type         = $hierarchical ? 'page' : 'single';
		$own          = $hierarchical ? (string) get_page_uri( $post ) : (string) $post->post_name;

		if ( '' === $own || $own === $path ) {
			return $core_url;
		}

		$length = strcspn( $core_url, '?#' );
		$base   = untrailingslashit( substr( $core_url, 0, $length ) ) . '/';
		$at     = strrpos( $base, '/' . $own . '/' );

		// A structure such as /archives/%post_id% names no entry. The flat
		// address resolves there, and without it the slug did nothing while
		// /public-name stayed a second address of the entry.
		if ( false === $at ) {
			$root = $wp_rewrite instanceof WP_Rewrite ? $wp_rewrite->root : '';

			return home_url( user_trailingslashit( '/' . $root . $path, $type ) );
		}

		$base = substr_replace( $base, '/' . $path . '/', $at, strlen( $own ) + 2 );

		return user_trailingslashit( $base, $type ) . substr( $core_url, $length );
	}

	/**
	 * Read an entry's permalink without the language applied.
	 *
	 * @param WP_Post $post Entry.
	 * @return string WordPress' own permalink.
	 */
	private function core_permalink( $post ) {
		$filters = array( 'post_link', 'page_link', 'post_type_link' );

		foreach ( $filters as $filter ) {
			remove_filter( $filter, array( $this, 'filter_permalink' ), 10 );
		}

		$permalink = (string) get_permalink( $post );

		foreach ( $filters as $filter ) {
			add_filter( $filter, array( $this, 'filter_permalink' ), 10, 2 );
		}

		return $permalink;
	}

	/**
	 * Keep an attachment on WordPress' own address.
	 *
	 * WordPress builds an attachment link on the parent's permalink, which
	 * carries the language by then, and an attachment has no address under a prefix:
	 * a [gallery] on a Turkish entry linked /tr/ekimde-liman/harbor-photo/, a
	 * 404, whether attachment pages are enabled or send on to the file.
	 *
	 * @param string $link    Attachment link as WordPress built it.
	 * @param int    $post_id Attachment ID.
	 * @return string Attachment link built on the parent's own permalink.
	 */
	public function filter_attachment_link( $link, $post_id ) {
		$attachment = get_post( $post_id );
		$parent     = $attachment instanceof WP_Post && $attachment->post_parent ? get_post( $attachment->post_parent ) : null;

		if ( ! $parent instanceof WP_Post ) {
			return $link;
		}

		// A page parent is read through _get_page_link(), which the language
		// never touches, so only a link that starts with the filtered one moves.
		$filtered = trailingslashit( (string) get_permalink( $parent ) );
		$own      = trailingslashit( $this->core_permalink( $parent ) );

		if ( $filtered === $own || 0 !== strpos( $link, $filtered ) ) {
			return $link;
		}

		return $own . substr( $link, strlen( $filtered ) );
	}

	/**
	 * Whether the request may be answered with a redirect.
	 *
	 * Only GET and HEAD, as in redirect_canonical(): a redirected POST loses
	 * its body, so a form posting to the site root lost its submission.
	 *
	 * @return bool
	 */
	private function is_redirectable_request() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		return in_array( $method, array( 'GET', 'HEAD' ), true );
	}

	/**
	 * Carry the request's query string over to a redirect target.
	 *
	 * Taken as it came: esc_url_raw() read a query holding a colon as a URL
	 * of an unknown protocol and dropped it whole. wp_safe_redirect() still
	 * cleans the address and keeps it on this site.
	 *
	 * @param string $target Redirect target without a query string.
	 * @return string Target with the query string, when there is one.
	 */
	private function with_query_string( $target ) {
		$query = isset( $_SERVER['QUERY_STRING'] ) ? (string) wp_unslash( $_SERVER['QUERY_STRING'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wp_safe_redirect() sanitizes the whole address; sanitizing here mangled the query.

		return '' !== $query ? $this->append_to_url( $target, '?' . $query ) : $target;
	}

	/**
	 * Join path segments for comparison, without the permalink root.
	 *
	 * Under PATHINFO permalinks an address opens with index.php/, which may
	 * or may not have been read off the request already. Dropped on both
	 * sides, a request and the address it is compared with always agree.
	 *
	 * @param array $segments Path segments below the home.
	 * @return string Sanitized segments joined with slashes.
	 */
	private function path_below_root( $segments ) {
		global $wp_rewrite;

		$segments = array_values( array_filter( array_map( 'sanitize_title', $segments ) ) );
		$root     = $wp_rewrite instanceof WP_Rewrite ? sanitize_title( trim( $wp_rewrite->root, '/' ) ) : '';

		if ( '' !== $root && isset( $segments[0] ) && $segments[0] === $root ) {
			array_shift( $segments );
		}

		return implode( '/', $segments );
	}

	/**
	 * Shortcode handler for [multilify_switcher].
	 *
	 * Supports show_name and show_flag attributes, e.g.
	 * [multilify_switcher show_name="false"].
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function switcher_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'show_flag' => 'true',
				'show_name' => 'true',
			),
			$atts,
			'multilify_switcher'
		);

		return $this->get_language_switcher(
			array(
				'show_flag' => filter_var( $atts['show_flag'], FILTER_VALIDATE_BOOLEAN ),
				'show_name' => filter_var( $atts['show_name'], FILTER_VALIDATE_BOOLEAN ),
			)
		);
	}

	/**
	 * Get language switcher HTML
	 *
	 * @param array $args {
	 *     Optional. Display arguments.
	 *
	 *     @type bool $show_flag Whether to show the flag. Default true.
	 *     @type bool $show_name Whether to show the language name. Default true.
	 * }
	 * @return string Language switcher markup.
	 */
	public function get_language_switcher( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'show_flag' => true,
				'show_name' => true,
			)
		);

		$show_flag = ! empty( $args['show_flag'] );
		$show_name = ! empty( $args['show_name'] );

		// Always keep at least one visible element so links aren't empty.
		if ( ! $show_flag && ! $show_name ) {
			$show_name = true;
		}

		$languages    = $this->get_languages();
		$current_lang = $this->get_current_language();
		$on_page      = null !== $this->served_entry_id();
		$on_archive   = $this->is_language_archive();
		// On a search or a 404 the active link goes to the language home,
		// which is not this page, so it is marked current in the set only.
		$links_this_page = $on_page || $on_archive || ( is_front_page() && ! is_paged() );

		// The script that remembers the choice is needed only where there is
		// a switcher to choose from. In the body, WordPress prints it in the footer.
		if ( ! wp_script_is( 'multilify', 'registered' ) ) {
			wp_register_script( 'multilify', MULTILIFY_ASSETS_URL . 'js/multilify.js', array(), MULTILIFY_VERSION, true );
		}

		wp_enqueue_script( 'multilify' );
		wp_enqueue_style( 'multilify' );

		ob_start();
		?>
		<nav class="wp-multilang-switcher" aria-label="<?php esc_attr_e( 'Language switcher', 'multilify' ); ?>">
			<ul>
			<?php
			foreach ( $languages as $language ) :
				$lang_code  = $language['code'];
				$is_current = ( $lang_code === $current_lang );

				// Name is optional; fall back to the language code so the label is never blank.
				$lang_flag = isset( $language['flag'] ) ? trim( (string) $language['flag'] ) : '';
				$lang_name = isset( $language['name'] ) ? trim( (string) $language['name'] ) : '';
				if ( '' === $lang_name ) {
					$lang_name = $lang_code;
				}

				// A language saved without a flag shows its name, or a flags-only
				// switcher printed a link with nothing visible in it.
				$show_label = $show_name || '' === $lang_flag;

				// Build URL for this language; the default language has no prefix.
				$url = $this->get_served_language_url( $lang_code );
				?>
				<li>
					<a href="<?php echo esc_url( $url ); ?>"
						class="<?php echo $is_current ? 'lang-link active' : 'lang-link'; ?>"
						hreflang="<?php echo esc_attr( $lang_code ); ?>"
						lang="<?php echo esc_attr( $lang_code ); ?>"
						data-lang="<?php echo esc_attr( $lang_code ); ?>"
						<?php echo $is_current ? ' aria-current="' . ( $links_this_page ? 'page' : 'true' ) . '"' : ''; ?>>
						<?php if ( $show_flag && '' !== $lang_flag ) : ?>
							<span class="flag" aria-hidden="true"><?php echo esc_html( $lang_flag ); ?></span>
						<?php endif; ?>
						<?php if ( $show_label ) : ?>
							<span class="name"><?php echo esc_html( $lang_name ); ?></span>
						<?php else : ?>
							<span class="screen-reader-text"><?php echo esc_html( $lang_name ); ?></span>
						<?php endif; ?>
					</a>
				</li>
			<?php endforeach; ?>
			</ul>
		</nav>
		<?php
		return ob_get_clean();
	}

	/**
	 * Register the Language Switcher block.
	 *
	 * Block themes had only the shortcode. The editor script and style are
	 * registered here under fixed handles, which block.json names, because
	 * WordPress 5.8 refuses a file: script that has no generated .asset.php.
	 */
	public function register_switcher_block() {
		wp_register_script(
			'multilify-block-editor',
			MULTILIFY_ASSETS_URL . 'js/multilify-block.js',
			array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n', 'wp-server-side-render' ),
			MULTILIFY_VERSION,
			true
		);
		wp_set_script_translations( 'multilify-block-editor', 'multilify', MULTILIFY_PLUGIN_DIR . 'languages' );
		// The preview in the editor is styled like the front end.
		wp_register_style( 'multilify-block-editor', MULTILIFY_ASSETS_URL . 'css/multilify.css', array(), MULTILIFY_VERSION );

		register_block_type(
			MULTILIFY_PLUGIN_DIR . 'blocks/language-switcher',
			array(
				'render_callback' => array( $this, 'render_switcher_block' ),
			)
		);
	}

	/**
	 * Render the Language Switcher block.
	 *
	 * The switcher is the shortcode's own, which also enqueues the script that
	 * remembers the choice. The wrapper carries the classes and styles of the
	 * block's color, typography and spacing settings.
	 *
	 * @param array $attributes Block attributes, defaults already applied.
	 * @return string Block markup.
	 */
	public function render_switcher_block( $attributes ) {
		$switcher = $this->get_language_switcher(
			array(
				'show_flag' => ! empty( $attributes['showFlag'] ),
				'show_name' => ! empty( $attributes['showName'] ),
			)
		);

		return '<div ' . get_block_wrapper_attributes() . '>' . $switcher . '</div>';
	}

	/**
	 * Send a visitor at the site root to their language.
	 *
	 * Only the root redirects: a deep link or a prefixed address is always
	 * served as typed. A language picked from the switcher is kept in a cookie
	 * and wins over the browser's header, so a visitor who chose German lands
	 * on German again rather than on the default; one who chose the default
	 * language stays there. Logged-in users and crawlers are never redirected,
	 * so an editor can reach the root and a search engine indexes it.
	 *
	 * The setting on the Languages screen turns it off; an absent option means
	 * on, so a site that never saved it keeps the redirect it always had.
	 *
	 * While detection is active the root is also marked as not cacheable for
	 * every page cache that offers a way (the DONOTCACHEPAGE constant, which
	 * WP Super Cache, W3 Total Cache, Cache Enabler and LiteSpeed Cache read,
	 * and LiteSpeed's own no-cache action) and for proxies (Cache-Control).
	 * Without it the first visitor's answer at the root stood in for everyone.
	 */
	public function maybe_redirect_to_browser_language() {
		/**
		 * Filter whether browser language detection may redirect this request.
		 *
		 * @param bool $enabled Whether detection is active. Default: the setting on
		 *                      the Languages screen, which a new site starts with off
		 *                      and a site from before 1.11.0 with on.
		 */
		if ( ! apply_filters( 'multilify_enable_browser_detection', '0' !== get_option( 'multilify_browser_redirect', '1' ) ) || ! $this->is_redirectable_request() ) {
			return;
		}

		// Only the site root redirects; deep links are always honored as typed.
		if ( is_admin() || ! is_front_page() || is_paged() || is_feed() || is_robots() ) {
			return;
		}

		// A language-prefixed URL is already an explicit choice.
		$segments = $this->get_request_path_segments();
		$codes    = wp_list_pluck( $this->get_languages(), 'code' );

		if ( ! empty( $segments[0] ) && in_array( $segments[0], $codes, true ) ) {
			return;
		}

		// With a single language there is nowhere to send anyone, so the
		// answer is the same for every visitor and may be cached as one.
		if ( count( $codes ) < 2 ) {
			return;
		}

		// From here on the answer at the root depends on the visitor, so no
		// shared cache may keep one visitor's answer for the next. A crawler's
		// answer is one of them: cached without this, it stood in for everyone.
		header( 'Vary: Accept-Language, Cookie', false );

		// A page cache that keys on the address alone ignores Vary, and would
		// serve the first visitor's answer at the root to every later one.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		if ( has_action( 'litespeed_control_set_nocache' ) ) {
			do_action( 'litespeed_control_set_nocache', 'multilify: the site root answers by browser language' );
		}

		// A CDN or reverse proxy in front of the site honors Cache-Control and
		// not DONOTCACHEPAGE, and would keep a 302 or a 200 for the next visitor.
		nocache_headers();

		if ( is_user_logged_in() || $this->is_crawler() ) {
			return;
		}

		$chosen = isset( $_COOKIE['multilify_language'] ) ? sanitize_key( wp_unslash( $_COOKIE['multilify_language'] ) ) : '';
		$target = in_array( $chosen, $codes, true ) ? $chosen : '';

		// A cookie for a language that no longer exists is no choice at all.
		if ( '' === $target ) {
			$target = $this->get_browser_preferred_language();
		}

		if ( '' === $target || $target === $this->get_default_language() ) {
			return;
		}

		// The query string travels along, as in WordPress' own canonical
		// redirect: /?utm_source=x arrived at /de/ without its campaign.
		// wp_safe_redirect() sends a visitor to the dashboard when a filter names
		// a host WordPress does not allow, and one that names the root itself
		// would send them in circles. Both go to the plugin's own address.
		$home = $this->get_unfiltered_language_url( $target );
		$url  = wp_validate_redirect( $this->get_language_url( $target ), $home );
		$to   = wp_parse_url( $url );
		$root = wp_parse_url( home_url( '/' ) );

		// The root is the root with a query string behind it too, as a path
		// alone and under the other scheme. An address without a path of its
		// own is read from this request, which is the root's.
		if ( is_array( $to ) && isset( $root['host'], $root['path'] ) ) {
			$path = isset( $to['path'] ) ? $to['path'] : ( isset( $to['host'] ) ? '/' : $root['path'] );

			if ( ( ! isset( $to['host'] ) || 0 === strcasecmp( $to['host'], $root['host'] ) ) && untrailingslashit( $path ) === untrailingslashit( $root['path'] ) ) {
				$url = $home;
			}
		}

		wp_safe_redirect( $this->with_query_string( $url ), 302 );
		exit;
	}

	/**
	 * The language record keys that stand in for the site's own options.
	 *
	 * @return array Record key per option name.
	 */
	public function site_identity_keys() {
		return array(
			'blogname'        => 'site_title',
			'blogdescription' => 'tagline',
		);
	}

	/**
	 * Read the site title or tagline in the language of the request.
	 *
	 * Every place WordPress prints them (the document title, the Site Title and
	 * Site Tagline blocks, bloginfo() in a classic header, feeds, the oEmbed
	 * card) reads the option, so filtering the option covers them all. The
	 * admin, the Customizer and REST writes keep the stored value: a settings
	 * save that read the translation back would store it as the site's own.
	 *
	 * @param mixed  $value  The stored option value.
	 * @param string $option Option name, blogname or blogdescription.
	 * @return mixed The language's value when it has one, else the stored one.
	 */
	public function filter_site_identity( $value, $option = 'blogname' ) {
		if ( is_admin() || ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) ) {
			return $value;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST && ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return $value;
		}

		$keys = $this->site_identity_keys();
		$lang = $this->get_current_language();

		if ( ! isset( $keys[ $option ] ) || $lang === $this->get_default_language() ) {
			return $value;
		}

		foreach ( $this->get_languages() as $language ) {
			if ( $language['code'] === $lang && isset( $language[ $keys[ $option ] ] ) && '' !== trim( (string) $language[ $keys[ $option ] ] ) ) {
				return $language[ $keys[ $option ] ];
			}
		}

		return $value;
	}

	/**
	 * Describe the plugin's cookie on the privacy policy guide.
	 */
	public function add_privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$text = __( 'When a visitor picks a language from the language switcher, Multilify sets a cookie named multilify_language for one year. It holds only the code of the chosen language, such as de. Multilify sends no data anywhere.', 'multilify' );

		wp_add_privacy_policy_content( 'Multilify', wp_kses_post( wpautop( $text, false ) ) );
	}

	/**
	 * Add the plugin's checks to Site Health.
	 *
	 * @param array $tests Site Health tests by type.
	 * @return array Tests with the permalink check added.
	 */
	public function add_site_health_tests( $tests ) {
		$tests['direct']['multilify_permalinks'] = array(
			'label' => __( 'Language addresses', 'multilify' ),
			'test'  => array( $this, 'site_health_permalinks_test' ),
		);

		return $tests;
	}

	/**
	 * Check that the language addresses can work.
	 *
	 * Every language lives under its own prefix (/de/), which plain permalinks
	 * (?p=123) have no place for: the language addresses answer nothing and
	 * every visitor sees the default language.
	 *
	 * @return array Site Health test result.
	 */
	public function site_health_permalinks_test() {
		$result = array(
			'label'       => __( 'Language addresses are available', 'multilify' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Multilify', 'multilify' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Each language has its own address prefix, such as /de/, which your permalink settings support.', 'multilify' ) . '</p>',
			'actions'     => '',
			'test'        => 'multilify_permalinks',
		);

		if ( '' !== (string) get_option( 'permalink_structure' ) ) {
			return $result;
		}

		$result['label']          = __( 'Language addresses need pretty permalinks', 'multilify' );
		$result['status']         = 'critical';
		$result['badge']['color'] = 'red';
		$result['description']    = '<p>' . esc_html__( 'Your site uses plain permalinks, which have no place for a language prefix such as /de/. Visitors only ever see the default language until you choose another permalink structure.', 'multilify' ) . '</p>';
		$result['actions']        = sprintf(
			'<p><a href="%s">%s</a></p>',
			esc_url( admin_url( 'options-permalink.php' ) ),
			esc_html__( 'Choose a permalink structure', 'multilify' )
		);

		return $result;
	}

	/**
	 * Whether the request comes from a crawler or a link preview.
	 *
	 * Such clients send whatever Accept-Language they were built with, and a
	 * redirect would hide the root from them.
	 *
	 * @return bool
	 */
	private function is_crawler() {
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$is    = '' === $agent || (bool) preg_match( '/bot|crawl|spider|slurp|facebookexternalhit|embedly|preview|lighthouse|headless/i', $agent );

		/**
		 * Filter whether a request counts as a crawler, which browser language
		 * detection never redirects.
		 *
		 * @param bool   $is    Whether the user agent looks like a crawler.
		 * @param string $agent The request's user agent.
		 */
		return (bool) apply_filters( 'multilify_is_crawler', $is, $agent );
	}

	/**
	 * Send an address carrying the default language's code to the bare one.
	 *
	 * The default has no prefix, but links may carry one: somebody typed it,
	 * or it was printed while another language was the default.
	 */
	public function redirect_default_language_prefix() {
		global $wp_rewrite, $wp_query;

		$segments = $this->get_request_path_segments();

		if ( is_admin() || is_trackback() || empty( $segments[0] ) || $this->get_default_language() !== $segments[0] ) {
			return;
		}

		// What the site keeps at that address stays there. A 404 is not the only
		// sign that it keeps nothing: core answers a feed or a search of nothing
		// with an empty list, and without permalinks it serves the home.
		if ( get_option( 'permalink_structure' ) && ! is_404() && ( $wp_query->posts || get_queried_object() ) ) {
			return;
		}

		array_shift( $segments );

		// Under PATHINFO permalinks the bare address is reached through index.php/.
		$root   = $wp_rewrite instanceof WP_Rewrite ? $wp_rewrite->root : '';
		$path   = implode( '/', array_filter( $segments ) );
		$target = home_url( '' !== $path ? user_trailingslashit( '/' . $root . $path ) : '/' );

		// The query string travels along: /en/?s=harbour lost its search. A form
		// on a page from before the default changed posts here, and 308 is the
		// redirect that keeps what it sent.
		wp_safe_redirect( $this->with_query_string( $target ), $this->is_redirectable_request() ? 301 : 308 );
		exit;
	}

	/**
	 * Send an entry's own name to the address its language gave it.
	 *
	 * A translated slug in the default language renames the entry's public
	 * address while post_name stays as its internal one. That is the same shape
	 * as a WordPress rename, and WordPress answers a rename with a permanent
	 * redirect, so this does too. Without it the entry answered on two addresses
	 * at once, and inconsistently: the paged form already redirected, because
	 * core's canonical check only covers a request carrying a page number.
	 *
	 * Like core's own old-slug redirect this keeps the path and drops the query
	 * string.
	 *
	 * A prefixed language gets the same treatment. Its entry was reachable
	 * under the post's own name as well as under its translated slug, so
	 * /tr/the-harbour/ and /tr/liman/ both answered, and so did a nested path
	 * written with an untranslated parent. The posts page is a page with an
	 * address of its own too, so /tr/journal/ goes to /tr/gunluk/ and keeps
	 * its page number.
	 */
	public function redirect_to_translated_permalink() {
		// A trackback is a POST and must not be bounced. Everything else that
		// hangs off an entry, a feed, an embed, a page number, travels with it.
		if ( is_admin() || is_preview() || is_trackback() || ! $this->is_redirectable_request() || ! ( is_singular() || is_home() ) ) {
			return;
		}

		// On the blog home without a posts page this is no entry at all.
		$post = get_queried_object();

		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			return;
		}

		// Only a translated type has an address of its own per language.
		if ( ! in_array( $post->post_type, $this->get_translatable_post_types(), true ) ) {
			return;
		}

		// The front page's address is the language home, which
		// filter_front_page_canonical() keeps.
		if ( $post->ID === $this->front_page_id() ) {
			return;
		}

		// Compared with the request: a filtered address that never equals it
		// would redirect for ever.
		$lang      = $this->get_current_language();
		$canonical = $this->get_unfiltered_language_url( $lang, $post->ID );

		// An entry the default language left alone keeps WordPress' own
		// address, and WordPress' own canonical redirect.
		if ( $lang === $this->get_default_language() && $canonical === $this->core_permalink( $post ) ) {
			return;
		}

		// Compared as paths below the home, segment by segment, the way the
		// request is read.
		$home_path      = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		$canonical_path = trim( (string) wp_parse_url( $canonical, PHP_URL_PATH ), '/' );

		if ( '' !== $home_path && 0 === strpos( $canonical_path . '/', $home_path . '/' ) ) {
			$canonical_path = (string) substr( $canonical_path, strlen( $home_path ) + 1 );
		}

		$canonical_path = $this->path_below_root( explode( '/', $canonical_path ) );
		$requested      = $this->path_below_root( $this->get_request_path_segments() );
		$candidates     = array( $this->split_request_tail( $requested ) );

		// /entry/2/ is how WordPress addresses a paged entry. Here, unlike on
		// the request filter, the entry is already known, so a trailing number
		// can be read as pagination without having to rule out a page named 2.
		if ( preg_match( '#^(.+)/([0-9]+)$#', $requested, $matches ) ) {
			$candidates[] = array( $matches[1], $matches[2] );
		}

		$names = array_filter(
			array(
				$post->post_name,
				$this->entry_slug( $post, $lang ),
				$this->entry_slug( $post, $this->get_default_language() ),
			)
		);

		foreach ( $candidates as $candidate ) {
			$parts = explode( '/', $candidate[0] );

			// The split is the right one only when what is left names the entry.
			// An empty segment never names the entry, even when the entry has
			// no translated slug to compare it with.
			if ( '' === end( $parts ) || ! in_array( end( $parts ), $names, true ) ) {
				continue;
			}

			if ( $canonical_path === $candidate[0] ) {
				return;
			}

			$target = '' !== $candidate[1] ? user_trailingslashit( trailingslashit( $canonical ) . $candidate[1] ) : $canonical;

			wp_safe_redirect( $target, 301 );
			exit;
		}
	}

	/**
	 * Resolve the visitor's preferred language from the Accept-Language header.
	 *
	 * Quality values are honored, and a regional tag such as de-AT matches the
	 * de language when de is configured.
	 *
	 * @return string Matching language code, or an empty string when none matches.
	 */
	public function get_browser_preferred_language() {
		if ( empty( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ) {
			return '';
		}

		$header = sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) );
		$codes  = wp_list_pluck( $this->get_languages(), 'code' );
		$ranked = array();

		foreach ( explode( ',', $header ) as $chunk ) {
			$parts = explode( ';', trim( $chunk ) );
			$tag   = strtolower( trim( $parts[0] ) );

			if ( '' === $tag ) {
				continue;
			}

			$quality = 1.0;

			if ( isset( $parts[1] ) && 0 === strpos( trim( $parts[1] ), 'q=' ) ) {
				$quality = (float) substr( trim( $parts[1] ), 2 );
			}

			// q=0 means "not this language", not "this one last".
			if ( $quality <= 0 ) {
				continue;
			}

			$ranked[] = array(
				'tag'     => $tag,
				'quality' => $quality,
			);
		}

		usort(
			$ranked,
			function ( $a, $b ) {
				if ( $a['quality'] === $b['quality'] ) {
					return 0;
				}

				return ( $a['quality'] < $b['quality'] ) ? 1 : -1;
			}
		);

		foreach ( $ranked as $entry ) {
			if ( in_array( $entry['tag'], $codes, true ) ) {
				return $entry['tag'];
			}

			// de-AT should still match a configured de.
			$base = strtok( $entry['tag'], '-' );

			if ( $base && in_array( $base, $codes, true ) ) {
				return $base;
			}
		}

		return '';
	}

	/**
	 * Switch WordPress to the locale of the language being viewed.
	 *
	 * Themes, plugins and WordPress itself then print their own strings, the
	 * comment form, dates, the admin bar, in the language of the address. The
	 * locale used to be left alone unless something hooked multilify_locale,
	 * so a German page carried the site language's "Leave a Reply".
	 *
	 * switch_to_locale() rather than a locale filter: WordPress loaded its own
	 * translations before the request was parsed, and only a switch reloads them.
	 */
	public function switch_to_language_locale() {
		if ( is_admin() ) {
			return;
		}

		$lang = $this->get_current_language();

		if ( '' === $lang ) {
			return;
		}

		// The default language is not exempt: a site run from a Turkish admin
		// that publishes in English printed "Bir yanıt yazın" under lang="en".
		$site_locale = get_locale();

		/**
		 * Filter the WordPress locale used for a Multilify language.
		 *
		 * Defaults to an installed WordPress language matching the code (de
		 * becomes de_DE), and to the site locale when none is installed. Return
		 * $site_locale to keep a language on the site locale.
		 *
		 * @param string $locale      Locale for the language.
		 * @param string $lang        Active Multilify language code.
		 * @param string $site_locale Locale the site runs in.
		 */
		$own_locale = $this->installed_locale_for( $lang );
		$locale     = (string) apply_filters( 'multilify_locale', '' !== $own_locale ? $own_locale : $site_locale, $lang, $site_locale );

		// Whether WordPress runs in a pack chosen for this language, whose own
		// direction then holds for languages the code list does not know.
		$own_pack = '' !== $locale && $locale === $own_locale;

		if ( '' !== $locale && $locale !== $site_locale ) {
			$own_pack = switch_to_locale( $locale );
		}

		// Without the language's own pack WordPress runs in another locale and
		// takes that locale's direction, so an Arabic page loaded no right-to-left
		// stylesheet and carried no rtl body class. The style queue read the
		// direction at init, before the language was known.
		global $wp_locale;

		if ( $wp_locale instanceof WP_Locale ) {
			$wp_locale->text_direction  = $this->is_rtl_language( $lang ) || ( $own_pack && is_rtl() ) ? 'rtl' : 'ltr';
			wp_styles()->text_direction = $wp_locale->text_direction;
		}
	}

	/**
	 * Find the installed WordPress language a code stands for.
	 *
	 * @param string $lang Multilify language code.
	 * @return string Locale such as de_DE, or '' when none is installed.
	 */
	private function installed_locale_for( $lang ) {
		// The site's own locale comes first: with both packs installed, a site
		// in formal German (de_DE_formal) was printed in the informal one.
		$site_locale = get_locale();

		if ( $site_locale === $lang || 0 === strpos( $site_locale, $lang . '_' ) ) {
			return $site_locale;
		}

		// strtr, not strtoupper: the C library maps i to İ under a Turkish locale.
		$preferred = $lang . '_' . strtr( $lang, 'abcdefghijklmnopqrstuvwxyz', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ' );
		$installed = get_available_languages();

		if ( in_array( $preferred, $installed, true ) ) {
			return $preferred;
		}

		foreach ( $installed as $candidate ) {
			if ( $candidate === $lang || 0 === strpos( $candidate, $lang . '_' ) ) {
				return $candidate;
			}
		}

		// English needs no language pack: it is the locale WordPress is written in.
		return 'en' === $lang ? 'en_US' : '';
	}

	/**
	 * Whether a language is written from right to left.
	 *
	 * The direction belongs to the language, not to the locale WordPress runs
	 * in: Arabic added without its language pack falls back to the site locale,
	 * and is_rtl() then answers for that locale instead.
	 *
	 * @param string $lang_code Multilify language code.
	 * @return bool
	 */
	public function is_rtl_language( $lang_code ) {
		$rtl_codes = array( 'ar', 'arc', 'ary', 'azb', 'ckb', 'dv', 'fa', 'haz', 'he', 'nqo', 'ps', 'rhg', 'sd', 'skr', 'ug', 'ur', 'yi' );

		/**
		 * Filter whether a language is written from right to left.
		 *
		 * @param bool   $is_rtl    Whether the code is one of the known right-to-left languages.
		 * @param string $lang_code Multilify language code.
		 */
		return (bool) apply_filters( 'multilify_is_rtl', in_array( $lang_code, $rtl_codes, true ), $lang_code );
	}

	/**
	 * The entry being viewed that has a counterpart in every language.
	 *
	 * Only a single entry has counterparts. Off one, get_the_ID() is
	 * whichever post the loop holds, so the template tag on a blog index
	 * or an archive linked every language to that post.
	 * The first page of a static posts page is a page of its own in every
	 * language, and its switcher sent every language to its home.
	 *
	 * @return int|null Entry ID, or null on any other page.
	 */
	private function served_entry_id() {
		$on_posts_page = is_home() && ! is_front_page() && ! is_paged() && get_queried_object_id();

		return is_singular() || $on_posts_page ? get_queried_object_id() : null;
	}

	/**
	 * Build the address of the page being served in a given language.
	 *
	 * The switcher links these. Needs the main query, so call it from the wp
	 * action on; before that it is the language home.
	 *
	 * @since 1.11.0
	 *
	 * @param string $lang_code Language to build the address for.
	 * @return string Absolute URL, the language home for a page without a counterpart.
	 */
	public function get_served_language_url( $lang_code ) {
		// An archive has an address in every language, so each link leads to
		// the same archive rather than to the language's home.
		if ( $this->is_language_archive() ) {
			return $this->archive_language_url( $lang_code );
		}

		return $this->get_language_url( $lang_code, $this->served_entry_id() );
	}

	/**
	 * Build the front-end URL of the current entry in a given language.
	 *
	 * Used by both the switcher and the hreflang tags so the two can never
	 * disagree about where a translation lives.
	 *
	 * @param string   $lang_code Language to build the URL for.
	 * @param int|null $post_id   Post to link to, or null for the language home.
	 * @return string Absolute URL.
	 */
	public function get_language_url( $lang_code, $post_id = null ) {
		$post = $post_id ? get_post( $post_id ) : null;
		$own  = $this->get_unfiltered_language_url( $lang_code, $post_id );

		/**
		 * Filters the address of an entry, or of the home, in a language.
		 *
		 * Changes where one language points to another: the language switcher,
		 * the alternates, the sitemaps, the redirect of a first visitor and the
		 * canonical address of a view without a translation. An entry's own
		 * permalink, and its canonical address where it is translated, stay the
		 * plugin's, and a request is still matched, and an old or untranslated
		 * name redirected, by them, so an address returned here has to answer
		 * by itself. An archive's address in another language is not built
		 * here: multilify_archive_path changes its path.
		 *
		 * @since 1.11.0
		 *
		 * @param string $url       Address.
		 * @param string $lang_code Language code.
		 * @param int    $post_id   Entry, or 0 for the language home. A page set as
		 *                          the front page is also asked for by its own ID.
		 */
		$url = apply_filters( 'multilify_language_url', $own, $lang_code, $post instanceof WP_Post ? $post->ID : 0 );

		// A callback that returns nothing, or something that is no address,
		// printed an empty link and sent a first visitor to an empty page. So
		// did one of a scheme WordPress does not allow, which esc_url() empties.
		if ( $url === $own || ! is_string( $url ) || '' === trim( $url ) || '' === esc_url_raw( $url ) ) {
			return $own;
		}

		return $url;
	}

	/**
	 * Build the same address without the multilify_language_url filter.
	 *
	 * For code that compares it with the request or takes its path apart.
	 *
	 * @since 1.11.0
	 *
	 * @param string   $lang_code Language to build the URL for.
	 * @param int|null $post_id   Post to link to, or null for the language home.
	 * @return string Absolute URL.
	 */
	public function get_unfiltered_language_url( $lang_code, $post_id = null ) {
		$is_default = ( $lang_code === $this->get_default_language() );
		$home       = $is_default ? home_url( '/' ) : $this->prefixed_url( $lang_code );

		if ( ! $post_id ) {
			return $home;
		}

		$post = get_post( $post_id );

		// The front page is the language home, so the switcher and hreflang
		// point there rather than at the page's slug.
		if ( ! $post instanceof WP_Post || $post->ID === $this->front_page_id() ) {
			return $home;
		}

		// An attachment or a product has no address under a prefix, so the
		// switcher on one of those used to send every other language to a 404.
		if ( ! in_array( $post->post_type, $this->get_translatable_post_types(), true ) ) {
			return $is_default ? get_permalink( $post ) : $home;
		}

		// The default language builds on WordPress' own permalink, which
		// filter_permalink() would rewrite into the language being viewed.
		return $this->translated_permalink( $post, $lang_code, $is_default ? $this->core_permalink( $post ) : '' );
	}

	/**
	 * Add a page number or a query string to an address.
	 *
	 * A filtered address may lack the closing slash, or carry a query or a
	 * fragment of its own: /de/#start with ?utm_source=x behind it had no query
	 * at all, because everything after the # is the fragment.
	 *
	 * @since 1.11.0
	 *
	 * @param string $url  Address.
	 * @param string $tail Path, query or fragment to add.
	 * @return string Address with the path first, then both queries, then the tail's fragment or else its own.
	 */
	public function append_to_url( $url, $tail ) {
		if ( '' === $tail ) {
			return $url;
		}

		// A tail that opens with & goes on with a query, whether the address has one or not.
		if ( '&' === $tail[0] ) {
			$tail = '?' . substr( $tail, 1 );
		}

		list( $path, $query, $fragment )                = $this->split_address( $url );
		list( $tail_path, $tail_query, $tail_fragment ) = $this->split_address( $tail );

		if ( '' !== $tail_path ) {
			$path = untrailingslashit( $path ) . '/' . ltrim( $tail_path, '/' );
		}

		$query = implode( '&', array_filter( array( $query, $tail_query ), 'strlen' ) );

		return $path . ( '' !== $query ? '?' . $query : '' ) . ( '' !== $tail_fragment ? $tail_fragment : $fragment );
	}

	/**
	 * Take an address, or a tail of one, apart.
	 *
	 * @param string $address Address or tail.
	 * @return string[] Its path, its query without the ? and its fragment with the #, each empty when it has none.
	 */
	private function split_address( $address ) {
		$hash  = strcspn( $address, '#' );
		$front = substr( $address, 0, $hash );
		$mark  = strcspn( $front, '?' );

		return array( substr( $front, 0, $mark ), (string) substr( $front, $mark + 1 ), (string) substr( $address, $hash ) );
	}

	/**
	 * Output rel="alternate" hreflang tags for every configured language.
	 *
	 * Search engines read these from <head>; the hreflang attributes on the
	 * switcher links do not serve the same purpose.
	 */
	public function render_hreflang_tags() {
		if ( is_404() || is_search() ) {
			return;
		}

		$languages = $this->get_languages();

		if ( count( $languages ) < 2 ) {
			return;
		}

		$post_id = is_singular() ? get_queried_object_id() : null;

		// The first page of a static posts page is a page with translations of
		// its own, and the switcher already links them; the alternates follow.
		if ( ! $post_id && is_home() && ! is_front_page() && ! is_paged() ) {
			$post_id = (int) get_option( 'page_for_posts' ) ? (int) get_option( 'page_for_posts' ) : null;
		}

		// An archive has the same address under every prefix.
		$archive = ! $post_id && $this->is_language_archive();

		// Otherwise only an entry and the language homes have a counterpart in
		// every language. A second page of posts has none the plugin can
		// address, and declaring the homes as its alternates told search
		// engines that it was the home page in other languages.
		if ( ! $post_id && ! $archive && ( ! is_front_page() || is_paged() ) ) {
			return;
		}

		// An archive is translated in a language as far as the entries it lists
		// are, so an empty one has nothing to declare.
		$listed = $archive ? wp_list_pluck( (array) $GLOBALS['wp_query']->posts, 'ID' ) : array();

		if ( $archive && empty( $listed ) ) {
			return;
		}

		// A preview of a draft, scheduled or private entry declared addresses
		// that answer 404 to everyone but its editors.
		if ( $post_id && 'publish' !== get_post_status( $post_id ) ) {
			return;
		}

		$default = $this->get_default_language();

		foreach ( $languages as $language ) {
			// A language with no text of its own for this entry only falls
			// back to the default one, so it has no version to declare.
			if ( $post_id && $language['code'] !== $default && ! $this->has_translated_text( $post_id, $language['code'] ) ) {
				continue;
			}

			$code = $language['code'];

			if ( $archive && $code !== $default && ! array_filter(
				$listed,
				function ( $id ) use ( $code ) {
					return $this->has_translated_text( $id, $code );
				}
			) ) {
				continue;
			}

			printf(
				'<link rel="alternate" hreflang="%1$s" href="%2$s" />' . "\n",
				esc_attr( $code ),
				esc_url( $archive ? $this->archive_language_url( $code ) : $this->get_language_url( $code, $post_id ) )
			);
		}

		// x-default points at the default language for unmatched visitors.
		printf(
			'<link rel="alternate" hreflang="x-default" href="%s" />' . "\n",
			esc_url( $archive ? $this->archive_language_url( $default ) : $this->get_language_url( $default, $post_id ) )
		);
	}

	/**
	 * Whether an entry carries a title or content of its own in a language.
	 *
	 * A translated slug alone does not count: the page under it still shows
	 * the default language's text.
	 *
	 * @param int    $post_id Entry to check.
	 * @param string $code    Language code.
	 * @return bool
	 */
	public function has_translated_text( $post_id, $code ) {
		return '' !== $this->get_translation( $post_id, 'title', $code ) || '' !== $this->get_translation( $post_id, 'content', $code );
	}

	/**
	 * Point an untranslated view's canonical at the default language.
	 *
	 * /de/entry/ of an entry with no German text serves the default text under
	 * a second address. It used to name itself as canonical, which offered
	 * search engines the same text under every prefix.
	 *
	 * @param string  $canonical_url Canonical URL WordPress built.
	 * @param WP_Post $post          Entry the URL belongs to.
	 * @return string Canonical URL.
	 */
	public function filter_canonical_url( $canonical_url, $post ) {
		if ( is_admin() || ! $post instanceof WP_Post ) {
			return $canonical_url;
		}

		$lang    = $this->get_current_language();
		$default = $this->get_default_language();

		if ( $lang === $default || $this->has_translated_text( $post->ID, $lang ) ) {
			return $canonical_url;
		}

		$default_url = $this->get_language_url( $default, $post->ID );
		$address     = get_permalink( $post );

		// WordPress appended the part or comment page being viewed to the
		// entry's address. Dropping it pointed /de/entry/2/ at the first part.
		if ( is_string( $address ) && 0 === strpos( $canonical_url, $address ) ) {
			return $this->append_to_url( $default_url, substr( $canonical_url, strlen( $address ) ) );
		}

		return $default_url;
	}

	/**
	 * Resolve a translated address for the oEmbed endpoint.
	 *
	 * Core maps an embed URL to a post with url_to_postid(), which only knows
	 * WordPress' own addresses, so a translated entry advertised an oEmbed link
	 * that answered "invalid URL".
	 *
	 * WordPress also runs this filter for every address a page embeds, so the
	 * language is only taken from the address inside the oEmbed endpoint. A
	 * page embedding a video rendered everything after it in the default
	 * language.
	 *
	 * @param int    $post_id Post ID core found, 0 when none.
	 * @param string $url     URL being embedded.
	 * @return int Post ID.
	 */
	public function resolve_oembed_post_id( $post_id, $url ) {
		$host      = str_replace( 'www.', '', (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path      = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		$home_path = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );

		// Like url_to_postid(): an address on another site is never an entry here.
		if ( '' !== $host && str_replace( 'www.', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) !== $host ) {
			return $post_id;
		}

		if ( '' !== $home_path && 0 === strpos( $path . '/', $home_path . '/' ) ) {
			$path = trim( substr( $path, strlen( $home_path ) ), '/' );
		}

		$segments = array_values( array_filter( array_map( 'sanitize_title', explode( '/', $path ) ) ) );
		$codes    = wp_list_pluck( $this->get_languages(), 'code' );
		$lang     = ( $segments && in_array( $segments[0], $codes, true ) ) ? array_shift( $segments ) : $this->get_default_language();

		// The endpoint's own address carries no prefix, so the language has to
		// come from the address being embedded, or the response named the
		// entry in the default language and framed the default address. Set
		// before core's own match is accepted: WordPress finds an entry with
		// no slug in that language by itself. Only on the oEmbed route: a posts
		// collection whose content embedded a /tr/ address printed every later
		// item in Turkish.
		$route = isset( $GLOBALS['wp'] ) && $GLOBALS['wp'] instanceof WP && isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? untrailingslashit( (string) $GLOBALS['wp']->query_vars['rest_route'] ) : '';

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST && '/oembed/1.0/embed' === $route ) {
			$this->current_language = $lang;
		}

		if ( $post_id ) {
			return $post_id;
		}

		// A language home is the static front page, which /{lang}/ advertised
		// in its discovery link while the endpoint answered 404 for it.
		if ( ! $segments ) {
			return $this->front_page_id();
		}

		list( $head ) = $this->split_request_tail( implode( '/', $segments ) );
		$resolved     = $this->resolve_translated_path( $lang, $head );

		if ( $resolved['entry'] ) {
			return (int) $resolved['entry']->ID;
		}

		// An entry with no slug in that language answers under its own path.
		$found = url_to_postid( home_url( '/' . $resolved['path'] . '/' ) );

		return $found ? $found : $post_id;
	}

	/**
	 * List the translated addresses in WordPress' sitemaps.
	 *
	 * Core's providers list each entry once, at its default address, so a
	 * translation could only be found through the hreflang tags and the
	 * switcher.
	 *
	 * An SEO plugin that took core's sitemap server off init owns the
	 * sitemaps. Registering a provider builds that server again, which brought
	 * back a second sitemap index, the users sitemap and a second Sitemap line
	 * in robots.txt, so nothing is registered then.
	 */
	public function register_sitemap_provider() {
		if ( ! function_exists( 'wp_register_sitemap_provider' ) || count( $this->get_languages() ) < 2 || false === has_action( 'init', 'wp_sitemaps_get_server' ) ) {
			return;
		}

		require_once MULTILIFY_INCLUDES_DIR . 'class-multilify-sitemaps.php';

		wp_register_sitemap_provider( 'multilify', new Multilify_Sitemaps( $this ) );
	}

	/**
	 * Set the document language on <html> to the language being viewed.
	 *
	 * @param string $output Attribute string built by WordPress.
	 * @param string $doctype Document type the attributes are for.
	 * @return string Attribute string carrying the active language.
	 */
	public function filter_language_attributes( $output, $doctype = 'html' ) {
		if ( is_admin() ) {
			return $output;
		}

		$lang = $this->get_current_language();

		if ( '' === $lang ) {
			return $output;
		}

		$attributes = array( 'lang="' . esc_attr( $lang ) . '"' );

		if ( 'xhtml' === $doctype ) {
			$attributes[] = 'xml:lang="' . esc_attr( $lang ) . '"';
		}

		// From the language as well: Arabic added without its language pack runs
		// in the site locale and was laid out left to right. is_rtl() carries
		// the direction switch_to_language_locale() settled, own pack included.
		if ( $this->is_rtl_language( $lang ) || is_rtl() ) {
			array_unshift( $attributes, 'dir="rtl"' );
		}

		return implode( ' ', $attributes );
	}

	/**
	 * Send a Content-Language header matching the language being served.
	 *
	 * @param array $headers Headers WordPress is about to send.
	 * @return array Headers including Content-Language.
	 */
	public function filter_content_language_header( $headers ) {
		if ( is_admin() ) {
			return $headers;
		}

		$lang = $this->get_current_language();

		if ( '' !== $lang ) {
			$headers['Content-Language'] = $lang;
		}

		return $headers;
	}

	/**
	 * Translate the title wp_title() and single_post_title() print.
	 *
	 * Both wp_title() and wp_get_document_title() build an entry's part of the
	 * <title> from single_post_title, and leave the site name on the front
	 * page, so this is the only place the document title is translated. A
	 * second substitution in document_title_parts read the stored text past
	 * multilify_translated_title and put the page title in place of the site
	 * name on a translated static front page.
	 *
	 * @param string       $title Title of the entry being viewed.
	 * @param WP_Post|null $post  Entry being viewed.
	 * @return string Translated title when there is one.
	 */
	public function filter_single_post_title( $title, $post = null ) {
		if ( is_admin() || ! $post instanceof WP_Post ) {
			return $title;
		}

		$translated_title = $this->translated_title( $post->ID, $title );

		return '' !== $translated_title ? $translated_title : $title;
	}

	/**
	 * Point a search form on a language page at that language's home.
	 *
	 * Forms post to the bare home URL, so a search from /tr/ ran in the
	 * default language and never reached the translated matches.
	 *
	 * @param string $form Search form markup.
	 * @return string Markup with the language home as its action.
	 */
	public function filter_search_form_action( $form ) {
		$lang = $this->get_current_language();

		if ( is_admin() || '' === $lang || $lang === $this->get_default_language() || ! is_string( $form ) ) {
			return $form;
		}

		$home   = esc_url( home_url( '/' ) );
		$target = esc_url( $this->get_language_url( $lang ) );

		// Both the classic form and the search block print the home URL this way.
		return str_replace(
			array( 'action="' . $home . '"', "action='" . $home . "'" ),
			array( 'action="' . $target . '"', "action='" . $target . "'" ),
			$form
		);
	}

	/**
	 * Search the language being viewed as well as the post itself.
	 *
	 * Core searches post_title and post_content, so /tr/?s=liman found nothing
	 * while an entry's Turkish title read "Ekimde liman". Entries whose title
	 * or content in this language holds every search term are added to the
	 * matches, unless that text also holds an excluded term (-word).
	 *
	 * @param string   $search Search SQL WordPress built.
	 * @param WP_Query $query  Query being run.
	 * @return string Search SQL that also matches translations.
	 */
	public function filter_search( $search, $query ) {
		global $wpdb;

		if ( '' === $search || is_admin() || ! $query instanceof WP_Query || ! $query->is_main_query() || ! $query->is_search() ) {
			return $search;
		}

		$wanted   = array();
		$excluded = array();

		foreach ( (array) $query->get( 'search_terms' ) as $term ) {
			if ( ! is_string( $term ) || '' === $term ) {
				continue;
			}

			if ( '-' === $term[0] ) {
				if ( '' !== substr( $term, 1 ) ) {
					$excluded[] = substr( $term, 1 );
				}
			} else {
				$wanted[] = $term;
			}
		}

		if ( ! $wanted ) {
			return $search;
		}

		// Core wraps its clause as " AND ( ... ) ", so the translated match goes
		// in first and an OR inside the parentheses keeps every other condition
		// intact.
		$opening = strpos( $search, ' AND (' );

		if ( false === $opening ) {
			return $search;
		}

		$lang    = $this->get_current_language();
		$clauses = array();

		// Every word has to be in the translation. The match stays in SQL: a
		// list of IDs had to be capped, and the cap dropped the newest matches.
		foreach ( $wanted as $term ) {
			$clauses[] = "{$wpdb->posts}.ID IN (" . $this->entries_with_text( $lang, $term ) . ')';
		}

		// Core's -word only reads the post's own text, so a translation that
		// carries the excluded word has to be taken out here.
		foreach ( $excluded as $term ) {
			$clauses[] = "{$wpdb->posts}.ID NOT IN (" . $this->entries_with_text( $lang, $term ) . ')';
		}

		return substr_replace( $search, ' AND ((' . implode( ' AND ', $clauses ) . ') OR ', $opening, strlen( ' AND (' ) );
	}

	/**
	 * SQL selecting the entries whose title or content in a language holds a word.
	 *
	 * It is returned as a prepared subquery for the search clause rather than
	 * run here, so a search matching thousands of entries never builds a list
	 * of their IDs.
	 *
	 * @param string $lang Language to search.
	 * @param string $term Word to look for.
	 * @return string Prepared SELECT of post IDs.
	 */
	private function entries_with_text( $lang, $term ) {
		global $wpdb;

		return $wpdb->prepare(
			"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ( %s, %s ) AND meta_value LIKE %s",
			'_multilang_title_' . $lang,
			'_multilang_content_' . $lang,
			'%' . $wpdb->esc_like( $term ) . '%'
		);
	}

	/**
	 * Load post meta with the entries of a core posts sitemap.
	 *
	 * Core builds that list without post meta, and every address in it reads
	 * the entry's translated slug, so a sitemap of 2000 entries ran 2000 meta
	 * queries.
	 *
	 * @param array  $args      WP_Query arguments of the sitemap.
	 * @param string $post_type Post type the sitemap lists.
	 * @return array Arguments that load the meta of a translated type.
	 */
	public function filter_sitemap_posts_query_args( $args, $post_type ) {
		if ( in_array( $post_type, $this->get_translatable_post_types(), true ) ) {
			$args['update_post_meta_cache'] = true;
		}

		return $args;
	}

	/**
	 * Load the meta of listed pages at once.
	 *
	 * WordPress loads the pages of get_pages() without their meta, so every
	 * link in a page list or the Page List block ran a query for its
	 * translated slug.
	 *
	 * @param array $pages Pages get_pages() found.
	 * @return array The same pages.
	 */
	public function filter_pages( $pages ) {
		if ( ! is_admin() && is_array( $pages ) && $pages ) {
			update_postmeta_cache( wp_list_pluck( $pages, 'ID' ) );
		}

		return $pages;
	}

	/**
	 * Title the pages of the Page List block in the language being viewed.
	 *
	 * The block prints post_title itself, without the_title, so it listed
	 * the default titles under a prefix. This runs only while the block
	 * renders, so other readers of get_pages() keep the stored titles and
	 * cannot save a translation over them. The pages are copied before
	 * their titles change, so the cached posts keep their own.
	 *
	 * @param array $pages Pages get_pages() found.
	 * @return array The same pages, titled in the language being viewed.
	 */
	public function translate_page_titles( $pages ) {
		if ( is_admin() || ! is_array( $pages ) || ! $pages ) {
			return $pages;
		}

		$lang = $this->get_current_language();

		if ( '' === $lang || $lang === $this->get_default_language() ) {
			return $pages;
		}

		foreach ( $pages as $index => $page ) {
			$title = $this->get_translation( $page->ID, 'title', $lang );

			if ( '' !== $title ) {
				$pages[ $index ]             = clone $page;
				$pages[ $index ]->post_title = $title;
			}
		}

		return $pages;
	}

	/**
	 * Wrap the Page List block's renderer so its pages carry translated titles.
	 *
	 * The block reads get_pages() inside its own renderer, and as part of a
	 * Navigation block it renders without the pre_render_block filter, so the
	 * renderer itself is the one place that marks the block's own call.
	 *
	 * @param array  $args       Arguments the block type registers with.
	 * @param string $block_type Name of the block type.
	 * @return array The arguments, with the Page List renderer wrapped.
	 */
	public function filter_page_list_block_args( $args, $block_type ) {
		if ( 'core/page-list' !== $block_type || empty( $args['render_callback'] ) || ! is_callable( $args['render_callback'] ) ) {
			return $args;
		}

		$render                  = $args['render_callback'];
		$args['render_callback'] = function ( $attributes, $content, $block ) use ( $render ) {
			add_filter( 'get_pages', array( $this, 'translate_page_titles' ), 11 );

			try {
				return call_user_func( $render, $attributes, $content, $block );
			} finally {
				remove_filter( 'get_pages', array( $this, 'translate_page_titles' ), 11 );
			}
		};

		return $args;
	}

	/**
	 * Point a Navigation Link or Submenu that names an entry at its translation.
	 *
	 * Both blocks print the label and the address stored when the item was
	 * added, which are the default language's, so a Turkish page linked its
	 * menu to the English pages. A link to a category or tag goes to its
	 * prefixed archive with the term's translated name. A label someone typed
	 * differs from the entry's own title or term name and is kept.
	 *
	 * @param string $block_content Markup the block rendered.
	 * @param array  $block         Parsed block, with its attributes.
	 * @return string Markup linking to the entry in the language being viewed.
	 */
	public function filter_navigation_link_block( $block_content, $block ) {
		$lang  = $this->get_current_language();
		$attrs = isset( $block['attrs'] ) ? (array) $block['attrs'] : array();

		if ( is_admin() || ! is_string( $block_content ) || '' === $lang || $lang === $this->get_default_language() || empty( $attrs['id'] ) ) {
			return $block_content;
		}

		$kind = isset( $attrs['kind'] ) ? $attrs['kind'] : '';

		if ( 'taxonomy' === $kind ) {
			// The raw term: get_term() would already hold the translated name.
			$term = WP_Term::get_instance( (int) $attrs['id'] );
			$url  = $term instanceof WP_Term ? get_term_link( $term ) : '';

			if ( ! is_string( $url ) || '' === $url ) {
				return $block_content;
			}

			$title    = trim( (string) get_term_meta( $term->term_id, '_multilang_name_' . $lang, true ) );
			$original = $term->name;
		} else {
			if ( '' !== $kind && 'post-type' !== $kind ) {
				return $block_content;
			}

			$post = get_post( (int) $attrs['id'] );

			if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, $this->get_translatable_post_types(), true ) ) {
				return $block_content;
			}

			// A link saved without a kind names its target by type alone, and the
			// id of a category link is a term ID, so a Turkish page sent its
			// Uncategorized link to the post that shared that number.
			if ( '' === $kind && ( ! isset( $attrs['type'] ) || $post->post_type !== $attrs['type'] ) ) {
				return $block_content;
			}

			$url      = $this->get_language_url( $lang, $post->ID );
			$title    = $this->get_translation( $post->ID, 'title', $lang );
			$original = $post->post_title;
		}

		// The item's own link and label come before its submenu, which holds
		// the links of other items.
		$cut  = strpos( $block_content, '<ul' );
		$head = false === $cut ? $block_content : substr( $block_content, 0, $cut );
		$rest = false === $cut ? '' : substr( $block_content, $cut );
		$href = 'href="' . esc_url( $this->carry_link_target( $url, isset( $attrs['url'] ) ? $attrs['url'] : '' ) ) . '"';
		$head = preg_replace_callback(
			'/href="[^"]*"/',
			function () use ( $href ) {
				return $href;
			},
			$head,
			1
		);

		// The block stores its label as HTML and the entry its title raw, so
		// a page called Terms & Conditions kept its English label until both
		// were compared decoded.
		if ( '' === $title || ! isset( $attrs['label'] ) || wp_specialchars_decode( $attrs['label'], ENT_QUOTES ) !== wp_specialchars_decode( $original, ENT_QUOTES ) ) {
			return $head . $rest;
		}

		$label = wp_kses_post( $attrs['label'] );
		$at    = strpos( $head, '>' . $label . '<' );

		if ( false !== $at ) {
			$head = substr_replace( $head, '>' . wp_kses_post( $title ) . '<', $at, strlen( $label ) + 2 );
		}

		// A submenu toggle names itself after the label, and a screen reader
		// read the English title next to the Turkish one.
		$head = preg_replace_callback(
			'/aria-label="[^"]*"/',
			function ( $attribute ) use ( $label, $title ) {
				return str_replace( esc_attr( wp_strip_all_tags( $label ) ), esc_attr( wp_strip_all_tags( wp_kses_post( $title ) ) ), $attribute[0] );
			},
			$head
		);

		return $head . $rest;
	}

	/**
	 * Keep the query string and fragment of a navigation item's stored address.
	 *
	 * The translated address replaces the stored one, which dropped a link
	 * to /contact/#form down to the top of the Turkish page. WordPress query
	 * variables (?page_id=114 saved under plain permalinks) name the entry
	 * the translated address already names, so they are not carried.
	 *
	 * @param string $url    Address of the entry in the language being viewed.
	 * @param string $stored Address the block stored.
	 * @return string The address with the stored query and fragment.
	 */
	private function carry_link_target( $url, $stored ) {
		global $wp;

		$query    = (string) wp_parse_url( $stored, PHP_URL_QUERY );
		$fragment = (string) wp_parse_url( $stored, PHP_URL_FRAGMENT );

		if ( '' !== $query ) {
			wp_parse_str( $query, $args );
			$routing = isset( $wp->public_query_vars ) ? array_flip( $wp->public_query_vars ) : array();
			$url     = add_query_arg( urlencode_deep( array_diff_key( $args, $routing ) ), $url );
		}

		return '' === $fragment ? $url : $url . '#' . $fragment;
	}

	/**
	 * Send the Home Link, Site Title and Site Logo blocks to the language home.
	 *
	 * They link to the bare home, so a visitor reading Turkish who clicked the
	 * site title landed on the default language.
	 *
	 * @param string $block_content Markup the block rendered.
	 * @return string Markup linking to the home of the language being viewed.
	 */
	public function filter_home_link_block( $block_content ) {
		$lang = $this->get_current_language();

		if ( is_admin() || ! is_string( $block_content ) || '' === $lang || $lang === $this->get_default_language() ) {
			return $block_content;
		}

		// The blocks print home_url() with or without the trailing slash.
		return str_replace(
			array( 'href="' . esc_url( home_url() ) . '"', 'href="' . esc_url( home_url( '/' ) ) . '"' ),
			'href="' . esc_url( $this->get_language_url( $lang ) ) . '"',
			$block_content
		);
	}

	/**
	 * An entry's title in the language being viewed, after the public filter.
	 *
	 * The heading, the <title> and every other title read it here, so a
	 * multilify_translated_title callback reaches all of them.
	 *
	 * @param int    $post_id Entry.
	 * @param string $title   Title WordPress would show.
	 * @return string Translated title, or an empty string when there is none.
	 */
	private function translated_title( $post_id, $title ) {
		$lang = $this->get_current_language();

		/**
		 * Filter the translated post title before it is displayed.
		 *
		 * A value that is empty or only whitespace shows the original title.
		 *
		 * @param string $translated_title Stored translation, empty when untranslated.
		 * @param string $title            Original post title.
		 * @param int    $post_id          Post being displayed.
		 * @param string $lang             Active language code.
		 */
		$translated_title = apply_filters( 'multilify_translated_title', $this->get_translation( $post_id, 'title', $lang ), $title, $post_id, $lang );

		return is_string( $translated_title ) && '' !== trim( $translated_title ) ? $translated_title : '';
	}

	/**
	 * An entry's content in the language being viewed, after the public filter.
	 *
	 * @param WP_Post $post Entry.
	 * @return string Translated content, or an empty string when there is none.
	 */
	private function translated_content( $post ) {
		$lang = $this->get_current_language();

		/**
		 * Filter the translated post content before it is displayed.
		 *
		 * Applied to the whole translation, before it is split into pages. A
		 * value that is empty or only whitespace shows the original content.
		 *
		 * @param string $translated_content Stored translation, empty when untranslated.
		 * @param string $content            Original post content.
		 * @param int    $post_id            Post being displayed.
		 * @param string $lang               Active language code.
		 */
		$translated_content = apply_filters( 'multilify_translated_content', $this->get_translation( $post->ID, 'content', $lang ), $post->post_content, $post->ID, $lang );

		return is_string( $translated_content ) && '' !== trim( $translated_content ) ? $translated_content : '';
	}

	/**
	 * Hand WordPress the translation where it splits an entry into pages.
	 *
	 * Everything that reads an entry's text goes through these pages: the
	 * <!--more--> teaser, the parts of a paged entry and their links, excerpts
	 * and feeds. The translation used to replace the finished text instead, so
	 * a listing printed the full translated text and every part of a paged
	 * entry repeated all of it. A protected entry still shows its password
	 * form, because get_the_content() checks the password before the pages.
	 *
	 * WordPress decides which /2/, /3/ addresses exist from the entry's own
	 * content, so a translation never gets more parts than the original has.
	 *
	 * @param string[] $pages Parts of the entry's own content.
	 * @param WP_Post  $post  Entry being set up.
	 * @return string[] Parts of the translation, or the original parts.
	 */
	public function filter_content_pagination( $pages, $post ) {
		if ( is_admin() || ! $post instanceof WP_Post ) {
			return $pages;
		}

		$content = $this->translated_content( $post );

		if ( '' === $content ) {
			return $pages;
		}

		// Split the way WP_Query::generate_postdata() splits the original.
		$content = str_replace(
			array( "\n<!--nextpage-->\n", "\n<!--nextpage-->", "<!--nextpage-->\n", '<!-- wp:nextpage -->', '<!-- /wp:nextpage -->' ),
			array( '<!--nextpage-->', '<!--nextpage-->', '<!--nextpage-->', '', '' ),
			$content
		);

		if ( 0 === strpos( $content, '<!--nextpage-->' ) ) {
			$content = substr( $content, strlen( '<!--nextpage-->' ) );
		}

		// A part past the original's last one linked to an address that
		// redirected back to page 1, so the surplus stays on the last page.
		$parts = explode( '<!--nextpage-->', $content, max( 1, count( $pages ) ) );
		$last  = count( $parts ) - 1;

		$parts[ $last ] = str_replace( '<!--nextpage-->', "\n\n", $parts[ $last ] );

		return $parts;
	}

	/**
	 * Point the feed links of a language page at that language's feeds.
	 *
	 * The feed discovery links in the head of /tr/ pages named /feed/, the
	 * default language's feed, while /tr/feed/ carries the Turkish items.
	 *
	 * Archive links take the same path: a category, tag, author or date link
	 * on a /tr/ page led to the default language's archive. A feed link built
	 * on a term link already carries the prefix and is left as it is.
	 *
	 * @param string $output Feed or archive address WordPress built.
	 * @return string The address under the language prefix.
	 */
	public function filter_feed_link( $output ) {
		global $wp_rewrite;

		$lang = $this->get_current_language();
		// Under PATHINFO permalinks the prefix goes after index.php/.
		$home = home_url( '/' . ( $wp_rewrite instanceof WP_Rewrite ? $wp_rewrite->root : '' ) );

		// Plain permalinks have no /{lang}/ addresses to point at.
		if ( is_admin() || '' === $lang || $lang === $this->get_default_language() || '' === (string) get_option( 'permalink_structure' ) ) {
			return $output;
		}

		// The blog's archive link is the bare home, without its slash.
		if ( untrailingslashit( $home ) === $output ) {
			$output = $home;
		}

		if ( 0 !== strpos( $output, $home ) || 0 === strpos( $output, $home . $lang . '/' ) ) {
			return $output;
		}

		return $home . $lang . '/' . substr( $output, strlen( $home ) );
	}

	/**
	 * Carry the language of the page into its comment form.
	 *
	 * The comment is posted to wp-comments-post.php, an address with no
	 * language, so the visitor was sent back to the entry's default-language
	 * address after commenting.
	 */
	public function render_comment_language_field() {
		$lang = $this->get_current_language();

		if ( is_admin() || '' === $lang || $lang === $this->get_default_language() ) {
			return;
		}

		printf( '<input type="hidden" name="multilify_lang" value="%s" />' . "\n", esc_attr( $lang ) );
	}

	/**
	 * Send a visitor back to the language they commented in.
	 *
	 * Core redirects to get_comment_link(), the default-language address. Only
	 * the address is swapped, so the comment page, the anchor and the
	 * moderation arguments WordPress added stay as they are.
	 *
	 * @param string     $location Address WordPress redirects to.
	 * @param WP_Comment $comment  Comment just posted.
	 * @return string Address in the language of the form.
	 */
	public function filter_comment_post_redirect( $location, $comment ) {
		$lang  = isset( $_POST['multilify_lang'] ) ? sanitize_key( wp_unslash( $_POST['multilify_lang'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- A visitor's comment form carries no nonce; the value is only compared with the configured codes.
		$codes = wp_list_pluck( $this->get_languages(), 'code' );

		if ( ! $comment instanceof WP_Comment || $lang === $this->get_default_language() || ! in_array( $lang, $codes, true ) ) {
			return $location;
		}

		// The default-language address get_comment_link() started from. A
		// redirect_to the form carried, or another target, is left alone.
		$address = get_permalink( $comment->comment_post_ID );

		if ( ! is_string( $address ) || 0 !== strpos( $location, $address ) ) {
			return $location;
		}

		$previous               = $this->current_language;
		$this->current_language = $lang;
		$translated             = get_permalink( $comment->comment_post_ID );
		$this->current_language = $previous;

		return is_string( $translated ) ? $translated . substr( $location, strlen( $address ) ) : $location;
	}
}
