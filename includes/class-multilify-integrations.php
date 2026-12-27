<?php
/**
 * Bridges to SEO plugins.
 *
 * @package Multilify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Feeds the language being viewed into the SEO plugins that build their own
 * title, description, canonical, breadcrumbs and sitemap.
 *
 * Those plugins read the stored post fields and the default home, so on a
 * translated page they printed the default language's title and description,
 * named the language home or an untranslated entry as its own canonical, and
 * started every breadcrumb at the default home. Each bridge is registered only
 * when the other plugin's own function or class exists, and every callback
 * returns its input untouched on a default-language page.
 */
class Multilify_Integrations {

	/**
	 * Plugin instance the languages, texts and addresses come from.
	 *
	 * @var Multilify
	 */
	private $plugin;

	/**
	 * Sitemap provider shared by the bridges that list translated addresses.
	 *
	 * @var Multilify_Sitemaps|null
	 */
	private $provider = null;

	/**
	 * Variable names SEOPress is about to fill, in the order of its values.
	 *
	 * @var array
	 */
	private $seopress_vars = array();

	/**
	 * Constructor.
	 *
	 * @param Multilify $plugin Plugin instance.
	 */
	public function __construct( Multilify $plugin ) {
		$this->plugin = $plugin;

		// Plugins load alphabetically, so the other plugin's functions exist only once all are in.
		if ( did_action( 'plugins_loaded' ) ) {
			$this->register();

			return;
		}

		add_action( 'plugins_loaded', array( $this, 'register' ), 20 );
	}

	/**
	 * Register the bridge of every SEO plugin that is active.
	 */
	public function register() {
		if ( function_exists( 'wpseo_init' ) ) {
			$this->register_yoast();
		}

		if ( function_exists( 'rank_math' ) ) {
			$this->register_rank_math();
		}

		if ( function_exists( 'seopress_get_toggle_option' ) ) {
			$this->register_seopress();
		}

		if ( function_exists( 'aioseo' ) ) {
			$this->register_aioseo();
		}

		if ( class_exists( 'SlimSEO\Container' ) ) {
			$this->register_slim_seo();
		}

		if ( function_exists( 'tsf' ) ) {
			$this->register_seo_framework();
		}
	}

	/**
	 * The language being viewed, or an empty string on the default language.
	 *
	 * @return string Language code.
	 */
	private function language() {
		$lang = $this->plugin->get_current_language();

		return $lang === $this->plugin->get_default_language() ? '' : $lang;
	}

	/**
	 * The sitemap provider that lists the translated addresses.
	 *
	 * Built here instead of read from core's registry, because the registry
	 * only exists while core's sitemaps run, and an SEO plugin that replaced
	 * them is exactly where these addresses are missing.
	 *
	 * @return Multilify_Sitemaps
	 */
	private function provider() {
		if ( null === $this->provider ) {
			require_once MULTILIFY_INCLUDES_DIR . 'class-multilify-sitemaps.php';

			$this->provider = new Multilify_Sitemaps( $this->plugin );
		}

		return $this->provider;
	}

	/**
	 * Point an address the SEO plugin built at the language being viewed.
	 *
	 * The plugins name the default home on every home page and the prefixed
	 * address on an entry nobody translated, which undid Multilify's rule that
	 * an untranslated view is canonical to the default address. A home moves to
	 * the language home, a page of it with it. An entry goes through the same
	 * rule as the core canonical. Anything else, a canonical typed by hand
	 * included, stays.
	 *
	 * @param string $url Address as the plugin built it.
	 * @return string Address.
	 */
	public function fix_url( $url ) {
		$lang = $this->language();

		if ( '' === $lang || ! is_string( $url ) || '' === $url ) {
			return $url;
		}

		$post = is_singular() ? get_queried_object() : null;
		$home = untrailingslashit( home_url() );

		if ( is_front_page() && 0 === strpos( $url, $home ) ) {
			$tail = ltrim( substr( $url, strlen( $home ) ), '/' );

			if ( '' === $tail || 1 === preg_match( '#^page/\d+/?$#', $tail ) ) {
				// A static front page nobody translated is the default home, as for
				// any entry, and that is an address a filter may move. It is asked
				// for as the entry it is, as the core canonical asks for it. A home
				// that has its own text keeps the plugin's address, as an entry does.
				$moved = ( $post instanceof WP_Post && ! $this->plugin->has_translated_text( $post->ID, $lang ) )
					? $this->plugin->get_language_url( $this->plugin->get_default_language(), $post->ID )
					: $this->plugin->get_unfiltered_language_url( $lang );

				return $this->plugin->append_to_url( $moved, $tail );
			}
		}

		if ( $post instanceof WP_Post ) {
			$address = get_permalink( $post );

			// Only the entry's own address, with at most a part or comment page after it.
			if ( is_string( $address ) && 0 === strpos( $url, untrailingslashit( $address ) ) && 1 === preg_match( '#^/?(\d+/|comment-page-\d+/)?([?\#].*)?$#', substr( $url, strlen( untrailingslashit( $address ) ) ) ) ) {
				return $this->plugin->filter_canonical_url( $url, $post );
			}
		}

		return $url;
	}

