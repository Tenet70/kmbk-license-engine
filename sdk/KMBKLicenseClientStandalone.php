<?php
/**
 * KMBK License Engine Standalone PHP Client SDK (Zero WordPress Dependencies).
 *
 * Drop this single file into any custom PHP application, Laravel/Symfony app, or CLI tool:
 *
 *   require_once __DIR__ . '/KMBKLicenseClientStandalone.php';
 *   $client = new KMBKLicenseClientStandalone( array(
 *       'server_url' => 'https://your-license-server.com/',
 *       'product'    => 'my-php-app',
 *       'domain'     => 'app.customer.com',
 *       'version'    => '1.0.0',
 *       'cache_file' => __DIR__ . '/.kmbk-license.json',
 *       'public_key' => '', // optional Ed25519 public key from KMBK License Engine Settings
 *   ) );
 *
 *   $client->activate( 'KMBK-XXXX-XXXX-XXXX-XXXX' );
 *   if ( $client->is_pro() && $client->has_feature( 'analytics' ) ) { ... }
 *
 * @package KMBKLicenseEngine\SDK
 * @license MIT (SPDX-License-Identifier: MIT)
 */

declare(strict_types=1);

if ( ! class_exists( 'KMBKLicenseClientStandalone' ) ) :

class KMBKLicenseClientStandalone {

	private string $server_url;
	private string $product;
	private string $domain;
	private string $version;
	private string $cache_file;
	private string $public_key;
	private int $cache_ttl;
	private int $grace_ttl;

	/**
	 * @param array<string, mixed> $config server_url, product, domain, version, cache_file, public_key, cache_ttl, grace_ttl.
	 */
	public function __construct( array $config ) {
		$this->server_url = rtrim( (string) ( $config['server_url'] ?? '' ), '/' ) . '/';
		$this->product    = strtolower( trim( (string) ( $config['product'] ?? '' ) ) );
		$this->domain     = strtolower( trim( (string) ( $config['domain'] ?? ( $_SERVER['HTTP_HOST'] ?? gethostname() ?: 'localhost' ) ) ) );
		$this->version    = (string) ( $config['version'] ?? '1.0.0' );
		$this->cache_file = (string) ( $config['cache_file'] ?? ( sys_get_temp_dir() . '/kmbk-license-' . md5( $this->product . '|' . $this->domain ) . '.json' ) );
		$this->public_key = trim( (string) ( $config['public_key'] ?? '' ) );
		$this->cache_ttl  = max( 60, (int) ( $config['cache_ttl'] ?? 43200 ) ); // 12 hours
		$this->grace_ttl  = max( 3600, (int) ( $config['grace_ttl'] ?? 259200 ) ); // 72 hours
	}

	/**
	 * Activate a license key and persist signed verification state to cache_file.
	 *
	 * @return array<string, mixed>
	 */
	public function activate( string $license_key ): array {
		$license_key = strtoupper( trim( $license_key ) );
		$state       = $this->read_cache();
		$res         = $this->post(
			'activate',
			array(
				'license_key' => $license_key,
				'product'     => $this->product,
				'domain'      => $this->domain,
				'instance_id' => (string) ( $state['instance_id'] ?? '' ),
				'version'     => $this->version,
				'php_version' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
			)
		);

		if ( empty( $res['valid'] ) ) {
			return $res;
		}
		if ( ! $this->verify_signature( $res ) ) {
			return array( 'valid' => false, 'code' => 'invalid_signature', 'message' => 'Signature verification failed.' );
		}

		$this->write_cache( $license_key, $res );
		return $res;
	}

	/**
	 * Deactivate this domain/instance and clear local cache.
	 *
	 * @return array<string, mixed>
	 */
	public function deactivate(): array {
		$state = $this->read_cache();
		$key   = (string) ( $state['license_key'] ?? '' );
		$res   = array( 'success' => true, 'deactivated' => false );

		if ( '' !== $key ) {
			$res = $this->post(
				'deactivate',
				array(
					'license_key' => $key,
					'product'     => $this->product,
					'domain'      => $this->domain,
					'instance_id' => (string) ( $state['instance_id'] ?? '' ),
				)
			);
		}

		if ( file_exists( $this->cache_file ) ) {
			@unlink( $this->cache_file );
		}
		return $res;
	}

