<?php
/**
 * Abilities for agents and automation tools.
 *
 * @package Multilify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Registers what the plugin can do with the Abilities API of WordPress 6.9 and later.
 *
 * WordPress offers a registered ability over REST, in WP-CLI 3 and, with the MCP
 * Adapter plugin, to AI agents. Writing goes through Multilify::set_translation(),
 * so a slug stays unique and markup is filtered as in the editor, which an agent
 * writing the post meta by itself skipped.
 */
class Multilify_Abilities {

	/**
	 * Category the abilities are listed under.
	 *
	 * @var string
	 */
	private const CATEGORY = 'multilify';

	/**
	 * Plugin instance the languages and translations come from.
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
		$this->plugin = $plugin;

		// WordPress 5.8 to 6.8 have no Abilities API.
		if ( ! function_exists( 'wp_register_ability' ) || ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Register the category, which has to exist before its abilities.
	 *
	 * @return void
	 */
	public function register_category() {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Translations', 'multilify' ),
				'description' => __( 'Read and write the translations of posts and pages, and see which languages the site has.', 'multilify' ),
			)
		);
	}

	/**
	 * Register the abilities.
	 *
	 * @return void
	 */
	public function register_abilities() {
		$code   = array(
			'type'        => 'string',
			'description' => __( 'Language code, such as de.', 'multilify' ),
		);
		$target = array(
			'post_id'  => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => __( 'ID of the post, page or other translated entry.', 'multilify' ),
			),
			'language' => array(
				'type'        => 'string',
				'description' => __( 'Code of one of the site\'s languages, as multilify/list-languages returns it.', 'multilify' ),
			),
		);

		$this->register_for_editors(
			'multilify/list-languages',
			array(
				'label'            => __( 'List Languages', 'multilify' ),
				'description'      => __( 'Lists the languages this site is published in, with the code the other translation abilities ask for, and marks the default one, which posts and pages are written in. Use it first, before reading or writing a translation.', 'multilify' ),
				'output_schema'    => $this->list_schema(
					array(
						'code'    => $code,
						'name'    => array(
							'type'        => 'string',
							'description' => __( 'Name of the language, as visitors see it.', 'multilify' ),
						),
						'flag'    => array(
							'type'        => 'string',
							'description' => __( 'Flag or short text shown beside the name, empty when there is none.', 'multilify' ),
						),
						'default' => array(
							'type'        => 'boolean',
							'description' => __( 'Whether this is the default language.', 'multilify' ),
						),
						'url'     => array(
							'type'        => 'string',
							'description' => __( 'Address of the home page in this language.', 'multilify' ),
						),
					)
				),
				'execute_callback' => array( $this, 'list_languages' ),
			)
		);

		wp_register_ability(
			'multilify/get-translation',
			array(
				'label'               => __( 'Get Translation', 'multilify' ),
				'description'         => __( 'Returns the stored translation of one post or page into one language: title, slug, content and excerpt as they were saved, and its address. An empty field has no translation. Use it to check what exists before writing with multilify/set-translation.', 'multilify' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => $target,
					'required'             => array( 'post_id', 'language' ),
					'additionalProperties' => false,
				),
				'output_schema'       => $this->translation_schema(),
				'execute_callback'    => array( $this, 'get_translation' ),
				'permission_callback' => array( $this, 'can_edit_entry' ),
				'meta'                => $this->meta( true ),
			)
		);

		wp_register_ability(
			'multilify/set-translation',
			array(
				'label'               => __( 'Set Translation', 'multilify' ),
				'description'         => __( 'Stores the translation of one post or page into one language. Give any of title, slug, content and excerpt: each one given replaces what is stored, an empty one removes it, and one left out stays as it is. The original is not changed. It does not translate, so send text that is already in that language. Returns what is stored, which can differ from what was sent: a slug in use gets a number, and markup the user may not write is removed.', 'multilify' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => $target + array(
						'title'   => array(
							'type'        => 'string',
							'description' => __( 'Translated title.', 'multilify' ),
						),
						'slug'    => array(
							'type'        => 'string',
							'description' => __( 'Last part of the translated address. Without one the original\'s slug is used.', 'multilify' ),
						),
						'content' => array(
							'type'        => 'string',
							'description' => __( 'Translated content as HTML. Keep the block comments of the original, so the blocks stay editable.', 'multilify' ),
						),
						'excerpt' => array(
							'type'        => 'string',
							'description' => __( 'Translated excerpt.', 'multilify' ),
						),
					),
					'required'             => array( 'post_id', 'language' ),
					'additionalProperties' => false,
				),
				'output_schema'       => $this->translation_schema(),
				'execute_callback'    => array( $this, 'set_translation' ),
				'permission_callback' => array( $this, 'can_edit_entry' ),
				'meta'                => $this->meta( false ),
			)
		);

		$this->register_for_editors(
			'multilify/get-translation-status',
			array(
				'label'            => __( 'Get Translation Status', 'multilify' ),
				'description'      => __( 'Counts, for each language of this site, how many published posts and pages are translated and how many there are in all. Use it to see how much is left to translate. The default language is usually near zero, because the originals are written in it.', 'multilify' ),
				'output_schema'    => $this->list_schema(
					array(
						'code'       => $code,
						'default'    => array(
							'type'        => 'boolean',
							'description' => __( 'Whether this is the default language.', 'multilify' ),
						),
						'translated' => array(
							'type'        => 'integer',
							'description' => __( 'Published entries with a title or content in this language.', 'multilify' ),
						),
						'total'      => array(
							'type'        => 'integer',
							'description' => __( 'Published entries that can be translated.', 'multilify' ),
						),
					)
				),
				'execute_callback' => array( $this, 'get_translation_status' ),
			)
		);
	}

	/**
	 * Register an ability that takes no input and is open to whoever writes posts.
	 *
	 * @param string $name Ability name.
	 * @param array  $args Label, description, output schema and execute callback.
	 * @return void
	 */
	private function register_for_editors( $name, array $args ) {
		$args += array(
			'category'            => self::CATEGORY,
			// A client may send no input or an empty object, and both are accepted.
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'default'              => array(),
			),
			'permission_callback' => array( $this, 'can_edit_posts' ),
			'meta'                => $this->meta( true ),
		);

		// Lets a client leave out what the user cannot run. WordPress 6.9 to 7.1
		// log a notice for an argument they do not know.
		if ( method_exists( 'WP_Ability', 'get_required_capabilities' ) ) {
			$args['required_capabilities'] = array( 'edit_posts' );
		}

		wp_register_ability( $name, $args );
	}

	/**
	 * Say how an ability behaves and who is offered it.
	 *
	 * @param bool $reads_only Whether it only reads.
	 * @return array Meta of the ability.
	 */
	private function meta( $reads_only ) {
		$annotations = array(
			'readonly'    => $reads_only,
			// Core calls an update destructive unless it only adds, and a
			// translation can be overwritten or removed.
			'destructive' => ! $reads_only,
		);

		// Storing the same translation twice changes nothing more, but the
		// writer does not say so: core's REST route takes an ability that is
		// both destructive and idempotent as a DELETE, whose input travels in
		// the address, where a page of content does not fit and a server logs it.
		if ( $reads_only ) {
			$annotations['idempotent'] = true;
		}

		return array(
			'annotations'  => $annotations,
			'public'       => true,
			// Follows from public since WordPress 7.1. Before that it is the only flag REST reads.
			'show_in_rest' => true,
		);
	}

	/**
	 * Describe an answer with one row per language.
	 *
	 * An object around the list, the way core's own abilities return one.
	 *
	 * @param array $properties Schema of a row's fields.
	 * @return array Output schema.
	 */
	private function list_schema( array $properties ) {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'languages' => array(
					'type'        => 'array',
					'description' => __( 'The site\'s languages, in the order visitors see them.', 'multilify' ),
					'items'       => array(
						'type'                 => 'object',
						'properties'           => $properties,
						'required'             => array_keys( $properties ),
						'additionalProperties' => false,
					),
				),
			),
			'required'             => array( 'languages' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Describe a stored translation.
	 *
	 * @return array Output schema.
	 */
	private function translation_schema() {
		$properties = array(
			'title'      => array(
				'type'        => 'string',
				'description' => __( 'Stored title, empty when there is none.', 'multilify' ),
			),
			'slug'       => array(
				'type'        => 'string',
				'description' => __( 'Stored slug, empty when the original\'s is used.', 'multilify' ),
			),
			'content'    => array(
				'type'        => 'string',
				'description' => __( 'Stored content as HTML with its block comments, empty when there is none.', 'multilify' ),
			),
			'excerpt'    => array(
				'type'        => 'string',
				'description' => __( 'Stored excerpt, empty when there is none.', 'multilify' ),
			),
			'url'        => array(
				'type'        => 'string',
				'description' => __( 'Address of the entry in this language.', 'multilify' ),
			),
			'translated' => array(
				'type'        => 'boolean',
				'description' => __( 'Whether the entry counts as translated: it has a title or content in this language. A slug or an excerpt alone is not enough.', 'multilify' ),
			),
		);

		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => array_keys( $properties ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Whether the current user writes posts.
	 *
	 * @return bool
	 */
	public function can_edit_posts() {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * Whether the current user may edit the entry asked for.
	 *
	 * An entry that does not exist is refused in the same words as somebody
	 * else's, so the answer does not tell which IDs are in use.
	 *
	 * @param array $input Input of the ability.
	 * @return bool
	 */
	public function can_edit_entry( $input ) {
		return isset( $input['post_id'] ) && current_user_can( 'edit_post', (int) $input['post_id'] );
	}

	/**
	 * List the configured languages with their home addresses.
	 *
	 * @return array
	 */
	public function list_languages() {
		$languages = array();

		foreach ( $this->plugin->get_language_list() as $language ) {
			$language['url'] = $this->plugin->get_language_url( $language['code'] );
			$languages[]     = $language;
		}

		return array( 'languages' => $languages );
	}

	/**
	 * Read one entry's stored translation into one language.
	 *
	 * @param array $input Entry and language.
	 * @return array|WP_Error The translation, or why there cannot be one.
	 */
	public function get_translation( $input ) {
		// With no field the gate writes nothing and only checks the entry and the
		// language, so reading and writing refuse the same input in the same words.
		return $this->set_translation( array_intersect_key( $input, array_flip( array( 'post_id', 'language' ) ) ) );
	}

	/**
	 * Store the fields given and read the whole translation back.
	 *
	 * @param array $input Entry, language and any of title, slug, content and excerpt.
	 * @return array|WP_Error What is stored now, or the reason nothing was written, or the fields that were not stored.
	 */
	public function set_translation( $input ) {
		$post_id = (int) $input['post_id'];
		$lang    = $input['language'];
		$fields  = array_diff_key( $input, array_flip( array( 'post_id', 'language' ) ) );
		$result  = $this->plugin->set_translation( $post_id, $lang, $fields );

		if ( is_wp_error( $result ) ) {
			// The input named what cannot be translated. Without a status REST
			// answered 500, as if the site had failed. A field WordPress did not
			// store is the site's failure, and its error keeps the data it came with.
			if ( 'not_saved' !== $result->get_error_code() ) {
				$result->add_data( array( 'status' => 400 ) );
			}

			return $result;
		}

		return array(
			'title'      => $this->plugin->get_translation( $post_id, 'title', $lang ),
			'slug'       => $this->plugin->get_translation( $post_id, 'slug', $lang ),
			'content'    => $this->plugin->get_translation( $post_id, 'content', $lang ),
			'excerpt'    => $this->plugin->get_translation( $post_id, 'excerpt', $lang ),
			'url'        => $this->plugin->get_language_url( $lang, $post_id ),
			'translated' => $this->plugin->has_translated_text( $post_id, $lang ),
		);
	}

	/**
	 * Count the translated entries of each language, as the settings screen does.
	 *
	 * @return array
	 */
	public function get_translation_status() {
		$progress = $this->plugin->get_translation_progress( $this->plugin->get_languages() );
		$total    = $this->plugin->count_translatable_entries();
		$rows     = array();

		foreach ( $this->plugin->get_language_list() as $language ) {
			$rows[] = array(
				'code'       => $language['code'],
				'default'    => $language['default'],
				'translated' => isset( $progress[ $language['code'] ] ) ? $progress[ $language['code'] ] : 0,
				'total'      => $total,
			);
		}

		return array( 'languages' => $rows );
	}
}
