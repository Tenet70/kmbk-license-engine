<?php
/**
 * Optional clean uninstall for KMBK License Engine.
 *
 * @package KMBKLicenseEngine
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$kmbk_license_engine_settings = get_option( 'kmbk_license_engine_settings', array() );
if ( empty( $kmbk_license_engine_settings['delete_data_on_uninstall'] ) ) {
	return;
}

global $wpdb;

$kmbk_license_engine_tables = array(
	$wpdb->prefix . 'kmbkle_telemetry',
	$wpdb->prefix . 'kmbkle_releases',
	$wpdb->prefix . 'kmbkle_logs',
	$wpdb->prefix . 'kmbkle_activations',
	$wpdb->prefix . 'kmbkle_licenses',
	$wpdb->prefix . 'kmbkle_products',
);

foreach ( $kmbk_license_engine_tables as $kmbk_license_engine_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing custom plugin tables during uninstall.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $kmbk_license_engine_table ) );
}

delete_option( 'kmbk_license_engine_settings' );
delete_option( 'kmbk_license_engine_signing_keys' );
delete_option( 'kmbk_license_engine_outbound_webhooks' );
delete_option( 'kmbk_license_engine_github_configs' );
delete_option( 'kmbk_license_engine_db_version' );
delete_option( 'kmbk_license_engine_version' );
