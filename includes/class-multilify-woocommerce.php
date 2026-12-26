<?php
/**
 * Bridges to other plugins.
 *
 * @package Multilify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Where another plugin builds an address or reads a field on its own, a page
 * in a translated language leaked the default language: the shop paged on the
 * first page, product names in the default text, a Home link to the wrong home.
 *
 * Every bridge waits for the other plugin to show up (a function, a class or a
 * filter it defines, never its name) and acts only while a language other than
 * the default is being viewed, so a default-language page and a site without
 * the other plugin are left exactly as they were.
 */
class Multilify_Woocommerce {

	/**
	 * Plugin instance the languages and addresses come from.
	 *
	 * @var Multilify
	 */
	private $plugin;

	/**
	 * Constructor.
	 *
	 * Plugins load in alphabetical order, so the other plugin's functions are
	 * only certain to exist once every plugin has loaded.
	 *
	 * @param Multilify $plugin Plugin instance.
	 */
	public function __construct( Multilify $plugin ) {
		$this->plugin = $plugin;

		add_action( 'plugins_loaded', array( $this, 'register_shop_bridges' ), 20 );
	}

	/**
	 * Hook the shop bridges when a shop is installed.
	 *
	 * The shop is recognized by the page lookup and the filters it defines.
	 */
	public function register_shop_bridges() {
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			return;
		}

		// After Multilify's own request filter (priority 10) has resolved the translated address.
		add_filter( 'request', array( $this, 'route_shop_request' ), 11 );

		add_filter( 'multilify_archive_path', array( $this, 'translate_shop_archive_path' ), 10, 2 );

		add_filter( 'woocommerce_product_get_name', array( $this, 'translate_product_name' ), 10, 2 );
		add_filter( 'woocommerce_product_get_description', array( $this, 'translate_product_description' ), 10, 2 );
		add_filter( 'woocommerce_product_variation_get_name', array( $this, 'translate_variation_name' ), 10, 2 );
		add_filter( 'woocommerce_product_title', array( $this, 'translate_variation_title' ), 10, 2 );

		add_filter( 'woocommerce_ajax_get_endpoint', array( $this, 'prefix_ajax_endpoint' ) );
		add_filter( 'woocommerce_cart_hash_key', array( $this, 'suffix_cart_storage_key' ) );
		add_filter( 'woocommerce_cart_fragment_name', array( $this, 'suffix_cart_storage_key' ) );

