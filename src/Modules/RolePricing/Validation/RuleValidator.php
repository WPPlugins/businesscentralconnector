<?php
/**
 * Price rule validation.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\AmountType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceList;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceRule;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\TargetType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\DiscountClassRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Rejects an incomplete or inconsistent rule at write time.
 *
 * PRC-R-021 is deliberate about *when* this runs: completeness and cross-field
 * consistency are enforced at the moment of entry, so an incomplete rule can
 * never reach storage and activation stays a pure duplicate check
 * ({@see DuplicateChecker}). PRC-R-027 adds the referential half — a rule
 * pointing at a product or a discount class that does not exist can never match
 * anything, so it is refused rather than accumulated.
 */
final class RuleValidator {

	/**
	 * Discount-class registry, for resolving a class rule's code.
	 *
	 * @var DiscountClassRepository
	 */
	private DiscountClassRepository $classes;

	/**
	 * Constructor.
	 *
	 * @param DiscountClassRepository $classes Discount-class registry.
	 */
	public function __construct( DiscountClassRepository $classes ) {
		$this->classes = $classes;
	}

	/**
	 * Validate a rule about to be written.
	 *
	 * `$submitted_keys` names the fields the request actually carried. It is
	 * needed for one check only: `allow_line_discount` is a `NOT NULL DEFAULT`
	 * column, so once a rule is built it always holds a value and "the caller
	 * set this" is no longer visible on the object. Pass `array_keys()` of the
	 * request body; omitting it skips that single check.
	 *
	 * @param PriceRule      $rule           Rule to check, after list-header inheritance.
	 * @param PriceList|null $price_list     Owning list, for the audience-registry constraint (PRC-R-029).
	 * @param string[]       $submitted_keys Field names the request carried.
	 * @return true|\WP_Error
	 */
	public function validate( PriceRule $rule, ?PriceList $price_list = null, array $submitted_keys = array() ) {
		$target = $this->check_target( $rule );

		if ( is_wp_error( $target ) ) {
			return $target;
		}

		$amounts = $this->check_amounts( $rule );

		if ( is_wp_error( $amounts ) ) {
			return $amounts;
		}

		$registry = $this->check_audience_registry( $rule, $price_list );

		if ( is_wp_error( $registry ) ) {
			return $registry;
		}

		// Audience is not checked here: it belongs to the price list, and the
		// ListValidator enforces its consistency. A rule has no audience of its own.
		$dates = FieldRules::check_date_window( $rule->date_start, $rule->date_end );

		if ( is_wp_error( $dates ) ) {
			return $dates;
		}

		return $this->check_flags( $rule, $submitted_keys );
	}

	/**
	 * The list's audience registry constrains what its rules may define (PRC-R-029).
	 *
	 * A pricing-group list defines prices only and a line-discount-group list
	 * discounts only — the registry *is* the targetability, so a discount pushed
	 * into a pricing-group list is a modelling error, not a preference
	 * (PRC-AC-031). The other two audiences — everyone and one named customer —
	 * constrain nothing.
	 *
	 * @param PriceRule      $rule       Rule to check.
	 * @param PriceList|null $price_list Owning list, when the caller has it.
	 * @return true|\WP_Error
	 */
	private function check_audience_registry( PriceRule $rule, ?PriceList $price_list ) {
		$registry = null === $price_list ? null : $price_list->audience_registry();

		if ( null === $registry ) {
			return true;
		}

		if ( GroupRegistry::PRICING === $registry && $rule->defines_discount() ) {
			return ErrorCodes::error(
				ErrorCodes::AUDIENCE_REGISTRY,
				__( 'This list is sourced to a pricing group, so its rules define prices only.', 'businesscentralconnector' ),
				400,
				array(
					'field'    => 'amount_type',
					'registry' => $registry->value,
				)
			);
		}

		if ( GroupRegistry::LINE_DISCOUNT === $registry && $rule->defines_price() ) {
			return ErrorCodes::error(
				ErrorCodes::AUDIENCE_REGISTRY,
				__( 'This list is sourced to a line discount group, so its rules define discounts only.', 'businesscentralconnector' ),
				400,
				array(
					'field'    => 'amount_type',
					'registry' => $registry->value,
				)
			);
		}

		return true;
	}

