<?php
/**
 * Connector module.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\Connector;

use Synfynal\BusinessCentralConnector\Contracts\Module;
use Synfynal\BusinessCentralConnector\Modules\Connector\Admin\AppSourceLink;
use Synfynal\BusinessCentralConnector\Modules\Connector\Customers\ElexEligibility;
use Synfynal\BusinessCentralConnector\Modules\Connector\Customers\UserRole;
use Synfynal\BusinessCentralConnector\Modules\Connector\Products\PolylangSync;
use Synfynal\BusinessCentralConnector\Modules\Connector\Rest\Endpoints;

defined( 'ABSPATH' ) || exit;

/**
 * What the Business Central connector has relied on since plugin 1.x: customer
 * roles, ELEX discount eligibility, the Polylang translation sync and the
 * `wc/v3/bccentralconnector/*` routes, plus the version route.
 *
 * None of it depends on the price lists: the module loads on WooCommerce 7.9 or
 * later, whether price lists are switched on or off.
 */
final class ConnectorModule implements Module {

	/**
	 * Module identifier.
	 *
	 * @var string
	 */
	public const ID = 'connector';

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		( new Endpoints() )->register();
		( new UserRole() )->register();
		( new ElexEligibility() )->register();
		( new PolylangSync() )->register();
		( new AppSourceLink() )->register();
	}

	/**
	 * Activation: give every user without one a `user_role` meta.
	 *
	 * Registered directly as an activation hook: the modules are not booted
	 * during the activation request, so `bccentralconnector_activate` has no
	 * module listening.
	 *
	 * @return void
	 */
	public static function activate(): void {
		UserRole::backfill();
	}
}
