<?php
/**
 * Price list lifecycle transitions.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Lifecycle;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\TargetType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Channel;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceList;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceRule;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Status;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceListRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceRuleRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\DuplicateChecker;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\ErrorCodes;

defined( 'ABSPATH' ) || exit;

/**
 * Moves a price list through draft → active → inactive, cascading to its rules.
 *
 * Two invariants live here and nowhere else. A rule's status mirrors its list's
 * (PRC-R-001), which is what lets every later query treat an active rule as
 * "active on an active list" without a join. And activation is a *pure
 * duplicate check* — completeness was already enforced at write by
 * {@see \Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\RuleValidator}, so nothing
 * here re-checks it.
 */
final class ListLifecycle {

	/**
	 * Price list storage.
	 *
	 * @var PriceListRepository
	 */
	private PriceListRepository $lists;

	/**
	 * Price rule storage.
	 *
	 * @var PriceRuleRepository
	 */
	private PriceRuleRepository $rules;

	/**
	 * Collision detector run on activation.
	 *
	 * @var DuplicateChecker
	 */
	private DuplicateChecker $duplicates;

	/**
	 * Constructor.
	 *
	 * @param PriceListRepository $lists      Price list storage.
	 * @param PriceRuleRepository $rules      Price rule storage.
	 * @param DuplicateChecker    $duplicates Collision detector.
	 */
	public function __construct( PriceListRepository $lists, PriceRuleRepository $rules, DuplicateChecker $duplicates ) {
		$this->lists      = $lists;
		$this->rules      = $rules;
		$this->duplicates = $duplicates;
	}

	/**
	 * Move a list to a new status, cascading to its rules.
	 *
	 * @param PriceList $price_list   List to transition; must be stored.
	 * @param Status    $status Target status.
	 * @return true|\WP_Error
	 */
	public function transition( PriceList $price_list, Status $status ) {
		if ( null === $price_list->id ) {
			return ErrorCodes::error(
				ErrorCodes::NOT_FOUND,
				__( 'That price list has not been saved yet.', 'businesscentralconnector' ),
				404
			);
		}

		if ( Status::ACTIVE === $status ) {
			$checked = $this->check_for_duplicates( $price_list );

			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
		}

		// Both writes are checked: a transition that silently did not happen
		// would be reported to the caller as a completed activation while the
		// list stayed draft and its prices stayed off the storefront.
		if ( ! $this->lists->update( $price_list->id, $this->with_status( $price_list, $status ) ) ) {
			return $this->write_failed();
		}

		if ( false === $this->rules->set_status_by_list( $price_list->id, $status ) ) {
			return $this->write_failed();
		}

		return true;
	}

	/**
	 * Re-run duplicate validation and activate named rules of a list.
	 *
	 * This is the "Verify & activate rules" action of PRC-R-020: while editing
	 * an active list is allowed, each edited rule drops to draft, and this is
	 * what brings them back to active once the set validates.
	 *
	 * Validation is list-wide and activation is not. The check has to see the
	 * whole set — that is the point of deferring it to one run at the end — but
	 * only the rules the caller named may come out of draft: the bulk action of
	 * PRC-R-033 applies to a selection, and activating the rules beside it would
	 * put prices on the shop that nobody asked to publish. The sticky verify bar
	 * names every draft rule, so it keeps its whole-set behaviour by asking for
	 * it rather than by being the only thing this method can do.
	 *
	 * @param PriceList $price_list Stored, already-active list.
	 * @param int[]     $rule_ids   Rules to bring out of draft.
	 * @return true|\WP_Error
	 */
	public function verify( PriceList $price_list, array $rule_ids ) {
		if ( null === $price_list->id ) {
			return ErrorCodes::error(
				ErrorCodes::NOT_FOUND,
				__( 'That price list has not been saved yet.', 'businesscentralconnector' ),
				404
			);
		}

		$checked = $this->check_for_duplicates( $price_list );

		if ( is_wp_error( $checked ) ) {
			return $checked;
		}

		if ( ! $this->rules->set_status_by_ids( $price_list->id, $rule_ids, Status::ACTIVE ) ) {
			return $this->write_failed();
		}

		return true;
	}

