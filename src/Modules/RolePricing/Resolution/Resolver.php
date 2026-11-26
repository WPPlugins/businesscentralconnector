<?php
/**
 * The resolution engine.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\CandidateRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Orchestrates PRC-R-002 through PRC-R-014 into one answer.
 *
 * Filter the candidates, resolve the discount, then select the price at that
 * one discount, then gate it — in that order, because PRC-R-008 ranks every
 * price candidate at the discount the shopper will actually receive, so the
 * discount has to exist before the price contest can be judged. Draft and
 * inactive rules can be *reported* (the preview's dry run) but never compete:
 * only active rules on active lists win.
 *
 * Rule prices do not compete with the store's own (PRC-R-012): when a rule
 * matches, its price applies even if the regular or an active sale price is
 * lower. The native prices are the fallback (PRC-R-009), never competitors.
 */
final class Resolver {

	/**
	 * Candidate lookup.
	 *
	 * @var CandidateRepository
	 */
	private CandidateRepository $candidates;

	/**
	 * Who/what/when/how-many filtering.
	 *
	 * @var CandidateFilter
	 */
	private CandidateFilter $filter;

	/**
	 * Price selection.
	 *
	 * @var PriceSelector
	 */
	private PriceSelector $prices;

	/**
	 * Discount selection.
	 *
	 * @var DiscountSelector
	 */
	private DiscountSelector $discounts;

	/**
	 * Constructor.
	 *
	 * @param CandidateRepository $candidates Candidate lookup.
	 * @param CandidateFilter     $filter     Candidate filtering.
	 * @param PriceSelector       $prices     Price selection.
	 * @param DiscountSelector    $discounts  Discount selection.
	 */
	public function __construct(
		CandidateRepository $candidates,
		CandidateFilter $filter,
		PriceSelector $prices,
		DiscountSelector $discounts
	) {
		$this->candidates = $candidates;
		$this->filter     = $filter;
		$this->prices     = $prices;
		$this->discounts  = $discounts;
	}

	/**
	 * Resolve one line.
	 *
	 * @param ResolutionContext $context         What is being priced, for whom.
	 * @param bool              $include_drafts  Also report draft and inactive rules (diagnostic only).
	 * @return Resolution
	 */
	public function resolve( ResolutionContext $context, bool $include_drafts = false ): Resolution {
		$codes      = CandidateFilter::audience_codes( $context );
		$candidates = $this->candidates->find_for( $context, $codes, $include_drafts );
		$reasons    = $this->filter->apply( $candidates, $context, $codes );
		$unmetered  = $this->filter->apply( $candidates, $context, $codes, true );

		$competing = array();
		$occupying = array();

		foreach ( $candidates as $key => $candidate ) {
			if ( ! $candidate->is_active() ) {
				// The preview's dry run (PRC-UI-004): reported, never competing —
				// and never occupying a discount level either.
				if ( ! isset( $reasons[ $key ] ) ) {
					$reasons[ $key ] = __( 'Would apply if activated', 'businesscentralconnector' );
				}

				continue;
			}

			if ( ! isset( $unmetered[ $key ] ) && null !== $candidate->discount_pct() ) {
				$occupying[ $key ] = $candidate;
			}

			if ( ! isset( $reasons[ $key ] ) ) {
				$competing[ $key ] = $candidate;
			}
		}

		// The discount is resolved first and independently (PRC-R-010): PRC-R-008
		// then ranks every price candidate at it.
		$discount_pool = array_filter( $competing, static fn( Candidate $candidate ): bool => null !== $candidate->discount_pct() );
		$discount      = $this->discounts->select( $discount_pool, $occupying );
		$discount_win  = null === $discount['winner'] ? null : $discount_pool[ $discount['winner'] ];
		$resolved_pct  = null === $discount_win ? 0.0 : (float) $discount_win->discount_pct();

		$price_pool = array_filter( $competing, static fn( Candidate $candidate ): bool => null !== $candidate->unit_price() );
		$price      = $this->prices->select( $price_pool, $resolved_pct );
		$winner     = null === $price['winner'] ? null : $price_pool[ $price['winner'] ];

		// The gate (PRC-R-010 tail): when a rule won the price, that rule's flag
		// governs. On the native-price fallback there is no rule to withhold it,
		// so the discount applies ungated — guests and customers alike (AC-017).
		$is_allowed = null === $winner || $winner->rule->allow_line_discount;
		$percentage = $is_allowed ? $resolved_pct : 0.0;

		if ( ! $is_allowed ) {
			$discount['winner'] = null;

			foreach ( array_keys( $discount['reasons'] ) as $key ) {
				$discount['reasons'][ $key ] = __( 'Excluded — line discounts are not allowed on this price', 'businesscentralconnector' );
			}
		}

		// A price-bearing rule reports how it fared on price; a rule that only
		// carries a discount reports how it fared on the discount. One reason per
		// row keeps the preview readable, and the winner flags carry the rest.
		$reasons += $price['reasons'] + $discount['reasons'];

		// The fallback is the store's own price: the sale price while a native
		// sale runs, otherwise the regular one (PRC-R-009). A missing regular
		// price is not a price of zero — with nothing won and nothing stored the
		// engine has no answer, and says so rather than casting "" to a free line.
		$regular    = null === $context->regular_price ? '' : trim( $context->regular_price );
		$sale       = null === $context->sale_price ? '' : trim( $context->sale_price );
		$native     = '' === $sale ? $regular : $sale;
		$is_priced  = null !== $winner || '' !== $native;
		$unit_price = null === $winner ? (float) $native : (float) $winner->unit_price();
		$net        = $unit_price * ( 1 - $percentage / 100 );

		// With no answer there is nothing to filter: a filter that returned an
		// amount here would contradict `is_priced` in the same result.
		if ( $is_priced ) {
			/**
			 * Filters the resolved net unit price.
			 *
			 * Fires after price selection and discount application, on the last
			 * amount the engine computes — the sale floor this once ran after it
			 * was retired with spec v1.0 (PRC-R-012).
			 *
			 * @since 0.2.0
			 *
			 * @param float             $net     Resolved net unit price.
			 * @param ResolutionContext $context Resolution context.
			 */
			$net = (float) apply_filters( 'bccentralconnector_role_pricing_price', $net, $context );
		}

		return new Resolution(
			unit_price: self::amount( $unit_price ),
			line_discount_pct: self::amount( $percentage ),
			net_price: self::amount( $net ),
			displayed_price: self::amount( $net ),
			price_rule_id: null === $winner ? null : $winner->rule->id,
			discount_rule_id: null === $discount['winner'] ? null : $discount_win->rule->id,
			candidates: $this->report( $candidates, $reasons, $price['winner'], $discount['winner'], $resolved_pct ),
			is_priced: $is_priced
		);
	}

