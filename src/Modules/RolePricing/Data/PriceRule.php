<?php
/**
 * Price rule data object.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Data;

defined( 'ABSPATH' ) || exit;

/**
 * A price rule row (spec §5.1).
 *
 * Amounts are carried as strings so no float rounding happens before the
 * resolution engine compares candidates (implementation plan D-7).
 */
final class PriceRule {

	/**
	 * Constructor.
	 *
	 * @param int         $list_id             Owning price list id.
	 * @param TargetType  $target_type         What the rule prices.
	 * @param int         $target_id           Product or variation id, 0 for broad targets.
	 * @param string      $discount_class      Discount-class code, empty unless the target is a class.
	 * @param Channel     $updated_via         Channel that last wrote the row.
	 * @param Channel     $owner               Channel that created the row; never rewritten.
	 * @param string      $min_quantity        Quantity at or above which the rule applies.
	 * @param string|null $date_start          Inclusive start bound (Y-m-d), null for open.
	 * @param string|null $date_end            Inclusive end bound (Y-m-d), null for open.
	 * @param AmountType  $amount_type         What the rule defines.
	 * @param string|null $unit_price          Unit price in store currency.
	 * @param string|null $line_discount_pct   Line-discount percentage.
	 * @param bool        $allow_line_discount Whether line discounts may apply to this price.
	 * @param Status      $status              Lifecycle state.
	 * @param int|null    $id                  Row id, null before insert.
	 * @param string|null $date_created        Creation timestamp (GMT), system-set.
	 * @param string|null $date_modified       Last-write timestamp (GMT), system-set.
	 */
	public function __construct(
		public readonly int $list_id,
		public readonly TargetType $target_type = TargetType::PRODUCT,
		public readonly int $target_id = 0,
		public readonly string $discount_class = '',
		public readonly Channel $updated_via = Channel::ADMIN,
		public readonly Channel $owner = Channel::ADMIN,
		public readonly string $min_quantity = '0',
		public readonly ?string $date_start = null,
		public readonly ?string $date_end = null,
		public readonly AmountType $amount_type = AmountType::PRICE,
		public readonly ?string $unit_price = null,
		public readonly ?string $line_discount_pct = null,
		public readonly bool $allow_line_discount = true,
		public readonly Status $status = Status::DRAFT,
		public readonly ?int $id = null,
		public readonly ?string $date_created = null,
		public readonly ?string $date_modified = null
	) {}

	/**
	 * The list-header values a rule inherits when it does not state its own.
	 *
	 * Inheritance is applied once, at write time, rather than on every read:
	 * the rule columns are `NOT NULL DEFAULT` (see Install\Schema), so a stored
	 * rule has no "unset" state left to inherit from afterwards. Seeding the
	 * row on create makes the stored row the *effective* row, which is what
	 * lets the duplicate checker and the resolution engine read rules directly
	 * with no merge step.
	 *
	 * Audience is deliberately absent: it is a property of the price list, not
	 * of the rule (spec §5.1), so a rule always applies to whoever its list
	 * targets. There is no rule-level audience to seed or override.
	 *
	 * @param PriceList $price_list Owning price list.
	 * @return array<string, mixed>
	 */
	public static function defaults_from( PriceList $price_list ): array {
		return array(
			'amount_type'         => $price_list->amount_type->value,
			'date_start'          => $price_list->date_start,
			'date_end'            => $price_list->date_end,
			'allow_line_discount' => $price_list->allow_line_discount,
		);
	}

	/**
	 * The fields that make two rules collide (spec PRC-R-001).
	 *
	 * Audience × what × minimum quantity × start date, computed after
	 * list-header inheritance — which, per {@see self::defaults_from()}, is
	 * already baked into the stored row. The end date is deliberately absent:
	 * two rules sharing a start date collide however their windows end
	 * (PRC-AC-005). A variation is deliberately distinct from its product
	 * because `target_type` is part of the key.
	 *
	 * Audience is a property of the price list, so the rule cannot supply it —
	 * the caller reads it off the owning list with
	 * {@see PriceList::audience_key()} and passes it in. Within one list it is
	 * constant and may be omitted; across lists it is load-bearing, because
	 * PRC-R-001's cross-list check *blocks* activation and two lists pricing
	 * the same product for different audiences are not duplicates at all. (The
	 * 2026-07-22 note that dropped audience from this key reasoned about a
	 * non-blocking warning, where an over-wide key only over-reported. That
	 * reasoning does not survive the check becoming blocking.)
	 *
	 * The discount class folds in through its case-insensitive key, so `Chairs`
	 * and `CHAIRS` — the same class written two ways — collide rather than
	 * keying into two buckets.
	 *
	 * Both addressing fields are folded in, which only works because
	 * `RuleValidator::check_target_shape()` guarantees at most one of them is
	 * ever set: a rule carrying the other would key into a bucket of its own and
	 * stop colliding with the rule it duplicates. Do not relax that check
	 * without first taking the unused field out of this key.
	 *
	 * @param string $audience_key Owning list's audience key; omit within one list.
	 * @return string
	 */
	public function effective_key( string $audience_key = '' ): string {
		return implode(
			'|',
			array(
				$audience_key,
				$this->target_type->value,
				(string) $this->target_id,
				Code::normalize( $this->discount_class ),
				$this->normalized_quantity(),
				(string) $this->date_start,
			)
		);
	}

