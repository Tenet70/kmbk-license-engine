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
		$active_sites   = $this->activations->count_all_active();
		$api_base       = rest_url( 'kmbk-license-engine/v1' );
		$is_pro         = kmbk_license_engine()->is_pro();
		?>
		<div class="wrap kmbkle-admin-wrap">
			<?php
			AdminMenu::render_header(
				$is_pro ? __( 'License & Update Server', 'kmbk-license-engine' ) : __( 'Software License Server', 'kmbk-license-engine' ),
				$is_pro
					? __( 'Self-hosted Free/Pro software licensing and automatic WordPress update server.', 'kmbk-license-engine' )
					: __( 'Self-hosted software licensing server for WordPress plugins, themes, and PHP apps.', 'kmbk-license-engine' )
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
				</div>
				<div class="kmbkle-stat-card">
					<span class="kmbkle-stat-label"><?php esc_html_e( 'Total Keys Issued', 'kmbk-license-engine' ); ?></span>
					<strong><?php echo esc_html( (string) $total_keys ); ?></strong>
				</div>
				<div class="kmbkle-stat-card">
					<span class="kmbkle-stat-label"><?php esc_html_e( 'Active License Uses', 'kmbk-license-engine' ); ?></span>
					<strong><?php echo esc_html( (string) $active_sites ); ?></strong>
				</div>
			</div>

			<div class="kmbkle-grid-2">
				<div class="kmbkle-panel">
					<h2><?php esc_html_e( 'REST API Endpoints', 'kmbk-license-engine' ); ?></h2>
					<table class="widefat striped">
						<tbody>
							<tr><td><code>POST</code></td><td><code><?php echo esc_html( $api_base . '/activate' ); ?></code></td><td><?php esc_html_e( 'Activate key on a domain', 'kmbk-license-engine' ); ?></td></tr>
							<tr><td><code>POST</code></td><td><code><?php echo esc_html( $api_base . '/deactivate' ); ?></code></td><td><?php esc_html_e( 'Free up a seat on a domain', 'kmbk-license-engine' ); ?></td></tr>
							<tr><td><code>POST</code></td><td><code><?php echo esc_html( $api_base . '/verify' ); ?></code></td><td><?php esc_html_e( 'Verify status, tier & entitlements', 'kmbk-license-engine' ); ?></td></tr>
							<?php
							/**
							 * Allow KMBK License Engine Pro to list Pro REST endpoints (/update-check, /download, /licenses, webhooks).
							 */
							do_action( 'kmbk_license_engine_dashboard_api_rows', $api_base );
							?>
						</tbody>
					</table>
				</div>

				<div class="kmbkle-panel">
					<h2><?php esc_html_e( 'Getting Started', 'kmbk-license-engine' ); ?></h2>
					<ol class="kmbkle-steps">
						<li><strong><?php esc_html_e( 'Add your Product', 'kmbk-license-engine' ); ?></strong> — <?php esc_html_e( 'Create a product under KMBK License Engine → Products (e.g. "my-plugin-pro") and define your Pro feature flags.', 'kmbk-license-engine' ); ?></li>
						<li><strong><?php esc_html_e( 'Drop in the Client SDK', 'kmbk-license-engine' ); ?></strong> — <?php esc_html_e( 'Copy sdk/KMBKLicenseEngineClient.php into your plugin and guard Pro features with $license->is_pro() or $license->has_feature("...").', 'kmbk-license-engine' ); ?></li>
						<li><strong><?php esc_html_e( 'Issue & Deliver Keys', 'kmbk-license-engine' ); ?></strong> — <?php esc_html_e( 'Generate keys under KMBK License Engine → Licenses and email them directly to your customers.', 'kmbk-license-engine' ); ?></li>
						<?php if ( $is_pro ) : ?>
							<li><strong><?php esc_html_e( 'Automate Sales & Updates', 'kmbk-license-engine' ); ?></strong> — <?php esc_html_e( 'Upload protected .zip releases on each product, connect WooCommerce or Stripe/PayPal webhooks, and place [kmbk_license_engine_portal] on your customer account page.', 'kmbk-license-engine' ); ?></li>
						<?php else : ?>
							<li><strong><?php esc_html_e( 'Scale with KMBK License Engine Pro', 'kmbk-license-engine' ); ?></strong> — <?php esc_html_e( 'Add the optional KMBK License Engine Pro extension for protected .zip auto-updates, WooCommerce & Stripe/PayPal webhooks, a Customer Self-Service Portal, Bulk Key Generator, REST issuance API, and API Audit Logs.', 'kmbk-license-engine' ); ?></li>
						<?php endif; ?>
					</ol>
				</div>
			</div>

			<?php if ( ! $is_pro && ! defined( 'KMBK_LICENSE_ENGINE_PRO_VERSION' ) ) : ?>
				<div class="kmbkle-panel kmbkle-pro-callout" style="margin-top:20px;">
					<h2><?php esc_html_e( 'Automate Sales & Updates with KMBK License Engine Pro', 'kmbk-license-engine' ); ?></h2>
					<p><?php esc_html_e( 'Install the optional KMBK License Engine Pro add-on to turn your licensing server into a complete automated software sales and update platform:', 'kmbk-license-engine' ); ?></p>
					<ul class="kmbkle-pro-features">
						<li><strong><?php esc_html_e( 'Protected .zip Auto-Update Server', 'kmbk-license-engine' ); ?></strong> — <?php esc_html_e( 'Host Pro releases privately and serve 1-click WordPress updates via HMAC-signed URLs.', 'kmbk-license-engine' ); ?></li>
						<li><strong><?php esc_html_e( 'WooCommerce & Direct Stripe/PayPal Webhooks', 'kmbk-license-engine' ); ?></strong> — <?php esc_html_e( 'Auto-generate keys on checkout and auto-revoke on refund or cancellation.', 'kmbk-license-engine' ); ?></li>
						<li><strong><?php esc_html_e( 'Customer Self-Service Portal ([kmbk_license_engine_portal])', 'kmbk-license-engine' ); ?></strong> — <?php esc_html_e( 'Let buyers copy keys, deactivate old staging domains, and download the latest .zip.', 'kmbk-license-engine' ); ?></li>
						<li><strong><?php esc_html_e( 'Bulk Key Generator, CSV Export & Issuance API', 'kmbk-license-engine' ); ?></strong> — <?php esc_html_e( 'Create up to 100 keys at once, export CSVs, and issue keys via POST /wp-json/kmbk-license-engine/v1/licenses.', 'kmbk-license-engine' ); ?></li>
						<li><strong><?php esc_html_e( 'API Activity Audit Logs', 'kmbk-license-engine' ); ?></strong> — <?php esc_html_e( 'Monitor activations, verifications, update checks, and downloads with domain & IP details.', 'kmbk-license-engine' ); ?></li>
					</ul>
				</div>
			<?php endif; ?>

			<?php do_action( 'kmbk_license_engine_dashboard_after_panels' ); ?>
		</div>
		<?php
	}
}
