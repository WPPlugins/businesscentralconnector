<?php
/**
 * Price list data object.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Data;

defined( 'ABSPATH' ) || exit;

/**
 * A price list row (spec §5.1).
 *
 * Plain data: no WordPress calls live in this namespace, which is what keeps
 * the resolution engine unit-testable without a WordPress bootstrap.
 */
final class PriceList {

	/**
	 * Constructor.
	 *
	 * @param string       $name                Human-readable name of the list.
	 * @param Channel      $updated_via         Channel that last wrote the row.
	 * @param Channel      $owner               Channel that created the row; never rewritten.
	 * @param AudienceType $audience_type       Who the list's rules apply to.
	 * @param string       $audience_value      User id or group code, empty for all customers.
	 * @param AmountType   $amount_type         Default amount kind its rules inherit.
	 * @param string|null  $date_start          Inclusive start bound (Y-m-d), null for open.
	 * @param string|null  $date_end            Inclusive end bound (Y-m-d), null for open.
	 * @param bool         $allow_line_discount Whether line discounts may apply.
	 * @param Status       $status              Lifecycle state.
	 * @param int|null     $id                  Row id, null before insert.
	 * @param string|null  $date_created        Creation timestamp (GMT), system-set.
	 * @param string|null  $date_modified       Last-write timestamp (GMT), system-set.
	 */
	public function __construct(
		public readonly string $name,
		public readonly Channel $updated_via = Channel::ADMIN,
		public readonly Channel $owner = Channel::ADMIN,
		public readonly AudienceType $audience_type = AudienceType::ALL_CUSTOMERS,
		public readonly string $audience_value = '',
		public readonly AmountType $amount_type = AmountType::PRICE,
		public readonly ?string $date_start = null,
		public readonly ?string $date_end = null,
		public readonly bool $allow_line_discount = true,
		public readonly Status $status = Status::DRAFT,
		public readonly ?int $id = null,
		public readonly ?string $date_created = null,
		public readonly ?string $date_modified = null
	) {}

	/**
	 * The customer-group registry this list's audience names, or null.
	 *
	 * The registry is what constrains the list's amount space (PRC-R-029): a
	 * pricing-group list defines prices only, a line-discount-group list
	 * discounts only.
	 *
	 * @return GroupRegistry|null
	 */
	public function audience_registry(): ?GroupRegistry {
		return $this->audience_type->registry();
	}

	/**
	 * The audience as a comparison key (PRC-R-001).
	 *
	 * Two rules only collide when their lists address the same shoppers, and
	 * audience lives here rather than on the rule, so the duplicate checker
	 * reads it through this. The value is normalized because a group code is
	 * unique regardless of case (PRC-R-040): `WHOLESALE` and `wholesale` are one
	 * audience written two ways and must key together. A customer audience
	 * carries a numeric user id, which normalizing leaves alone.
	 *
	 * @return string
	 */
	public function audience_key(): string {
		return $this->audience_type->value . '|' . Code::normalize( $this->audience_value );
	}

	/**
	 * Build a price list from a database row.
	 *
	 * Unknown enum values fall back to the column default rather than throwing:
	 * a hand-edited row must not fatal the storefront.
	 *
	 * @param array<string, mixed> $row Associative database row.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		return new self(
			name: (string) ( $row['name'] ?? '' ),
			updated_via: Channel::tryFrom( (string) ( $row['updated_via'] ?? '' ) ) ?? Channel::ADMIN,
			owner: Channel::tryFrom( (string) ( $row['owner'] ?? '' ) ) ?? Channel::ADMIN,
			audience_type: AudienceType::tryFrom( (string) ( $row['audience_type'] ?? '' ) ) ?? AudienceType::ALL_CUSTOMERS,
			audience_value: (string) ( $row['audience_value'] ?? '' ),
			amount_type: AmountType::tryFrom( (string) ( $row['amount_type'] ?? '' ) ) ?? AmountType::PRICE,
			date_start: isset( $row['date_start'] ) ? (string) $row['date_start'] : null,
			date_end: isset( $row['date_end'] ) ? (string) $row['date_end'] : null,
			allow_line_discount: (bool) ( $row['allow_line_discount'] ?? true ),
			status: Status::tryFrom( (string) ( $row['status'] ?? '' ) ) ?? Status::DRAFT,
			id: isset( $row['id'] ) ? (int) $row['id'] : null,
			date_created: isset( $row['date_created'] ) ? (string) $row['date_created'] : null,
			date_modified: isset( $row['date_modified'] ) ? (string) $row['date_modified'] : null
		);
	}

	/**
	 * Convert to a writable database row.
	 *
	 * Identity, the timestamps and `owner` are all excluded, for one reason: an
	 * update writes exactly the columns this returns, and `owner` is stamped
	 * once at creation and immutable afterwards (PRC-R-019). Leaving it out is
	 * what makes rewriting it structurally impossible rather than merely
	 * against the rules — the insert path adds it back explicitly (see
	 * {@see \Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceListRepository::create()}).
	 *
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return array(
			'updated_via'         => $this->updated_via->value,
			'name'                => $this->name,
			'audience_type'       => $this->audience_type->value,
			// A group code is stored normalized whoever writes it: the column is
			// binary-collated and matched exactly (PRC-R-040).
			'audience_value'      => null === $this->audience_registry() ? $this->audience_value : Code::normalize( $this->audience_value ),
			'amount_type'         => $this->amount_type->value,
			'date_start'          => $this->date_start,
			'date_end'            => $this->date_end,
			'allow_line_discount' => $this->allow_line_discount ? 1 : 0,
			'status'              => $this->status->value,
		);
	}
}