	/**
	 * Point the address inside a finished tag at the language being viewed.
	 *
	 * @param string $tag Markup carrying the address in href or content.
	 * @return string Markup.
	 */
	public function fix_tag( $tag ) {
		if ( '' === $this->language() || ! is_string( $tag ) ) {
			return $tag;
		}

		return preg_replace_callback(
			'/\b(href|content)="([^"]*)"/',
			function ( $found ) {
				return $found[1] . '="' . esc_url( $this->fix_url( html_entity_decode( $found[2] ) ) ) . '"';
			},
			$tag
		);
	}

	/**
	 * The language home when an address is the default home, else the address.
	 *
	 * Breadcrumbs start at the site home, which sent a visitor on a translated
	 * page back to the default language.
	 *
	 * @param string $url Address of a breadcrumb.
	 * @return string Address.
	 */
	private function home_to_language( $url ) {
		$lang = $this->language();

		if ( '' === $lang || ! is_string( $url ) || untrailingslashit( $url ) !== untrailingslashit( home_url() ) ) {
			return $url;
		}

		return $this->plugin->get_language_url( $lang );
	}

	/**
	 * Title of an entry in the language being viewed, without markup.
	 *
	 * Read from the stored translation: the_title adds "Protected:" in front
	 * of a password entry, which then showed in the search snippet.
	 *
	 * @param int $post_id Entry.
	 * @return string Title, or an empty string when there is no translation.
	 */
	private function translated_title( $post_id ) {
		return wp_strip_all_tags( $this->plugin->get_translation( $post_id, 'title', $this->language() ) );
	}

	/**
	 * Whether an entry's text may be quoted in a description.
	 *
	 * @param int $post_id Entry.
	 * @return bool
	 */
	private function may_describe( $post_id ) {
		return '' !== $this->language() && ! post_password_required( $post_id );
	}

	/**
	 * Yoast SEO: canonical, titles, breadcrumbs and sitemaps.
	 */
	private function register_yoast() {
		// The indexable keeps the permalink of whichever language built it first.
		add_filter( 'wpseo_dynamic_permalinks_enabled', '__return_true' );
		add_filter( 'wpseo_canonical', array( $this, 'fix_url' ) );
		add_filter( 'wpseo_opengraph_url', array( $this, 'fix_url' ) );
		add_filter( 'wpseo_replacements', array( $this, 'yoast_replacements' ), 10, 2 );
		add_filter( 'wpseo_breadcrumb_links', array( $this, 'yoast_breadcrumbs' ) );
		add_filter( 'wpseo_adjacent_rel_url', array( $this, 'yoast_adjacent' ), 10, 3 );
		add_action( 'init', array( $this, 'yoast_sitemaps' ), 20 );
	}

	/**
	 * Give %%title%% the title of the language being viewed.
	 *
	 * @param array  $replacements Values keyed by variable.
	 * @param object $args         Entry Yoast replaces for.
	 * @return array Values.
	 */
	public function yoast_replacements( $replacements, $args ) {
		if ( ! isset( $replacements['%%title%%'], $args->ID ) ) {
			return $replacements;
		}

		$title = $this->translated_title( $args->ID );

		if ( '' !== $title ) {
			$replacements['%%title%%'] = $title;
		}

		return $replacements;
	}

