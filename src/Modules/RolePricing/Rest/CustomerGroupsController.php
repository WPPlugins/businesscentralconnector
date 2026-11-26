<?php
/**
 * Customer-group registry REST controller.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Code;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\CustomerGroup;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Channel;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\CustomerGroupRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceListRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\ErrorCodes;

defined( 'ABSPATH' ) || exit;

/**
 * The `/pricing-groups` and `/line-discount-groups` endpoints (§6.4, §6.6.6).
 *
 * One class, registered twice — once per registry — because the two registries
 * are identical in shape and differ only in which table they write and which
 * list audience targets them (spec §5.1). Registering it twice rather than
 * copying it is what makes it impossible for the two endpoints to drift apart
 * in validation or in error vocabulary.
 *
 * A group is addressed by its numeric `id` (PRC-R-041) — a code may be all
 * digits, so the two cannot share the URL — and synced by its code: a
 * collection POST upserts on it, `?code=` finds it, and it never changes once
 * created. Codes follow {@see Code} (PRC-R-040). The same code in the two
 * registries is two unrelated groups, so nothing here ever looks in the other
 * table.
 *
 * A group is targetable the moment it exists — there is no mapping step
 * (PRC-R-029 supersedes v0.1's PRC-R-024). Deletion is refused while a price
 * list still targets the group; a group held only as customer memberships
 * deletes cleanly, and the dangling membership meta is harmless (PRC-AC-053).
 */
final class CustomerGroupsController extends Controller {

	/**
	 * Route base, set from the registry this instance serves.
	 *
	 * @var string
	 */
	protected $rest_base;

	/**
	 * Every base this controller answers on, one per registry.
	 *
	 * The property above is set per instance, so this is the only place the full
	 * surface is visible — to a reader, and to `bin/check-user-guide.php`, which
	 * resolves the guide's endpoint cards against the routes a controller
	 * declares.
	 *
	 * @var string[]
	 */
	public const REST_BASES = array( 'pricing-groups', 'line-discount-groups' );

	/**
	 * The registry this instance serves.
	 *
	 * @var GroupRegistry
	 */
	private GroupRegistry $registry;

	/**
	 * Group storage for this registry.
	 *
	 * @var CustomerGroupRepository
	 */
	private CustomerGroupRepository $groups;

	/**
	 * Price list storage, for the deletion gate.
	 *
	 * @var PriceListRepository
	 */
	private PriceListRepository $lists;

	/**
	 * Constructor.
	 *
	 * @param CustomerGroupRepository $groups Group storage, already bound to one registry.
	 * @param PriceListRepository     $lists  Price list storage.
	 */
	public function __construct( CustomerGroupRepository $groups, PriceListRepository $lists ) {
		$this->groups    = $groups;
		$this->lists     = $lists;
		$this->registry  = $groups->registry();
		$this->rest_base = GroupRegistry::PRICING === $this->registry
			? self::REST_BASES[0]
			: self::REST_BASES[1];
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
				'args'   => array( 'id' => $this->id_arg( __( 'Customer group id.', 'businesscentralconnector' ) ) ),
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => $this->field_args(),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'delete_item_permissions_check' ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Read a page of this registry's groups.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ) {
		$filters = array();

		foreach ( array( 'updated_via', 'code' ) as $filter ) {
			$value = $request->get_param( $filter );

			if ( null !== $value && '' !== $value ) {
				$filters[ $filter ] = (string) $value;
			}
		}

		$items = array_map(
			fn( CustomerGroup $group ): array => $this->prepare_item( $group ),
			$this->groups->find_all( $filters, $this->query_args( $request ) )
		);

		return $this->collection_response( $items, $this->groups->count( $filters ), $request );
	}