	/**
	 * Verify active license (12h cache + 72h offline grace + Ed25519 verification).
	 *
	 * @return array<string, mixed>
	 */
	public function get_status( bool $force_refresh = false ): array {
		$state = $this->read_cache();
		$key   = (string) ( $state['license_key'] ?? '' );
		if ( '' === $key ) {
			return array(
				'valid'           => false,
				'pro_active'      => false,
				'updates_enabled' => false,
				'status'          => 'inactive',
				'tier'            => 'free',
				'entitlements'    => array(),
				'grace_ends_at'   => null,
			);
		}

		$last_ok   = (int) ( $state['last_verified'] ?? 0 );
		$data      = is_array( $state['data'] ?? null ) ? $state['data'] : array();
		$st_status = strtolower( (string) ( $data['status'] ?? '' ) );
		$ttl       = 'expired_fallback' === $st_status ? min( 3600, $this->cache_ttl ) : $this->cache_ttl;
		$is_usable = ! empty( $data['valid'] ) || ! empty( $data['pro_active'] ) || 'expired_fallback' === $st_status;

		if ( ! $force_refresh && $is_usable && ! $this->is_grace_window_elapsed( $data ) && ( time() - $last_ok ) < $ttl && $this->verify_signature( $data ) ) {
			return $data;
		}

		$remote = $this->post(
			'verify',
			array(
				'license_key' => $key,
				'product'     => $this->product,
				'domain'      => $this->domain,
				'instance_id' => (string) ( $state['instance_id'] ?? '' ),
				'version'     => $this->version,
				'php_version' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
			)
		);

		if ( ! empty( $remote['_network_error'] ) ) {
			if ( ! empty( $data ) && ( time() - $last_ok ) < $this->grace_ttl && $this->verify_signature( $data ) ) {
				if ( $this->is_grace_window_elapsed( $data ) ) {
					return array_merge(
						$data,
						array(
							'valid'           => false,
							'pro_active'      => false,
							'updates_enabled' => false,
							'status'          => 'expired_fallback',
							'tier'            => 'free',
							'entitlements'    => array(),
						)
					);
				}
				if ( $is_usable ) {
					return $data;
				}
			}
			return array(
				'valid'           => false,
				'pro_active'      => false,
				'updates_enabled' => false,
				'status'          => 'offline',
				'tier'            => 'free',
				'entitlements'    => array(),
				'grace_ends_at'   => null,
				'code'            => 'network_error',
			);
		}

		$remote_status = strtolower( (string) ( $remote['status'] ?? '' ) );
		$remote_pro    = array_key_exists( 'pro_active', $remote ) ? ! empty( $remote['pro_active'] ) : ! empty( $remote['valid'] );

		if ( ( $remote_pro || 'expired_fallback' === $remote_status ) && $this->verify_signature( $remote ) ) {
			$this->write_cache( $key, $remote );
			return $remote;
		}

		return array(
			'valid'           => false,
			'pro_active'      => false,
			'updates_enabled' => false,
			'status'          => '' !== $remote_status ? $remote_status : 'invalid',
			'tier'            => 'free',
			'entitlements'    => array(),
			'grace_ends_at'   => $remote['grace_ends_at'] ?? null,
			'renewal_url'     => (string) ( $remote['renewal_url'] ?? '' ),
			'code'            => (string) ( $remote['code'] ?? 'invalid' ),
		);
	}

	public function is_pro_active(): bool {
		$status = $this->get_status();
		if ( array_key_exists( 'pro_active', $status ) ) {
			return ! empty( $status['pro_active'] );
		}
		return ! empty( $status['valid'] );
	}

	public function is_pro(): bool {
		return $this->is_pro_active();
	}

	public function is_in_grace_period(): bool {
		$status = $this->get_status();
		return 'grace_period' === strtolower( (string) ( $status['status'] ?? '' ) ) && $this->is_pro_active();
	}

	public function get_grace_days_remaining(): int {
		if ( ! $this->is_in_grace_period() ) {
			return 0;
		}
		$status        = $this->get_status();
		$grace_ends_at = (string) ( $status['grace_ends_at'] ?? '' );
		if ( '' === $grace_ends_at ) {
			return 0;
		}
		$grace_ts = strtotime( $grace_ends_at . ' UTC' );
		if ( false === $grace_ts ) {
			$grace_ts = strtotime( $grace_ends_at );
		}
		if ( ! $grace_ts || $grace_ts <= time() ) {
			return 0;
		}
		return max( 1, (int) ceil( ( $grace_ts - time() ) / 86400 ) );
	}

	public function are_updates_enabled(): bool {
		$status = $this->get_status();
		if ( 'expired_fallback' === strtolower( (string) ( $status['status'] ?? '' ) ) ) {
			return false;
		}
		if ( array_key_exists( 'updates_enabled', $status ) ) {
			return ! empty( $status['updates_enabled'] );
		}
		return $this->is_pro_active();
	}

	public function get_tier(): string {
		$status = $this->get_status();
		return $this->is_pro_active() ? (string) ( $status['tier'] ?? 'pro' ) : 'free';
	}

	public function has_feature( string $feature ): bool {
		if ( ! $this->is_pro_active() ) {
			return false;
		}
		$status = $this->get_status();
		$ents   = is_array( $status['entitlements'] ?? null ) ? $status['entitlements'] : array();
		return in_array( strtolower( trim( $feature ) ), $ents, true );
	}

