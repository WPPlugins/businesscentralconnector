<?php
/**
 * Price rules REST controller.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\AmountType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\TargetType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Channel;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceList;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceRule;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Status;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Lifecycle\ListLifecycle;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceListRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\DiscountClassRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceRuleRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\ErrorCodes;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\RuleValidator;

defined( 'ABSPATH' ) || exit;

/**
 * The `/price-lists/{id}/rules` endpoints (§6.5.6).
 *
 * Three things here are load-bearing beyond ordinary CRUD. A collection POST is
 * an **upsert on the rule's natural key** — target × minimum quantity × start
 * date, within the list — matched across amount spaces (PRC-R-026, D32), so a
 * re-pushed line updates its row instead of duplicating it. A PUT on the
 * collection is **replace mode**: the payload is the list's complete rule set
 * and what it omits is deleted, except store-owned rules. And a rule is stored
 * *after* list-header inheritance ({@see PriceRule::defaults_from()}), so what
 * is written is the effective rule the engine will later read without a merge
 * step.
 *
 * What protects store-authored rows is the `owner` stamp plus the force flag
 * (PRC-R-019), checked on the base controller — never a key only one channel
 * can hold.
 */
final class PriceRulesController extends Controller {

	/**
	 * Route base, relative to a price list.
	 *
	 * @var string
	 */
	protected $rest_base = 'price-lists/(?P<list_id>[\d]+)/rules';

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
	 * Rule validation.
	 *
	 * @var RuleValidator
	 */
	private RuleValidator $validator;

	/**
	 * Status transitions, for the bulk verify.
	 *
	 * @var ListLifecycle
	 */
	private ListLifecycle $lifecycle;

	/**
	 * Discount-class registry, for storing a class code in the registry's spelling.
	 *
	 * @var DiscountClassRepository
	 */
	private DiscountClassRepository $classes;