	/**
	 * The error returned when the database refused a lifecycle write.
	 *
	 * @return \WP_Error
	 */
	private function write_failed(): \WP_Error {
		return ErrorCodes::error(
			ErrorCodes::WRITE_FAILED,
			__( 'The price list status could not be changed.', 'businesscentralconnector' ),
			500
		);
	}

	/**
	 * Validate a rule about to land in an active list (PRC-R-020, D31, AC-076).
	 *
	 * A machine write into an active list is accepted regardless of the admin
	 * editing setting, but it is validated *before* it is stored: it lands
	 * active or it is rejected with a conflict error naming the rules it
	 * collides with. It is never left behind as a draft that silently does not
	 * price.
	 *
	 * The pending rule is compared against the list as it would be, not as it
	 * is: an update replaces the row it addresses rather than joining it, which
	 * is what makes a key-changing update an in-place update instead of a
	 * delete-and-create.
	 *
	 * The check is the same one activation runs — within the list *and*
	 * cross-list, which PRC-R-020 names explicitly. A rule that activation would
	 * refuse must not get in by walking through the machine channel instead.
	 *
	 * Only the pending rule is under test, though. Its siblings are context, not
	 * subjects: a collision they have with each other, or with another list, is
	 * not this write's doing and rejecting the write for it would fail a valid
	 * push over rows the caller never sent — reachably so, because an admin edit
	 * leaves a draft rule sitting in an active list (PRC-AC-009) and a list
	 * activated under v0.1 may still carry a cross-list overlap that only
	 * warned. Activation is what re-examines the whole set.
	 *
	 * @param PriceList $price_list List the rule belongs to.
	 * @param PriceRule $pending    Rule as it would be stored.
	 * @return true|\WP_Error
	 */
	public function check_pending_rule( PriceList $price_list, PriceRule $pending ) {
		$siblings = array();

		foreach ( $this->rules->find_all_by_list( (int) $price_list->id ) as $rule ) {
			if ( $rule->id !== $pending->id ) {
				$siblings[] = $rule;
			}
		}

		return $this->run_check( $price_list, array( $pending ), $siblings, false );
	}

	/**
	 * Copy a list and its rules into a fresh draft owned by the caller (PRC-AC-047).
	 *
	 * The copy is a new row with a new id, owned by the channel that asked for
	 * it — so an admin's duplicate of a machine-owned list is store-owned, and
	 * the next machine sweep can neither address it nor overwrite it without
	 * `force`. That isolation is the whole point of the action: refresh prices
	 * without the pushes that own the source list reverting them.
	 *
	 * @param PriceList $source  Existing list to copy.
	 * @param Channel   $channel Channel performing the copy.
	 * @return int New list id, or 0 on failure.
	 */
	public function duplicate( PriceList $source, Channel $channel ): int {
		if ( null === $source->id ) {
			return 0;
		}

		$copy_id = $this->lists->create(
			new PriceList(
				/* translators: %s: name of the price list being copied. */
				name: sprintf( __( 'Copy of %s', 'businesscentralconnector' ), $source->name ),
				updated_via: $channel,
				owner: $channel,
				audience_type: $source->audience_type,
				audience_value: $source->audience_value,
				amount_type: $source->amount_type,
				date_start: $source->date_start,
				date_end: $source->date_end,
				allow_line_discount: $source->allow_line_discount,
				status: Status::DRAFT
			)
		);

		if ( 0 === $copy_id ) {
			return 0;
		}

		foreach ( $this->rules->find_all_by_list( $source->id ) as $rule ) {
			if ( 0 !== $this->rules->create( $this->copy_rule( $rule, $copy_id, $channel ) ) ) {
				continue;
			}

			// A copy missing rules is a worse outcome than no copy at all: the
			// admin's next act is to edit prices on it and activate, and the
			// gap would not be visible against a 40-rule source list.
			//
			// These two returns are deliberately unchecked, unlike every other
			// write in this class: the caller is already being told the copy
			// failed, and a rollback that also fails leaves an empty draft list
			// the admin can simply delete. Reporting *why* the cleanup failed
			// would replace an accurate error with a confusing one.
			$this->rules->delete_by_list( $copy_id );
			$this->lists->delete( $copy_id );

			return 0;
		}

		return $copy_id;
	}