	/**
	 * The rule must point at something that exists (PRC-R-027).
	 *
	 * @param PriceRule $rule Rule to check.
	 * @return true|\WP_Error
	 */
	private function check_target( PriceRule $rule ) {
		$shape = $this->check_target_shape( $rule );

		if ( is_wp_error( $shape ) ) {
			return $shape;
		}

		if ( $rule->target_type->is_discount_only() ) {
			return $this->check_broad_target( $rule );
		}

		if ( $rule->target_id <= 0 ) {
			return ErrorCodes::invalid_field(
				'target_id',
				TargetType::VARIATION === $rule->target_type
					? __( 'Select the variation this rule prices.', 'businesscentralconnector' )
					: __( 'Select the product this rule prices.', 'businesscentralconnector' )
			);
		}

		$product = wc_get_product( $rule->target_id );

		if ( ! $product ) {
			return ErrorCodes::error(
				ErrorCodes::UNKNOWN_TARGET,
				__( 'That product does not exist. Push products before the pricing that references them.', 'businesscentralconnector' ),
				400,
				array( 'field' => 'target_id' )
			);
		}

		// A variation rule must address an actual variation, and a product rule
		// must not — otherwise PRC-R-008's specificity ordering is meaningless.
		$is_variation    = (bool) $product->is_type( 'variation' );
		$wants_variation = TargetType::VARIATION === $rule->target_type;

		if ( $wants_variation !== $is_variation ) {
			return ErrorCodes::error(
				ErrorCodes::UNKNOWN_TARGET,
				TargetType::VARIATION === $rule->target_type
					? __( 'That id is a product, not a variation.', 'businesscentralconnector' )
					: __( 'That id is a variation. Use the variation target type to price it.', 'businesscentralconnector' ),
				400,
				array( 'field' => 'target_id' )
			);
		}

		return true;
	}

	/**
	 * Only the addressing field belonging to the target type may be set.
	 *
	 * A product rule addresses its target by `target_id` and a class rule by
	 * `discount_class`; an all-products rule carries neither, and the field that
	 * does not belong must be empty. This is not tidiness — both fields are part
	 * of {@see PriceRule::effective_key()}, so a stray one silently moves a rule
	 * into a bucket of its own and PRC-R-001 stops seeing it as a duplicate. Two
	 * conflicting prices for the same product, one of them carrying an ignored
	 * class code, would then activate together and compete at resolution time —
	 * the exact authoring error activation exists to catch.
	 *
	 * @param PriceRule $rule Rule to check.
	 * @return true|\WP_Error
	 */
	private function check_target_shape( PriceRule $rule ) {
		if ( $rule->target_type->is_discount_only() && 0 !== $rule->target_id ) {
			return ErrorCodes::invalid_field(
				'target_id',
				TargetType::ALL_PRODUCTS === $rule->target_type
					? __( 'An all-products rule cannot name a product or variation.', 'businesscentralconnector' )
					: __( 'A discount-class rule cannot name a product or variation.', 'businesscentralconnector' )
			);
		}

		if ( TargetType::DISCOUNT_CLASS !== $rule->target_type && '' !== $rule->discount_class ) {
			return ErrorCodes::invalid_field(
				'discount_class',
				__( 'Only a discount-class rule can carry a discount-class code.', 'businesscentralconnector' )
			);
		}

		return true;
	}

	/**
	 * The two broad targets are discount-only, and a class must be registered.
	 *
	 * PRC-R-022: a product belongs to at most one discount class, but an absolute
	 * class-wide or catalog-wide price would collide unpredictably with product-
	 * and customer-level prices, so the broad targets carry discounts only.
	 *
	 * @param PriceRule $rule Rule to check.
	 * @return true|\WP_Error
	 */
	private function check_broad_target( PriceRule $rule ) {
		if ( TargetType::DISCOUNT_CLASS === $rule->target_type ) {
			if ( '' === $rule->discount_class ) {
				return ErrorCodes::invalid_field(
					'discount_class',
					__( 'Select the discount class this rule discounts.', 'businesscentralconnector' )
				);
			}

			if ( ! $this->classes->exists( $rule->discount_class ) ) {
				return ErrorCodes::error(
					ErrorCodes::UNKNOWN_TARGET,
					__( 'That discount class is not in the registry.', 'businesscentralconnector' ),
					400,
					array( 'field' => 'discount_class' )
				);
			}
		}

		if ( AmountType::DISCOUNT !== $rule->amount_type ) {
			return ErrorCodes::invalid_field(
				'amount_type',
				TargetType::ALL_PRODUCTS === $rule->target_type
					? __( 'An all-products rule can only set a discount, not a price.', 'businesscentralconnector' )
					: __( 'A discount-class rule can only set a discount, not a price.', 'businesscentralconnector' )
			);
		}

		return true;
	}