	/**
	 * Constructor.
	 *
	 * @param PriceListRepository     $lists     Price list storage.
	 * @param PriceRuleRepository     $rules     Price rule storage.
	 * @param RuleValidator           $validator Rule validation.
	 * @param ListLifecycle           $lifecycle Status transitions.
	 * @param DiscountClassRepository $classes   Discount-class registry, for canonicalising a class code.
	 */
	public function __construct(
		PriceListRepository $lists,
		PriceRuleRepository $rules,
		RuleValidator $validator,
		ListLifecycle $lifecycle,
		DiscountClassRepository $classes
	) {
		$this->lists     = $lists;
		$this->rules     = $rules;
		$this->validator = $validator;
		$this->lifecycle = $lifecycle;
		$this->classes   = $classes;
	}

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				'args' => array( 'list_id' => $this->id_arg( __( 'Price list id.', 'businesscentralconnector' ) ) ),
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => $this->field_args() + array( 'force' => $this->force_arg() ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'replace_items' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => $this->replace_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/batch',
			array(
				'args' => array( 'list_id' => $this->id_arg( __( 'Price list id.', 'businesscentralconnector' ) ) ),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'batch_items' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				'args' => array(
					'list_id' => $this->id_arg( __( 'Price list id.', 'businesscentralconnector' ) ),
					'id'      => $this->id_arg( __( 'Price rule id.', 'businesscentralconnector' ) ),
				),
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => $this->field_args() + array( 'force' => $this->force_arg() ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'delete_item_permissions_check' ),
					'args'                => array( 'force' => $this->force_arg() ),
				),
			)
		);
	}

	/**
	 * Read a page of the list's rules.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_items( $request ) {
		$price_list = $this->lists->find( (int) $request['list_id'] );

		if ( null === $price_list ) {
			return $this->not_found( __( 'That price list does not exist.', 'businesscentralconnector' ) );
		}

		$filters = array();
		$status  = $request->get_param( 'status' );

		if ( null !== $status && '' !== $status ) {
			$filters['status'] = $status;
		}

		$args = $this->query_args( $request );

		$items = array_map(
			fn( PriceRule $rule ): array => $this->prepare_item( $rule ),
			$this->rules->find_all_by_list( (int) $price_list->id, $filters, $args )
		);

		return $this->collection_response( $items, $this->rules->count_by_list( (int) $price_list->id, $filters, $args ), $request );
	}

	/**
	 * Read one rule.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ) {
		$rule = $this->find_in_list( (int) $request['list_id'], (int) $request['id'] );

		return is_wp_error( $rule ) ? $rule : new \WP_REST_Response( $this->prepare_item( $rule ) );
	}

	/**
	 * Create or upsert a rule.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ) {
		$result = $this->save( (int) $request['list_id'], $this->submitted_fields( $request ), (bool) $request->get_param( 'force' ) );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 201 );
	}

	/**
	 * Update one rule.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$result = $this->apply_update( (int) $request['list_id'], (int) $request['id'], $this->submitted_fields( $request ), (bool) $request->get_param( 'force' ) );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result );
	}

	/**
	 * Delete one rule.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ) {
		$result = $this->remove( (int) $request['list_id'], (int) $request['id'], (bool) $request->get_param( 'force' ) );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result );
	}

	/**
	 * Replace a list's rules with the set the payload carries (PRC-R-026, AC-046).
	 *
	 * The caller supplies the complete rule set; every rule the payload omits is
	 * deleted — **except** store-owned rules, which are retained and named in
	 * the response unless the request carries `force`. That exception is the
	 * whole point: a reconciliation sweep that does not know about the store's
	 * own rows must not be able to delete them by simply not mentioning them.
	 *
	 * Each payload rule goes through the same natural-key upsert a POST does, so
	 * replace mode adds no second write path. A payload line that lands on a
	 * store-owned rule joins the same `retained` list an omitted one does: the
	 * sweep reports what it left alone and applies the rest, because raising
	 * there would abort after the earlier lines had been written and before
	 * anything was pruned — a half-replaced list that fails identically on every
	 * retry. Every other error still raises: that is a payload to fix, not a
	 * boundary to report.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function replace_items( $request ) {
		$list_id    = (int) $request['list_id'];
		$price_list = $this->lists->find( $list_id );

		if ( null === $price_list ) {
			return $this->not_found( __( 'That price list does not exist.', 'businesscentralconnector' ) );
		}

		$force    = (bool) $request->get_param( 'force' );
		$kept     = array();
		$items    = array();
		$retained = array();

		foreach ( (array) $request->get_param( 'rules' ) as $item ) {
			$result = $this->save( $list_id, $this->writable( (array) $item ), $force );

			if ( ! is_wp_error( $result ) ) {
				$kept[]  = (int) $result['id'];
				$items[] = $result;
				continue;
			}

			// Anything but an ownership refusal is a payload the caller must fix,
			// and applying the rest of a sweep around it would hide that.
			if ( ErrorCodes::WRITE_REQUIRES_FORCE !== $result->get_error_code() ) {
				return $result;
			}

			// A payload line landing on a store-owned rule is reported, not
			// raised — the same outcome prune() gives an *omitted* store-owned
			// rule, and for the same reason (AC-044). Raising it here would abort
			// the sweep after the earlier lines had already been written and
			// before anything was pruned, leaving the list half-replaced and
			// failing identically on every retry.
			$refusal = $result->get_error_data();

			$kept[]     = (int) $refusal['id'];
			$retained[] = array(
				'id'    => (int) $refusal['id'],
				'owner' => $refusal['owner'],
			);
		}

		$removed = $this->prune( $list_id, $kept, $force );

		if ( is_wp_error( $removed ) ) {
			return $removed;
		}

		$removed['retained'] = array_merge( $retained, $removed['retained'] );

		return new \WP_REST_Response( array( 'rules' => $items ) + $removed );
	}

	/**
	 * Delete the rules a replace payload omitted, retaining store-owned ones.
	 *
	 * @param int   $list_id Owning list id.
	 * @param int[] $kept    Ids the payload wrote.
	 * @param bool  $force   Whether the request may delete store-owned rules.
	 * @return array{deleted: int[], retained: array<int, array<string, mixed>>}|\WP_Error
	 */
	private function prune( int $list_id, array $kept, bool $force ) {
		$deleted  = array();
		$retained = array();

		foreach ( $this->rules->find_all_by_list( $list_id ) as $rule ) {
			$id = (int) $rule->id;

			if ( in_array( $id, $kept, true ) ) {
				continue;
			}

			$result = $this->remove( $list_id, $id, $force );

			if ( ! is_wp_error( $result ) ) {
				$deleted[] = $id;
				continue;
			}

			// A refusal on ownership is the documented outcome and is reported,
			// not raised: the rest of the sweep must still apply (AC-044).
			if ( ErrorCodes::DELETE_REQUIRES_FORCE !== $result->get_error_code() ) {
				return $result;
			}

			$retained[] = array(
				'id'    => $id,
				'owner' => $rule->owner->value,
			);
		}

		return array(
			'deleted'  => $deleted,
			'retained' => $retained,
		);
	}

	/**
	 * The arguments replace mode accepts.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function replace_args(): array {
		return array(
			'rules' => array(
				'description' => __( "The list's complete rule set; rules absent from it are deleted.", 'businesscentralconnector' ),
				'type'        => 'array',
				'required'    => true,
				'items'       => array( 'type' => 'object' ),
			),
			'force' => $this->force_arg(),
		);
	}

	/**
	 * Run a batch of rule creates, updates and deletes.
	 *
	 * A batch whose updates set the status to active is the bulk verify of
	 * PRC-R-020, so duplicate validation runs once at the end rather than once
	 * per item — which is also the only ordering under which a set of rules that
	 * is valid together, but not one at a time, can be activated. The check is
	 * list-wide; what comes out of draft is only the items the batch carried.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function batch_items( $request ) {
		$list_id    = (int) $request['list_id'];
		$price_list = $this->lists->find( $list_id );

		if ( null === $price_list ) {
			return $this->not_found( __( 'That price list does not exist.', 'businesscentralconnector' ) );
		}

		$activating = array();

		$results = BatchHandler::run(
			$request,
			function ( string $operation, array $item ) use ( $list_id, $price_list, &$activating ) {
				$fields = $this->writable( $item );

				if ( 'delete' === $operation ) {
					return $this->remove( $list_id, (int) ( $item['id'] ?? 0 ), ! empty( $item['force'] ) );
				}

				$wants_active = Status::ACTIVE->value === ( $fields['status'] ?? '' );

				// A rule is active only while its list is (PRC-R-001), and the
				// cross-list duplicate check reads the rule's own status trusting
				// exactly that. Activating a rule under a list that is not active
				// would leave a row that prices nothing yet blocks another list's
				// activation, so the item is refused rather than deferred.
				if ( $wants_active && Status::ACTIVE !== $price_list->status ) {
					return ErrorCodes::invalid_field(
						'status',
						__( 'A price rule cannot be active while its price list is not. Activate the price list instead.', 'businesscentralconnector' )
					);
				}

				// Only activation is taken out of the item: it is deferred to the
				// one verify at the end, and applying it per item would activate a
				// rule the set has not been validated with yet. Any other status —
				// the bulk "Set to draft" of PRC-R-033 — is an ordinary field edit
				// and has to stay, or the item would land as a silent no-op.
				if ( $wants_active ) {
					unset( $fields['status'] );
				}

				$force = ! empty( $item['force'] );

				$outcome = 'create' === $operation
					? $this->save( $list_id, $fields, $force )
					: $this->apply_update( $list_id, (int) ( $item['id'] ?? 0 ), $fields, $force );

				// Only a write that actually landed may arm the bulk verify:
				// otherwise a rejected item would still activate the row it
				// failed to change, and its stale values would go live. The id
				// comes from the stored outcome, not the request, so a create
				// activates the row it just made.
				if ( $wants_active && ! is_wp_error( $outcome ) && isset( $outcome['id'] ) ) {
					$activating[] = (int) $outcome['id'];
				}

				return $outcome;
			}
		);

		if ( is_wp_error( $results ) ) {
			return $results;
		}

		// Validation still sees the whole list; only the rules this batch wrote
		// come out of draft (PRC-R-033 applies to a selection, not to its
		// neighbours).
		if ( array() !== $activating ) {
			$verified = $this->lifecycle->verify( $price_list, $activating );

			if ( is_wp_error( $verified ) ) {
				return $verified;
			}
		}

		// Same envelope the price-lists batch returns — per-item results keyed by
		// operation — so a client parses one shape across every batch endpoint.
		return new \WP_REST_Response( $results );
	}

	/**
	 * Upsert a rule on its natural key (PRC-R-026, D32).
	 *
	 * The key is target × minimum quantity × start date within the list. Amount
	 * space decides what "already there" means: a rule defining both amounts
	 * occupies both, so a payload matches on **any** overlap. One match is
	 * updated in place — widening a single-space row to both, or narrowing a
	 * both-amounts row to one, because the payload is the row's full desired
	 * state. Two matches (a price rule and a discount rule on the same tuple)
	 * are refused naming both ids: updating either would create a pair
	 * activation must block, and choosing one would invent a winner.
	 *
	 * @param int                  $list_id Owning list id.
	 * @param array<string, mixed> $fields  Writable fields the caller sent.
	 * @param bool                 $force   Whether the request crossed the ownership boundary knowingly.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function save( int $list_id, array $fields, bool $force = false ) {
		$price_list = $this->lists->find( $list_id );

		if ( null === $price_list ) {
			return $this->not_found( __( 'That price list does not exist.', 'businesscentralconnector' ) );
		}

		$shape = $this->validate_fields( $fields );

		if ( is_wp_error( $shape ) ) {
			return $shape;
		}

		$channel = $this->channel();

		// List-header inheritance, applied once, here: what is stored — and what
		// the key is computed from — is the effective rule (see
		// PriceRule::defaults_from()).
		$row  = array_merge( PriceRule::defaults_from( $price_list ), $fields );
		$rule = $this->hydrate( $row, $list_id, null, $channel, $channel, $this->initial_status( $price_list, $channel ) );

		$matches = $this->overlapping_matches( $list_id, $rule );

		if ( count( $matches ) > 1 ) {
			return $this->ambiguous_upsert( $matches );
		}

		if ( array() !== $matches ) {
			return $this->apply_update( $list_id, (int) $matches[0]->id, $fields, $force );
		}

		// No fields passed: adding a rule to a live list is never the status-only
		// change the gate exempts, whatever the payload happens to contain.
		$gate = $this->check_edit_gate( $price_list, $channel );

		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		$validated = $this->validator->validate( $rule, $price_list, array_keys( $fields ) );

		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		$rule = $this->canonicalize( $rule );

		$landing = $this->check_landing( $price_list, $rule );

		if ( is_wp_error( $landing ) ) {
			return $landing;
		}

		$id = $this->rules->create( $rule );

		if ( 0 === $id ) {
			// Not a payload problem: validation passed above, so reaching here
			// means the database refused the insert.
			return $this->write_failed(
				__( 'The price rule could not be saved.', 'businesscentralconnector' ),
				500
			);
		}

		return $this->stored( $id );
	}

	/**
	 * The stored rules whose key *and* amount space the candidate overlaps.
	 *
	 * @param int       $list_id   Owning list id.
	 * @param PriceRule $candidate Rule being written.
	 * @return PriceRule[]
	 */
	private function overlapping_matches( int $list_id, PriceRule $candidate ): array {
		$matches = array();

		foreach ( $this->rules->find_by_natural_key( $list_id, $candidate ) as $rule ) {
			$overlaps = ( $candidate->defines_price() && $rule->defines_price() )
				|| ( $candidate->defines_discount() && $rule->defines_discount() );

			if ( $overlaps ) {
				$matches[] = $rule;
			}
		}

		return $matches;
	}

	/**
	 * Refuse an upsert that matched more than one row (AC-077).
	 *
	 * @param PriceRule[] $matches Rules the payload matched.
	 * @return \WP_Error
	 */
	private function ambiguous_upsert( array $matches ): \WP_Error {
		$ids = array_map( static fn( PriceRule $rule ): int => (int) $rule->id, $matches );

		return ErrorCodes::error(
			ErrorCodes::AMBIGUOUS_UPSERT,
			sprintf(
				/* translators: %s: comma-separated list of price rule ids. */
				__( 'This rule matches more than one existing rule (%s). Address one of them by id, or delete the ones that no longer apply.', 'businesscentralconnector' ),
				implode( ', ', array_map( 'strval', $ids ) )
			),
			409,
			array( 'rule_ids' => $ids )
		);
	}

	/**
	 * Validate a rule that is about to land active in an active list (D31, AC-076).
	 *
	 * Only the machine channel reaches an active list with a live rule: an admin
	 * edit either cannot happen at all or drops the rule to draft (PRC-R-020),
	 * and a draft rule prices nothing, so there is nothing to validate early.
	 *
	 * @param PriceList $price_list Owning list.
	 * @param PriceRule $rule       Rule as it would be stored.
	 * @return true|\WP_Error
	 */
	private function check_landing( PriceList $price_list, PriceRule $rule ) {
		if ( Status::ACTIVE !== $price_list->status || Status::ACTIVE !== $rule->status ) {
			return true;
		}

		return $this->lifecycle->check_pending_rule( $price_list, $rule );
	}

	/**
	 * Update an existing rule.
	 *
	 * @param int                  $list_id Owning list id.
	 * @param int                  $id      Rule id.
	 * @param array<string, mixed> $fields  Writable fields the caller sent.
	 * @param bool                 $force   Whether the request crossed the ownership boundary knowingly.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function apply_update( int $list_id, int $id, array $fields, bool $force = false ) {
		$price_list = $this->lists->find( $list_id );

		if ( null === $price_list ) {
			return $this->not_found( __( 'That price list does not exist.', 'businesscentralconnector' ) );
		}

		$shape = $this->validate_fields( $fields );

		if ( is_wp_error( $shape ) ) {
			return $shape;
		}

		$existing = $this->find_in_list( $list_id, $id );

		if ( is_wp_error( $existing ) ) {
			return $existing;
		}

		$owned = $this->check_ownership( $existing->owner, $force, $id );

		if ( is_wp_error( $owned ) ) {
			return $owned;
		}

		$channel = $this->channel();
		$gate    = $this->check_edit_gate( $price_list, $channel, $fields );

		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		$merged = $this->narrow_amounts( $this->merge( $existing->to_row(), $fields ), $fields );
		$status = $this->edited_status( $price_list, $existing, $merged, $channel );

		$rule      = $this->hydrate( $merged, $list_id, $id, $channel, $existing->owner, $status );
		$validated = $this->validator->validate( $rule, $price_list, array_keys( $fields ) );

		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		$rule = $this->canonicalize( $rule );

		// A key-changing update is an in-place update of the addressed row,
		// re-validated against its new key — never a delete-and-create (D31).
		$landing = $this->check_landing( $price_list, $rule );

		if ( is_wp_error( $landing ) ) {
			return $landing;
		}

		if ( ! $this->rules->update( $id, $rule ) ) {
			return $this->write_failed(
				__( 'The price rule could not be saved.', 'businesscentralconnector' )
			);
		}

		$item = $this->stored( $id );

		if ( is_wp_error( $item ) ) {
			return $item;
		}

		return $this->note_overwrite( $item, $existing->updated_via, $channel );
	}

	/**
	 * Drop the amounts the merged row's amount type no longer defines.
	 *
	 * An upsert payload is the row's full desired state (AC-077): narrowing a
	 * both-amounts row to discount-only by sending `amount_type` alone must
	 * leave no unit price behind, or the row would be rejected by PRC-R-021 for
	 * carrying an amount its type forbids.
	 *
	 * Only values *carried over* from the stored row are dropped. An amount the
	 * caller actually sent stays, so a payload that contradicts itself — a unit
	 * price on a discount rule — is still refused rather than silently cleaned.
	 *
	 * @param array<string, mixed> $merged    Stored row with the payload merged over it.
	 * @param array<string, mixed> $submitted Fields the caller sent.
	 * @return array<string, mixed>
	 */
	private function narrow_amounts( array $merged, array $submitted ): array {
		$amount_type = AmountType::tryFrom( (string) ( $merged['amount_type'] ?? '' ) ) ?? AmountType::PRICE;

		$spaces = array(
			'unit_price'        => AmountType::PRICE === $amount_type || AmountType::BOTH === $amount_type,
			'line_discount_pct' => AmountType::DISCOUNT === $amount_type || AmountType::BOTH === $amount_type,
		);

		foreach ( $spaces as $field => $defined ) {
			if ( ! $defined && ! array_key_exists( $field, $submitted ) ) {
				$merged[ $field ] = null;
			}
		}

		return $merged;
	}

	/**
	 * Delete one rule.
	 *
	 * @param int  $list_id Owning list id.
	 * @param int  $id      Rule id.
	 * @param bool $force   Whether the caller crossed the ownership boundary knowingly.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function remove( int $list_id, int $id, bool $force ) {
		$price_list = $this->lists->find( $list_id );

		if ( null === $price_list ) {
			return $this->not_found( __( 'That price list does not exist.', 'businesscentralconnector' ) );
		}

		$rule = $this->find_in_list( $list_id, $id );

		if ( is_wp_error( $rule ) ) {
			return $rule;
		}

		// Removing a rule from a live list is an edit like any other, so it runs
		// the same PRC-R-020 gate the write paths do — and passes no fields, so
		// the status-only exemption cannot apply to it.
		$gate = $this->check_edit_gate( $price_list, $this->channel() );

		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		$owned = $this->check_ownership( $rule->owner, $force, $id, true );

		if ( is_wp_error( $owned ) ) {
			return $owned;
		}

		$item = $this->prepare_item( $rule );

		if ( ! $this->rules->delete( $id ) ) {
			return $this->write_failed(
				__( 'The price rule could not be deleted.', 'businesscentralconnector' ),
				500
			);
		}

		return array(
			'deleted'  => true,
			'previous' => $item,
		);
	}

	/**
	 * The status a newly created rule takes.
	 *
	 * A rule mirrors its list, except that an admin adding one to an active list
	 * while in-place editing is allowed gets a draft: it stays out of pricing
	 * until "Verify & activate rules" re-runs duplicate validation.
	 *
	 * @param PriceList $price_list Owning list.
	 * @param Channel   $channel    Channel performing the write.
	 * @return Status
	 */
	private function initial_status( PriceList $price_list, Channel $channel ): Status {
		if ( Status::ACTIVE === $price_list->status && Channel::ADMIN === $channel ) {
			return Status::DRAFT;
		}

		return $price_list->status;
	}

	/**
	 * The status an edited rule takes.
	 *
	 * @param PriceList            $price_list Owning list.
	 * @param PriceRule            $existing   Stored rule.
	 * @param array<string, mixed> $merged     Merged row values.
	 * @param Channel              $channel    Channel performing the write.
	 * @return Status
	 */
	private function edited_status( PriceList $price_list, PriceRule $existing, array $merged, Channel $channel ): Status {
		$requested = Status::tryFrom( (string) ( $merged['status'] ?? '' ) ) ?? $existing->status;

		if ( Status::ACTIVE === $price_list->status && Channel::ADMIN === $channel && Status::ACTIVE === $requested ) {
			return Status::DRAFT;
		}

		return $requested;
	}

	/**
	 * Fetch a rule, refusing one that belongs to a different list.
	 *
	 * @param int $list_id Owning list id.
	 * @param int $id      Rule id.
	 * @return PriceRule|\WP_Error
	 */
	private function find_in_list( int $list_id, int $id ) {
		$rule = $this->rules->find( $id );

		if ( null === $rule || $rule->list_id !== $list_id ) {
			return $this->not_found( __( 'That price rule does not exist.', 'businesscentralconnector' ) );
		}

		return $rule;
	}

	/**
	 * Re-read a stored rule for the response.
	 *
	 * @param int $id Rule id.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function stored( int $id ) {
		$rule = $this->rules->find( $id );

		if ( null === $rule ) {
			return $this->not_found( __( 'That price rule does not exist.', 'businesscentralconnector' ) );
		}

		return $this->prepare_item( $rule );
	}

	/**
	 * Build a price rule from a row, stamping both channel columns.
	 *
	 * `owner` is passed in rather than read from the row: on a create it is the
	 * writing channel, on an update it is whatever the stored row already holds
	 * (PRC-R-019 — stamped once, never rewritten).
	 *
	 * @param array<string, mixed> $row     Row values.
	 * @param int                  $list_id Owning list id.
	 * @param int|null             $id      Existing id, null on create.
	 * @param Channel              $channel Channel performing the write.
	 * @param Channel              $owner   Channel that created the row.
	 * @param Status               $status  Status to store.
	 * @return PriceRule
	 */
	private function hydrate( array $row, int $list_id, ?int $id, Channel $channel, Channel $owner, Status $status ): PriceRule {
		return new PriceRule(
			list_id: $list_id,
			target_type: TargetType::tryFrom( (string) ( $row['target_type'] ?? '' ) ) ?? TargetType::PRODUCT,
			target_id: (int) ( $row['target_id'] ?? 0 ),
			discount_class: trim( (string) ( $row['discount_class'] ?? '' ) ),
			updated_via: $channel,
			owner: $owner,
			min_quantity: (string) ( $row['min_quantity'] ?? '0' ),
			date_start: $this->date_or_null( $row['date_start'] ?? null ),
			date_end: $this->date_or_null( $row['date_end'] ?? null ),
			amount_type: AmountType::tryFrom( (string) ( $row['amount_type'] ?? '' ) ) ?? AmountType::PRICE,
			unit_price: $this->amount_or_null( $row['unit_price'] ?? null ),
			line_discount_pct: $this->amount_or_null( $row['line_discount_pct'] ?? null ),
			allow_line_discount: (bool) ( $row['allow_line_discount'] ?? true ),
			status: $status,
			id: $id
		);
	}

	/**
	 * Store a class target as the registry holds it (PRC-R-040).
	 *
	 * Class codes are stored in capitals, so a rule pushed against `chairs` has
	 * to end up holding the registry's `CHAIRS`. The deletion gate and the
	 * candidate query both match the stored code exactly, and two spellings of
	 * one class would silently escape both.
	 *
	 * Runs after validation, which has already established that the class exists.
	 *
	 * @param PriceRule $rule Validated rule.
	 * @return PriceRule
	 */
	private function canonicalize( PriceRule $rule ): PriceRule {
		if ( TargetType::DISCOUNT_CLASS !== $rule->target_type ) {
			return $rule;
		}

		$class = $this->classes->find( $rule->discount_class );

		if ( null === $class || $class->code === $rule->discount_class ) {
			return $rule;
		}

		return new PriceRule(
			list_id: $rule->list_id,
			target_type: $rule->target_type,
			target_id: $rule->target_id,
			discount_class: $class->code,
			updated_via: $rule->updated_via,
			owner: $rule->owner,
			min_quantity: $rule->min_quantity,
			date_start: $rule->date_start,
			date_end: $rule->date_end,
			amount_type: $rule->amount_type,
			unit_price: $rule->unit_price,
			line_discount_pct: $rule->line_discount_pct,
			allow_line_discount: $rule->allow_line_discount,
			status: $rule->status,
			id: $rule->id
		);
	}

	/**
	 * Normalize a submitted amount, treating an empty string as absent.
	 *
	 * An absent amount is not zero: it is what tells the validator the rule does
	 * not define that kind of amount at all.
	 *
	 * @param mixed $value Submitted value.
	 * @return string|null
	 */
	private function amount_or_null( $value ): ?string {
		if ( null === $value ) {
			return null;
		}

		$amount = trim( (string) $value );

		return '' === $amount ? null : $amount;
	}

	/**
	 * Shape a price rule for the response.
	 *
	 * @param PriceRule $rule Stored rule.
	 * @return array<string, mixed>
	 */
	private function prepare_item( PriceRule $rule ): array {
		return array(
			'id'                  => $rule->id,
			'list_id'             => $rule->list_id,
			'updated_via'         => $rule->updated_via->value,
			'owner'               => $rule->owner->value,
			'target_type'         => $rule->target_type->value,
			'target_id'           => $rule->target_id,
			'discount_class'      => $rule->discount_class,
			'min_quantity'        => $rule->min_quantity,
			'date_start'          => $rule->date_start,
			'date_end'            => $rule->date_end,
			'amount_type'         => $rule->amount_type->value,
			'unit_price'          => $rule->unit_price,
			'line_discount_pct'   => $rule->line_discount_pct,
			'allow_line_discount' => $rule->allow_line_discount,
			'status'              => $rule->status->value,
			'date_created'        => $rule->date_created,
			'date_modified'       => $rule->date_modified,
		);
	}

	/**
	 * The arguments a write accepts.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function field_args(): array {
		return array(
			// Bounds mirror the columns in Install\Schema, so the API never
			// accepts a value the table would silently truncate.
			'target_type'         => array(
				'description' => __( 'What the rule prices.', 'businesscentralconnector' ),
				'type'        => 'string',
				'enum'        => array_column( TargetType::cases(), 'value' ),
			),
			'target_id'           => array(
				'description' => __( 'Product or variation id.', 'businesscentralconnector' ),
				'type'        => 'integer',
			),
			'discount_class'      => array(
				'description' => __( 'Discount-class code, for a discount-class rule.', 'businesscentralconnector' ),
				'type'        => 'string',
				'maxLength'   => 20,
			),
			'min_quantity'        => array(
				'description' => __( 'Quantity at or above which the rule applies.', 'businesscentralconnector' ),
				'type'        => 'string',
			),
			'date_start'          => array(
				'description' => __( 'Inclusive start bound, omitted for an open bound.', 'businesscentralconnector' ),
				'type'        => array( 'string', 'null' ),
			),
			'date_end'            => array(
				'description' => __( 'Inclusive end bound, omitted for an open bound.', 'businesscentralconnector' ),
				'type'        => array( 'string', 'null' ),
			),
			'amount_type'         => array(
				'description' => __( 'What the rule defines; inherited from the list when omitted.', 'businesscentralconnector' ),
				'type'        => 'string',
				'enum'        => array_column( AmountType::cases(), 'value' ),
			),
			'unit_price'          => array(
				'description' => __( 'Unit price in store currency, as a string.', 'businesscentralconnector' ),
				'type'        => array( 'string', 'null' ),
			),
			'line_discount_pct'   => array(
				'description' => __( 'Line-discount percentage, as a string.', 'businesscentralconnector' ),
				'type'        => array( 'string', 'null' ),
			),
			'allow_line_discount' => array(
				'description' => __( 'Whether line discounts may apply to this price.', 'businesscentralconnector' ),
				'type'        => 'boolean',
			),
			'status'              => array(
				'description' => __( 'Lifecycle state; setting it to active re-runs duplicate validation.', 'businesscentralconnector' ),
				'type'        => 'string',
				'enum'        => array_column( Status::cases(), 'value' ),
			),
		);
	}

	/**
	 * The arguments a collection read accepts.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_collection_params() {
		return array_merge(
			$this->collection_args(),
			array(
				'orderby' => array(
					'description' => __( 'Column to sort by.', 'businesscentralconnector' ),
					'type'        => 'string',
					'default'     => 'id',
					'enum'        => array( 'id', 'min_quantity', 'status', 'date_created', 'date_modified' ),
				),
				'status'  => array(
					'description' => __( 'Limit results to one lifecycle state.', 'businesscentralconnector' ),
					'type'        => 'string',
					'enum'        => array_column( Status::cases(), 'value' ),
				),
			)
		);
	}
}
