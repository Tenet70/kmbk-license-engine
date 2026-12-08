<?php
/**
 * KeyForge Service Container & Bootstrapper (Free Core).
 *
 * @package KeyForge
 */

declare(strict_types=1);

namespace KeyForge;

use KeyForge\Admin\AdminMenu;
use KeyForge\Api\RestController;
use KeyForge\Database\ActivationRepository;
use KeyForge\Database\LicenseRepository;
use KeyForge\Database\ProductRepository;
use KeyForge\Database\Schema;
use KeyForge\Emails\LicenseMailer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {

	/**
	 * Maximum license keys & active license uses allowed in KeyForge Free.
	 * KeyForge Pro unlocks unlimited licenses and activations.
	 */
	public const FREE_LICENSE_LIMIT = 3;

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

		if ( get_option( 'keyforge_db_version' ) !== KEYFORGE_DB_VERSION ) {
			Schema::create_tables();
			update_option( 'keyforge_db_version', KEYFORGE_DB_VERSION );
		}

		$this->products    = new ProductRepository();
		$this->licenses    = new LicenseRepository();
		$this->activations = new ActivationRepository();
		$this->mailer      = new LicenseMailer( $this->products );

		// Daily maintenance: expire overdue licenses & prune old logs (>90 days).
		add_action( 'keyforge_daily_maintenance', array( $this->licenses, 'expire_overdue' ) );
		add_action( 'keyforge_daily_maintenance', array( $this->activations, 'prune_old_logs' ) );

		// Core REST API endpoints (/activate, /deactivate, /verify).
		( new RestController( $this->products, $this->licenses, $this->activations ) )->register_hooks();

		// Admin UI.
		if ( is_admin() ) {
			( new AdminMenu( $this->products, $this->licenses, $this->activations, $this->mailer ) )->register_hooks();
		}

		do_action( 'keyforge_loaded', $this );
	}

	/**
	 * Whether KeyForge Pro add-on is installed and holding an active license.
	 */
	public function is_pro(): bool {
		return (bool) apply_filters( 'keyforge_is_pro_active', false );
	}

	/**
	 * Check whether a specific Pro feature module is unlocked.
	 */
	public function has_feature( string $feature ): bool {
		return (bool) apply_filters( 'keyforge_has_feature', false, sanitize_key( $feature ) );
	}

	/**
	 * Maximum licenses / active license uses allowed on this installation.
	 * Returns 0 (unlimited) when KeyForge Pro is active.
	 */
	public function get_license_limit(): int {
		if ( $this->is_pro() ) {
			return 0;
		}
		return max( 1, (int) apply_filters( 'keyforge_free_license_limit', self::FREE_LICENSE_LIMIT ) );
	}

	/**
	 * Remaining license key slots available on Free edition, or null when unlimited (Pro).
	 */
	public function get_remaining_licenses(): ?int {
		$limit = $this->get_license_limit();
		if ( $limit <= 0 ) {
			return null;
		}
		return max( 0, $limit - $this->licenses->count() );
	}

	/**
	 * Whether the Free edition license key creation cap has been reached.
	 */
	public function is_license_limit_reached(): bool {
		$limit = $this->get_license_limit();
		return $limit > 0 && $this->licenses->count() >= $limit;
	}

	/**
	 * Whether the Free edition active license use (domain activation) cap has been reached.
	 */
	public function is_activation_limit_reached(): bool {
		$limit = $this->get_license_limit();
		return $limit > 0 && $this->activations->count_all_active() >= $limit;
	}

	/**
	 * Retrieve a setting value with default fallback.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Default fallback.
	 * @return mixed
	 */
	public function get_setting( string $key, $default = '' ) {
		$settings = get_option( 'keyforge_settings', array() );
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
