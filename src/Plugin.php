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
use KMBKLicenseEngine\Cli\WpCliCommands;
use KMBKLicenseEngine\Database\ActivationRepository;
use KMBKLicenseEngine\Database\LicenseRepository;
use KMBKLicenseEngine\Database\ProductRepository;
use KMBKLicenseEngine\Database\ReleaseRepository;
use KMBKLicenseEngine\Database\Schema;
use KMBKLicenseEngine\Emails\LicenseMailer;
use KMBKLicenseEngine\Security\CryptoSigner;
use KMBKLicenseEngine\Security\DomainHelper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {

	private static ?Plugin $instance = null;
	private bool $booted             = false;

	public ProductRepository $products;
	public LicenseRepository $licenses;
	public ActivationRepository $activations;
	public ReleaseRepository $releases_repo;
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
			CryptoSigner::get_keys();
			update_option( 'kmbk_license_engine_db_version', KMBK_LICENSE_ENGINE_DB_VERSION );
		}

		$this->products      = new ProductRepository();
		$this->licenses      = new LicenseRepository();
		$this->activations   = new ActivationRepository();
		$this->releases_repo = new ReleaseRepository();
		$this->mailer        = new LicenseMailer( $this->products );

		// Daily maintenance: expire overdue licenses, send expiry reminders, & prune old API logs.
		add_action( 'kmbk_license_engine_daily_maintenance', array( $this->licenses, 'expire_overdue' ) );
		add_action( 'kmbk_license_engine_daily_maintenance', array( $this->mailer, 'process_expiry_reminders' ) );
		add_action( 'kmbkle_prune_api_logs', array( $this->activations, 'prune_old_logs' ) );
		if ( ! wp_next_scheduled( 'kmbkle_prune_api_logs' ) ) {
			wp_schedule_event( time(), 'daily', 'kmbkle_prune_api_logs' );
		}

		// Core REST API endpoints (/activate, /deactivate, /verify, /trial, /feedback).
		( new RestController( $this->products, $this->licenses, $this->activations ) )->register_hooks();

		// WP-CLI commands.
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WpCliCommands::register();
		}

		// Admin UI.
		if ( is_admin() ) {
			( new AdminMenu( $this->products, $this->licenses, $this->activations, $this->mailer ) )->register_hooks();
		}

		do_action( 'kmbk_license_engine_loaded', $this );
		do_action( 'kmbk_le_loaded', $this );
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
	 * Build standard cryptographically signed JSON response payload for a verified/activated license.
	 *
	 * @param array<string, mixed>|null $lifecycle Optional pre-evaluated lifecycle array.
	 * @return array<string, mixed>
	 */
	public function build_license_payload( object $license, object $product, string $domain = '', ?object $activation = null, ?array $lifecycle = null ): array {
		$covered   = $this->products->get_covered_product_slugs( $license, $product );
		$lifecycle = $lifecycle ?? $this->licenses->evaluate_lifecycle( $license );
		$pro_on    = ! empty( $lifecycle['pro_active'] );
		$upd_on    = ! empty( $lifecycle['updates_enabled'] );
		$status    = (string) ( $lifecycle['status'] ?? $license->status );
		$tier      = $pro_on ? (string) $license->tier : 'free';
		$ents      = $pro_on ? $license->entitlements : array();

		$payload = array(
			'valid'            => ! empty( $lifecycle['valid'] ),
			'pro_active'       => $pro_on,
			'updates_enabled'  => $upd_on,
			'license_key'      => $license->license_key,
			'product'          => $product->slug,
			'product_name'     => $product->name,
			'product_type'     => $product->product_type,
			'covered_products' => $covered,
			'tier'             => $tier,
			'entitlements'     => $ents,
			'status'           => $status,
			'is_trial'         => ! empty( $license->is_trial ),
			'beta_opt_in'      => ! empty( $license->beta_opt_in ),
			'domain'           => $domain,
			'site_path'        => $activation ? (string) ( $activation->site_path ?? '' ) : '',
			'instance_id'      => $activation ? (string) ( $activation->instance_id ?? '' ) : '',
			'is_staging'       => $activation ? ! empty( $activation->is_staging ) : false,
			'activations'      => $this->activations->count_active_for_license( $license->id, true ),
			'max_sites'        => $license->max_sites,
			'expires_at'       => $license->expires_at,
			'grace_ends_at'    => $lifecycle['grace_ends_at'] ?? null,
			'renewal_url'      => $product->renewal_url ? add_query_arg( 'license_key', rawurlencode( (string) $license->license_key ), $product->renewal_url ) : '',
			'upgrade_url'      => $product->upgrade_url ? add_query_arg( 'license_key', rawurlencode( (string) $license->license_key ), $product->upgrade_url ) : '',
			'checked_at'       => gmdate( 'c' ),
		);

		if ( ! $pro_on ) {
			$payload['code'] = 'license_' . $status;
		}

		return CryptoSigner::sign_payload( $payload );
	}

	/**
	 * Normalize a domain or URL to canonical lowercase host (strips http/https, www., path, port).
	 */
	public static function normalize_domain( string $input ): string {
		$parsed = DomainHelper::parse_site( $input );
		return $parsed['domain'];
	}

	/**
	 * Return client IP address safely (supports Cloudflare / reverse-proxy headers when trusted in Settings).
	 */
	public static function get_client_ip(): string {
		$trust_proxy = ! empty( self::instance()->get_setting( 'trust_proxy_headers', 0 ) );

		if ( $trust_proxy ) {
			$candidates = array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' );
			foreach ( $candidates as $header ) {
				if ( empty( $_SERVER[ $header ] ) ) {
					continue;
				}
				$raw   = sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) );
				$first = trim( explode( ',', $raw )[0] );
				if ( filter_var( $first, FILTER_VALIDATE_IP ) ) {
					return $first;
				}
			}
		}

		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}
}
