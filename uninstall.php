<?php
/**
 * Uninstall Multilify.
 *
 * Removes every option, translation meta row and index the plugin created, on
 * each site that did not ask to keep them.
 * Only runs when the user deletes the plugin from the WordPress admin.
 *
 * @package Multilify
 */

// Exit if not called by WordPress during uninstall.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove all Multilify data from a single site.
 */
function multilify_uninstall_site() {
	global $wpdb;

	// The owner chose to keep it, and a reinstall finds everything as it was.
	if ( '1' === get_option( 'multilify_keep_data' ) ) {
		return;
	}

	// Translation meta is keyed by language, so match the shared prefix. A site
	// with a large postmeta table would hold the table for the length of one
	// unbounded DELETE, so the rows go in batches instead.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
	do {
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s LIMIT %d",
				$wpdb->esc_like( '_multilang_' ) . '%',
				2000
			)
		);
	} while ( $deleted > 0 );

	// Translated term names and descriptions use the same prefix.
	do {
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->termmeta} WHERE meta_key LIKE %s LIMIT %d",
				$wpdb->esc_like( '_multilang_' ) . '%',
				2000
			)
		);
	} while ( $deleted > 0 );

	// Drop the lookup index added by maybe_create_db_indexes().
	$index_exists = $wpdb->get_var(
		$wpdb->prepare(
			'SELECT COUNT(1) FROM INFORMATION_SCHEMA.STATISTICS
			WHERE table_schema = DATABASE()
			AND table_name = %s
			AND index_name = %s',
			$wpdb->postmeta,
			'multilify_slug_lookup'
		)
	);

	if ( $index_exists ) {
		// Index name is a fixed literal, so there is nothing to interpolate unsafely.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( "ALTER TABLE {$wpdb->postmeta} DROP INDEX multilify_slug_lookup" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.SchemaChange
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching

	delete_option( 'multilify_languages' );
	delete_option( 'multilify_default_language' );
	delete_option( 'multilify_db_indexes_created' );
	delete_option( 'multilify_flush_rewrite_rules' );
	delete_option( 'multilify_version' );
	delete_option( 'multilify_browser_redirect' );
	delete_option( 'multilify_keep_data' );
	// The flush flag was a transient before 1.5.0.
	delete_transient( 'multilify_flush_rewrite_rules' );
}

if ( is_multisite() ) {
	$multilify_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $multilify_site_ids as $multilify_site_id ) {
		switch_to_blog( $multilify_site_id );
		multilify_uninstall_site();
		restore_current_blog();
	}
} else {
	multilify_uninstall_site();
}

// The rows went with SQL, past the meta cache, so a persistent object cache
// still held them and a reinstall read the old translations back.
if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
	// Called by name because the function arrived in WordPress 6.1 and the check above guards it.
	$multilify_flushed = true;

	foreach ( array( 'post_meta', 'term_meta', 'multilify' ) as $multilify_group ) {
		$multilify_flushed = call_user_func( 'wp_cache_flush_group', $multilify_group ) && $multilify_flushed;
	}

	// A cache that reports support can still refuse a group, such as one set as unflushable.
	if ( ! $multilify_flushed ) {
		wp_cache_flush();
	}
} else {
	wp_cache_flush();
}