	/**
	 * Rebuild the breadcrumbs from the live entries.
	 *
	 * Ancestors come from the stored indexable, which kept the text and the
	 * address of whichever language built it first.
	 *
	 * @param array $crumbs Crumbs with text, url and, for an entry, id.
	 * @return array Crumbs.
	 */
	public function yoast_breadcrumbs( $crumbs ) {
		$lang = $this->language();

		foreach ( $crumbs as $i => $crumb ) {
			if ( 0 === $i && '' !== $lang ) {
				$crumbs[ $i ]['url'] = $this->plugin->get_language_url( $lang );

				continue;
			}

			if ( empty( $crumb['id'] ) ) {
				continue;
			}

			// The default language keeps Yoast's text. A breadcrumb title set in
			// Yoast's own field wins. Not get_the_title(): it adds "Protected:" in
			// front of a password entry.
			if ( '' !== $lang && 0 !== $i && '' === (string) get_post_meta( $crumb['id'], '_yoast_wpseo_bctitle', true ) ) {
				$title = $this->translated_title( $crumb['id'] );

				$crumbs[ $i ]['text'] = '' !== $title ? $title : wp_strip_all_tags( get_post_field( 'post_title', $crumb['id'] ), true );
			}

			$crumbs[ $i ]['url'] = get_permalink( $crumb['id'] );
		}

		return $crumbs;
	}

	/**
	 * Swap the stored address under rel prev and next for the live one.
	 *
	 * @param string $url          Address of the adjacent part.
	 * @param string $rel          Either prev or next.
	 * @param object $presentation Yoast's presentation.
	 * @return string Address.
	 */
	public function yoast_adjacent( $url, $rel, $presentation ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Signature set by the filter.
		$model = isset( $presentation->model ) ? $presentation->model : null;

		if ( ! $url || ! $model || 'post' !== $model->object_type || ! $model->permalink || 0 !== strpos( $url, $model->permalink ) ) {
			return $url;
		}

		return get_permalink( $model->object_id ) . substr( $url, strlen( $model->permalink ) );
	}

	/**
	 * List each language as a Yoast sitemap.
	 *
	 * Yoast turns core's sitemaps off, and the language sitemaps with them.
	 */
	public function yoast_sitemaps() {
		if ( empty( $GLOBALS['wpseo_sitemaps'] ) || ! is_object( $GLOBALS['wpseo_sitemaps'] ) ) {
			return;
		}

		foreach ( array_keys( $this->provider()->get_object_subtypes() ) as $code ) {
			$GLOBALS['wpseo_sitemaps']->register_sitemap(
				'multilify-' . $code,
				function () use ( $code ) {
					$page  = max( 1, (int) get_query_var( 'sitemap_n' ) );
					$links = $this->provider()->get_url_list( $page, $code );

					if ( empty( $links ) ) {
						$GLOBALS['wpseo_sitemaps']->bad_sitemap = true;

						return;
					}

					$GLOBALS['wpseo_sitemaps']->set_sitemap( $GLOBALS['wpseo_sitemaps']->renderer->get_sitemap( $links, 'multilify-' . $code, $page ) );
				}
			);
		}

		add_filter( 'wpseo_sitemap_index_links', array( $this, 'yoast_sitemap_index' ) );
	}

	/**
	 * Add the language sitemaps to Yoast's sitemap index.
	 *
	 * @param array $links Index entries, each with a loc.
	 * @return array Index entries.
	 */
	public function yoast_sitemap_index( $links ) {
		foreach ( $this->sitemap_names() as $name ) {
			$links[] = array( 'loc' => home_url( '/' . $name . '.xml' ) );
		}

		return $links;
	}

	/**
	 * File names of the language sitemaps, without the extension.
	 *
	 * @return array Names such as multilify-tr-sitemap and multilify-tr-sitemap2.
	 */
	private function sitemap_names() {
		$names = array();

		foreach ( array_keys( $this->provider()->get_object_subtypes() ) as $code ) {
			$pages = (int) $this->provider()->get_max_num_pages( $code );

			for ( $page = 1; $page <= $pages; $page++ ) {
				$names[] = 'multilify-' . $code . '-sitemap' . ( $page > 1 ? $page : '' );
			}
		}

		return $names;
	}

	/**
	 * Rank Math: title, description, canonical, rel links, breadcrumbs and sitemap.
	 */
	private function register_rank_math() {
		add_filter( 'rank_math/replacements', array( $this, 'rank_math_replacements' ), 10, 2 );
		add_filter( 'rank_math/frontend/canonical', array( $this, 'fix_url' ) );
		add_filter( 'rank_math/frontend/prev_rel_link', array( $this, 'fix_tag' ) );
		add_filter( 'rank_math/frontend/next_rel_link', array( $this, 'fix_tag' ) );
		add_filter( 'rank_math/frontend/breadcrumb/items', array( $this, 'rank_math_breadcrumbs' ) );
		add_filter( 'rank_math/sitemap/enable_caching', array( $this, 'rank_math_caching' ) );
		add_filter( 'rank_math/sitemap/index', array( $this, 'rank_math_sitemap_index' ) );
		add_action( 'init', array( $this, 'rank_math_sitemaps' ), 20 );
	}

