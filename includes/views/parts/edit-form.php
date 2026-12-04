<?php
/**
 * Dialog that renames a language or changes its flag, site title or tagline, opened from its Edit button.
 *
 * Expects $languages, $default_language, $multilify_language, $multilify_code, $multilify_name, $multilify_flags and $multilify_nonce.
 *
 * @package Multilify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Flags other languages show: two languages with one flag look the same in the switcher.
$multilify_taken = array();

foreach ( $languages as $multilify_other ) {
	if ( $multilify_other['code'] !== $multilify_code && '' !== (string) $multilify_other['flag'] ) {
		$multilify_taken[ $multilify_other['flag'] ] = '' !== trim( (string) $multilify_other['name'] ) ? $multilify_other['name'] : $multilify_other['code'];
	}
}
?>

<dialog class="mfy-add mfy-edit" id="multilify-edit-<?php echo esc_attr( $multilify_code ); ?>"
		aria-labelledby="multilify-edit-title-<?php echo esc_attr( $multilify_code ); ?>" data-multilify-edit>
	<form method="post" class="multilify-editform">
		<?php echo $multilify_nonce; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts. ?>
		<input type="hidden" name="multilify_action" value="edit_language">
		<input type="hidden" name="lang_code" value="<?php echo esc_attr( $multilify_code ); ?>">

		<header class="mfy-add__head">
			<h2 id="multilify-edit-title-<?php echo esc_attr( $multilify_code ); ?>">
				<?php echo esc_html( sprintf( /* translators: %s: language name. */ __( 'Edit %s', 'multilify' ), $multilify_name ) ); ?>
			</h2>
			<button type="button" class="mfy-iconbtn" data-multilify-edit-close aria-label="<?php esc_attr_e( 'Cancel', 'multilify' ); ?>">
				<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
			</button>
		</header>

		<?php // Laid out like the add dialog; the flag grid under the fields keeps the flag field in step. ?>
		<div class="mfy-add__body" data-multilify-flagpicker>
			<div class="mfy-add__fields">
				<div class="mfy-field">
					<label class="mfy-label" for="multilify-edit-code-<?php echo esc_attr( $multilify_code ); ?>"><?php esc_html_e( 'Language code', 'multilify' ); ?></label>
					<input type="text" class="mfy-input mfy-input--mono"
							id="multilify-edit-code-<?php echo esc_attr( $multilify_code ); ?>"
							value="<?php echo esc_attr( $multilify_code ); ?>"
							aria-describedby="multilify-edit-code-hint-<?php echo esc_attr( $multilify_code ); ?>"
							disabled>
					<p class="mfy-hint" id="multilify-edit-code-hint-<?php echo esc_attr( $multilify_code ); ?>"><?php esc_html_e( 'The code cannot be changed: your translations are stored under it.', 'multilify' ); ?></p>
				</div>
				<div class="mfy-field">
					<label class="mfy-label" for="multilify-edit-name-<?php echo esc_attr( $multilify_code ); ?>"><?php esc_html_e( 'Language name', 'multilify' ); ?></label>
					<input type="text" class="mfy-input"
							id="multilify-edit-name-<?php echo esc_attr( $multilify_code ); ?>"
							name="lang_name"
							value="<?php echo esc_attr( $multilify_language['name'] ); ?>">
				</div>
				<div class="mfy-field mfy-field--flag">
					<label class="mfy-label" for="multilify-edit-flag-<?php echo esc_attr( $multilify_code ); ?>"><?php esc_html_e( 'Flag', 'multilify' ); ?></label>
					<input type="text" class="mfy-input mfy-input--flag"
							id="multilify-edit-flag-<?php echo esc_attr( $multilify_code ); ?>"
							name="lang_flag"
							value="<?php echo esc_attr( $multilify_language['flag'] ); ?>"
							maxlength="10"
							aria-describedby="multilify-edit-flag-hint-<?php echo esc_attr( $multilify_code ); ?>"
							data-multilify-flaginput>
				</div>
				<p class="mfy-hint mfy-add__flaghint" id="multilify-edit-flag-hint-<?php echo esc_attr( $multilify_code ); ?>"><?php esc_html_e( 'Pick a flag, or type any emoji. Screen readers skip it.', 'multilify' ); ?></p>
			</div>

			<?php
			$multilify_flag_value = $multilify_language['flag'];
			require __DIR__ . '/flag-grid.php';

			// The default language shows the site's own title and tagline, set
			// under Settings > General, so its dialog has no fields for them.
			if ( $multilify_code !== $default_language ) {
				$multilify_site_id     = $multilify_code;
				$multilify_site_record = $multilify_language;
				require __DIR__ . '/site-fields.php';
			}
			?>
		</div>

		<footer class="mfy-add__foot">
			<button type="button" class="button" data-multilify-edit-close><?php esc_html_e( 'Cancel', 'multilify' ); ?></button>
			<?php // Enabled by the script once a field differs from what is saved. ?>
			<button type="submit" class="button button-primary" data-multilify-edit-save disabled><?php esc_html_e( 'Save language', 'multilify' ); ?></button>
		</footer>
	</form>
</dialog>
