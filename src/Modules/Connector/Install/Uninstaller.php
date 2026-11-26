<?php
/**
 * Connector uninstall cleanup.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\Connector\Install;

use Synfynal\BusinessCentralConnector\Modules\Connector\Customers\ElexEligibility;
use Synfynal\BusinessCentralConnector\Modules\Connector\Customers\UserRole;

defined( 'ABSPATH' ) || exit;

/**
 * Removes the customer meta the connector features write.
 *
 * Plugin 1.2.0 deleted it on every uninstall and on every deactivation. Now
 * deactivation keeps it, and uninstall removes it only when the store opted in
 * to deleting the plugin's data; {@see \Synfynal\BusinessCentralConnector\Uninstall}
 * makes that call. ELEX's own options belong to ELEX and are left alone.
 */
final class Uninstaller {

	/**
	 * Delete the meta on every user.
	 *
	 * @return void
	 */
	public static function run(): void {
		foreach ( array( UserRole::META_KEY, ElexEligibility::META_KEY ) as $meta_key ) {
			delete_metadata( 'user', 0, $meta_key, '', true );
		}
	}
}
