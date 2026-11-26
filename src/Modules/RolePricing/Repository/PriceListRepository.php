<?php
/**
 * Price list repository.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceList;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Status;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes price lists.
 */
final class PriceListRepository extends Repository {

	/**
	 * {@inheritDoc}
	 */
	protected function table_suffix(): string {
		return 'bccentralconnector_price_lists';
	}

	/**
	 * Insert a price list, stamping the channel that created it.
	 *
	 * `owner` is added here rather than by {@see PriceList::to_row()} because
	 * that method also feeds every update, and the creating channel is written
	 * once and never again (PRC-R-019).
	 *
	 * @param PriceList $price_list List to store.
	 * @return int Inserted id, or 0 on failure.
	 */
	public function create( PriceList $price_list ): int {
		return $this->insert_row( $price_list->to_row() + array( 'owner' => $price_list->owner->value ) );
	}

	/**
	 * Update a price list.
	 *
	 * @param int       $id         Existing list id.
	 * @param PriceList $price_list New values.
	 * @return bool
	 */
	public function update( int $id, PriceList $price_list ): bool {
		return $this->update_row( $id, $price_list->to_row() );
	}

	/**
	 * Fetch a price list by id.
	 *
	 * @param int $id List id.
	 * @return PriceList|null
	 */
	public function find( int $id ): ?PriceList {
		$row = $this->get_row( $id );

		return null === $row ? null : PriceList::from_row( $row );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function sortable_columns(): array {
		return array( 'id', 'name', 'status', 'date_created', 'date_modified' );
	}

	/**
	 * Fetch price lists matching a filter.
	 *
	 * @param array<string, mixed> $filters Optional `status`, `owner` and `updated_via`, each a value or a list of values.
	 * @param array<string, mixed> $args    Optional `limit`, `offset`, `orderby`, `order`.
	 * @return PriceList[]
	 */
	public function find_all( array $filters = array(), array $args = array() ): array {
		return array_map(
			static fn( array $row ): PriceList => PriceList::from_row( $row ),
			$this->find_rows( $this->to_where( $filters ), $args )
		);
	}

	/**
	 * Count price lists matching a filter.
	 *
	 * @param array<string, mixed> $filters Optional `status`, `owner` and `updated_via`.
	 * @param array<string, mixed> $args    Optional `modified_after`.
	 * @return int
	 */
	public function count( array $filters = array(), array $args = array() ): int {
		return $this->count_rows( $this->to_where( $filters ), $args );
	}

	/**
	 * Fetch the ids of every active list.
	 *
	 * @return int[]
	 */
	public function active_ids(): array {
		return array_map(
			static fn( array $row ): int => (int) $row['id'],
			$this->find_rows( array( 'status' => Status::ACTIVE->value ) )
		);
	}

	/**
	 * Narrow a caller's filters to the columns this table actually carries.
	 *
	 * @param array<string, mixed> $filters Requested filters.
	 * @return array<string, mixed>
	 */
	private function to_where( array $filters ): array {
		return array_intersect_key( $filters, array_flip( array( 'status', 'owner', 'updated_via', 'audience_type', 'audience_value' ) ) );
	}
}