	/**
	 * The minimum quantity as a canonical decimal string.
	 *
	 * `min_quantity` is `DECIMAL(19,4)`, which holds more significant digits
	 * than a float, so normalizing through one is not safe in a key that drives
	 * duplicate detection: `999999999999999.9999` and `1000000000000000.0000`
	 * both cast to the same double and stringify to `1.0E+15`, making two
	 * genuinely different tiers collide. Trailing zeros are stripped instead, so
	 * `10` and `10.0000` — the same tier written two ways — still agree.
	 *
	 * The trim only runs when there is a decimal point: `rtrim( '10', '0' )` is
	 * `'1'`, which would turn the missed-collision bug into a much worse one.
	 *
	 * @return string
	 */
	private function normalized_quantity(): string {
		$quantity = ltrim( $this->min_quantity, '+' );

		if ( str_contains( $quantity, '.' ) ) {
			$quantity = rtrim( rtrim( $quantity, '0' ), '.' );
		}

		if ( '' === $quantity || '-' === $quantity || '-0' === $quantity ) {
			return '0';
		}

		return $quantity;
	}

	/**
	 * Whether this rule occupies the price amount space (PRC-R-001).
	 *
	 * @return bool
	 */
	public function defines_price(): bool {
		return AmountType::PRICE === $this->amount_type || AmountType::BOTH === $this->amount_type;
	}

	/**
	 * Whether this rule occupies the discount amount space (PRC-R-001).
	 *
	 * @return bool
	 */
	public function defines_discount(): bool {
		return AmountType::DISCOUNT === $this->amount_type || AmountType::BOTH === $this->amount_type;
	}

	/**
	 * Build a price rule from a database row.
	 *
	 * @param array<string, mixed> $row Associative database row.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		return new self(
			list_id: (int) ( $row['list_id'] ?? 0 ),
			target_type: TargetType::tryFrom( (string) ( $row['target_type'] ?? '' ) ) ?? TargetType::PRODUCT,
			target_id: (int) ( $row['target_id'] ?? 0 ),
			discount_class: (string) ( $row['discount_class'] ?? '' ),
			updated_via: Channel::tryFrom( (string) ( $row['updated_via'] ?? '' ) ) ?? Channel::ADMIN,
			owner: Channel::tryFrom( (string) ( $row['owner'] ?? '' ) ) ?? Channel::ADMIN,
			min_quantity: (string) ( $row['min_quantity'] ?? '0' ),
			date_start: isset( $row['date_start'] ) ? (string) $row['date_start'] : null,
			date_end: isset( $row['date_end'] ) ? (string) $row['date_end'] : null,
			amount_type: AmountType::tryFrom( (string) ( $row['amount_type'] ?? '' ) ) ?? AmountType::PRICE,
			unit_price: isset( $row['unit_price'] ) ? (string) $row['unit_price'] : null,
			line_discount_pct: isset( $row['line_discount_pct'] ) ? (string) $row['line_discount_pct'] : null,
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
	 * `owner` is excluded for the same reason as on the price list: an update
	 * writes exactly these columns, and the creating channel is immutable
	 * (PRC-R-019). The insert path adds it back explicitly.
	 *
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return array(
			'list_id'             => $this->list_id,
			'updated_via'         => $this->updated_via->value,
			'target_type'         => $this->target_type->value,
			'target_id'           => $this->target_id,
			// Stored normalized whoever writes it: the column is binary-collated
			// and matched exactly (PRC-R-040).
			'discount_class'      => Code::normalize( $this->discount_class ),
			'min_quantity'        => $this->min_quantity,
			'date_start'          => $this->date_start,
			'date_end'            => $this->date_end,
			'amount_type'         => $this->amount_type->value,
			'unit_price'          => $this->unit_price,
			'line_discount_pct'   => $this->line_discount_pct,
			'allow_line_discount' => $this->allow_line_discount ? 1 : 0,
			'status'              => $this->status->value,
		);
	}
}
