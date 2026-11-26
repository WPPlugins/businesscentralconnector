<?php
/**
 * B2B Pricing capability check.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Support;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\ErrorCodes;

defined( 'ABSPATH' ) || exit;

/**
 * The one permission of PRC-R-017.
 *
 * Every module surface — price lists, rules, discount classes, customer groups
 * and a customer's group memberships — requires the WooCommerce management
 * capability, enforced identically on the admin and machine channels. On the
 * machine channel WooCommerce key authentication has already resolved the
 * current user to the key owner, so checking the current user *is* checking the
 * key owner. Controls a user lacks the capability for are absent, never
 * shown-but-disabled.
 *
 * v0.1 had three tiers: an elevated administrator tier for role mapping and a
 * `promote_users` tier for granting. Both are gone with the mechanism they
 * defended — granting a segment used to grant a WordPress role, a capability
 * container. Customer-group membership grants no role and no capability
 * (PRC-R-029), so there is nothing left to escalate to and the extra tiers
 * would guard nothing.
 */
final class Capabilities {

	/**
	 * The capability that governs every module surface.
	 *
	 * @var string
	 */
	public const MANAGE_PRICING = 'manage_woocommerce';

	/**
	 * Whether a user may manage pricing data.
	 *
	 * @param int|null $user_id User to test; the current user when null.
	 * @return bool
	 */
	public static function can_manage_pricing( ?int $user_id = null ): bool {
		return null === $user_id
			? current_user_can( self::MANAGE_PRICING )
			: user_can( $user_id, self::MANAGE_PRICING );
	}

	/**
	 * Permission callback for every module endpoint.
	 *
	 * @return true|\WP_Error
	 */
	public static function check_manage_pricing() {
		return self::can_manage_pricing() ? true : ErrorCodes::forbidden();
	}
}
