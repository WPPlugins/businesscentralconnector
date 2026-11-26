<?php
/**
 * Price rule repository.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceRule;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Status;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\TargetType;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes price rules.
 */
final class PriceRuleRepository extends Repository {

	/**
	 * {@inheritDoc}
	 */
	protected function table_suffix(): string {
		return 'bccentralconnector_price_rules';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function amount_columns(): array {
		return array( 'min_quantity', 'unit_price', 'line_discount_pct' );
	}

	/**
	 * Insert a price rule, stamping the channel that created it.
	 *
	 * `owner` is added here rather than by {@see PriceRule::to_row()} because
	 * that method also feeds every update, and the creating channel is written
	 * once and never again (PRC-R-019).
	 *
	 * @param PriceRule $rule Rule to store.
	 * @return int Inserted id, or 0 on failure.
	 */
	public function create( PriceRule $rule ): int {
		return $this->insert_row( $rule->to_row() + array( 'owner' => $rule->owner->value ) );
	}

	/**
	 * Update a price rule.
	 *
	 * @param int       $id   Existing rule id.
	 * @param PriceRule $rule New values.
	 * @return bool
	 */
	public function update( int $id, PriceRule $rule ): bool {
		return $this->update_row( $id, $rule->to_row() );
	}

	/**
	 * Fetch a price rule by id.
	 *
	 * @param int $id Rule id.
	 * @return PriceRule|null
	 */
	public function find( int $id ): ?PriceRule {
		$row = $this->get_row( $id );

		return null === $row ? null : PriceRule::from_row( $row );
	}

	/**
	 * Fetch the rules of a list sharing a rule's natural key (PRC-R-026).
	 *
	 * The key is the rule's effective key — target × minimum quantity × start
	 * date — which is what the upsert addresses a row by now that the
	 * integrator's line number is gone. Amount space is deliberately *not*
	 * filtered here: the caller decides what an overlap means, because a rule
	 * defining both amounts occupies both spaces and may legitimately match two
	 * rows (D32).
	 *
	 * The narrowing runs in SQL on `list_target` — the `(list_id, target_type,
	 * target_id)` index Install\Schema carries for exactly this lookup — and the
	 * key comparison in PHP, because the key folds a discount class
	 * case-insensitively and normalizes the quantity, neither of which a `WHERE`
	 * on the stored spelling would reproduce. What reaches PHP is therefore the
	 * rules of one list against one target, not the whole list: replace mode runs
	 * this once per payload line.
	 *
	 * @param int       $list_id   Owning list id.
	 * @param PriceRule $candidate Rule whose key is being matched.
	 * @return PriceRule[] Every match, in id order; empty when the key is free.
	 */
	public function find_by_natural_key( int $list_id, PriceRule $candidate ): array {
		$rows = $this->find_rows(
			array(
				'list_id'     => $list_id,
				'target_type' => $candidate->target_type->value,
				'target_id'   => $candidate->target_id,
			),
			array( 'orderby' => 'id' )
		);

		$matches = array();
		$key     = $candidate->effective_key();

		foreach ( $rows as $row ) {
			$rule = PriceRule::from_row( $row );

			if ( $rule->effective_key() === $key ) {
				$matches[] = $rule;
			}
		}

		return $matches;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function sortable_columns(): array {
		return array( 'id', 'min_quantity', 'status', 'date_created', 'date_modified' );
	}

	/**
	 * Fetch the rules of one list.
	 *
	 * @param int                  $list_id Owning list id.
	 * @param array<string, mixed> $filters Optional `status`, a value or a list of values.
	 * @param array<string, mixed> $args    Optional `limit`, `offset`, `orderby`, `order`.
	 * @return PriceRule[]
	 */
	public function find_all_by_list( int $list_id, array $filters = array(), array $args = array() ): array {
		$where            = array_intersect_key( $filters, array_flip( array( 'status' ) ) );
		$where['list_id'] = $list_id;

		return array_map( static fn( array $row ): PriceRule => PriceRule::from_row( $row ), $this->find_rows( $where, $args ) );
	}

	/**
	 * Count the rules of one list.
	 *
	 * @param int                  $list_id Owning list id.
	 * @param array<string, mixed> $filters Optional `status`.
	 * @param array<string, mixed> $args    Optional `modified_after`.
	 * @return int
	 */
	public function count_by_list( int $list_id, array $filters = array(), array $args = array() ): int {
		$where            = array_intersect_key( $filters, array_flip( array( 'status' ) ) );
		$where['list_id'] = $list_id;

		return $this->count_rows( $where, $args );
	}

	/**
	 * Fetch the active rules that could collide with a given list's rules.
	 *
	 * Feeds PRC-R-001's cross-list check, which blocks activation, so it is
	 * scoped to the targets the list actually touches rather than sweeping the
	 * table — but it must return every candidate for those targets, since a
	 * candidate it misses is a duplicate that activates.
	 *
	 * @param int      $exclude_list_id  List whose own rules are not collisions.
	 * @param int[]    $target_ids       Product and variation ids to look for.
	 * @param string[] $discount_classes Discount-class codes to look for.
	 * @param bool     $all_products     Whether to also fetch the all-products rules.
	 * @return PriceRule[]
	 */
	public function find_active_overlaps( int $exclude_list_id, array $target_ids, array $discount_classes, bool $all_products = false ): array {
		return array_values(
			array_filter(
				$this->find_active_for( $target_ids, $discount_classes, $all_products ),
				static fn( PriceRule $rule ): bool => $rule->list_id !== $exclude_list_id
			)
		);
	}

	/**
	 * Fetch every active rule addressing one of the given targets.
	 *
	 * The duplicate check (PRC-R-001) and the product editor's B2B Pricing panel
	 * (PRC-R-037) ask the same question of the table — "which live rules speak to
	 * these products, these classes, everything?" — and differ only in what they
	 * do with the answer. A rule is active only while its list is (see
	 * ListLifecycle, which cascades every transition), so filtering on the rule's
	 * own status is enough, and a draft never reaches either caller.
	 *
	 * Note: one `IN` per target kind; a list spanning thousands of distinct
	 * products would want this paged or turned into a join.
	 *
	 * @param int[]    $target_ids       Product and variation ids to look for.
	 * @param string[] $discount_classes Discount-class codes to look for.
	 * @param bool     $all_products     Whether to also fetch the all-products rules.
	 * @return PriceRule[]
	 */
	public function find_active_for( array $target_ids, array $discount_classes, bool $all_products = false ): array {
		$rules = array();

		if ( array() !== $target_ids ) {
			$rules = $this->find_rows(
				array(
					'status'    => Status::ACTIVE->value,
					'target_id' => array_values( array_unique( $target_ids ) ),
				)
			);
		}

		if ( array() !== $discount_classes ) {
			$rules = array_merge(
				$rules,
				$this->find_rows(
					array(
						'status'         => Status::ACTIVE->value,
						'discount_class' => array_values( array_unique( $discount_classes ) ),
					)
				)
			);
		}

		// An all-products rule addresses neither a product nor a class, so the
		// two queries above cannot reach it; it is fetched by target type
		// instead, and only when the caller asked for it.
		if ( $all_products ) {
			$rules = array_merge(
				$rules,
				$this->find_rows(
					array(
						'status'      => Status::ACTIVE->value,
						'target_type' => TargetType::ALL_PRODUCTS->value,
					)
				)
			);
		}

		$found = array();

		foreach ( $rules as $row ) {
			$found[ (int) $row['id'] ] = PriceRule::from_row( $row );
		}

		return array_values( $found );
	}

	/**
	 * Count the rules that reference a discount-class code (PRC-R-023).
	 *
	 * Every status counts: a draft or inactive rule pointing at the code would
	 * be orphaned by deleting the class just as an active one would, so the
	 * deletion gate blocks on any reference.
	 *
	 * The match is exact rather than case-folded, which is safe because a rule
	 * only ever stores the spelling the registry holds — the write path resolves
	 * a submitted code through {@see DiscountClassRepository::find()} and stores
	 * the canonical `code` (PRC-R-029's case-insensitive uniqueness makes that
	 * one spelling). Pass the registry's code, not the caller's.
	 *
	 * @param string $code Discount-class code, as the registry stores it.
	 * @return int
	 */
	public function count_by_discount_class( string $code ): int {
		return $this->count_rows( array( 'discount_class' => $code ) );
	}

	/**
	 * The ids of the lists holding the rules that reference a discount-class code.
	 *
	 * Feeds the deletion gate's message (PRC-R-023) so it can name where the
	 * rules live instead of only counting them. Same every-status rule and same
	 * exact match as {@see self::count_by_discount_class()}.
	 *
	 * @param string $code Discount-class code, as the registry stores it.
	 * @return int[]
	 */
	public function list_ids_by_discount_class( string $code ): array {
		return array_values(
			array_unique(
				array_map(
					static fn( array $row ): int => (int) $row['list_id'],
					$this->find_rows( array( 'discount_class' => $code ) )
				)
			)
		);
	}

	/**
	 * Set the status of every rule in a list.
	 *
	 * A rule's status mirrors its list's (PRC-R-001), so activation and
	 * retirement cascade here rather than being applied rule by rule.
	 *
	 * @param int    $list_id Owning list id.
	 * @param Status $status  Status to apply.
	 * @return int|false Rows affected, or false on failure.
	 */
	public function set_status_by_list( int $list_id, Status $status ) {
		return $this->update_where( array( 'list_id' => $list_id ), array( 'status' => $status->value ) );
	}

	/**
	 * Set the status of named rules within a list.
	 *
	 * The scoped counterpart of {@see self::set_status_by_list()}, for the one
	 * caller that activates a selection rather than a whole list. Row by row
	 * rather than one `IN` update: the only caller is the batch endpoint, whose
	 * items are capped at 100 per request, and a bounded loop over the existing
	 * writer beats a second hand-built statement.
	 *
	 * The list id is part of every `WHERE`, so an id belonging to another list
	 * silently matches nothing instead of being restatused across the boundary.
	 *
	 * @param int    $list_id Owning list id.
	 * @param int[]  $ids     Rule ids to restatus.
	 * @param Status $status  Status to apply.
	 * @return bool Whether every write was accepted.
	 */
	public function set_status_by_ids( int $list_id, array $ids, Status $status ): bool {
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			$written = $this->update_where(
				array(
					'id'      => $id,
					'list_id' => $list_id,
				),
				array( 'status' => $status->value )
			);

			// A row already carrying the status reports zero rows affected, which
			// is not a failure: only the database's own `false` is.
			if ( false === $written ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Delete every rule of a list.
	 *
	 * @param int $list_id Owning list id.
	 * @return int|false Rows affected, or false on failure.
	 */
	public function delete_by_list( int $list_id ) {
		return $this->delete_where( array( 'list_id' => $list_id ) );
	}
}
