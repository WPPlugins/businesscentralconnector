<?php
/**
 * Candidate filtering.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\AudienceType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Code;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\TargetType;

defined( 'ABSPATH' ) || exit;

/**
 * The four filters that decide whether a rule may compete at all.
 *
 * Who (PRC-R-002), what (PRC-R-003), when (PRC-R-004) and how many
 * (PRC-R-005). Every rejection carries a plain-language reason, because the
 * Price preview screen is the diagnostic that makes the engine checkable — a
 * silent exclusion there is indistinguishable from a bug.
 *
 * The candidate query already scopes who and what; re-checking them here is
 * cheap and keeps the rules in one readable place rather than only in SQL.
 */
final class CandidateFilter {

	/**
	 * The shopper's group codes, one per registry, after filtering.
	 *
	 * @param ResolutionContext $context Resolution context.
	 * @return array<string, string> Registry value => group code; a registry the shopper has no membership of is absent.
	 */
	public static function audience_codes( ResolutionContext $context ): array {
		$codes = array();

		if ( '' !== $context->pricing_group ) {
			$codes[ GroupRegistry::PRICING->value ] = $context->pricing_group;
		}

		if ( '' !== $context->line_discount_group ) {
			$codes[ GroupRegistry::LINE_DISCOUNT->value ] = $context->line_discount_group;
		}

		/**
		 * Filters the customer groups a shopper's pricing is resolved against.
		 *
		 * Fired on the shopper's `{pricing_group, line_discount_group}` pair
		 * before candidates are queried, so a filter can move a shopper into
		 * another group rather than trim the results afterwards. The array is
		 * keyed by registry ({@see GroupRegistry}); each registry holds at most
		 * one code, and an absent key means no membership of that registry.
		 *
		 * Renamed from `bccentralconnector_role_pricing_eligible_roles` in 0.2.0 with the
		 * segmentation model it named: there are no roles left to be eligible.
		 *
		 * @since 0.2.0
		 *
		 * @param array<string, string> $codes   Group code per registry.
		 * @param ResolutionContext     $context Resolution context.
		 */
		$codes = apply_filters( 'bccentralconnector_pricing_audience_codes', $codes, $context );

		if ( ! is_array( $codes ) ) {
			return array();
		}

		$filtered = array();

		// Normalized because the candidate query matches stored codes exactly:
		// a filter handing back `gold` must still reach the `GOLD` lists.
		foreach ( GroupRegistry::cases() as $registry ) {
			$code = Code::normalize( (string) ( $codes[ $registry->value ] ?? '' ) );

			if ( '' !== $code ) {
				$filtered[ $registry->value ] = $code;
			}
		}

		return $filtered;
	}

	/**
	 * Reject the candidates that cannot apply, with a reason for each.
	 *
	 * @param Candidate[]           $candidates      Candidates, keyed by position.
	 * @param ResolutionContext     $context         Resolution context.
	 * @param array<string, string> $codes           Group code per registry, from {@see self::audience_codes()}.
	 * @param bool                  $ignore_quantity Skip the how-many filter; see {@see self::reject()}.
	 * @return array<int, string> Exclusion reason per rejected key; a key absent from this map survived.
	 */
	public function apply( array $candidates, ResolutionContext $context, array $codes, bool $ignore_quantity = false ): array {
		$rejected = array();

		foreach ( $candidates as $key => $candidate ) {
			$reason = $this->reject( $candidate, $context, $codes, $ignore_quantity );

			if ( '' !== $reason ) {
				$rejected[ $key ] = $reason;
			}
		}

		return $rejected;
	}

