<?php
/**
 * Price selection.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution;

defined( 'ABSPATH' ) || exit;

/**
 * Picks the winning price: specificity first, then the lowest net (PRC-R-008).
 *
 * "Net" is the candidate's price at the one *already-resolved* discount D — the
 * discount the shopper will actually receive — and its plain unit price when it
 * disallows line discounts. Never the candidate's own discount: that was the
 * v0.1 defect, and it could knowingly choose the dearer outcome from the same
 * rules (§6.2.8). See {@see Candidate::net_at()}.
 */
final class PriceSelector {

	/**
	 * Choose the winning price candidate.
	 *
	 * @param Candidate[] $candidates   Surviving, active, price-bearing candidates keyed by position.
	 * @param float       $discount_pct The resolved discount D, as a percentage.
	 * @return array{winner: int|null, reasons: array<int, string>}
	 */
	public function select( array $candidates, float $discount_pct = 0.0 ): array {
		$reasons = array();

		// Specificity: a variation-level agreement is a more deliberate decision
		// than a product-level one, so it wins even when a product rule is cheaper.
		if ( $this->has_variation_rule( $candidates ) ) {
			foreach ( $candidates as $key => $candidate ) {
				if ( ! $candidate->is_variation_rule() ) {
					$reasons[ $key ] = __( 'Excluded — a variation-specific rule applies', 'businesscentralconnector' );
					unset( $candidates[ $key ] );
				}
			}
		}

		$winner = null;

		foreach ( $candidates as $key => $candidate ) {
			if ( null === $winner ) {
				$winner = $key;
				continue;
			}

			$winner = $this->better( $candidates[ $winner ], $candidate, $discount_pct ) ? $winner : $key;
		}

		$was_tied = false;

		foreach ( $candidates as $key => $candidate ) {
			if ( $key === $winner ) {
				continue;
			}

			$tied            = $candidate->net_at( $discount_pct ) === $candidates[ (int) $winner ]->net_at( $discount_pct );
			$was_tied        = $was_tied || $tied;
			$reasons[ $key ] = $tied
				? __( 'Excluded — a tie-break selected another rule', 'businesscentralconnector' )
				: __( 'Excluded — a lower net amount won', 'businesscentralconnector' );
		}

		if ( null !== $winner ) {
			// Saying "lowest net" when an equal net was on the table contradicts
			// the losing row next to it, which correctly names the tie-break.
			$reasons[ $winner ] = $was_tied
				? __( 'Winner — selected by tie-break', 'businesscentralconnector' )
				: __( 'Winner — lowest net amount', 'businesscentralconnector' );
		}

		return array(
			'winner'  => $winner,
			'reasons' => $reasons,
		);
	}

	/**
	 * The deterministic tie-break of PRC-R-014: earliest created wins.
	 *
	 * Two steps, and nothing else participates. The integrator-key steps of the
	 * superseded plan decision D-8 went with the columns they sorted on
	 * (Segment 16); the allow-flag steps went with spec v1.0, which says plainly
	 * that allow flags do not make a candidate preferable — they only gate the
	 * discount on whichever rule wins (PRC-AC-019).
	 *
	 * @param Candidate $a First candidate.
	 * @param Candidate $b Second candidate.
	 * @return int Negative when $a sorts first, positive when $b does.
	 */
	public static function tie_break( Candidate $a, Candidate $b ): int {
		$steps = array(
			$a->rule->list_id - $b->rule->list_id,
			(int) $a->rule->id - (int) $b->rule->id,
		);

		foreach ( $steps as $step ) {
			if ( 0 !== $step ) {
				return $step;
			}
		}

		return 0;
	}

	/**
	 * Whether any candidate is variation-specific.
	 *
	 * @param Candidate[] $candidates Candidates.
	 * @return bool
	 */
	private function has_variation_rule( array $candidates ): bool {
		foreach ( $candidates as $candidate ) {
			if ( $candidate->is_variation_rule() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the incumbent beats the challenger.
	 *
	 * Nets are compared at full precision (implementation plan D-7): two amounts
	 * differing in the fifth decimal are different candidates, not a tie, and
	 * rounding happens only where a price is handed to WooCommerce.
	 *
	 * @param Candidate $incumbent    Current winner.
	 * @param Candidate $challenger   Candidate being weighed against it.
	 * @param float     $discount_pct The resolved discount D, as a percentage.
	 * @return bool
	 */
	private function better( Candidate $incumbent, Candidate $challenger, float $discount_pct ): bool {
		$incumbent_net  = (float) $incumbent->net_at( $discount_pct );
		$challenger_net = (float) $challenger->net_at( $discount_pct );

		if ( $incumbent_net !== $challenger_net ) {
			return $incumbent_net < $challenger_net;
		}

		return self::tie_break( $incumbent, $challenger ) <= 0;
	}
}
