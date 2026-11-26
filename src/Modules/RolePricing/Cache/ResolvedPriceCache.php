<?php
/**
 * Per-request resolved-price memo (PRC-R-016).
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Cache;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution\Resolution;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution\ResolutionContext;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves each context at most once per request.
 *
 * A single shop-loop card reads a product's price, its sale flag and its price
 * HTML, each of which triggers a getter filter — without a memo the engine
 * would run several times for one card. One instance is shared between the
 * storefront price filters and (from Segment 6) cart pricing, so both reuse the
 * same answer within a request.
 *
 * The key folds in the cache generation, so a write's bump makes every prior
 * entry unreachable. It is deliberately request-scoped, not a persistent object
 * cache: a resolution also depends on the product's own regular and sale
 * prices, which a plain product edit changes without bumping the generation, so
 * a cross-request cache would need its own product-save invalidation to stay
 * correct. Until that is measured to matter (root CLAUDE.md §13), the
 * per-request memo is enough — every acceptance criterion turns on rule writes,
 * which do bump the generation.
 *
 * @phpstan-type Resolver callable(): Resolution
 */
final class ResolvedPriceCache {

	/**
	 * Resolutions kept for the duration of the request, keyed by context.
	 *
	 * @var array<string, Resolution>
	 */
	private array $memo = array();

	/**
	 * Return the resolution for this context, running the engine only on a miss.
	 *
	 * @param ResolutionContext $context    What is being priced, for whom.
	 * @param int               $generation Current cache generation.
	 * @param callable          $resolve    Produces the resolution on a miss.
	 * @return Resolution
	 */
	public function remember( ResolutionContext $context, int $generation, callable $resolve ): Resolution {
		$key = self::key( $context, $generation );

		if ( ! isset( $this->memo[ $key ] ) ) {
			$this->memo[ $key ] = $resolve();
		}

		return $this->memo[ $key ];
	}

	/**
	 * A stable cache key for a context at a generation.
	 *
	 * Fields that can vary between contexts within a request are folded in. The
	 * shopper is their two group codes, one per registry, and each is folded in
	 * its own position: the same code in the two registries names two unrelated
	 * groups, so concatenating them would let a pricing-group shopper read a
	 * line-discount shopper's memo (PRC-AC-018).
	 *
	 * @param ResolutionContext $context    Resolution context.
	 * @param int               $generation Current cache generation.
	 * @return string
	 */
	public static function key( ResolutionContext $context, int $generation ): string {
		return implode(
			'|',
			array(
				$generation,
				$context->product_id,
				$context->variation_id,
				$context->customer_id,
				$context->pricing_group,
				$context->line_discount_group,
				$context->quantity,
				$context->date,
			)
		);
	}
}
