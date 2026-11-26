<?php
/**
 * Plugin Name:       Synfynal Connector for Business Central
 * Plugin URI:        https://www.synfynal.com/resources/help/webstore-plugin
 * Description:       B2B price lists from Microsoft Dynamics 365 Business Central in WooCommerce, plus customer roles, role pricing and translations: the store side of the WooCommerce Connector.
 * Version:           2.0.0
 * Requires at least: 6.7
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * Author:            Synfynal
 * Author URI:        https://synfynal.com
 * Text Domain:       businesscentralconnector
 * Domain Path:       /languages
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * WC requires at least: 7.9
 * WC tested up to:      11.3
 *
 * @package BusinessCentralConnector
 */

defined( 'ABSPATH' ) || exit;

/*
 * NOTE: This main bootstrap file is intentionally written in conservative PHP
 * (no 8.x-only syntax) so the PHP-version guard below can run and show a
 * friendly admin notice even on hosts running an unsupported PHP version.
 * All modern, namespaced code lives under src/ and is only loaded once the
 * version guard has passed.
 */

define( 'BCCENTRALCONNECTOR_VERSION', '2.0.0' );
define( 'BCCENTRALCONNECTOR_PLUGIN_FILE', __FILE__ );
define( 'BCCENTRALCONNECTOR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'BCCENTRALCONNECTOR_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'BCCENTRALCONNECTOR_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'BCCENTRALCONNECTOR_MIN_PHP', '8.1' );
define( 'BCCENTRALCONNECTOR_MIN_WC', '8.0' );

/**
 * Render an admin notice when the host PHP version is too low.
 *
 * @return void
 */
function bccentralconnector_php_version_notice() {
	$message = sprintf(
		/* translators: 1: required PHP version, 2: current PHP version. */
		esc_html__( 'Synfynal Connector for Business Central requires PHP %1$s or higher. You are running PHP %2$s. The plugin has been halted to avoid errors.', 'businesscentralconnector' ),
		esc_html( BCCENTRALCONNECTOR_MIN_PHP ),
		esc_html( PHP_VERSION )
	);

	printf( '<div class="notice notice-error"><p>%s</p></div>', wp_kses_post( $message ) );
}

/**
 * Render an admin notice when the Composer autoloader is missing.
 *
 * @return void
 */
function bccentralconnector_missing_autoload_notice() {
	$message = esc_html__( 'Synfynal Connector for Business Central is missing its autoloader. Run "composer install" in the plugin directory, or install the packaged release build.', 'businesscentralconnector' );

	printf( '<div class="notice notice-error"><p>%s</p></div>', wp_kses_post( $message ) );
}

/**
 * Render an admin notice when WooCommerce is missing or inactive.
 *
 * @return void
 */
function bccentralconnector_missing_wc_notice() {
	$message = esc_html__( 'Synfynal Connector for Business Central requires WooCommerce to be installed and active.', 'businesscentralconnector' );

	printf( '<div class="notice notice-error"><p>%s</p></div>', wp_kses_post( $message ) );
}

// Guard: unsupported PHP version. Bail with a notice instead of fataling.
if ( version_compare( PHP_VERSION, BCCENTRALCONNECTOR_MIN_PHP, '<' ) ) {
	add_action( 'admin_notices', 'bccentralconnector_php_version_notice' );
	return;
}

// Composer autoloader.
$bccentralconnector_autoloader = BCCENTRALCONNECTOR_PLUGIN_DIR . 'vendor/autoload.php';
if ( is_readable( $bccentralconnector_autoloader ) ) {
	require_once $bccentralconnector_autoloader;
} else {
	add_action( 'admin_notices', 'bccentralconnector_missing_autoload_notice' );
	return;
}

// Activation / deactivation lifecycle.
register_activation_hook( __FILE__, array( '\\Synfynal\\BusinessCentralConnector\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\\Synfynal\\BusinessCentralConnector\\Plugin', 'deactivate' ) );

// Modules are not booted during the activation request, so the connector's
// activation step is registered here directly.
register_activation_hook( __FILE__, array( '\\Synfynal\\BusinessCentralConnector\\Modules\\Connector\\ConnectorModule', 'activate' ) );

/**
 * Declare WooCommerce feature compatibility (HPOS + Cart/Checkout Blocks).
 *
 * Hooked on `before_woocommerce_init` per WooCommerce guidance so the
 * declarations are registered before WooCommerce evaluates feature support.
 *
 * @return void
 */
function bccentralconnector_declare_wc_compatibility() {
	if ( ! class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
		return;
	}

	\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', BCCENTRALCONNECTOR_PLUGIN_FILE, true );
	\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', BCCENTRALCONNECTOR_PLUGIN_FILE, true );
}
add_action( 'before_woocommerce_init', 'bccentralconnector_declare_wc_compatibility' );

/**
 * Determine whether WooCommerce is active.
 *
 * Any version: the connector features run on all of them, and the price
 * lists check BCCENTRALCONNECTOR_MIN_WC themselves.
 *
 * @return bool
 */
function bccentralconnector_is_woocommerce_active() {
	return class_exists( 'WooCommerce' );
}

/**
 * Boot the plugin container once all plugins are loaded.
 *
 * @return void
 */
function bccentralconnector_bootstrap() {
	if ( ! bccentralconnector_is_woocommerce_active() ) {
		add_action( 'admin_notices', 'bccentralconnector_missing_wc_notice' );
		return;
	}

	\Synfynal\BusinessCentralConnector\Plugin::instance()->boot();
}
add_action( 'plugins_loaded', 'bccentralconnector_bootstrap' );