	/**
	 * Run PRC-R-001 over a list's stored rules.
	 *
	 * @param PriceList $price_list List being activated.
	 * @return true|\WP_Error
	 */
	private function check_for_duplicates( PriceList $price_list ) {
		return $this->run_check( $price_list, $this->rules->find_all_by_list( (int) $price_list->id ), array(), true );
	}

	/**
	 * Compare a rule set against itself and against every other active list.
	 *
	 * Both halves block since spec v1.0 (PRC-R-001, D12): a duplicate key is an
	 * authoring error wherever it lives, and amounts are never compared, so an
	 * identical pair collides exactly as a differing one does. Nothing is
	 * deleted or rewritten here — the author resolves the collision and
	 * re-activates (PRC-AC-004).
	 *
	 * `$rules` are the subjects: only a collision one of them is *in* is
	 * reported. `$siblings` are the rest of the same list, compared against but
	 * never reported on their own — that is what lets a single-rule write be
	 * judged on itself while still meeting every row it would sit beside.
	 * Activation passes its whole set as subjects and has no siblings.
	 *
	 * @param PriceList   $price_list List the rules belong to.
	 * @param PriceRule[] $rules      Rules under test, as they would be stored.
	 * @param PriceRule[] $siblings   Same-list rules to compare against only.
	 * @param bool        $activating Whether the caller is activating a list.
	 * @return true|\WP_Error
	 */
	private function run_check( PriceList $price_list, array $rules, array $siblings, bool $activating ) {
		$list_id   = (int) $price_list->id;
		$elsewhere = $this->collision_candidates( $list_id, $rules );
		$others    = $this->lists_of( $elsewhere );
		$audiences = $this->audience_keys( $price_list, $others );

		$conflicts = $this->duplicates->check( $rules, array_merge( $siblings, $elsewhere ), $audiences );

		if ( array() === $conflicts ) {
			return true;
		}

		$conflicts = $this->label_conflicts( $list_id, $conflicts, $others );

		// Would this set still fail with every neighbour taken away? That is
		// what decides the wording, and $conflicts cannot answer it: a bucket
		// holding two of this list's rules *and* one of a neighbour's reports
		// the same `list_ids` as one holding a single rule from each, because
		// they are deduplicated. Re-running the comparison without the
		// neighbours settles it exactly — on rules already in memory, only on
		// the error path, and by asking the checker rather than restating what
		// it means by a collision.
		$local = $this->duplicates->check( $rules, $siblings, $audiences );

		return ErrorCodes::error(
			ErrorCodes::DUPLICATE_RULES,
			$this->conflict_message( $activating, array() === $local ? $this->labels_of( $conflicts ) : array() ),
			409,
			array( 'conflicts' => $conflicts )
		);
	}

	/**
	 * Name the other lists each conflict reaches into, alongside their ids.
	 *
	 * "Rules 33 and 41 collide" tells an admin nothing about where the other
	 * rule lives, and after the cross-list widening the other rule is usually
	 * not on the screen at all. A conflict that stays inside this list keeps an
	 * empty label list: there is no elsewhere to send anyone to.
	 *
	 * @param int                              $list_id   List being written to.
	 * @param array<int, array<string, mixed>> $conflicts Conflicts from the checker.
	 * @param array<int, PriceList>            $others    Other lists involved, by id.
	 * @return array<int, array<string, mixed>>
	 */
	private function label_conflicts( int $list_id, array $conflicts, array $others ): array {
		foreach ( $conflicts as $index => $conflict ) {
			$crossed = array_values( array_diff( array_map( 'intval', $conflict['list_ids'] ), array( $list_id ) ) );

			$conflicts[ $index ]['list_labels'] = array_map(
				fn( int $id ): string => $this->list_label( $id, $others ),
				$crossed
			);
		}

		return $conflicts;
	}

