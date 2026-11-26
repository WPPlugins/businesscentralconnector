<?php
/**
 * Customer group repository.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\CustomerGroup;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Code;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes one of the two customer-group registries.
 *
 * One class, two tables: the registries are "two separate registry tables of
 * identical shape" by spec (§5.1), not by coincidence, so the registry is a
 * constructor argument rather than a second copy of this file. Everything a
 * caller does here is scoped to that one registry — which is the invariant
 * PRC-AC-018 rests on, since `GOLD` in the pricing registry and `GOLD` in the
 * line-discount registry are two unrelated groups.
 *
 * As with discount classes, a row is addressed by its numeric `id`, and found
 * by code through {@see Code::normalize()}: codes are stored normalized in a
 * binary-collated column, so a lookup is an exact match that tells `CACAK`
 * from `ČAČAK` whatever the site's collation (PRC-R-040).
 *
 * Not final: it is injected into classes the unit suite exercises, and a test
 * double is cheaper than an interface with a single implementation.
 */
class CustomerGroupRepository extends Repository {

	/**
	 * The registry this instance reads and writes.
	 *
	 * @var GroupRegistry
	 */
	private GroupRegistry $registry;

	/**
	 * Constructor.
	 *
	 * @param GroupRegistry $registry Registry to bind this repository to.
	 */
	public function __construct( GroupRegistry $registry ) {
		parent::__construct();

		$this->registry = $registry;
	}

	/**
	 * The registry this repository is bound to.
	 *
	 * @return GroupRegistry
	 */
	public function registry(): GroupRegistry {
		return $this->registry;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function table_suffix(): string {
		return $this->registry->table();
	}

	/**
	 * {@inheritDoc}
	 */
	protected function sortable_columns(): array {
		return array( 'id', 'code', 'name', 'date_created', 'date_modified' );
	}

	/**
	 * Insert a group into this registry.
	 *
	 * @param CustomerGroup $group Group to store.
	 * @return int The new row's id, or 0 on failure.
	 */
	public function create( CustomerGroup $group ): int {
		return $this->insert_row( $group->to_row() );
	}

	/**
	 * Update a group's row.
	 *
	 * @param int           $id    Row id.
	 * @param CustomerGroup $group New values.
	 * @return bool
	 */
	public function update( int $id, CustomerGroup $group ): bool {
		return $this->update_row( $id, $group->to_row() );
	}

	/**
	 * Fetch a group by id from this registry.
	 *
	 * @param int $id Row id.
	 * @return CustomerGroup|null
	 */
	public function get( int $id ): ?CustomerGroup {
		$row = $id > 0 ? $this->get_row( $id ) : null;

		return null === $row ? null : CustomerGroup::from_row( $this->registry, $row );
	}

	/**
	 * Fetch a group by code from this registry.
	 *
	 * @param string $code Group code, in any casing.
	 * @return CustomerGroup|null
	 */
	public function find( string $code ): ?CustomerGroup {
		$code = Code::normalize( $code );
		$rows = '' === $code ? array() : $this->find_rows( array( 'code' => $code ), array( 'limit' => 1 ) );

		return isset( $rows[0] ) ? CustomerGroup::from_row( $this->registry, $rows[0] ) : null;
	}

	/**
	 * Whether this registry holds a group with this code, in any casing.
	 *
	 * @param string $code Group code.
	 * @return bool
	 */
	public function exists( string $code ): bool {
		return null !== $this->find( $code );
	}

	/**
	 * Fetch this registry, optionally filtered and paged.
	 *
	 * @param array<string, mixed> $filters Optional `updated_via` and `code`.
	 * @param array<string, mixed> $args    Optional `limit`, `offset`, `orderby`, `order`, `modified_after`.
	 * @return CustomerGroup[]
	 */
	public function find_all( array $filters = array(), array $args = array() ): array {
		return array_map(
			fn( array $row ): CustomerGroup => CustomerGroup::from_row( $this->registry, $row ),
			$this->find_rows( self::where( $filters ), $args + array( 'orderby' => 'code' ) )
		);
	}

	/**
	 * Count this registry, optionally filtered.
	 *
	 * @param array<string, mixed> $filters Optional `updated_via` and `code`.
	 * @return int
	 */
	public function count( array $filters = array() ): int {
		return $this->count_rows( self::where( $filters ) );
	}

	/**
	 * The filterable columns of a read, with a code filter normalized.
	 *
	 * @param array<string, mixed> $filters Submitted filters.
	 * @return array<string, mixed>
	 */
	private static function where( array $filters ): array {
		$where = array_intersect_key( $filters, array_flip( array( 'updated_via', 'code' ) ) );

		if ( isset( $where['code'] ) ) {
			$where['code'] = Code::normalize( (string) $where['code'] );
		}

		return $where;
	}
}
