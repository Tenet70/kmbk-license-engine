<?php
/**
 * Plugin Name:       KMBK License Engine — Self-Hosted License Server
 * Plugin URI:        https://github.com/Tenet70/kmbk-license-engine
 * Description:       Self-hosted software licensing server for WordPress plugins, themes, all-access bundles, and PHP apps with staging exemptions, Ed25519 signing, free trials, expiry reminder emails, WP-CLI, and unified MIT SDKs.
 * Version:           1.1.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            KMBK License Engine
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       kmbk-license-engine
 *
 * @package KMBKLicenseEngine
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'KMBK_LICENSE_ENGINE_VERSION', '1.1.0' );
define( 'KMBK_LICENSE_ENGINE_DB_VERSION', '1.1.0' );
define( 'KMBK_LICENSE_ENGINE_FILE', __FILE__ );
define( 'KMBK_LICENSE_ENGINE_PATH', plugin_dir_path( __FILE__ ) );
define( 'KMBK_LICENSE_ENGINE_URL', plugin_dir_url( __FILE__ ) );
define( 'KMBK_LICENSE_ENGINE_BASENAME', plugin_basename( __FILE__ ) );

require_once KMBK_LICENSE_ENGINE_PATH . 'src/Autoloader.php';

\KMBKLicenseEngine\Autoloader::register();

register_activation_hook( __FILE__, array( \KMBKLicenseEngine\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \KMBKLicenseEngine\Activator::class, 'deactivate' ) );

/**
 * Return the singleton KMBK License Engine instance.
 */
function kmbk_license_engine(): \KMBKLicenseEngine\Plugin {
	return \KMBKLicenseEngine\Plugin::instance();
}

add_action( 'plugins_loaded', static function (): void {
	kmbk_license_engine()->boot();
} );