	/**
	 * Every list named across a set of labelled conflicts, once each.
	 *
	 * @param array<int, array<string, mixed>> $conflicts Labelled conflicts.
	 * @return string[]
	 */
	private function labels_of( array $conflicts ): array {
		return array_values( array_unique( array_merge( array(), ...array_column( $conflicts, 'list_labels' ) ) ) );
	}

	/**
	 * The sentence a conflict is reported in, per channel and per reach.
	 *
	 * Four sentences rather than one, because the two callers are two different
	 * acts: activation asks the admin to resolve a set *before activating*,
	 * while a machine write into an already-active list activates nothing —
	 * telling that caller to "resolve them before activating" describes a step
	 * they are not taking (PRC-R-020, AC-076).
	 *
	 * `$labels` arrives empty for the two cases that must not point outward: a
	 * collision wholly inside this list, and one that *also* exists inside it.
	 * Leading with "the clash is with active price list X" would send the admin
	 * to a screen that half the offending rows are not on — which is the
	 * misdirection naming the list exists to prevent.
	 *
	 * It can hold more than one, so both outward sentences take their plural
	 * from {@see _n()}: a set being activated can meet a different neighbour on
	 * each of its rules, and even a single rule defining both a price and a
	 * discount can meet one list in each amount space. The plural of the write
	 * path's sentence moves "a rule" to "rules" as well as the list noun.
	 *
	 * @param bool     $activating Whether the caller is activating a list.
	 * @param string[] $labels     Other lists to lead with, as "Name (#id)"; empty to stay local.
	 * @return string
	 */
	private function conflict_message( bool $activating, array $labels ): string {
		if ( array() === $labels ) {
			return $activating
				? __( 'Two or more rules apply to the same case. Resolve them before activating.', 'businesscentralconnector' )
				: __( 'Another rule in this price list already sets an amount for the same case.', 'businesscentralconnector' );
		}

		return $activating
			? sprintf(
				/* translators: %s: comma-separated names of the active price lists that already price the same case. */
				_n(
					'These rules duplicate rules on active price list %s. Resolve them before activating.',
					'These rules duplicate rules on active price lists %s. Resolve them before activating.',
					count( $labels ),
					'businesscentralconnector'
				),
				implode( ', ', $labels )
			)
			: sprintf(
				/* translators: %s: comma-separated names of the active price lists that already price the same case. */
				_n(
					'This rule duplicates a rule on active price list %s.',
					'This rule duplicates rules on active price lists %s.',
					count( $labels ),
					'businesscentralconnector'
				),
				implode( ', ', $labels )
			);
	}

	/**
	 * One list as "Name (#id)".
	 *
	 * The id stays in the label: it is what the admin types into Price preview
	 * and what the API addresses the list by. A name is always there to lead
	 * with — {@see \Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\ListValidator::validate()}
	 * refuses an empty name on every write — so the id-only form is not an
	 * empty-name fallback but the answer for a list deleted between the
	 * collision query and this lookup.
	 *
	 * Neither form carries a word: the sentence around it ("…on active price
	 * list %s.") supplies those, already translated, so this adds no string to
	 * translate for a case a translator can do nothing with.
	 *
	 * @param int                   $id     List id.
	 * @param array<int, PriceList> $others Lists already loaded, by id.
	 * @return string
	 */
	private function list_label( int $id, array $others ): string {
		return isset( $others[ $id ] )
			? sprintf( '%s (#%d)', $others[ $id ]->name, $id )
			: sprintf( '#%d', $id );
	}

	/**
	 * The lists a set of candidate rules belongs to, one lookup each.
	 *
	 * Their audiences decide what collides and their names go into the error, so
	 * both come out of this one pass.
	 *
	 * @param PriceRule[] $rules Candidate rules from other lists.
	 * @return array<int, PriceList>
	 */
	private function lists_of( array $rules ): array {
		$lists = array();

		foreach ( $rules as $rule ) {
			if ( array_key_exists( $rule->list_id, $lists ) ) {
				continue;
			}

			$found = $this->lists->find( $rule->list_id );

			if ( null !== $found ) {
				$lists[ $rule->list_id ] = $found;
			}
		}

		return $lists;
	}

