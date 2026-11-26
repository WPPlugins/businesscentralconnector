<?php
/**
 * Duplicate-rule detection.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceRule;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the rule collisions that block an activation (PRC-R-001).
 *
 * Two rules collide when they share an effective key — audience × target ×
 * minimum quantity × start date, the first read off the owning list and the
 * rest baked into the stored row by {@see PriceRule::defaults_from()} — *and*
 * occupy the same amount space. Price rules collide only with price rules and
 * discount rules only with discount rules; a rule defining both occupies both
 * spaces. A price rule and a discount rule on the same tuple compose by design
 * and are never duplicates.
 *
 * Every collision blocks, wherever it lives: inside the list being activated or
 * against any other active list, and whatever the amounts say. Amounts are not
 * compared at all — v0.1's "identical amounts are fine" allowance and its
 * warn-but-never-block treatment of cross-list overlap were both retired by
 * spec v1.0 (D12), because a duplicate key is an authoring error the connected
 * system could not represent either.
 *
 * Deliberately free of database access: the caller supplies the rules under
 * test, the rules around them and the audience of each list, so the whole
 * comparator is unit-testable without a WordPress bootstrap.
 */
final class DuplicateChecker {

	/**
	 * The price amount space.
	 *
	 * @var string
	 */
	public const SPACE_PRICE = 'price';

	/**
	 * The discount amount space.
	 *
	 * @var string
	 */
	public const SPACE_DISCOUNT = 'discount';

	/**
	 * Compare a set of rules against each other and against the rules around them.
	 *
	 * `$rules` are the subjects: a bucket is reported only if one of them is in
	 * it, so a collision between two `$context` rules alone is not this call's
	 * business. Activation passes its whole list as subjects and its neighbours'
	 * active rules as context; a single-rule write passes the one rule and gets
	 * the rest of its own list as context too.
	 *
	 * `$audiences` maps a list id to its audience key
	 * ({@see \Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceList::audience_key()}).
	 * A list missing from the map keys on the empty string, which is safe only
	 * when *every* rule in the call belongs to one list — the within-list case,
	 * where audience is constant and cannot distinguish two rules. Any call
	 * whose context reaches another list must supply the map.
	 *
	 * @param PriceRule[]        $rules     Rules under test.
	 * @param PriceRule[]        $context   Rules to compare against but never report alone.
	 * @param array<int, string> $audiences List id => audience key.
	 * @return array<int, array<string, mixed>> Conflicts, empty when the set activates.
	 */
	public function check( array $rules, array $context = array(), array $audiences = array() ): array {
		$buckets   = $this->bucket( $rules, $audiences );
		$elsewhere = $this->bucket( $context, $audiences );
		$conflicts = array();

		foreach ( $buckets as $id => $bucket ) {
			// Merged, not compared side by side: a rule duplicated inside the
			// list and a rule duplicating another list's are the same defect
			// and the author needs to see every row involved at once.
			$colliding = array_merge( $bucket, $elsewhere[ $id ] ?? array() );

			if ( count( $colliding ) < 2 ) {
				continue;
			}

			$conflicts[] = $this->describe( $id, $colliding );
		}

		return $conflicts;
	}

	/**
	 * Group rules by effective key and amount space.
	 *
	 * @param PriceRule[]        $rules     Rules to group.
	 * @param array<int, string> $audiences List id => audience key.
	 * @return array<string, PriceRule[]> Bucket id => rules.
	 */
	private function bucket( array $rules, array $audiences ): array {
		$buckets = array();

		foreach ( $rules as $rule ) {
			$key = $rule->effective_key( $audiences[ $rule->list_id ] ?? '' );

			if ( $rule->defines_price() ) {
				$buckets[ self::SPACE_PRICE . '::' . $key ][] = $rule;
			}

			if ( $rule->defines_discount() ) {
				$buckets[ self::SPACE_DISCOUNT . '::' . $key ][] = $rule;
			}
		}

		return $buckets;
	}

	/**
	 * Describe a bucket for the API response and the conflict panel.
	 *
	 * @param string      $id     Bucket id, "space::effective key".
	 * @param PriceRule[] $bucket Rules in the bucket.
	 * @return array<string, mixed>
	 */
	private function describe( string $id, array $bucket ): array {
		list( $space ) = explode( '::', $id, 2 );

		return array(
			'space'    => $space,
			'rule_ids' => array_values(
				array_filter( array_map( static fn( PriceRule $rule ): ?int => $rule->id, $bucket ) )
			),
			'list_ids' => array_values( array_unique( array_map( static fn( PriceRule $rule ): int => $rule->list_id, $bucket ) ) ),
		);
	}
}
