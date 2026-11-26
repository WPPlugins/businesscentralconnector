<?php
/**
 * Discount class data object.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Data;

defined( 'ABSPATH' ) || exit;

/**
 * A discount-class registry row (spec §5.1, §6.3).
 *
 * The product-side classification a discount rule can target — the counterpart
 * of a tax class or a shipping class. It is discount-only (PRC-R-022), which is
 * why v0.1's "pricing group" name was retired: it promised prices the entity
 * can never set.
 *
 * The code follows {@see Code}: stored normalized, so lookups compare it
 * exactly. The numeric `id` addresses one row; the code stays the natural key
 * a sync upserts on, and never changes once created.
 */
final class DiscountClass {

	/**
	 * Constructor.
	 *
	 * @param string      $code          Class code (normalized on write, max 20 chars).
	 * @param string      $name          Human-readable name of the class.
	 * @param Channel     $updated_via   Channel that last wrote the row.
	 * @param string|null $date_created  Creation timestamp (GMT), system-set.
	 * @param string|null $date_modified Last-write timestamp (GMT), system-set.
	 * @param int|null    $id            Row id, null until stored.
	 */
	public function __construct(
		public readonly string $code,
		public readonly string $name = '',
		public readonly Channel $updated_via = Channel::ADMIN,
		public readonly ?string $date_created = null,
		public readonly ?string $date_modified = null,
		public readonly ?int $id = null
	) {}

	/**
	 * Build a discount class from a database row.
	 *
	 * @param array<string, mixed> $row Associative database row.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		return new self(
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