	/**
	 * The audience key of every list taking part in a check (PRC-R-001).
	 *
	 * Two lists pricing the same product for different audiences are not
	 * duplicates, so the checker keys on audience — and it holds no repository,
	 * which is why the keys are assembled here.
	 *
	 * A list that could not be loaded is simply absent, and the checker keys its
	 * rules on the empty string: never equal to a real audience key, so a rule
	 * orphaned from its list can never block an activation.
	 *
	 * @param PriceList             $price_list List being activated.
	 * @param array<int, PriceList> $others     Other lists involved, by id.
	 * @return array<int, string>
	 */
	private function audience_keys( PriceList $price_list, array $others ): array {
		$keys = array( (int) $price_list->id => $price_list->audience_key() );

		foreach ( $others as $id => $other ) {
			$keys[ $id ] = $other->audience_key();
		}

		return $keys;
	}

	/**
	 * The active rules elsewhere that could collide with the rules under test.
	 *
	 * All three target shapes are covered, because a candidate missed here is a
	 * duplicate that activates: products and variations by id, discount classes
	 * by code, and all-products rules by target type — the last of these address
	 * nothing to narrow a query by, so they are fetched only when a rule under
	 * test is one for them to collide with.
	 *
	 * Scoped to the *subjects*, not the whole list: only a bucket a subject is
	 * in can be reported, so a candidate for a sibling's target would be fetched
	 * and never used.
	 *
	 * @param int         $list_id List being written to.
	 * @param PriceRule[] $rules   Rules under test.
	 * @return PriceRule[]
	 */
	private function collision_candidates( int $list_id, array $rules ): array {
		$target_ids       = array();
		$discount_classes = array();
		$all_products     = false;

		foreach ( $rules as $rule ) {
			if ( TargetType::DISCOUNT_CLASS === $rule->target_type ) {
				$discount_classes[] = $rule->discount_class;
				continue;
			}

			if ( TargetType::ALL_PRODUCTS === $rule->target_type ) {
				$all_products = true;
				continue;
			}

			$target_ids[] = $rule->target_id;
		}

		return $this->rules->find_active_overlaps( $list_id, $target_ids, $discount_classes, $all_products );
	}

	/**
	 * Rebuild a list with a different status.
	 *
	 * @param PriceList $price_list   Source list.
	 * @param Status    $status New status.
	 * @return PriceList
	 */
	private function with_status( PriceList $price_list, Status $status ): PriceList {
		return new PriceList(
			name: $price_list->name,
			updated_via: $price_list->updated_via,
			owner: $price_list->owner,
			audience_type: $price_list->audience_type,
			audience_value: $price_list->audience_value,
			amount_type: $price_list->amount_type,
			date_start: $price_list->date_start,
			date_end: $price_list->date_end,
			allow_line_discount: $price_list->allow_line_discount,
			status: $status,
			id: $price_list->id
		);
	}

	/**
	 * Rebuild a rule against a new list, owned by the copying channel.
	 *
	 * @param PriceRule $rule    Source rule.
	 * @param int       $list_id Owning list id for the copy.
	 * @param Channel   $channel Channel performing the copy.
	 * @return PriceRule
	 */
	private function copy_rule( PriceRule $rule, int $list_id, Channel $channel ): PriceRule {
		return new PriceRule(
			list_id: $list_id,
			target_type: $rule->target_type,
			target_id: $rule->target_id,
			discount_class: $rule->discount_class,
			updated_via: $channel,
			owner: $channel,
			min_quantity: $rule->min_quantity,
			date_start: $rule->date_start,
			date_end: $rule->date_end,
			amount_type: $rule->amount_type,
			unit_price: $rule->unit_price,
			line_discount_pct: $rule->line_discount_pct,
			allow_line_discount: $rule->allow_line_discount,
			status: Status::DRAFT
		);
	}
}