	/**
	 * Read one group.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ) {
		$group = $this->groups->get( (int) $request['id'] );

		if ( null === $group ) {
			return $this->not_found( $this->missing_message() );
		}

		return new \WP_REST_Response( $this->prepare_item( $group ) );
	}

	/**
	 * Create a group, or upsert it on its code.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ) {
		$fields  = $this->submitted_fields( $request );
		$code    = Code::normalize( (string) ( $fields['code'] ?? '' ) );
		$existed = '' !== $code && $this->groups->exists( $code );

		$result = $this->save( $fields );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, $existed ? 200 : 201 );
	}

	/**
	 * Update one group's name.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$result = $this->save( $this->submitted_fields( $request ), (int) $request['id'] );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result );
	}

	/**
	 * Delete one group, unless a price list still targets it.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ) {
		$result = $this->remove( (int) $request['id'] );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result );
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
				if ( 'delete' === $operation ) {
					return $this->remove( (int) ( $item['id'] ?? 0 ) );
				}

				$id = 'update' === $operation ? (int) ( $item['id'] ?? 0 ) : null;

				return $this->save( $this->writable( $item ), $id );
			}
		);

		return is_wp_error( $results ) ? $results : new \WP_REST_Response( $results );
	}

	/**
	 * Create a group, update the one already holding this code, or update one by id.
	 *
	 * @param array<string, mixed> $fields Writable fields the caller sent.
	 * @param int|null             $id     Row id, when the write addresses one.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function save( array $fields, ?int $id = null ) {
		$shape = $this->validate_fields( $fields );

		if ( is_wp_error( $shape ) ) {
			return $shape;
		}

		$existing = null === $id ? $this->find_for_upsert( $fields ) : $this->find_for_update( $fields, $id );

		if ( is_wp_error( $existing ) ) {
			return $existing;
		}

		$channel = $this->channel();
		$name    = array_key_exists( 'name', $fields )
			? (string) $fields['name']
			: ( null === $existing ? '' : $existing->name );

		$group = new CustomerGroup(
			registry: $this->registry,
			code: null === $existing ? (string) $fields['code'] : $existing->code,
			name: $name,
			updated_via: $channel
		);

		$stored_id = null === $existing
			? $this->groups->create( $group )
			: ( $this->groups->update( (int) $existing->id, $group ) ? (int) $existing->id : 0 );

		if ( 0 === $stored_id ) {
			return $this->write_failed( __( 'The customer group could not be saved.', 'businesscentralconnector' ), 500 );
		}

		$saved = $this->groups->get( $stored_id );

		if ( null === $saved ) {
			return $this->not_found( $this->missing_message() );
		}

		$item = $this->prepare_item( $saved );

		return null === $existing ? $item : $this->note_overwrite( $item, $existing->updated_via, $channel );
	}

	/**
	 * The group a collection POST upserts on, after checking its code.
	 *
	 * @param array<string, mixed> $fields Writable fields the caller sent.
	 * @return CustomerGroup|null|\WP_Error The group holding the code, null for a new one.
	 */
	private function find_for_upsert( array $fields ) {
		$code = Code::normalize( (string) ( $fields['code'] ?? '' ) );

		if ( '' === $code ) {
			return ErrorCodes::invalid_field( 'code', __( 'Enter a group code.', 'businesscentralconnector' ) );
		}

		if ( ! Code::is_valid( $code ) ) {
			return ErrorCodes::invalid_field(
				'code',
				__( 'A group code may be up to 20 characters and cannot contain control characters such as tabs or line breaks.', 'businesscentralconnector' )
			);
		}

		return $this->groups->find( $code );
	}

	/**
	 * The group a write by id updates, refusing a change to its code (PRC-R-041).
	 *
	 * A payload may repeat the stored code — in any casing — so a client that
	 * PUTs back what it read is not refused.
	 *
	 * @param array<string, mixed> $fields Writable fields the caller sent.
	 * @param int                  $id     Row id.
	 * @return CustomerGroup|\WP_Error
	 */
	private function find_for_update( array $fields, int $id ) {
		$existing = $this->groups->get( $id );

		if ( null === $existing ) {
			return $this->not_found( $this->missing_message() );
		}

		if ( array_key_exists( 'code', $fields ) && Code::normalize( (string) $fields['code'] ) !== $existing->code ) {
			return ErrorCodes::error(
				ErrorCodes::CODE_IMMUTABLE,
				__( 'A group code cannot be changed. Create a group with the new code, move its customers and price rules to it, then delete this one.', 'businesscentralconnector' ),
				400,
				array( 'field' => 'code' )
			);
		}

		return $existing;
	}

