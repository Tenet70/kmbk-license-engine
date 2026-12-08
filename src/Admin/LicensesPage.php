<?php
/**
 * Admin Licenses Management Page (Generate Keys, Search, Revoke, View Sites).
 *
 * @package KeyForge\Admin
 */

declare(strict_types=1);

namespace KeyForge\Admin;

use KeyForge\Database\ActivationRepository;
use KeyForge\Database\LicenseRepository;
use KeyForge\Database\ProductRepository;
use KeyForge\Emails\LicenseMailer;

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
			isset( $_GET['page'], $_GET['kf_action'], $_GET['license_id'], $_GET['_wpnonce'] )
			&& 'keyforge-licenses' === $_GET['page']
		) {
			$lid    = absint( $_GET['license_id'] );
			$action = sanitize_key( (string) wp_unslash( $_GET['kf_action'] ) );

			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'kf_lic_' . $action . '_' . $lid ) ) {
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
				wp_safe_redirect( add_query_arg( array( 'page' => 'keyforge-licenses', 'kf_msg' => 'updated' ), admin_url( 'admin.php' ) ) );
				exit;
			}
		}

		// Generate single license key (or bulk up to 100 when KeyForge Pro bulk_api is active).
		if ( ! empty( $_POST['kf_generate_nonce'] ) ) {
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kf_generate_nonce'] ) ), 'kf_generate_license' ) ) {
				$max_qty       = max( 1, (int) apply_filters( 'keyforge_max_bulk_quantity', 1 ) );
				$product_id    = absint( $_POST['product_id'] ?? 0 );
				$quantity      = max( 1, min( $max_qty, absint( $_POST['quantity'] ?? 1 ) ) );
				$customer_name = sanitize_text_field( (string) wp_unslash( $_POST['customer_name'] ?? '' ) );
				$email         = sanitize_email( (string) wp_unslash( $_POST['customer_email'] ?? '' ) );
				$tier          = sanitize_key( (string) wp_unslash( $_POST['tier'] ?? '' ) );
				$max_sites     = isset( $_POST['max_sites'] ) && '' !== $_POST['max_sites'] ? absint( $_POST['max_sites'] ) : null;
				$validity_days = isset( $_POST['validity_days'] ) && '' !== $_POST['validity_days'] ? absint( $_POST['validity_days'] ) : null;
				$send_email    = ! empty( $_POST['send_email'] );

				$created   = 0;
				$limit_hit = false;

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
						if ( 'kf_free_limit_reached' === $lic->get_error_code() ) {
							$limit_hit = true;
						}
						break;
					}

					++$created;
					if ( $send_email && 1 === $quantity ) {
						$this->mailer->send_license_email( $lic );
					}
				}

				if ( $limit_hit && 0 === $created ) {
					$result_msg = 'limit_reached';
				} elseif ( $created > 0 ) {
					$result_msg = 'created';
				} else {
					$result_msg = 'error';
				}

				wp_safe_redirect( add_query_arg( array( 'page' => 'keyforge-licenses', 'kf_msg' => $result_msg ), admin_url( 'admin.php' ) ) );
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
		$msg = sanitize_key( (string) wp_unslash( $_GET['kf_msg'] ?? '' ) );

		$licenses = $this->licenses->query(
			array(
				'search' => $search,
				'limit'  => 100,
			)
		);

		$free_limit    = keyforge()->get_license_limit();
		$total_keys    = $this->licenses->count();
		$active_uses   = $this->activations->count_all_active();
		$limit_reached = $free_limit > 0 && $total_keys >= $free_limit;
		?>
		<div class="wrap kf-admin-wrap">
			<?php AdminMenu::render_header( __( 'License Keys', 'keyforge' ), __( 'Generate keys, inspect active domains, and manage customer entitlements.', 'keyforge' ) ); ?>

			<?php if ( 'created' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'License key(s) generated.', 'keyforge' ); ?></p></div>
			<?php elseif ( 'updated' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'License updated.', 'keyforge' ); ?></p></div>
			<?php elseif ( 'limit_reached' === $msg ) : ?>
				<div class="notice notice-warning is-dismissible">
					<p>
						<?php
						printf(
							/* translators: %d: maximum license keys allowed on Free edition */
							esc_html__( 'KeyForge Free is limited to %d licenses. Delete an unused key below or upgrade to KeyForge Pro for unlimited licenses.', 'keyforge' ),
							(int) $free_limit
						);
						?>
					</p>
				</div>
			<?php elseif ( 'error' === $msg ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Could not generate license key. Please verify the selected product and try again.', 'keyforge' ); ?></p></div>
			<?php endif; ?>

			<div class="kf-panel" style="margin-bottom:20px;">
				<div class="kf-panel-header">
					<h2 style="margin:0;"><?php echo keyforge()->has_feature( 'bulk_api' ) ? esc_html__( 'Generate License Key(s)', 'keyforge' ) : esc_html__( 'Generate License Key', 'keyforge' ); ?></h2>
					<?php if ( $free_limit > 0 ) : ?>
						<div class="kf-usage-pills">
							<span class="kf-badge <?php echo $limit_reached ? 'kf-badge--warn' : ''; ?>">
								<?php
								printf(
									/* translators: 1: current licenses count, 2: free edition limit */
									esc_html__( 'Licenses: %1$d / %2$d (Free)', 'keyforge' ),
									(int) $total_keys,
									(int) $free_limit
								);
								?>
							</span>
							<span class="kf-badge <?php echo $active_uses >= $free_limit ? 'kf-badge--warn' : ''; ?>">
								<?php
								printf(
									/* translators: 1: current active installs, 2: free edition limit */
									esc_html__( 'Active Uses: %1$d / %2$d (Free)', 'keyforge' ),
									(int) $active_uses,
									(int) $free_limit
								);
								?>
							</span>
						</div>
					<?php endif; ?>
				</div>

				<?php if ( $limit_reached ) : ?>
					<div class="kf-limit-box">
						<p style="margin:0 0 8px;">
							<strong>
								<?php
								printf(
									/* translators: 1: current licenses count, 2: free edition limit */
									esc_html__( 'Free Edition Limit Reached (%1$d of %2$d licenses used)', 'keyforge' ),
									(int) $total_keys,
									(int) $free_limit
								);
								?>
							</strong>
						</p>
						<p style="margin:0 0 10px;">
							<?php
							printf(
								/* translators: 1: maximum license keys allowed on Free edition, 2: maximum active license uses allowed on Free edition */
								esc_html__( 'KeyForge Free allows up to %1$d license keys and %2$d active license uses. Upgrade to KeyForge Pro to unlock unlimited licenses, unlimited active installs, auto-updates, WooCommerce & Stripe/PayPal webhooks, Customer Portal, Bulk Keys, and Audit Logs — or delete an unused key below to free a slot.', 'keyforge' ),
								(int) $free_limit,
								(int) $free_limit
							);
							?>
						</p>
						<?php if ( defined( 'KEYFORGE_PRO_VERSION' ) ) : ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=keyforge-settings&tab=license' ) ); ?>" class="button button-primary">
								<?php esc_html_e( 'Activate KeyForge Pro License', 'keyforge' ); ?>
							</a>
						<?php endif; ?>
					</div>
				<?php elseif ( empty( $products ) ) : ?>
					<p style="margin-top:12px;"><?php esc_html_e( 'Create a product first under KeyForge → Products before generating keys.', 'keyforge' ); ?></p>
				<?php else : ?>
					<?php if ( $free_limit > 0 && $active_uses >= $free_limit ) : ?>
						<p class="description" style="margin:10px 0 12px;color:#92400e;">
							<?php
							printf(
								/* translators: %d: maximum active license uses allowed on Free edition */
								esc_html__( 'Note: All %d Free active license uses are currently occupied. Deactivate an existing site or upgrade to KeyForge Pro before activating additional domains.', 'keyforge' ),
								(int) $free_limit
							);
							?>
						</p>
					<?php endif; ?>
					<form method="post" class="kf-inline-form" style="margin-top:14px;">
						<?php wp_nonce_field( 'kf_generate_license', 'kf_generate_nonce' ); ?>
						<select name="product_id" required>
							<?php foreach ( $products as $p ) : ?>
								<option value="<?php echo esc_attr( (string) $p->id ); ?>"><?php echo esc_html( $p->name ); ?></option>
							<?php endforeach; ?>
						</select>
						<input type="text" name="customer_name" placeholder="<?php esc_attr_e( 'Customer Name', 'keyforge' ); ?>" />
						<input type="email" name="customer_email" placeholder="<?php esc_attr_e( 'Customer Email', 'keyforge' ); ?>" />
						<input type="text" name="tier" placeholder="<?php esc_attr_e( 'Tier (default)', 'keyforge' ); ?>" style="width:110px;" />
						<input type="number" name="max_sites" min="0" placeholder="<?php esc_attr_e( 'Sites', 'keyforge' ); ?>" style="width:80px;" />
						<input type="number" name="validity_days" min="0" placeholder="<?php esc_attr_e( 'Days', 'keyforge' ); ?>" style="width:80px;" />
						<?php
						/**
						 * Allow KeyForge Pro to inject bulk quantity input (1–100).
						 */
						do_action( 'keyforge_licenses_generate_fields' );
						?>
						<label><input type="checkbox" name="send_email" value="1" checked /> <?php esc_html_e( 'Email key', 'keyforge' ); ?></label>
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Generate', 'keyforge' ); ?></button>
					</form>
				<?php endif; ?>
			</div>

			<div class="kf-toolbar">
				<form method="get" style="display:flex;gap:8px;align-items:center;">
					<input type="hidden" name="page" value="keyforge-licenses" />
					<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search key, email, or order...', 'keyforge' ); ?>" style="width:280px;" />
					<button type="submit" class="button"><?php esc_html_e( 'Search', 'keyforge' ); ?></button>
				</form>
				<?php
				/**
				 * Allow KeyForge Pro to render extra toolbar actions (e.g., Export CSV).
				 *
				 * @param string $search Active search filter.
				 */
				do_action( 'keyforge_licenses_toolbar_extra', $search );
				?>
			</div>

			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th style="width:24%;"><?php esc_html_e( 'License Key', 'keyforge' ); ?></th>
						<th><?php esc_html_e( 'Product / Tier', 'keyforge' ); ?></th>
						<th><?php esc_html_e( 'Customer', 'keyforge' ); ?></th>
						<th><?php esc_html_e( 'Active Sites', 'keyforge' ); ?></th>
						<th><?php esc_html_e( 'Status / Expires', 'keyforge' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'keyforge' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $licenses ) ) : ?>
						<tr><td colspan="6"><?php esc_html_e( 'No license keys found.', 'keyforge' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $licenses as $lic ) : ?>
							<?php
							$prod  = $prod_by_id[ $lic->product_id ] ?? null;
							$sites = $this->activations->get_active_for_license( $lic->id );
							?>
							<tr>
								<td>
									<code class="kf-copy-key" title="<?php esc_attr_e( 'Click to copy', 'keyforge' ); ?>"><?php echo esc_html( $lic->license_key ); ?></code><br />
									<small style="color:#6b7280;"><?php echo esc_html( strtoupper( (string) $lic->source ) . ( $lic->order_ref ? ' • ' . $lic->order_ref : '' ) ); ?></small>
								</td>
								<td>
									<strong><?php echo esc_html( $prod ? $prod->name : '#' . $lic->product_id ); ?></strong><br />
									<span class="kf-pill-dark"><?php echo esc_html( strtoupper( (string) $lic->tier ) ); ?></span>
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
											<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=keyforge-licenses&kf_action=deactivate_site&license_id=' . $lic->id . '&activation_id=' . $site->id ), 'kf_lic_deactivate_site_' . $lic->id ) ); ?>" style="color:#b91c1c;">[×]</a>
										</div>
									<?php endforeach; ?>
								</td>
								<td>
									<span class="kf-status kf-status--<?php echo esc_attr( sanitize_html_class( (string) $lic->status ) ); ?>"><?php echo esc_html( ucfirst( (string) $lic->status ) ); ?></span><br />
									<small><?php echo ! empty( $lic->expires_at ) ? esc_html( wp_date( get_option( 'date_format' ), strtotime( (string) $lic->expires_at ) ) ) : esc_html__( 'Lifetime', 'keyforge' ); ?></small>
								</td>
								<td>
									<?php if ( 'active' !== $lic->status ) : ?>
										<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=keyforge-licenses&kf_action=active&license_id=' . $lic->id ), 'kf_lic_active_' . $lic->id ) ); ?>"><?php esc_html_e( 'Activate', 'keyforge' ); ?></a> |
									<?php else : ?>
										<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=keyforge-licenses&kf_action=revoked&license_id=' . $lic->id ), 'kf_lic_revoked_' . $lic->id ) ); ?>"><?php esc_html_e( 'Revoke', 'keyforge' ); ?></a> |
									<?php endif; ?>
									<?php if ( '' !== $lic->customer_email ) : ?>
										<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=keyforge-licenses&kf_action=resend&license_id=' . $lic->id ), 'kf_lic_resend_' . $lic->id ) ); ?>"><?php esc_html_e( 'Email', 'keyforge' ); ?></a> |
									<?php endif; ?>
									<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=keyforge-licenses&kf_action=delete&license_id=' . $lic->id ), 'kf_lic_delete_' . $lic->id ) ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Delete this license key?', 'keyforge' ) ); ?>');" style="color:#b91c1c;"><?php esc_html_e( 'Delete', 'keyforge' ); ?></a>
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
