<?php
/**
 * Candidate lookup for the resolution engine.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Cache\CacheGeneration;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\AudienceType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Code;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceRule;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Status;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\TargetType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution\Candidate;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution\ResolutionContext;

defined( 'ABSPATH' ) || exit;

/**
 * The one query resolution runs: rules joined to their lists, scoped to the
 * target set and the audience set (spec §5.3).
 *
 * The target branches hit the three status indexes Install\Schema declares for
 * exactly this query — `status_target` for product and variation rules,
 * `status_class` for class rules (which key on the class code, not on
 * `target_id`), and `status_target_type` for the all-products branch, which
 * filters on the type alone.
 *
 * Not `final`: the unit suite doubles it to test the engine without a database.
 */
class CandidateRepository extends Repository {

	/**
	 * Memoized answer to {@see self::has_active_rules()} for this request.
	 *
	 * @var bool|null
	 */
	private ?bool $has_active_rules = null;

	/**
	 * Memoized answers to {@see self::customer_has_rules()}, keyed by customer id.
	 *
	 * @var array<int, bool>
	 */
	private array $customer_has_rules = array();

	/**
	 * Cache generation the two memos above were filled at.
	 *
	 * Both memos short-circuit resolution entirely, so they have to answer to the
	 * same invalidation as every other cached price (PRC-R-016): a rule written
	 * into a store that had none bumps the generation, and without this a process
	 * that outlives the write — WP-CLI, a queue worker, a whole test run — would
	 * go on reporting a rule-free store and skip resolving forever.
	 *
	 * @var int|null
	 */
	private ?int $memo_generation = null;

	/**
	 * {@inheritDoc}
	 */
	protected function table_suffix(): string {
		return 'bccentralconnector_price_rules';
	}

	/**
	 * Fetch every rule that could price this context.
	 *
	 * Scoping happens here rather than in PHP so a store with thousands of rules
	 * reads only the handful that address this product and this shopper — which
	 * is also what makes the filter step a re-check rather than the real filter.
	 *
	 * @param ResolutionContext     $context        What is being priced, for whom.
	 * @param array<string, string> $codes          Group code per registry, from CandidateFilter::audience_codes().
	 * @param bool                  $include_drafts Also return draft and inactive rules (diagnostic only).
	 * @return Candidate[]
	 */
	public function find_for( ResolutionContext $context, array $codes, bool $include_drafts = false ): array {
		$lists  = esc_sql( $this->db->prefix . 'bccentralconnector_price_lists' );
		$rules  = esc_sql( $this->table() );
		$values = array();

		$statuses = $include_drafts
			? array_column( Status::cases(), 'value' )
			: array( Status::ACTIVE->value );

		$status_in = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$values    = array_merge( $values, $statuses, $statuses );

		list( $target_clause, $target_values )     = $this->target_clause( $context );
		list( $audience_clause, $audience_values ) = $this->audience_clause( $context, $codes );

		$values = array_merge( $values, $target_values, $audience_values );

		$sql = "SELECT r.*,
				l.audience_type AS list_audience_type,
				l.audience_value AS list_audience_value,
				l.name AS list_name
			FROM `{$rules}` r
			INNER JOIN `{$lists}` l ON l.id = r.list_id
			WHERE r.status IN ({$status_in})
				AND l.status IN ({$status_in})
				AND {$target_clause}
				AND {$audience_clause}
			ORDER BY r.id ASC";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Custom module tables; identifiers are internal, every value is bound below.
		$rows = $this->db->get_results( $this->db->prepare( $sql, $values ), ARRAY_A );

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map( static fn( array $row ): Candidate => self::to_candidate( $row ), $rows );
	}

	/**
	 * Whether the store has any active rule on any active list.
	 *
	 * The variation-price salt asks this on every variable product render, so a
	 * rule-free store can be left on stock WooCommerce caching (PRC-R-016). The
	 * answer is memoized against the cache generation, so a rule written into a
	 * rule-free store invalidates it exactly as it invalidates a resolved price.
	 *
	 * @return bool
	 */
	public function has_active_rules(): bool {
		$this->expire_memos();

		if ( null !== $this->has_active_rules ) {
			return $this->has_active_rules;
		}

		$lists = esc_sql( $this->db->prefix . 'bccentralconnector_price_lists' );
		$rules = esc_sql( $this->table() );

		$sql = "SELECT 1 FROM `{$rules}` r
			INNER JOIN `{$lists}` l ON l.id = r.list_id
			WHERE r.status = %s AND l.status = %s
			LIMIT 1";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Custom module tables; identifiers are internal, values bound below.
		$found = $this->db->get_var( $this->db->prepare( $sql, Status::ACTIVE->value, Status::ACTIVE->value ) );

		$this->has_active_rules = null !== $found;

		return $this->has_active_rules;
	}

