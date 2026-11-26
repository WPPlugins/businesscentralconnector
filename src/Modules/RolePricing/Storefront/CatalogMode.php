<?php
/**
 * Hide prices from visitors — catalog mode (PRC-R-035).
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Storefront;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the store into a catalog for anyone who is not signed in.
 *
 * The whole feature hangs off one decision: a logged-out visitor's products are
 * **not purchasable**. WooCommerce asks that question at its own gate, so every
 * surface that respects the gate inherits the rule without being patched — the
 * classic add-to-cart template returns early, the loop button degrades to a
 * plain permalink, a direct `add-to-cart` POST is refused server-side, and the
 * blocks cart drops the line on its per-load re-check. What is left is the
 * handful of surfaces that do not ask: the price text, the classic cart (which
 * re-checks nothing itself), structured data, and the Store API's structured
 * price fields. Those are the filters below, and nothing more.
 *
 * Boundaries, deliberately: an authenticated machine read is untouched, so
 * PRC-R-018 still holds and a key-authenticated catalog sync keeps working;
 * WP-CLI is exempt for the same reason. A third-party feed plugin reading price
 * meta straight from the database is outside this module's reach, as are the
 * price-lookup tables. Every logged-out visitor shares one display state, so a
 * full-page cache of guest pages stays safe (PRC-R-016). Obeys the master
 * switch: module off means stock WooCommerce, prices visible.
 */
final class CatalogMode {

	/**
	 * The Store API namespace prefix whose product prices are blanked for guests.
	 *
	 * @var string
	 */
	private const STORE_API_PREFIX = '/wc/store';

	/**
	 * Wire the surfaces the purchasable gate does not reach on its own.
	 *
	 * Every callback re-reads the setting rather than registering conditionally:
	 * registration happens once at `plugins_loaded`, and a store that flips the
	 * switch must not need a second request to see it.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'woocommerce_is_purchasable', array( $this, 'refuse_purchase' ) );
		add_filter( 'woocommerce_get_price_html', array( $this, 'replace_price_html' ), 99 );
		add_action( 'template_redirect', array( $this, 'remove_add_to_cart_form' ) );
		add_filter( 'woocommerce_structured_data_product', array( $this, 'strip_offers' ) );
		add_action( 'woocommerce_check_cart_items', array( $this, 'empty_hidden_lines' ) );
		add_filter( 'rest_request_after_callbacks', array( $this, 'blank_store_api_prices' ), 10, 3 );
	}

	/**
	 * Whether prices are hidden from whoever is making this request.
	 *
	 * @return bool
	 */
	public static function hides_prices(): bool {
		// Neither of these is a visitor. WP-CLI and cron both run with no user, so
		// the plain logged-out test would hide prices from the store's own export
		// and refuse purchase to a scheduled renewal — the opposite of PRC-R-018's
		// "authenticated machine reads are unaffected" boundary.
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
			return false;
		}