	/**
	 * Give %title% and %excerpt% the text of the language being viewed.
	 *
	 * Rank Math reads both from the raw post object. A hand-written excerpt
	 * is not translated and wins there too.
	 *
	 * @param array  $replacements Values keyed by variable.
	 * @param object $args         Entry Rank Math replaces for.
	 * @return array Values.
	 */
	public function rank_math_replacements( $replacements, $args ) {
		if ( '' === $this->language() || empty( $args->ID ) ) {
			return $replacements;
		}

		$title = $this->translated_title( $args->ID );

		if ( '' !== $title && isset( $replacements['%title%'] ) ) {
			$replacements['%title%'] = $title;
		}

		$content = $this->plugin->get_translation( $args->ID, 'content', $this->language() );

		if ( '' !== $content && isset( $replacements['%excerpt%'] ) && empty( $args->post_excerpt ) && $this->may_describe( $args->ID ) ) {
			// Mirrors Rank Math: no comments or shortcodes, plain paragraphs, first one wins.
			$text = wp_kses( wpautop( strip_shortcodes( preg_replace( '/<!--[\s\S]*?-->/u', '', $content ) ) ), array( 'p' => array() ) );
			$text = preg_replace( '/<p[^>]*>(\s|&nbsp;)*<\/p>/', '', $text );

			$replacements['%excerpt%'] = preg_match( '#<p>(.*?)</p>#su', $text, $found ) ? wp_strip_all_tags( $found[1] ) : wp_strip_all_tags( $text );
		}

		return $replacements;
	}

	/**
	 * Start the breadcrumb trail at the language home.
	 *
	 * @param array $crumbs Crumbs, each a label then an address.
	 * @return array Crumbs.
	 */
	public function rank_math_breadcrumbs( $crumbs ) {
		// An owner who set the home link to another address keeps it.
		if ( is_array( $crumbs ) && ! empty( $crumbs[0][1] ) ) {
			$crumbs[0][1] = $this->home_to_language( $crumbs[0][1] );
		}

		return $crumbs;
	}

	/**
	 * Keep Rank Math's sitemap cache out of the index and the language sitemaps.
	 *
	 * Rank Math clears it when a post is saved, which a translation written
	 * only as post meta never does.
	 *
	 * @param bool $enabled Whether the sitemap may be cached.
	 * @return bool
	 */
	public function rank_math_caching( $enabled ) {
		$type = (string) get_query_var( 'sitemap' );

		return ( '1' === $type || 0 === strpos( $type, 'multilify-' ) ) ? false : $enabled;
	}

	/**
	 * Add the language sitemaps to Rank Math's sitemap index.
	 *
	 * @param string $xml Index markup.
	 * @return string Index markup.
	 */
	public function rank_math_sitemap_index( $xml ) {
		foreach ( $this->sitemap_names() as $name ) {
			$xml .= "\t<sitemap>\n\t\t<loc>" . esc_url( home_url( '/' . $name . '.xml' ) ) . "</loc>\n\t</sitemap>\n";
		}

		return $xml;
	}

	/**
	 * Serve each language through Rank Math's router.
	 *
	 * A type Rank Math does not know falls through to its content filter.
	 */
	public function rank_math_sitemaps() {
		foreach ( array_keys( $this->provider()->get_object_subtypes() ) as $code ) {
			add_filter(
				'rank_math/sitemap/multilify-' . $code . '/content',
				function () use ( $code ) {
					$out = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

					foreach ( $this->provider()->get_url_list( max( 1, (int) get_query_var( 'sitemap_n' ) ), $code ) as $url ) {
						$out .= "\t<url>\n\t\t<loc>" . esc_url( $url['loc'] ) . "</loc>\n\t</url>\n";
					}

					return $out . '</urlset>';
				}
			);
		}
	}

	/**
	 * SEOPress: title, description, canonical, og:url and sitemap.
	 */
	private function register_seopress() {
		add_filter( 'seopress_titles_template_variables_array', array( $this, 'seopress_keep_variables' ) );
		add_filter( 'seopress_titles_template_replace_array', array( $this, 'seopress_values' ) );
		add_filter( 'seopress_titles_canonical', array( $this, 'fix_tag' ) );
		add_filter( 'seopress_social_og_url', array( $this, 'fix_tag' ) );
		add_action( 'init', array( $this, 'seopress_register_provider' ), 20 );
		add_filter( 'wp_sitemaps_enabled', array( $this, 'seopress_core_sitemaps' ), PHP_INT_MAX );
		add_filter( 'seopress_sitemaps_external_link', array( $this, 'seopress_sitemap_index' ) );
	}

