<?php
/**
 * KMBK License Engine Service Container & Bootstrapper (Free Core).
 *
 * @package KMBKLicenseEngine
 */

declare(strict_types=1);

namespace KMBKLicenseEngine;

use KMBKLicenseEngine\Admin\AdminMenu;
use KMBKLicenseEngine\Api\RestController;
use KMBKLicenseEngine\Database\ActivationRepository;
use KMBKLicenseEngine\Database\LicenseRepository;
use KMBKLicenseEngine\Database\ProductRepository;
use KMBKLicenseEngine\Database\Schema;
use KMBKLicenseEngine\Emails\LicenseMailer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {

	private static ?Plugin $instance = null;
	private bool $booted             = false;

	public ProductRepository $products;
	public LicenseRepository $licenses;
	public ActivationRepository $activations;
	public LicenseMailer $mailer;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		if ( get_option( 'kmbk_license_engine_db_version' ) !== KMBK_LICENSE_ENGINE_DB_VERSION ) {
			Schema::create_tables();
			update_option( 'kmbk_license_engine_db_version', KMBK_LICENSE_ENGINE_DB_VERSION );
		}

		$this->products    = new ProductRepository();
		$this->licenses    = new LicenseRepository();
		$this->activations = new ActivationRepository();
		$this->mailer      = new LicenseMailer( $this->products );

		// Daily maintenance: expire overdue licenses & prune old logs (>90 days).
		add_action( 'kmbk_license_engine_daily_maintenance', array( $this->licenses, 'expire_overdue' ) );
		add_action( 'kmbk_license_engine_daily_maintenance', array( $this->activations, 'prune_old_logs' ) );

		// Core REST API endpoints (/activate, /deactivate, /verify).
		( new RestController( $this->products, $this->licenses, $this->activations ) )->register_hooks();

		// Admin UI.
		if ( is_admin() ) {
			( new AdminMenu( $this->products, $this->licenses, $this->activations, $this->mailer ) )->register_hooks();
		}

		do_action( 'kmbk_license_engine_loaded', $this );
	}

	/**
	 * Whether KMBK License Engine Pro add-on is installed and holding an active license.
	 */
	public function is_pro(): bool {
		return (bool) apply_filters( 'kmbk_license_engine_is_pro_active', false );
	}

	/**
	 * Check whether a specific Pro feature module is unlocked.
	 */
	public function has_feature( string $feature ): bool {
		return (bool) apply_filters( 'kmbk_license_engine_has_feature', false, sanitize_key( $feature ) );
	}

	/**
	 * Retrieve a setting value with default fallback.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Default fallback.
	 * @return mixed
	 */
	public function get_setting( string $key, $default = '' ) {
		$settings = get_option( 'kmbk_license_engine_settings', array() );
		return ( is_array( $settings ) && array_key_exists( $key, $settings ) ) ? $settings[ $key ] : $default;
	}

	/**
	 * Customer portal page URL (falls back to site home URL when no portal page is assigned).
	 */
	public function get_portal_url(): string {
		$page_id = (int) $this->get_setting( 'portal_page_id', 0 );
		if ( $page_id > 0 && get_permalink( $page_id ) ) {
			return (string) get_permalink( $page_id );
		}
		return home_url( '/' );
	}

	/**
	 * Build standard JSON response payload for a verified/activated license.
	 *
	 * @return array<string, mixed>
	 */
	public function build_license_payload( object $license, object $product, string $domain = '' ): array {
		return array(
			'valid'        => true,
			'license_key'  => $license->license_key,
			'product'      => $product->slug,
			'product_name' => $product->name,
			'tier'         => $license->tier,
			'entitlements' => $license->entitlements,
			'status'       => $license->status,
			'domain'       => $domain,
			'activations'  => $this->activations->count_active_for_license( $license->id ),
			'max_sites'    => $license->max_sites,
			'expires_at'   => $license->expires_at,
			'checked_at'   => gmdate( 'c' ),
		);
	}

	/**
	 * Normalize a domain or URL to canonical lowercase host (strips http/https, www., path, port).
	 */
	public static function normalize_domain( string $input ): string {
		$input = trim( strtolower( $input ) );
		if ( '' === $input ) {
			return '';
		}

		if ( false === strpos( $input, '://' ) ) {
			$input = 'https://' . $input;
		}

		$host = (string) wp_parse_url( $input, PHP_URL_HOST );
		$host = preg_replace( '/^www\./', '', $host );
		return sanitize_text_field( (string) $host );
	}

	/**
	 * Return client IP address safely.
	 */
	public static function get_client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}
}
