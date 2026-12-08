<?php
/**
 * Plugin Activation & Deactivation Handler.
 *
 * @package KeyForge
 */

declare(strict_types=1);

namespace KeyForge;

use KeyForge\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Activator {

	public static function activate(): void {
		Schema::create_tables();
		self::seed_default_options();

		if ( ! wp_next_scheduled( 'keyforge_daily_maintenance' ) ) {
			wp_schedule_event( time(), 'daily', 'keyforge_daily_maintenance' );
		}

		update_option( 'keyforge_version', KEYFORGE_VERSION );
		update_option( 'keyforge_db_version', KEYFORGE_DB_VERSION );
		flush_rewrite_rules();
	}

	public static function deactivate(): void {
		$ts = wp_next_scheduled( 'keyforge_daily_maintenance' );
		if ( $ts ) {
			wp_unschedule_event( $ts, 'keyforge_daily_maintenance' );
		}
		flush_rewrite_rules();
	}

	private static function seed_default_options(): void {
		if ( false !== get_option( 'keyforge_settings' ) ) {
			return;
		}

		add_option(
			'keyforge_settings',
			array(
				'api_secret_key'           => 'kf_live_' . wp_generate_password( 32, false, false ),
				'key_prefix'               => 'KF',
				'rate_limit_per_minute'    => 60,
				'enable_woocommerce'       => 1,
				'revoke_on_wc_refund'      => 1,
				'stripe_webhook_secret'    => '',
				'paypal_webhook_token'     => '',
				'send_delivery_email'      => 1,
				'email_from_name'          => get_bloginfo( 'name' ),
				'email_from_address'       => get_option( 'admin_email' ),
				'email_subject'            => __( 'Your {product_name} License Key', 'keyforge' ),
				'email_body'               => __( "Hi {customer_name},\n\nThank you for purchasing {product_name} ({tier})!\n\nLicense Key: {license_key}\nMax Sites: {max_sites}\nExpires: {expires_at}\n\nManage your licenses and download the latest version anytime:\n{portal_url}\n\nBest,\n{site_name}", 'keyforge' ),
				'portal_page_id'           => 0,
				'delete_data_on_uninstall' => 0,
			)
		);
	}
}
