<?php
/**
 * KeyForge Admin Dashboard Page.
 *
 * @package KeyForge\Admin
 */

declare(strict_types=1);

namespace KeyForge\Admin;

use KeyForge\Database\ActivationRepository;
use KeyForge\Database\LicenseRepository;
use KeyForge\Database\ProductRepository;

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
		$api_base       = rest_url( 'keyforge/v1' );
		$is_pro         = keyforge()->is_pro();
		$free_limit     = keyforge()->get_license_limit();
		?>
		<div class="wrap kf-admin-wrap">
			<?php
			AdminMenu::render_header(
				$is_pro ? __( 'License & Update Server', 'keyforge' ) : __( 'Software License Server', 'keyforge' ),
				$is_pro
					? __( 'Self-hosted Free/Pro software licensing and automatic WordPress update server.', 'keyforge' )
					: __( 'Self-hosted software licensing server for WordPress plugins, themes, and PHP apps.', 'keyforge' )
			);
			?>

			<div class="kf-stats">
				<div class="kf-stat-card">
					<span class="kf-stat-label"><?php esc_html_e( 'Products', 'keyforge' ); ?></span>
					<strong><?php echo esc_html( (string) $total_products ); ?></strong>
				</div>
				<div class="kf-stat-card">
					<span class="kf-stat-label"><?php esc_html_e( 'Active Licenses', 'keyforge' ); ?></span>
					<strong><?php echo esc_html( (string) $active_keys ); ?></strong>
				</div>
				<div class="kf-stat-card">
					<span class="kf-stat-label"><?php esc_html_e( 'Total Keys Issued', 'keyforge' ); ?></span>
					<strong>
						<?php echo esc_html( $free_limit > 0 ? $total_keys . ' / ' . $free_limit : (string) $total_keys ); ?>
					</strong>
					<?php if ( $free_limit > 0 ) : ?>
						<span class="kf-stat-meta"><?php esc_html_e( 'Free edition limit', 'keyforge' ); ?></span>
					<?php endif; ?>
				</div>
				<div class="kf-stat-card">
					<span class="kf-stat-label"><?php esc_html_e( 'Active License Uses', 'keyforge' ); ?></span>
					<strong>
						<?php echo esc_html( $free_limit > 0 ? $active_sites . ' / ' . $free_limit : (string) $active_sites ); ?>
					</strong>
					<?php if ( $free_limit > 0 ) : ?>
						<span class="kf-stat-meta"><?php esc_html_e( 'Free edition limit', 'keyforge' ); ?></span>
					<?php endif; ?>
				</div>
			</div>

			<div class="kf-grid-2">
				<div class="kf-panel">
					<h2><?php esc_html_e( 'REST API Endpoints', 'keyforge' ); ?></h2>
					<table class="widefat striped">
						<tbody>
							<tr><td><code>POST</code></td><td><code><?php echo esc_html( $api_base . '/activate' ); ?></code></td><td><?php esc_html_e( 'Activate key on a domain', 'keyforge' ); ?></td></tr>
							<tr><td><code>POST</code></td><td><code><?php echo esc_html( $api_base . '/deactivate' ); ?></code></td><td><?php esc_html_e( 'Free up a seat on a domain', 'keyforge' ); ?></td></tr>
							<tr><td><code>POST</code></td><td><code><?php echo esc_html( $api_base . '/verify' ); ?></code></td><td><?php esc_html_e( 'Verify status, tier & entitlements', 'keyforge' ); ?></td></tr>
							<?php
							/**
							 * Allow KeyForge Pro to list Pro REST endpoints (/update-check, /download, /licenses, webhooks).
							 */
							do_action( 'keyforge_dashboard_api_rows', $api_base );
							?>
						</tbody>
					</table>
				</div>

				<div class="kf-panel">
					<h2><?php esc_html_e( 'Getting Started', 'keyforge' ); ?></h2>
					<ol class="kf-steps">
						<li><strong><?php esc_html_e( 'Add your Product', 'keyforge' ); ?></strong> — <?php esc_html_e( 'Create a product under KeyForge → Products (e.g. "my-plugin-pro") and define your Pro feature flags.', 'keyforge' ); ?></li>
						<li><strong><?php esc_html_e( 'Drop in the Client SDK', 'keyforge' ); ?></strong> — <?php esc_html_e( 'Copy sdk/KeyForgeClient.php into your plugin and guard Pro features with $license->is_pro() or $license->has_feature("...").', 'keyforge' ); ?></li>
						<li><strong><?php esc_html_e( 'Issue & Deliver Keys', 'keyforge' ); ?></strong> — <?php esc_html_e( 'Generate keys under KeyForge → Licenses and email them directly to your customers.', 'keyforge' ); ?></li>
						<?php if ( $is_pro ) : ?>
							<li><strong><?php esc_html_e( 'Automate Sales & Updates', 'keyforge' ); ?></strong> — <?php esc_html_e( 'Upload protected .zip releases on each product, connect WooCommerce or Stripe/PayPal webhooks, and place [keyforge_portal] on your customer account page.', 'keyforge' ); ?></li>
						<?php else : ?>
							<li><strong><?php esc_html_e( 'Scale with KeyForge Pro', 'keyforge' ); ?></strong> — <?php esc_html_e( 'Upgrade to KeyForge Pro to unlock unlimited licenses and active installs, protected .zip auto-updates, WooCommerce & Stripe/PayPal webhooks, a Customer Self-Service Portal, Bulk Key Generator, REST issuance API, and API Audit Logs.', 'keyforge' ); ?></li>
						<?php endif; ?>
					</ol>
				</div>
			</div>

			<?php if ( ! $is_pro && ! defined( 'KEYFORGE_PRO_VERSION' ) ) : ?>
				<div class="kf-panel kf-pro-callout" style="margin-top:20px;">
					<h2><?php esc_html_e( 'Unlock Unlimited Licenses & Automation with KeyForge Pro', 'keyforge' ); ?></h2>
					<p>
						<?php
						printf(
							/* translators: 1: maximum license keys allowed on Free edition, 2: maximum active license uses allowed on Free edition */
							esc_html__( 'You are running KeyForge Core (Free — up to %1$d licenses and %2$d active license uses). Install the KeyForge Pro add-on to remove limits and turn your site into a complete software sales and update server:', 'keyforge' ),
							(int) $free_limit,
							(int) $free_limit
						);
						?>
					</p>
					<ul class="kf-pro-features">
						<li><strong><?php esc_html_e( 'Unlimited Licenses & Active Installs', 'keyforge' ); ?></strong> — <?php esc_html_e( 'Issue and activate unlimited license keys across all your products and customers.', 'keyforge' ); ?></li>
						<li><strong><?php esc_html_e( 'Protected .zip Auto-Update Server', 'keyforge' ); ?></strong> — <?php esc_html_e( 'Host Pro releases privately and serve 1-click WordPress updates via HMAC-signed URLs.', 'keyforge' ); ?></li>
						<li><strong><?php esc_html_e( 'WooCommerce & Direct Stripe/PayPal Webhooks', 'keyforge' ); ?></strong> — <?php esc_html_e( 'Auto-generate keys on checkout and auto-revoke on refund or cancellation.', 'keyforge' ); ?></li>
						<li><strong><?php esc_html_e( 'Customer Self-Service Portal ([keyforge_portal])', 'keyforge' ); ?></strong> — <?php esc_html_e( 'Let buyers copy keys, deactivate old staging domains, and download the latest .zip.', 'keyforge' ); ?></li>
						<li><strong><?php esc_html_e( 'Bulk Key Generator, CSV Export & Issuance API', 'keyforge' ); ?></strong> — <?php esc_html_e( 'Create up to 100 keys at once, export CSVs, and issue keys via POST /wp-json/keyforge/v1/licenses.', 'keyforge' ); ?></li>
						<li><strong><?php esc_html_e( 'API Activity Audit Logs', 'keyforge' ); ?></strong> — <?php esc_html_e( 'Monitor activations, verifications, update checks, and downloads with domain & IP details.', 'keyforge' ); ?></li>
					</ul>
				</div>
			<?php endif; ?>

			<?php do_action( 'keyforge_dashboard_after_panels' ); ?>
		</div>
		<?php
	}
}
