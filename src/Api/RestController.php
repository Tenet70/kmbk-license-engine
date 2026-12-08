<?php
/**
 * KMBK License Engine Core REST API Controller.
 *
 * Public client endpoints (rate-limited):
 *   POST     /wp-json/kmbk-license-engine/v1/activate
 *   POST     /wp-json/kmbk-license-engine/v1/deactivate
 *   POST|GET /wp-json/kmbk-license-engine/v1/verify
 *
 * Pro add-on registers /update-check, /download, /licenses, and payment webhooks.
 *
 * @package KMBKLicenseEngine\Api
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Api;

use KMBKLicenseEngine\Database\ActivationRepository;
use KMBKLicenseEngine\Database\LicenseRepository;
use KMBKLicenseEngine\Database\ProductRepository;
use KMBKLicenseEngine\Plugin;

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
	}

	/**
	 * POST /wp-json/kmbk-license-engine/v1/activate
	 */
	public function activate( \WP_REST_Request $request ) {
		$ip = Plugin::get_client_ip();
		if ( ! RateLimiter::allow( $ip, 'activate' ) ) {
			return $this->error( 'rate_limited', __( 'Too many requests. Please wait a minute.', 'kmbk-license-engine' ), 429 );
		}

		$key     = strtoupper( trim( (string) $request->get_param( 'license_key' ) ) );
		$slug    = sanitize_title( (string) $request->get_param( 'product' ) );
		$domain  = Plugin::normalize_domain( (string) $request->get_param( 'domain' ) );
		$version = sanitize_text_field( (string) $request->get_param( 'version' ) );

		if ( '' === $key || '' === $domain ) {
			return $this->error( 'missing_params', __( 'Both license_key and domain are required.', 'kmbk-license-engine' ), 400 );
		}

		$license = $this->licenses->find_by_key( $key );
		if ( ! $license ) {
			$this->activations->log( 0, 'activate', $domain, $ip, 'invalid', 'Unknown license key' );
			return $this->error( 'invalid_license', __( 'License key not found.', 'kmbk-license-engine' ), 404 );
		}

		$product = $this->products->find( $license->product_id );
		if ( ! $product || ( '' !== $slug && $product->slug !== $slug ) ) {
			$this->activations->log( $license->id, 'activate', $domain, $ip, 'mismatch', 'Product slug mismatch' );
			return $this->error( 'product_mismatch', __( 'This license key does not belong to this product.', 'kmbk-license-engine' ), 403 );
		}

		if ( ! $this->licenses->is_valid( $license ) ) {
			$this->activations->log( $license->id, 'activate', $domain, $ip, 'inactive', 'Status: ' . $license->status );
			return $this->error( 'license_' . $license->status, __( 'This license is no longer active or has expired.', 'kmbk-license-engine' ), 403 );
		}

		$existing = $this->activations->find_active_domain( $license->id, $domain );
		$used     = $this->activations->count_active_for_license( $license->id );

		if ( ! $existing && $license->max_sites > 0 && $used >= $license->max_sites ) {
			$this->activations->log( $license->id, 'activate', $domain, $ip, 'limit_reached', 'Seats full' );
			return $this->error( 'activation_limit_reached', __( 'Activation limit reached for this license key. Deactivate another site first.', 'kmbk-license-engine' ), 403 );
		}

		$this->activations->activate_domain( $license->id, $domain, $version, $ip );
		$this->activations->log( $license->id, 'activate', $domain, $ip, 'ok', 'Activated' );

		return new \WP_REST_Response( kmbk_license_engine()->build_license_payload( $license, $product, $domain ), 200 );
	}

	/**
	 * POST /wp-json/kmbk-license-engine/v1/deactivate
	 */
	public function deactivate( \WP_REST_Request $request ) {
		$ip = Plugin::get_client_ip();
		if ( ! RateLimiter::allow( $ip, 'deactivate' ) ) {
			return $this->error( 'rate_limited', __( 'Too many requests.', 'kmbk-license-engine' ), 429 );
		}

		$key    = strtoupper( trim( (string) $request->get_param( 'license_key' ) ) );
		$domain = Plugin::normalize_domain( (string) $request->get_param( 'domain' ) );

		if ( '' === $key || '' === $domain ) {
			return $this->error( 'missing_params', __( 'Both license_key and domain are required.', 'kmbk-license-engine' ), 400 );
		}

		$license = $this->licenses->find_by_key( $key );
		if ( ! $license ) {
			return $this->error( 'invalid_license', __( 'License key not found.', 'kmbk-license-engine' ), 404 );
		}

		$deactivated = $this->activations->deactivate_domain( $license->id, $domain );
		$this->activations->log( $license->id, 'deactivate', $domain, $ip, $deactivated ? 'ok' : 'noop', $deactivated ? 'Deactivated' : 'Domain not active' );

		return new \WP_REST_Response(
			array(
				'success'     => true,
				'deactivated' => $deactivated,
				'activations' => $this->activations->count_active_for_license( $license->id ),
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

		$key     = strtoupper( trim( (string) $request->get_param( 'license_key' ) ) );
		$slug    = sanitize_title( (string) $request->get_param( 'product' ) );
		$domain  = Plugin::normalize_domain( (string) $request->get_param( 'domain' ) );
		$version = sanitize_text_field( (string) $request->get_param( 'version' ) );

		if ( '' === $key ) {
			return $this->error( 'missing_key', __( 'license_key is required.', 'kmbk-license-engine' ), 400 );
		}

		$license = $this->licenses->find_by_key( $key );
		if ( ! $license ) {
			return new \WP_REST_Response( array( 'valid' => false, 'code' => 'invalid_license' ), 200 );
		}

		$product = $this->products->find( $license->product_id );
		if ( ! $product || ( '' !== $slug && $product->slug !== $slug ) ) {
			return new \WP_REST_Response( array( 'valid' => false, 'code' => 'product_mismatch' ), 200 );
		}

		if ( ! $this->licenses->is_valid( $license ) ) {
			return new \WP_REST_Response(
				array(
					'valid'      => false,
					'code'       => 'license_' . $license->status,
					'status'     => $license->status,
					'expires_at' => $license->expires_at,
				),
				200
			);
		}

		if ( '' !== $domain ) {
			$activation = $this->activations->find_active_domain( $license->id, $domain );
			if ( ! $activation ) {
				return new \WP_REST_Response(
					array(
						'valid' => false,
						'code'  => 'domain_not_activated',
					),
					200
				);
			}
			$this->activations->touch( (int) $activation->id, $version, $ip );
		}

		$this->activations->log( $license->id, 'verify', $domain, $ip, 'ok', 'Verified' );

		return new \WP_REST_Response( kmbk_license_engine()->build_license_payload( $license, $product, $domain ), 200 );
	}

	private function error( string $code, string $message, int $status = 400 ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'valid'   => false,
				'code'    => $code,
				'message' => $message,
			),
			$status
		);
	}
}
