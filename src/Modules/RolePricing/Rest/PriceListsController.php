<?php
/**
 * Price lists REST controller.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\AmountType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\AudienceType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Channel;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceList;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Status;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Lifecycle\ListLifecycle;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceListRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceRuleRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\ErrorCodes;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\ListValidator;

defined( 'ABSPATH' ) || exit;

/**
 * The `/price-lists` endpoints (§6.5.6).
 *
 * A collection POST always creates; lists are addressed by id afterwards. What
 * keeps a replayed sweep from creating a second list is the idempotency key
 * (PRC-R-026), and what keeps it from reverting store-authored pricing is the
 * `owner` stamp plus the force flag (PRC-R-019) — not a key the integrator
 * assigned. A push may never match a list by name or by content: that is the
 * fallback whose absence is the isolation guarantee.
 */
final class PriceListsController extends Controller {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'price-lists';

	/**
	 * Price list storage.
	 *
	 * @var PriceListRepository
	 */
	private PriceListRepository $lists;

	/**
	 * Price rule storage, for cascading deletes.
	 *
	 * @var PriceRuleRepository
	 */
	private PriceRuleRepository $rules;

	/**
	 * Header validation.
	 *
	 * @var ListValidator
	 */
	private ListValidator $validator;

	/**
	 * Status transitions.
	 *
	 * @var ListLifecycle
	 */
	private ListLifecycle $lifecycle;

