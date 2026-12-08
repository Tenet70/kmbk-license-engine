<?php
/**
 * KeyForge WP Admin Menu, Assets & Branded Banner.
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
		if ( false === strpos( $hook_suffix, 'keyforge' ) ) {
			return;
		}
		wp_enqueue_style( 'keyforge-admin', KEYFORGE_URL . 'assets/css/admin.css', array(), KEYFORGE_VERSION );
		wp_enqueue_script( 'keyforge-admin', KEYFORGE_URL . 'assets/js/admin.js', array(), KEYFORGE_VERSION, true );
	}

	public function register_menus(): void {
		add_menu_page(
			__( 'KeyForge Licensing', 'keyforge' ),
			__( 'KeyForge', 'keyforge' ),
			'manage_options',
			'keyforge',
			array( $this->dashboard, 'render' ),
			'dashicons-admin-network',
			59
		);

		add_submenu_page( 'keyforge', __( 'Dashboard', 'keyforge' ), __( 'Dashboard', 'keyforge' ), 'manage_options', 'keyforge', array( $this->dashboard, 'render' ) );
		add_submenu_page( 'keyforge', __( 'Products', 'keyforge' ), __( 'Products', 'keyforge' ), 'manage_options', 'keyforge-products', array( $this->products_page, 'render' ) );
		add_submenu_page( 'keyforge', __( 'License Keys', 'keyforge' ), __( 'Licenses', 'keyforge' ), 'manage_options', 'keyforge-licenses', array( $this->licenses_page, 'render' ) );

		/**
		 * Allow KeyForge Pro and extensions to register additional submenus (e.g., API Logs).
		 */
		do_action( 'keyforge_register_submenus', $this );

		add_submenu_page( 'keyforge', __( 'Settings', 'keyforge' ), __( 'Settings', 'keyforge' ), 'manage_options', 'keyforge-settings', array( $this->settings_page, 'render' ) );
	}

	/**
	 * Render sleek KeyForge header banner across plugin admin pages.
	 */
	public static function render_header( string $title, string $subtitle = '' ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current = sanitize_key( (string) wp_unslash( $_GET['page'] ?? 'keyforge' ) );
		$nav     = array(
			'keyforge'          => __( 'Dashboard', 'keyforge' ),
			'keyforge-products' => __( 'Products', 'keyforge' ),
			'keyforge-licenses' => __( 'Licenses', 'keyforge' ),
		);

		/**
		 * Allow Pro add-on to inject top navigation links before Settings.
		 *
		 * @param array<string, string> $nav Map of page slug => label.
		 */
		$nav = (array) apply_filters( 'keyforge_admin_nav_items', $nav );

		$nav['keyforge-settings'] = __( 'Settings', 'keyforge' );
		?>
		<div class="kf-banner">
			<div>
				<div class="kf-eyebrow">
					KEYFORGE
					<span class="kf-pill">v<?php echo esc_html( KEYFORGE_VERSION ); ?></span>
					<?php if ( keyforge()->is_pro() ) : ?>
						<span class="kf-pro-pill">PRO</span>
					<?php endif; ?>
				</div>
				<h1><?php echo esc_html( $title ); ?></h1>
				<?php if ( '' !== $subtitle ) : ?>
					<p class="kf-subtitle"><?php echo esc_html( $subtitle ); ?></p>
				<?php endif; ?>
			</div>
			<nav class="kf-nav">
				<?php foreach ( $nav as $slug => $label ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $slug ) ); ?>" class="kf-nav-link <?php echo $current === $slug ? 'is-active' : ''; ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>
		</div>
		<?php
	}
}
