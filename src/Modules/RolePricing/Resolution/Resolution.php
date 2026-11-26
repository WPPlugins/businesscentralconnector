<?php
/**
 * Resolution result.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution;

defined( 'ABSPATH' ) || exit;

/**
 * What the engine decided, and why (spec §6.2.6).
 *
 * The per-candidate reasons are not decoration: the Price preview screen is the
 * diagnostic that verifies PRC-R-008 through PRC-R-014, so every candidate the
 * engine looked at is reported with the reason it won or lost.
 *
 * `$displayed_price` and `$net_price` are the same amount: the native sale
 * floor that once separated them is retired (PRC-R-012, D2) — a rule price
 * applies even when a native sale is lower. `$displayed_price` stays as the
 * field the storefront and the `/resolve` contract read.
 *
 * Amounts are strings at storage precision (four decimals). Rounding to the
 * store's display precision happens at the edge — where a price is handed to
 * WooCommerce or serialized for a client — never here (implementation plan D-7).
 *
 * `$is_priced` is false when no rule won *and* the asset carries no regular
 * price — a variable parent, or a product priced nowhere. The amounts then read
 * "0.0000" because that is what a missing price casts to, not because the line
 * is free: callers must treat that as "no answer" and leave WooCommerce's own
 * price untouched.
 */
final class Resolution {

	/**
	 * Constructor.
	 *
	 * @param string                           $unit_price        Winning unit price, or the native price on fallback.
	 * @param string                           $line_discount_pct Applied line discount, "0.0000" when none applies.
	 * @param string                           $net_price         Unit price after the applied discount.
	 * @param string                           $displayed_price   Price the shopper sees; the same amount as the net.
	 * @param int|null                         $price_rule_id     Winning price rule, null on native-price fallback.
	 * @param int|null                         $discount_rule_id  Winning discount rule, null when no discount applies.
	 * @param array<int, array<string, mixed>> $candidates        Every candidate looked at, with its reason.
	 * @param bool                             $is_priced         Whether an amount was resolved at all; see below.
	 */
	public function __construct(
		public readonly string $unit_price,
		public readonly string $line_discount_pct,
		public readonly string $net_price,
		public readonly string $displayed_price,
		public readonly ?int $price_rule_id,
		public readonly ?int $discount_rule_id,
		public readonly array $candidates,
		public readonly bool $is_priced = true
	) {}

	/**
	 * Whether the price came from a rule rather than the regular price.
	 *
	 * @return bool
	 */
	public function is_rule_price(): bool {
		return null !== $this->price_rule_id;
	}

	/**
	 * Whether nothing here should displace WooCommerce's own stored price.
	 *
	 * True in two cases, and every caller that writes a price back has to honour
	 * both: no rule touched the line, so the stored price stands (PRC-R-009); or
	 * there was no answer at all, where the amounts read "0.0000" because that is
	 * what a missing price casts to, not because the line is free.
	 *
	 * @return bool
	 */
	public function is_pass_through(): bool {
		return ! $this->is_priced || ( ! $this->is_rule_price() && null === $this->discount_rule_id );
	}

	/**
	 * The result as a plain array, for the REST response and the preview screen.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'unit_price'        => $this->unit_price,
			'line_discount_pct' => $this->line_discount_pct,
			'net_price'         => $this->net_price,
			'displayed_price'   => $this->displayed_price,
			'is_priced'         => $this->is_priced,
			'price_rule_id'     => $this->price_rule_id,
			'discount_rule_id'  => $this->discount_rule_id,
			'candidates'        => $this->candidates,
		);
	}
}