	/**
	 * Give core a sitemap server that serves the language sitemaps and nothing else.
	 *
	 * SEOPress takes core's server off init, so the provider Multilify
	 * registers on init is skipped. The server built here has no sitemap of
	 * its own while SEOPress keeps core's sitemaps off.
	 */
	public function seopress_register_provider() {
		if ( false === has_action( 'init', 'wp_sitemaps_get_server' ) && function_exists( 'wp_register_sitemap_provider' ) && count( $this->plugin->get_languages() ) > 1 ) {
			wp_register_sitemap_provider( 'multilify', $this->provider() );
		}
	}

	/**
	 * Remember the variable names, so the values are matched by name and not by position.
	 *
	 * @param array $vars Template variables.
	 * @return array Template variables.
	 */
	public function seopress_keep_variables( $vars ) {
		$this->seopress_vars = (array) $vars;

		return $vars;
	}

	/**
	 * Give the title, excerpt and content variables the language being viewed.
	 *
	 * SEOPress fills them from the raw post fields.
	 *
	 * @param array $values Values, in the order of the variables.
	 * @return array Values.
	 */
	public function seopress_values( $values ) {
		if ( '' === $this->language() || ! is_singular() || ! $this->seopress_vars ) {
			return $values;
		}

		$post_id = get_queried_object_id();
		$title   = $this->translated_title( $post_id );
		$content = $this->may_describe( $post_id ) ? $this->plugin->get_translation( $post_id, 'content', $this->language() ) : '';
		$map     = array();

		if ( '' !== $title ) {
			$map['%%post_title%%'] = esc_attr( $title );
			$map['%%title%%']      = $map['%%post_title%%'];
		}

		if ( '' !== $content ) {
			$text                    = wp_trim_words( esc_attr( wp_strip_all_tags( strip_shortcodes( $content ) ) ), (int) apply_filters( 'seopress_excerpt_length', 50 ) );
			$map['%%post_content%%'] = $text;

			// A hand-written excerpt is not translated, so it stays.
			if ( ! has_excerpt( $post_id ) ) {
				$map['%%post_excerpt%%'] = $text;
				$map['%%excerpt%%']      = $text;
			}
		}

		foreach ( $map as $var => $value ) {
			$index = array_search( $var, $this->seopress_vars, true );

			if ( false !== $index && array_key_exists( $index, $values ) ) {
				$values[ $index ] = $value;
			}
		}

		return $values;
	}

	/**
	 * Let core answer the language sitemaps while SEOPress keeps its own.
	 *
	 * SEOPress turns core's sitemaps off, which took the language sitemaps
	 * down. Core is switched back on for that one sitemap, after the request
	 * is parsed, so it still builds none of its own.
	 *
	 * @param bool $enabled Whether core's sitemaps are on.
	 * @return bool
	 */
	public function seopress_core_sitemaps( $enabled ) {
		if ( $enabled || ! get_option( 'blog_public' ) || ! did_action( 'parse_request' ) ) {
			return $enabled;
		}

		return 'multilify' === get_query_var( 'sitemap' ) || '' !== get_query_var( 'sitemap-stylesheet' );
	}

	/**
	 * Add the language sitemaps to SEOPress' sitemap index.
	 *
	 * @param array|null $sitemaps Extra index entries.
	 * @return array Index entries.
	 */
	public function seopress_sitemap_index( $sitemaps ) {
		$sitemaps = is_array( $sitemaps ) ? $sitemaps : array();
		$registry = function_exists( 'wp_sitemaps_get_server' ) ? wp_sitemaps_get_server()->registry->get_provider( 'multilify' ) : null;

		if ( ! $registry ) {
			return $sitemaps;
		}

		foreach ( $registry->get_sitemap_entries() as $entry ) {
			$sitemaps[] = array( 'sitemap_url' => esc_url( $entry['loc'] ) );
		}

		return $sitemaps;
	}

	/**
	 * All in One SEO: description, sitemap alternates and breadcrumbs.
	 */
	private function register_aioseo() {
		add_filter( 'aioseo_description', array( $this, 'aioseo_description' ) );
		add_filter( 'aioseo_sitemap_post', array( $this, 'aioseo_sitemap_post' ), 10, 2 );
		add_filter( 'aioseo_schema_output', array( $this, 'aioseo_schema' ) );
	}

