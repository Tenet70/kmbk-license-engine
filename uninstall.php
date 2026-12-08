<?php
/**
 * Optional clean uninstall for KeyForge.
 *
 * @package KeyForge
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$settings = get_option( 'keyforge_settings', array() );
if ( empty( $settings['delete_data_on_uninstall'] ) ) {
	return;
}

global $wpdb;

$tables = array(
	$wpdb->prefix . 'kf_logs',
	$wpdb->prefix . 'kf_activations',
	$wpdb->prefix . 'kf_licenses',
	$wpdb->prefix . 'kf_products',
);

foreach ( $tables as $table ) {
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
}

delete_option( 'keyforge_settings' );
delete_option( 'keyforge_db_version' );
delete_option( 'keyforge_version' );
