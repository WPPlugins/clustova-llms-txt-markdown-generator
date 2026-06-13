<?php
/**
 * Uninstall handler.
 *
 * Fired when the plugin is deleted via WP admin.
 * Cleans up options, transients, and post meta.
 * Must use the WP_UNINSTALL_PLUGIN constant (not ABSPATH) as the guard.
 *
 * @package Clustova_LLMs_Txt_Markdown_Generator
 * @since   1.0.0
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$clst_option_name = 'clustova_llms_txt_options';

// Delete main options.
delete_option( $clst_option_name );
delete_site_option( $clst_option_name ); // Multisite safety.

// Delete transients used for caching.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup only.
global $wpdb;
$clst_transients = $wpdb->get_col(
	$wpdb->prepare(
		"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		'_transient_clst_llms_%',
		'_transient_timeout_clst_llms_%'
	)
);
if ( $clst_transients ) {
	foreach ( $clst_transients as $clst_transient ) {
		$clst_key = str_replace( '_transient_timeout_', '', str_replace( '_transient_', '', $clst_transient ) );
		delete_transient( $clst_key );
	}
}
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

// Clean up post meta (hidden keys start with _clst_ or clst_ for compatibility).
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup only.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s OR meta_key LIKE %s",
		'_clst_%',
		'clst_%'
	)
);
// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

// Flush any remaining rewrite rules on uninstall (best effort).
flush_rewrite_rules();
