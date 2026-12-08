<?php
/**
 * KMBK License Engine Drop-In Client SDK for WordPress Plugins (Free/Pro Feature Gating & License Activation).
 *
 * Copy this single file into any WordPress plugin you distribute and instantiate it:
 *
 *   require_once __DIR__ . '/KMBKLicenseEngineClient.php';
 *   $license = new KMBKLicenseEngineClient( array(
 *       'server_url' => 'https://your-license-server.com/',
 *       'product'    => 'my-plugin-pro',
 *       'version'    => '1.0.0',
 *   ) );
 *
 *   if ( $license->is_pro() ) { ... }
 *   if ( $license->has_feature( 'webhooks' ) ) { ... }
 *
 * @package KMBKLicenseEngine\SDK
 * @license MIT (SPDX-License-Identifier: MIT)
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'KMBKLicenseEngineClient' ) ) :

class KMBKLicenseEngineClient {

	private string $server_url;
	private string $product;
	private string $version;
	private string $option_key;
	private string $cache_key;

	/**
	 * @param array<string, string> $config server_url, product, version.
	 */
	public function __construct( array $config ) {
		$this->server_url = trailingslashit( (string) ( $config['server_url'] ?? '' ) );
		$this->product    = sanitize_title( (string) ( $config['product'] ?? '' ) );
		$this->version    = (string) ( $config['version'] ?? '1.0.0' );
		$this->option_key = 'kmbk_license_engine_license_' . $this->product;
		$this->cache_key  = 'kmbk_license_engine_cache_' . $this->product;
	}

	/**
	 * Activate a license key for the current WordPress site.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function activate( string $license_key ) {
		$license_key = strtoupper( trim( $license_key ) );
		$response    = $this->api_post(
			'activate',
			array(
				'license_key' => $license_key,
				'product'     => $this->product,
				'domain'      => $this->current_domain(),
				'version'     => $this->version,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response['valid'] ) ) {
			return new \WP_Error(
				(string) ( $response['code'] ?? 'invalid' ),
				(string) ( $response['message'] ?? __( 'License activation failed.', 'kmbk-license-engine' ) )
			);
		}

		$this->store_state( $license_key, $response );
		return $response;
	}

	/**
	 * Deactivate the current site's license seat.
	 *
	 * @return bool|\WP_Error
	 */
	public function deactivate() {
		$state = $this->get_stored_state();
		$key   = (string) ( $state['license_key'] ?? '' );
		if ( '' === $key ) {
			return true;
		}

		$this->api_post(
			'deactivate',
			array(
				'license_key' => $key,
				'product'     => $this->product,
				'domain'      => $this->current_domain(),
			)
		);

		delete_option( $this->option_key );
		delete_transient( $this->cache_key );
		return true;
	}

	/**
	 * Verify current license (uses 12-hour cache + 72-hour offline grace period).
	 *
	 * @return array<string, mixed>
	 */
	public function get_status( bool $force_refresh = false ): array {
		$state = $this->get_stored_state();
		$key   = (string) ( $state['license_key'] ?? '' );

		if ( '' === $key ) {
			return array( 'valid' => false, 'tier' => 'free', 'entitlements' => array() );
		}

		if ( ! $force_refresh ) {
			$cached = get_transient( $this->cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$remote = $this->api_post(
			'verify',
			array(
				'license_key' => $key,
				'product'     => $this->product,
				'domain'      => $this->current_domain(),
				'version'     => $this->version,
			)
		);

		// Network error: honor 72-hour offline grace window so customers are never locked out by brief downtime.
		if ( is_wp_error( $remote ) ) {
			$last_ok = (int) ( $state['last_verified'] ?? 0 );
			if ( ! empty( $state['data']['valid'] ) && ( time() - $last_ok ) < ( 72 * HOUR_IN_SECONDS ) ) {
				set_transient( $this->cache_key, $state['data'], HOUR_IN_SECONDS );
				return $state['data'];
			}
			return array( 'valid' => false, 'tier' => 'free', 'entitlements' => array() );
		}

		if ( ! empty( $remote['valid'] ) ) {
			$this->store_state( $key, $remote );
			return $remote;
		}

		$invalid = array(
			'valid'        => false,
			'tier'         => 'free',
			'entitlements' => array(),
			'code'         => (string) ( $remote['code'] ?? 'invalid' ),
		);
		set_transient( $this->cache_key, $invalid, HOUR_IN_SECONDS );
		return $invalid;
	}

	/**
	 * Returns true if this site has a valid paid/Pro license.
	 */
	public function is_pro(): bool {
		$status = $this->get_status();
		return ! empty( $status['valid'] );
	}

	/**
	 * Returns active tier string ('free', 'pro', 'agency', etc.).
	 */
	public function get_tier(): string {
		$status = $this->get_status();
		return ! empty( $status['valid'] ) ? (string) ( $status['tier'] ?? 'pro' ) : 'free';
	}

	/**
	 * Check whether the active license unlocks a specific feature flag (entitlement).
	 */
	public function has_feature( string $feature ): bool {
		$status = $this->get_status();
		if ( empty( $status['valid'] ) ) {
			return false;
		}
		$entitlements = is_array( $status['entitlements'] ?? null ) ? $status['entitlements'] : array();
		return in_array( sanitize_key( $feature ), $entitlements, true );
	}

	/**
	 * Render a drop-in License Activation widget inside your plugin's Settings page.
	 */
	public function render_license_form(): void {
		$notice = '';
		$error  = '';

		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'POST' === $request_method && ! empty( $_POST['kmbkle_sdk_nonce'] ) ) {
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kmbkle_sdk_nonce'] ) ), 'kmbkle_sdk_' . $this->product ) ) {
				if ( isset( $_POST['kmbkle_sdk_activate'] ) ) {
					$submitted_key = isset( $_POST['kmbkle_sdk_key'] ) ? sanitize_text_field( wp_unslash( $_POST['kmbkle_sdk_key'] ) ) : '';
					$res           = $this->activate( $submitted_key );
					if ( is_wp_error( $res ) ) {
						$error = $res->get_error_message();
					} else {
						$notice = __( 'Pro license activated successfully!', 'kmbk-license-engine' );
					}
				} elseif ( isset( $_POST['kmbkle_sdk_deactivate'] ) ) {
					$this->deactivate();
					$notice = __( 'License deactivated for this site.', 'kmbk-license-engine' );
				}
			}
		}

		$state  = $this->get_stored_state();
		$status = $this->get_status();
		$active = ! empty( $status['valid'] );
		$key    = (string) ( $state['license_key'] ?? '' );
		?>
		<div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:18px 20px;max-width:620px;">
			<h3 style="margin-top:0;"><?php esc_html_e( 'Pro License Key', 'kmbk-license-engine' ); ?></h3>
			<?php if ( '' !== $notice ) : ?>
				<div class="notice notice-success inline"><p><?php echo esc_html( $notice ); ?></p></div>
			<?php endif; ?>
			<?php if ( '' !== $error ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>

			<form method="post">
				<?php wp_nonce_field( 'kmbkle_sdk_' . $this->product, 'kmbkle_sdk_nonce' ); ?>
				<p>
					<input type="text" name="kmbkle_sdk_key" value="<?php echo esc_attr( $key ); ?>" class="regular-text" placeholder="XX-XXXX-XXXX-XXXX-XXXX" <?php echo $active ? 'readonly' : ''; ?> />
					<?php if ( $active ) : ?>
						<button type="submit" name="kmbkle_sdk_deactivate" value="1" class="button"><?php esc_html_e( 'Deactivate', 'kmbk-license-engine' ); ?></button>
					<?php else : ?>
						<button type="submit" name="kmbkle_sdk_activate" value="1" class="button button-primary"><?php esc_html_e( 'Activate License', 'kmbk-license-engine' ); ?></button>
					<?php endif; ?>
				</p>
				<p class="description">
					<?php
					if ( $active ) {
						printf(
							/* translators: 1: tier, 2: expires */
							esc_html__( 'Status: Active (%1$s) — Expires: %2$s', 'kmbk-license-engine' ),
							esc_html( strtoupper( (string) ( $status['tier'] ?? 'PRO' ) ) ),
							! empty( $status['expires_at'] ) ? esc_html( (string) $status['expires_at'] ) : esc_html__( 'Lifetime', 'kmbk-license-engine' )
						);
					} else {
						esc_html_e( 'Running Free edition. Enter a valid license key to unlock Pro features.', 'kmbk-license-engine' );
					}
					?>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * @param array<string, mixed> $body Request body.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function api_post( string $endpoint, array $body ) {
		$response = wp_remote_post(
			$this->server_url . 'wp-json/kmbk-license-engine/v1/' . ltrim( $endpoint, '/' ),
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return is_array( $decoded ) ? $decoded : new \WP_Error( 'kmbkle_bad_json', __( 'Invalid response from licensing server.', 'kmbk-license-engine' ) );
	}

	/**
	 * @param array<string, mixed> $data Verified license payload.
	 */
	private function store_state( string $license_key, array $data ): void {
		update_option(
			$this->option_key,
			array(
				'license_key'   => $license_key,
				'last_verified' => time(),
				'data'          => $data,
			),
			false
		);
		set_transient( $this->cache_key, $data, 12 * HOUR_IN_SECONDS );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function get_stored_state(): array {
		$state = get_option( $this->option_key, array() );
		return is_array( $state ) ? $state : array();
	}

	private function current_domain(): string {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return strtolower( (string) preg_replace( '/^www\./', '', $host ) );
	}
}

endif;
