<?php
/**
 * Resolution context.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution;

defined( 'ABSPATH' ) || exit;

/**
 * Everything the engine needs to price one line (spec §6.2.5).
 *
 * Plain data with no WordPress calls, like the Data namespace: the caller — the
 * resolve endpoint, the storefront filters — reads the product, the shopper and
 * the date, and hands the engine the result. That is what keeps the whole engine
 * unit-testable without a WordPress bootstrap.
 *
 * The shopper is two group codes, at most one per registry (PRC-R-029), not a
 * list of roles. They are carried separately and never merged: the pricing
 * membership admits price-bearing lists and the line-discount membership
 * discount-bearing ones, and the same code in the two registries names two
 * unrelated groups (PRC-AC-018).
 *
 * Prices are carried as stored strings so nothing is rounded before candidates
 * are compared (implementation plan D-7).
 */
final class ResolutionContext {

	/**
	 * Constructor.
	 *
	 * @param int         $product_id           Parent (or simple) product id.
	 * @param int         $variation_id         Variation id, 0 when not a variation.
	 * @param string      $discount_class       The product's discount-class code, empty when unassigned.
	 * @param int         $customer_id          Shopper's user id, 0 for a guest.
	 * @param string      $pricing_group        Shopper's pricing-group code, empty when none.
	 * @param string      $line_discount_group  Shopper's line-discount-group code, empty when none.
	 * @param string      $quantity             Quantity being priced.
	 * @param string      $date                 Date to evaluate windows against (Y-m-d, store timezone).
	 * @param string|null $regular_price        The asset's WooCommerce regular price.
	 * @param string|null $sale_price           Active native sale price, null when not on sale.
	 */
	public function __construct(
		public readonly int $product_id,
		public readonly int $variation_id = 0,
		public readonly string $discount_class = '',
		public readonly int $customer_id = 0,
		public readonly string $pricing_group = '',
		public readonly string $line_discount_group = '',
		public readonly string $quantity = '1',
		public readonly string $date = '',
		public readonly ?string $regular_price = null,
		public readonly ?string $sale_price = null
	) {}

	/**
	 * Whether the shopper is a guest (PRC-R-002: all-customers rules only).
	 *
	 * A shopper with no user id but with a group membership is not a guest: that
	 * is the preview screen's "preview as group", which has no user behind it and
	 * must still see the group's pricing.
	 *
	 * @return bool
	 */
	public function is_guest(): bool {
		return 0 === $this->customer_id && '' === $this->pricing_group && '' === $this->line_discount_group;
	}
}
