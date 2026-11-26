<?php
/**
 * Price-rule target kinds.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Data;

defined( 'ABSPATH' ) || exit;

/**
 * What a price rule prices (spec §5.1, PRC-R-003).
 *
 * The two broad targets — a discount class and every product — are
 * discount-only by construction (PRC-R-022): a product belongs to at most one
 * class, but an absolute class-wide or catalog-wide price would collide
 * unpredictably with product- and customer-level prices.
 */
enum TargetType: string {

	case PRODUCT        = 'product';
	case VARIATION      = 'variation';
	case DISCOUNT_CLASS = 'discount_class';
	case ALL_PRODUCTS   = 'all_products';

	/**
	 * Whether this target may only ever carry a discount (PRC-R-022).
	 *
	 * @return bool
	 */
	public function is_discount_only(): bool {
		return self::DISCOUNT_CLASS === $this || self::ALL_PRODUCTS === $this;
	}
}
