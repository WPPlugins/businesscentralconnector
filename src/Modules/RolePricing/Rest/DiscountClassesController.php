<?php
/**
 * Discount-class registry REST controller.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Code;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\DiscountClass;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Channel;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\DiscountClassRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceListRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceRuleRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\ErrorCodes;

defined( 'ABSPATH' ) || exit;

/**
 * The `/discount-classes` endpoints (§6.3, §6.6.6).
 *
 * A class is addressed by its numeric `id` (PRC-R-041) — a code may be all
 * digits, so the two cannot share the URL — and synced by its code: a
 * collection POST upserts on it, `?code=` finds it, and it never changes once
 * created. Codes follow {@see Code} (PRC-R-040): stored in capitals, so a push
 * that re-sends `chairs` updates the row created as `Chairs` rather than
 * colliding with it (PRC-AC-027).
 *
 * Deletion is refused while any price rule still references the code
 * (PRC-R-023) — there is deliberately no force cascade, so a class a rule
 * depends on can never be orphaned by a sweep. A class referenced only by
 * product membership deletes cleanly: the dangling meta is harmless, and those
 * products simply stop matching class rules.
 *
 * Product membership does not live here: it travels on the standard product
 * record as `_bccentralconnector_discount_class` meta ({@see \Synfynal\BusinessCentralConnector\Modules\RolePricing\Classes\ClassAssignment}),
 * so CSV import/export and duplication carry it with no dedicated endpoint.
 */
final class DiscountClassesController extends Controller {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'discount-classes';

	/**
	 * Discount-class storage.
	 *
	 * @var DiscountClassRepository
	 */
	private DiscountClassRepository $classes;

	/**
	 * Price rule storage, for the deletion gate.
	 *
	 * @var PriceRuleRepository
	 */
	private PriceRuleRepository $rules;

	/**
	 * Price list storage, to name the lists a blocked delete points at.
	 *
	 * @var PriceListRepository
	 */
	private PriceListRepository $lists;

	/**
	 * Constructor.
	 *
	 * @param DiscountClassRepository $classes Discount-class storage.
	 * @param PriceRuleRepository     $rules   Price rule storage.
	 * @param PriceListRepository     $lists   Price list storage.
	 */
	public function __construct( DiscountClassRepository $classes, PriceRuleRepository $rules, PriceListRepository $lists ) {
		$this->classes = $classes;
		$this->rules   = $rules;
		$this->lists   = $lists;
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
				'args'   => array( 'id' => $this->id_arg( __( 'Discount-class id.', 'businesscentralconnector' ) ) ),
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
	 * Read a page of discount classes.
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

		$args  = $this->query_args( $request );
		$items = array_map(
			fn( DiscountClass $discount_class ): array => $this->prepare_item( $discount_class ),
			$this->classes->find_all( $filters, $args )
		);

		return $this->collection_response( $items, $this->classes->count( $filters ), $request );
	}

	/**
	 * Read one discount class.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ) {
		$discount_class = $this->classes->get( (int) $request['id'] );

		if ( null === $discount_class ) {
			return $this->not_found( __( 'That discount class does not exist.', 'businesscentralconnector' ) );
		}

		return new \WP_REST_Response( $this->prepare_item( $discount_class ) );
	}

	/**
	 * Create a discount class, or upsert it on its code.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ) {
		$fields  = $this->submitted_fields( $request );
		$code    = Code::normalize( (string) ( $fields['code'] ?? '' ) );
		$existed = '' !== $code && $this->classes->exists( $code );

		$result = $this->save( $fields );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, $existed ? 200 : 201 );
	}

	/**
	 * Update one discount class's name.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$result = $this->save( $this->submitted_fields( $request ), (int) $request['id'] );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result );
	}

	/**
	 * Delete one discount class, unless a rule still references it.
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
	 * Create a class, update the one already holding this code, or update one by id.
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

		$discount_class = new DiscountClass(
			code: null === $existing ? (string) $fields['code'] : $existing->code,
			name: $name,
			updated_via: $channel
		);

		$stored_id = null === $existing
			? $this->classes->create( $discount_class )
			: ( $this->classes->update( (int) $existing->id, $discount_class ) ? (int) $existing->id : 0 );

		if ( 0 === $stored_id ) {
			return $this->write_failed( __( 'The discount class could not be saved.', 'businesscentralconnector' ), 500 );
		}

		$saved = $this->classes->get( $stored_id );

		if ( null === $saved ) {
			return $this->not_found( __( 'That discount class does not exist.', 'businesscentralconnector' ) );
		}

		$item = $this->prepare_item( $saved );

		return null === $existing ? $item : $this->note_overwrite( $item, $existing->updated_via, $channel );
	}

	/**
	 * The class a collection POST upserts on, after checking its code.
	 *
	 * @param array<string, mixed> $fields Writable fields the caller sent.
	 * @return DiscountClass|null|\WP_Error The class holding the code, null for a new one.
	 */
	private function find_for_upsert( array $fields ) {
		$code = Code::normalize( (string) ( $fields['code'] ?? '' ) );

		if ( '' === $code ) {
			return ErrorCodes::invalid_field( 'code', __( 'Enter a discount class code.', 'businesscentralconnector' ) );
		}

		if ( ! Code::is_valid( $code ) ) {
			return ErrorCodes::invalid_field(
				'code',
				__( 'A discount class code may be up to 20 characters and cannot contain control characters such as tabs or line breaks.', 'businesscentralconnector' )
			);
		}

		return $this->classes->find( $code );
	}

