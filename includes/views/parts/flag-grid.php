<?php
/**
 * The flag grid of the add and edit dialogs, kept in step with the flag field by the script.
 *
 * Expects $multilify_flags (the flags offered), $multilify_taken (flag => name of
 * the language that shows it) and $multilify_flag_value (the flag in the field).
 *
 * @package Multilify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>

<div class="multilify-flagpicker__grid" role="radiogroup" aria-label="<?php esc_attr_e( 'Flag', 'multilify' ); ?>">
	<?php // The emoji is the option's name: a screen reader reads a flag as its country, where the key it was filed under named a language. ?>
	<?php foreach ( $multilify_flags as $multilify_flag_emoji ) : ?>
		<button type="button"
				class="multilify-flagpicker__option<?php echo ( $multilify_flag_emoji === $multilify_flag_value ) ? ' is-selected' : ''; ?>"
				role="radio"
				aria-checked="<?php echo ( $multilify_flag_emoji === $multilify_flag_value ) ? 'true' : 'false'; ?>"
				data-flag="<?php echo esc_attr( $multilify_flag_emoji ); ?>"
				<?php if ( isset( $multilify_taken[ $multilify_flag_emoji ] ) ) : ?>
					disabled
					title="<?php echo esc_attr( sprintf( /* translators: %s: language name. */ __( 'Used by %s', 'multilify' ), $multilify_taken[ $multilify_flag_emoji ] ) ); ?>"
				<?php endif; ?>>
			<span><?php echo esc_html( $multilify_flag_emoji ); ?></span>
		</button>
	<?php endforeach; ?>
</div>
