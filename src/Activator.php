<?php
/**
 * Plugin Activation & Deactivation Handler.
 *
 * @package KMBKLicenseEngine
 */

declare(strict_types=1);

namespace KMBKLicenseEngine;

use KMBKLicenseEngine\Database\Schema;
use KMBKLicenseEngine\Security\CryptoSigner;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Activator {

	public static function activate(): void {
		Schema::create_tables();
		CryptoSigner::get_keys();
		self::seed_default_options();

		if ( ! wp_next_scheduled( 'kmbk_license_engine_daily_maintenance' ) ) {
			wp_schedule_event( time(), 'daily', 'kmbk_license_engine_daily_maintenance' );
		}
		if ( ! wp_next_scheduled( 'kmbkle_prune_api_logs' ) ) {
			wp_schedule_event( time(), 'daily', 'kmbkle_prune_api_logs' );
		}

		update_option( 'kmbk_license_engine_version', KMBK_LICENSE_ENGINE_VERSION );
		update_option( 'kmbk_license_engine_db_version', KMBK_LICENSE_ENGINE_DB_VERSION );
		flush_rewrite_rules();
	}

	public static function deactivate(): void {
		$ts = wp_next_scheduled( 'kmbk_license_engine_daily_maintenance' );
		if ( $ts ) {
			wp_unschedule_event( $ts, 'kmbk_license_engine_daily_maintenance' );
		}
		$prune_ts = wp_next_scheduled( 'kmbkle_prune_api_logs' );
		if ( $prune_ts ) {
			wp_unschedule_event( $prune_ts, 'kmbkle_prune_api_logs' );
		}
		flush_rewrite_rules();
	}

	private static function seed_default_options(): void {
		$defaults = array(
			'api_secret_key'           => 'kmbkle_live_' . wp_generate_password( 32, false, false ),
			'key_prefix'               => 'KMBK',
			'rate_limit_per_minute'    => 60,
			'expiry_grace_days'        => 14,
			'expiry_free_fallback'     => 1,
			'exempt_staging_domains'   => 1,
			'custom_staging_patterns'  => '',
			'blocked_domains_ips'      => '',
			'trust_proxy_headers'      => 0,
			'api_log_retention_days'   => 30,
			'skip_ok_verify_logs'      => 0,
			'enable_woocommerce'       => 1,
			'revoke_on_wc_refund'      => 1,
			'stripe_webhook_secret'    => '',
			'paypal_webhook_token'     => '',
			'paypal_client_id'         => '',
			'paypal_client_secret'     => '',
			'paypal_webhook_id'        => '',
			'paypal_sandbox'           => 0,
			'send_delivery_email'      => 1,
			'enable_expiry_reminders'  => 1,
			'reminder_schedule_days'   => '30, 7, 0, -7',
			'reminder_email_subject'   => __( 'Action Required: Your {product_name} License ({days_remaining})', 'kmbk-license-engine' ),
			'reminder_email_body'      => __( "Hi {customer_name},\n\nThis is a reminder about your {product_name} ({tier}) license key:\n\nLicense Key: {license_key}\nExpires: {expires_at}\nStatus: {days_remaining}\n\nRenew now to keep receiving updates and Pro features:\n{renewal_url}\n\nManage your licenses anytime:\n{portal_url}\n\nBest,\n{site_name}", 'kmbk-license-engine' ),
			'email_from_name'          => get_bloginfo( 'name' ),
			'email_from_address'       => get_option( 'admin_email' ),
			'email_subject'            => __( 'Your {product_name} License Key', 'kmbk-license-engine' ),
			'email_body'               => __( "Hi {customer_name},\n\nThank you for purchasing {product_name} ({tier})!\n\nLicense Key: {license_key}\nMax Sites: {max_sites}\nExpires: {expires_at}\n\nManage your licenses and download the latest version anytime:\n{portal_url}\n\nBest,\n{site_name}", 'kmbk-license-engine' ),
			'portal_page_id'           => 0,
			'delete_data_on_uninstall' => 0,
		);

		$existing = get_option( 'kmbk_license_engine_settings' );
		if ( false === $existing || ! is_array( $existing ) ) {
			add_option( 'kmbk_license_engine_settings', $defaults );
			return;
		}

		update_option( 'kmbk_license_engine_settings', array_merge( $defaults, $existing ) );
	}
}
