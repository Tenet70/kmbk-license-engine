<?php
/**
 * KeyForge Drop-In Client SDK for WordPress Plugins (Free/Pro Gating + Auto-Updates).
 *
 * Copy this single file into any WordPress plugin you distribute and instantiate it:
 *
 *   require_once __DIR__ . '/KeyForgeClient.php';
 *   $license = new KeyForgeClient( array(
 *       'server_url'  => 'https://your-license-server.com/',
 *       'product'     => 'my-plugin-pro',
 *       'plugin_file' => __FILE__,
 *       'version'     => '1.0.0',
 *   ) );
 *
 *   if ( $license->is_pro() ) { ... }
 *   if ( $license->has_feature( 'webhooks' ) ) { ... }
 *
 * @package KeyForge\SDK
 * @license MIT (SPDX-License-Identifier: MIT)
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'KeyForgeClient' ) ) :

class KeyForgeClient {

	private string $server_url;
	private string $product;
	private string $plugin_file;
	private string $plugin_basename;
	private string $version;
	private string $option_key;
	private string $cache_key;

	/**
	 * @param array<string, string> $config server_url, product, plugin_file, version.
	 */
	public function __construct( array $config ) {
		$this->server_url      = trailingslashit( (string) ( $config['server_url'] ?? '' ) );
		$this->product         = sanitize_title( (string) ( $config['product'] ?? '' ) );
		$this->plugin_file     = (string) ( $config['plugin_file'] ?? '' );
		$this->plugin_basename = '' !== $this->plugin_file ? plugin_basename( $this->plugin_file ) : $this->product . '/' . $this->product . '.php';
		$this->version         = (string) ( $config['version'] ?? '1.0.0' );
		$this->option_key      = 'keyforge_license_' . $this->product;
		$this->cache_key       = 'keyforge_cache_' . $this->product;

		if ( '' !== $this->server_url && '' !== $this->product ) {
			add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'inject_plugin_update' ) );
			add_filter( 'plugins_api', array( $this, 'plugin_info_modal' ), 20, 3 );
		}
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
				(string) ( $response['message'] ?? __( 'License activation failed.', 'keyforge' ) )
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

		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && ! empty( $_POST['kf_sdk_nonce'] ) ) {
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kf_sdk_nonce'] ) ), 'kf_sdk_' . $this->product ) ) {
				if ( isset( $_POST['kf_sdk_activate'] ) ) {
					$res = $this->activate( sanitize_text_field( (string) wp_unslash( $_POST['kf_sdk_key'] ?? '' ) ) );
					if ( is_wp_error( $res ) ) {
						$error = $res->get_error_message();
					} else {
						$notice = __( 'Pro license activated successfully!', 'keyforge' );
					}
				} elseif ( isset( $_POST['kf_sdk_deactivate'] ) ) {
					$this->deactivate();
					$notice = __( 'License deactivated for this site.', 'keyforge' );
				}
			}
		}

		$state  = $this->get_stored_state();
		$status = $this->get_status();
		$active = ! empty( $status['valid'] );
		$key    = (string) ( $state['license_key'] ?? '' );
		?>
		<div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:18px 20px;max-width:620px;">
			<h3 style="margin-top:0;"><?php esc_html_e( 'Pro License Key', 'keyforge' ); ?></h3>
			<?php if ( '' !== $notice ) : ?>
				<div class="notice notice-success inline"><p><?php echo esc_html( $notice ); ?></p></div>
			<?php endif; ?>
			<?php if ( '' !== $error ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>

			<form method="post">
				<?php wp_nonce_field( 'kf_sdk_' . $this->product, 'kf_sdk_nonce' ); ?>
				<p>
					<input type="text" name="kf_sdk_key" value="<?php echo esc_attr( $key ); ?>" class="regular-text" placeholder="XX-XXXX-XXXX-XXXX-XXXX" <?php echo $active ? 'readonly' : ''; ?> />
					<?php if ( $active ) : ?>
						<button type="submit" name="kf_sdk_deactivate" value="1" class="button"><?php esc_html_e( 'Deactivate', 'keyforge' ); ?></button>
					<?php else : ?>
						<button type="submit" name="kf_sdk_activate" value="1" class="button button-primary"><?php esc_html_e( 'Activate License', 'keyforge' ); ?></button>
					<?php endif; ?>
				</p>
				<p class="description">
					<?php
					if ( $active ) {
						printf(
							/* translators: 1: tier, 2: expires */
							esc_html__( 'Status: Active (%1$s) — Expires: %2$s', 'keyforge' ),
							esc_html( strtoupper( (string) ( $status['tier'] ?? 'PRO' ) ) ),
							! empty( $status['expires_at'] ) ? esc_html( (string) $status['expires_at'] ) : esc_html__( 'Lifetime', 'keyforge' )
						);
					} else {
						esc_html_e( 'Running Free edition. Enter a valid license key to unlock Pro features and automatic updates.', 'keyforge' );
					}
					?>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Hook into WordPress's native plugin update checker.
	 *
	 * @param mixed $transient Update plugins transient.
	 * @return mixed
	 */
	public function inject_plugin_update( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}

		$remote = $this->fetch_update_info();
		if ( ! is_array( $remote ) || empty( $remote['version'] ) ) {
			return $transient;
		}

		if ( version_compare( $this->version, (string) $remote['version'], '<' ) ) {
			$transient->response[ $this->plugin_basename ] = (object) array(
				'slug'         => $this->product,
				'plugin'       => $this->plugin_basename,
				'new_version'  => (string) $remote['version'],
				'package'      => (string) ( $remote['download_url'] ?? '' ),
				'requires'     => (string) ( $remote['requires'] ?? '6.0' ),
				'tested'       => (string) ( $remote['tested'] ?? '6.7' ),
				'requires_php' => (string) ( $remote['requires_php'] ?? '7.4' ),
			);
		}

		return $transient;
	}

	/**
	 * Populate the "View version details" modal inside WordPress Plugins screen.
	 *
	 * @param mixed  $res    Existing result.
	 * @param string $action API action.
	 * @param object $args   Request args.
	 * @return mixed
	 */
	public function plugin_info_modal( $res, string $action, object $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || $args->slug !== $this->product ) {
			return $res;
		}

		$remote = $this->fetch_update_info();
		if ( ! is_array( $remote ) || empty( $remote['version'] ) ) {
			return $res;
		}

		return (object) array(
			'name'          => (string) ( $remote['name'] ?? $this->product ),
			'slug'          => $this->product,
			'version'       => (string) $remote['version'],
			'requires'      => (string) ( $remote['requires'] ?? '6.0' ),
			'tested'        => (string) ( $remote['tested'] ?? '6.7' ),
			'requires_php'  => (string) ( $remote['requires_php'] ?? '7.4' ),
			'last_updated'  => (string) ( $remote['last_updated'] ?? '' ),
			'download_link' => (string) ( $remote['download_url'] ?? '' ),
			'sections'      => array(
				'changelog' => wp_kses_post( wpautop( (string) ( $remote['changelog'] ?? '' ) ) ),
			),
		);
	}

	/**
	 * Fetch update info from KeyForge server (cached 6 hours).
	 *
	 * @return array<string, mixed>|null
	 */
	private function fetch_update_info(): ?array {
		$cache_key = 'kf_upd_' . $this->product;
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$state = $this->get_stored_state();
		$url   = add_query_arg(
			array(
				'product'     => $this->product,
				'license_key' => (string) ( $state['license_key'] ?? '' ),
				'domain'      => $this->current_domain(),
				'version'     => $this->version,
			),
			$this->server_url . 'wp-json/keyforge/v1/update-check'
		);

		$response = wp_remote_get( $url, array( 'timeout' => 15 ) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( is_array( $data ) ) {
			set_transient( $cache_key, $data, 6 * HOUR_IN_SECONDS );
			return $data;
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $body Request body.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function api_post( string $endpoint, array $body ) {
		$response = wp_remote_post(
			$this->server_url . 'wp-json/keyforge/v1/' . ltrim( $endpoint, '/' ),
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
		return is_array( $decoded ) ? $decoded : new \WP_Error( 'kf_bad_json', __( 'Invalid response from licensing server.', 'keyforge' ) );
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