	/**
	 * Describe a translated entry from its translated text.
	 *
	 * Only the part All in One SEO generated from the stored content is
	 * swapped, so a description written by hand, a social text, a template
	 * and the page suffix all stay.
	 *
	 * @param string $description Description as built.
	 * @return string Description.
	 */
	public function aioseo_description( $description ) {
		$post = is_singular() ? get_queried_object() : null;

		if ( ! $post instanceof WP_Post || ! $this->may_describe( $post->ID ) || ! is_string( $description ) || ! isset( aioseo()->meta->description->helpers ) ) {
			return $description;
		}

		$content = $this->plugin->get_translation( $post->ID, 'content', $this->language() );
		$source  = aioseo()->meta->description->helpers->sanitize( aioseo()->helpers->getDescriptionFromContent( $post ), $post->ID, true );

		if ( '' === $content || '' === $source || false === strpos( $description, $source ) ) {
			return $description;
		}

		return str_replace( $source, wp_trim_words( trim( wp_strip_all_tags( strip_shortcodes( $content ) ) ), 55, '' ), $description );
	}

	/**
	 * Declare every language that has text of its own as an alternate of a sitemap entry.
	 *
	 * @param array $entry   Sitemap entry.
	 * @param int   $post_id Entry.
	 * @return array Sitemap entry.
	 */
	public function aioseo_sitemap_post( $entry, $post_id ) {
		$alternates = $this->alternates( $post_id );

		if ( count( $alternates ) > 1 ) {
			$entry['languages'] = array();

			foreach ( $alternates as $code => $location ) {
				$entry['languages'][] = array(
					'language' => $code,
					'location' => $location,
				);
			}
		}

		return $entry;
	}

	/**
	 * Addresses of an entry in every language that has text of its own.
	 *
	 * The same rule as the hreflang tags.
	 *
	 * @param int $post_id Entry.
	 * @return array Language code => address, default language first.
	 */
	private function alternates( $post_id ) {
		$default = $this->plugin->get_default_language();
		$urls    = array( $default => $this->plugin->get_language_url( $default, $post_id ) );

		foreach ( $this->plugin->get_languages() as $language ) {
			if ( $language['code'] !== $default && $this->plugin->has_translated_text( $post_id, $language['code'] ) ) {
				$urls[ $language['code'] ] = $this->plugin->get_language_url( $language['code'], $post_id );
			}
		}

		return $urls;
	}

	/**
	 * Start the breadcrumb list of the schema graph at the language home.
	 *
	 * @param array $graph Schema graph.
	 * @return array Schema graph.
	 */
	public function aioseo_schema( $graph ) {
		if ( '' === $this->language() || ! is_array( $graph ) ) {
			return $graph;
		}

		foreach ( $graph as $i => $node ) {
			if ( empty( $node['@type'] ) || 'BreadcrumbList' !== $node['@type'] || empty( $node['itemListElement'] ) ) {
				continue;
			}

			foreach ( $node['itemListElement'] as $j => $item ) {
				if ( isset( $item['item'] ) && is_string( $item['item'] ) ) {
					$graph[ $i ]['itemListElement'][ $j ]['item'] = $this->home_to_language( $item['item'] );
				} elseif ( isset( $item['item']['@id'] ) ) {
					$graph[ $i ]['itemListElement'][ $j ]['item']['@id'] = $this->home_to_language( $item['item']['@id'] );
				}
			}
		}

		return $graph;
	}

	/**
	 * Slim SEO: canonical, description, headline, breadcrumbs and sitemap alternates.
	 */
	private function register_slim_seo() {
		add_filter( 'slim_seo_canonical_url', array( $this, 'fix_url' ) );
		add_filter( 'slim_seo_post_content', array( $this, 'slim_seo_content' ), 10, 2 );
		add_filter( 'slim_seo_schema_graph', array( $this, 'slim_seo_schema' ) );
		add_filter( 'slim_seo_breadcrumbs_links', array( $this, 'slim_seo_breadcrumbs' ) );
		add_action( 'slim_seo_sitemap_post', array( $this, 'slim_seo_sitemap_post' ) );
		add_action( 'slim_seo_sitemap_homepage', array( $this, 'slim_seo_sitemap_homepage' ) );
	}