	/**
	 * Shape every candidate the engine looked at for the diagnostic output.
	 *
	 * @param Candidate[]        $candidates      All candidates, keyed by position.
	 * @param array<int, string> $reasons         Reason per candidate.
	 * @param int|null           $price_winner    Key of the winning price rule.
	 * @param int|null           $discount_winner Key of the winning discount rule.
	 * @param float              $resolved_pct    The resolved discount D, which every net is reported at.
	 * @return array<int, array<string, mixed>>
	 */
	private function report( array $candidates, array $reasons, ?int $price_winner, ?int $discount_winner, float $resolved_pct = 0.0 ): array {
		$rows = array();

		foreach ( $candidates as $key => $candidate ) {
			// Reported at the resolved discount, which is what the candidates were
			// judged at (PRC-R-008) — the preview would otherwise show a ranking
			// its own numbers contradict.
			$net = $candidate->net_at( $resolved_pct );

			$rows[] = array(
				'rule_id'             => $candidate->rule->id,
				'list_id'             => $candidate->rule->list_id,
				'label'               => $candidate->label(),
				'applies_to'          => $candidate->audience_label(),
				'status'              => $candidate->rule->status->value,
				'min_quantity'        => $candidate->rule->min_quantity,
				'unit_price'          => $candidate->rule->unit_price,
				'line_discount_pct'   => $candidate->rule->line_discount_pct,
				'net'                 => null === $net ? null : self::amount( $net ),
				// The flag gates what may still apply on top of a price this rule
				// sets, so a pure discount rule reports none — null, not false, so
				// the preview shows "not applicable" rather than "withheld".
				'allow_line_discount' => $candidate->rule->defines_price() ? $candidate->rule->allow_line_discount : null,
				// A blank reason is indistinguishable from a bug on the preview
				// screen, so a rule that competed but offered nothing says so.
				'reason'              => $reasons[ $key ] ?? __( 'Excluded — defines neither a price nor a discount', 'businesscentralconnector' ),
				'is_price_winner'     => $key === $price_winner,
				'is_discount_winner'  => $key === $discount_winner,
			);
		}

		return $rows;
	}

	/**
	 * Format an amount at storage precision.
	 *
	 * Four decimals, matching the DECIMAL(19,4) columns: the engine hands on the
	 * full precision it compared at, and the edge rounds to the store's display
	 * decimals (implementation plan D-7).
	 *
	 * @param float $value Amount.
	 * @return string
	 */
	private static function amount( float $value ): string {
		return sprintf( '%.4F', $value );
	}
}
