<?php
/**
 * Admin Licenses Management Page (Generate, Edit, Filter, Paginate, Bulk Actions, Active Sites).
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

		// Save edited license.
		if ( ! empty( $_POST['kmbkle_edit_license_nonce'] ) ) {
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kmbkle_edit_license_nonce'] ) ), 'kmbkle_edit_license' ) ) {
				$lid = absint( $_POST['license_id'] ?? 0 );
				if ( $lid > 0 ) {
					$expires_raw = trim( sanitize_text_field( (string) wp_unslash( $_POST['expires_at'] ?? '' ) ) );
					$expires_at  = null;
					if ( '' !== $expires_raw ) {
						$ts         = strtotime( $expires_raw );
						$expires_at = $ts ? gmdate( 'Y-m-d H:i:s', $ts ) : null;
					}

					$this->licenses->update(
						$lid,
						array(
							'status'           => sanitize_key( (string) wp_unslash( $_POST['status'] ?? 'active' ) ),
							'tier'             => sanitize_key( (string) wp_unslash( $_POST['tier'] ?? 'pro' ) ),
							'max_sites'        => absint( $_POST['max_sites'] ?? 1 ),
							'expires_at'       => $expires_at,
							'customer_name'    => sanitize_text_field( (string) wp_unslash( $_POST['customer_name'] ?? '' ) ),
							'customer_email'   => sanitize_email( (string) wp_unslash( $_POST['customer_email'] ?? '' ) ),
							'entitlements'     => sanitize_text_field( (string) wp_unslash( $_POST['entitlements'] ?? '' ) ),
							'allowed_products' => sanitize_text_field( (string) wp_unslash( $_POST['allowed_products'] ?? '' ) ),
							'subscription_ref' => sanitize_text_field( (string) wp_unslash( $_POST['subscription_ref'] ?? '' ) ),
							'order_ref'        => sanitize_text_field( (string) wp_unslash( $_POST['order_ref'] ?? '' ) ),
							'beta_opt_in'      => ! empty( $_POST['beta_opt_in'] ) ? 1 : 0,
							'is_trial'         => ! empty( $_POST['is_trial'] ) ? 1 : 0,
							'notes'            => sanitize_textarea_field( (string) wp_unslash( $_POST['notes'] ?? '' ) ),
						)
					);

					wp_safe_redirect(
						add_query_arg(
							array(
								'page'       => 'kmbk-license-engine-licenses',
								'action'     => 'edit',
								'license_id' => $lid,
								'kmbkle_msg' => 'updated',
							),
							admin_url( 'admin.php' )
						)
					);
					exit;
				}
			}
		}

		// Quick extend button from edit screen.
		if ( ! empty( $_POST['kmbkle_quick_extend_nonce'] ) ) {
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kmbkle_quick_extend_nonce'] ) ), 'kmbkle_quick_extend' ) ) {
				$lid  = absint( $_POST['license_id'] ?? 0 );
				$days = absint( $_POST['extend_days'] ?? 365 );
				if ( $lid > 0 && $days > 0 ) {
					$this->licenses->extend_expiration( $lid, $days );
				}
				wp_safe_redirect(
					add_query_arg(
						array(
							'page'       => 'kmbk-license-engine-licenses',
							'action'     => 'edit',
							'license_id' => $lid,
							'kmbkle_msg' => 'extended',
						),
						admin_url( 'admin.php' )
					)
				);
				exit;
			}
		}

		// Bulk actions on licenses table.
		if ( ! empty( $_POST['kmbkle_bulk_nonce'] ) && ! empty( $_POST['bulk_action'] ) ) {
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kmbkle_bulk_nonce'] ) ), 'kmbkle_bulk_licenses' ) ) {
				$bulk_action = sanitize_key( (string) wp_unslash( $_POST['bulk_action'] ) );
				$raw_ids     = isset( $_POST['license_ids'] ) && is_array( $_POST['license_ids'] )
					? array_map( 'absint', wp_unslash( $_POST['license_ids'] ) )
					: array();
				$ids         = array_values( array_filter( $raw_ids ) );

				foreach ( $ids as $lid ) {
					if ( in_array( $bulk_action, array( 'active', 'suspended', 'revoked' ), true ) ) {
						$this->licenses->set_status( $lid, $bulk_action );
					} elseif ( 'extend_365' === $bulk_action ) {
						$this->licenses->extend_expiration( $lid, 365 );
					} elseif ( 'resend' === $bulk_action ) {
						$lic = $this->licenses->find( $lid );
						if ( $lic ) {
							$this->mailer->send_license_email( $lic );
						}
					} elseif ( 'delete' === $bulk_action ) {
						$this->licenses->delete( $lid );
					}
				}

				wp_safe_redirect( add_query_arg( array( 'page' => 'kmbk-license-engine-licenses', 'kmbkle_msg' => 'bulk_done' ), admin_url( 'admin.php' ) ) );
				exit;
			}
		}

		// Quick row actions (activate / suspend / revoke / resend / delete / deactivate_site).
		if (
			isset( $_GET['page'], $_GET['kmbkle_action'], $_GET['license_id'], $_GET['_wpnonce'] )
			&& 'kmbk-license-engine-licenses' === sanitize_key( (string) wp_unslash( $_GET['page'] ) )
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
				$redirect = array( 'page' => 'kmbk-license-engine-licenses', 'kmbkle_msg' => 'updated' );
				if ( ! empty( $_GET['return_edit'] ) ) {
					$redirect['action']     = 'edit';
					$redirect['license_id'] = $lid;
				}
				wp_safe_redirect( add_query_arg( $redirect, admin_url( 'admin.php' ) ) );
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
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = sanitize_key( (string) wp_unslash( $_GET['action'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$edit_id = absint( $_GET['license_id'] ?? 0 );

		if ( 'edit' === $action && $edit_id > 0 ) {
			$license = $this->licenses->find( $edit_id );
			if ( $license ) {
				$this->render_edit_form( $license );
				return;
			}
		}

		$products   = $this->products->all();
		$prod_by_id = array();
		foreach ( $products as $p ) {
			$prod_by_id[ $p->id ] = $p;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = sanitize_text_field( (string) wp_unslash( $_GET['s'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$filter_product = absint( $_GET['product_id'] ?? 0 );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$filter_status = sanitize_key( (string) wp_unslash( $_GET['status'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$filter_type = sanitize_key( (string) wp_unslash( $_GET['filter'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged = max( 1, absint( $_GET['paged'] ?? 1 ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$msg = sanitize_key( (string) wp_unslash( $_GET['kmbkle_msg'] ?? '' ) );

		$per_page = 30;
		$query    = $this->licenses->query_with_total(
			array(
				'search'     => $search,
				'product_id' => $filter_product,
				'status'     => $filter_status,
				'filter'     => $filter_type,
				'limit'      => $per_page,
				'offset'     => ( $paged - 1 ) * $per_page,
			)
		);
		$licenses    = $query['items'];
		$total_items = $query['total'];
		$total_pages = max( 1, (int) ceil( $total_items / $per_page ) );
		?>
		<div class="wrap kmbkle-admin-wrap">
			<?php AdminMenu::render_header( __( 'License Keys', 'kmbk-license-engine' ), __( 'Generate, edit, filter, bulk-manage keys, and inspect production vs. staging activations.', 'kmbk-license-engine' ) ); ?>

			<?php if ( 'created' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'License key(s) generated.', 'kmbk-license-engine' ); ?></p></div>
			<?php elseif ( 'updated' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'License updated.', 'kmbk-license-engine' ); ?></p></div>
			<?php elseif ( 'bulk_done' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Bulk action applied to selected licenses.', 'kmbk-license-engine' ); ?></p></div>
			<?php elseif ( 'imported' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'CSV license keys imported.', 'kmbk-license-engine' ); ?></p></div>
			<?php elseif ( 'error' === $msg ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Could not complete license action. Please check your inputs and try again.', 'kmbk-license-engine' ); ?></p></div>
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
						<?php do_action( 'kmbk_license_engine_licenses_generate_fields' ); ?>
						<label><input type="checkbox" name="send_email" value="1" checked /> <?php esc_html_e( 'Email key', 'kmbk-license-engine' ); ?></label>
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Generate', 'kmbk-license-engine' ); ?></button>
					</form>
				<?php endif; ?>
			</div>

			<?php
			/**
			 * Allow Pro add-on to render CSV Import panel or extra sections above the table.
			 */
			do_action( 'kmbk_license_engine_licenses_before_table', $products );
			?>

			<div class="kmbkle-toolbar">
				<form method="get" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
					<input type="hidden" name="page" value="kmbk-license-engine-licenses" />
					<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search key, email, order, sub...', 'kmbk-license-engine' ); ?>" style="width:230px;" />
					<select name="product_id">
						<option value="0"><?php esc_html_e( 'All Products', 'kmbk-license-engine' ); ?></option>
						<?php foreach ( $products as $p ) : ?>
							<option value="<?php echo esc_attr( (string) $p->id ); ?>" <?php selected( $filter_product, $p->id ); ?>><?php echo esc_html( $p->name ); ?></option>
						<?php endforeach; ?>
					</select>
					<select name="status">
						<option value=""><?php esc_html_e( 'All Statuses', 'kmbk-license-engine' ); ?></option>
						<option value="active" <?php selected( $filter_status, 'active' ); ?>><?php esc_html_e( 'Active', 'kmbk-license-engine' ); ?></option>
						<option value="expired" <?php selected( $filter_status, 'expired' ); ?>><?php esc_html_e( 'Expired', 'kmbk-license-engine' ); ?></option>
						<option value="suspended" <?php selected( $filter_status, 'suspended' ); ?>><?php esc_html_e( 'Suspended', 'kmbk-license-engine' ); ?></option>
						<option value="revoked" <?php selected( $filter_status, 'revoked' ); ?>><?php esc_html_e( 'Revoked', 'kmbk-license-engine' ); ?></option>
					</select>
					<select name="filter">
						<option value=""><?php esc_html_e( 'All Types', 'kmbk-license-engine' ); ?></option>
						<option value="expiring_30d" <?php selected( $filter_type, 'expiring_30d' ); ?>><?php esc_html_e( 'Expiring in 30 Days', 'kmbk-license-engine' ); ?></option>
						<option value="trial" <?php selected( $filter_type, 'trial' ); ?>><?php esc_html_e( 'Trials Only', 'kmbk-license-engine' ); ?></option>
						<option value="lifetime" <?php selected( $filter_type, 'lifetime' ); ?>><?php esc_html_e( 'Lifetime Only', 'kmbk-license-engine' ); ?></option>
					</select>
					<button type="submit" class="button"><?php esc_html_e( 'Filter', 'kmbk-license-engine' ); ?></button>
				</form>
				<div style="display:flex;gap:8px;align-items:center;">
					<?php do_action( 'kmbk_license_engine_licenses_toolbar_extra', $search ); ?>
				</div>
			</div>

			<form method="post">
				<?php wp_nonce_field( 'kmbkle_bulk_licenses', 'kmbkle_bulk_nonce' ); ?>
				<div class="kmbkle-toolbar" style="margin-bottom:8px;">
					<div style="display:flex;gap:6px;align-items:center;">
						<select name="bulk_action">
							<option value=""><?php esc_html_e( 'Bulk Actions', 'kmbk-license-engine' ); ?></option>
							<option value="active"><?php esc_html_e( 'Set Active', 'kmbk-license-engine' ); ?></option>
							<option value="suspended"><?php esc_html_e( 'Suspend', 'kmbk-license-engine' ); ?></option>
							<option value="revoked"><?php esc_html_e( 'Revoke', 'kmbk-license-engine' ); ?></option>
							<option value="extend_365"><?php esc_html_e( 'Extend +1 Year', 'kmbk-license-engine' ); ?></option>
							<option value="resend"><?php esc_html_e( 'Resend Email', 'kmbk-license-engine' ); ?></option>
							<option value="delete"><?php esc_html_e( 'Delete', 'kmbk-license-engine' ); ?></option>
						</select>
						<button type="submit" class="button"><?php esc_html_e( 'Apply', 'kmbk-license-engine' ); ?></button>
					</div>
					<span style="color:#646970;font-size:13px;">
						<?php
						printf(
							/* translators: %d: total license count */
							esc_html__( '%d license(s) matched', 'kmbk-license-engine' ),
							(int) $total_items
						);
						?>
					</span>
				</div>

				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<td class="manage-column column-cb check-column"><input type="checkbox" onclick="document.querySelectorAll('.kmbkle-lic-cb').forEach(function(c){c.checked=this.checked;},this);" /></td>
							<th style="width:23%;"><?php esc_html_e( 'License Key', 'kmbk-license-engine' ); ?></th>
							<th><?php esc_html_e( 'Product / Tier', 'kmbk-license-engine' ); ?></th>
							<th><?php esc_html_e( 'Customer', 'kmbk-license-engine' ); ?></th>
							<th><?php esc_html_e( 'Active Sites', 'kmbk-license-engine' ); ?></th>
							<th><?php esc_html_e( 'Status / Expires', 'kmbk-license-engine' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'kmbk-license-engine' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $licenses ) ) : ?>
							<tr><td colspan="7"><?php esc_html_e( 'No license keys found.', 'kmbk-license-engine' ); ?></td></tr>
						<?php else : ?>
							<?php foreach ( $licenses as $lic ) : ?>
								<?php
								$prod       = $prod_by_id[ $lic->product_id ] ?? null;
								$sites      = $this->activations->get_active_for_license( $lic->id );
								$prod_count = $this->activations->count_active_for_license( $lic->id, true );
								?>
								<tr>
									<th scope="row" class="check-column"><input type="checkbox" class="kmbkle-lic-cb" name="license_ids[]" value="<?php echo esc_attr( (string) $lic->id ); ?>" /></th>
									<td>
										<code class="kmbkle-copy-key" title="<?php esc_attr_e( 'Click to copy', 'kmbk-license-engine' ); ?>"><?php echo esc_html( $lic->license_key ); ?></code><br />
										<small style="color:#6b7280;">
											<?php echo esc_html( strtoupper( (string) $lic->source ) . ( $lic->order_ref ? ' • ' . $lic->order_ref : '' ) ); ?>
											<?php if ( '' !== $lic->subscription_ref ) : ?>
												• <?php echo esc_html( 'Sub: ' . $lic->subscription_ref ); ?>
											<?php endif; ?>
										</small>
									</td>
									<td>
										<strong><?php echo esc_html( $prod ? $prod->name : '#' . $lic->product_id ); ?></strong><br />
										<span class="kmbkle-pill-dark"><?php echo esc_html( strtoupper( (string) $lic->tier ) ); ?></span>
										<?php if ( ! empty( $lic->is_trial ) ) : ?>
											<span class="kmbkle-badge kmbkle-badge--warn">TRIAL</span>
										<?php endif; ?>
										<?php if ( ! empty( $lic->beta_opt_in ) ) : ?>
											<span class="kmbkle-badge">BETA</span>
										<?php endif; ?>
									</td>
									<td>
										<?php echo esc_html( $lic->customer_name ?: '—' ); ?><br />
										<small><?php echo esc_html( $lic->customer_email ?: '' ); ?></small>
									</td>
									<td>
										<strong><?php echo esc_html( $prod_count . ' / ' . ( $lic->max_sites > 0 ? $lic->max_sites : '∞' ) ); ?></strong>
										<?php foreach ( $sites as $site ) : ?>
											<div style="font-size:11px;margin-top:3px;">
												<?php echo esc_html( $site->domain . ( ! empty( $site->site_path ) ? $site->site_path : '' ) ); ?>
												<?php if ( ! empty( $site->is_staging ) ) : ?>
													<span class="kmbkle-badge" style="font-size:9px;padding:1px 5px;">Staging</span>
												<?php endif; ?>
												<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=kmbk-license-engine-licenses&kmbkle_action=deactivate_site&license_id=' . $lic->id . '&activation_id=' . $site->id ), 'kmbkle_lic_deactivate_site_' . $lic->id ) ); ?>" style="color:#b91c1c;">[×]</a>
											</div>
										<?php endforeach; ?>
									</td>
									<td>
										<span class="kmbkle-status kmbkle-status--<?php echo esc_attr( sanitize_html_class( (string) $lic->status ) ); ?>"><?php echo esc_html( ucfirst( (string) $lic->status ) ); ?></span><br />
										<small><?php echo ! empty( $lic->expires_at ) ? esc_html( wp_date( get_option( 'date_format' ), strtotime( (string) $lic->expires_at ) ) ) : esc_html__( 'Lifetime', 'kmbk-license-engine' ); ?></small>
									</td>
									<td>
										<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-licenses&action=edit&license_id=' . $lic->id ) ); ?>"><?php esc_html_e( 'Edit', 'kmbk-license-engine' ); ?></a> |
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
			</form>

			<?php if ( $total_pages > 1 ) : ?>
				<div class="kmbkle-pagination">
					<?php
					echo wp_kses_post(
						(string) paginate_links(
							array(
								'base'      => add_query_arg( 'paged', '%#%' ),
								'format'    => '',
								'current'   => $paged,
								'total'     => $total_pages,
								'prev_text' => '&laquo;',
								'next_text' => '&raquo;',
							)
						)
					);
					?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the full Edit License screen with site activations, quick renewal buttons, and notes.
	 */
	private function render_edit_form( object $lic ): void {
		$product = $this->products->find( $lic->product_id );
		$sites   = $this->activations->get_active_for_license( $lic->id );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$msg     = sanitize_key( (string) wp_unslash( $_GET['kmbkle_msg'] ?? '' ) );
		$exp_val = ! empty( $lic->expires_at ) && '0000-00-00 00:00:00' !== $lic->expires_at
			? gmdate( 'Y-m-d\TH:i', strtotime( (string) $lic->expires_at ) )
			: '';
		?>
		<div class="wrap kmbkle-admin-wrap">
			<?php AdminMenu::render_header( __( 'Edit License Key', 'kmbk-license-engine' ), $lic->license_key ); ?>
			<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-licenses' ) ); ?>">&larr; <?php esc_html_e( 'Back to Licenses', 'kmbk-license-engine' ); ?></a></p>

			<?php if ( 'updated' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'License saved.', 'kmbk-license-engine' ); ?></p></div>
			<?php elseif ( 'extended' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'License expiration extended and reactivated.', 'kmbk-license-engine' ); ?></p></div>
			<?php endif; ?>

			<div class="kmbkle-grid-2">
				<div class="kmbkle-panel">
					<h2><?php esc_html_e( 'License Details', 'kmbk-license-engine' ); ?></h2>
					<form method="post">
						<?php wp_nonce_field( 'kmbkle_edit_license', 'kmbkle_edit_license_nonce' ); ?>
						<input type="hidden" name="license_id" value="<?php echo esc_attr( (string) $lic->id ); ?>" />

						<table class="form-table">
							<tr>
								<th><?php esc_html_e( 'Key & Product', 'kmbk-license-engine' ); ?></th>
								<td>
									<code class="kmbkle-copy-key" style="font-size:14px;"><?php echo esc_html( $lic->license_key ); ?></code><br />
									<span class="description"><?php echo esc_html( $product ? $product->name . ' (' . $product->slug . ')' : '#' . $lic->product_id ); ?></span>
								</td>
							</tr>
							<tr>
								<th><label for="kmbkle_ed_status"><?php esc_html_e( 'Status & Tier', 'kmbk-license-engine' ); ?></label></th>
								<td>
									<select id="kmbkle_ed_status" name="status">
										<option value="active" <?php selected( $lic->status, 'active' ); ?>><?php esc_html_e( 'Active', 'kmbk-license-engine' ); ?></option>
										<option value="suspended" <?php selected( $lic->status, 'suspended' ); ?>><?php esc_html_e( 'Suspended', 'kmbk-license-engine' ); ?></option>
										<option value="expired" <?php selected( $lic->status, 'expired' ); ?>><?php esc_html_e( 'Expired', 'kmbk-license-engine' ); ?></option>
										<option value="revoked" <?php selected( $lic->status, 'revoked' ); ?>><?php esc_html_e( 'Revoked', 'kmbk-license-engine' ); ?></option>
									</select>
									<input type="text" name="tier" value="<?php echo esc_attr( (string) $lic->tier ); ?>" style="width:120px;margin-left:8px;" />
								</td>
							</tr>
							<tr>
								<th><label for="kmbkle_ed_sites"><?php esc_html_e( 'Max Production Sites', 'kmbk-license-engine' ); ?></label></th>
								<td>
									<input type="number" id="kmbkle_ed_sites" name="max_sites" min="0" value="<?php echo esc_attr( (string) $lic->max_sites ); ?>" style="width:90px;" />
									<span class="description"><?php esc_html_e( '(0 = unlimited; staging/local domains are exempt)', 'kmbk-license-engine' ); ?></span>
								</td>
							</tr>
							<tr>
								<th><label for="kmbkle_ed_exp"><?php esc_html_e( 'Expires At (UTC)', 'kmbk-license-engine' ); ?></label></th>
								<td>
									<input type="datetime-local" id="kmbkle_ed_exp" name="expires_at" value="<?php echo esc_attr( $exp_val ); ?>" />
									<p class="description"><?php esc_html_e( 'Leave blank for Lifetime.', 'kmbk-license-engine' ); ?></p>
								</td>
							</tr>
							<tr>
								<th><label for="kmbkle_ed_cname"><?php esc_html_e( 'Customer', 'kmbk-license-engine' ); ?></label></th>
								<td>
									<input type="text" id="kmbkle_ed_cname" name="customer_name" value="<?php echo esc_attr( (string) $lic->customer_name ); ?>" placeholder="Name" style="width:48%;" />
									<input type="email" name="customer_email" value="<?php echo esc_attr( (string) $lic->customer_email ); ?>" placeholder="Email" style="width:48%;" />
								</td>
							</tr>
							<tr>
								<th><label for="kmbkle_ed_ent"><?php esc_html_e( 'Entitlements', 'kmbk-license-engine' ); ?></label></th>
								<td><input type="text" id="kmbkle_ed_ent" name="entitlements" class="large-text" value="<?php echo esc_attr( implode( ', ', $lic->entitlements ) ); ?>" /></td>
							</tr>
							<tr>
								<th><label for="kmbkle_ed_ap"><?php esc_html_e( 'Extra Covered Slugs', 'kmbk-license-engine' ); ?></label></th>
								<td>
									<input type="text" id="kmbkle_ed_ap" name="allowed_products" class="large-text" value="<?php echo esc_attr( implode( ', ', $lic->allowed_products ) ); ?>" placeholder="Optional bundle overrides or *" />
								</td>
							</tr>
							<tr>
								<th><?php esc_html_e( 'Order & Subscription Ref', 'kmbk-license-engine' ); ?></th>
								<td>
									<input type="text" name="order_ref" value="<?php echo esc_attr( (string) $lic->order_ref ); ?>" placeholder="Order Ref" style="width:48%;" />
									<input type="text" name="subscription_ref" value="<?php echo esc_attr( (string) $lic->subscription_ref ); ?>" placeholder="Subscription Ref (sub_...)" style="width:48%;" />
								</td>
							</tr>
							<tr>
								<th><?php esc_html_e( 'Flags', 'kmbk-license-engine' ); ?></th>
								<td>
									<label style="margin-right:16px;"><input type="checkbox" name="beta_opt_in" value="1" <?php checked( ! empty( $lic->beta_opt_in ) ); ?> /> <?php esc_html_e( 'Beta Releases Opt-In', 'kmbk-license-engine' ); ?></label>
									<label><input type="checkbox" name="is_trial" value="1" <?php checked( ! empty( $lic->is_trial ) ); ?> /> <?php esc_html_e( 'Trial License', 'kmbk-license-engine' ); ?></label>
								</td>
							</tr>
							<tr>
								<th><label for="kmbkle_ed_notes"><?php esc_html_e( 'Internal Admin Notes', 'kmbk-license-engine' ); ?></label></th>
								<td><textarea id="kmbkle_ed_notes" name="notes" rows="3" class="large-text"><?php echo esc_textarea( (string) $lic->notes ); ?></textarea></td>
							</tr>
						</table>

						<?php submit_button( __( 'Save License Changes', 'kmbk-license-engine' ) ); ?>
					</form>
				</div>

				<div>
					<div class="kmbkle-panel" style="margin-bottom:20px;">
						<h2><?php esc_html_e( 'Quick Renew / Extend', 'kmbk-license-engine' ); ?></h2>
						<p class="description"><?php esc_html_e( 'Extend expiration and reset status to Active + clear expiry reminder flags.', 'kmbk-license-engine' ); ?></p>
						<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px;">
							<?php foreach ( array( 30 => '+30 Days', 90 => '+90 Days', 365 => '+1 Year' ) as $days => $label ) : ?>
								<form method="post" style="display:inline;">
									<?php wp_nonce_field( 'kmbkle_quick_extend', 'kmbkle_quick_extend_nonce' ); ?>
									<input type="hidden" name="license_id" value="<?php echo esc_attr( (string) $lic->id ); ?>" />
									<input type="hidden" name="extend_days" value="<?php echo esc_attr( (string) $days ); ?>" />
									<button type="submit" class="button button-secondary"><?php echo esc_html( $label ); ?></button>
								</form>
							<?php endforeach; ?>
						</div>
					</div>

					<div class="kmbkle-panel">
						<h2><?php esc_html_e( 'Active Installations', 'kmbk-license-engine' ); ?></h2>
						<?php if ( empty( $sites ) ) : ?>
							<p class="description"><?php esc_html_e( 'No active domains for this license yet.', 'kmbk-license-engine' ); ?></p>
						<?php else : ?>
							<table class="widefat striped">
								<thead>
									<tr>
										<th><?php esc_html_e( 'Domain', 'kmbk-license-engine' ); ?></th>
										<th><?php esc_html_e( 'Versions', 'kmbk-license-engine' ); ?></th>
										<th><?php esc_html_e( 'Last Check', 'kmbk-license-engine' ); ?></th>
										<th></th>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( $sites as $site ) : ?>
										<tr>
											<td>
												<strong><?php echo esc_html( $site->domain . ( ! empty( $site->site_path ) ? $site->site_path : '' ) ); ?></strong>
												<?php if ( ! empty( $site->is_staging ) ) : ?>
													<span class="kmbkle-badge">Staging</span>
												<?php endif; ?>
												<?php if ( ! empty( $site->is_multisite ) ) : ?>
													<span class="kmbkle-badge">Multisite</span>
												<?php endif; ?>
												<br /><small style="color:#64748b;">ID: <code><?php echo esc_html( substr( (string) $site->instance_id, 0, 12 ) ); ?></code></small>
											</td>
											<td>
												<small>
													App: <?php echo esc_html( $site->software_version ?: '—' ); ?><br />
													WP: <?php echo esc_html( $site->wp_version ?: '—' ); ?> / PHP: <?php echo esc_html( $site->php_version ?: '—' ); ?>
												</small>
											</td>
											<td><small><?php echo esc_html( (string) $site->last_check_at ); ?></small></td>
											<td>
												<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=kmbk-license-engine-licenses&kmbkle_action=deactivate_site&return_edit=1&license_id=' . $lic->id . '&activation_id=' . $site->id ), 'kmbkle_lic_deactivate_site_' . $lic->id ) ); ?>" style="color:#b91c1c;"><?php esc_html_e( 'Deactivate', 'kmbk-license-engine' ); ?></a>
											</td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
						<?php endif; ?>
					</div>
				</div>
			</div>
		</div>
		<?php
	}
}
