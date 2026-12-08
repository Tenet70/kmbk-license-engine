<?php
/**
 * Admin Licenses Management Page (Generate Keys, Search, Revoke, View Sites).
 *
 * @package KMBKLicenseEngine\Admin
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Admin;

use KMBKLicenseEngine\Database\ActivationRepository;
use KMBKLicenseEngine\Database\LicenseRepository;
use KMBKLicenseEngine\Database\ProductRepository;
use KMBKLicenseEngine\Emails\LicenseMailer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LicensesPage {

	private ProductRepository $products;
	private LicenseRepository $licenses;
	private ActivationRepository $activations;
	private LicenseMailer $mailer;

	public function __construct(
		ProductRepository $products,
		LicenseRepository $licenses,
		ActivationRepository $activations,
		LicenseMailer $mailer
	) {
		$this->products    = $products;
		$this->licenses    = $licenses;
		$this->activations = $activations;
		$this->mailer      = $mailer;
	}

	public function handle_actions(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Quick row actions (activate / suspend / revoke / resend / delete / deactivate_site).
		if (
			isset( $_GET['page'], $_GET['kmbkle_action'], $_GET['license_id'], $_GET['_wpnonce'] )
			&& 'kmbk-license-engine-licenses' === $_GET['page']
		) {
			$lid    = absint( $_GET['license_id'] );
			$action = sanitize_key( (string) wp_unslash( $_GET['kmbkle_action'] ) );

			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'kmbkle_lic_' . $action . '_' . $lid ) ) {
				if ( in_array( $action, array( 'active', 'suspended', 'revoked' ), true ) ) {
					$this->licenses->set_status( $lid, $action );
				} elseif ( 'delete' === $action ) {
					$this->licenses->delete( $lid );
				} elseif ( 'resend' === $action ) {
					$lic = $this->licenses->find( $lid );
					if ( $lic ) {
						$this->mailer->send_license_email( $lic );
					}
				} elseif ( 'deactivate_site' === $action && ! empty( $_GET['activation_id'] ) ) {
					$this->activations->deactivate_by_id( absint( $_GET['activation_id'] ), $lid );
				}
				wp_safe_redirect( add_query_arg( array( 'page' => 'kmbk-license-engine-licenses', 'kmbkle_msg' => 'updated' ), admin_url( 'admin.php' ) ) );
				exit;
			}
		}

		// Generate single license key (or bulk up to 100 when KMBK License Engine Pro bulk_api is active).
		if ( ! empty( $_POST['kmbkle_generate_nonce'] ) ) {
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kmbkle_generate_nonce'] ) ), 'kmbkle_generate_license' ) ) {
				$max_qty       = max( 1, (int) apply_filters( 'kmbk_license_engine_max_bulk_quantity', 1 ) );
				$product_id    = absint( $_POST['product_id'] ?? 0 );
				$quantity      = max( 1, min( $max_qty, absint( $_POST['quantity'] ?? 1 ) ) );
				$customer_name = sanitize_text_field( (string) wp_unslash( $_POST['customer_name'] ?? '' ) );
				$email         = sanitize_email( (string) wp_unslash( $_POST['customer_email'] ?? '' ) );
				$tier          = sanitize_key( (string) wp_unslash( $_POST['tier'] ?? '' ) );
				$max_sites     = isset( $_POST['max_sites'] ) && '' !== $_POST['max_sites'] ? absint( $_POST['max_sites'] ) : null;
				$validity_days = isset( $_POST['validity_days'] ) && '' !== $_POST['validity_days'] ? absint( $_POST['validity_days'] ) : null;
				$send_email    = ! empty( $_POST['send_email'] );

				$created = 0;

				for ( $i = 0; $i < $quantity; $i++ ) {
					$payload = array(
						'product_id'     => $product_id,
						'customer_name'  => $customer_name,
						'customer_email' => $email,
						'source'         => 'manual',
					);
					if ( '' !== $tier ) {
						$payload['tier'] = $tier;
					}
					if ( null !== $max_sites ) {
						$payload['max_sites'] = $max_sites;
					}
					if ( null !== $validity_days ) {
						$payload['validity_days'] = $validity_days;
					}

					$lic = $this->licenses->create( $payload );
					if ( is_wp_error( $lic ) ) {
						break;
					}

					++$created;
					if ( $send_email && 1 === $quantity ) {
						$this->mailer->send_license_email( $lic );
					}
				}

				$result_msg = $created > 0 ? 'created' : 'error';

				wp_safe_redirect( add_query_arg( array( 'page' => 'kmbk-license-engine-licenses', 'kmbkle_msg' => $result_msg ), admin_url( 'admin.php' ) ) );
				exit;
			}
		}
	}

	public function render(): void {
		$products   = $this->products->all();
		$prod_by_id = array();
		foreach ( $products as $p ) {
			$prod_by_id[ $p->id ] = $p;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = sanitize_text_field( (string) wp_unslash( $_GET['s'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$msg = sanitize_key( (string) wp_unslash( $_GET['kmbkle_msg'] ?? '' ) );

		$licenses = $this->licenses->query(
			array(
				'search' => $search,
				'limit'  => 100,
			)
		);
		?>
		<div class="wrap kmbkle-admin-wrap">
			<?php AdminMenu::render_header( __( 'License Keys', 'kmbk-license-engine' ), __( 'Generate keys, inspect active domains, and manage customer entitlements.', 'kmbk-license-engine' ) ); ?>

			<?php if ( 'created' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'License key(s) generated.', 'kmbk-license-engine' ); ?></p></div>
			<?php elseif ( 'updated' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'License updated.', 'kmbk-license-engine' ); ?></p></div>
			<?php elseif ( 'error' === $msg ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Could not generate license key. Please verify the selected product and try again.', 'kmbk-license-engine' ); ?></p></div>
			<?php endif; ?>

			<div class="kmbkle-panel" style="margin-bottom:20px;">
				<div class="kmbkle-panel-header">
					<h2 style="margin:0;"><?php echo kmbk_license_engine()->has_feature( 'bulk_api' ) ? esc_html__( 'Generate License Key(s)', 'kmbk-license-engine' ) : esc_html__( 'Generate License Key', 'kmbk-license-engine' ); ?></h2>
				</div>

				<?php if ( empty( $products ) ) : ?>
					<p style="margin-top:12px;"><?php esc_html_e( 'Create a product first under KMBK License Engine → Products before generating keys.', 'kmbk-license-engine' ); ?></p>
				<?php else : ?>
					<form method="post" class="kmbkle-inline-form" style="margin-top:14px;">
						<?php wp_nonce_field( 'kmbkle_generate_license', 'kmbkle_generate_nonce' ); ?>
						<select name="product_id" required>
							<?php foreach ( $products as $p ) : ?>
								<option value="<?php echo esc_attr( (string) $p->id ); ?>"><?php echo esc_html( $p->name ); ?></option>
							<?php endforeach; ?>
						</select>
						<input type="text" name="customer_name" placeholder="<?php esc_attr_e( 'Customer Name', 'kmbk-license-engine' ); ?>" />
						<input type="email" name="customer_email" placeholder="<?php esc_attr_e( 'Customer Email', 'kmbk-license-engine' ); ?>" />
						<input type="text" name="tier" placeholder="<?php esc_attr_e( 'Tier (default)', 'kmbk-license-engine' ); ?>" style="width:110px;" />
						<input type="number" name="max_sites" min="0" placeholder="<?php esc_attr_e( 'Sites', 'kmbk-license-engine' ); ?>" style="width:80px;" />
						<input type="number" name="validity_days" min="0" placeholder="<?php esc_attr_e( 'Days', 'kmbk-license-engine' ); ?>" style="width:80px;" />
						<?php
						/**
						 * Allow KMBK License Engine Pro to inject bulk quantity input (1–100).
						 */
						do_action( 'kmbk_license_engine_licenses_generate_fields' );
						?>
						<label><input type="checkbox" name="send_email" value="1" checked /> <?php esc_html_e( 'Email key', 'kmbk-license-engine' ); ?></label>
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Generate', 'kmbk-license-engine' ); ?></button>
					</form>
				<?php endif; ?>
			</div>

			<div class="kmbkle-toolbar">
				<form method="get" style="display:flex;gap:8px;align-items:center;">
					<input type="hidden" name="page" value="kmbk-license-engine-licenses" />
					<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search key, email, or order...', 'kmbk-license-engine' ); ?>" style="width:280px;" />
					<button type="submit" class="button"><?php esc_html_e( 'Search', 'kmbk-license-engine' ); ?></button>
				</form>
				<?php
				/**
				 * Allow KMBK License Engine Pro to render extra toolbar actions (e.g., Export CSV).
				 *
				 * @param string $search Active search filter.
				 */
				do_action( 'kmbk_license_engine_licenses_toolbar_extra', $search );
				?>
			</div>

			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th style="width:24%;"><?php esc_html_e( 'License Key', 'kmbk-license-engine' ); ?></th>
						<th><?php esc_html_e( 'Product / Tier', 'kmbk-license-engine' ); ?></th>
						<th><?php esc_html_e( 'Customer', 'kmbk-license-engine' ); ?></th>
						<th><?php esc_html_e( 'Active Sites', 'kmbk-license-engine' ); ?></th>
						<th><?php esc_html_e( 'Status / Expires', 'kmbk-license-engine' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'kmbk-license-engine' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $licenses ) ) : ?>
						<tr><td colspan="6"><?php esc_html_e( 'No license keys found.', 'kmbk-license-engine' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $licenses as $lic ) : ?>
							<?php
							$prod  = $prod_by_id[ $lic->product_id ] ?? null;
							$sites = $this->activations->get_active_for_license( $lic->id );
							?>
							<tr>
								<td>
									<code class="kmbkle-copy-key" title="<?php esc_attr_e( 'Click to copy', 'kmbk-license-engine' ); ?>"><?php echo esc_html( $lic->license_key ); ?></code><br />
									<small style="color:#6b7280;"><?php echo esc_html( strtoupper( (string) $lic->source ) . ( $lic->order_ref ? ' • ' . $lic->order_ref : '' ) ); ?></small>
								</td>
								<td>
									<strong><?php echo esc_html( $prod ? $prod->name : '#' . $lic->product_id ); ?></strong><br />
									<span class="kmbkle-pill-dark"><?php echo esc_html( strtoupper( (string) $lic->tier ) ); ?></span>
								</td>
								<td>
									<?php echo esc_html( $lic->customer_name ?: '—' ); ?><br />
									<small><?php echo esc_html( $lic->customer_email ?: '' ); ?></small>
								</td>
								<td>
									<strong><?php echo esc_html( count( $sites ) . ' / ' . ( $lic->max_sites > 0 ? $lic->max_sites : '∞' ) ); ?></strong>
									<?php foreach ( $sites as $site ) : ?>
										<div style="font-size:11px;margin-top:3px;">
											<?php echo esc_html( $site->domain ); ?>
											<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=kmbk-license-engine-licenses&kmbkle_action=deactivate_site&license_id=' . $lic->id . '&activation_id=' . $site->id ), 'kmbkle_lic_deactivate_site_' . $lic->id ) ); ?>" style="color:#b91c1c;">[×]</a>
										</div>
									<?php endforeach; ?>
								</td>
								<td>
									<span class="kmbkle-status kmbkle-status--<?php echo esc_attr( sanitize_html_class( (string) $lic->status ) ); ?>"><?php echo esc_html( ucfirst( (string) $lic->status ) ); ?></span><br />
									<small><?php echo ! empty( $lic->expires_at ) ? esc_html( wp_date( get_option( 'date_format' ), strtotime( (string) $lic->expires_at ) ) ) : esc_html__( 'Lifetime', 'kmbk-license-engine' ); ?></small>
								</td>
								<td>
									<?php if ( 'active' !== $lic->status ) : ?>
										<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=kmbk-license-engine-licenses&kmbkle_action=active&license_id=' . $lic->id ), 'kmbkle_lic_active_' . $lic->id ) ); ?>"><?php esc_html_e( 'Activate', 'kmbk-license-engine' ); ?></a> |
									<?php else : ?>
										<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=kmbk-license-engine-licenses&kmbkle_action=revoked&license_id=' . $lic->id ), 'kmbkle_lic_revoked_' . $lic->id ) ); ?>"><?php esc_html_e( 'Revoke', 'kmbk-license-engine' ); ?></a> |
									<?php endif; ?>
									<?php if ( '' !== $lic->customer_email ) : ?>
										<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=kmbk-license-engine-licenses&kmbkle_action=resend&license_id=' . $lic->id ), 'kmbkle_lic_resend_' . $lic->id ) ); ?>"><?php esc_html_e( 'Email', 'kmbk-license-engine' ); ?></a> |
									<?php endif; ?>
									<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=kmbk-license-engine-licenses&kmbkle_action=delete&license_id=' . $lic->id ), 'kmbkle_lic_delete_' . $lic->id ) ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Delete this license key?', 'kmbk-license-engine' ) ); ?>');" style="color:#b91c1c;"><?php esc_html_e( 'Delete', 'kmbk-license-engine' ); ?></a>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