	/**
	 * Describe a translated entry from its translated text.
	 *
	 * @param string  $content Text Slim SEO builds the description from.
	 * @param WP_Post $post    Entry.
	 * @return string Text.
	 */
	public function slim_seo_content( $content, $post ) {
		if ( ! $post instanceof WP_Post || ! $this->may_describe( $post->ID ) ) {
			return $content;
		}

		// Shortcodes are stripped: Slim SEO renders them, and the language switcher ended every description.
		$translated = strip_shortcodes( $this->plugin->get_translation( $post->ID, 'content', $this->language() ) );

		return '' !== trim( $translated ) ? $translated : $content;
	}

	/**
	 * Name the article by its translated title.
	 *
	 * @param array $graph Schema graph.
	 * @return array Schema graph.
	 */
	public function slim_seo_schema( $graph ) {
		if ( '' === $this->language() || ! is_singular() || ! is_array( $graph ) ) {
			return $graph;
		}

		foreach ( $graph as $key => $node ) {
			if ( is_array( $node ) && isset( $node['@type'], $node['headline'] ) && 'Article' === $node['@type'] ) {
				// Not get_the_title(): it adds "Protected:" in front of a password entry.
				$graph[ $key ]['headline'] = single_post_title( '', false );
			}
		}

		return $graph;
	}

	/**
	 * Start the breadcrumb trail at the language home.
	 *
	 * @param array $links Links, each with a url.
	 * @return array Links.
	 */
	public function slim_seo_breadcrumbs( $links ) {
		if ( is_array( $links ) && ! empty( $links[0]['url'] ) ) {
			$links[0]['url'] = $this->home_to_language( $links[0]['url'] );
		}

		return $links;
	}

	/**
	 * Print the alternates of a sitemap entry and one address per translation.
	 *
	 * The layout is Slim SEO's own multilingual one: the caller has opened the
	 * default address and closes the last one.
	 *
	 * @param array $urls Language code => address, default language first.
	 */
	private function slim_seo_alternates( array $urls ) {
		if ( count( $urls ) < 2 ) {
			return;
		}

		$default = $this->plugin->get_default_language();
		$links   = '';

		foreach ( $urls as $code => $url ) {
			$links .= sprintf( "\t\t<xhtml:link rel=\"alternate\" hreflang=\"%s\" href=\"%s\"/>\n", esc_attr( $code ), esc_url( $url ) );
		}

		$links .= sprintf( "\t\t<xhtml:link rel=\"alternate\" hreflang=\"x-default\" href=\"%s\"/>\n", esc_url( $urls[ $default ] ) );

		echo $links; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.

		foreach ( $urls as $code => $url ) {
			if ( $code === $default ) {
				continue;
			}

			echo "\t</url>\n\t<url>\n\t\t<loc>", esc_url( $url ), "</loc>\n", $links; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		}
	}

	/**
	 * Add the translated addresses of an entry to Slim SEO's sitemap.
	 *
	 * @param WP_Post $post Entry.
	 */
	public function slim_seo_sitemap_post( $post ) {
		if ( $post instanceof WP_Post && in_array( $post->post_type, $this->plugin->get_translatable_post_types(), true ) ) {
			$this->slim_seo_alternates( $this->alternates( $post->ID ) );
		}
	}

	/**
	 * Add the language homes to Slim SEO's sitemap.
	 */
	public function slim_seo_sitemap_homepage() {
		$urls = array();

		foreach ( $this->plugin->get_languages() as $language ) {
			$urls[ $language['code'] ] = $this->plugin->get_language_url( $language['code'] );
		}

		// The default language has to come first.
		$default = $this->plugin->get_default_language();
		$urls    = array( $default => $urls[ $default ] ) + $urls;

		$this->slim_seo_alternates( $urls );
	}

	/**
	 * The SEO Framework: canonical, description, schema and sitemap.
	 */
	private function register_seo_framework() {
		add_filter( 'the_seo_framework_meta_render_data', array( $this, 'seo_framework_tags' ) );
		add_filter( 'the_seo_framework_schema_graph_data', array( $this, 'seo_framework_schema' ), 10, 2 );
		add_filter( 'the_seo_framework_get_excerpt', array( $this, 'seo_framework_excerpt' ), 10, 2 );
		add_filter( 'the_seo_framework_sitemap_additional_urls', array( $this, 'seo_framework_sitemap' ) );
		add_action( 'added_post_meta', array( $this, 'seo_framework_forget_sitemap' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'seo_framework_forget_sitemap' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'seo_framework_forget_sitemap' ), 10, 3 );
	}

