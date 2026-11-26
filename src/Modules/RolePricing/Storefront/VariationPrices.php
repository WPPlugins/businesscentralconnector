<?php
/**
 * Variation-price cache salting (PRC-R-016).
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Storefront;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Cache\CacheGeneration;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\CandidateRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Salts WooCommerce's variation-price cache so shoppers never share a bucket.
 *
 * WooCommerce caches a variable product's price range under a hash. Left alone,
 * every shopper would read one cached range — so the first wholesale user to
 * load the product would poison the cache for the next guest, and vice versa
 * (standing risk #1). Folding the shopper's group codes, the date and the cache
 * generation into that hash keys each segment to its own cache; the specific
 * user id joins only when the shopper has customer-specific pricing anywhere in
 * the store, so a store priced purely by group still shares one cache across
 * the members of a group.
 *
 * With zero active rules the hash is left untouched, so a rule-free store
 * caches exactly like stock WooCommerce (PRC-R-016).
 */
final class VariationPrices {

	/**
	 * The key our salt is stored under inside WooCommerce's hash array.
	 *
	 * @var string
	 */
	public const SALT_KEY = 'bccentralconnector_role_pricing';

	/**
	 * Candidate lookup, built on first use.
	 *
	 * @var CandidateRepository|null
	 */
	private ?CandidateRepository $candidates = null;

	/**
	 * Wire the hash filter.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'woocommerce_get_variation_prices_hash', array( $this, 'salt_hash' ), 10, 2 );
	}

	/**
	 * Salt a variable product's price-cache hash for the current shopper.
	 *
	 * @param mixed $hash    WooCommerce's hash array for this product's price range.
	 * @param mixed $product The variable product being priced.
	 * @return mixed
	 */
	public function salt_hash( $hash, $product ) {
		if ( ! is_array( $hash ) || ! $product instanceof \WC_Product || ! ResolutionScope::in_scope() ) {
			return $hash;
		}

		// A rule-free store pays no caching penalty: the hash is stock WooCommerce.
		if ( ! $this->repository()->has_active_rules() ) {
			return $hash;
		}

		$customer_id = (int) wp_get_current_user()->ID;

		// Note: customer_has_rules() is store-wide, so a customer with any
		// contract price gets their id folded into every variable product's hash,
		// not just their contract ones — safe (never leaks), just less cache
		// sharing for that customer. Upgrade to a product-scoped check
		// (customer_has_rules_for_asset) only if that fragmentation is measured to
		// matter (root CLAUDE.md §13).
		return self::salt(
			$hash,
			PriceFilters::memberships( $customer_id ),
			wp_date( 'Y-m-d' ),
			CacheGeneration::current(),
			$customer_id,
			0 !== $customer_id && $this->repository()->customer_has_rules( $customer_id )
		);
	}

	/**
	 * Fold the shopper's segment into the cache hash.
	 *
	 * Pure: the caller supplies every signal, so the leakage guard is testable
	 * without a request. The salt is at most two group codes rather than v0.1's
	 * whole role list — smaller, and with no ordering to normalize, since each
	 * registry holds exactly one code. Smaller is *cheaper*, not safer: AC-050
	 * still has to hold in both request orders.
	 *
	 * Keys are sorted so two shoppers with the same memberships cannot land in
	 * two buckets through PHP's insertion order alone.
	 *
	 * @param array<mixed>          $hash              WooCommerce's hash array.
	 * @param array<string, string> $groups            Group code per registry (PRC-R-029).
	 * @param string                $date              Today, in the store timezone.
	 * @param int                   $generation        Current cache generation.
	 * @param int                   $customer_id       Shopper's user id, 0 for a guest.
	 * @param bool                  $customer_specific Whether the shopper has customer-specific pricing in the store (store-wide, not per product).
	 * @return array<mixed>
	 */
	public static function salt( array $hash, array $groups, string $date, int $generation, int $customer_id, bool $customer_specific ): array {
		$groups = array_filter( array_map( 'strval', $groups ), static fn( string $code ): bool => '' !== $code );
		ksort( $groups );

		$salt = array(
			'generation' => $generation,
			'date'       => $date,
			'groups'     => $groups,
		);

		if ( $customer_specific && 0 !== $customer_id ) {
			$salt['customer'] = $customer_id;
		}

		$hash[ self::SALT_KEY ] = $salt;

		return $hash;
	}

	/**
	 * The candidate repository, built once.
	 *
	 * @return CandidateRepository
	 */
	private function repository(): CandidateRepository {
		if ( null === $this->candidates ) {
			$this->candidates = new CandidateRepository();
		}

		return $this->candidates;
	}
}