	/**
	 * Constructor.
	 *
	 * @param PriceListRepository $lists     Price list storage.
	 * @param PriceRuleRepository $rules     Price rule storage.
	 * @param ListValidator       $validator Header validation.
	 * @param ListLifecycle       $lifecycle Status transitions.
	 */
	public function __construct(
		PriceListRepository $lists,
		PriceRuleRepository $rules,
		ListValidator $validator,
		ListLifecycle $lifecycle
	) {
		$this->lists     = $lists;
		$this->rules     = $rules;
		$this->validator = $validator;
		$this->lifecycle = $lifecycle;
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
					'args'                => $this->field_args(),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/batch',
			array(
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
				'args'   => array( 'id' => $this->id_arg( __( 'Price list id.', 'businesscentralconnector' ) ) ),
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
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/duplicate',
			array(
				'args' => array( 'id' => $this->id_arg( __( 'Price list id.', 'businesscentralconnector' ) ) ),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'duplicate_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
				),
			)
		);
	}

	/**
	 * Read a page of price lists, optionally as a delta sweep.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ) {
		$filters = array();

		foreach ( array( 'status', 'owner', 'updated_via' ) as $filter ) {
			$value = $request->get_param( $filter );

			if ( null !== $value && '' !== $value ) {
				$filters[ $filter ] = $value;
			}
		}

		$args = $this->query_args( $request );

		$items = array_map(
			fn( PriceList $price_list ): array => $this->prepare_item( $price_list ),
			$this->lists->find_all( $filters, $args )
		);

		return $this->collection_response( $items, $this->lists->count( $filters, $args ), $request );
	}

	/**
	 * Read one price list.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ) {
		$price_list = $this->lists->find( (int) $request['id'] );

		if ( null === $price_list ) {
			return $this->not_found( __( 'That price list does not exist.', 'businesscentralconnector' ) );
		}

		return new \WP_REST_Response( $this->prepare_item( $price_list ) );
	}

	/**
	 * Create a price list, honouring the create idempotency key (PRC-R-026).
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ) {
		$fields = $this->submitted_fields( $request );
		$key    = IdempotencyStore::key( $request );

		if ( '' !== $key ) {
			$replay = IdempotencyStore::replay( $key, $fields );

			if ( is_wp_error( $replay ) ) {
				return $replay;
			}

			// Returned even when the created list has since been deleted: a
			// replay must never resurrect pricing the store removed (AC-059).
			if ( null !== $replay ) {
				return new \WP_REST_Response( $replay, 201 );
			}
		}

		$result = $this->save( $fields );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( '' !== $key ) {
			IdempotencyStore::remember( $key, $fields, $result );
		}

		return new \WP_REST_Response( $result, 201 );
	}

	/**
	 * Update one price list, running any status transition it asks for.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$result = $this->apply_update( (int) $request['id'], $this->submitted_fields( $request ), (bool) $request->get_param( 'force' ) );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result );
	}

	/**
	 * Delete one price list and its rules.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ) {
		$result = $this->remove( (int) $request['id'], (bool) $request->get_param( 'force' ) );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result );
	}

	/**
	 * Copy a list into a fresh store-keyed draft (PRC-AC-047).
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function duplicate_item( $request ) {
		$source = $this->lists->find( (int) $request['id'] );

		if ( null === $source ) {
			return $this->not_found( __( 'That price list does not exist.', 'businesscentralconnector' ) );
		}

		$copy_id = $this->lifecycle->duplicate( $source, $this->channel() );
		$copy    = 0 === $copy_id ? null : $this->lists->find( $copy_id );

		if ( null === $copy ) {
			// The caller sent no payload to be wrong about: a failure here is
			// the copy's own writes being refused, and ListLifecycle has already
			// rolled back whatever partial copy it made.
			return $this->write_failed(
				__( 'The price list could not be copied.', 'businesscentralconnector' ),
				500
			);
		}

		return new \WP_REST_Response( $this->prepare_item( $copy ), 201 );
	}

	/**
	 * Run a batch of creates, updates and deletes.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function batch_items( $request ) {
		$results = BatchHandler::run(
			$request,
			function ( string $operation, array $item ) {
				if ( 'create' === $operation ) {
					return $this->save( $this->writable( $item ) );
				}

				if ( 'update' === $operation ) {
					return $this->apply_update( (int) ( $item['id'] ?? 0 ), $this->writable( $item ), ! empty( $item['force'] ) );
				}

				return $this->remove( (int) ( $item['id'] ?? 0 ), ! empty( $item['force'] ) );
			}
		);

		return is_wp_error( $results ) ? $results : new \WP_REST_Response( $results );
	}

	/**
	 * Create a list.
	 *
	 * @param array<string, mixed> $fields Writable fields the caller sent.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function save( array $fields ) {
		// On the batch path nothing has vetted these values yet, and casting an
		// array to string emits a PHP warning that a site with display errors on
		// would put into the REST response.
		$shape = $this->validate_fields( $fields );

		if ( is_wp_error( $shape ) ) {
			return $shape;
		}

		return $this->insert( $fields );
	}

	/**
	 * Insert a new list.
	 *
	 * Reached only through {@see self::save()}, which has already run the field
	 * schema over `$fields`.
	 *
	 * @param array<string, mixed> $fields Writable fields the caller sent.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function insert( array $fields ) {
		$channel    = $this->channel();
		$price_list = $this->hydrate( $fields, null, $channel, $channel );
		$validated  = $this->validator->validate( $price_list );

		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		$price_list = $this->canonicalize( $price_list );

		// The row is born draft even when the caller asked for active, so that
		// reaching active always goes through the one transition that runs
		// duplicate validation rather than through a second, unvalidated path.
		$id = $this->lists->create( $this->at_status( $price_list, Status::DRAFT ) );

		if ( 0 === $id ) {
			// Not a payload problem: validation passed above, so reaching here
			// means the database refused the insert.
			return $this->write_failed(
				__( 'The price list could not be saved.', 'businesscentralconnector' ),
				500
			);
		}

		$stored = $this->lists->find( $id );

		if ( null === $stored ) {
			return $this->not_found( __( 'That price list does not exist.', 'businesscentralconnector' ) );
		}

		if ( Status::DRAFT !== $price_list->status ) {
			return $this->transition( $stored, $price_list->status );
		}

		return $this->prepare_item( $stored );
	}

	/**
	 * Update an existing list, then run any status transition it asked for.
	 *
	 * @param int                  $id     List id.
	 * @param array<string, mixed> $fields Writable fields the caller sent.
	 * @param bool                 $force  Whether the request crossed the ownership boundary knowingly.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function apply_update( int $id, array $fields, bool $force = false ) {
		$existing = $this->lists->find( $id );

		if ( null === $existing ) {
			return $this->not_found( __( 'That price list does not exist.', 'businesscentralconnector' ) );
		}

		$shape = $this->validate_fields( $fields );

		if ( is_wp_error( $shape ) ) {
			return $shape;
		}

		$owned = $this->check_ownership( $existing->owner, $force, $id );

		if ( is_wp_error( $owned ) ) {
			return $owned;
		}

		$channel = $this->channel();
		$gate    = $this->check_edit_gate( $existing, $channel, $fields );

		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		// The header is saved at its current status; the transition, and with it
		// duplicate validation, runs afterwards against the saved rows.
		$merged = $this->merge( $existing->to_row(), $fields );

		$updated = $this->hydrate( $merged, $id, $channel, $existing->owner );

		$frozen = $this->validator->check_audience_freeze( $existing, $updated );

		if ( is_wp_error( $frozen ) ) {
			return $frozen;
		}

		$validated = $this->validator->validate( $updated );

		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		$updated = $this->canonicalize( $updated );

		if ( ! $this->lists->update( $id, $this->at_status( $updated, $existing->status ) ) ) {
			return $this->write_failed(
				__( 'The price list could not be saved.', 'businesscentralconnector' )
			);
		}

		$stored = $this->lists->find( $id );

		if ( null === $stored ) {
			return $this->not_found( __( 'That price list does not exist.', 'businesscentralconnector' ) );
		}

		$response = $updated->status === $existing->status
			? $this->prepare_item( $stored )
			: $this->transition( $stored, $updated->status );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return $this->note_overwrite( $response, $existing->updated_via, $channel );
	}

	/**
	 * Delete a list and its rules.
	 *
	 * @param int  $id    List id.
	 * @param bool $force Whether the caller crossed the ownership boundary knowingly.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function remove( int $id, bool $force ) {
		$price_list = $this->lists->find( $id );

		if ( null === $price_list ) {
			return $this->not_found( __( 'That price list does not exist.', 'businesscentralconnector' ) );
		}

		if ( Status::ACTIVE === $price_list->status ) {
			return ErrorCodes::error(
				ErrorCodes::ACTIVE_LIST_DELETE,
				__( 'Deactivate this list before deleting it.', 'businesscentralconnector' ),
				409
			);
		}

		// PRC-R-019: a reconciliation sweep must not be able to destroy a list
		// the store authored, so crossing that boundary has to be deliberate.
		$owned = $this->check_ownership( $price_list->owner, $force, $id, true );

		if ( is_wp_error( $owned ) ) {
			return $owned;
		}

		// The guard above only asked who authored the *list*. The cascade below
		// deletes rows it never saw, so the rules get the same question.
		$owned_rules = $this->check_owned_rules( $id, $force );

		if ( is_wp_error( $owned_rules ) ) {
			return $owned_rules;
		}

		$item = $this->prepare_item( $price_list );

		// Rules first, and the list only once they are gone: if this fails the
		// list survives as the handle to retry with, whereas deleting the list
		// first would strand rules no screen can reach.
		if ( false === $this->rules->delete_by_list( $id ) ) {
			return $this->write_failed(
				__( "The price list's rules could not be deleted, so the list was kept.", 'businesscentralconnector' ),
				500
			);
		}

		if ( ! $this->lists->delete( $id ) ) {
			return $this->write_failed(
				__( 'The price list could not be deleted.', 'businesscentralconnector' ),
				500
			);
		}

		return array(
			'deleted'  => true,
			'previous' => $item,
		);
	}

	/**
	 * Refuse the cascade when the list holds rules this channel may not delete.
	 *
	 * A machine-owned list can hold rules an admin added in wp-admin, and
	 * PRC-R-019 protects those rows wherever they are reached from — including
	 * through a parent whose own `owner` clears the check. Without this, the
	 * cheapest way for a sweep to destroy store-authored pricing is to delete
	 * the list around it, which is precisely the guarantee §6.5.8 makes.
	 *
	 * Refused whole rather than per rule, unlike replace mode's `prune()`: a
	 * list delete is all-or-nothing, and keeping the store's rules while
	 * deleting the list around them would strand rows no screen can reach.
	 *
	 * @param int  $id    List id.
	 * @param bool $force Whether the caller crossed the ownership boundary knowingly.
	 * @return true|\WP_Error
	 */
	private function check_owned_rules( int $id, bool $force ) {
		$channel = $this->channel();
		$refused = array();

		foreach ( $this->rules->find_all_by_list( $id ) as $rule ) {
			// The same predicate the row-level guard asks, so the two cannot
			// drift into disagreeing about what "owned" means.
			if ( ! Ownership::may_write( $channel, $rule->owner, $force ) ) {
				$refused[] = (int) $rule->id;
			}
		}

		if ( array() === $refused ) {
			return true;
		}

		// Its own message: reusing the row-level "This row was authored in the
		// store" would be read against the list, whose owner is exactly what
		// did not cause the refusal.
		return ErrorCodes::error(
			ErrorCodes::DELETE_REQUIRES_FORCE,
			__( 'This price list holds rules that were authored in the store. Pass force to delete them with it.', 'businesscentralconnector' ),
			409,
			array(
				'id'       => $id,
				'owner'    => Channel::ADMIN->value,
				'rule_ids' => $refused,
			)
		);
	}

	/**
	 * Run a status transition and shape its response.
	 *
	 * @param PriceList $price_list   Stored list.
	 * @param Status    $status Target status.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function transition( PriceList $price_list, Status $status ) {
		$outcome = $this->lifecycle->transition( $price_list, $status );

		if ( is_wp_error( $outcome ) ) {
			return $outcome;
		}

		$stored = $this->lists->find( (int) $price_list->id );

		if ( null === $stored ) {
			return $this->not_found( __( 'That price list does not exist.', 'businesscentralconnector' ) );
		}

		return $this->prepare_item( $stored );
	}

	/**
	 * Store a group audience as the registry holds it (PRC-R-029, PRC-R-040).
	 *
	 * Codes are stored in capitals, so a list pushed against `wholesale` has to
	 * end up holding the registry's `WHOLESALE`: the candidate query matches a
	 * stored audience value against a stored membership exactly, and two
	 * spellings of one group would silently stop matching.
	 *
	 * Runs after validation, which has already established that the group exists
	 * in its own registry — so this only ever re-spells a code, never invents one.
	 * There is nothing to translate here beyond that: a pushed code *is* the
	 * group, and v0.1's group-code mapping step is retired with the role model
	 * itself (PRC-R-024 superseded).
	 *
	 * @param PriceList $price_list Validated list.
	 * @return PriceList
	 */
	private function canonicalize( PriceList $price_list ): PriceList {
		$canonical = $this->validator->canonical_audience_value( $price_list );

		if ( $canonical === $price_list->audience_value ) {
			return $price_list;
		}

		return new PriceList(
			name: $price_list->name,
			updated_via: $price_list->updated_via,
			owner: $price_list->owner,
			audience_type: $price_list->audience_type,
			audience_value: $canonical,
			amount_type: $price_list->amount_type,
			date_start: $price_list->date_start,
			date_end: $price_list->date_end,
			allow_line_discount: $price_list->allow_line_discount,
			status: $price_list->status,
			id: $price_list->id,
			date_created: $price_list->date_created,
			date_modified: $price_list->date_modified
		);
	}

	/**
	 * Build a price list from a row, stamping both channel columns.
	 *
	 * `owner` is passed in rather than read from the row: on a create it is the
	 * writing channel, on an update it is whatever the stored row already holds
	 * (PRC-R-019 — stamped once, never rewritten).
	 *
	 * @param array<string, mixed> $row     Row values.
	 * @param int|null             $id      Existing id, null on create.
	 * @param Channel              $channel Channel performing the write.
	 * @param Channel              $owner   Channel that created the row.
	 * @return PriceList
	 */
	private function hydrate( array $row, ?int $id, Channel $channel, Channel $owner ): PriceList {
		return new PriceList(
			name: (string) ( $row['name'] ?? '' ),
			updated_via: $channel,
			owner: $owner,
			audience_type: AudienceType::tryFrom( (string) ( $row['audience_type'] ?? '' ) ) ?? AudienceType::ALL_CUSTOMERS,
			audience_value: (string) ( $row['audience_value'] ?? '' ),
			amount_type: AmountType::tryFrom( (string) ( $row['amount_type'] ?? '' ) ) ?? AmountType::PRICE,
			date_start: $this->date_or_null( $row['date_start'] ?? null ),
			date_end: $this->date_or_null( $row['date_end'] ?? null ),
			allow_line_discount: (bool) ( $row['allow_line_discount'] ?? true ),
			status: Status::tryFrom( (string) ( $row['status'] ?? '' ) ) ?? Status::DRAFT,
			id: $id
		);
	}

	/**
	 * Rebuild a list at a given status.
	 *
	 * @param PriceList $price_list   Source list.
	 * @param Status    $status Status to hold.
	 * @return PriceList
	 */
	private function at_status( PriceList $price_list, Status $status ): PriceList {
		return $this->hydrate( array_merge( $price_list->to_row(), array( 'status' => $status->value ) ), $price_list->id, $price_list->updated_via, $price_list->owner );
	}

	/**
	 * Shape a price list for the response.
	 *
	 * @param PriceList $price_list Stored list.
	 * @return array<string, mixed>
	 */
	private function prepare_item( PriceList $price_list ): array {
		return array(
			'id'                  => $price_list->id,
			'updated_via'         => $price_list->updated_via->value,
			'owner'               => $price_list->owner->value,
			'name'                => $price_list->name,
			'audience_type'       => $price_list->audience_type->value,
			'audience_value'      => $price_list->audience_value,
			'amount_type'         => $price_list->amount_type->value,
			'date_start'          => $price_list->date_start,
			'date_end'            => $price_list->date_end,
			'allow_line_discount' => $price_list->allow_line_discount,
			'status'              => $price_list->status->value,
			'date_created'        => $price_list->date_created,
			'date_modified'       => $price_list->date_modified,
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
			'name'                => array(
				'description' => __( 'Human-readable name of the list.', 'businesscentralconnector' ),
				'type'        => 'string',
				'maxLength'   => 255,
			),
			'audience_type'       => array(
				'description' => __( "Who the list's rules apply to.", 'businesscentralconnector' ),
				'type'        => 'string',
				'enum'        => array_column( AudienceType::cases(), 'value' ),
			),
			'audience_value'      => array(
				'description' => __( 'Customer id or customer-group code, empty for all customers.', 'businesscentralconnector' ),
				'type'        => 'string',
				'maxLength'   => 100,
			),
			'amount_type'         => array(
				'description' => __( "Default amount kind the list's rules inherit.", 'businesscentralconnector' ),
				'type'        => 'string',
				'enum'        => array_column( AmountType::cases(), 'value' ),
			),
			'date_start'          => array(
				'description' => __( 'Inclusive start bound, omitted for an open bound.', 'businesscentralconnector' ),
				'type'        => array( 'string', 'null' ),
			),
			'date_end'            => array(
				'description' => __( 'Inclusive end bound, omitted for an open bound.', 'businesscentralconnector' ),
				'type'        => array( 'string', 'null' ),
			),
			'allow_line_discount' => array(
				'description' => __( 'Whether line discounts may apply to prices from this list.', 'businesscentralconnector' ),
				'type'        => 'boolean',
			),
			'status'              => array(
				'description' => __( 'Lifecycle state; setting it to active runs duplicate validation.', 'businesscentralconnector' ),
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
				'orderby'     => array(
					'description' => __( 'Column to sort by.', 'businesscentralconnector' ),
					'type'        => 'string',
					'default'     => 'id',
					'enum'        => array( 'id', 'name', 'status', 'date_created', 'date_modified' ),
				),
				'status'      => array(
					'description' => __( 'Limit results to one lifecycle state.', 'businesscentralconnector' ),
					'type'        => 'string',
					'enum'        => array_column( Status::cases(), 'value' ),
				),
				'owner'       => array(
					'description' => __( 'Limit results to rows created by one channel; with modified_after, the sanctioned delta sweep.', 'businesscentralconnector' ),
					'type'        => 'string',
					'enum'        => array_column( Channel::cases(), 'value' ),
				),
				'updated_via' => array(
					'description' => __( 'Limit results to rows last written by one channel.', 'businesscentralconnector' ),
					'type'        => 'string',
					'enum'        => array_column( Channel::cases(), 'value' ),
				),
			)
		);
	}
}
