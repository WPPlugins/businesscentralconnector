<?php
/**
 * How a resolved price is presented on the storefront (PRC-R-012, PRC-OQ-001).
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Storefront;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution\Resolution;

defined( 'ABSPATH' ) || exit;

/**
 * Turns one resolution into the four price facets WooCommerce renders from —
 * price, regular price, sale price, and the on-sale flag.
 *
 * A rule price that undercuts the regular price is a plain replacement by
 * default: regular and price read the same value, no sale price is exposed, and
 * `is_on_sale()` stays false, so a group price reads differently from a public
 * promotion (PRC-AC-022). Native sale styling appears only on the *fallback*,
 * when no rule won the price and a native sale is running (PRC-R-012) — or,
 * when the store selects it, for every rule price (PRC-OQ-001).
 *
 * A rule price never competes with the sale price and never inherits its
 * styling: the shopper on a contract pays the contract price, above or below
 * the promotion (PRC-AC-021).
 *
 * Pure by design: amounts stay at storage precision here and are rounded to the
 * store's display decimals by the caller, at the single edge (plan D-7).
 */
final class PriceDisplay {

	/**
	 * "Sale" styling for a rule price: struck-through regular, price as the sale.
	 *
	 * @var string
	 */
	public const MODE_SALE = 'sale';

	/**
	 * "Regular price with savings": struck-through regular, never on sale (D28).
	 *
	 * @var string
	 */
	public const MODE_SAVINGS = 'savings';

	/**
	 * The facets to present a resolved, priced line as.
	 *
	 * @param Resolution  $resolution       The engine's answer (assumed priced).
	 * @param string|null $original_regular The product's own regular price, or null when it has none.
	 * @param string      $mode             The store's rule-price display mode ('plain', 'sale' or 'savings').
	 * @param string|null $original_sale    The product's active native sale price, or null when not on sale.
	 * @return array{price: string, regular: string, sale: string, on_sale: bool}
	 */
	public static function present( Resolution $resolution, ?string $original_regular, string $mode, ?string $original_sale = null ): array {
		$displayed = $resolution->displayed_price;
		$regular   = null === $original_regular ? '' : $original_regular;

		// No rule won the price and a native sale is running: the line is priced
		// off the sale price (PRC-R-009), so it keeps the promotion's own styling
		// even when a resolved discount took it lower still (PRC-AC-017).
		if ( ! $resolution->is_rule_price() && null !== $original_sale && '' !== $original_sale ) {
			return array(
				'price'   => $displayed,
				'regular' => $regular,
				'sale'    => $displayed,
				'on_sale' => true,
			);
		}

		// "Regular price with savings" (D28): the regular price is kept so it can
		// be struck through beside the rule price, but no sale price is exposed and
		// the on-sale flag stays false — this mode is stricter than sale styling,
		// which flips the runtime flag (PRC-AC-071). The strikethrough itself is
		// rendered by {@see PriceFilters::filter_price_html()}, because WooCommerce
		// draws one only for a product it considers on sale.
		if ( self::MODE_SAVINGS === $mode && self::undercuts( $displayed, $regular ) ) {
			return array(
				'price'   => $displayed,
				'regular' => $regular,
				'sale'    => '',
				'on_sale' => false,
			);
		}

		// The store opted rule prices into sale styling, and this one genuinely
		// undercuts the regular price, so it can read as a saving.
		if ( self::MODE_SALE === $mode && self::undercuts( $displayed, $regular ) ) {
			return array(
				'price'   => $displayed,
				'regular' => $regular,
				'sale'    => $displayed,
				'on_sale' => true,
			);
		}

		// Default: a plain replacement. Regular equals the shown price so nothing
		// is struck through and no phantom sale is exposed.
		return array(
			'price'   => $displayed,
			'regular' => $displayed,
			'sale'    => '',
			'on_sale' => false,
		);
	}

	/**
	 * How much the resolved price saves off the regular one, as a percentage.
	 *
	 * Returns zero when the resolved price does not undercut, so a caller can
	 * treat "no saving" and "nothing worth saying" as one case.
	 *
	 * @param string $displayed Resolved price.
	 * @param string $regular   Regular price, empty when the product has none.
	 * @return float
	 */
	public static function savings_percent( string $displayed, string $regular ): float {
		if ( ! self::undercuts( $displayed, $regular ) ) {
			return 0.0;
		}

		return ( (float) $regular - (float) $displayed ) / (float) $regular * 100;
	}

	/**
	 * Whether the resolved price is strictly below the regular price.
	 *
	 * @param string $displayed Resolved price.
	 * @param string $regular   Regular price, empty when the product has none.
	 * @return bool
	 */
	private static function undercuts( string $displayed, string $regular ): bool {
		return '' !== $regular && (float) $displayed < (float) $regular;
	}
}