	/**
	 * Each amount type requires its own amount and forbids the other's.
	 *
	 * @param PriceRule $rule Rule to check.
	 * @return true|\WP_Error
	 */
	private function check_amounts( PriceRule $rule ) {
		if ( $rule->defines_price() && null === $rule->unit_price ) {
			return ErrorCodes::invalid_field(
				'unit_price',
				__( 'Enter a unit price.', 'businesscentralconnector' )
			);
		}

		if ( ! $rule->defines_price() && null !== $rule->unit_price ) {
			return ErrorCodes::invalid_field(
				'unit_price',
				__( 'A discount rule cannot carry a unit price.', 'businesscentralconnector' )
			);
		}

		if ( AmountType::DISCOUNT === $rule->amount_type && null === $rule->line_discount_pct ) {
			return ErrorCodes::invalid_field(
				'line_discount_pct',
				__( 'Enter a line discount percentage.', 'businesscentralconnector' )
			);
		}

		if ( AmountType::PRICE === $rule->amount_type && null !== $rule->line_discount_pct ) {
			return ErrorCodes::invalid_field(
				'line_discount_pct',
				__( 'A price rule cannot carry a line discount percentage.', 'businesscentralconnector' )
			);
		}

		return $this->check_ranges( $rule );
	}

	/**
	 * Amounts must actually be numbers.
	 *
	 * Amounts cross the API as strings (§6.6) and are cast to float to compare,
	 * so a non-numeric string would compare as 0 and pass every range check
	 * below. It would not then be rejected further down either: the storage
	 * boundary normalizes with `wc_format_decimal()`, which strips whatever it
	 * cannot read and returns a real amount. "abc" would be stored as 0.0000 —
	 * a free product — and "12,50", a decimal comma an integrator may well send,
	 * as 12.0000 rather than 12.50. Both are monetary errors that no later stage
	 * can detect, because by then the value looks like a deliberate price.
	 *
	 * This lives in the validator rather than in the REST schema because the
	 * schema only guards single writes: the batch routes declare no per-field
	 * args, and a batch is exactly how a bulk price push arrives.
	 *
	 * @param PriceRule $rule Rule to check.
	 * @return true|\WP_Error
	 */
	private function check_numeric( PriceRule $rule ) {
		$amounts = array(
			array(
				'field'   => 'unit_price',
				'value'   => $rule->unit_price,
				'message' => __( 'The unit price must be a number, using a dot as the decimal separator.', 'businesscentralconnector' ),
			),
			array(
				'field'   => 'line_discount_pct',
				'value'   => $rule->line_discount_pct,
				'message' => __( 'The line discount must be a number, using a dot as the decimal separator.', 'businesscentralconnector' ),
			),
			array(
				'field'   => 'min_quantity',
				'value'   => $rule->min_quantity,
				'message' => __( 'The minimum quantity must be a number.', 'businesscentralconnector' ),
			),
		);

		foreach ( $amounts as $amount ) {
			// Null is "this rule does not define that amount", which check_amounts()
			// has already ruled on; an empty string is not, and is rejected here.
			if ( null !== $amount['value'] && ! is_numeric( $amount['value'] ) ) {
				return ErrorCodes::invalid_field( $amount['field'], $amount['message'] );
			}
		}

		return true;
	}

	/**
	 * Integer digits a `DECIMAL(19,4)` column can hold.
	 *
	 * Nineteen digits with four after the point leaves fifteen in front, so the
	 * largest value is `999999999999999.9999`. The REST schema cannot express
	 * this: these fields cross the API as strings (§6.6, and deliberately — a
	 * JSON number would reintroduce the float rounding D-7 exists to avoid), and
	 * `maximum` only applies to numbers.
	 *
	 * @var int
	 */
	private const DECIMAL_19_4_DIGITS = 15;

