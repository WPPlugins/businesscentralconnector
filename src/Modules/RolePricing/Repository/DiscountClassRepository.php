<?php
/**
 * Discount class repository.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\DiscountClass;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Code;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the discount-class registry.
 *
 * A row is addressed by its numeric `id`, and found by code through {@see
 * Code::normalize()}: codes are stored normalized in a binary-collated column,
 * so a lookup is an exact match that ignores case but not accents — `CACAK`
 * and `ČAČAK` stay two classes whatever the site's collation (PRC-R-040).
 *
 * Not final, unlike its sibling repositories: it is the one repository injected
 * into a class the unit suite exercises ({@see
 * \Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\RuleValidator}), and a test
 * double is cheaper than an interface with a single implementation.
 */
class DiscountClassRepository extends Repository {

	/**
	 * {@inheritDoc}
	 */
	protected function table_suffix(): string {
		return 'bccentralconnector_discount_classes';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function sortable_columns(): array {
		return array( 'id', 'code', 'name', 'date_created', 'date_modified' );
	}

	/**
	 * Insert a discount class.
	 *
	 * @param DiscountClass $discount_class Class to store.
	 * @return int The new row's id, or 0 on failure.
	 */
	public function create( DiscountClass $discount_class ): int {
		return $this->insert_row( $discount_class->to_row() );
	}

	/**
	 * Update a discount class's row.
	 *
	 * @param int           $id             Row id.
	 * @param DiscountClass $discount_class New values.
	 * @return bool
	 */
	public function update( int $id, DiscountClass $discount_class ): bool {
		return $this->update_row( $id, $discount_class->to_row() );
	}

	/**
	 * Fetch a discount class by id.
	 *
	 * @param int $id Row id.
	 * @return DiscountClass|null
	 */
	public function get( int $id ): ?DiscountClass {
		$row = $id > 0 ? $this->get_row( $id ) : null;

		return null === $row ? null : DiscountClass::from_row( $row );
	}

	/**
	 * Fetch a discount class by code, in any casing.
	 *
	 * @param string $code Class code.
	 * @return DiscountClass|null
	 */
	public function find( string $code ): ?DiscountClass {
		$code = Code::normalize( $code );
		$rows = '' === $code ? array() : $this->find_rows( array( 'code' => $code ), array( 'limit' => 1 ) );

		return isset( $rows[0] ) ? DiscountClass::from_row( $rows[0] ) : null;
	}

	/**
	 * Whether a class with this code exists, in any casing.
	 *
	 * @param string $code Class code.
	 * @return bool
	 */
	public function exists( string $code ): bool {
		return null !== $this->find( $code );
	}

	/**
	 * Fetch the registry, optionally filtered and paged.
	 *
	 * The registry is small (a store keeps a handful of class codes), so the
	 * default is every row ordered by code — no `limit` in `$args` means no
	 * LIMIT clause. `$args` still threads through for the API's paged reads.
	 *
	 * @param array<string, mixed> $filters Optional `updated_via` and `code`.
	 * @param array<string, mixed> $args    Optional `limit`, `offset`, `orderby`, `order`, `modified_after`.
	 * @return DiscountClass[]
	 */
	public function find_all( array $filters = array(), array $args = array() ): array {
		return array_map(
			static fn( array $row ): DiscountClass => DiscountClass::from_row( $row ),
			$this->find_rows( self::where( $filters ), $args + array( 'orderby' => 'code' ) )
		);
	}

	/**
	 * Count the registry, optionally filtered.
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