		// The breadcrumb filter is only added while a translated page is built: WooCommerce's
		// block breadcrumbs rewrite their Home link as soon as any callback is attached.
		add_action( 'wp', array( $this, 'register_breadcrumb_home' ) );
	}

	/**
	 * The language being viewed when it is not the default one.
	 *
	 * @return string Language code, or an empty string on a default-language request.
	 */
	private function viewed_language() {
		$lang = $this->plugin->get_current_language();

		return $lang === $this->plugin->get_default_language() ? '' : $lang;
	}

	/**
	 * Make the shop page and the front page shop list the products.
	 *
	 * Under a prefix the shop page's translated address matched the page rule
	 * and showed the empty shop page instead of the product archive, and a shop
	 * set as the front page repeated its first page on every /{lang}/page/N/,
	 * because Multilify files a page number on a front page as a part of the page
	 * (page) and WooCommerce pages the shop on paged.
	 *
	 * @param array $query_vars Query variables for the current request.
	 * @return array Query variables aimed at the product archive.
	 */
	public function route_shop_request( $query_vars ) {
		if ( empty( $query_vars['lang'] ) ) {
			return $query_vars;
		}

		$shop = (int) wc_get_page_id( 'shop' );

		if ( $shop < 1 ) {
			return $query_vars;
		}

		$paged = 0;

		if ( ! empty( $query_vars['page'] ) ) {
			$paged = (int) $query_vars['page'];
		} elseif ( ! empty( $query_vars['paged'] ) ) {
			$paged = (int) $query_vars['paged'];
		}

		if ( ! empty( $query_vars['page_id'] ) && (int) $query_vars['page_id'] === $shop ) {
			if ( $paged > 0 ) {
				$query_vars['paged'] = $paged;
				unset( $query_vars['page'] );
			}

			return $query_vars;
		}

		if ( empty( $query_vars['pagename'] ) || ! is_scalar( $query_vars['pagename'] ) ) {
			return $query_vars;
		}

		$page = get_page_by_path( (string) $query_vars['pagename'] );

		// The front page shop is the home, which the page_id branch above covers. A page_on_front
		// left over from before switching back to the latest posts does not make it the home.
		$is_front = 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $shop;

		if ( ! $page instanceof WP_Post || (int) $page->ID !== $shop || $is_front ) {
			return $query_vars;
		}

		unset( $query_vars['pagename'], $query_vars['page'], $query_vars['paged'] );
		$query_vars['post_type'] = 'product';

		if ( $paged > 0 ) {
			$query_vars['paged'] = $paged;
		}

		return $query_vars;
	}

	/**
	 * Name the shop page's translated address in the product archive's alternates.
	 *
	 * The shop's own links lead to the translated shop page address, so the archive's
	 * hreflang and switcher name it too instead of the default slug under the prefix.
	 *
	 * @param string $path Path after the prefix, without surrounding slashes.
	 * @param string $lang Language the address is built for.
	 * @return string Path with the shop slug translated when the shop archive is viewed.
	 */
	public function translate_shop_archive_path( $path, $lang ) {
		$type = get_post_type_object( 'product' );
		$shop = (int) wc_get_page_id( 'shop' );
		$base = $type && is_string( $type->has_archive ) ? trim( $type->has_archive, '/' ) : '';
		$slug = $shop > 0 ? $this->plugin->get_translation( $shop, 'slug', $lang ) : '';

		if ( '' === $slug || '' === $base || ! is_post_type_archive( 'product' ) ) {
			return $path;
		}

		// shortcut: a shop page nested under a parent keeps the parent's part untranslated, fine until a shop is built that way.
		return $path === $base || 0 === strpos( $path, $base . '/' ) ? $slug . substr( $path, strlen( $base ) ) : $path;
	}

	/**
	 * Name of a product in the language being viewed.
	 *
	 * The shop reads the stored name through its own getter, which the_title
	 * never reaches, so the structured data, the cart and the mini cart kept
	 * the default text under a translated address.
	 *
	 * @param string     $name    Stored name.
	 * @param WC_Product $product Product being read.
	 * @return string Translated name when there is one.
	 */
	public function translate_product_name( $name, $product ) {
		return $this->translated_product_field( $name, $product, 'title' );
	}

	/**
	 * Description of a product in the language being viewed.
	 *
	 * @param string     $description Stored description.
	 * @param WC_Product $product     Product being read.
	 * @return string Translated description when there is one.
	 */
	public function translate_product_description( $description, $product ) {
		return $this->translated_product_field( $description, $product, 'content' );
	}

	/**
	 * Name of a variation in the language being viewed.
	 *
	 * A variation is stored as "Parent name - Attribute" and is not translated
	 * itself, so only the parent's part of the name is swapped.
	 *
	 * @param string               $name      Stored name.
	 * @param WC_Product_Variation $variation Variation being read.
	 * @return string Name led by the parent's translated name when there is one.
	 */
	public function translate_variation_name( $name, $variation ) {
		$lang = $this->viewed_language();
		$name = (string) $name;

		if ( '' === $lang ) {
			return $name;
		}

		$parent_id  = (int) $variation->get_parent_id();
		$translated = $parent_id ? $this->plugin->get_translation( $parent_id, 'title', $lang ) : '';
		$original   = $parent_id ? (string) get_post_field( 'post_title', $parent_id, 'raw' ) : '';

		if ( '' === $translated || '' === $original || 0 !== strpos( $name, $original ) ) {
			return $name;
		}

		return $translated . substr( $name, strlen( $original ) );
	}

	/**
	 * Title of a variation in the language being viewed.
	 *
	 * A variation's title is its parent's stored name, which the Store API
	 * cart lists, so the parent's translation is swapped in here too. Every
	 * other product already carries its translation by the time it gets here.
	 *
	 * @param string     $title   Title the shop built.
	 * @param WC_Product $product Product being read.
	 * @return string Translated title for a variation, the title as given otherwise.
	 */
	public function translate_variation_title( $title, $product ) {
		return $product instanceof WC_Product_Variation ? $this->translate_variation_name( $title, $product ) : $title;
	}

	/**
	 * Read one translated field of a product.
	 *
	 * @param string     $value   Stored value.
	 * @param WC_Product $product Product being read.
	 * @param string     $field   Translation field: title or content.
	 * @return string Translation, or the stored value when there is none.
	 */
	private function translated_product_field( $value, $product, $field ) {
		$lang = $this->viewed_language();

		if ( '' === $lang ) {
			return $value;
		}

		$translated = $this->plugin->get_translation( $product->get_id(), $field, $lang );

		return '' !== $translated ? $translated : $value;
	}

	/**
	 * Attach the Home link of the shop's breadcrumb trail to the language home.
	 *
	 * Runs on wp, once the language of the request is known.
	 */
	public function register_breadcrumb_home() {
		if ( '' !== $this->viewed_language() ) {
			add_filter( 'woocommerce_breadcrumb_home_url', array( $this, 'language_home_url' ) );
		}
	}

	/**
	 * Address of the language home, for a link that would name the default home.
	 *
	 * @param string $url Address the shop built.
	 * @return string Language home when a translated language is viewed.
	 */
	public function language_home_url( $url ) {
		$lang = $this->viewed_language();

		return '' === $lang ? $url : $this->plugin->get_language_url( $lang );
	}

	/**
	 * Keep the shop's ?wc-ajax= address under the language prefix.
	 *
	 * The mini cart and add to cart answered from the default language, so a
	 * shopper on a translated page was handed links to the default cart and
	 * checkout.
	 *
	 * @param string $endpoint Relative address the shop built, starting at the home path.
	 * @return string Address with the language prefix after the home path.
	 */
	public function prefix_ajax_endpoint( $endpoint ) {
		$lang = $this->viewed_language();

		if ( '' === $lang ) {
			return $endpoint;
		}

		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		// The language home carries index.php/ under PATHINFO permalinks, as the language's own addresses do.
		// Unfiltered: the request has to come back under the prefix the plugin reads the language from.
		$base = trailingslashit( (string) wp_parse_url( $this->plugin->get_unfiltered_language_url( $lang ), PHP_URL_PATH ) );

		return 0 === strpos( $endpoint, $home ) ? $base . substr( $endpoint, strlen( $home ) ) : $endpoint;
	}

	/**
	 * Store the cart's fragments and hash once per language.
	 *
	 * The browser keeps both under one key and reuses them while the cart is
	 * unchanged, so after a language switch the mini cart still linked the
	 * other language's cart and checkout.
	 *
	 * @param string $key Storage key the shop built.
	 * @return string Key with the language added on a translated page.
	 */
	public function suffix_cart_storage_key( $key ) {
		$lang = $this->viewed_language();

		return '' === $lang ? $key : $key . '_' . $lang;
	}
}
