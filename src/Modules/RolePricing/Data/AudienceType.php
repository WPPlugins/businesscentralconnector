<?php
/**
 * Price-list audience kinds.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Who a price list's rules apply to (spec §5.1, PRC-R-002).
 *
 * The two group audiences name a code in one of the two customer-group
 * registries, and the registry decides what the list may define: a pricing
 * group defines prices only, a line-discount group discounts only (PRC-R-029).
 * WordPress roles are not an audience — v0.1's `role` case went with the
 * role-based segmentation D11 retired.
 */
enum AudienceType: string {

	case ALL_CUSTOMERS       = 'all_customers';
	case CUSTOMER            = 'customer';
	case PRICING_GROUP       = 'pricing_group';
	case LINE_DISCOUNT_GROUP = 'line_discount_group';

	/**
	 * The customer-group registry this audience names, or null when it names none.
	 *
	 * @return GroupRegistry|null
	 */
	public function registry(): ?GroupRegistry {
		return match ( $this ) {
			self::PRICING_GROUP       => GroupRegistry::PRICING,
			self::LINE_DISCOUNT_GROUP => GroupRegistry::LINE_DISCOUNT,
			default                   => null,
		};
	}
}