	/**
	 * Why this candidate cannot apply, or an empty string when it can.
	 *
	 * `$ignore_quantity` runs the who/what/when filters alone, which is the pool
	 * PRC-R-010 decides discount *level occupancy* from: a rule occupies its
	 * level regardless of its minimum quantity, and the quantity filter applies
	 * to candidates only afterwards (PRC-AC-072).
	 *
	 * @param Candidate             $candidate       Candidate to test.
	 * @param ResolutionContext     $context         Resolution context.
	 * @param array<string, string> $codes           Group code per registry.
	 * @param bool                  $ignore_quantity Skip the how-many filter.
	 * @return string
	 */
	private function reject( Candidate $candidate, ResolutionContext $context, array $codes, bool $ignore_quantity = false ): string {
		if ( ! $this->matches_shopper( $candidate, $context, $codes ) ) {
			return __( 'Excluded — does not apply to this shopper', 'businesscentralconnector' );
		}

		if ( ! $this->matches_target( $candidate, $context ) ) {
			return __( 'Excluded — applies to a different product', 'businesscentralconnector' );
		}

		$rule = $candidate->rule;

		if ( null !== $rule->date_start && '' !== $context->date && $context->date < $rule->date_start ) {
			/* translators: %s: start date of the rule's window. */
			return sprintf( __( 'Excluded — starts %s', 'businesscentralconnector' ), $rule->date_start );
		}

		if ( null !== $rule->date_end && '' !== $context->date && $context->date > $rule->date_end ) {
			/* translators: %s: end date of the rule's window. */
			return sprintf( __( 'Excluded — ended %s', 'businesscentralconnector' ), $rule->date_end );
		}

		if ( ! $ignore_quantity && (float) $context->quantity < (float) $rule->min_quantity ) {
			/* translators: %s: the rule's minimum quantity. */
			return sprintf( __( 'Excluded — minimum quantity %s not met', 'businesscentralconnector' ), (string) (float) $rule->min_quantity );
		}

		return '';
	}

	/**
	 * The who filter (PRC-R-002).
	 *
	 * A shopper matches all-customers lists, their own, and — per registry — the
	 * one group they belong to. The registry is part of the match, never just the
	 * code: the shopper's `GOLD` pricing membership must not admit a `GOLD`
	 * *line-discount* list, which is two unrelated groups that happen to share a
	 * spelling (PRC-AC-018). A guest matches all-customers lists only.
	 *
	 * @param Candidate             $candidate Candidate to test.
	 * @param ResolutionContext     $context   Resolution context.
	 * @param array<string, string> $codes     Group code per registry.
	 * @return bool
	 */
	private function matches_shopper( Candidate $candidate, ResolutionContext $context, array $codes ): bool {
		if ( AudienceType::CUSTOMER === $candidate->audience_type ) {
			return 0 !== $context->customer_id && (string) $context->customer_id === $candidate->audience_value;
		}

		$registry = $candidate->audience_type->registry();

		if ( null === $registry ) {
			return true;
		}

		return isset( $codes[ $registry->value ] ) && $codes[ $registry->value ] === $candidate->audience_value;
	}

	/**
	 * The what filter (PRC-R-003).
	 *
	 * A variation competes for its own rules, its parent product's, its parent's
	 * discount-class rules and the all-products rules; a simple product for the
	 * latter three.
	 *
	 * @param Candidate         $candidate Candidate to test.
	 * @param ResolutionContext $context   Resolution context.
	 * @return bool
	 */
	private function matches_target( Candidate $candidate, ResolutionContext $context ): bool {
		$rule = $candidate->rule;

		switch ( $rule->target_type ) {
			case TargetType::VARIATION:
				return 0 !== $context->variation_id && $rule->target_id === $context->variation_id;
			case TargetType::DISCOUNT_CLASS:
				return '' !== $context->discount_class
					&& Code::normalize( $rule->discount_class ) === Code::normalize( $context->discount_class );
			case TargetType::ALL_PRODUCTS:
				// Every product matches. The *level* this sits at — one below
				// product- and class-level discounts, evaluated per audience
				// (PRC-R-010) — is Segment 17's; here it is collection only.
				return true;
			default:
				return $rule->target_id === $context->product_id;
		}
	}
}
