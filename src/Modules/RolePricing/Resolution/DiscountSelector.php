<?php
/**
 * Discount selection.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the single discount D: specificity, then level, then magnitude
 * (PRC-R-010).
 *
 * Runs *first* and independently of price selection — PRC-R-008 then ranks
 * every price candidate at the D this class returns. Whether D is finally
 * applied is the {@see Resolver}'s gate, not this class's: a discount is
 * resolved even when the winning price rule goes on to withhold it.
 *
 * Three passes, deliberately not one filtered loop:
 *
 * 1. Specificity — a variation-specific discount supersedes product-level ones,
 *    but only when it is positive: a 0% candidate displaces nothing (PRC-AC-068).
 * 2. Level occupancy — per audience, and decided by *existence*: an audience
 *    that has any active, date-matching product- or class-level rule never
 *    descends to its own all-products rules, whatever that rule's percentage or
 *    minimum quantity. That is why occupancy is judged on its own pool, taken
 *    before the quantity filter (PRC-AC-072).
 * 3. Magnitude — the highest percentage among the survivors wins; equal
 *    percentages go to PRC-R-014's tie-break, and say so.
 *
 * Target kind is deliberately not a tie-break: a discount-class discount and a
 * product-level one compete flat on percentage.
 */
final class DiscountSelector {

	/**
	 * Choose the winning discount candidate.
	 *
	 * @param Candidate[] $candidates Surviving, active, discount-bearing candidates keyed by position.
	 * @param Candidate[] $occupancy  The same candidates before the quantity filter, for level occupancy.
	 * @return array{winner: int|null, reasons: array<int, string>}
	 */
	public function select( array $candidates, array $occupancy = array() ): array {
		$reasons = array();

		if ( $this->has_positive_variation_rule( $candidates ) ) {
			foreach ( $candidates as $key => $candidate ) {
				if ( ! $candidate->is_variation_rule() ) {
					$reasons[ $key ] = __( 'Excluded — a variation-specific discount applies', 'businesscentralconnector' );
					unset( $candidates[ $key ] );
				}
			}
		}

		$occupied = $this->occupied_audiences( $occupancy );

		foreach ( $candidates as $key => $candidate ) {
			if ( $candidate->is_all_products_rule() && isset( $occupied[ $candidate->audience_key() ] ) ) {
				$reasons[ $key ] = __( 'Excluded — this audience has a more specific discount', 'businesscentralconnector' );
				unset( $candidates[ $key ] );
			}
		}

		$winner = null;

		foreach ( $candidates as $key => $candidate ) {
			if ( null === $winner ) {
				$winner = $key;
				continue;
			}

			$winner = $this->better( $candidates[ $winner ], $candidate ) ? $winner : $key;
		}

		$was_tied = false;

		foreach ( $candidates as $key => $candidate ) {
			if ( $key === $winner ) {
				continue;
			}

			// Equal percentages are decided by PRC-R-014, not by magnitude, and
			// "a higher discount won" next to an identical percentage contradicts
			// the winning row — the price contest words this case correctly.
			$tied            = $candidate->discount_pct() === $candidates[ (int) $winner ]->discount_pct();
			$was_tied        = $was_tied || $tied;
			$reasons[ $key ] = $tied
				? __( 'Excluded — a tie-break selected another rule', 'businesscentralconnector' )
				: __( 'Excluded — a higher discount won', 'businesscentralconnector' );
		}

		if ( null !== $winner ) {
			$reasons[ $winner ] = $was_tied
				? __( 'Applies — selected by tie-break', 'businesscentralconnector' )
				: __( 'Applies — highest discount', 'businesscentralconnector' );
		}

		return array(
			'winner'  => $winner,
			'reasons' => $reasons,
		);
	}

	/**
	 * Whether a variation-specific discount is on the table *and* worth having.
	 *
	 * A zero-percent variation discount is a valid, storable value that simply
	 * cannot supersede anything (PRC-R-010, D20) — reading it as specificity
	 * would silently cancel a product-level discount.
	 *
	 * @param Candidate[] $candidates Candidates.
	 * @return bool
	 */
	private function has_positive_variation_rule( array $candidates ): bool {
		foreach ( $candidates as $candidate ) {
			if ( $candidate->is_variation_rule() && (float) $candidate->discount_pct() > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The audiences whose product- or class-level discount blocks the descent.
	 *
	 * @param Candidate[] $occupancy Active, date-matching discount candidates, quantity ignored.
	 * @return array<string, true> Audience key => true.
	 */
	private function occupied_audiences( array $occupancy ): array {
		$occupied = array();

		foreach ( $occupancy as $candidate ) {
			if ( ! $candidate->is_all_products_rule() ) {
				$occupied[ $candidate->audience_key() ] = true;
			}
		}

		return $occupied;
	}

	/**
	 * Whether the incumbent beats the challenger on magnitude, then the tie-break.
	 *
	 * @param Candidate $incumbent  Current winner.
	 * @param Candidate $challenger Candidate being weighed against it.
	 * @return bool
	 */
	private function better( Candidate $incumbent, Candidate $challenger ): bool {
		$incumbent_pct  = (float) $incumbent->discount_pct();
		$challenger_pct = (float) $challenger->discount_pct();

		if ( $incumbent_pct !== $challenger_pct ) {
			return $incumbent_pct > $challenger_pct;
		}

		return PriceSelector::tie_break( $incumbent, $challenger ) <= 0;
	}
}
