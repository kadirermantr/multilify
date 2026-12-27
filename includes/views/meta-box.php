<?php
/**
 * Translation meta box view.
 *
 * @package Multilify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The fields hold text in the panel's language, not the admin's: spellcheck,
// screen readers and the writing direction follow it. The placeholders are
// in the admin's language yet take the same tag; they go away once the field
// holds text, which is what the tag is for.
$multilify_dir = $this->is_rtl_language( $lang_code ) ? 'rtl' : 'ltr';
?>

<div class="multilify-meta-box">
	<p class="description">
		<?php if ( $this->get_default_language() === $lang_code ) : ?>
			<?php esc_html_e( 'Anything filled in here replaces the entry\'s own title, content or address in the default language. Leave a field empty to keep the original.', 'multilify' ); ?>
		<?php else : ?>
			<?php esc_html_e( 'Enter content for this language. If left empty, the default language content will be displayed.', 'multilify' ); ?>
		<?php endif; ?>
	</p>

	<?php
	// A translator starting from the original's markup, the block structure
	// included, rather than retyping it. The words of the confirmation travel
	// with the button, as on the Languages screen's forms.
	if ( $this->get_default_language() !== $lang_code ) :
		$multilify_name = '' !== trim( (string) $language['name'] ) ? $language['name'] : $lang_code;
		/* translators: %s: language name. */
		$multilify_ask = sprintf( __( 'Replace the %s translation?', 'multilify' ), $multilify_name );
		/* translators: %s: language name. */
		$multilify_copied = sprintf( __( 'Original copied into the %s fields.', 'multilify' ), $multilify_name );
		?>
		<p class="multilify-copy-original">
			<button type="button" class="button"
					data-multilify-copy-original="<?php echo esc_attr( $lang_code ); ?>"
					data-confirm-title="<?php echo esc_attr( $multilify_ask ); ?>"
					data-confirm-body="<?php esc_attr_e( 'Its title, content and excerpt are overwritten with the original as it is in the editor now. The slug stays. Nothing is stored until the entry is saved.', 'multilify' ); ?>"
					data-confirm-cancel="<?php esc_attr_e( 'Keep translation', 'multilify' ); ?>"
					data-confirm-button="<?php esc_attr_e( 'Copy original', 'multilify' ); ?>"
					data-copied="<?php echo esc_attr( $multilify_copied ); ?>">
				<?php esc_html_e( 'Copy original', 'multilify' ); ?>
			</button>
		</p>
	<?php endif; ?>

	<div class="multilify-field">
		<label for="multilang_title_<?php echo esc_attr( $lang_code ); ?>">
			<strong><?php esc_html_e( 'Title', 'multilify' ); ?></strong>
		</label>
		<input type="text"
				id="multilang_title_<?php echo esc_attr( $lang_code ); ?>"
				name="multilang_title_<?php echo esc_attr( $lang_code ); ?>"
				value="<?php echo esc_attr( $title ); ?>"
				lang="<?php echo esc_attr( $lang_code ); ?>"
				dir="<?php echo esc_attr( $multilify_dir ); ?>"
				class="widefat"
				placeholder="<?php esc_attr_e( 'Enter title in this language...', 'multilify' ); ?>">
	</div>

	<div class="multilify-field">
		<label for="multilang_slug_<?php echo esc_attr( $lang_code ); ?>">
			<strong><?php esc_html_e( 'Slug (URL)', 'multilify' ); ?></strong>
		</label>
		<input type="text"
				id="multilang_slug_<?php echo esc_attr( $lang_code ); ?>"
				name="multilang_slug_<?php echo esc_attr( $lang_code ); ?>"
				value="<?php echo esc_attr( $slug ); ?>"
				lang="<?php echo esc_attr( $lang_code ); ?>"
				dir="<?php echo esc_attr( $multilify_dir ); ?>"
				class="widefat"
				placeholder="<?php esc_attr_e( 'example-page, beispiel-seite, ornek-sayfa...', 'multilify' ); ?>"
				aria-describedby="multilang_slug_hint_<?php echo esc_attr( $lang_code ); ?>">
		<p class="description" id="multilang_slug_hint_<?php echo esc_attr( $lang_code ); ?>">
			<?php esc_html_e( 'Custom slug for the URL. If left empty, the main content slug will be used.', 'multilify' ); ?>
		</p>
		<?php
		if ( '' !== $address ) :
			// Decoded as core shows a permalink. An address reads left to right in every admin.
			$multilify_address = '<span dir="ltr">' . esc_html( urldecode( $address ) ) . '</span>';

			// The original's address is the entry's own, which answers once it is published.
			if ( 'publish' === $post->post_status && ( $this->get_default_language() === $lang_code || $this->has_translated_text( $post->ID, $lang_code ) ) ) {
				$multilify_address = '<a href="' . esc_url( $address ) . '" target="_blank">' . $multilify_address . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'multilify' ) . '</span></a>';
			}
			?>
			<p class="description multilify-address">
				<?php
				/* translators: %s: address of the entry in this language. */
				printf( esc_html__( 'Address: %s', 'multilify' ), $multilify_address ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
				?>
			</p>
		<?php endif; ?>
	</div>

	<div class="multilify-field">
		<label for="multilang_content_<?php echo esc_attr( $lang_code ); ?>">
			<strong><?php esc_html_e( 'Content', 'multilify' ); ?></strong>
		</label>
		<?php
		/* translators: %s: language name. */
		$multilify_label = sprintf( __( 'Content in %s', 'multilify' ), '' !== trim( (string) $language['name'] ) ? $language['name'] : $lang_code );

		// WordPress prints each editor setting as key:"value" into a script block
		// without escaping it, so a quote in a language name broke every editor on
		// the screen and a crafted name ran script. The label is encoded for a
		// double-quoted JavaScript string inside a script element, and a leading
		// brace, bracket or parenthesis is encoded too: core prints a value that
		// starts with one raw, as an object, an array or a function.
		$multilify_label = substr( wp_json_encode( $multilify_label, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ), 1, -1 );
		$multilify_label = str_replace( array( '{', '[', '(' ), array( '\\u007B', '\\u005B', '\\u0028' ), $multilify_label );

		$multilify_editor_id = 'multilang_content_' . $lang_code;
		$multilify_settings  = array(
			'textarea_name' => 'multilang_content_' . $lang_code,
			'textarea_rows' => 10,
			'media_buttons' => true,
			'teeny'         => false,
			'tinymce'       => array(
				'toolbar1'     => 'formatselect,bold,italic,underline,bullist,numlist,blockquote,alignleft,aligncenter,alignright,link,unlink,wp_more,spellchecker,fullscreen,wp_adv',
				// The label above names the textarea of the Code mode, which the
				// visual editor hides, so the visual editor is named on its own.
				'aria_label'   => $multilify_label,
				// The document inside the visual editor takes the panel's language
				// rather than the admin's.
				'wp_lang_attr' => $lang_code,
			),
		);

		// Core sets every editor right to left in an RTL admin after these
		// settings are read, so a German panel in an Arabic admin was written
		// right to left. The direction is set again after core's filter, and
		// the Code mode textarea gets the same language and direction. Both
		// filters live only for this one editor.
		$multilify_set_direction = static function ( $init ) use ( $multilify_dir ) {
			$init['directionality'] = $multilify_dir;
			return $init;
		};
		$multilify_tag_textarea  = static function ( $html ) use ( $lang_code, $multilify_dir ) {
			return str_replace( '<textarea', '<textarea lang="' . esc_attr( $lang_code ) . '" dir="' . esc_attr( $multilify_dir ) . '"', $html );
		};
		add_filter( 'tiny_mce_before_init', $multilify_set_direction, 11 );
		add_filter( 'the_editor', $multilify_tag_textarea );
		wp_editor( $content, $multilify_editor_id, $multilify_settings );
		remove_filter( 'tiny_mce_before_init', $multilify_set_direction, 11 );
		remove_filter( 'the_editor', $multilify_tag_textarea );
		?>
	</div>

	<?php if ( post_type_supports( $post->post_type, 'excerpt' ) ) : ?>
		<div class="multilify-field">
			<label for="multilang_excerpt_<?php echo esc_attr( $lang_code ); ?>">
				<strong><?php esc_html_e( 'Excerpt', 'multilify' ); ?></strong>
			</label>
			<textarea id="multilang_excerpt_<?php echo esc_attr( $lang_code ); ?>"
					name="multilang_excerpt_<?php echo esc_attr( $lang_code ); ?>"
					rows="3"
					lang="<?php echo esc_attr( $lang_code ); ?>"
					dir="<?php echo esc_attr( $multilify_dir ); ?>"
					class="widefat"
					aria-describedby="multilang_excerpt_hint_<?php echo esc_attr( $lang_code ); ?>"><?php echo esc_textarea( $this->get_translation( $post->ID, 'excerpt', $lang_code ) ); ?></textarea>
			<p class="description" id="multilang_excerpt_hint_<?php echo esc_attr( $lang_code ); ?>">
				<?php if ( $this->get_default_language() === $lang_code ) : ?>
					<?php esc_html_e( 'Replaces the entry\'s own excerpt when filled in.', 'multilify' ); ?>
				<?php else : ?>
					<?php esc_html_e( 'Shown in lists, feeds and link previews. If left empty, it is made from this language\'s content.', 'multilify' ); ?>
				<?php endif; ?>
			</p>
		</div>
	<?php endif; ?>
</div>