	/**
	 * Correct the canonical, og:url and rel links.
	 *
	 * @param array $data Tags keyed by id.
	 * @return array Tags.
	 */
	public function seo_framework_tags( $data ) {
		if ( '' === $this->language() || ! is_array( $data ) ) {
			return $data;
		}

		foreach ( array( 'canonical', 'next', 'prev' ) as $id ) {
			if ( isset( $data[ $id ]['attributes']['href'] ) ) {
				$data[ $id ]['attributes']['href'] = $this->fix_url( $data[ $id ]['attributes']['href'] );
			}
		}

		if ( isset( $data['og:url']['attributes']['content'] ) ) {
			$data['og:url']['attributes']['content'] = $this->fix_url( $data['og:url']['attributes']['content'] );
		}

		return $data;
	}

	/**
	 * Correct the page address and the breadcrumb home of the schema graph.
	 *
	 * @param array      $graph Schema graph.
	 * @param array|null $args  Arguments when the graph is for another entry.
	 * @return array Schema graph.
	 */
	public function seo_framework_schema( $graph, $args ) {
		if ( '' === $this->language() || null !== $args || ! is_array( $graph ) ) {
			return $graph;
		}

		foreach ( $graph as $i => $node ) {
			if ( ! is_array( $node ) || 'WebPage' !== ( isset( $node['@type'] ) ? $node['@type'] : '' ) ) {
				continue;
			}

			foreach ( array( '@id', 'url' ) as $key ) {
				if ( isset( $node[ $key ] ) ) {
					$graph[ $i ][ $key ] = $this->fix_url( $node[ $key ] );
				}
			}

			if ( isset( $node['breadcrumb']['itemListElement'][0]['item'] ) ) {
				$graph[ $i ]['breadcrumb']['itemListElement'][0]['item'] = $this->home_to_language( $node['breadcrumb']['itemListElement'][0]['item'] );
			}
		}

		return $graph;
	}

	/**
	 * Describe a translated entry from its translated text.
	 *
	 * An empty excerpt is the framework's own "no description here" for a
	 * password or private entry, and stays empty.
	 *
	 * @param string     $excerpt Excerpt as built.
	 * @param array|null $args    Arguments when the excerpt is for another entry.
	 * @return string Excerpt.
	 */
	public function seo_framework_excerpt( $excerpt, $args ) {
		if ( '' === $this->language() || null !== $args || '' === $excerpt || ! is_singular() ) {
			return $excerpt;
		}

		$translated = $this->plugin->get_translation( get_queried_object_id(), 'content', $this->language() );

		if ( '' === $translated ) {
			return $excerpt;
		}

		// The same cleaning the framework gives the default text.
		$html = tsf()->format()->html();

		return $html->extract_content( $html->strip_paragraph_urls( $html->strip_newline_urls( $translated ) ) );
	}

	/**
	 * Add the translated addresses to the framework's sitemap.
	 *
	 * The framework turns core's sitemaps off, and the language sitemaps with
	 * them. Its sitemap item has no slot for alternates, so none are listed.
	 *
	 * @param array $urls Extra addresses.
	 * @return array Extra addresses.
	 */
	public function seo_framework_sitemap( $urls ) {
		foreach ( array_keys( $this->provider()->get_object_subtypes() ) as $code ) {
			$pages = (int) $this->provider()->get_max_num_pages( $code );

			for ( $page = 1; $page <= $pages; $page++ ) {
				foreach ( $this->provider()->get_url_list( $page, $code ) as $entry ) {
					$urls[] = $entry['loc'];
				}
			}
		}

		return $urls;
	}

	/**
	 * Drop the framework's stored sitemap when a translation changes.
	 *
	 * It keeps the sitemap for a week and clears it when a post is saved, which
	 * a translation written only as post meta never does.
	 *
	 * @param int|array $meta_ids Rows affected. Unused.
	 * @param int       $post_id  Entry the meta belongs to. Unused.
	 * @param string    $meta_key Meta key written or deleted.
	 */
	public function seo_framework_forget_sitemap( $meta_ids, $post_id, $meta_key ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Signature set by the post meta actions.
		$cache = 'The_SEO_Framework\Sitemap\Cache';

		if ( 0 === strpos( (string) $meta_key, '_multilang_' ) && method_exists( $cache, 'clear_sitemap_caches' ) ) {
			call_user_func( array( $cache, 'clear_sitemap_caches' ) );
		}
	}
}