	/**
	 * @param array<string, mixed> $payload Verified payload.
	 */
	private function verify_signature( array $payload ): bool {
		if ( '' === $this->public_key || ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return true;
		}
		$sig_b64 = (string) ( $payload['signature'] ?? '' );
		if ( '' === $sig_b64 || 'ed25519' !== (string) ( $payload['signature_alg'] ?? '' ) ) {
			return false;
		}
		$sig = base64_decode( $sig_b64, true );
		$pub = base64_decode( $this->public_key, true );
		if ( ! is_string( $sig ) || ! is_string( $pub ) ) {
			return false;
		}
		if ( strlen( $sig ) !== SODIUM_CRYPTO_SIGN_BYTES || strlen( $pub ) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ) {
			return false;
		}

		$ents = is_array( $payload['entitlements'] ?? null ) ? $payload['entitlements'] : array();
		sort( $ents );
		$cov = is_array( $payload['covered_products'] ?? null ) ? $payload['covered_products'] : array();
		sort( $cov );

		$message = implode(
			'|',
			array(
				! empty( $payload['valid'] ) ? '1' : '0',
				strtoupper( (string) ( $payload['license_key'] ?? '' ) ),
				strtolower( (string) ( $payload['product'] ?? '' ) ),
				strtolower( (string) ( $payload['tier'] ?? '' ) ),
				implode( ',', $ents ),
				implode( ',', $cov ),
				strtolower( (string) ( $payload['domain'] ?? '' ) ),
				(string) ( $payload['instance_id'] ?? '' ),
				(string) ( $payload['expires_at'] ?? '' ),
				(string) ( $payload['checked_at'] ?? '' ),
				strtolower( (string) ( $payload['status'] ?? '' ) ),
				! empty( $payload['pro_active'] ) ? '1' : '0',
				! empty( $payload['updates_enabled'] ) ? '1' : '0',
				(string) ( $payload['grace_ends_at'] ?? '' ),
			)
		);

		return sodium_crypto_sign_verify_detached( $sig, $message, $pub );
	}

	/**
	 * @param array<string, mixed> $payload License payload.
	 */
	private function is_grace_window_elapsed( array $payload ): bool {
		if ( 'grace_period' !== strtolower( (string) ( $payload['status'] ?? '' ) ) ) {
			return false;
		}
		$grace_ends_at = (string) ( $payload['grace_ends_at'] ?? '' );
		if ( '' === $grace_ends_at ) {
			return false;
		}
		$grace_ts = strtotime( $grace_ends_at . ' UTC' );
		if ( false === $grace_ts ) {
			$grace_ts = strtotime( $grace_ends_at );
		}
		return $grace_ts > 0 && $grace_ts <= time();
	}

	/**
	 * @param array<string, mixed> $body Payload.
	 * @return array<string, mixed>
	 */
	private function post( string $endpoint, array $body ): array {
		$url  = $this->server_url . 'wp-json/kmbk-license-engine/v1/' . ltrim( $endpoint, '/' );
		$json = json_encode( $body );

		if ( function_exists( 'curl_init' ) ) {
			$ch = curl_init( $url );
			curl_setopt_array(
				$ch,
				array(
					CURLOPT_POST           => true,
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_TIMEOUT        => 15,
					CURLOPT_HTTPHEADER     => array( 'Content-Type: application/json' ),
					CURLOPT_POSTFIELDS     => $json,
				)
			);
			$raw = curl_exec( $ch );
			$err = curl_error( $ch );
			curl_close( $ch );

			if ( false === $raw || '' !== $err ) {
				return array( 'valid' => false, '_network_error' => true, 'message' => $err ?: 'HTTP error' );
			}
		} else {
			$ctx = stream_context_create(
				array(
					'http' => array(
						'method'        => 'POST',
						'header'        => "Content-Type: application/json\r\n",
						'content'       => (string) $json,
						'timeout'       => 15,
						'ignore_errors' => true,
					),
				)
			);
			$raw = @file_get_contents( $url, false, $ctx );
			if ( false === $raw ) {
				return array( 'valid' => false, '_network_error' => true, 'message' => 'HTTP request failed' );
			}
		}

		$decoded = json_decode( (string) $raw, true );
		return is_array( $decoded ) ? $decoded : array( 'valid' => false, 'code' => 'bad_json', 'message' => 'Invalid JSON response.' );
	}

	/**
	 * @param array<string, mixed> $data Verified license payload.
	 */
	private function write_cache( string $license_key, array $data ): void {
		$prev    = $this->read_cache();
		$payload = array(
			'license_key'   => $license_key,
			'instance_id'   => ! empty( $data['instance_id'] ) ? (string) $data['instance_id'] : (string) ( $prev['instance_id'] ?? '' ),
			'last_verified' => time(),
			'data'          => $data,
		);
		@file_put_contents( $this->cache_file, (string) json_encode( $payload ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function read_cache(): array {
		if ( ! is_readable( $this->cache_file ) ) {
			return array();
		}
		$decoded = json_decode( (string) @file_get_contents( $this->cache_file ), true );
		return is_array( $decoded ) ? $decoded : array();
	}
}

endif;