		return Settings::hide_prices_from_visitors() && ! is_user_logged_in();
	}

	/**
	 * The "Log in to see prices" prompt shown in place of every price.
	 *
	 * @return string
	 */
	public static function prompt(): string {
		$html = '<span class="bccentralconnector-hidden-price">' . esc_html__( 'Log in to see prices', 'businesscentralconnector' ) . '</span>';

		/**
		 * Filters the prompt shown in place of a price hidden from visitors.
		 *
		 * The third and last public seam this module exposes: PRC-R-035 requires
		 * the prompt to be changeable, and a store that wants "Trade prices on
		 * request" or a link to its registration form has nowhere else to say so.
		 *
		 * @since 0.2.0
		 *
		 * @param string $html Prompt markup, already escaped.
		 */
		return (string) apply_filters( 'bccentralconnector_pricing_hidden_price_html', $html );
	}

	/**
	 * Refuse purchase to a visitor — the gate the rest of the feature rests on.
	 *
	 * Filters the base product check, which every variation's own purchasable
	 * check composes, so one filter covers simple, variable and variation alike.
	 *
	 * @param mixed $purchasable Whether WooCommerce considers the product purchasable.
	 * @return mixed
	 */
	public function refuse_purchase( $purchasable ) {
		return self::hides_prices() ? false : $purchasable;
	}

	/**
	 * Replace the rendered price with the log-in prompt.
	 *
	 * Registered late so it wins over the savings-mode strikethrough
	 * {@see PriceFilters::filter_price_html()} draws: a hidden price has no
	 * saving to advertise.
	 *
	 * @param mixed $html The price HTML WooCommerce built.
	 * @return mixed
	 */
	public function replace_price_html( $html ) {
		return self::hides_prices() ? self::prompt() : $html;
	}

	/**
	 * Take the add-to-cart form off the product page, whatever the theme.
	 *
	 * The simple and grouped templates already return early on a non-purchasable
	 * product, but the variable one renders its form regardless and leaves the
	 * refusal to per-variation JavaScript. Unhooking the per-type render is what
	 * covers both eras of theme: the classic `woocommerce_single_product_summary`
	 * path and the block theme's add-to-cart form both reach the template through
	 * `woocommerce_{type}_add_to_cart`, so removing it there needs no branch on
	 * which one is rendering.
	 *
	 * @return void
	 */
	public function remove_add_to_cart_form(): void {
		if ( ! self::hides_prices() ) {
			return;
		}

		foreach ( array( 'simple', 'grouped', 'variable', 'external' ) as $type ) {
			remove_action( "woocommerce_{$type}_add_to_cart", "woocommerce_{$type}_add_to_cart", 30 );
		}
	}

	/**
	 * Drop the offers from a product's structured data.
	 *
	 * The stated consequence, which the setting's help text repeats: search
	 * engines crawl as visitors, so price rich-snippets disappear store-wide
	 * while this is on.
	 *
	 * @param mixed $markup The product's schema.org markup.
	 * @return mixed
	 */
	public function strip_offers( $markup ) {
		if ( ! self::hides_prices() || ! is_array( $markup ) ) {
			return $markup;
		}

		unset( $markup['offers'] );

		return $markup;
	}

	/**
	 * Remove a guest's non-purchasable cart lines when the classic cart loads.
	 *
	 * This is the asymmetry the feature would otherwise fail on (PRC-AC-069):
	 * the blocks cart re-checks purchasability on every load and drops the line
	 * itself, and `WC_Cart::check_cart_items()` checks existence, stock and
	 * sold-individually — but never purchasability. So a cart filled before the
	 * setting was switched on would walk to checkout with hidden prices on it.
	 *
	 * @return void
	 */
	public function empty_hidden_lines(): void {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;

		if ( ! self::hides_prices() || ! $cart instanceof \WC_Cart ) {
			return;
		}

		$removed = false;

		foreach ( $cart->get_cart() as $key => $line ) {
			$product = $line['data'] ?? null;

			if ( $product instanceof \WC_Product && ! $product->is_purchasable() ) {
				$cart->remove_cart_item( $key );
				$removed = true;
			}
		}

		if ( $removed ) {
			wc_add_notice( __( 'Items were removed from your cart. Log in to see prices and buy.', 'businesscentralconnector' ), 'error' );
		}
	}

	/**
	 * Blank the Store API's structured price fields for an unauthenticated read.
	 *
	 * The price *text* is already the prompt — it comes from `get_price_html()`.
	 * The numeric fields and the range are separate, and a client that read them
	 * would render the hidden price itself, so they are blanked here rather than
	 * left to the caller's discretion.
	 *
	 * @param mixed            $response The response, a WP_REST_Response or WP_Error.
	 * @param array<mixed>     $handler  The matched route handler (unused).
	 * @param \WP_REST_Request $request  The request being answered.
	 * @return mixed
	 */
	public function blank_store_api_prices( $response, $handler, $request ) {
		if ( ! $response instanceof \WP_REST_Response || ! self::hides_prices() ) {
			return $response;
		}

		if ( ! str_starts_with( (string) $request->get_route(), self::STORE_API_PREFIX ) ) {
			return $response;
		}

		$response->set_data( self::blank_prices( $response->get_data() ) );

		return $response;
	}

	/**
	 * Blank every `prices` object in a Store API payload, at any depth.
	 *
	 * One product, a collection of them and a cart line all carry the same
	 * `prices` shape at different depths, so the walk is generic rather than one
	 * branch per endpoint.
	 *
	 * @param mixed $data Response data.
	 * @return mixed
	 */
	private static function blank_prices( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		foreach ( $data as $key => $value ) {
			if ( 'prices' === $key ) {
				$data[ $key ] = self::blanked( $value );
				continue;
			}

			$data[ $key ] = self::blank_prices( $value );
		}

		return $data;
	}

	/**
	 * One `prices` object with its amounts emptied and its range dropped.
	 *
	 * @param mixed $prices The schema's price object, or the array behind it.
	 * @return mixed
	 */
	private static function blanked( $prices ) {
		if ( ! is_array( $prices ) && ! is_object( $prices ) ) {
			return $prices;
		}

		$values = (array) $prices;

		foreach ( array( 'price', 'regular_price', 'sale_price' ) as $field ) {
			if ( array_key_exists( $field, $values ) ) {
				$values[ $field ] = '';
			}
		}

		if ( array_key_exists( 'price_range', $values ) ) {
			$values['price_range'] = null;
		}

		return is_object( $prices ) ? (object) $values : $values;
	}
}
