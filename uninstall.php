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

$keyforge_settings = get_option( 'keyforge_settings', array() );
if ( empty( $keyforge_settings['delete_data_on_uninstall'] ) ) {
	return;
}

global $wpdb;

$keyforge_tables = array(
	$wpdb->prefix . 'kf_logs',
	$wpdb->prefix . 'kf_activations',
	$wpdb->prefix . 'kf_licenses',
	$wpdb->prefix . 'kf_products',
);

foreach ( $keyforge_tables as $keyforge_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing custom plugin tables during uninstall.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $keyforge_table ) );
}

delete_option( 'keyforge_settings' );
delete_option( 'keyforge_db_version' );
delete_option( 'keyforge_version' );
