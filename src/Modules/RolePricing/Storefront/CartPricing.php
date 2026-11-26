<?php
/**
 * Cart quantity-tier pricing (§6.2 PRC-R-015).
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Storefront;

defined( 'ABSPATH' ) || exit;

/**
 * Applies resolved prices to cart lines at their actual quantity.
 *
 * The catalog getter filters ({@see PriceFilters}) resolve at quantity one, which
 * is right for a shop-loop card or a product page but wrong for a cart line whose
 * quantity may cross a tier minimum. WooCommerce recomputes line prices on every
 * totals run and exposes `woocommerce_before_calculate_totals` for exactly this:
 * here each line is resolved at its own quantity and the price written back, so a
 * qty-10 line picks up the qty-10 tier.
 *
 * The resolution itself is delegated to {@see PriceFilters} so the cart and the
 * catalog share one engine, one per-request cache and one scope guard — the cart
 * adds only the "at this quantity, for this line" wiring.
 */
final class CartPricing {

	/**
	 * The storefront price resolver, shared with the catalog filters.
	 *
	 * @var PriceFilters
	 */
	private PriceFilters $prices;

	/**
	 * Constructor.
	 *
	 * @param PriceFilters $prices The storefront price resolver (shared instance).
	 */
	public function __construct( PriceFilters $prices ) {
		$this->prices = $prices;
	}

	/**
	 * Wire the cart totals hook.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'apply' ), 20 );
	}

	/**
	 * Resolve and set every cart line's price at its quantity.
	 *
	 * @param mixed $cart The cart being calculated.
	 * @return void
	 */
	public function apply( $cart ): void {
		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}

		$this->prices->reset_cart_pricing();

		foreach ( $cart->get_cart() as $cart_item ) {
			if ( isset( $cart_item['data'] ) && $cart_item['data'] instanceof \WC_Product ) {
				$this->prices->price_cart_line( $cart_item['data'], (string) ( $cart_item['quantity'] ?? '1' ) );
			}
		}
	}
}