	/**
	 * Whether this customer has any customer-specific rule anywhere in the store.
	 *
	 * Store-wide, not product-scoped: it answers "does this customer have contract
	 * pricing at all", which the variation-price salt uses to decide whether to
	 * fold the customer's id into the cache key (PRC-R-016). Memoized per customer
	 * against the cache generation — the variation salt asks it on every
	 * variable-product render, and a write that changes the answer bumps.
	 *
	 * @param int $customer_id Shopper's user id.
	 * @return bool
	 */
	public function customer_has_rules( int $customer_id ): bool {
		if ( 0 === $customer_id ) {
			return false;
		}

		$this->expire_memos();

		if ( isset( $this->customer_has_rules[ $customer_id ] ) ) {
			return $this->customer_has_rules[ $customer_id ];
		}

		$lists = esc_sql( $this->db->prefix . 'bccentralconnector_price_lists' );
		$rules = esc_sql( $this->table() );

		$sql = "SELECT 1 FROM `{$rules}` r
			INNER JOIN `{$lists}` l ON l.id = r.list_id
			WHERE r.status = %s AND l.status = %s
				AND l.audience_type = %s AND l.audience_value = %s
			LIMIT 1";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Custom module tables; identifiers are internal, values bound below.
		$found = $this->db->get_var(
			$this->db->prepare( $sql, Status::ACTIVE->value, Status::ACTIVE->value, AudienceType::CUSTOMER->value, (string) $customer_id )
		);

		$this->customer_has_rules[ $customer_id ] = null !== $found;

		return $this->customer_has_rules[ $customer_id ];
	}

	/**
	 * Drop the "does this store have rules" memos when the generation moved on.
	 *
	 * @return void
	 */
	private function expire_memos(): void {
		$generation = CacheGeneration::current();

		if ( $this->memo_generation === $generation ) {
			return;
		}

		$this->memo_generation    = $generation;
		$this->has_active_rules   = null;
		$this->customer_has_rules = array();
	}

	/**
	 * The what-filter clause (PRC-R-003) and its bound values.
	 *
	 * @param ResolutionContext $context Resolution context.
	 * @return array{0: string, 1: array<int, scalar>}
	 */
	private function target_clause( ResolutionContext $context ): array {
		$branches = array( '( r.target_type = %s AND r.target_id = %d )', 'r.target_type = %s' );
		$values   = array( TargetType::PRODUCT->value, $context->product_id, TargetType::ALL_PRODUCTS->value );

		if ( 0 !== $context->variation_id ) {
			$branches[] = '( r.target_type = %s AND r.target_id = %d )';
			$values[]   = TargetType::VARIATION->value;
			$values[]   = $context->variation_id;
		}

		// Normalized here, the one place the class is bound into SQL: the column
		// is binary-collated, and the context carries the product meta as read.
		$discount_class = Code::normalize( $context->discount_class );

		if ( '' !== $discount_class ) {
			$branches[] = '( r.target_type = %s AND r.discount_class = %s )';
			$values[]   = TargetType::DISCOUNT_CLASS->value;
			$values[]   = $discount_class;
		}

		return array( '( ' . implode( ' OR ', $branches ) . ' )', $values );
	}

	/**
	 * The who-filter clause (PRC-R-002) and its bound values.
	 *
	 * A guest matches all-customers lists only; a signed-in shopper adds their
	 * own lists and, per registry, the one group they belong to. Each registry
	 * gets its own branch keyed on its own audience type, so a `GOLD` pricing
	 * membership can never reach a `GOLD` line-discount list (PRC-AC-018).
	 *
	 * @param ResolutionContext     $context Resolution context.
	 * @param array<string, string> $codes   Group code per registry.
	 * @return array{0: string, 1: array<int, scalar>}
	 */
	private function audience_clause( ResolutionContext $context, array $codes ): array {
		$branches = array( 'l.audience_type = %s' );
		$values   = array( AudienceType::ALL_CUSTOMERS->value );

		if ( 0 !== $context->customer_id ) {
			$branches[] = '( l.audience_type = %s AND l.audience_value = %s )';
			$values[]   = AudienceType::CUSTOMER->value;
			$values[]   = (string) $context->customer_id;
		}

		foreach ( GroupRegistry::cases() as $registry ) {
			$code = (string) ( $codes[ $registry->value ] ?? '' );

			if ( '' === $code ) {
				continue;
			}

			$branches[] = '( l.audience_type = %s AND l.audience_value = %s )';
			$values[]   = $registry->audience_type()->value;
			$values[]   = $code;
		}

		return array( '( ' . implode( ' OR ', $branches ) . ' )', $values );
	}

	/**
	 * Build a candidate from a joined row.
	 *
	 * @param array<string, mixed> $row Joined rule + list row.
	 * @return Candidate
	 */
	private static function to_candidate( array $row ): Candidate {
		return new Candidate(
			rule: PriceRule::from_row( $row ),
			audience_type: AudienceType::tryFrom( (string) ( $row['list_audience_type'] ?? '' ) ) ?? AudienceType::ALL_CUSTOMERS,
			audience_value: (string) ( $row['list_audience_value'] ?? '' ),
			list_name: (string) ( $row['list_name'] ?? '' )
		);
	}
}