	/**
	 * The class a write by id updates, refusing a change to its code (PRC-R-041).
	 *
	 * A payload may repeat the stored code — in any casing — so a client that
	 * PUTs back what it read is not refused.
	 *
	 * @param array<string, mixed> $fields Writable fields the caller sent.
	 * @param int                  $id     Row id.
	 * @return DiscountClass|\WP_Error
	 */
	private function find_for_update( array $fields, int $id ) {
		$existing = $this->classes->get( $id );

		if ( null === $existing ) {
			return $this->not_found( __( 'That discount class does not exist.', 'businesscentralconnector' ) );
		}

		if ( array_key_exists( 'code', $fields ) && Code::normalize( (string) $fields['code'] ) !== $existing->code ) {
			return ErrorCodes::error(
				ErrorCodes::CODE_IMMUTABLE,
				__( 'A discount class code cannot be changed. Create a class with the new code, move its products and price rules to it, then delete this one.', 'businesscentralconnector' ),
				400,
				array( 'field' => 'code' )
			);
		}

		return $existing;
	}

	/**
	 * Delete a class once no rule references it (PRC-R-023).
	 *
	 * @param int $id Row id.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function remove( int $id ) {
		$discount_class = $this->classes->get( $id );

		if ( null === $discount_class ) {
			return $this->not_found( __( 'That discount class does not exist.', 'businesscentralconnector' ) );
		}

		$rule_count = $this->rules->count_by_discount_class( $discount_class->code );

		if ( $rule_count > 0 ) {
			$list_names = $this->list_names_using( $discount_class->code );

			return ErrorCodes::error(
				ErrorCodes::CLASS_IN_USE,
				sprintf(
					/* translators: 1: number of price rules referencing the class, 2: comma-separated price list names. */
					_n(
						'This discount class is used by %1$d rule in %2$s. Delete that rule before deleting the class.',
						'This discount class is used by %1$d rules in %2$s. Delete those rules before deleting the class.',
						$rule_count,
						'businesscentralconnector'
					),
					$rule_count,
					implode( ', ', $list_names )
				),
				409,
				array(
					'rule_count'  => $rule_count,
					'price_lists' => $list_names,
				)
			);
		}

		$item = $this->prepare_item( $discount_class );

		if ( ! $this->classes->delete( (int) $discount_class->id ) ) {
			return $this->write_failed( __( 'The discount class could not be deleted.', 'businesscentralconnector' ), 500 );
		}

		return array(
			'deleted'  => true,
			'previous' => $item,
		);
	}

	/**
	 * The names of the price lists whose rules reference a class code.
	 *
	 * Sorted so the message reads the same twice running. A rule always belongs
	 * to a list, so an id that no longer resolves means orphaned data: it is
	 * reported as `#id` rather than dropped, which keeps the sentence whole and
	 * still points somewhere. Only the refusal path runs this, so the per-list
	 * lookup costs nothing on a successful delete.
	 *
	 * @param string $code Discount-class code.
	 * @return string[]
	 */
	private function list_names_using( string $code ): array {
		$names = array();

		foreach ( $this->rules->list_ids_by_discount_class( $code ) as $list_id ) {
			$list = $this->lists->find( $list_id );

			$names[] = null === $list || '' === $list->name
				? sprintf( '#%d', $list_id )
				: $list->name;
		}

		sort( $names );

		return $names;
	}

	/**
	 * Shape a discount class for the response.
	 *
	 * @param DiscountClass $discount_class Stored class.
	 * @return array<string, mixed>
	 */
	private function prepare_item( DiscountClass $discount_class ): array {
		return array(
			'id'            => $discount_class->id,
			'code'          => $discount_class->code,
			'name'          => $discount_class->name,
			'updated_via'   => $discount_class->updated_via->value,
			'date_created'  => $discount_class->date_created,
			'date_modified' => $discount_class->date_modified,
		);
	}

	/**
	 * The writable fields of a discount class.
	 *
	 * `code` is create-only — the natural key — and `name` mirrors its
	 * varchar(255).
	 *
	 * The code's rule is deliberately not schema: core validates args before the
	 * callback runs, so a `pattern` answered a mistyped code with its own
	 * "Invalid parameter(s): code" and the specific message {@see self::save()}
	 * writes never got a chance, and a `maxLength` would count the spaces a code
	 * is trimmed of (PRC-R-040). `save()` bounds it to the column instead.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function field_args(): array {
		return array(
			'code' => array(
				'description' => __( 'The discount-class code: up to 20 characters, trimmed and stored in capitals, unique regardless of case. Cannot be changed once created.', 'businesscentralconnector' ),
				'type'        => 'string',
			),
			'name' => array(
				'description' => __( 'Human-readable name of the discount class.', 'businesscentralconnector' ),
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
					'description' => __( 'Limit results to the class holding this code, in any casing.', 'businesscentralconnector' ),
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
