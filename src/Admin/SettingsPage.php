<?php
/**
 * KMBK License Engine Tabbed Settings Page.
 *
 * Free Core provides the "General & Emails" tab.
 * KMBK License Engine Pro registers Integrations, Portal & API, and License tabs via filters/actions.
 *
 * @package KMBKLicenseEngine\Admin
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SettingsPage {

	public function handle_actions(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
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
				'send_delivery_email'      => ! empty( $_POST['send_delivery_email'] ) ? 1 : 0,
				'email_from_name'          => sanitize_text_field( (string) wp_unslash( $_POST['email_from_name'] ?? '' ) ),
				'email_from_address'       => sanitize_email( (string) wp_unslash( $_POST['email_from_address'] ?? '' ) ),
				'email_subject'            => sanitize_text_field( (string) wp_unslash( $_POST['email_subject'] ?? '' ) ),
				'email_body'               => sanitize_textarea_field( (string) wp_unslash( $_POST['email_body'] ?? '' ) ),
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
			'general' => __( 'General & Emails', 'kmbk-license-engine' ),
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
					? __( 'Configure license defaults, automated checkout webhooks, customer portal, API security, and emails.', 'kmbk-license-engine' )
					: __( 'Configure license key defaults, API rate limits, and customer delivery emails.', 'kmbk-license-engine' )
			);
			?>

			<?php if ( 'saved' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'kmbk-license-engine' ); ?></p></div>
			<?php elseif ( 'portal_created' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Customer License Portal page created and assigned!', 'kmbk-license-engine' ); ?></p></div>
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
	 * Render the General & Emails settings tab.
	 *
	 * @param array<string, mixed> $s Settings array.
	 */
	private function render_general_tab( array $s ): void {
		?>
		<form method="post" class="kmbkle-panel">
			<?php wp_nonce_field( 'kmbkle_save_settings', 'kmbkle_settings_nonce' ); ?>

			<h2><?php esc_html_e( 'License Key & API Defaults', 'kmbk-license-engine' ); ?></h2>
			<table class="form-table">
				<tr>
					<th><label for="kmbkle_key_prefix"><?php esc_html_e( 'Default Key Prefix & Rate Limit', 'kmbk-license-engine' ); ?></label></th>
					<td>
						<input type="text" id="kmbkle_key_prefix" name="key_prefix" value="<?php echo esc_attr( (string) ( $s['key_prefix'] ?? 'KMBK' ) ); ?>" style="width:90px;text-transform:uppercase;" placeholder="KMBK" />
						<label style="margin-left:14px;"><?php esc_html_e( 'Max requests/min per IP:', 'kmbk-license-engine' ); ?>
							<input type="number" name="rate_limit_per_minute" min="10" value="<?php echo esc_attr( (string) ( $s['rate_limit_per_minute'] ?? 60 ) ); ?>" style="width:80px;" />
						</label>
						<p class="description"><?php esc_html_e( 'Fallback prefix used when a product does not specify its own key prefix.', 'kmbk-license-engine' ); ?></p>
					</td>
				</tr>
			</table>

			<hr />
			<h2><?php esc_html_e( 'License Delivery Email', 'kmbk-license-engine' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Merge tags:', 'kmbk-license-engine' ); ?> <code>{site_name}</code> <code>{customer_name}</code> <code>{product_name}</code> <code>{tier}</code> <code>{license_key}</code> <code>{max_sites}</code> <code>{expires_at}</code> <code>{portal_url}</code></p>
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
					<td><textarea id="kmbkle_email_body" name="email_body" rows="6" class="large-text"><?php echo esc_textarea( (string) ( $s['email_body'] ?? '' ) ); ?></textarea></td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Uninstall Cleanup', 'kmbk-license-engine' ); ?></th>
					<td><label><input type="checkbox" name="delete_data_on_uninstall" value="1" <?php checked( ! empty( $s['delete_data_on_uninstall'] ) ); ?> /> <?php esc_html_e( 'Delete all KMBK License Engine database tables and settings when uninstalled.', 'kmbk-license-engine' ); ?></label></td>
				</tr>
			</table>

			<?php submit_button( __( 'Save Settings', 'kmbk-license-engine' ) ); ?>
		</form>

		<?php if ( ! kmbk_license_engine()->is_pro() && ! defined( 'KMBK_LICENSE_ENGINE_PRO_VERSION' ) ) : ?>
			<div class="kmbkle-panel kmbkle-pro-callout" style="margin-top:20px;">
				<h3><?php esc_html_e( 'Need Checkout Automation, Customer Portal & Auto-Updates?', 'kmbk-license-engine' ); ?></h3>
				<p><?php esc_html_e( 'Install the optional KMBK License Engine Pro add-on for WooCommerce integration, direct Stripe & PayPal webhooks, protected .zip release updates, the [kmbk_license_engine_portal] customer self-service page, API Secret Key issuance, bulk key generation, and API audit logs.', 'kmbk-license-engine' ); ?></p>
			</div>
		<?php endif; ?>
		<?php
	}
}
