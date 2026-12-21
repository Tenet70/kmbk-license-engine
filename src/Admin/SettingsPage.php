<?php
/**
 * KMBK License Engine Tabbed Settings Page.
 *
 * Free Core provides the "General, Security & Emails" tab (key defaults, staging exemptions,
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

		// Flexible manual API log clearing (available in both Free & Pro).
		if ( ! empty( $_POST['kmbkle_clear_logs_nonce'] ) ) {
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kmbkle_clear_logs_nonce'] ) ), 'kmbkle_clear_logs' ) ) {
				$scope   = sanitize_key( (string) wp_unslash( $_POST['clear_scope'] ?? 'older_30d' ) );
				$allowed = array( 'older_30d', 'older_7d', 'older_24h', 'ok_verify', 'all' );
				if ( ! in_array( $scope, $allowed, true ) ) {
					$scope = 'older_30d';
				}
				$deleted = kmbk_license_engine()->activations->clear_logs( $scope );
				wp_safe_redirect(
					add_query_arg(
						array(
							'page'          => 'kmbk-license-engine-settings',
							'tab'           => 'general',
							'kmbkle_pruned' => $deleted,
						),
						admin_url( 'admin.php' )
					)
				);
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
				'api_log_retention_days'   => isset( $_POST['api_log_retention_days'] ) ? max( 0, absint( $_POST['api_log_retention_days'] ) ) : 30,
				'skip_ok_verify_logs'      => ! empty( $_POST['skip_ok_verify_logs'] ) ? 1 : 0,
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
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$has_pruned = isset( $_GET['kmbkle_pruned'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$pruned_count = $has_pruned ? absint( $_GET['kmbkle_pruned'] ) : 0;
		?>
		<div class="wrap kmbkle-admin-wrap kmbkle-admin">
			<?php
			AdminMenu::render_header(
				__( 'KMBK License Engine', 'kmbk-license-engine' ),
				kmbk_license_engine()->is_pro()
					? __( 'Configure license defaults, staging exemptions, cryptographic signing, checkout webhooks, S3/R2 offload, customer portal, and emails.', 'kmbk-license-engine' )
					: __( 'Configure license defaults, staging domain exemptions, blocklists, cryptographic signing, and delivery/reminder emails.', 'kmbk-license-engine' )
			);
			?>

			<?php if ( 'saved' === $msg ) : ?>
				<div class="kmbkle-toast kmbkle-toast--success" role="status"><?php esc_html_e( 'Settings saved successfully.', 'kmbk-license-engine' ); ?></div>
			<?php elseif ( 'portal_created' === $msg ) : ?>
				<div class="kmbkle-toast kmbkle-toast--success" role="status"><?php esc_html_e( 'Customer License Portal page created and assigned!', 'kmbk-license-engine' ); ?></div>
			<?php elseif ( 'keys_regenerated' === $msg ) : ?>
				<div class="kmbkle-toast kmbkle-toast--warning" role="status"><?php esc_html_e( 'Signing keypair regenerated. Update any distributed plugins pinned to the old public key.', 'kmbk-license-engine' ); ?></div>
			<?php elseif ( $has_pruned ) : ?>
				<div class="kmbkle-toast kmbkle-toast--success" role="status">
					<?php
					if ( $pruned_count > 0 ) {
						/* translators: %d: number of deleted log entries */
						printf( esc_html__( 'Deleted %d log entries.', 'kmbk-license-engine' ), (int) $pruned_count );
					} else {
						esc_html_e( 'No matching log entries found to delete.', 'kmbk-license-engine' );
					}
					?>
				</div>
			<?php endif; ?>

			<?php if ( count( $tabs ) > 1 ) : ?>
				<div class="kmbkle-segmented-wrap">
					<nav class="kmbkle-tabs kmbkle-segmented" aria-label="<?php esc_attr_e( 'Settings Sections', 'kmbk-license-engine' ); ?>">
						<?php foreach ( $tabs as $slug => $label ) : ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-settings&tab=' . $slug ) ); ?>" class="kmbkle-tab <?php echo $active_tab === $slug ? 'is-active' : ''; ?>">
								<?php echo esc_html( $label ); ?>
							</a>
						<?php endforeach; ?>
					</nav>
				</div>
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
	 * Render the General, Security & Emails settings tab as a modern card grid.
	 *
	 * @param array<string, mixed> $s Settings array.
	 */
	private function render_general_tab( array $s ): void {
		$sign_alg   = CryptoSigner::get_algorithm();
		$pub_key    = CryptoSigner::get_public_key();
		$merge_tags = array( '{site_name}', '{customer_name}', '{product_name}', '{tier}', '{license_key}', '{max_sites}', '{expires_at}', '{portal_url}', '{renewal_url}', '{upgrade_url}' );
		?>
		<form method="post" id="kmbkle-settings-form">
			<?php wp_nonce_field( 'kmbkle_save_settings', 'kmbkle_settings_nonce' ); ?>

			<div class="kmbkle-settings-grid">
				<!-- Card 1: License Key, Staging & Security Rules -->
				<section class="kmbkle-card">
					<div class="kmbkle-card-head">
						<span class="kmbkle-card-icon" aria-hidden="true">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path></svg>
						</span>
						<div>
							<h2><?php esc_html_e( 'License Key, Staging & Security Rules', 'kmbk-license-engine' ); ?></h2>
							<p class="kmbkle-card-desc"><?php esc_html_e( 'Key format, API rate limits, grace period behavior, staging exemptions, and blocklists.', 'kmbk-license-engine' ); ?></p>
						</div>
					</div>

					<div class="kmbkle-field-row">
						<div class="kmbkle-field">
							<label for="kmbkle_key_prefix"><?php esc_html_e( 'Default Key Prefix', 'kmbk-license-engine' ); ?></label>
							<input type="text" id="kmbkle_key_prefix" name="key_prefix" value="<?php echo esc_attr( (string) ( $s['key_prefix'] ?? 'KMBK' ) ); ?>" style="text-transform:uppercase;" placeholder="KMBK" />
						</div>
						<div class="kmbkle-field">
							<label for="kmbkle_rate_limit"><?php esc_html_e( 'Rate Limit / Min', 'kmbk-license-engine' ); ?></label>
							<input type="number" id="kmbkle_rate_limit" name="rate_limit_per_minute" min="10" value="<?php echo esc_attr( (string) ( $s['rate_limit_per_minute'] ?? 60 ) ); ?>" />
						</div>
						<div class="kmbkle-field">
							<label for="kmbkle_expiry_grace_days"><?php esc_html_e( 'Expiry Grace (Days)', 'kmbk-license-engine' ); ?></label>
							<input type="number" id="kmbkle_expiry_grace_days" name="expiry_grace_days" min="0" value="<?php echo esc_attr( (string) ( array_key_exists( 'expiry_grace_days', $s ) ? (int) $s['expiry_grace_days'] : 14 ) ); ?>" />
						</div>
					</div>

					<div class="kmbkle-toggle-row">
						<div>
							<strong><?php esc_html_e( 'Trust Cloudflare / Proxy IP Headers', 'kmbk-license-engine' ); ?></strong>
							<span class="kmbkle-muted"><?php esc_html_e( 'Read CF-Connecting-IP and X-Forwarded-For for accurate rate limiting.', 'kmbk-license-engine' ); ?></span>
						</div>
						<label class="kmbkle-switch">
							<input type="checkbox" name="trust_proxy_headers" value="1" <?php checked( ! empty( $s['trust_proxy_headers'] ) ); ?> />
							<span class="kmbkle-slider"></span>
						</label>
					</div>

					<div class="kmbkle-field">
						<label for="kmbkle_api_log_retention_days"><?php esc_html_e( 'API Log Retention (Days)', 'kmbk-license-engine' ); ?></label>
						<input type="number" id="kmbkle_api_log_retention_days" name="api_log_retention_days" min="0" value="<?php echo esc_attr( (string) ( array_key_exists( 'api_log_retention_days', $s ) ? (int) $s['api_log_retention_days'] : 30 ) ); ?>" style="max-width:140px;" />
						<span class="kmbkle-muted"><?php esc_html_e( 'Automatically prune API log rows older than this many days via daily WP-Cron. Set to 0 to keep forever.', 'kmbk-license-engine' ); ?></span>
					</div>

					<div class="kmbkle-toggle-row">
						<div>
							<strong><?php esc_html_e( 'Skip Logging Routine OK Verify Calls', 'kmbk-license-engine' ); ?></strong>
							<span class="kmbkle-muted"><?php esc_html_e( 'Prevent high-volume routine /verify checks with result "ok" from drowning out activations, errors, and downloads.', 'kmbk-license-engine' ); ?></span>
						</div>
						<label class="kmbkle-switch">
							<input type="checkbox" name="skip_ok_verify_logs" value="1" <?php checked( ! empty( $s['skip_ok_verify_logs'] ) ); ?> />
							<span class="kmbkle-slider"></span>
						</label>
					</div>

					<div class="kmbkle-field">
						<label for="kmbkle_settings_clear_scope"><?php esc_html_e( 'Manual API Log Cleanup', 'kmbk-license-engine' ); ?></label>
						<div class="kmbkle-clear-logs-bar">
							<select id="kmbkle_settings_clear_scope" name="clear_scope" form="kmbkle-clear-logs-form">
								<option value="older_30d" selected="selected"><?php esc_html_e( 'Older than 30 days', 'kmbk-license-engine' ); ?></option>
								<option value="older_7d"><?php esc_html_e( 'Older than 7 days', 'kmbk-license-engine' ); ?></option>
								<option value="older_24h"><?php esc_html_e( 'Older than 24 hours', 'kmbk-license-engine' ); ?></option>
								<option value="ok_verify"><?php esc_html_e( 'Routine "OK" verify logs only', 'kmbk-license-engine' ); ?></option>
								<option value="all"><?php esc_html_e( 'ALL logs (clear entire table)', 'kmbk-license-engine' ); ?></option>
							</select>
							<button
								type="submit"
								form="kmbkle-clear-logs-form"
								class="kmbkle-btn kmbkle-btn-outline"
								onclick="var s=document.getElementById('kmbkle_settings_clear_scope');var v=s?s.value:'older_30d';var m=v==='all'?'Are you sure you want to permanently delete ALL API logs? This cannot be undone.':'Delete matching API log entries ('+(s?s.options[s.selectedIndex].text:v)+')?';return confirm(m);"
							>
								<?php esc_html_e( 'Clear Logs', 'kmbk-license-engine' ); ?>
							</button>
						</div>
					</div>

					<div class="kmbkle-toggle-row">
						<div>
							<strong><?php esc_html_e( 'Graceful Free-Tier Fallback', 'kmbk-license-engine' ); ?></strong>
							<span class="kmbkle-muted"><?php esc_html_e( 'Downgrade expired licenses to Free after the grace period instead of hard-locking.', 'kmbk-license-engine' ); ?></span>
						</div>
						<label class="kmbkle-switch">
							<input type="checkbox" name="expiry_free_fallback" value="1" <?php checked( ! array_key_exists( 'expiry_free_fallback', $s ) || ! empty( $s['expiry_free_fallback'] ) ); ?> />
							<span class="kmbkle-slider"></span>
						</label>
					</div>

					<div class="kmbkle-toggle-row">
						<div>
							<strong><?php esc_html_e( 'Exempt Local & Staging Domains', 'kmbk-license-engine' ); ?></strong>
							<span class="kmbkle-muted"><?php esc_html_e( 'Skip localhost, *.local, *.test, staging.*, dev.*, *.wpengine.com, *.kinsta.cloud.', 'kmbk-license-engine' ); ?></span>
						</div>
						<label class="kmbkle-switch">
							<input type="checkbox" name="exempt_staging_domains" value="1" <?php checked( ! array_key_exists( 'exempt_staging_domains', $s ) || ! empty( $s['exempt_staging_domains'] ) ); ?> />
							<span class="kmbkle-slider"></span>
						</label>
					</div>

					<div class="kmbkle-field">
						<label for="kmbkle_staging_patterns"><?php esc_html_e( 'Custom Staging Wildcard Patterns', 'kmbk-license-engine' ); ?></label>
						<textarea id="kmbkle_staging_patterns" name="custom_staging_patterns" rows="2" placeholder="*.myagency-dev.com&#10;preview.*"><?php echo esc_textarea( (string) ( $s['custom_staging_patterns'] ?? '' ) ); ?></textarea>
					</div>

					<div class="kmbkle-field">
						<label for="kmbkle_blocklist"><?php esc_html_e( 'Domain & IP Blocklist', 'kmbk-license-engine' ); ?></label>
						<textarea id="kmbkle_blocklist" name="blocked_domains_ips" rows="3" placeholder="*.nulled-example.com&#10;203.0.113.42"><?php echo esc_textarea( (string) ( $s['blocked_domains_ips'] ?? '' ) ); ?></textarea>
						<span class="kmbkle-muted"><?php esc_html_e( 'One domain, wildcard, or IP per line to block from activating or verifying.', 'kmbk-license-engine' ); ?></span>
					</div>
				</section>

				<!-- Card 2: License Delivery Email -->
				<section class="kmbkle-card">
					<div class="kmbkle-card-head">
						<span class="kmbkle-card-icon" aria-hidden="true">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path><polyline points="22,6 12,13 2,6"></polyline></svg>
						</span>
						<div>
							<h2><?php esc_html_e( 'License Delivery Email', 'kmbk-license-engine' ); ?></h2>
							<p class="kmbkle-card-desc"><?php esc_html_e( 'Automatically deliver newly generated license keys and portal links to buyers.', 'kmbk-license-engine' ); ?></p>
						</div>
					</div>

					<div class="kmbkle-toggle-row">
						<div>
							<strong><?php esc_html_e( 'Enable Email Delivery', 'kmbk-license-engine' ); ?></strong>
							<span class="kmbkle-muted"><?php esc_html_e( 'Send license keys automatically upon purchase or provisioning.', 'kmbk-license-engine' ); ?></span>
						</div>
						<label class="kmbkle-switch">
							<input type="checkbox" name="send_delivery_email" value="1" <?php checked( ! empty( $s['send_delivery_email'] ) ); ?> />
							<span class="kmbkle-slider"></span>
						</label>
					</div>

					<div class="kmbkle-field-row-2">
						<div class="kmbkle-field">
							<label for="kmbkle_from_name"><?php esc_html_e( 'From Name', 'kmbk-license-engine' ); ?></label>
							<input type="text" id="kmbkle_from_name" name="email_from_name" value="<?php echo esc_attr( (string) ( $s['email_from_name'] ?? get_bloginfo( 'name' ) ) ); ?>" placeholder="<?php esc_attr_e( 'Your Company Name', 'kmbk-license-engine' ); ?>" />
						</div>
						<div class="kmbkle-field">
							<label for="kmbkle_from_email"><?php esc_html_e( 'From Email', 'kmbk-license-engine' ); ?></label>
							<input type="email" id="kmbkle_from_email" name="email_from_address" value="<?php echo esc_attr( (string) ( $s['email_from_address'] ?? get_option( 'admin_email' ) ) ); ?>" placeholder="licensing@example.com" />
						</div>
					</div>

					<div class="kmbkle-field">
						<label for="kmbkle_email_subj"><?php esc_html_e( 'Email Subject', 'kmbk-license-engine' ); ?></label>
						<input type="text" id="kmbkle_email_subj" name="email_subject" value="<?php echo esc_attr( (string) ( $s['email_subject'] ?? '' ) ); ?>" placeholder="<?php esc_attr_e( 'Your {product_name} License Key', 'kmbk-license-engine' ); ?>" />
					</div>

					<div class="kmbkle-field">
						<label for="kmbkle_email_body"><?php esc_html_e( 'Email Body', 'kmbk-license-engine' ); ?></label>
						<textarea id="kmbkle_email_body" name="email_body" rows="6"><?php echo esc_textarea( (string) ( $s['email_body'] ?? '' ) ); ?></textarea>
					</div>

					<div class="kmbkle-merge-tags">
						<span class="kmbkle-muted"><?php esc_html_e( 'Click to copy & insert:', 'kmbk-license-engine' ); ?></span>
						<div class="kmbkle-tag-list">
							<?php foreach ( $merge_tags as $tag ) : ?>
								<button type="button" class="kmbkle-merge-tag" data-tag="<?php echo esc_attr( $tag ); ?>" data-target="kmbkle_email_body"><?php echo esc_html( $tag ); ?></button>
							<?php endforeach; ?>
						</div>
					</div>
				</section>

				<!-- Card 3: Automated Expiration & Renewal Reminders -->
				<section class="kmbkle-card">
					<div class="kmbkle-card-head">
						<span class="kmbkle-card-icon" aria-hidden="true">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
						</span>
						<div>
							<h2><?php esc_html_e( 'Automated Expiration & Renewal Reminders', 'kmbk-license-engine' ); ?></h2>
							<p class="kmbkle-card-desc"><?php esc_html_e( 'Runs daily via WP-Cron to notify customers before and after expiration.', 'kmbk-license-engine' ); ?></p>
						</div>
					</div>

					<div class="kmbkle-toggle-row">
						<div>
							<strong><?php esc_html_e( 'Enable Expiry Reminders', 'kmbk-license-engine' ); ?></strong>
							<span class="kmbkle-muted"><?php esc_html_e( 'Send automated renewal reminders on your configured schedule.', 'kmbk-license-engine' ); ?></span>
						</div>
						<label class="kmbkle-switch">
							<input type="checkbox" name="enable_expiry_reminders" value="1" <?php checked( ! array_key_exists( 'enable_expiry_reminders', $s ) || ! empty( $s['enable_expiry_reminders'] ) ); ?> />
							<span class="kmbkle-slider"></span>
						</label>
					</div>

					<div class="kmbkle-field">
						<label for="kmbkle_rem_days"><?php esc_html_e( 'Reminder Schedule (Days)', 'kmbk-license-engine' ); ?></label>
						<input type="text" id="kmbkle_rem_days" name="reminder_schedule_days" value="<?php echo esc_attr( (string) ( $s['reminder_schedule_days'] ?? '30, 7, 0, -7' ) ); ?>" placeholder="30, 7, 0, -7" />
						<span class="kmbkle-muted"><?php esc_html_e( 'Positive = days before, 0 = expiry day, negative = win-back days after expiry.', 'kmbk-license-engine' ); ?></span>
					</div>

					<div class="kmbkle-field">
						<label for="kmbkle_rem_subj"><?php esc_html_e( 'Reminder Subject', 'kmbk-license-engine' ); ?></label>
						<input type="text" id="kmbkle_rem_subj" name="reminder_email_subject" value="<?php echo esc_attr( (string) ( $s['reminder_email_subject'] ?? __( 'Action Required: Your {product_name} License ({days_remaining})', 'kmbk-license-engine' ) ) ); ?>" />
					</div>

					<div class="kmbkle-field">
						<label for="kmbkle_rem_body"><?php esc_html_e( 'Reminder Body', 'kmbk-license-engine' ); ?></label>
						<textarea id="kmbkle_rem_body" name="reminder_email_body" rows="5"><?php echo esc_textarea( (string) ( $s['reminder_email_body'] ?? '' ) ); ?></textarea>
					</div>

					<div class="kmbkle-merge-tags">
						<span class="kmbkle-muted"><?php esc_html_e( 'Click to copy & insert:', 'kmbk-license-engine' ); ?></span>
						<div class="kmbkle-tag-list">
							<?php foreach ( array_merge( array( '{days_remaining}' ), $merge_tags ) as $tag ) : ?>
								<button type="button" class="kmbkle-merge-tag" data-tag="<?php echo esc_attr( $tag ); ?>" data-target="kmbkle_rem_body"><?php echo esc_html( $tag ); ?></button>
							<?php endforeach; ?>
						</div>
					</div>
				</section>

				<!-- Right column stack: Crypto Signing + Danger Zone -->
				<div class="kmbkle-card-stack">
					<!-- Card 4: Cryptographic Offline Response Signing -->
					<section class="kmbkle-card">
						<div class="kmbkle-card-head">
							<span class="kmbkle-card-icon" aria-hidden="true">
								<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>
							</span>
							<div>
								<div class="kmbkle-title-row">
									<h2><?php esc_html_e( 'Cryptographic Offline Response Signing', 'kmbk-license-engine' ); ?></h2>
									<span class="kmbkle-alg-badge"><?php echo esc_html( strtoupper( $sign_alg ) ); ?></span>
								</div>
								<p class="kmbkle-card-desc"><?php esc_html_e( 'Signs every /activate and /verify payload so distributed plugins resist wp_options tampering.', 'kmbk-license-engine' ); ?></p>
							</div>
						</div>

						<?php if ( '' !== $pub_key ) : ?>
							<div class="kmbkle-field">
								<label><?php esc_html_e( 'Ed25519 Public Key (SDK public_key)', 'kmbk-license-engine' ); ?></label>
								<div class="kmbkle-key-box">
									<code id="kmbkle-ed25519-pub" class="kmbkle-copy-key"><?php echo esc_html( $pub_key ); ?></code>
									<button type="button" class="kmbkle-btn kmbkle-btn-secondary kmbkle-copy-btn" data-copy-target="kmbkle-ed25519-pub">
										<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>
										<span><?php esc_html_e( 'Copy Key', 'kmbk-license-engine' ); ?></span>
									</button>
								</div>
							</div>
						<?php else : ?>
							<p class="kmbkle-muted"><?php esc_html_e( 'PHP ext-sodium is not enabled on this server; falling back to server-side HMAC-SHA256 signing.', 'kmbk-license-engine' ); ?></p>
						<?php endif; ?>

						<div class="kmbkle-card-actions">
							<button type="submit" form="kmbkle-regen-keys-form" class="kmbkle-btn kmbkle-btn-outline" onclick="return confirm('<?php echo esc_js( __( 'Regenerate signing keypair? Existing plugins pinned to the old public key will need the new key.', 'kmbk-license-engine' ) ); ?>');">
								<?php esc_html_e( 'Regenerate Keypair', 'kmbk-license-engine' ); ?>
							</button>
						</div>
					</section>

					<!-- Card 5: Danger Zone -->
					<section class="kmbkle-card kmbkle-card--danger">
						<div class="kmbkle-card-head">
							<span class="kmbkle-card-icon kmbkle-card-icon--danger" aria-hidden="true">
								<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
							</span>
							<div>
								<h2><?php esc_html_e( 'Danger Zone', 'kmbk-license-engine' ); ?></h2>
								<p class="kmbkle-card-desc"><?php esc_html_e( 'Permanent data deletion options when removing this plugin.', 'kmbk-license-engine' ); ?></p>
							</div>
						</div>
						<div class="kmbkle-toggle-row">
							<div>
								<strong><?php esc_html_e( 'Delete All Data on Uninstall', 'kmbk-license-engine' ); ?></strong>
								<span class="kmbkle-muted"><?php esc_html_e( 'Drop all KMBK License Engine database tables and settings when uninstalled.', 'kmbk-license-engine' ); ?></span>
							</div>
							<label class="kmbkle-switch kmbkle-switch--danger">
								<input type="checkbox" name="delete_data_on_uninstall" value="1" <?php checked( ! empty( $s['delete_data_on_uninstall'] ) ); ?> />
								<span class="kmbkle-slider"></span>
							</label>
						</div>
					</section>
				</div>
			</div>

			<div class="kmbkle-sticky-savebar">
				<span class="kmbkle-muted"><?php esc_html_e( 'All changes take effect immediately across API endpoints and emails.', 'kmbk-license-engine' ); ?></span>
				<button type="submit" class="kmbkle-btn kmbkle-btn-primary kmbkle-btn-lg"><?php esc_html_e( 'Save Settings', 'kmbk-license-engine' ); ?></button>
			</div>
		</form>

		<form method="post" id="kmbkle-regen-keys-form" style="display:none;">
			<?php wp_nonce_field( 'kmbkle_regen_signing_keys', 'kmbkle_regen_signing_nonce' ); ?>
		</form>

		<form method="post" id="kmbkle-clear-logs-form" style="display:none;">
			<?php wp_nonce_field( 'kmbkle_clear_logs', 'kmbkle_clear_logs_nonce' ); ?>
		</form>

		<?php if ( ! kmbk_license_engine()->is_pro() && ! defined( 'KMBK_LICENSE_ENGINE_PRO_VERSION' ) ) : ?>
			<div class="kmbkle-card kmbkle-pro-callout" style="margin-top:20px;">
				<h3><?php esc_html_e( 'Need Checkout Automation, Subscriptions, S3/R2 Offload & Customer Portal?', 'kmbk-license-engine' ); ?></h3>
				<p class="kmbkle-muted"><?php esc_html_e( 'Install the optional KMBK License Engine Pro add-on for WooCommerce Subscriptions & Variation mapping, direct Stripe & PayPal lifecycle webhooks, protected .zip/S3/R2 auto-updates with Beta channels, passwordless Magic-Link Customer Portal, full Admin CRUD REST API, Outbound Webhooks, CSV Import/Export, Analytics, and Audit Logs.', 'kmbk-license-engine' ); ?></p>
			</div>
		<?php endif; ?>
		<?php
	}
}
