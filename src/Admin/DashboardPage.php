<?php
/**
 * KMBK License Engine Admin Dashboard Page.
 *
 * @package KMBKLicenseEngine\Admin
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Admin;

use KMBKLicenseEngine\Database\ActivationRepository;
use KMBKLicenseEngine\Database\LicenseRepository;
use KMBKLicenseEngine\Database\ProductRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DashboardPage {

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

	public function render(): void {
		$total_products = count( $this->products->all() );
		$active_keys    = $this->licenses->count( 'active' );
		$total_keys     = $this->licenses->count();
		$expiring_30d   = $this->licenses->count_expiring_soon( 30 );
		$trial_keys     = $this->licenses->count_trials();
		$prod_sites     = $this->activations->count_all_active( false );
		$staging_sites  = $this->activations->count_all_active( true );
		$api_base       = rest_url( 'kmbk-license-engine/v1' );
		$is_pro         = kmbk_license_engine()->is_pro();
		?>
		<div class="wrap kmbkle-admin-wrap">
			<?php
			AdminMenu::render_header(
				$is_pro ? __( 'License & Update Server', 'kmbk-license-engine' ) : __( 'Software License Server', 'kmbk-license-engine' ),
				$is_pro
					? __( 'Self-hosted Free/Pro software licensing, subscriptions, and automatic WordPress update server.', 'kmbk-license-engine' )
					: __( 'Self-hosted software licensing server for WordPress plugins, themes, bundles, and PHP apps.', 'kmbk-license-engine' )
			);
			?>

			<div class="kmbkle-stats">
				<div class="kmbkle-stat-card">
					<span class="kmbkle-stat-label"><?php esc_html_e( 'Products', 'kmbk-license-engine' ); ?></span>
					<strong><?php echo esc_html( (string) $total_products ); ?></strong>
				</div>
				<div class="kmbkle-stat-card">
					<span class="kmbkle-stat-label"><?php esc_html_e( 'Active Licenses', 'kmbk-license-engine' ); ?></span>
					<strong><?php echo esc_html( (string) $active_keys ); ?></strong>
					<span class="kmbkle-stat-meta"><?php echo esc_html( sprintf( '%d total • %d trial(s)', $total_keys, $trial_keys ) ); ?></span>
				</div>
				<div class="kmbkle-stat-card">
					<span class="kmbkle-stat-label"><?php esc_html_e( 'Expiring (30 Days)', 'kmbk-license-engine' ); ?></span>
					<strong><?php echo esc_html( (string) $expiring_30d ); ?></strong>
					<span class="kmbkle-stat-meta">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-licenses&filter=expiring_30d' ) ); ?>"><?php esc_html_e( 'View expiring keys →', 'kmbk-license-engine' ); ?></a>
					</span>
				</div>
				<div class="kmbkle-stat-card">
					<span class="kmbkle-stat-label"><?php esc_html_e( 'Active Installations', 'kmbk-license-engine' ); ?></span>
					<strong><?php echo esc_html( (string) $prod_sites ); ?></strong>
					<span class="kmbkle-stat-meta"><?php echo esc_html( sprintf( '+ %d staging/local (exempt)', $staging_sites ) ); ?></span>
				</div>
			</div>

			<div class="kmbkle-stack">
				<div class="kmbkle-panel">
					<div class="kmbkle-panel-header">
						<div>
							<h2 style="margin:0 0 2px;"><?php esc_html_e( 'REST API Endpoints', 'kmbk-license-engine' ); ?></h2>
							<p class="kmbkle-muted">
								<?php esc_html_e( 'Base URL:', 'kmbk-license-engine' ); ?>
								<code id="kmbkle-api-base" class="kmbkle-copy-key"><?php echo esc_html( $api_base ); ?></code>
							</p>
						</div>
						<button type="button" class="kmbkle-btn kmbkle-btn-secondary kmbkle-copy-btn" data-copy-target="kmbkle-api-base">
							<span><?php esc_html_e( 'Copy Base URL', 'kmbk-license-engine' ); ?></span>
						</button>
					</div>
					<div class="kmbkle-table-wrap">
						<table class="widefat striped kmbkle-api-table">
							<thead>
								<tr>
									<th class="kmbkle-col-method"><?php esc_html_e( 'Method', 'kmbk-license-engine' ); ?></th>
									<th class="kmbkle-col-endpoint"><?php esc_html_e( 'Endpoint', 'kmbk-license-engine' ); ?></th>
									<th><?php esc_html_e( 'Description', 'kmbk-license-engine' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php
								$core_endpoints = array(
									array( 'POST', '/activate', __( 'Activate key (staging-aware & signed)', 'kmbk-license-engine' ) ),
									array( 'POST', '/deactivate', __( 'Free up a seat by domain or instance_id', 'kmbk-license-engine' ) ),
									array( 'POST', '/verify', __( 'Verify status, tier, bundles & Ed25519 signature', 'kmbk-license-engine' ) ),
									array( 'POST', '/trial', __( 'Provision 1-time free trial key (if enabled)', 'kmbk-license-engine' ) ),
									array( 'POST', '/feedback', __( 'Collect opt-in deactivation feedback', 'kmbk-license-engine' ) ),
								);
								foreach ( $core_endpoints as $ep ) :
									$full_url = $api_base . $ep[1];
									?>
									<tr>
										<td class="kmbkle-col-method"><span class="kmbkle-method-pill kmbkle-method--post"><?php echo esc_html( $ep[0] ); ?></span></td>
										<td class="kmbkle-col-endpoint">
											<span class="kmbkle-endpoint-cell">
												<code><?php echo esc_html( $ep[1] ); ?></code>
												<button type="button" class="kmbkle-copy-mini kmbkle-copy-btn" data-copy-text="<?php echo esc_attr( $full_url ); ?>" title="<?php esc_attr_e( 'Copy full URL', 'kmbk-license-engine' ); ?>"><span><?php esc_html_e( 'Copy', 'kmbk-license-engine' ); ?></span></button>
											</span>
										</td>
										<td class="kmbkle-col-desc"><?php echo esc_html( $ep[2] ); ?></td>
									</tr>
								<?php endforeach; ?>
								<?php
								/**
								 * Allow KMBK License Engine Pro to list Pro REST endpoints (/update-check, /download, CRUD API, webhooks).
								 */
								do_action( 'kmbk_license_engine_dashboard_api_rows', $api_base );
								?>
							</tbody>
						</table>
					</div>
				</div>

				<div class="kmbkle-panel">
					<h2><?php esc_html_e( 'Getting Started', 'kmbk-license-engine' ); ?></h2>
					<ol class="kmbkle-steps">
						<li><strong><?php esc_html_e( 'Add your Product or Bundle', 'kmbk-license-engine' ); ?></strong> — <?php esc_html_e( 'Create a plugin, theme, app, or all-access bundle under Products with custom key formats, trials, and feature flags.', 'kmbk-license-engine' ); ?></li>
						<li>
							<strong><?php esc_html_e( 'Drop in the Unified Client SDK', 'kmbk-license-engine' ); ?></strong> — <?php esc_html_e( 'Download KMBKLicenseEngineClient.php (WordPress plugins/themes) or KMBKLicenseClientStandalone.php (PHP apps) and embed your Ed25519 public key.', 'kmbk-license-engine' ); ?>
							<div style="margin-top:6px;display:flex;gap:8px;flex-wrap:wrap;">
								<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'page' => 'kmbk-license-engine', 'kmbkle_download_sdk' => 'wp' ), admin_url( 'admin.php' ) ), 'kmbkle_download_sdk' ) ); ?>" class="button button-small button-secondary"><?php esc_html_e( 'Download WordPress SDK (.php)', 'kmbk-license-engine' ); ?></a>
								<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'page' => 'kmbk-license-engine', 'kmbkle_download_sdk' => 'standalone' ), admin_url( 'admin.php' ) ), 'kmbkle_download_sdk' ) ); ?>" class="button button-small button-secondary"><?php esc_html_e( 'Download Standalone PHP SDK (.php)', 'kmbk-license-engine' ); ?></a>
							</div>
						</li>
						<li><strong><?php esc_html_e( 'Issue, Renew & Monitor', 'kmbk-license-engine' ); ?></strong> — <?php esc_html_e( 'Manage keys in Admin or via WP-CLI (wp kmbk-license), with automated expiry reminder emails and staging domain exemptions.', 'kmbk-license-engine' ); ?></li>
						<?php if ( $is_pro ) : ?>
							<li><strong><?php esc_html_e( 'Automate Sales, Subscriptions & Updates', 'kmbk-license-engine' ); ?></strong> — <?php esc_html_e( 'Connect WooCommerce Variations/Subscriptions, Stripe/PayPal webhooks, S3/R2 release offload, GitHub stable/beta sync, Outbound Webhooks, and the Magic-Link Customer Portal.', 'kmbk-license-engine' ); ?></li>
						<?php else : ?>
							<li><strong><?php esc_html_e( 'Scale with KMBK License Engine Pro', 'kmbk-license-engine' ); ?></strong> — <?php esc_html_e( 'Add KMBK License Engine Pro for protected .zip / S3 / R2 auto-updates, Beta channels, WooCommerce Subscriptions & Variations, Stripe/PayPal lifecycle webhooks, Magic-Link Portal, Full CRUD REST API, Outbound Webhooks, Analytics, and Audit Logs.', 'kmbk-license-engine' ); ?></li>
						<?php endif; ?>
					</ol>
				</div>
			</div>

			<?php if ( ! $is_pro && ! defined( 'KMBK_LICENSE_ENGINE_PRO_VERSION' ) ) : ?>
				<div class="kmbkle-panel kmbkle-pro-callout" style="margin-top:20px;">
					<h2><?php esc_html_e( 'Automate Sales, Subscriptions & Updates with KMBK License Engine Pro', 'kmbk-license-engine' ); ?></h2>
					<ul class="kmbkle-pro-features">
						<li><strong><?php esc_html_e( 'Protected .zip / S3 / Cloudflare R2 Auto-Update Server', 'kmbk-license-engine' ); ?></strong> — <?php esc_html_e( 'Serve 1-click plugin & theme updates with Beta channels, version history rollbacks, SHA-256 checksums, and GitHub Release Sync.', 'kmbk-license-engine' ); ?></li>
						<li><strong><?php esc_html_e( 'WooCommerce Variations, Subscriptions & Stripe/PayPal Lifecycle Webhooks', 'kmbk-license-engine' ); ?></strong> — <?php esc_html_e( 'Auto-issue, renew, upgrade/switch, suspend, and revoke keys across the entire billing lifecycle.', 'kmbk-license-engine' ); ?></li>
						<li><strong><?php esc_html_e( 'Passwordless Magic-Link Portal & WooCommerce My Account Tab', 'kmbk-license-engine' ); ?></strong> — <?php esc_html_e( 'Guest buyers manage keys, rollbacks, beta opt-in, and active domains without needing a WP account.', 'kmbk-license-engine' ); ?></li>
						<li><strong><?php esc_html_e( 'Full Admin CRUD REST API, Outbound Webhooks, CSV Import/Export & Analytics', 'kmbk-license-engine' ); ?></strong> — <?php esc_html_e( 'Track version adoption, PHP/WP telemetry, deactivation feedback, and integrate with CRMs & billing systems.', 'kmbk-license-engine' ); ?></li>
					</ul>
				</div>
			<?php endif; ?>

			<?php do_action( 'kmbk_license_engine_dashboard_after_panels' ); ?>
		</div>
		<?php
	}
}
