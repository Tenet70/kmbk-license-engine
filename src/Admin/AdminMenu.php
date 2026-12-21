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
		<header class="kmbkle-topbar">
			<div class="kmbkle-topbar-accent" aria-hidden="true"></div>
			<div class="kmbkle-topbar-inner">
				<div class="kmbkle-topbar-brand">
					<span class="kmbkle-brand-mark" aria-hidden="true">
						<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"></path></svg>
					</span>
					<div>
						<div class="kmbkle-title-row">
							<h1><?php echo esc_html( $title ); ?></h1>
							<span class="kmbkle-pill">v<?php echo esc_html( KMBK_LICENSE_ENGINE_VERSION ); ?></span>
							<?php if ( kmbk_license_engine()->is_pro() ) : ?>
								<span class="kmbkle-pro-pill">PRO</span>
							<?php endif; ?>
						</div>
						<?php if ( '' !== $subtitle ) : ?>
							<p class="kmbkle-subtitle"><?php echo esc_html( $subtitle ); ?></p>
						<?php endif; ?>
					</div>
				</div>
				<div class="kmbkle-topbar-right">
					<nav class="kmbkle-nav" aria-label="<?php esc_attr_e( 'KMBK License Engine Navigation', 'kmbk-license-engine' ); ?>">
						<?php foreach ( $nav as $slug => $label ) : ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $slug ) ); ?>" class="kmbkle-nav-link <?php echo $current === $slug ? 'is-active' : ''; ?>">
								<?php echo esc_html( $label ); ?>
							</a>
						<?php endforeach; ?>
					</nav>
					<button type="button" id="kmbkle-theme-toggle" class="kmbkle-theme-toggle" aria-label="<?php esc_attr_e( 'Toggle dark mode', 'kmbk-license-engine' ); ?>" title="<?php esc_attr_e( 'Toggle dark mode', 'kmbk-license-engine' ); ?>">
						<svg class="kmbkle-icon-moon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path></svg>
						<svg class="kmbkle-icon-sun" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="5"></circle><line x1="12" y1="1" x2="12" y2="3"></line><line x1="12" y1="21" x2="12" y2="23"></line><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line><line x1="1" y1="12" x2="3" y2="12"></line><line x1="21" y1="12" x2="23" y2="12"></line><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line></svg>
					</button>
				</div>
			</div>
		</header>
		<script>
		(function(){
			try {
				var wrap = document.querySelector('.kmbkle-admin-wrap');
				if (!wrap) return;
				var saved = localStorage.getItem('kmbkle_theme');
				var theme = (saved === 'dark' || saved === 'light')
					? saved
					: (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
				wrap.setAttribute('data-theme', theme);
			} catch (e) {}
		})();
		</script>
		<?php
	}
}
