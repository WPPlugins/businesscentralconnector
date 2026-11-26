<?php
/**
 * What deleting the plugin removes, for one site.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector;

use Synfynal\BusinessCentralConnector\Modules\Connector\Install\Uninstaller as ConnectorUninstaller;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Install\Uninstaller as PricingUninstaller;

defined( 'ABSPATH' ) || exit;

/**
 * The uninstall steps, kept out of uninstall.php so they can be tested.
 *
 * WordPress loads uninstall.php on its own, without booting the plugin, so no
 * module is registered and nothing listens on `bccentralconnector_uninstall`.
 * Modules that own data are therefore called here by name.
 */
final class Uninstall {

	/**
	 * Remove this plugin's data from every site, then the customer meta.
	 *
	 * The customer meta, the connector's and the customer-group memberships,
	 * follows the "Delete data on uninstall" answer, so one opt-in covers all of
	 * the plugin's data. User meta is shared by every site of a network, so on a
	 * network it goes only when every site opted in: one site's opt-in must not
	 * delete what another site's store still uses.
	 *
	 * @return void
	 */
	public static function run_everywhere(): void {
		if ( ! is_multisite() ) {
			$every_site_opted_in = self::run();
		} else {
			$every_site_opted_in = true;

			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				$every_site_opted_in = self::run() && $every_site_opted_in;
				restore_current_blog();
			}
		}

		if ( $every_site_opted_in ) {
			// On a single site, the price lists' Uninstaller::delete_meta() has already deleted
			// the group memberships; keep the two checks complementary.
			if ( is_multisite() ) {
				PricingUninstaller::delete_group_memberships();
			}

			ConnectorUninstaller::run();
		}
	}

	/**
	 * Remove this plugin's data for the current site.
	 *
	 * The plugin's version option always goes. Everything else goes only when
	 * the store turned on "Delete data on uninstall": the price lists'
	 * uninstaller reads that switch and reports whether it deleted.
	 *
	 * @return bool Whether the store opted in and its data was deleted.
	 */
	public static function run(): bool {
		delete_option( 'bccentralconnector_version' );

		$deleted = PricingUninstaller::run();

		/**
		 * Fires during uninstall so modules/add-ons can clean up their own data.
		 *
		 * @since 0.1.0
		 */
		do_action( 'bccentralconnector_uninstall' );

		return $deleted;
	}
}
