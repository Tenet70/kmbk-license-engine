<?php
/**
 * KMBK License Engine Unified Drop-In Client SDK for WordPress Plugins & Themes.
 *
 * Features:
 *  - License activation, deactivation, verification (12h cache + 72h offline grace).
 *  - Optional Ed25519 cryptographic signature verification (prevents wp_options cache spoofing).
 *  - Persistent instance_id + WP/PHP/multisite/site_url telemetry.
 *  - Native WordPress auto-updates for BOTH Plugins and Themes (including native WP Auto-Updates `no_update` support).
 *  - Fresh signed download URL resolution on `upgrader_pre_download` + SHA-256 integrity verification.
 *  - Beta / Pre-release channel opt-in, Free Trial helper (`start_trial`), and Opt-In Deactivation Feedback modal.
 *
 * Example (Plugin):
 *   require_once __DIR__ . '/KMBKLicenseEngineClient.php';
 *   $license = new KMBKLicenseEngineClient( array(
 *       'server_url'  => 'https://your-license-server.com/',
 *       'product'     => 'my-plugin-pro',
 *       'type'        => 'plugin', // or 'theme'
 *       'plugin_file' => __FILE__, // or 'theme_slug' => 'my-theme'
 *       'version'     => '1.0.0',
 *       'public_key'  => '',       // optional Ed25519 public key from Settings
 *   ) );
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
	private string $type;
	private string $plugin_file;
	private string $plugin_basename;
	private string $theme_slug;
	private string $version;
	private string $public_key;
	private bool $beta;
	private string $option_key;
	private string $cache_key;

	/**
	 * @param array<string, mixed> $config server_url, product, version, type (plugin|theme), plugin_file, theme_slug, public_key, beta.
	 */
	public function __construct( array $config ) {
		$this->server_url      = trailingslashit( (string) ( $config['server_url'] ?? '' ) );
		$this->product         = sanitize_title( (string) ( $config['product'] ?? '' ) );
		$this->type            = 'theme' === sanitize_key( (string) ( $config['type'] ?? 'plugin' ) ) ? 'theme' : 'plugin';
		$this->plugin_file     = (string) ( $config['plugin_file'] ?? '' );
		$this->plugin_basename = '' !== $this->plugin_file ? plugin_basename( $this->plugin_file ) : $this->product . '/' . $this->product . '.php';
		$this->theme_slug      = sanitize_title( (string) ( $config['theme_slug'] ?? $this->product ) );
		$this->version         = (string) ( $config['version'] ?? '1.0.0' );
		$this->public_key      = trim( (string) ( $config['public_key'] ?? '' ) );
		$this->beta            = ! empty( $config['beta'] );
		$this->option_key      = 'kmbk_license_engine_license_' . $this->product;
		$this->cache_key       = 'kmbk_license_engine_cache_' . $this->product;

		if ( '' !== $this->server_url && '' !== $this->product ) {
			if ( 'theme' === $this->type ) {
				add_filter( 'pre_set_site_transient_update_themes', array( $this, 'inject_theme_update' ) );
			} elseif ( '' !== $this->plugin_file ) {
				add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'inject_plugin_update' ) );
				add_filter( 'plugins_api', array( $this, 'plugin_info_modal' ), 20, 3 );
			}

			// Refresh expiring signed download URLs right before WP downloads & optionally check SHA-256.
			add_filter( 'upgrader_pre_download', array( $this, 'refresh_and_verify_download' ), 10, 3 );

			if ( is_admin() ) {
				add_action( 'admin_notices', array( $this, 'render_grace_period_notice' ) );
				add_action( 'wp_ajax_kmbkle_dismiss_grace_' . $this->product, array( $this, 'ajax_dismiss_grace_notice' ) );
			}
		}
	}

	/**
	 * Activate a license key for the current WordPress site.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function activate( string $license_key ) {
		$license_key = strtoupper( trim( $license_key ) );
		$state       = $this->get_stored_state();
		$response    = $this->api_post(
			'activate',
			array(
				'license_key'  => $license_key,
				'product'      => $this->product,
				'domain'       => $this->current_domain(),
				'site_url'     => home_url( '/' ),
				'instance_id'  => (string) ( $state['instance_id'] ?? '' ),
				'version'      => $this->version,
				'wp_version'   => (string) get_bloginfo( 'version' ),
				'php_version'  => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
				'is_multisite' => is_multisite() ? 1 : 0,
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

		if ( ! $this->verify_payload_signature( $response ) ) {
			return new \WP_Error( 'kmbkle_bad_sig', __( 'License server signature verification failed.', 'kmbk-license-engine' ) );
		}

		$this->store_state( $license_key, $response );
		delete_transient( 'kmbkle_upd_' . $this->product );
		return $response;
	}

	/**
	 * Request and activate a self-service free trial license (when enabled on the product).
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function start_trial( string $email, string $customer_name = '' ) {
		$response = $this->api_post(
			'trial',
			array(
				'product'       => $this->product,
				'email'         => sanitize_email( $email ),
				'customer_name' => sanitize_text_field( $customer_name ),
				'domain'        => $this->current_domain(),
				'site_url'      => home_url( '/' ),
				'version'       => $this->version,
				'wp_version'    => (string) get_bloginfo( 'version' ),
				'php_version'   => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response['valid'] ) || empty( $response['license_key'] ) ) {
			return new \WP_Error(
				(string) ( $response['code'] ?? 'trial_failed' ),
				(string) ( $response['message'] ?? __( 'Could not start free trial.', 'kmbk-license-engine' ) )
			);
		}

		if ( ! $this->verify_payload_signature( $response ) ) {
			return new \WP_Error( 'kmbkle_bad_sig', __( 'License server signature verification failed.', 'kmbk-license-engine' ) );
		}

		$this->store_state( (string) $response['license_key'], $response );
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
				'site_url'    => home_url( '/' ),
				'instance_id' => (string) ( $state['instance_id'] ?? '' ),
			)
		);

		delete_option( $this->option_key );
		delete_transient( $this->cache_key );
		delete_transient( 'kmbkle_upd_' . $this->product );
		return true;
	}

	/**
	 * Verify current license (uses 12-hour cache + 72-hour offline grace period + optional Ed25519 signature check).
	 * Respects server-side Expiry Grace Period (`grace_period`) and Free-Tier Fallback (`expired_fallback`).
	 *
	 * @return array<string, mixed>
	 */
	public function get_status( bool $force_refresh = false ): array {
		$state = $this->get_stored_state();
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

		if ( ! $force_refresh ) {
			$cached = get_transient( $this->cache_key );
			if ( is_array( $cached ) && ! $this->is_grace_window_elapsed( $cached ) ) {
				if ( empty( $cached['valid'] ) && 'expired_fallback' !== (string) ( $cached['status'] ?? '' ) ) {
					return $cached;
				}
				if ( $this->verify_payload_signature( $cached ) ) {
					return $cached;
				}
			}

			// Fallback to persisted wp_options state when transients are cleared or evicted.
			$last_ok   = (int) ( $state['last_verified'] ?? 0 );
			$stored    = is_array( $state['data'] ?? null ) ? $state['data'] : array();
			$st_status = (string) ( $stored['status'] ?? '' );
			$ttl       = 'expired_fallback' === $st_status ? HOUR_IN_SECONDS : ( 12 * HOUR_IN_SECONDS );
			$is_usable = ! empty( $stored['valid'] ) || ! empty( $stored['pro_active'] ) || 'expired_fallback' === $st_status;

			if ( $is_usable && ! $this->is_grace_window_elapsed( $stored ) && ( time() - $last_ok ) < $ttl && $this->verify_payload_signature( $stored ) ) {
				$remaining = max( 60, $ttl - ( time() - $last_ok ) );
				set_transient( $this->cache_key, $stored, $remaining );
				return $stored;
			}
		}

		$remote = $this->api_post(
			'verify',
			array(
				'license_key' => $key,
				'product'     => $this->product,
				'domain'      => $this->current_domain(),
				'site_url'    => home_url( '/' ),
				'instance_id' => (string) ( $state['instance_id'] ?? '' ),
				'version'     => $this->version,
				'wp_version'  => (string) get_bloginfo( 'version' ),
				'php_version' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
			)
		);

		// Network error: honor 72-hour offline grace window (still verifying Ed25519 signature if public_key is set).
		if ( is_wp_error( $remote ) ) {
			$last_ok = (int) ( $state['last_verified'] ?? 0 );
			$stored  = is_array( $state['data'] ?? null ) ? $state['data'] : array();
			if ( ! empty( $stored ) && ( time() - $last_ok ) < ( 72 * HOUR_IN_SECONDS ) && $this->verify_payload_signature( $stored ) ) {
				if ( $this->is_grace_window_elapsed( $stored ) ) {
					$fallback = array_merge(
						$stored,
						array(
							'valid'           => false,
							'pro_active'      => false,
							'updates_enabled' => false,
							'status'          => 'expired_fallback',
							'tier'            => 'free',
							'entitlements'    => array(),
						)
					);
					set_transient( $this->cache_key, $fallback, HOUR_IN_SECONDS );
					return $fallback;
				}
				if ( ! empty( $stored['valid'] ) || ! empty( $stored['pro_active'] ) || 'expired_fallback' === (string) ( $stored['status'] ?? '' ) ) {
					set_transient( $this->cache_key, $stored, HOUR_IN_SECONDS );
					return $stored;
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
			);
		}

		$remote_status = strtolower( (string) ( $remote['status'] ?? '' ) );
		$remote_pro    = array_key_exists( 'pro_active', $remote ) ? ! empty( $remote['pro_active'] ) : ! empty( $remote['valid'] );

		if ( $remote_pro && $this->verify_payload_signature( $remote ) ) {
			$this->store_state( $key, $remote, 12 * HOUR_IN_SECONDS );
			return $remote;
		}

		if ( 'expired_fallback' === $remote_status && $this->verify_payload_signature( $remote ) ) {
			// Preserve license_key and instance_id so renewing later automatically restores Pro.
			$this->store_state( $key, $remote, HOUR_IN_SECONDS );
			return $remote;
		}

		$invalid = array(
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
		set_transient( $this->cache_key, $invalid, HOUR_IN_SECONDS );
		return $invalid;
	}

	/**
	 * Whether Pro features are currently active (true during both `active` and `grace_period`).
	 */
	public function is_pro_active(): bool {
		$status = $this->get_status();
		if ( array_key_exists( 'pro_active', $status ) ) {
			return ! empty( $status['pro_active'] );
		}
		return ! empty( $status['valid'] );
	}

	/**
	 * Alias for `is_pro_active()` for backwards compatibility.
	 */
	public function is_pro(): bool {
		return $this->is_pro_active();
	}

	/**
	 * Whether the license has expired and is currently inside its grace period.
	 */
	public function is_in_grace_period(): bool {
		$status = $this->get_status();
		return 'grace_period' === strtolower( (string) ( $status['status'] ?? '' ) ) && $this->is_pro_active();
	}

	/**
	 * Number of whole days remaining in the expiry grace period (0 if not in grace period).
	 */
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
		return max( 1, (int) ceil( ( $grace_ts - time() ) / DAY_IN_SECONDS ) );
	}

	/**
	 * Whether automatic Pro updates are currently permitted for this site.
	 */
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
		$status       = $this->get_status();
		$entitlements = is_array( $status['entitlements'] ?? null ) ? $status['entitlements'] : array();
		return in_array( sanitize_key( $feature ), $entitlements, true );
	}

	/**
	 * Display a dismissible wp-admin warning banner when the license is in its expiry grace period.
	 */
	public function render_grace_period_notice(): void {
		if ( ! current_user_can( 'manage_options' ) || ! $this->is_in_grace_period() ) {
			return;
		}

		$status        = $this->get_status();
		$grace_ends_at = (string) ( $status['grace_ends_at'] ?? '' );
		$dismiss_meta  = 'kmbkle_grace_dismissed_' . $this->product;
		$user_id       = get_current_user_id();
		if ( $user_id > 0 && '' !== $grace_ends_at && (string) get_user_meta( $user_id, $dismiss_meta, true ) === $grace_ends_at ) {
			return;
		}

		$days_left    = $this->get_grace_days_remaining();
		$product_name = (string) ( $status['product_name'] ?? $this->product );
		$renewal_url  = (string) ( $status['renewal_url'] ?? '' );
		$nonce        = wp_create_nonce( 'kmbkle_dismiss_grace_' . $this->product );
		$notice_id    = 'kmbkle-grace-notice-' . sanitize_html_class( $this->product );
		?>
		<div id="<?php echo esc_attr( $notice_id ); ?>" class="notice notice-warning is-dismissible">
			<p>
				<strong><?php echo esc_html( $product_name ); ?>:</strong>
				<?php
				printf(
					/* translators: %d: number of days remaining in grace period */
					esc_html( _n( 'Your Pro license has expired. You have %d day remaining in your grace period before Pro features revert to the Free tier.', 'Your Pro license has expired. You have %d days remaining in your grace period before Pro features revert to the Free tier.', $days_left, 'kmbk-license-engine' ) ),
					(int) $days_left
				);
				?>
				<?php if ( '' !== $renewal_url ) : ?>
					<a href="<?php echo esc_url( $renewal_url ); ?>" target="_blank" rel="noopener noreferrer" class="button button-small button-primary" style="margin-left:8px;vertical-align:baseline;">
						<?php esc_html_e( 'Renew License', 'kmbk-license-engine' ); ?>
					</a>
				<?php endif; ?>
			</p>
		</div>
		<script>
		(function(){
			var el = document.getElementById('<?php echo esc_js( $notice_id ); ?>');
			if (!el) return;
			el.addEventListener('click', function(e){
				if (!e.target || !e.target.classList.contains('notice-dismiss')) return;
				var body = new URLSearchParams();
				body.append('action', '<?php echo esc_js( 'kmbkle_dismiss_grace_' . $this->product ); ?>');
				body.append('nonce', '<?php echo esc_js( $nonce ); ?>');
				body.append('grace_ends_at', '<?php echo esc_js( $grace_ends_at ); ?>');
				fetch(typeof ajaxurl !== 'undefined' ? ajaxurl : '<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>', {
					method: 'POST',
					credentials: 'same-origin',
					headers: {'Content-Type': 'application/x-www-form-urlencoded'},
					body: body.toString()
				}).catch(function(){});
			});
		})();
		</script>
		<?php
	}

	/**
	 * AJAX handler to persist dismissal of the grace period warning banner for the current grace window.
	 */
	public function ajax_dismiss_grace_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'kmbkle_dismiss_grace_' . $this->product ) ) {
			wp_send_json_error( null, 403 );
		}
		$grace_ends_at = isset( $_POST['grace_ends_at'] ) ? sanitize_text_field( wp_unslash( $_POST['grace_ends_at'] ) ) : '';
		$user_id       = get_current_user_id();
		if ( $user_id > 0 && '' !== $grace_ends_at ) {
			update_user_meta( $user_id, 'kmbkle_grace_dismissed_' . $this->product, $grace_ends_at );
		}
		wp_send_json_success();
	}

	/**
	 * Enable an opt-in deactivation feedback modal on the WordPress Plugins page (posts to POST /feedback).
	 */
	public function enable_deactivation_feedback(): void {
		if ( ! is_admin() || 'plugin' !== $this->type || '' === $this->plugin_basename ) {
			return;
		}
		add_action( 'admin_footer-plugins.php', array( $this, 'render_deactivation_modal' ) );
	}

	public function render_deactivation_modal(): void {
		$state      = $this->get_stored_state();
		$endpoint   = esc_url( $this->server_url . 'wp-json/kmbk-license-engine/v1/feedback' );
		$slug       = esc_js( $this->product );
		$basename   = esc_js( $this->plugin_basename );
		$version    = esc_js( $this->version );
		$wp_ver     = esc_js( (string) get_bloginfo( 'version' ) );
		$php_ver    = esc_js( PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION );
		$domain     = esc_js( $this->current_domain() );
		$lic_key    = esc_js( (string) ( $state['license_key'] ?? '' ) );
		$modal_id   = 'kmbkle-fb-modal-' . sanitize_html_class( $this->product );
		?>
		<div id="<?php echo esc_attr( $modal_id ); ?>" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:100000;align-items:center;justify-content:center;">
			<div style="background:#fff;border-radius:10px;padding:22px 24px;max-width:440px;width:92%;box-shadow:0 12px 32px rgba(0,0,0,.22);">
				<h3 style="margin:0 0 8px;"><?php esc_html_e( 'Quick Feedback (Optional)', 'kmbk-license-engine' ); ?></h3>
				<p style="margin:0 0 12px;color:#475569;font-size:13px;"><?php esc_html_e( 'Help us improve — why are you deactivating?', 'kmbk-license-engine' ); ?></p>
				<div style="display:flex;flex-direction:column;gap:6px;margin-bottom:12px;font-size:13px;">
					<label><input type="radio" name="kmbkle_fb_reason" value="temporary" checked /> <?php esc_html_e( 'Temporary deactivation / debugging', 'kmbk-license-engine' ); ?></label>
					<label><input type="radio" name="kmbkle_fb_reason" value="missing_feature" /> <?php esc_html_e( 'Missing a feature I needed', 'kmbk-license-engine' ); ?></label>
					<label><input type="radio" name="kmbkle_fb_reason" value="bug_or_conflict" /> <?php esc_html_e( 'Found a bug or plugin conflict', 'kmbk-license-engine' ); ?></label>
					<label><input type="radio" name="kmbkle_fb_reason" value="found_alternative" /> <?php esc_html_e( 'Switched to another solution', 'kmbk-license-engine' ); ?></label>
					<label><input type="radio" name="kmbkle_fb_reason" value="other" /> <?php esc_html_e( 'Other', 'kmbk-license-engine' ); ?></label>
				</div>
				<textarea class="kmbkle-fb-details" rows="2" style="width:100%;margin-bottom:12px;" placeholder="<?php esc_attr_e( 'Optional details...', 'kmbk-license-engine' ); ?>"></textarea>
				<div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
					<a href="#" class="kmbkle-fb-skip" style="font-size:12px;color:#64748b;"><?php esc_html_e( 'Skip & Deactivate', 'kmbk-license-engine' ); ?></a>
					<div>
						<button type="button" class="button kmbkle-fb-cancel"><?php esc_html_e( 'Cancel', 'kmbk-license-engine' ); ?></button>
						<button type="button" class="button button-primary kmbkle-fb-submit"><?php esc_html_e( 'Submit & Deactivate', 'kmbk-license-engine' ); ?></button>
					</div>
				</div>
			</div>
		</div>
		<script>
		(function(){
			var modal = document.getElementById('<?php echo esc_js( $modal_id ); ?>');
			var row = document.querySelector('tr[data-plugin="<?php echo $basename; ?>"] .deactivate a');
			if (!modal || !row) return;
			var targetHref = row.getAttribute('href');
			row.addEventListener('click', function(e){
				e.preventDefault();
				modal.style.display = 'flex';
			});
			modal.querySelector('.kmbkle-fb-cancel').addEventListener('click', function(){ modal.style.display = 'none'; });
			modal.querySelector('.kmbkle-fb-skip').addEventListener('click', function(e){ e.preventDefault(); window.location.href = targetHref; });
			modal.querySelector('.kmbkle-fb-submit').addEventListener('click', function(){
				var checked = modal.querySelector('input[name="kmbkle_fb_reason"]:checked');
				var details = modal.querySelector('.kmbkle-fb-details').value || '';
				fetch('<?php echo $endpoint; ?>', {
					method: 'POST',
					headers: {'Content-Type': 'application/json'},
					body: JSON.stringify({
						product: '<?php echo $slug; ?>',
						license_key: '<?php echo $lic_key; ?>',
						domain: '<?php echo $domain; ?>',
						version: '<?php echo $version; ?>',
						wp_version: '<?php echo $wp_ver; ?>',
						php_version: '<?php echo $php_ver; ?>',
						reason: checked ? checked.value : 'other',
						details: details
					})
				}).catch(function(){}).finally(function(){ window.location.href = targetHref; });
			});
		})();
		</script>
		<?php
	}

	/**
	 * Render a drop-in License Activation widget inside your plugin or theme's Settings page.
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
		$active = $this->is_pro_active();
		$grace  = $this->is_in_grace_period();
		$fb     = 'expired_fallback' === strtolower( (string) ( $status['status'] ?? '' ) );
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
					if ( $grace ) {
						printf(
							/* translators: %d: days remaining */
							esc_html__( 'Status: Grace Period (%d days remaining before reverting to Free tier)', 'kmbk-license-engine' ),
							(int) $this->get_grace_days_remaining()
						);
						if ( ! empty( $status['renewal_url'] ) ) {
							echo ' • <a href="' . esc_url( (string) $status['renewal_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Renew License', 'kmbk-license-engine' ) . '</a>';
						}
					} elseif ( $active ) {
						printf(
							/* translators: 1: tier, 2: expires */
							esc_html__( 'Status: Active (%1$s) — Expires: %2$s', 'kmbk-license-engine' ),
							esc_html( strtoupper( (string) ( $status['tier'] ?? 'PRO' ) ) ),
							! empty( $status['expires_at'] ) ? esc_html( (string) $status['expires_at'] ) : esc_html__( 'Lifetime', 'kmbk-license-engine' )
						);
						if ( ! empty( $status['is_staging'] ) ) {
							echo ' • <strong>' . esc_html__( 'Staging Site (Exempt)', 'kmbk-license-engine' ) . '</strong>';
						}
					} elseif ( $fb ) {
						esc_html_e( 'License expired — running in Free tier fallback mode (Pro features & updates paused; renewing automatically restores Pro).', 'kmbk-license-engine' );
						if ( ! empty( $status['renewal_url'] ) ) {
							echo ' <a href="' . esc_url( (string) $status['renewal_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Renew License', 'kmbk-license-engine' ) . '</a>';
						}
					} else {
						esc_html_e( 'Running Free edition. Enter a valid license key to unlock Pro features and automatic updates.', 'kmbk-license-engine' );
					}
					?>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Hook into WordPress's native plugin update checker (also populates `no_update` so native WP auto-updates work).
	 *
	 * @param mixed $transient Update plugins transient.
	 * @return mixed
	 */
	public function inject_plugin_update( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}

		$state = $this->get_stored_state();
		if ( ! empty( $state['license_key'] ) && ! $this->are_updates_enabled() ) {
			unset( $transient->response[ $this->plugin_basename ] );
			return $transient;
		}

		$remote = $this->fetch_update_info();
		if ( ! is_array( $remote ) || empty( $remote['version'] ) ) {
			return $transient;
		}

		$item = (object) array(
			'id'             => $this->server_url . $this->product,
			'slug'           => $this->product,
			'plugin'         => $this->plugin_basename,
			'new_version'    => (string) $remote['version'],
			'url'            => (string) ( $remote['homepage'] ?? '' ),
			'package'        => (string) ( $remote['download_url'] ?? '' ),
			'icons'          => is_array( $remote['icons'] ?? null ) ? $remote['icons'] : array(),
			'banners'        => is_array( $remote['banners'] ?? null ) ? $remote['banners'] : array(),
			'requires'       => (string) ( $remote['requires'] ?? '6.0' ),
			'tested'         => (string) ( $remote['tested'] ?? '6.7' ),
			'requires_php'   => (string) ( $remote['requires_php'] ?? '7.4' ),
			'upgrade_notice' => (string) ( $remote['upgrade_notice'] ?? '' ),
		);

		if ( version_compare( $this->version, (string) $remote['version'], '<' ) ) {
			$transient->response[ $this->plugin_basename ] = $item;
			unset( $transient->no_update[ $this->plugin_basename ] );
		} else {
			$transient->no_update[ $this->plugin_basename ] = $item;
			unset( $transient->response[ $this->plugin_basename ] );
		}

		return $transient;
	}

	/**
	 * Hook into WordPress's native theme update checker (also populates `no_update` for native WP auto-updates).
	 *
	 * @param mixed $transient Update themes transient.
	 * @return mixed
	 */
	public function inject_theme_update( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}

		$state = $this->get_stored_state();
		if ( ! empty( $state['license_key'] ) && ! $this->are_updates_enabled() ) {
			unset( $transient->response[ $this->theme_slug ] );
			return $transient;
		}

		$remote = $this->fetch_update_info();
		if ( ! is_array( $remote ) || empty( $remote['version'] ) ) {
			return $transient;
		}

		$theme_data = array(
			'theme'        => $this->theme_slug,
			'new_version'  => (string) $remote['version'],
			'url'          => (string) ( $remote['homepage'] ?? '' ),
			'package'      => (string) ( $remote['download_url'] ?? '' ),
			'requires'     => (string) ( $remote['requires'] ?? '6.0' ),
			'requires_php' => (string) ( $remote['requires_php'] ?? '7.4' ),
		);

		if ( version_compare( $this->version, (string) $remote['version'], '<' ) ) {
			$transient->response[ $this->theme_slug ] = $theme_data;
			unset( $transient->no_update[ $this->theme_slug ] );
		} else {
			$transient->no_update[ $this->theme_slug ] = $theme_data;
			unset( $transient->response[ $this->theme_slug ] );
		}

		return $transient;
	}

	/**
	 * Refresh expired signed download URLs right before WP Upgrader downloads & verify optional SHA-256 checksum.
	 *
	 * @param bool|string|\WP_Error $reply    Existing reply.
	 * @param string                $package  Package URL.
	 * @param object                $upgrader WP_Upgrader instance.
	 * @return bool|string|\WP_Error
	 */
	public function refresh_and_verify_download( $reply, string $package, $upgrader ) {
		if ( false !== $reply || '' === $package ) {
			return $reply;
		}

		$expected_prefix = $this->server_url . 'wp-json/kmbk-license-engine/v1/download';
		if ( 0 !== strpos( $package, $expected_prefix ) ) {
			return $reply;
		}

		$query_str = (string) wp_parse_url( $package, PHP_URL_QUERY );
		$params    = array();
		parse_str( $query_str, $params );
		if ( (string) ( $params['product'] ?? '' ) !== $this->product ) {
			return $reply;
		}

		$fresh_url = $package;
		$sha256    = '';

		// If the signed URL is expired or expires within 2 minutes, fetch a fresh signed URL from /update-check.
		$exp = (int) ( $params['expires'] ?? 0 );
		if ( $exp < ( time() + 120 ) ) {
			$fresh = $this->fetch_update_info( true );
			if ( is_array( $fresh ) && ! empty( $fresh['download_url'] ) ) {
				$fresh_url = (string) $fresh['download_url'];
				$sha256    = (string) ( $fresh['sha256'] ?? '' );
			}
		} else {
			$cached = get_transient( 'kmbkle_upd_' . $this->product );
			if ( is_array( $cached ) && ! empty( $cached['sha256'] ) ) {
				$sha256 = (string) $cached['sha256'];
			}
		}

		if ( $fresh_url === $package && '' === $sha256 ) {
			return $reply;
		}

		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$tmp = download_url( $fresh_url, 300 );
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}

		if ( '' !== $sha256 ) {
			$actual = (string) ( @hash_file( 'sha256', $tmp ) ?: '' );
			if ( '' !== $actual && ! hash_equals( strtolower( $sha256 ), strtolower( $actual ) ) ) {
				@unlink( $tmp );
				return new \WP_Error( 'kmbkle_sha256_mismatch', __( 'Downloaded release archive failed SHA-256 integrity verification.', 'kmbk-license-engine' ) );
			}
		}

		return $tmp;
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

		$sections = array(
			'changelog' => wp_kses_post( wpautop( (string) ( $remote['changelog'] ?? '' ) ) ),
		);
		if ( ! empty( $remote['description'] ) ) {
			$sections['description'] = wp_kses_post( wpautop( (string) $remote['description'] ) );
		}

		return (object) array(
			'name'           => (string) ( $remote['name'] ?? $this->product ),
			'slug'           => $this->product,
			'version'        => (string) $remote['version'],
			'homepage'       => (string) ( $remote['homepage'] ?? '' ),
			'requires'       => (string) ( $remote['requires'] ?? '6.0' ),
			'tested'         => (string) ( $remote['tested'] ?? '6.7' ),
			'requires_php'   => (string) ( $remote['requires_php'] ?? '7.4' ),
			'last_updated'   => (string) ( $remote['last_updated'] ?? '' ),
			'download_link'  => (string) ( $remote['download_url'] ?? '' ),
			'upgrade_notice' => (string) ( $remote['upgrade_notice'] ?? '' ),
			'icons'          => is_array( $remote['icons'] ?? null ) ? $remote['icons'] : array(),
			'banners'        => is_array( $remote['banners'] ?? null ) ? $remote['banners'] : array(),
			'sections'       => $sections,
		);
	}

	/**
	 * Fetch update info from KMBK License Engine server (cached 6 hours).
	 *
	 * @return array<string, mixed>|null
	 */
	private function fetch_update_info( bool $force_refresh = false ): ?array {
		$cache_key = 'kmbkle_upd_' . $this->product;
		if ( ! $force_refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$state = $this->get_stored_state();
		if ( ! empty( $state['license_key'] ) && ! $this->are_updates_enabled() ) {
			return null;
		}
		$args  = array(
			'product'     => $this->product,
			'license_key' => (string) ( $state['license_key'] ?? '' ),
			'domain'      => $this->current_domain(),
			'site_url'    => home_url( '/' ),
			'instance_id' => (string) ( $state['instance_id'] ?? '' ),
			'version'     => $this->version,
			'wp_version'  => (string) get_bloginfo( 'version' ),
			'php_version' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
		);
		if ( $this->beta ) {
			$args['beta'] = 1;
		}

		$url      = add_query_arg( $args, $this->server_url . 'wp-json/kmbk-license-engine/v1/update-check' );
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
	 * Verify Ed25519 signature on a license payload whenever `public_key` is configured and ext-sodium is present.
	 *
	 * @param array<string, mixed> $payload License payload.
	 */
	private function verify_payload_signature( array $payload ): bool {
		if ( '' === $this->public_key ) {
			return true;
		}
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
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

		$entitlements = is_array( $payload['entitlements'] ?? null ) ? $payload['entitlements'] : array();
		sort( $entitlements );
		$covered = is_array( $payload['covered_products'] ?? null ) ? $payload['covered_products'] : array();
		sort( $covered );

		$message = implode(
			'|',
			array(
				! empty( $payload['valid'] ) ? '1' : '0',
				strtoupper( (string) ( $payload['license_key'] ?? '' ) ),
				strtolower( (string) ( $payload['product'] ?? '' ) ),
				strtolower( (string) ( $payload['tier'] ?? '' ) ),
				implode( ',', $entitlements ),
				implode( ',', $covered ),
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
	 * Check whether a cached `grace_period` payload has already passed its `grace_ends_at` timestamp.
	 *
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

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		if ( 429 === $status_code || $status_code >= 500 ) {
			return new \WP_Error(
				'kmbkle_http_' . $status_code,
				sprintf( __( 'Licensing server temporarily unavailable (HTTP %d).', 'kmbk-license-engine' ), $status_code )
			);
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return is_array( $decoded ) ? $decoded : new \WP_Error( 'kmbkle_bad_json', __( 'Invalid response from licensing server.', 'kmbk-license-engine' ) );
	}

	/**
	 * @param array<string, mixed> $data Verified license payload.
	 * @param int                  $ttl  Transient cache TTL in seconds.
	 */
	private function store_state( string $license_key, array $data, int $ttl = 0 ): void {
		$prev        = $this->get_stored_state();
		$instance_id = ! empty( $data['instance_id'] ) ? (string) $data['instance_id'] : (string) ( $prev['instance_id'] ?? '' );
		$cache_ttl   = $ttl > 0 ? $ttl : ( 12 * HOUR_IN_SECONDS );

		update_option(
			$this->option_key,
			array(
				'license_key'   => $license_key,
				'instance_id'   => $instance_id,
				'last_verified' => time(),
				'data'          => $data,
			),
			false
		);
		set_transient( $this->cache_key, $data, $cache_ttl );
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
