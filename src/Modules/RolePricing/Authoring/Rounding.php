<?php
/**
 * Rounding for generated amounts.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Authoring;

defined( 'ABSPATH' ) || exit;

/**
 * The factor and rounding a bulk-authoring run applies (PRC-R-032).
 *
 * Both are *generation inputs*: they are applied here and discarded, never
 * stored on a rule (spec §8, plan D-15). A stored rule therefore always holds a
 * final amount, which is what lets the resolution engine compare rules from
 * different runs without knowing how any of them was produced.
 */
final class Rounding {

	/**
	 * Round to the store's configured price decimals.
	 *
	 * @var string
	 */
	public const STORE_DECIMALS = 'store_decimals';

	/**
	 * Round down to a `.99` ending.
	 *
	 * @var string
	 */
	public const NINETY_NINE = 'ninety_nine';

	/**
	 * The rounding choices the generator dialog offers.
	 *
	 * @return array<string, string>
	 */
	public static function modes(): array {
		return array(
			self::STORE_DECIMALS => __( 'Store price decimals', 'businesscentralconnector' ),
			self::NINETY_NINE    => __( 'Round down to a .99 ending', 'businesscentralconnector' ),
		);
	}

	/**
	 * Normalize a submitted price factor.
	 *
	 * Zero is a factor like any other — it generates valid `0.00` prices
	 * (PRC-R-021) — but a negative one would generate a price no rule may carry,
	 * so it is refused here rather than at every call site.
	 *
	 * @param string $input Submitted factor.
	 * @return string|null The factor, or null when it is not a usable number.
	 */
	public static function factor( string $input ): ?string {
		$factor = trim( $input );

		if ( '' === $factor || ! is_numeric( $factor ) || (float) $factor < 0 ) {
			return null;
		}

		return $factor;
	}

	/**
	 * Apply a factor to a base price and round the result.
	 *
	 * @param string $amount Base amount, the product's regular price.
	 * @param string $factor Multiplier, already normalized by {@see self::factor()}.
	 * @param string $mode   One of the class constants.
	 * @return string Amount as a decimal string, ready to store.
	 */
	public static function apply( string $amount, string $factor, string $mode ): string {
		$value = (float) $amount * (float) $factor;

		if ( self::NINETY_NINE === $mode ) {
			return self::ninety_nine( $value );
		}

		return number_format( $value, wc_get_price_decimals(), '.', '' );
	}

	/**
	 * The largest `.99` amount that is not above the target.
	 *
	 * 108.00 rounds to 107.99, not 108.99: a rounding choice that *raised* a
	 * generated price would be a pricing error, not a presentation one. An
	 * amount that already ends in `.99` is left alone, so a re-run generates the
	 * same price and skips as a duplicate rather than drifting a cent per run.
	 *
	 * @param float $value Amount after the factor.
	 * @return string
	 */
	private static function ninety_nine( float $value ): string {
		$whole  = floor( $value );
		$ending = $whole + 0.99;

		if ( $ending > $value ) {
			$ending = $whole - 0.01;
		}

		// Below a currency unit there is no `.99` amount that is not a price
		// rise, so the store's own decimals answer instead.
		if ( $ending < 0 ) {
			return number_format( $value, wc_get_price_decimals(), '.', '' );
		}

		return number_format( $ending, 2, '.', '' );
	}
}
