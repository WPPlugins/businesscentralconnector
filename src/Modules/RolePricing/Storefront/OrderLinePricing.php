<?php
/**
 * Admin add-line pricing at the order context (§6.2 PRC-R-015).
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Storefront;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution\Resolution;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Classes\ClassAssignment;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution\ResolutionContext;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution\Resolver;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest\Bootstrap;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Prices a line added to an existing order in wp-admin at the order's context.
 *
 * When an admin adds a product to an order, WooCommerce seeds the line from the
 * product's stored price — resolution is out of scope in wp-admin (PRC-R-018), so
 * the shopper's rules never touch it. This re-prices that line through the engine
 * using the *order's* customer and creation date, not today's or the admin's, so a
 * back-dated order is priced as it would have been placed.
 *
 * An order with no customer — a guest order, or one whose customer was since
 * deleted — resolves against all-customers rules only (PRC-R-002). The line carries
 * a private, admin-only order note naming the rule that priced it.
 *
 * All order access is through the CRUD API, so it behaves identically under
 * high-performance order storage (see docs/woocommerce-conventions.md).
 */
final class OrderLinePricing {

	/**
	 * The resolution engine, built on first use.
	 *
	 * @var Resolver|null
	 */
	private ?Resolver $resolver;

	/**
	 * Constructor.
	 *
	 * @param Resolver|null $resolver The engine; built lazily from the module's composition root when omitted.
	 */
	public function __construct( ?Resolver $resolver = null ) {
		$this->resolver = $resolver;
	}

	/**
	 * Wire the admin add-line hook.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'woocommerce_ajax_add_order_item_meta', array( $this, 'price_added_line' ), 10, 3 );
	}

	/**
	 * Re-price a freshly added order line at the order's context.
	 *
	 * @param int   $item_id The new order item id (unused; the item object is passed too).
	 * @param mixed $item    The new order item.
	 * @param mixed $order   The order it was added to.
	 * @return void
	 */
	public function price_added_line( $item_id, $item, $order ): void {
		unset( $item_id );

		if ( ! $item instanceof \WC_Order_Item_Product || ! $order instanceof \WC_Order ) {
			return;
		}

		// This path calls the engine directly, so {@see ResolutionScope} never sees
		// it — the master switch has to be honoured here on its own (PRC-R-026).
		if ( ! Settings::module_enabled() ) {
			return;
		}

		$priced_id = $item->get_variation_id() > 0 ? $item->get_variation_id() : $item->get_product_id();
		$product   = wc_get_product( $priced_id );

		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		$resolution = $this->resolver()->resolve( $this->order_context( $order, $item, $product ) );

		// No rule touched this line: leave WooCommerce's stored price (PRC-R-009).
		if ( $resolution->is_pass_through() ) {
			return;
		}

		$decimals = wc_get_price_decimals();
		$unit     = (float) wc_format_decimal( $resolution->displayed_price, $decimals );
		$total    = (string) wc_format_decimal( (string) ( $unit * (float) $item->get_quantity() ), $decimals );

		$item->set_subtotal( $total );
		$item->set_total( $total );
		$item->save();

		$order->add_order_note( $this->note( $resolution, $product ) );
	}

	/**
	 * Build the resolution context from the order, not the current request.
	 *
	 * @param \WC_Order              $order   The order being edited.
	 * @param \WC_Order_Item_Product $item    The added line item.
	 * @param \WC_Product            $product The product being priced.
	 * @return ResolutionContext
	 */
	private function order_context( \WC_Order $order, \WC_Order_Item_Product $item, \WC_Product $product ): ResolutionContext {
		$customer_id = (int) $order->get_customer_id();
		$user        = $customer_id > 0 ? get_userdata( $customer_id ) : false;

		// A since-deleted customer is not a customer: fall back to guest scoping,
		// where only all-customers rules compete (PRC-R-002, AC-026).
		if ( false === $user ) {
			$customer_id = 0;
		}

		$groups = PriceFilters::memberships( $customer_id );

		$is_variation = $product->is_type( 'variation' );
		$product_id   = $is_variation ? $product->get_parent_id() : $product->get_id();
		$date         = $order->get_date_created();
		$regular      = (string) $product->get_regular_price();
		$sale         = $product->is_on_sale() ? (string) $product->get_sale_price() : '';

		return new ResolutionContext(
			product_id: $product_id,
			variation_id: $is_variation ? $product->get_id() : 0,
			discount_class: (string) get_post_meta( $product_id, ClassAssignment::META_KEY, true ),
			customer_id: $customer_id,
			pricing_group: $groups[ GroupRegistry::PRICING->value ],
			line_discount_group: $groups[ GroupRegistry::LINE_DISCOUNT->value ],
			quantity: (string) $item->get_quantity(),
			date: $date instanceof \WC_DateTime ? $date->date( 'Y-m-d' ) : wp_date( 'Y-m-d' ),
			regular_price: '' === $regular ? null : $regular,
			sale_price: '' === $sale ? null : $sale
		);
	}

	/**
	 * The private order note naming the rule that priced the line.
	 *
	 * @param Resolution  $resolution The resolution that priced the line.
	 * @param \WC_Product $product    The product priced.
	 * @return string
	 */
	private function note( Resolution $resolution, \WC_Product $product ): string {
		$label = '';

		foreach ( $resolution->candidates as $candidate ) {
			if ( ! empty( $candidate['is_price_winner'] ) || ! empty( $candidate['is_discount_winner'] ) ) {
				$label = (string) ( $candidate['label'] ?? '' );
				break;
			}
		}

		if ( '' === $label ) {
			$label = __( 'a pricing rule', 'businesscentralconnector' );
		}

		return sprintf(
			/* translators: 1: product name, 2: resolved price (HTML), 3: pricing-rule label. */
			__( 'B2B Pricing: %1$s priced at %2$s by %3$s.', 'businesscentralconnector' ),
			$product->get_name(),
			wc_price( (float) $resolution->displayed_price ),
			$label
		);
	}

	/**
	 * The resolution engine, built once from the module's composition root.
	 *
	 * @return Resolver
	 */
	private function resolver(): Resolver {
		if ( null === $this->resolver ) {
			$this->resolver = Bootstrap::resolver();
		}

		return $this->resolver;
	}
}
