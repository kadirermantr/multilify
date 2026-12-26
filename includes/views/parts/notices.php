<?php
/**
 * Notices: whether language addresses can work, and what the last action did.
 *
 * Expects $added and $translate_url.
 *
 * @package Multilify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The words of the Site Health check, so the two never disagree.
$multilify_permalinks = $this->site_health_permalinks_test();
?>

<?php if ( 'good' !== $multilify_permalinks['status'] ) : ?>
	<div class="notice notice-error">
		<?php echo wp_kses_post( $multilify_permalinks['description'] . $multilify_permalinks['actions'] ); ?>
	</div>
<?php endif; ?>

<?php
// Under plain permalinks the language has no address to name: the screen says
// so above, and the plain notice below is the true one.
if ( $added && 'good' === $multilify_permalinks['status'] ) :
	$multilify_name = '' !== trim( (string) $added['name'] ) ? $added['name'] : $added['code'];
	?>
	<div class="notice notice-success is-dismissible">
		<p>
			<?php
			printf(
				/* translators: 1: language name, 2: address of the language's home, such as example.com/de/. */
				esc_html__( '%1$s was added, at %2$s. Your pages are unchanged: they show the original there until you translate them.', 'multilify' ),
				esc_html( $multilify_name ),
				esc_html( preg_replace( '#^https?://#', '', $this->get_language_url( $added['code'] ) ) )
			);
			?>
			<?php if ( '' !== $translate_url ) : ?>
				<a href="<?php echo esc_url( $translate_url ); ?>"><?php esc_html_e( 'Translate a page', 'multilify' ); ?></a>
			<?php endif; ?>
		</p>
	</div>
<?php endif; ?>

<?php
if ( ( $added && 'good' !== $multilify_permalinks['status'] ) || ( isset( $_GET['multilify_updated'] ) && '1' === $_GET['multilify_updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flag the action handler adds to its redirect, it only picks a notice.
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
