<?php
/**
 * Admin CRUD Page for Licensed Software Products & SDK Integration Snippets.
 *
 * @package KMBKLicenseEngine\Admin
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Admin;

use KMBKLicenseEngine\Database\ProductRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ProductsPage {

	private ProductRepository $products;

	public function __construct( ProductRepository $products ) {
		$this->products = $products;
	}

	public function handle_actions(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Delete product.
		if (
			isset( $_GET['page'], $_GET['action'], $_GET['product_id'], $_GET['_wpnonce'] )
			&& 'kmbk-license-engine-products' === $_GET['page']
			&& 'delete' === $_GET['action']
		) {
			$pid = absint( $_GET['product_id'] );
			if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'kmbkle_delete_product_' . $pid ) ) {
				$this->products->delete( $pid );
				wp_safe_redirect( add_query_arg( array( 'page' => 'kmbk-license-engine-products', 'kmbkle_msg' => 'deleted' ), admin_url( 'admin.php' ) ) );
				exit;
			}
		}

		// Save product (core fields + optional Pro fields submitted via hook).
		if ( empty( $_POST['kmbkle_save_product_nonce'] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['kmbkle_save_product_nonce'] ) ), 'kmbkle_save_product' ) ) {
			return;
		}

		$product_id   = absint( $_POST['product_id'] ?? 0 );
		$default_pref = (string) kmbk_license_engine()->get_setting( 'key_prefix', 'KMBK' );

		$data = array(
			'name'                  => sanitize_text_field( (string) wp_unslash( $_POST['name'] ?? '' ) ),
			'slug'                  => sanitize_title( (string) wp_unslash( $_POST['slug'] ?? '' ) ),
			'key_prefix'            => sanitize_text_field( (string) wp_unslash( $_POST['key_prefix'] ?? $default_pref ) ),
			'default_tier'          => sanitize_key( (string) wp_unslash( $_POST['default_tier'] ?? 'pro' ) ),
			'default_max_sites'     => absint( $_POST['default_max_sites'] ?? 1 ),
			'default_validity_days' => absint( $_POST['default_validity_days'] ?? 365 ),
			'entitlements'          => sanitize_text_field( (string) wp_unslash( $_POST['entitlements'] ?? '' ) ),
		);

		// Only update Pro metadata fields if they were submitted (prevents Free saves from wiping Pro values).
		if ( isset( $_POST['latest_version'] ) ) {
			$data['latest_version'] = sanitize_text_field( (string) wp_unslash( $_POST['latest_version'] ) );
		}
		if ( isset( $_POST['requires_wp'] ) ) {
			$data['requires_wp'] = sanitize_text_field( (string) wp_unslash( $_POST['requires_wp'] ) );
		}
		if ( isset( $_POST['tested_wp'] ) ) {
			$data['tested_wp'] = sanitize_text_field( (string) wp_unslash( $_POST['tested_wp'] ) );
		}
		if ( isset( $_POST['requires_php'] ) ) {
			$data['requires_php'] = sanitize_text_field( (string) wp_unslash( $_POST['requires_php'] ) );
		}
		if ( isset( $_POST['changelog'] ) ) {
			$data['changelog'] = wp_kses_post( (string) wp_unslash( $_POST['changelog'] ) );
		}
		if ( isset( $_POST['wc_product_id'] ) ) {
			$data['wc_product_id'] = absint( $_POST['wc_product_id'] );
		}
		if ( isset( $_POST['stripe_price_id'] ) ) {
			$data['stripe_price_id'] = sanitize_text_field( (string) wp_unslash( $_POST['stripe_price_id'] ) );
		}

		if ( $product_id > 0 ) {
			$result = $this->products->update( $product_id, $data );
		} else {
			$result = $this->products->create( $data );
			if ( ! is_wp_error( $result ) ) {
				$product_id = (int) $result;
			}
		}

		if ( ! is_wp_error( $result ) && $product_id > 0 ) {
			/**
			 * Fired after a product is created or updated in WP Admin.
			 * KMBK License Engine Pro hooks here to process uploaded .zip release files.
			 *
			 * @param int                  $product_id Saved product ID.
			 * @param array<string, mixed> $data       Sanitized product payload.
			 */
			do_action( 'kmbk_license_engine_product_saved', $product_id, $data );
		}

		$msg = is_wp_error( $result ) ? 'error' : 'saved';
		wp_safe_redirect( add_query_arg( array( 'page' => 'kmbk-license-engine-products', 'kmbkle_msg' => $msg ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = sanitize_key( (string) wp_unslash( $_GET['action'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$pid = absint( $_GET['product_id'] ?? 0 );

		if ( 'new' === $action || ( 'edit' === $action && $pid > 0 ) ) {
			$this->render_form( $pid > 0 ? $this->products->find( $pid ) : null );
			return;
		}

		$items   = $this->products->all();
		$has_rel = kmbk_license_engine()->has_feature( 'releases' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$msg = sanitize_key( (string) wp_unslash( $_GET['kmbkle_msg'] ?? '' ) );
		?>
		<div class="wrap kmbkle-admin-wrap">
			<?php
			AdminMenu::render_header(
				$has_rel ? __( 'Products & Releases', 'kmbk-license-engine' ) : __( 'Products', 'kmbk-license-engine' ),
				$has_rel
					? __( 'Define your software products, feature flags, and upload protected .zip releases.', 'kmbk-license-engine' )
					: __( 'Define your software products, license key defaults, and feature flags.', 'kmbk-license-engine' )
			);
			?>

			<?php if ( 'saved' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Product saved.', 'kmbk-license-engine' ); ?></p></div>
			<?php elseif ( 'deleted' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Product deleted.', 'kmbk-license-engine' ); ?></p></div>
			<?php endif; ?>

			<p>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products&action=new' ) ); ?>" class="button button-primary">
					+ <?php esc_html_e( 'Add New Product', 'kmbk-license-engine' ); ?>
				</a>
			</p>

			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Product', 'kmbk-license-engine' ); ?></th>
						<th><?php esc_html_e( 'Slug', 'kmbk-license-engine' ); ?></th>
						<?php do_action( 'kmbk_license_engine_products_table_header_extra' ); ?>
						<th><?php esc_html_e( 'Defaults', 'kmbk-license-engine' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'kmbk-license-engine' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $items ) ) : ?>
						<tr><td colspan="<?php echo $has_rel ? '6' : '4'; ?>"><?php esc_html_e( 'No products yet. Add your first plugin, theme, or app!', 'kmbk-license-engine' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $items as $p ) : ?>
							<tr>
								<td><strong><?php echo esc_html( $p->name ); ?></strong></td>
								<td><code><?php echo esc_html( $p->slug ); ?></code></td>
								<?php do_action( 'kmbk_license_engine_products_table_cell_extra', $p ); ?>
								<td>
									<?php
									echo esc_html(
										strtoupper( $p->default_tier ) . ' • '
										. ( $p->default_max_sites > 0 ? $p->default_max_sites . ' site(s)' : 'Unlimited' ) . ' • '
										. ( $p->default_validity_days > 0 ? $p->default_validity_days . 'd' : 'Lifetime' )
									);
									?>
								</td>
								<td>
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products&action=edit&product_id=' . $p->id ) ); ?>"><?php echo $has_rel ? esc_html__( 'Edit / Release', 'kmbk-license-engine' ) : esc_html__( 'Edit', 'kmbk-license-engine' ); ?></a> |
									<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=kmbk-license-engine-products&action=delete&product_id=' . $p->id ), 'kmbkle_delete_product_' . $p->id ) ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Delete this product?', 'kmbk-license-engine' ) ); ?>');" style="color:#b91c1c;"><?php esc_html_e( 'Delete', 'kmbk-license-engine' ); ?></a>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	private function render_form( ?object $p ): void {
		$default_prefix = strtoupper( (string) kmbk_license_engine()->get_setting( 'key_prefix', 'KMBK' ) ) ?: 'KMBK';
		?>
		<div class="wrap kmbkle-admin-wrap">
			<?php AdminMenu::render_header( $p ? __( 'Edit Product', 'kmbk-license-engine' ) : __( 'Add New Product', 'kmbk-license-engine' ) ); ?>
			<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=kmbk-license-engine-products' ) ); ?>">&larr; <?php esc_html_e( 'Back to Products', 'kmbk-license-engine' ); ?></a></p>

			<form method="post" enctype="multipart/form-data" class="kmbkle-panel">
				<?php wp_nonce_field( 'kmbkle_save_product', 'kmbkle_save_product_nonce' ); ?>
				<input type="hidden" name="product_id" value="<?php echo esc_attr( (string) ( $p ? $p->id : 0 ) ); ?>" />

				<table class="form-table">
					<tr>
						<th><label for="kmbkle_name"><?php esc_html_e( 'Product Name', 'kmbk-license-engine' ); ?> *</label></th>
						<td><input type="text" id="kmbkle_name" name="name" class="regular-text" value="<?php echo esc_attr( $p ? $p->name : '' ); ?>" placeholder="<?php esc_attr_e( 'My Plugin Pro', 'kmbk-license-engine' ); ?>" required /></td>
					</tr>
					<tr>
						<th><label for="kmbkle_slug"><?php esc_html_e( 'Product Slug', 'kmbk-license-engine' ); ?></label></th>
						<td>
							<input type="text" id="kmbkle_slug" name="slug" class="regular-text" value="<?php echo esc_attr( $p ? $p->slug : '' ); ?>" placeholder="my-plugin-pro" />
							<p class="description"><?php esc_html_e( 'Must match the product slug passed to KMBKLicenseEngineClient.', 'kmbk-license-engine' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="kmbkle_prefix"><?php esc_html_e( 'License Key Prefix', 'kmbk-license-engine' ); ?></label></th>
						<td>
							<input type="text" id="kmbkle_prefix" name="key_prefix" value="<?php echo esc_attr( $p ? $p->key_prefix : $default_prefix ); ?>" style="width:120px;text-transform:uppercase;" maxlength="12" placeholder="KMBK" />
							<span class="description">e.g. <code><?php echo esc_html( $default_prefix ); ?>-XXXX-XXXX-XXXX-XXXX</code></span>
						</td>
					</tr>
					<tr>
						<th><label for="kmbkle_tier"><?php esc_html_e( 'Default License Tier & Limits', 'kmbk-license-engine' ); ?></label></th>
						<td>
							<input type="text" id="kmbkle_tier" name="default_tier" value="<?php echo esc_attr( $p ? $p->default_tier : 'pro' ); ?>" style="width:120px;" placeholder="pro" />
							<label style="margin-left:10px;"><?php esc_html_e( 'Max Sites (0 = unlimited):', 'kmbk-license-engine' ); ?>
								<input type="number" name="default_max_sites" min="0" value="<?php echo esc_attr( (string) ( $p ? $p->default_max_sites : 1 ) ); ?>" style="width:80px;" />
							</label>
							<label style="margin-left:10px;"><?php esc_html_e( 'Validity Days (0 = lifetime):', 'kmbk-license-engine' ); ?>
								<input type="number" name="default_validity_days" min="0" value="<?php echo esc_attr( (string) ( $p ? $p->default_validity_days : 365 ) ); ?>" style="width:90px;" />
							</label>
						</td>
					</tr>
					<tr>
						<th><label for="kmbkle_entitlements"><?php esc_html_e( 'Feature Flags (Entitlements)', 'kmbk-license-engine' ); ?></label></th>
						<td>
							<input type="text" id="kmbkle_entitlements" name="entitlements" class="large-text" value="<?php echo esc_attr( $p ? implode( ', ', $p->entitlements ) : 'pro' ); ?>" placeholder="pro, analytics, webhooks, priority_support" />
							<p class="description"><?php esc_html_e( 'Comma-separated feature keys returned by /verify so your plugin or app can toggle Pro features cleanly.', 'kmbk-license-engine' ); ?></p>
						</td>
					</tr>
					<?php
					/**
					 * Allow KMBK License Engine Pro to render protected .zip Release, Compatibility, Changelog,
					 * and WooCommerce/Stripe checkout mapping fields.
					 *
					 * @param object|null $p Product object when editing, or null for new product.
					 */
					do_action( 'kmbk_license_engine_product_form_fields', $p );
					?>
				</table>

				<?php if ( ! kmbk_license_engine()->is_pro() ) : ?>
					<p class="description" style="margin:8px 0 14px;padding:10px 14px;background:#f8fafc;border-left:3px solid #38bdf8;border-radius:4px;">
						<strong><?php esc_html_e( 'KMBK License Engine Pro:', 'kmbk-license-engine' ); ?></strong>
						<?php esc_html_e( 'Upload protected .zip releases for 1-click WordPress auto-updates and map WooCommerce Product IDs or Stripe Price IDs on each product.', 'kmbk-license-engine' ); ?>
					</p>
				<?php endif; ?>

				<?php submit_button( $p ? __( 'Save Product', 'kmbk-license-engine' ) : __( 'Create Product', 'kmbk-license-engine' ) ); ?>
			</form>

			<?php if ( $p ) : ?>
				<div class="kmbkle-panel" style="margin-top:20px;">
					<h2><?php esc_html_e( 'Drop-In Client SDK Snippet (Paste into Your Plugin)', 'kmbk-license-engine' ); ?></h2>
					<pre class="kmbkle-code-block"><?php echo esc_html( "require_once __DIR__ . '/KMBKLicenseEngineClient.php';\n\n\$license = new KMBKLicenseEngineClient( array(\n\t'server_url'  => '" . esc_url_raw( home_url( '/' ) ) . "',\n\t'product'     => '" . $p->slug . "',\n\t'plugin_file' => __FILE__,\n\t'version'     => '1.0.0',\n) );\n\n// Gate Pro features anywhere in your plugin:\nif ( \$license->is_pro() ) {\n\t// Load Pro modules\n}" ); ?></pre>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}
}
