<?php
/**
 * The site title and tagline a language shows instead of the site's own.
 *
 * Shared by the add and edit dialogs. Expects $multilify_site_id (unique id
 * suffix) and $multilify_site_record (the language record, empty when adding).
 *
 * @package Multilify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$multilify_site_fields = array(
	'site_title' => array(
		'label' => __( 'Site title', 'multilify' ),
		'own'   => get_option( 'blogname' ),
	),
	'tagline'    => array(
		'label' => __( 'Tagline', 'multilify' ),
		'own'   => get_option( 'blogdescription' ),
	),
);
?>

<div class="mfy-add__site">
	<?php foreach ( $multilify_site_fields as $multilify_site_key => $multilify_site_field ) : ?>
		<?php $multilify_site_input = 'multilify-' . $multilify_site_key . '-' . $multilify_site_id; ?>
		<div class="mfy-field">
			<label class="mfy-label" for="<?php echo esc_attr( $multilify_site_input ); ?>"><?php echo esc_html( $multilify_site_field['label'] ); ?></label>
			<input type="text" class="mfy-input"
					id="<?php echo esc_attr( $multilify_site_input ); ?>"
					name="<?php echo esc_attr( 'lang_' . $multilify_site_key ); ?>"
					value="<?php echo esc_attr( isset( $multilify_site_record[ $multilify_site_key ] ) ? $multilify_site_record[ $multilify_site_key ] : '' ); ?>"
					aria-describedby="<?php echo esc_attr( $multilify_site_input . '-hint' ); ?>">
			<p class="mfy-hint" id="<?php echo esc_attr( $multilify_site_input . '-hint' ); ?>">
				<?php
				if ( '' !== trim( (string) $multilify_site_field['own'] ) ) {
					printf(
						/* translators: %s: the site's own title or tagline from Settings > General. */
						esc_html__( 'Optional. Leave blank to show the site\'s own: %s', 'multilify' ),
						'<bdi>' . esc_html( $multilify_site_field['own'] ) . '</bdi>'
					);
				} else {
					esc_html_e( 'Optional. Leave blank to show the site\'s own.', 'multilify' );
				}
				?>
			</p>
		</div>
	<?php endforeach; ?>
</div>