	/**
	 * Delete a group once no list targets it (PRC-R-029, PRC-AC-053).
	 *
	 * Memberships are deliberately not a blocker: a dangling membership breaks
	 * nothing, and those customers simply stop matching the group's rules. A
	 * *list* is different — deleting the group its audience names would leave
	 * rules that can never match again.
	 *
	 * @param int $id Row id.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function remove( int $id ) {
		$group = $this->groups->get( $id );

		if ( null === $group ) {
			return $this->not_found( $this->missing_message() );
		}

		$list_names = $this->list_names_targeting( $group->code );

		if ( array() !== $list_names ) {
			return ErrorCodes::error(
				ErrorCodes::GROUP_IN_USE,
				sprintf(
					/* translators: 1: number of price lists targeting the group, 2: comma-separated price list names. */
					_n(
						'This group is targeted by %1$d price list (%2$s). Delete or re-source it before deleting the group.',
						'This group is targeted by %1$d price lists (%2$s). Delete or re-source them before deleting the group.',
						count( $list_names ),
						'businesscentralconnector'
					),
					count( $list_names ),
					implode( ', ', $list_names )
				),
				409,
				array(
					'list_count'  => count( $list_names ),
					'price_lists' => $list_names,
					'registry'    => $this->registry->value,
				)
			);
		}

		$item = $this->prepare_item( $group );

		if ( ! $this->groups->delete( (int) $group->id ) ) {
			return $this->write_failed( __( 'The customer group could not be deleted.', 'businesscentralconnector' ), 500 );
		}

		return array(
			'deleted'  => true,
			'previous' => $item,
		);
	}

	/**
	 * The names of the price lists whose audience is this group.
	 *
	 * Scoped to this registry's audience type, so a same-named group in the
	 * other registry never blocks a delete here. Sorted so the message reads the
	 * same twice running.
	 *
	 * @param string $code Group code, as the registry stores it.
	 * @return string[]
	 */
	private function list_names_targeting( string $code ): array {
		$names = array();

		$lists = $this->lists->find_all(
			array(
				'audience_type'  => $this->registry->audience_type()->value,
				'audience_value' => $code,
			)
		);

		foreach ( $lists as $list ) {
			$names[] = '' === $list->name ? sprintf( '#%d', (int) $list->id ) : $list->name;
		}

		sort( $names );

		return $names;
	}

	/**
	 * Shape a group for the response.
	 *
	 * @param CustomerGroup $group Stored group.
	 * @return array<string, mixed>
	 */
	private function prepare_item( CustomerGroup $group ): array {
		return array(
			'id'            => $group->id,
			'code'          => $group->code,
			'name'          => $group->name,
			'registry'      => $group->registry->value,
			'updated_via'   => $group->updated_via->value,
			'date_created'  => $group->date_created,
			'date_modified' => $group->date_modified,
		);
	}

	/**
	 * The "no such group" message, naming the registry it was looked for in.
	 *
	 * @return string
	 */
	private function missing_message(): string {
		return GroupRegistry::PRICING === $this->registry
			? __( 'That pricing group does not exist.', 'businesscentralconnector' )
			: __( 'That line discount group does not exist.', 'businesscentralconnector' );
	}

	/**
	 * The writable fields of a customer group.
	 *
	 * `code` is create-only — the natural key — and `name` mirrors its
	 * varchar(255). The code's rule is enforced in {@see self::save()} rather than
	 * as a schema `maxLength`, because it is counted after trimming: a code
	 * padded with spaces is still a valid 20-character code (PRC-R-040).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function field_args(): array {
		return array(
			'code' => array(
				'description' => __( 'The group code: up to 20 characters, trimmed and stored in capitals, unique regardless of case within this registry. Cannot be changed once created.', 'businesscentralconnector' ),
				'type'        => 'string',
			),
			'name' => array(
				'description' => __( 'Human-readable name of the group.', 'businesscentralconnector' ),
				'type'        => 'string',
				'maxLength'   => 255,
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
					'default'     => 'code',
					'enum'        => array( 'id', 'code', 'name', 'date_created', 'date_modified' ),
				),
				'code'        => array(
					'description' => __( 'Limit results to the group holding this code, in any casing.', 'businesscentralconnector' ),
					'type'        => 'string',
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
