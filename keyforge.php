<?php
/**
 * Plugin Name:       KeyForge — Self-Hosted License Server
 * Plugin URI:        https://github.com/Tenet70/keyforge
 * Description:       Self-hosted WordPress software licensing server for Free/Pro WordPress plugins, themes, and PHP apps. Free edition supports up to 3 license keys and 3 active license uses with seat-limited domain activation, REST verification API, delivery emails, and a drop-in PHP Client SDK. Upgrade to KeyForge Pro for unlimited licenses, auto-updates, WooCommerce, Stripe/PayPal webhooks, customer portal, bulk keys, and audit logs.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            KeyForge
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       keyforge
 *
 * @package KeyForge
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'KEYFORGE_VERSION', '1.0.0' );
define( 'KEYFORGE_DB_VERSION', '1.0.0' );
define( 'KEYFORGE_FILE', __FILE__ );
define( 'KEYFORGE_PATH', plugin_dir_path( __FILE__ ) );
define( 'KEYFORGE_URL', plugin_dir_url( __FILE__ ) );
define( 'KEYFORGE_BASENAME', plugin_basename( __FILE__ ) );

require_once KEYFORGE_PATH . 'src/Autoloader.php';

\KeyForge\Autoloader::register();

register_activation_hook( __FILE__, array( \KeyForge\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \KeyForge\Activator::class, 'deactivate' ) );

/**
 * Return the singleton KeyForge instance.
 */
function keyforge(): \KeyForge\Plugin {
	return \KeyForge\Plugin::instance();
}

add_action( 'plugins_loaded', static function (): void {
	keyforge()->boot();
} );
