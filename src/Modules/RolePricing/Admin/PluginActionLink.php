<?php
/**
 * Settings link on the Plugins screen.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Admin;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\Settings;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\SettingsPage;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Support\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a **Settings** action to the plugin's row on the Plugins screen.
 *
 * It leads to where prices are set up — WooCommerce → Pricing — so nobody has
 * to search for the plugin's options. With the module switched off that page
 * does not exist, so the link leads to WooCommerce → Settings → Pricing, where
 * the module is switched back on. Shown only to users who can open either.
 */
final class PluginActionLink {

	/**
	 * Hook the plugin's row on the Plugins screen.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'plugin_action_links_' . BCCENTRALCONNECTOR_PLUGIN_BASENAME, array( $this, 'add_settings_link' ) );
	}

	/**
	 * Put the Settings link first among the row's actions.
	 *
	 * @param mixed $actions The row's action links.
	 * @return mixed
	 */
	public function add_settings_link( $actions ) {
		if ( ! is_array( $actions ) || ! Capabilities::can_manage_pricing() ) {
			return $actions;
		}

		$link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( self::url() ),
			esc_html__( 'Settings', 'businesscentralconnector' )
		);

		return array_merge( array( 'settings' => $link ), $actions );
	}

	/**
	 * Where the link leads: the Pricing page, or its settings tab while the module is off.
	 *
	 * @return string
	 */
	public static function url(): string {
		if ( Settings::module_enabled() ) {
			return Menu::url();
		}

		return add_query_arg(
			array(
				'page' => 'wc-settings',
				'tab'  => SettingsPage::TAB,
			),
			admin_url( 'admin.php' )
		);
	}
}
