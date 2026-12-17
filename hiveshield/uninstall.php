<?php
/**
 * Uninstall HiveShield.
 *
 * By default all data is kept, so blocked people stay blocked. Data is only
 * removed when "Delete data on uninstall" is ticked in the settings.
 *
 * @package HiveShield
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$settings = get_option( 'hiveshield_settings', array() );

if ( empty( $settings['delete_data'] ) ) {
	return;
}

global $wpdb;

// Bring back anything HiveShield still hides, since blocking stops being enforced.
$hidden = $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ('_hiveshield_prev_status', '_hiveshield_report_prev_status')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

foreach ( array_unique( $hidden ) as $post_id ) {
	$prev = get_post_meta( $post_id, '_hiveshield_prev_status', true );

	if ( ! $prev ) {
		$prev = get_post_meta( $post_id, '_hiveshield_report_prev_status', true );
	}

	if ( in_array( $prev, array( 'publish', 'pending' ), true ) && 'draft' === get_post_status( $post_id ) ) {
		wp_update_post(
			array(
				'ID'          => (int) $post_id,
				'post_status' => $prev,
			)
		);
	}
}

$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ('_hiveshield_prev_status', '_hiveshield_report_prev_status', '_hiveshield_auto_hidden')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key = '_hiveshield_block_id'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

foreach ( array( 'blocks', 'identifiers', 'reports', 'log' ) as $table ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}hiveshield_{$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

delete_option( 'hiveshield_settings' );
delete_option( 'hiveshield_salt' );
delete_option( 'hiveshield_db_version' );
delete_option( 'hiveshield_last_digest' );
wp_clear_scheduled_hook( 'hiveshield_daily' );
