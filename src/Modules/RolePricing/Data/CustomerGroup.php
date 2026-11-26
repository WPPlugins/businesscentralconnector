<?php
/**
 * Customer group data object.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Data;

defined( 'ABSPATH' ) || exit;

/**
 * A row of one of the two customer-group registries (spec §5.1, PRC-R-029).
 *
 * The row carries its registry because the two registries are independent
 * namespaces: `GOLD` in the pricing registry and `GOLD` in the line-discount
 * registry are two unrelated groups, and a group passed around without its
 * registry is the bug PRC-AC-018 exists to catch.
 *
 * Like a discount class, the code follows {@see Code}: stored normalized and
 * unique within its own registry. The numeric `id` addresses one row; the code
 * stays the natural key a sync upserts on, and never changes once created.
 */
final class CustomerGroup {

	/**
	 * Constructor.
	 *
	 * @param GroupRegistry $registry      Which registry the group belongs to.
	 * @param string        $code          Group code (normalized on write, max 20 chars).
	 * @param string        $name          Human-readable name of the group.
	 * @param Channel       $updated_via   Channel that last wrote the row.
	 * @param string|null   $date_created  Creation timestamp (GMT), system-set.
	 * @param string|null   $date_modified Last-write timestamp (GMT), system-set.
	 * @param int|null      $id            Row id, null until stored.
	 */
	public function __construct(
		public readonly GroupRegistry $registry,
		public readonly string $code,
		public readonly string $name = '',
		public readonly Channel $updated_via = Channel::ADMIN,
		public readonly ?string $date_created = null,
		public readonly ?string $date_modified = null,
		public readonly ?int $id = null
	) {}

	/**
	 * Build a customer group from a database row.
	 *
	 * @param GroupRegistry        $registry Registry the row was read from.
	 * @param array<string, mixed> $row      Associative database row.
	 * @return self
	 */
	public static function from_row( GroupRegistry $registry, array $row ): self {
		return new self(
			registry: $registry,
			code: (string) ( $row['code'] ?? '' ),
			name: (string) ( $row['name'] ?? '' ),
			updated_via: Channel::tryFrom( (string) ( $row['updated_via'] ?? '' ) ) ?? Channel::ADMIN,
			date_created: isset( $row['date_created'] ) ? (string) $row['date_created'] : null,
			date_modified: isset( $row['date_modified'] ) ? (string) $row['date_modified'] : null,
			id: isset( $row['id'] ) ? (int) $row['id'] : null
		);
	}

	/**
	 * Convert to a writable database row (identity and timestamps excluded).
	 *
	 * The registry is not a column: it is the table the row is written to.
	 *
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return array(
			'code'        => Code::normalize( $this->code ),
			'name'        => $this->name,
			'updated_via' => $this->updated_via->value,
		);
	}
}
