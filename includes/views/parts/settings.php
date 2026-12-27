<?php
/**
 * Cards with the plugin's settings: whether the site root redirects by browser
 * language, and whether the data outlives the plugin.
 *
 * Expects $multilify_nonce.
 *
 * @package Multilify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// An absent option means on: sites from before the setting keep their redirect.
$multilify_redirect_on = '0' !== get_option( 'multilify_browser_redirect', '1' );
?>

<div class="mfy-card">
	<h2 class="mfy-card__title"><?php esc_html_e( 'First visit', 'multilify' ); ?></h2>
	<form method="post">
		<?php echo $multilify_nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts. ?>
		<input type="hidden" name="multilify_action" value="save_settings">
		<p>
			<label>
				<input type="checkbox" name="browser_redirect" value="1" aria-describedby="multilify-browser-redirect-hint"<?php checked( $multilify_redirect_on ); ?>>
				<?php esc_html_e( 'Send first-time visitors at the site root to their browser\'s language', 'multilify' ); ?>
			</label>
		</p>
		<p class="mfy-hint" id="multilify-browser-redirect-hint"><?php esc_html_e( 'When this is off, everyone at the site root sees the default language and picks another from the switcher, as Google recommends, and page caches may store the site root again.', 'multilify' ); ?></p>
		<p><button type="submit" class="button"><?php esc_html_e( 'Save', 'multilify' ); ?></button></p>
	</form>
</div>

<div class="mfy-card">
	<h2 class="mfy-card__title"><?php esc_html_e( 'If you delete the plugin', 'multilify' ); ?></h2>
	<form method="post">
		<?php echo $multilify_nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts. ?>
		<input type="hidden" name="multilify_action" value="save_keep_data">
		<p>
			<label>
				<input type="checkbox" name="keep_data" value="1" aria-describedby="multilify-keep-data-hint"<?php checked( get_option( 'multilify_keep_data' ), '1' ); ?>>
				<?php esc_html_e( 'Keep the languages and translations in the database', 'multilify' ); ?>
			</label>
		</p>
		<p class="mfy-hint" id="multilify-keep-data-hint"><?php esc_html_e( 'Deleting Multilify removes them with it. With this on they stay, and installing the plugin again brings them back.', 'multilify' ); ?></p>
		<p><button type="submit" class="button"><?php esc_html_e( 'Save', 'multilify' ); ?></button></p>
	</form>
</div>
