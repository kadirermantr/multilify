<?php
/**
 * The less frequent actions of a language, behind a "more" button.
 *
 * Expects $multilify_code, $multilify_name and $multilify_nonce. Not drawn for
 * the default language, which can be neither deleted nor made default again.
 *
 * @package Multilify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>

<button type="button" class="mfy-iconbtn" popovertarget="mfy-menu-<?php echo esc_attr( $multilify_code ); ?>"
		aria-label="<?php echo esc_attr( sprintf( /* translators: %s: language name. */ __( 'More actions for %s', 'multilify' ), $multilify_name ) ); ?>">
	<span class="dashicons dashicons-ellipsis" aria-hidden="true"></span>
</button>
<div class="mfy-menu" id="mfy-menu-<?php echo esc_attr( $multilify_code ); ?>" popover>
	<?php // Confirmed first: the entries' own text is then read as this language, and the old default's pages drop out of search under their old addresses. ?>
	<form method="post" data-multilify-confirm
			data-confirm-title="<?php echo esc_attr( sprintf( /* translators: %s: language name. */ __( 'Make %s the default language?', 'multilify' ), $multilify_name ) ); ?>"
			data-confirm-body="<?php esc_attr_e( 'Make a language the default only if your posts and pages are written in it. It is served without a prefix, the current default moves under its own prefix, and search engines drop the pages they know under the old addresses.', 'multilify' ); ?>"
			data-confirm-cancel="<?php esc_attr_e( 'Cancel', 'multilify' ); ?>"
			data-confirm-button="<?php esc_attr_e( 'Make default', 'multilify' ); ?>">
		<?php echo $multilify_nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts. ?>
		<input type="hidden" name="multilify_action" value="set_default">
		<input type="hidden" name="default_language" value="<?php echo esc_attr( $multilify_code ); ?>">
		<button type="submit" class="mfy-menu__item"><?php esc_html_e( 'Make default', 'multilify' ); ?></button>
	</form>
	<form method="post" data-multilify-confirm data-language="<?php echo esc_attr( $multilify_name ); ?>">
		<?php echo $multilify_nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts. ?>
		<input type="hidden" name="multilify_action" value="delete_language">
		<input type="hidden" name="lang_code" value="<?php echo esc_attr( $multilify_code ); ?>">
		<button type="submit" class="mfy-menu__item mfy-menu__item--danger"><?php esc_html_e( 'Delete', 'multilify' ); ?></button>
	</form>
</div>
