<?php
/**
 * The quantity-pricing table (PRC-R-038).
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Storefront;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the shopper the quantity ladder they are actually on.
 *
 * The rows come from {@see PriceFilters::quantity_tiers()}, which resolves each
 * tier through the same context, engine and per-request memo as the price on the
 * page — so the table cannot disagree with the cart, and it adds no cache
 * surface of its own. A guest sees all-customers tiers; a group customer sees
 * theirs; nothing renders while catalog mode is hiding prices.
 *
 * It renders on `woocommerce_before_add_to_cart_form`, which fires in the
 * classic add-to-cart templates and in the block theme's add-to-cart form alike.
 * A variable product is different: its tiers differ per variation, so a
 * parent-level table would be wrong the moment two variations disagree. There
 * the table rides along with each variation's own price markup, which
 * WooCommerce swaps in when a variation is selected and clears when it is not.
 *
 * Out of scope for v1.0, per spec §9: the interactivity-based add-to-cart block
 * variant, which bypasses the classic hooks entirely.
 */
final class QuantityTable {

	/**
	 * The storefront filters, which own the resolution context and its memo.
	 *
	 * @var PriceFilters
	 */
	private PriceFilters $prices;

	/**
	 * Constructor.
	 *
	 * @param PriceFilters $prices The same instance the catalog and cart price through.
	 */
	public function __construct( PriceFilters $prices ) {
		$this->prices = $prices;
	}

	/**
	 * Wire the two render points.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'woocommerce_before_add_to_cart_form', array( $this, 'render' ) );
		add_filter( 'woocommerce_available_variation', array( $this, 'append_to_variation' ), 10, 3 );
	}

	/**
	 * Render the table above a simple product's add-to-cart form.
	 *
	 * @return void
	 */
	public function render(): void {
		global $product;

		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		// Not escaped again here: every value is escaped where the table is built,
		// and the amounts are WooCommerce's own `wc_price()` markup — which
		// `wp_kses_post()` would strip the `<bdi>` wrapper out of, breaking prices
		// in a right-to-left locale.
		echo $this->table( $product ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Carry the table in one variation's price markup, so it follows the selection.
	 *
	 * @param mixed $data      The variation's data for the add-to-cart form.
	 * @param mixed $variable  The variable parent (unused).
	 * @param mixed $variation The variation being described.
	 * @return mixed
	 */
	public function append_to_variation( $data, $variable, $variation ) {
		if ( ! is_array( $data ) || ! $variation instanceof \WC_Product ) {
			return $data;
		}

		$table = $this->table( $variation );

		if ( '' === $table ) {
			return $data;
		}

		$data['price_html'] = (string) ( $data['price_html'] ?? '' ) . $table;

		return $data;
	}

	/**
	 * The table's markup, or an empty string when there is no ladder to show.
	 *
	 * @param \WC_Product $product The product being viewed.
	 * @return string
	 */
	private function table( \WC_Product $product ): string {
		if ( ! Settings::show_quantity_pricing() || CatalogMode::hides_prices() ) {
			return '';
		}

		$tiers = $this->prices->quantity_tiers( $product );

		if ( array() === $tiers ) {
			return '';
		}

		$rows = '';

		foreach ( $tiers as $tier ) {
			$rows .= sprintf(
				'<tr><th>%1$s</th><td>%2$s</td></tr>',
				/* translators: %s: a minimum quantity, e.g. "10" — the row reads "10+". */
				esc_html( sprintf( __( '%s+', 'businesscentralconnector' ), $tier['min_quantity'] ) ),
				wc_price( wc_get_price_to_display( $product, array( 'price' => $tier['price'] ) ) )
			);
		}

		// `shop_attributes` is WooCommerce's own product-table class: every theme
		// that styles a product page already styles it, so the table inherits the
		// storefront's look without this module shipping a stylesheet for it.
		return '<table class="bccentralconnector-quantity-pricing shop_attributes"><caption>'
			. esc_html__( 'Quantity pricing', 'businesscentralconnector' )
			. '</caption><tbody>' . $rows . '</tbody></table>';
	}
}
