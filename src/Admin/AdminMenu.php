<?php
/**
 * KMBK License Engine WP Admin Menu, Assets & Branded Banner.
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

class AdminMenu {

	private DashboardPage $dashboard;
	private ProductsPage $products_page;
	private LicensesPage $licenses_page;
	private SettingsPage $settings_page;

	public function __construct(
		ProductRepository $products,
		LicenseRepository $licenses,
		ActivationRepository $activations,
		LicenseMailer $mailer
	) {
		$this->dashboard     = new DashboardPage( $products, $licenses, $activations );
		$this->products_page = new ProductsPage( $products );
		$this->licenses_page = new LicensesPage( $products, $licenses, $activations, $mailer );
		$this->settings_page = new SettingsPage();
	}

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menus' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_init', array( $this->products_page, 'handle_actions' ) );
		add_action( 'admin_init', array( $this->licenses_page, 'handle_actions' ) );
		add_action( 'admin_init', array( $this->settings_page, 'handle_actions' ) );
	}

	public function enqueue_assets( string $hook_suffix ): void {
		if ( false === strpos( $hook_suffix, 'kmbk-license-engine' ) ) {
			return;
		}
		wp_enqueue_style( 'kmbk-license-engine-admin', KMBK_LICENSE_ENGINE_URL . 'assets/css/admin.css', array(), KMBK_LICENSE_ENGINE_VERSION );
		wp_enqueue_script( 'kmbk-license-engine-admin', KMBK_LICENSE_ENGINE_URL . 'assets/js/admin.js', array(), KMBK_LICENSE_ENGINE_VERSION, true );
	}

	public function register_menus(): void {
		add_menu_page(
			__( 'KMBK License Engine Licensing', 'kmbk-license-engine' ),
			__( 'KMBK License Engine', 'kmbk-license-engine' ),
			'manage_options',
			'kmbk-license-engine',
			array( $this->dashboard, 'render' ),
			'dashicons-admin-network',
			59
		);

		add_submenu_page( 'kmbk-license-engine', __( 'Dashboard', 'kmbk-license-engine' ), __( 'Dashboard', 'kmbk-license-engine' ), 'manage_options', 'kmbk-license-engine', array( $this->dashboard, 'render' ) );
		add_submenu_page( 'kmbk-license-engine', __( 'Products', 'kmbk-license-engine' ), __( 'Products', 'kmbk-license-engine' ), 'manage_options', 'kmbk-license-engine-products', array( $this->products_page, 'render' ) );
		add_submenu_page( 'kmbk-license-engine', __( 'License Keys', 'kmbk-license-engine' ), __( 'Licenses', 'kmbk-license-engine' ), 'manage_options', 'kmbk-license-engine-licenses', array( $this->licenses_page, 'render' ) );

		/**
		 * Allow KMBK License Engine Pro and extensions to register additional submenus (e.g., API Logs).
		 */
		do_action( 'kmbk_license_engine_register_submenus', $this );

		add_submenu_page( 'kmbk-license-engine', __( 'Settings', 'kmbk-license-engine' ), __( 'Settings', 'kmbk-license-engine' ), 'manage_options', 'kmbk-license-engine-settings', array( $this->settings_page, 'render' ) );
	}

	/**
	 * Render sleek KMBK License Engine header banner across plugin admin pages.
	 */
	public static function render_header( string $title, string $subtitle = '' ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current = sanitize_key( (string) wp_unslash( $_GET['page'] ?? 'kmbk-license-engine' ) );
		$nav     = array(
			'kmbk-license-engine'          => __( 'Dashboard', 'kmbk-license-engine' ),
			'kmbk-license-engine-products' => __( 'Products', 'kmbk-license-engine' ),
			'kmbk-license-engine-licenses' => __( 'Licenses', 'kmbk-license-engine' ),
		);

		/**
		 * Allow Pro add-on to inject top navigation links before Settings.
		 *
		 * @param array<string, string> $nav Map of page slug => label.
		 */
		$nav = (array) apply_filters( 'kmbk_license_engine_admin_nav_items', $nav );

		$nav['kmbk-license-engine-settings'] = __( 'Settings', 'kmbk-license-engine' );
		?>
		<div class="kmbkle-banner">
			<div>
				<div class="kmbkle-eyebrow">
					<?php esc_html_e( 'KMBK License Engine', 'kmbk-license-engine' ); ?>
					<span class="kmbkle-pill">v<?php echo esc_html( KMBK_LICENSE_ENGINE_VERSION ); ?></span>
					<?php if ( kmbk_license_engine()->is_pro() ) : ?>
						<span class="kmbkle-pro-pill">PRO</span>
					<?php endif; ?>
				</div>
				<h1><?php echo esc_html( $title ); ?></h1>
				<?php if ( '' !== $subtitle ) : ?>
					<p class="kmbkle-subtitle"><?php echo esc_html( $subtitle ); ?></p>
				<?php endif; ?>
			</div>
			<nav class="kmbkle-nav">
				<?php foreach ( $nav as $slug => $label ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $slug ) ); ?>" class="kmbkle-nav-link <?php echo $current === $slug ? 'is-active' : ''; ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>
		</div>
		<?php
	}
}
