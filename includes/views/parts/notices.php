<?php
/**
 * Notices after a language action: saved, or why it did not go through.
 *
 * @package Multilify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>

<?php
if ( isset( $_GET['multilify_updated'] ) && '1' === $_GET['multilify_updated'] ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flag the action handler adds to its redirect, it only picks a notice.
	?>
	<div class="notice notice-success is-dismissible">
		<p><?php esc_html_e( 'Changes saved.', 'multilify' ); ?></p>
	</div>
<?php endif; ?>

<?php
if ( isset( $_GET['multilify_error'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only error code the action handler adds to its redirect, it only picks a notice.
	$multilify_error = sanitize_key( wp_unslash( $_GET['multilify_error'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Same read-only error code, mapped to a fixed message below.
	?>
	<div class="notice notice-error is-dismissible">
		<p><?php echo esc_html( $this->get_error_message( $multilify_error ) ); ?></p>
	</div>
<?php endif; ?>
