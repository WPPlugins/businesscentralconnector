<?php
/**
 * The plugin row's link to the connector on Microsoft AppSource.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\Connector\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Adds "WooCommerce Connector" to the plugin's action links, pointing at the
 * Business Central app this plugin is the store side of — as 1.2.0 did.
 */
final class AppSourceLink {

	/**
	 * The WooCommerce Connector on Microsoft AppSource.
	 *
	 * @var string
	 */
	public const URL = 'https://marketplace.microsoft.com/en-US/product/PUBID.synfynal%7CAID.woocommerce-connector%7CPAPPID.91445282-543f-41e8-825c-a1186639bb82';

	/**
	 * Wire the action-links filter for this plugin's row.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'plugin_action_links_' . BCCENTRALCONNECTOR_PLUGIN_BASENAME, array( $this, 'add_link' ) );
	}

	/**
	 * Append the link.
	 *
	 * @param mixed $links The row's action links.
	 * @return mixed
	 */
	public function add_link( $links ) {
		if ( ! is_array( $links ) ) {
			return $links;
		}

		$links[] = sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( self::URL ),
			esc_html__( 'WooCommerce Connector', 'businesscentralconnector' )
		);

		return $links;
	}
}
