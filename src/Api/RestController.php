<?php
/**
 * KMBK License Engine Core REST API Controller.
 *
 * Public client endpoints (rate-limited):
 *   POST     /wp-json/kmbk-license-engine/v1/activate
 *   POST     /wp-json/kmbk-license-engine/v1/deactivate
 *   POST|GET /wp-json/kmbk-license-engine/v1/verify
 *   POST     /wp-json/kmbk-license-engine/v1/trial
 *   POST     /wp-json/kmbk-license-engine/v1/feedback
 *
 * Pro add-on registers /update-check, /download, full Admin CRUD (/licenses, /products, /activations), and webhooks.
 *
 * @package KMBKLicenseEngine\Api
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Api;

use KMBKLicenseEngine\Database\ActivationRepository;
use KMBKLicenseEngine\Database\LicenseRepository;
use KMBKLicenseEngine\Database\ProductRepository;
use KMBKLicenseEngine\Plugin;
use KMBKLicenseEngine\Security\DomainHelper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RestController {

	private ProductRepository $products;
	private LicenseRepository $licenses;
	private ActivationRepository $activations;

	public function __construct(
		ProductRepository $products,
		LicenseRepository $licenses,
		ActivationRepository $activations
	) {
		$this->products    = $products;
		$this->licenses    = $licenses;
		$this->activations = $activations;
	}

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			'kmbk-license-engine/v1',
			'/activate',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'activate' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'kmbk-license-engine/v1',
			'/deactivate',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'deactivate' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'kmbk-license-engine/v1',
			'/verify',
			array(
				'methods'             => array( 'POST', 'GET' ),
				'callback'            => array( $this, 'verify' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'kmbk-license-engine/v1',
			'/trial',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'start_trial' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'kmbk-license-engine/v1',
			'/feedback',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'submit_feedback' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * POST /wp-json/kmbk-license-engine/v1/activate
	 */
	public function activate( \WP_REST_Request $request ) {
		$ip = Plugin::get_client_ip();
		if ( ! RateLimiter::allow( $ip, 'activate' ) ) {
			return $this->error( 'rate_limited', __( 'Too many requests. Please wait a minute.', 'kmbk-license-engine' ), 429 );
		}

		$key          = strtoupper( trim( (string) $request->get_param( 'license_key' ) ) );
		$slug         = sanitize_title( (string) $request->get_param( 'product' ) );
		$raw_domain   = (string) $request->get_param( 'domain' );
		$site_url     = (string) $request->get_param( 'site_url' );
		$parsed_site  = DomainHelper::parse_site( $raw_domain, $site_url );
		$domain       = $parsed_site['domain'];
		$site_path    = $parsed_site['site_path'];
		$version      = sanitize_text_field( (string) $request->get_param( 'version' ) );
		$wp_version   = sanitize_text_field( (string) $request->get_param( 'wp_version' ) );
		$php_version  = sanitize_text_field( (string) $request->get_param( 'php_version' ) );
		$is_multisite = ! empty( $request->get_param( 'is_multisite' ) );
		$instance_id  = sanitize_text_field( (string) $request->get_param( 'instance_id' ) );

		if ( '' === $key || '' === $domain ) {
			return $this->error( 'missing_params', __( 'Both license_key and domain are required.', 'kmbk-license-engine' ), 400 );
		}

		if ( DomainHelper::is_blocked( $domain, $ip ) ) {
			$this->activations->log( 0, 'activate', $domain, $ip, 'blocked', 'Domain or IP is blocklisted' );
			return $this->error( 'domain_blocked', __( 'This domain or IP address is not permitted to activate licenses.', 'kmbk-license-engine' ), 403 );
		}

		$license = $this->licenses->find_by_key( $key );
		if ( ! $license ) {
			$this->activations->log( 0, 'activate', $domain, $ip, 'invalid', 'Unknown license key' );
			return $this->error( 'invalid_license', __( 'License key not found.', 'kmbk-license-engine' ), 404 );
		}

		$product = $this->products->find( $license->product_id );
		if ( ! $product || ! $this->products->license_covers_product( $license, $product, $slug ) ) {
			$this->activations->log( $license->id, 'activate', $domain, $ip, 'mismatch', 'Product slug mismatch: ' . $slug );
			return $this->error( 'product_mismatch', __( 'This license key does not belong to this product.', 'kmbk-license-engine' ), 403 );
		}

		$lifecycle = $this->licenses->evaluate_lifecycle( $license );
		if ( ! $lifecycle['pro_active'] ) {
			$this->activations->log( $license->id, 'activate', $domain, $ip, 'inactive', 'Status: ' . $lifecycle['status'] );
			return $this->error( 'license_' . $lifecycle['status'], __( 'This license is no longer active or has expired.', 'kmbk-license-engine' ), 403 );
		}

		$is_staging = DomainHelper::is_staging_or_local( $domain );
		$existing   = $this->activations->find_active_domain( $license->id, $domain, $site_path, $instance_id );
		$used       = $this->activations->count_active_for_license( $license->id, true );

		// Staging / local domains do not consume paid seats.
		if ( ! $existing && ! $is_staging && $license->max_sites > 0 && $used >= $license->max_sites ) {
			$this->activations->log( $license->id, 'activate', $domain, $ip, 'limit_reached', 'Seats full' );
			return $this->error( 'activation_limit_reached', __( 'Activation limit reached for this license key. Deactivate another site first.', 'kmbk-license-engine' ), 403 );
		}

		$activation = $this->activations->activate_domain(
			$license->id,
			$domain,
			$version,
			$ip,
			array(
				'site_path'    => $site_path,
				'wp_version'   => $wp_version,
				'php_version'  => $php_version,
				'is_staging'   => $is_staging ? 1 : 0,
				'is_multisite' => $is_multisite ? 1 : 0,
				'instance_id'  => $instance_id,
			)
		);

		$note = $is_staging ? 'Activated (Staging Exempt)' : 'Activated';
		$this->activations->log( $license->id, 'activate', $domain . $site_path, $ip, 'ok', $note );

		do_action( 'kmbk_license_engine_license_activated', $license, $activation, $product );

		$payload = kmbk_license_engine()->build_license_payload( $license, $product, $domain, $activation, $lifecycle );
		return $this->respond( $payload, 200 );
	}

	/**
	 * POST /wp-json/kmbk-license-engine/v1/deactivate
	 */
	public function deactivate( \WP_REST_Request $request ) {
		$ip = Plugin::get_client_ip();
		if ( ! RateLimiter::allow( $ip, 'deactivate' ) ) {
			return $this->error( 'rate_limited', __( 'Too many requests.', 'kmbk-license-engine' ), 429 );
		}

		$key         = strtoupper( trim( (string) $request->get_param( 'license_key' ) ) );
		$raw_domain  = (string) $request->get_param( 'domain' );
		$site_url    = (string) $request->get_param( 'site_url' );
		$parsed_site = DomainHelper::parse_site( $raw_domain, $site_url );
		$domain      = $parsed_site['domain'];
		$site_path   = $parsed_site['site_path'];
		$instance_id = sanitize_text_field( (string) $request->get_param( 'instance_id' ) );

		if ( '' === $key || ( '' === $domain && '' === $instance_id ) ) {
			return $this->error( 'missing_params', __( 'Both license_key and domain (or instance_id) are required.', 'kmbk-license-engine' ), 400 );
		}

		$license = $this->licenses->find_by_key( $key );
		if ( ! $license ) {
			return $this->error( 'invalid_license', __( 'License key not found.', 'kmbk-license-engine' ), 404 );
		}

		$deactivated = $this->activations->deactivate_domain( $license->id, $domain, $site_path, $instance_id );
		$this->activations->log( $license->id, 'deactivate', $domain . $site_path, $ip, $deactivated ? 'ok' : 'noop', $deactivated ? 'Deactivated' : 'Domain not active' );

		if ( $deactivated ) {
			do_action( 'kmbk_license_engine_license_deactivated', $license, $domain, $site_path );
		}

		return $this->respond(
			array(
				'success'     => true,
				'deactivated' => $deactivated,
				'activations' => $this->activations->count_active_for_license( $license->id, true ),
				'max_sites'   => $license->max_sites,
			),
			200
		);
	}

	/**
	 * POST|GET /wp-json/kmbk-license-engine/v1/verify
	 */
	public function verify( \WP_REST_Request $request ) {
		$ip = Plugin::get_client_ip();
		if ( ! RateLimiter::allow( $ip, 'verify' ) ) {
			return $this->error( 'rate_limited', __( 'Too many requests.', 'kmbk-license-engine' ), 429 );
		}

		$key         = strtoupper( trim( (string) $request->get_param( 'license_key' ) ) );
		$slug        = sanitize_title( (string) $request->get_param( 'product' ) );
		$raw_domain  = (string) $request->get_param( 'domain' );
		$site_url    = (string) $request->get_param( 'site_url' );
		$parsed_site = DomainHelper::parse_site( $raw_domain, $site_url );
		$domain      = $parsed_site['domain'];
		$site_path   = $parsed_site['site_path'];
		$version     = sanitize_text_field( (string) $request->get_param( 'version' ) );
		$wp_version  = sanitize_text_field( (string) $request->get_param( 'wp_version' ) );
		$php_version = sanitize_text_field( (string) $request->get_param( 'php_version' ) );
		$instance_id = sanitize_text_field( (string) $request->get_param( 'instance_id' ) );

		if ( '' === $key ) {
			return $this->error( 'missing_key', __( 'license_key is required.', 'kmbk-license-engine' ), 400 );
		}

		if ( DomainHelper::is_blocked( $domain, $ip ) ) {
			$this->activations->log( 0, 'verify', $domain, $ip, 'blocked', 'Domain or IP is blocklisted' );
			return $this->respond( array( 'valid' => false, 'code' => 'domain_blocked' ), 200 );
		}

		$license = $this->licenses->find_by_key( $key );
		if ( ! $license ) {
			return $this->respond( array( 'valid' => false, 'code' => 'invalid_license' ), 200 );
		}

		$product = $this->products->find( $license->product_id );
		if ( ! $product || ! $this->products->license_covers_product( $license, $product, $slug ) ) {
			return $this->respond( array( 'valid' => false, 'code' => 'product_mismatch' ), 200 );
		}

		$lifecycle = $this->licenses->evaluate_lifecycle( $license );

		if ( ! $lifecycle['pro_active'] && ! $lifecycle['is_fallback'] ) {
			return $this->respond(
				kmbk_license_engine()->build_license_payload( $license, $product, $domain, null, $lifecycle ),
				200
			);
		}

		$activation = null;
		if ( '' !== $domain || '' !== $instance_id ) {
			$activation = $this->activations->find_active_domain( $license->id, $domain, $site_path, $instance_id );
			if ( ! $activation ) {
				return $this->respond(
					array(
						'valid'           => false,
						'pro_active'      => false,
						'updates_enabled' => false,
						'status'          => $lifecycle['status'],
						'grace_ends_at'   => $lifecycle['grace_ends_at'],
						'code'            => 'domain_not_activated',
					),
					200
				);
			}
			$this->activations->touch( (int) $activation->id, $version, $ip, $wp_version, $php_version );
		}

		$log_result = $lifecycle['in_grace_period'] ? 'grace_period' : ( $lifecycle['is_fallback'] ? 'expired_fallback' : 'ok' );
		$log_note   = $lifecycle['in_grace_period'] ? 'Verified (Grace Period)' : ( $lifecycle['is_fallback'] ? 'Verified (Free Fallback)' : 'Verified' );
		$skip_ok    = ! empty( kmbk_license_engine()->get_setting( 'skip_ok_verify_logs', 0 ) );
		if ( ! ( 'ok' === $log_result && $skip_ok ) ) {
			$this->activations->log( $license->id, 'verify', $domain . $site_path, $ip, $log_result, $log_note );
		}

		return $this->respond( kmbk_license_engine()->build_license_payload( $license, $product, $domain, $activation, $lifecycle ), 200 );
	}

	/**
	 * POST /wp-json/kmbk-license-engine/v1/trial
	 * Self-service free trial provisioning (when a product has trial_days > 0).
	 */
	public function start_trial( \WP_REST_Request $request ) {
		$ip = Plugin::get_client_ip();
		if ( ! RateLimiter::allow( $ip, 'trial' ) ) {
			return $this->error( 'rate_limited', __( 'Too many requests. Please wait a minute.', 'kmbk-license-engine' ), 429 );
		}

		$slug        = sanitize_title( (string) $request->get_param( 'product' ) );
		$email       = sanitize_email( (string) $request->get_param( 'email' ) );
		$name        = sanitize_text_field( (string) $request->get_param( 'customer_name' ) );
		$raw_domain  = (string) $request->get_param( 'domain' );
		$site_url    = (string) $request->get_param( 'site_url' );
		$parsed_site = DomainHelper::parse_site( $raw_domain, $site_url );
		$domain      = $parsed_site['domain'];
		$site_path   = $parsed_site['site_path'];
		$version     = sanitize_text_field( (string) $request->get_param( 'version' ) );
		$wp_version  = sanitize_text_field( (string) $request->get_param( 'wp_version' ) );
		$php_version = sanitize_text_field( (string) $request->get_param( 'php_version' ) );

		if ( '' === $slug || ! is_email( $email ) || '' === $domain ) {
			return $this->error( 'missing_params', __( 'product, valid email, and domain are required to start a trial.', 'kmbk-license-engine' ), 400 );
		}

		if ( DomainHelper::is_blocked( $domain, $ip ) ) {
			return $this->error( 'domain_blocked', __( 'This domain or IP address is not eligible for a trial.', 'kmbk-license-engine' ), 403 );
		}

		$product = $this->products->find_by_slug( $slug );
		if ( ! $product || (int) $product->trial_days <= 0 ) {
			return $this->error( 'trials_disabled', __( 'Free trials are not enabled for this product.', 'kmbk-license-engine' ), 403 );
		}

		if ( $this->licenses->has_existing_trial( $product->id, $email, $domain ) ) {
			$this->activations->log( 0, 'trial', $domain, $ip, 'duplicate', 'Duplicate trial denied for ' . $email );
			return $this->error( 'trial_already_used', __( 'A free trial has already been used for this email address or domain.', 'kmbk-license-engine' ), 409 );
		}

		$license = $this->licenses->create(
			array(
				'product_id'     => $product->id,
				'customer_name'  => $name,
				'customer_email' => $email,
				'tier'           => 'trial',
				'max_sites'      => 1,
				'validity_days'  => (int) $product->trial_days,
				'is_trial'       => 1,
				'source'         => 'trial',
			)
		);

		if ( is_wp_error( $license ) ) {
			return $this->error( $license->get_error_code(), $license->get_error_message(), 400 );
		}

		$activation = $this->activations->activate_domain(
			$license->id,
			$domain,
			$version,
			$ip,
			array(
				'site_path'   => $site_path,
				'wp_version'  => $wp_version,
				'php_version' => $php_version,
				'is_staging'  => DomainHelper::is_staging_or_local( $domain ) ? 1 : 0,
			)
		);

		kmbk_license_engine()->mailer->send_license_email( $license );
		$this->activations->log( $license->id, 'trial', $domain . $site_path, $ip, 'ok', 'Trial started (' . $product->trial_days . 'd)' );

		return $this->respond( kmbk_license_engine()->build_license_payload( $license, $product, $domain, $activation ), 201 );
	}

	/**
	 * POST /wp-json/kmbk-license-engine/v1/feedback
	 * Opt-in plugin deactivation feedback & telemetry endpoint.
	 */
	public function submit_feedback( \WP_REST_Request $request ) {
		$ip = Plugin::get_client_ip();
		if ( ! RateLimiter::allow( $ip, 'feedback' ) ) {
			return $this->error( 'rate_limited', __( 'Too many requests.', 'kmbk-license-engine' ), 429 );
		}

		$slug    = sanitize_title( (string) $request->get_param( 'product' ) );
		$product = $slug ? $this->products->find_by_slug( $slug ) : null;
		$key     = strtoupper( trim( (string) $request->get_param( 'license_key' ) ) );
		$license = '' !== $key ? $this->licenses->find_by_key( $key ) : null;

		$reason = sanitize_text_field( (string) $request->get_param( 'reason' ) );
		if ( '' === $reason ) {
			return $this->error( 'missing_reason', __( 'A feedback reason is required.', 'kmbk-license-engine' ), 400 );
		}

		$domain = Plugin::normalize_domain( (string) $request->get_param( 'domain' ) );

		$id = $this->activations->record_telemetry(
			array(
				'product_id'       => $product ? $product->id : 0,
				'license_id'       => $license ? $license->id : 0,
				'event'            => 'deactivation_feedback',
				'domain'           => $domain,
				'reason'           => $reason,
				'details'          => (string) $request->get_param( 'details' ),
				'software_version' => sanitize_text_field( (string) $request->get_param( 'version' ) ),
				'wp_version'       => sanitize_text_field( (string) $request->get_param( 'wp_version' ) ),
				'php_version'      => sanitize_text_field( (string) $request->get_param( 'php_version' ) ),
			)
		);

		return new \WP_REST_Response(
			array(
				'success' => $id > 0,
				'id'      => $id,
			),
			201
		);
	}

	/**
	 * Build a non-cacheable REST response so page/proxy caches (e.g. LiteSpeed) never serve stale license status.
	 *
	 * @param array<string, mixed> $data   Response body.
	 * @param int                  $status HTTP status code.
	 */
	private function respond( array $data, int $status = 200 ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
		return $response;
	}

	private function error( string $code, string $message, int $status = 400 ): \WP_REST_Response {
		return $this->respond(
			array(
				'valid'   => false,
				'code'    => $code,
				'message' => $message,
			),
			$status
		);
	}
}
