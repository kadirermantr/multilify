<?php
/**
 * Sitemap provider for translated addresses.
 *
 * @package Multilify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * One sitemap per language other than the default: its home, then every
 * published entry that has a title or content of its own in that language,
 * each address once.
 *
 * Entries that only fall back to the default text are left out, the same
 * rule the hreflang tags follow, so a sitemap never offers a search engine
 * the default text under a second address.
 */
class Multilify_Sitemaps extends WP_Sitemaps_Provider {

	/**
	 * Plugin instance the languages and addresses come from.
	 *
	 * @var Multilify
	 */
	private $plugin;

	/**
	 * Constructor.
	 *
	 * @param Multilify $plugin Plugin instance.
	 */
	public function __construct( Multilify $plugin ) {
		$this->name        = 'multilify';
		$this->object_type = 'multilify';
		$this->plugin      = $plugin;
	}

	/**
	 * Languages that get a sitemap, keyed by code.
	 *
	 * @return array Map of language code to subtype object.
	 */
	public function get_object_subtypes() {
		$subtypes = array();

		foreach ( $this->plugin->get_languages() as $language ) {
			if ( $language['code'] === $this->plugin->get_default_language() ) {
				continue;
			}

			$subtypes[ $language['code'] ] = (object) array( 'name' => $language['code'] );
		}

		return $subtypes;
	}

	/**
	 * Addresses on one page of a language's sitemap.
	 *
	 * @param int    $page_num       Page of the sitemap, from 1.
	 * @param string $object_subtype Language code.
	 * @return array List of entries, each with a 'loc' key and, for an entry, a 'lastmod' key.
	 */
	public function get_url_list( $page_num, $object_subtype = '' ) {
		if ( ! isset( $this->get_object_subtypes()[ $object_subtype ] ) ) {
			return array();
		}

		$per_page = wp_sitemaps_get_max_urls( $this->object_type );
		$items    = array_slice( $this->items( $object_subtype ), ( max( 1, (int) $page_num ) - 1 ) * $per_page, $per_page );
		$urls     = array();

		// One query for the posts and one for their meta, instead of two for
		// every address the page lists.
		_prime_post_caches( array_filter( $items ), false, true );

		foreach ( $items as $post_id ) {
			if ( 0 === $post_id ) {
				$urls[] = array( 'loc' => $this->plugin->get_language_url( $object_subtype ) );
				continue;
			}

			$post = get_post( $post_id );

			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$urls[] = array(
				'loc'     => $this->plugin->get_language_url( $object_subtype, $post->ID ),
				'lastmod' => wp_date( DATE_W3C, strtotime( $post->post_modified_gmt ) ),
			);
		}

		return $urls;
	}

	/**
	 * Number of pages a language's sitemap runs to.
	 *
	 * @param string $object_subtype Language code.
	 * @return int Page count.
	 */
	public function get_max_num_pages( $object_subtype = '' ) {
		if ( ! isset( $this->get_object_subtypes()[ $object_subtype ] ) ) {
			return 0;
		}

		return (int) ceil( count( $this->items( $object_subtype ) ) / wp_sitemaps_get_max_urls( $this->object_type ) );
	}

	/**
	 * Everything a language's sitemap lists, in order: 0 for the language
	 * home, then entry IDs.
	 *
	 * With a static front page the home is that page's own entry, listed
	 * only when the page has text in the language. A separate home on top of
	 * it listed /tr/ twice, and for a language without that text it listed a
	 * home whose canonical is the default one.
	 *
	 * @param string $lang Language code.
	 * @return array List of 0 and post IDs.
	 */
	private function items( $lang ) {
		$ids = $this->entry_ids( $lang );

		if ( 'page' === get_option( 'show_on_front' ) && get_option( 'page_on_front' ) ) {
			return $ids;
		}

		array_unshift( $ids, 0 );

		return $ids;
	}

	/**
	 * Published entries with text in a language, oldest first.
	 *
	 * @param string $lang Language code.
	 * @return array List of post IDs.
	 */
	private function entry_ids( $lang ) {
		global $wpdb;

		// The list depends on which types are translated, and that comes from
		// a filter no write ever announces.
		$post_types = $this->plugin->get_translatable_post_types();
		$cache_key  = $this->plugin->cache_key( 'sitemap_ids_' . $lang . '_' . md5( implode( ',', $post_types ) ) );
		$ids        = wp_cache_get( $cache_key, 'multilify' );

		if ( ! is_array( $ids ) ) {
			$ids = array();

			// Only the types this plugin translates have an address under a
			// prefix. One query per type keeps every value a prepared one.
			foreach ( $post_types as $post_type ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
				$found = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT p.ID
						FROM {$wpdb->posts} p
						INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
						WHERE pm.meta_key IN ( %s, %s )
						AND TRIM(pm.meta_value) <> ''
						AND p.post_status = 'publish'
						AND p.post_password = ''
						AND p.post_type = %s",
						'_multilang_title_' . $lang,
						'_multilang_content_' . $lang,
						$post_type
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching

				$ids = array_merge( $ids, array_map( 'intval', $found ) );
			}

			sort( $ids );

			wp_cache_set( $cache_key, $ids, 'multilify', HOUR_IN_SECONDS );
		}

		return $ids;
	}
}
