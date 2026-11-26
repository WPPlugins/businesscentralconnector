<?php
/**
 * Rule copying from another price list.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Authoring;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceList;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceRule;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\TargetType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceRuleRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Expands another list's rules into candidates for this one (PRC-R-034).
 *
 * A copy is an authoring convenience, not a link: nothing on the copied rule
 * remembers where it came from, and no column is added to record it. What
 * carries over is the rule's own target, amounts and minimum quantity; what does
 * *not* carry over is the source header's dates and allow-line-discount default,
 * which the destination header replaces — that re-inheritance is what makes the
 * copy mean what its new list says rather than what its old one said. It happens
 * by omission: {@see RuleWriter} sends no dates and no flag, so the write path's
 * own {@see PriceRule::defaults_from()} supplies the destination's.
 *
 * Like {@see RuleGenerator}, this class only decides what to write.
 */
final class RuleCopier {

	/**
	 * Price rule storage.
	 *
	 * @var PriceRuleRepository
	 */
	private PriceRuleRepository $rules;

	/**
	 * Constructor.
	 *
	 * @param PriceRuleRepository $rules Price rule storage.
	 */
	public function __construct( PriceRuleRepository $rules ) {
		$this->rules = $rules;
	}

	/**
	 * Expand a source list's rules into candidates for the destination.
	 *
	 * @param PriceList            $destination    Open list the rules are copied into.
	 * @param int                  $source_list_id List to copy from, in any status.
	 * @param array<string, mixed> $options        `factor`, `rounding`, and the optional `target_types`, `products` and `classes` narrowing.
	 * @return array<int, array<string, mixed>> Candidates in {@see RuleWriter} shape.
	 */
	public function candidates( PriceList $destination, int $source_list_id, array $options ): array {
		$candidates = array();

		foreach ( $this->rules->find_all_by_list( $source_list_id ) as $rule ) {
			if ( ! $this->selected( $rule, $options ) ) {
				continue;
			}

			$candidates[] = $this->candidate( $destination, $rule, $options );
		}

		return $candidates;
	}

	/**
	 * Whether the optional narrowing keeps this source rule.
	 *
	 * Target kind narrows independently; naming products or classes narrows to
	 * what those rules address, either kind counting — an admin who names a
	 * product and a class wants both, not the empty intersection.
	 *
	 * @param PriceRule            $rule    Source rule.
	 * @param array<string, mixed> $options Narrowing options.
	 * @return bool
	 */
	private function selected( PriceRule $rule, array $options ): bool {
		$types = array_filter( array_map( 'strval', (array) ( $options['target_types'] ?? array() ) ) );

		if ( array() !== $types && ! in_array( $rule->target_type->value, $types, true ) ) {
			return false;
		}

		$products = array_map( 'intval', (array) ( $options['products'] ?? array() ) );
		$classes  = array_filter( array_map( 'strval', (array) ( $options['classes'] ?? array() ) ) );

		if ( array() === $products && array() === $classes ) {
			return true;
		}

		if ( in_array( $rule->target_id, $products, true ) && 0 !== $rule->target_id ) {
			return true;
		}

		return '' !== $rule->discount_class && in_array( $rule->discount_class, $classes, true );
	}

	/**
	 * One copied rule, or the reason the destination cannot carry it.
	 *
	 * @param PriceList            $destination Destination list.
	 * @param PriceRule            $rule        Source rule.
	 * @param array<string, mixed> $options     Copy options.
	 * @return array<string, mixed>
	 */
	private function candidate( PriceList $destination, PriceRule $rule, array $options ): array {
		$label   = $this->label( $rule );
		$refused = $this->refused_by_audience( $destination, $rule );

		if ( '' !== $refused ) {
			return array(
				'label' => $label,
				'skip'  => $refused,
			);
		}

		$fields = array(
			'target_type'    => $rule->target_type->value,
			'target_id'      => $rule->target_id,
			'discount_class' => $rule->discount_class,
			'amount_type'    => $rule->amount_type->value,
			'min_quantity'   => $rule->min_quantity,
		);

		// The factor multiplies unit prices only. A copied percentage is carried
		// verbatim: scaling "10%" by 0.9 would mean 9%, which is a different
		// commercial term, not the same term at a different price.
		if ( null !== $rule->unit_price ) {
			$fields['unit_price'] = Rounding::apply( $rule->unit_price, (string) $options['factor'], (string) $options['rounding'] );
		}

		if ( null !== $rule->line_discount_pct ) {
			$fields['line_discount_pct'] = $rule->line_discount_pct;
		}

		return array(
			'label'  => $label,
			'fields' => $fields,
		);
	}

	/**
	 * Why the destination's audience cannot carry this rule, if it cannot.
	 *
	 * The same constraint the write path enforces (PRC-R-029), applied here so
	 * the refusal is reported per row alongside the duplicates instead of
	 * arriving as a wall of identical validation errors.
	 *
	 * @param PriceList $destination Destination list.
	 * @param PriceRule $rule        Source rule.
	 * @return string Empty when the destination can carry it.
	 */
	private function refused_by_audience( PriceList $destination, PriceRule $rule ): string {
		$registry = $destination->audience_registry();

		if ( GroupRegistry::PRICING === $registry && $rule->defines_discount() ) {
			return __( 'this list carries prices only', 'businesscentralconnector' );
		}

		if ( GroupRegistry::LINE_DISCOUNT === $registry && $rule->defines_price() ) {
			return __( 'this list carries discounts only', 'businesscentralconnector' );
		}

		return '';
	}

	/**
	 * How a source rule is named in the result summary.
	 *
	 * @param PriceRule $rule Source rule.
	 * @return string
	 */
	private function label( PriceRule $rule ): string {
		/* translators: 1: what the rule applies to, 2: source price rule id. */
		return sprintf( __( '%1$s (rule #%2$d)', 'businesscentralconnector' ), $this->target_label( $rule ), (int) $rule->id );
	}

	/**
	 * A short description of what a rule applies to.
	 *
	 * @param PriceRule $rule Source rule.
	 * @return string
	 */
	private function target_label( PriceRule $rule ): string {
		if ( TargetType::DISCOUNT_CLASS === $rule->target_type ) {
			/* translators: %s: discount-class code. */
			return sprintf( __( 'Class: %s', 'businesscentralconnector' ), $rule->discount_class );
		}

		if ( TargetType::ALL_PRODUCTS === $rule->target_type ) {
			return __( 'All products', 'businesscentralconnector' );
		}

		if ( TargetType::VARIATION === $rule->target_type ) {
			/* translators: %d: variation id. */
			return sprintf( __( 'Variation #%d', 'businesscentralconnector' ), $rule->target_id );
		}

		/* translators: %d: product id. */
		return sprintf( __( 'Product #%d', 'businesscentralconnector' ), $rule->target_id );
	}
}
