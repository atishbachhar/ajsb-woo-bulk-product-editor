<?php
/**
 * Remove plugin data on uninstall. Products themselves are not touched.
 *
 * @package AJSB_BPE
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Options.
foreach ( array( 'ajsb_bpe_settings', 'ajsb_bpe_db_version', 'ajsb_bpe_shared_presets' ) as $ajsb_bpe_option ) {
	delete_option( $ajsb_bpe_option );
}

// Per-user preferences and saved filters.
delete_metadata( 'user', 0, 'ajsb_bpe_prefs', '', true );
delete_metadata( 'user', 0, 'ajsb_bpe_filter_presets', '', true );

// Change history table.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}ajsb_bpe_history" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange

// Cached counters and job state.
delete_transient( 'ajsb_bpe_insights' );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_ajsb\_bpe\_job\_%' OR option_name LIKE '\_transient\_timeout\_ajsb\_bpe\_job\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

// Capability.
foreach ( wp_roles()->role_objects as $ajsb_bpe_role ) {
	$ajsb_bpe_role->remove_cap( 'ajsb_bpe_use_editor' );
}

// Working files (exports, uploaded imports).
$ajsb_bpe_upload = wp_upload_dir( null, false );
$ajsb_bpe_dir    = trailingslashit( $ajsb_bpe_upload['basedir'] ) . 'ajsb-bpe';
if ( is_dir( $ajsb_bpe_dir ) ) {
	foreach ( array_diff( (array) scandir( $ajsb_bpe_dir ), array( '.', '..' ) ) as $ajsb_bpe_file ) {
		if ( is_file( $ajsb_bpe_dir . '/' . $ajsb_bpe_file ) ) {
			wp_delete_file( $ajsb_bpe_dir . '/' . $ajsb_bpe_file );
		}
	}
	@rmdir( $ajsb_bpe_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
}

wp_clear_scheduled_hook( 'ajsb_bpe_daily_cleanup' );
