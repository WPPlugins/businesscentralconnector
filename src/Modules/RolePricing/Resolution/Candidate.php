<?php
/**
 * A rule competing to price one line.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\AudienceType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceRule;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Status;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\TargetType;

defined( 'ABSPATH' ) || exit;

/**
 * A price rule plus the price-list context the engine judges it by.
 *
 * Audience lives on the list (spec §5.1), so a rule alone cannot answer "does
 * this apply to this shopper". Carrying both together is what lets the
 * selectors stay pure comparisons over one object.
 */
final class Candidate {

	/**
	 * Constructor.
	 *
	 * @param PriceRule    $rule               The rule itself.
	 * @param AudienceType $audience_type      Audience of the owning list.
	 * @param string       $audience_value     User id or group code, empty for all customers.
	 * @param string       $list_name      Owning list's name, for the preview table.
	 */
	public function __construct(
		public readonly PriceRule $rule,
		public readonly AudienceType $audience_type = AudienceType::ALL_CUSTOMERS,
		public readonly string $audience_value = '',
		public readonly string $list_name = ''
	) {}

	/**
	 * Whether the rule is live (only active rules can win, PRC-R-008).
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return Status::ACTIVE === $this->rule->status;
	}

	/**
	 * Whether the rule targets a specific variation (PRC-R-008 specificity).
	 *
	 * @return bool
	 */
	public function is_variation_rule(): bool {
		return TargetType::VARIATION === $this->rule->target_type;
	}

	/**
	 * Whether the rule targets every product (PRC-R-003).
	 *
	 * PRC-R-010 puts all-products discounts one level below product- and
	 * class-level ones, and {@see DiscountSelector} descends per audience.
	 *
	 * @return bool
	 */
	public function is_all_products_rule(): bool {
		return TargetType::ALL_PRODUCTS === $this->rule->target_type;
	}

	/**
	 * Which audience this candidate speaks for, as a comparable key.
	 *
	 * Level occupancy is decided per audience (PRC-R-010, PRC-AC-072), so the
	 * selector has to group candidates by *whose* rule they are. Type and value
	 * together, because the same code in two registries names two unrelated
	 * groups (PRC-AC-018).
	 *
	 * @return string
	 */
	public function audience_key(): string {
		return $this->audience_type->value . ':' . $this->audience_value;
	}

	/**
	 * How the preview names this rule, e.g. "Wholesale prices, rule #12".
	 *
	 * The rule id, because it is what the API addresses the row by now that the
	 * integrator's line number is gone (PRC-R-019).
	 *
	 * @return string
	 */
	public function label(): string {
		if ( null === $this->rule->id ) {
			return $this->list_name;
		}

		/* translators: 1: price list name, 2: price rule id. */
		return sprintf( __( '%1$s, rule #%2$d', 'businesscentralconnector' ), $this->list_name, $this->rule->id );
	}

	/**
	 * Who the owning list applies to, in words.
	 *
	 * @return string
	 */
	public function audience_label(): string {
		switch ( $this->audience_type ) {
			case AudienceType::PRICING_GROUP:
				/* translators: %s: pricing group code. */
				return sprintf( __( 'Pricing group: %s', 'businesscentralconnector' ), $this->audience_value );
			case AudienceType::LINE_DISCOUNT_GROUP:
				/* translators: %s: line discount group code. */
				return sprintf( __( 'Line discount group: %s', 'businesscentralconnector' ), $this->audience_value );
			case AudienceType::CUSTOMER:
				/* translators: %s: customer user id. */
				return sprintf( __( 'Customer #%s', 'businesscentralconnector' ), $this->audience_value );
			default:
				return __( 'Everyone', 'businesscentralconnector' );
		}
	}

	/**
	 * The rule's unit price, or null when it defines none.
	 *
	 * @return float|null
	 */
	public function unit_price(): ?float {
		if ( ! $this->rule->defines_price() || null === $this->rule->unit_price ) {
			return null;
		}

		return (float) $this->rule->unit_price;
	}

	/**
	 * The discount percentage the rule offers, or null when it offers none.
	 *
	 * Zero is a value, not an absence (PRC-AC-055, PRC-AC-068): a 0% rule is a
	 * real candidate that occupies its level and, with no positive competitor,
	 * resolves as the discount. Only a rule outside the discount amount space
	 * offers nothing.
	 *
	 * @return float|null
	 */
	public function discount_pct(): ?float {
		if ( ! $this->rule->defines_discount() || null === $this->rule->line_discount_pct ) {
			return null;
		}

		return (float) $this->rule->line_discount_pct;
	}

	/**
	 * The candidate's net at the one already-resolved discount (PRC-R-008).
	 *
	 * Every price candidate is ranked at the discount the shopper will actually
	 * receive — never at its own. A candidate that disallows line discounts is
	 * ranked at its plain unit price, because that is what it would cost. The
	 * v0.1 own-discount comparator could pick a winner the applied discount then
	 * made dearer than a loser (§6.2.8).
	 *
	 * @param float $discount_pct The resolved discount, as a percentage.
	 * @return float|null Null when the rule sets no price.
	 */
	public function net_at( float $discount_pct ): ?float {
		$price = $this->unit_price();

		if ( null === $price ) {
			return null;
		}

		return $this->rule->allow_line_discount ? $price * ( 1 - $discount_pct / 100 ) : $price;
	}
}
