<?php
/**
 * KMBK License Engine Tabbed Settings Page.
 *
 * Free Core provides the "General & Emails" tab (key defaults, staging exemptions,
 * domain/IP blocklist, Ed25519 signing keys, delivery & expiry reminder emails).
 * KMBK License Engine Pro registers Integrations, Portal & API, and License tabs via filters/actions.
 *
 * @package KMBKLicenseEngine\Admin
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Admin;

use KMBKLicenseEngine\Security\CryptoSigner;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SettingsPage {

	public function handle_actions(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Regenerate Ed25519 / HMAC cryptographic signing keypair.
		if ( ! empty( $_POST['kmbkle_regen_signing_nonce'] ) ) {
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kmbkle_regen_signing_nonce'] ) ), 'kmbkle_regen_signing_keys' ) ) {
				CryptoSigner::regenerate_keys();
				wp_safe_redirect( add_query_arg( array( 'page' => 'kmbk-license-engine-settings', 'tab' => 'general', 'kmbkle_msg' => 'keys_regenerated' ), admin_url( 'admin.php' ) ) );
				exit;
			}
		}

		if ( empty( $_POST['kmbkle_settings_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kmbkle_settings_nonce'] ) ), 'kmbkle_save_settings' ) ) {
			return;
		}

		$existing = get_option( 'kmbk_license_engine_settings', array() );
		if ( ! is_array( $existing ) ) {
			$existing = array();
		}

		$raw_prefix = isset( $_POST['key_prefix'] ) ? sanitize_text_field( wp_unslash( $_POST['key_prefix'] ) ) : 'KMBK';
		$key_prefix = strtoupper( (string) preg_replace( '/[^A-Z0-9]/i', '', $raw_prefix ) );
		if ( '' === $key_prefix ) {
			$key_prefix = 'KMBK';
		}

		$updated = array_merge(
			$existing,
			array(
				'key_prefix'               => $key_prefix,
				'rate_limit_per_minute'    => max( 10, absint( $_POST['rate_limit_per_minute'] ?? 60 ) ),
				'expiry_grace_days'        => isset( $_POST['expiry_grace_days'] ) ? max( 0, absint( $_POST['expiry_grace_days'] ) ) : 14,
				'expiry_free_fallback'     => ! empty( $_POST['expiry_free_fallback'] ) ? 1 : 0,
				'exempt_staging_domains'   => ! empty( $_POST['exempt_staging_domains'] ) ? 1 : 0,
				'custom_staging_patterns'  => sanitize_textarea_field( (string) wp_unslash( $_POST['custom_staging_patterns'] ?? '' ) ),
				'blocked_domains_ips'      => sanitize_textarea_field( (string) wp_unslash( $_POST['blocked_domains_ips'] ?? '' ) ),
				'trust_proxy_headers'      => ! empty( $_POST['trust_proxy_headers'] ) ? 1 : 0,
				'send_delivery_email'      => ! empty( $_POST['send_delivery_email'] ) ? 1 : 0,
				'email_from_name'          => sanitize_text_field( (string) wp_unslash( $_POST['email_from_name'] ?? '' ) ),
				'email_from_address'       => sanitize_email( (string) wp_unslash( $_POST['email_from_address'] ?? '' ) ),
				'email_subject'            => sanitize_text_field( (string) wp_unslash( $_POST['email_subject'] ?? '' ) ),
				'email_body'               => sanitize_textarea_field( (string) wp_unslash( $_POST['email_body'] ?? '' ) ),
				'enable_expiry_reminders'  => ! empty( $_POST['enable_expiry_reminders'] ) ? 1 : 0,
				'reminder_schedule_days'   => sanitize_text_field( (string) wp_unslash( $_POST['reminder_schedule_days'] ?? '30, 7, 0, -7' ) ),
				'reminder_email_subject'   => sanitize_text_field( (string) wp_unslash( $_POST['reminder_email_subject'] ?? '' ) ),
				'reminder_email_body'      => sanitize_textarea_field( (string) wp_unslash( $_POST['reminder_email_body'] ?? '' ) ),
				'delete_data_on_uninstall' => ! empty( $_POST['delete_data_on_uninstall'] ) ? 1 : 0,
			)
		);

		update_option( 'kmbk_license_engine_settings', $updated );
		wp_safe_redirect( add_query_arg( array( 'page' => 'kmbk-license-engine-settings', 'tab' => 'general', 'kmbkle_msg' => 'saved' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public function render(): void {
		$s = get_option( 'kmbk_license_engine_settings', array() );
		if ( ! is_array( $s ) ) {
			$s = array();
		}

		$tabs = array(
			'general' => __( 'General, Security & Emails', 'kmbk-license-engine' ),
		);

		/**
		 * Allow KMBK License Engine Pro and extensions to register additional settings tabs.
		 *
		 * @param array<string, string> $tabs Tab slug => label.
		 */
		$tabs = (array) apply_filters( 'kmbk_license_engine_settings_tabs', $tabs );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$active_tab = sanitize_key( (string) wp_unslash( $_GET['tab'] ?? 'general' ) );
		if ( ! array_key_exists( $active_tab, $tabs ) ) {
			$active_tab = 'general';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$msg = sanitize_key( (string) wp_unslash( $_GET['kmbkle_msg'] ?? '' ) );
		?>
		<div class="wrap kmbkle-admin-wrap">
			<?php
			AdminMenu::render_header(
				__( 'KMBK License Engine Settings', 'kmbk-license-engine' ),
				kmbk_license_engine()->is_pro()
					? __( 'Configure license defaults, staging exemptions, cryptographic signing, checkout webhooks, S3/R2 offload, customer portal, and emails.', 'kmbk-license-engine' )
					: __( 'Configure license defaults, staging domain exemptions, blocklists, cryptographic signing, and delivery/reminder emails.', 'kmbk-license-engine' )
			);
			?>

			<?php if ( 'saved' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'kmbk-license-engine' ); ?></p></div>
			<?php elseif ( 'portal_created' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Customer License Portal page created and assigned!', 'kmbk-license-engine' ); ?></p></div>
			<?php elseif ( 'keys_regenerated' === $msg ) : ?>
				<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'Signing keypair regenerated. Update any distributed plugins that embed the Ed25519 public key.', 'kmbk-license-engine' ); ?></p></div>
			<?php endif; ?>

			<?php if ( count( $tabs ) > 1 ) : ?>
				<nav class="kmbkle-tabs">
					<?php foreach ( $tabs as $slug => $label ) : ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-settings&tab=' . $slug ) ); ?>" class="kmbkle-tab <?php echo $active_tab === $slug ? 'is-active' : ''; ?>">
							<?php echo esc_html( $label ); ?>
						</a>
					<?php endforeach; ?>
				</nav>
			<?php endif; ?>

			<?php if ( 'general' === $active_tab ) : ?>
				<?php $this->render_general_tab( $s ); ?>
			<?php else : ?>
				<div class="kmbkle-panel">
					<?php
					/**
					 * Render custom settings tab content (e.g., Pro Integrations, Portal & API, License).
					 *
					 * @param array<string, mixed> $s Current KMBK License Engine settings array.
					 */
					do_action( 'kmbk_license_engine_render_settings_tab_' . $active_tab, $s );
					?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the General, Security & Emails settings tab.
	 *
	 * @param array<string, mixed> $s Settings array.
	 */
	private function render_general_tab( array $s ): void {
		$sign_alg = CryptoSigner::get_algorithm();
		$pub_key  = CryptoSigner::get_public_key();
		?>
		<form method="post" class="kmbkle-panel">
			<?php wp_nonce_field( 'kmbkle_save_settings', 'kmbkle_settings_nonce' ); ?>

			<h2><?php esc_html_e( 'License Key, Staging & Security Rules', 'kmbk-license-engine' ); ?></h2>
			<table class="form-table">
				<tr>
					<th><label for="kmbkle_key_prefix"><?php esc_html_e( 'Default Key Prefix & Rate Limit', 'kmbk-license-engine' ); ?></label></th>
					<td>
						<input type="text" id="kmbkle_key_prefix" name="key_prefix" value="<?php echo esc_attr( (string) ( $s['key_prefix'] ?? 'KMBK' ) ); ?>" style="width:90px;text-transform:uppercase;" placeholder="KMBK" />
						<label style="margin-left:14px;"><?php esc_html_e( 'Max requests/min per IP:', 'kmbk-license-engine' ); ?>
							<input type="number" name="rate_limit_per_minute" min="10" value="<?php echo esc_attr( (string) ( $s['rate_limit_per_minute'] ?? 60 ) ); ?>" style="width:80px;" />
						</label>
						<label style="margin-left:14px;">
							<input type="checkbox" name="trust_proxy_headers" value="1" <?php checked( ! empty( $s['trust_proxy_headers'] ) ); ?> />
							<?php esc_html_e( 'Trust Cloudflare / Proxy IP headers (CF-Connecting-IP, X-Forwarded-For)', 'kmbk-license-engine' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th><label for="kmbkle_expiry_grace_days"><?php esc_html_e( 'Expiry Grace Period & Fallback', 'kmbk-license-engine' ); ?></label></th>
					<td>
						<label>
							<?php esc_html_e( 'Expiry Grace Period (Days):', 'kmbk-license-engine' ); ?>
							<input type="number" id="kmbkle_expiry_grace_days" name="expiry_grace_days" min="0" value="<?php echo esc_attr( (string) ( array_key_exists( 'expiry_grace_days', $s ) ? (int) $s['expiry_grace_days'] : 14 ) ); ?>" style="width:80px;margin-left:6px;" />
						</label>
						<p style="margin-top:8px;">
							<label>
								<input type="checkbox" name="expiry_free_fallback" value="1" <?php checked( ! array_key_exists( 'expiry_free_fallback', $s ) || ! empty( $s['expiry_free_fallback'] ) ); ?> />
								<?php esc_html_e( 'Downgrade to Free tier after grace period instead of hard-locking', 'kmbk-license-engine' ); ?>
							</label>
						</p>
						<p class="description"><?php esc_html_e( 'Expired timed licenses keep Pro active during the grace period without purging registered site seats. After the grace period, sites either gracefully fall back to the Free tier (updates paused) or hard-lock. Renewing later automatically restores Pro on all existing seats.', 'kmbk-license-engine' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Staging & Local Domain Exemptions', 'kmbk-license-engine' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="exempt_staging_domains" value="1" <?php checked( ! array_key_exists( 'exempt_staging_domains', $s ) || ! empty( $s['exempt_staging_domains'] ) ); ?> />
							<?php esc_html_e( 'Automatically exempt local & staging domains (localhost, *.local, *.test, staging.*, dev.*, *.wpengine.com, *.kinsta.cloud, etc.) from counting against paid seat limits.', 'kmbk-license-engine' ); ?>
						</label>
						<p style="margin-top:8px;">
							<textarea name="custom_staging_patterns" rows="2" class="large-text" placeholder="*.myagency-dev.com&#10;preview.*"><?php echo esc_textarea( (string) ( $s['custom_staging_patterns'] ?? '' ) ); ?></textarea>
						</p>
						<p class="description"><?php esc_html_e( 'Optional extra staging wildcard patterns (one per line or comma-separated).', 'kmbk-license-engine' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="kmbkle_blocklist"><?php esc_html_e( 'Domain & IP Blocklist', 'kmbk-license-engine' ); ?></label></th>
					<td>
						<textarea id="kmbkle_blocklist" name="blocked_domains_ips" rows="3" class="large-text" placeholder="*.nulled-example.com&#10;203.0.113.42"><?php echo esc_textarea( (string) ( $s['blocked_domains_ips'] ?? '' ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Block specific domains, wildcard domains, or IP addresses from activating, verifying, or starting trials.', 'kmbk-license-engine' ); ?></p>
					</td>
				</tr>
			</table>

			<hr />
			<h2><?php esc_html_e( 'License Delivery Email', 'kmbk-license-engine' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Merge tags:', 'kmbk-license-engine' ); ?> <code>{site_name}</code> <code>{customer_name}</code> <code>{product_name}</code> <code>{tier}</code> <code>{license_key}</code> <code>{max_sites}</code> <code>{expires_at}</code> <code>{portal_url}</code> <code>{renewal_url}</code> <code>{upgrade_url}</code></p>
			<table class="form-table">
				<tr>
					<th><?php esc_html_e( 'Enable Email Delivery', 'kmbk-license-engine' ); ?></th>
					<td><label><input type="checkbox" name="send_delivery_email" value="1" <?php checked( ! empty( $s['send_delivery_email'] ) ); ?> /> <?php esc_html_e( 'Email license keys automatically to buyers.', 'kmbk-license-engine' ); ?></label></td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'From Name & Email', 'kmbk-license-engine' ); ?></th>
					<td>
						<input type="text" name="email_from_name" value="<?php echo esc_attr( (string) ( $s['email_from_name'] ?? get_bloginfo( 'name' ) ) ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'Your Company Name', 'kmbk-license-engine' ); ?>" />
						<input type="email" name="email_from_address" value="<?php echo esc_attr( (string) ( $s['email_from_address'] ?? get_option( 'admin_email' ) ) ); ?>" class="regular-text" placeholder="licensing@example.com" />
					</td>
				</tr>
				<tr>
					<th><label for="kmbkle_email_subj"><?php esc_html_e( 'Email Subject', 'kmbk-license-engine' ); ?></label></th>
					<td><input type="text" id="kmbkle_email_subj" name="email_subject" value="<?php echo esc_attr( (string) ( $s['email_subject'] ?? '' ) ); ?>" class="large-text" placeholder="<?php esc_attr_e( 'Your {product_name} License Key', 'kmbk-license-engine' ); ?>" /></td>
				</tr>
				<tr>
					<th><label for="kmbkle_email_body"><?php esc_html_e( 'Email Body', 'kmbk-license-engine' ); ?></label></th>
					<td><textarea id="kmbkle_email_body" name="email_body" rows="5" class="large-text"><?php echo esc_textarea( (string) ( $s['email_body'] ?? '' ) ); ?></textarea></td>
				</tr>
			</table>

			<hr />
			<h2><?php esc_html_e( 'Automated Expiration & Renewal Reminder Emails', 'kmbk-license-engine' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Runs daily via WP-Cron. Extra merge tag:', 'kmbk-license-engine' ); ?> <code>{days_remaining}</code></p>
			<table class="form-table">
				<tr>
					<th><?php esc_html_e( 'Enable Expiry Reminders', 'kmbk-license-engine' ); ?></th>
					<td>
						<label><input type="checkbox" name="enable_expiry_reminders" value="1" <?php checked( ! array_key_exists( 'enable_expiry_reminders', $s ) || ! empty( $s['enable_expiry_reminders'] ) ); ?> /> <?php esc_html_e( 'Automatically email customers before and after license expiration.', 'kmbk-license-engine' ); ?></label>
					</td>
				</tr>
				<tr>
					<th><label for="kmbkle_rem_days"><?php esc_html_e( 'Reminder Schedule (Days)', 'kmbk-license-engine' ); ?></label></th>
					<td>
						<input type="text" id="kmbkle_rem_days" name="reminder_schedule_days" value="<?php echo esc_attr( (string) ( $s['reminder_schedule_days'] ?? '30, 7, 0, -7' ) ); ?>" class="regular-text" placeholder="30, 7, 0, -7" />
						<p class="description"><?php esc_html_e( 'Comma-separated offsets relative to expiration: positive = days before (e.g. 30, 7), 0 = day of expiry, negative = days after expiry (e.g. -7 win-back).', 'kmbk-license-engine' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="kmbkle_rem_subj"><?php esc_html_e( 'Reminder Subject', 'kmbk-license-engine' ); ?></label></th>
					<td><input type="text" id="kmbkle_rem_subj" name="reminder_email_subject" value="<?php echo esc_attr( (string) ( $s['reminder_email_subject'] ?? __( 'Action Required: Your {product_name} License ({days_remaining})', 'kmbk-license-engine' ) ) ); ?>" class="large-text" /></td>
				</tr>
				<tr>
					<th><label for="kmbkle_rem_body"><?php esc_html_e( 'Reminder Body', 'kmbk-license-engine' ); ?></label></th>
					<td><textarea id="kmbkle_rem_body" name="reminder_email_body" rows="5" class="large-text"><?php echo esc_textarea( (string) ( $s['reminder_email_body'] ?? '' ) ); ?></textarea></td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Uninstall Cleanup', 'kmbk-license-engine' ); ?></th>
					<td><label><input type="checkbox" name="delete_data_on_uninstall" value="1" <?php checked( ! empty( $s['delete_data_on_uninstall'] ) ); ?> /> <?php esc_html_e( 'Delete all KMBK License Engine database tables and settings when uninstalled.', 'kmbk-license-engine' ); ?></label></td>
				</tr>
			</table>

			<?php submit_button( __( 'Save Settings', 'kmbk-license-engine' ) ); ?>
		</form>

		<div class="kmbkle-panel" style="margin-top:20px;">
			<h2><?php esc_html_e( 'Cryptographic Offline Response Signing', 'kmbk-license-engine' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Every /activate and /verify response is cryptographically signed so distributed plugins can verify cached offline state and resist wp_options tampering.', 'kmbk-license-engine' ); ?>
			</p>
			<p>
				<strong><?php esc_html_e( 'Active Algorithm:', 'kmbk-license-engine' ); ?></strong>
				<span class="kmbkle-badge"><?php echo esc_html( strtoupper( $sign_alg ) ); ?></span>
			</p>
			<?php if ( '' !== $pub_key ) : ?>
				<p>
					<strong><?php esc_html_e( 'Ed25519 Public Key (embed in SDK config as public_key):', 'kmbk-license-engine' ); ?></strong><br />
					<code class="kmbkle-copy-key" style="display:inline-block;margin-top:6px;padding:6px 10px;font-size:13px;"><?php echo esc_html( $pub_key ); ?></code>
				</p>
			<?php else : ?>
				<p class="description"><?php esc_html_e( 'PHP ext-sodium is not enabled on this server; falling back to server-side HMAC-SHA256 signing.', 'kmbk-license-engine' ); ?></p>
			<?php endif; ?>
			<form method="post" style="margin-top:10px;">
				<?php wp_nonce_field( 'kmbkle_regen_signing_keys', 'kmbkle_regen_signing_nonce' ); ?>
				<button type="submit" class="button button-secondary" onclick="return confirm('<?php echo esc_js( __( 'Regenerate signing keypair? Existing plugins pinned to the old public key will need the new key.', 'kmbk-license-engine' ) ); ?>');">
					<?php esc_html_e( 'Regenerate Signing Keypair', 'kmbk-license-engine' ); ?>
				</button>
			</form>
		</div>

		<?php if ( ! kmbk_license_engine()->is_pro() && ! defined( 'KMBK_LICENSE_ENGINE_PRO_VERSION' ) ) : ?>
			<div class="kmbkle-panel kmbkle-pro-callout" style="margin-top:20px;">
				<h3><?php esc_html_e( 'Need Checkout Automation, Subscriptions, S3/R2 Offload & Customer Portal?', 'kmbk-license-engine' ); ?></h3>
				<p><?php esc_html_e( 'Install the optional KMBK License Engine Pro add-on for WooCommerce Subscriptions & Variation mapping, direct Stripe & PayPal lifecycle webhooks, protected .zip/S3/R2 auto-updates with Beta channels, passwordless Magic-Link Customer Portal, full Admin CRUD REST API, Outbound Webhooks, CSV Import/Export, Analytics, and Audit Logs.', 'kmbk-license-engine' ); ?></p>
			</div>
		<?php endif; ?>
		<?php
	}
}