	/**
	 * Amounts must be inside their meaningful ranges.
	 *
	 * Bounded at both ends, and the upper end matters as much as the lower: a
	 * value the column cannot hold is refused or truncated by MySQL depending on
	 * the server's SQL mode, and a truncated *price* is a monetary error that
	 * reads downstream as a deliberate one.
	 *
	 * @param PriceRule $rule Rule to check.
	 * @return true|\WP_Error
	 */
	private function check_ranges( PriceRule $rule ) {
		$numeric = $this->check_numeric( $rule );

		if ( is_wp_error( $numeric ) ) {
			return $numeric;
		}

		if ( null !== $rule->unit_price && (float) $rule->unit_price < 0 ) {
			return ErrorCodes::invalid_field(
				'unit_price',
				__( 'A unit price cannot be negative.', 'businesscentralconnector' )
			);
		}

		if ( null !== $rule->unit_price && $this->exceeds_column( $rule->unit_price ) ) {
			return ErrorCodes::invalid_field(
				'unit_price',
				__( 'That unit price is larger than the store can record.', 'businesscentralconnector' )
			);
		}

		// The column is DECIMAL(7,4), whose ceiling is 999.9999 — comfortably
		// above the 100 this range already allows, so it needs no separate check.
		if ( null !== $rule->line_discount_pct && ( (float) $rule->line_discount_pct < 0 || (float) $rule->line_discount_pct > 100 ) ) {
			return ErrorCodes::invalid_field(
				'line_discount_pct',
				__( 'A line discount must be between 0 and 100 percent.', 'businesscentralconnector' )
			);
		}

		if ( (float) $rule->min_quantity < 0 ) {
			return ErrorCodes::invalid_field(
				'min_quantity',
				__( 'A minimum quantity cannot be negative.', 'businesscentralconnector' )
			);
		}

		if ( $this->exceeds_column( $rule->min_quantity ) ) {
			return ErrorCodes::invalid_field(
				'min_quantity',
				__( 'That minimum quantity is larger than the store can record.', 'businesscentralconnector' )
			);
		}

		return true;
	}

	/**
	 * Whether an amount has more integer digits than its column can hold.
	 *
	 * Counted on the string rather than compared as a float, because at this
	 * boundary a float is not accurate enough to decide:
	 * `(float) '999999999999999.9999'` rounds *up* to exactly 1e15, so a
	 * numeric comparison rejects the largest value the column does hold. This
	 * is the same precision trap that made `PriceRule::effective_key()`
	 * normalize its quantity as a string.
	 *
	 * Scientific notation cannot be counted digit by digit, but nothing written
	 * that way lands near the boundary, so a float comparison settles it.
	 *
	 * @param string $amount Normalized numeric string.
	 * @return bool
	 */
	private function exceeds_column( string $amount ): bool {
		$amount = ltrim( trim( $amount ), '+-' );

		if ( ! preg_match( '/^\d+(\.\d+)?$/', $amount ) ) {
			return (float) $amount >= 10 ** self::DECIMAL_19_4_DIGITS;
		}

		$integer_part = ltrim( explode( '.', $amount )[0], '0' );

		return strlen( $integer_part ) > self::DECIMAL_19_4_DIGITS;
	}

	/**
	 * The allow-line-discount flag is meaningless on a pure discount rule.
	 *
	 * It gates what may apply on top of a *price* this rule sets (PRC-R-010),
	 * and a discount rule sets none — so a caller sending it has misread the
	 * model and is told so rather than having the value silently ignored.
	 *
	 * @param PriceRule $rule           Rule to check.
	 * @param string[]  $submitted_keys Field names the request carried.
	 * @return true|\WP_Error
	 */
	private function check_flags( PriceRule $rule, array $submitted_keys ) {
		if ( AmountType::DISCOUNT !== $rule->amount_type ) {
			return true;
		}

		if ( in_array( 'allow_line_discount', $submitted_keys, true ) ) {
			return ErrorCodes::invalid_field(
				'allow_line_discount',
				__( 'A discount rule cannot carry the allow-line-discount flag.', 'businesscentralconnector' )
			);
		}

		return true;
	}
}
