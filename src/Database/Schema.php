<?php
/**
 * KMBK License Engine Database Schema (4 custom tables via dbDelta).
 *
 * @package KMBKLicenseEngine\Database
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Schema {

	public static function create_tables(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();

		$products    = $wpdb->prefix . 'kmbkle_products';
		$licenses    = $wpdb->prefix . 'kmbkle_licenses';
		$activations = $wpdb->prefix . 'kmbkle_activations';
		$logs        = $wpdb->prefix . 'kmbkle_logs';

		$sql_products = "CREATE TABLE {$products} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			slug varchar(100) NOT NULL,
			name varchar(190) NOT NULL,
			key_prefix varchar(20) NOT NULL DEFAULT 'KMBK',
			default_tier varchar(40) NOT NULL DEFAULT 'pro',
			default_max_sites int(11) unsigned NOT NULL DEFAULT 1,
			default_validity_days int(11) unsigned NOT NULL DEFAULT 365,
			entitlements longtext NULL,
			latest_version varchar(40) NOT NULL DEFAULT '1.0.0',
			requires_wp varchar(20) NOT NULL DEFAULT '6.0',
			tested_wp varchar(20) NOT NULL DEFAULT '6.7',
			requires_php varchar(20) NOT NULL DEFAULT '7.4',
			changelog longtext NULL,
			release_file varchar(255) NOT NULL DEFAULT '',
			wc_product_id bigint(20) unsigned NOT NULL DEFAULT 0,
			stripe_price_id varchar(190) NOT NULL DEFAULT '',
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY slug (slug),
			KEY wc_product_id (wc_product_id)
		) {$charset};";

		$sql_licenses = "CREATE TABLE {$licenses} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			license_key varchar(120) NOT NULL,
			product_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_name varchar(190) NOT NULL DEFAULT '',
			customer_email varchar(190) NOT NULL DEFAULT '',
			tier varchar(40) NOT NULL DEFAULT 'pro',
			entitlements longtext NULL,
			status varchar(30) NOT NULL DEFAULT 'active',
			max_sites int(11) unsigned NOT NULL DEFAULT 1,
			order_ref varchar(120) NOT NULL DEFAULT '',
			source varchar(40) NOT NULL DEFAULT 'manual',
			expires_at datetime NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY license_key (license_key),
			KEY product_id (product_id),
			KEY customer_email (customer_email),
			KEY user_id (user_id),
			KEY status (status),
			KEY order_ref (order_ref)
		) {$charset};";

		$sql_activations = "CREATE TABLE {$activations} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			license_id bigint(20) unsigned NOT NULL,
			domain varchar(255) NOT NULL,
			instance_id varchar(120) NOT NULL DEFAULT '',
			software_version varchar(40) NOT NULL DEFAULT '',
			ip_address varchar(64) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'active',
			activated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			last_check_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY license_id (license_id),
			KEY domain (domain),
			KEY status (status)
		) {$charset};";

		$sql_logs = "CREATE TABLE {$logs} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			license_id bigint(20) unsigned NOT NULL DEFAULT 0,
			event varchar(60) NOT NULL,
			domain varchar(255) NOT NULL DEFAULT '',
			ip_address varchar(64) NOT NULL DEFAULT '',
			result varchar(30) NOT NULL DEFAULT 'ok',
			message varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY license_id (license_id),
			KEY event (event),
			KEY created_at (created_at)
		) {$charset};";

		dbDelta( $sql_products );
		dbDelta( $sql_licenses );
		dbDelta( $sql_activations );
		dbDelta( $sql_logs );
	}
}
