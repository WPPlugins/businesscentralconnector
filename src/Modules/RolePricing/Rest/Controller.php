<?php
/**
 * Shared plumbing for the module's REST controllers.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Channel;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceList;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Status;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Support\Capabilities;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\Settings;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\ErrorCodes;

defined( 'ABSPATH' ) || exit;

/**
 * Base for every pricing controller.
 *
 * Holds the parts that must behave identically on all of them: the namespace,
 * the authoring capability tier, the channel stamp, the ownership guard, and the
 * upsert merge whose exact semantics §6.5.6 fixes — omitted fields are preserved,
 * an explicit null clears. Subclasses supply the storage and the schema.
 */
abstract class Controller extends \WP_REST_Controller {

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	protected $namespace = Bootstrap::REST_NAMESPACE;

	/**
	 * The writable fields of this resource.
	 *
	 * Derived from the schema rather than listed a second time: a field present
	 * in one list and missing from the other would be accepted by
	 * {@see self::writable()} and then skipped by {@see self::validate_fields()},
	 * which is a silently unvalidated field on the batch path. Keeping one
	 * source of truth makes that drift impossible rather than merely unlikely.
	 *
	 * Read-only columns — identity, the two channel stamps and the timestamps —
	 * are absent from the schema by design, so a caller can never set them.
	 *
	 * Final on purpose: a subclass reintroducing its own list would reintroduce
	 * the drift this derivation exists to prevent.
	 *
	 * @return string[]
	 */
	final protected function writable_fields(): array {
		return array_keys( $this->field_args() );
	}

	/**
	 * Permission callback for reads.
	 *
	 * The read/write split between API keys is enforced upstream by
	 * WooCommerce's own key authentication, which {@see AuthShim} engages for
	 * this namespace; what is checked here is the capability tier (PRC-R-017).
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return true|\WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return Capabilities::check_manage_pricing();
	}

	/**
	 * Permission callback for a single read.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return true|\WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		return Capabilities::check_manage_pricing();
	}

	/**
	 * Permission callback for creates.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return true|\WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		return Capabilities::check_manage_pricing();
	}

	/**
	 * Permission callback for updates.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return true|\WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		return Capabilities::check_manage_pricing();
	}

	/**
	 * Permission callback for deletes.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return true|\WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		return Capabilities::check_manage_pricing();
	}

	/**
	 * The channel to stamp on this write.
	 *
	 * @return Channel
	 */
	protected function channel(): Channel {
		return ChannelResolver::resolve();
	}

	/**
	 * Refuse a machine write against an admin-owned row (PRC-R-019).
	 *
	 * Lives on the base, and is called from here rather than from each
	 * controller, for the reason the 2026-07-21 review found the hard way: a
	 * per-controller gate is one a new write path can be added without.
	 *
	 * @param Channel  $owner     Channel that created the row.
	 * @param bool     $force     Whether the request carried the force flag.
	 * @param int|null $id        Row id, for the machine-readable refusal.
	 * @param bool     $is_delete Whether the operation is a delete.
	 * @return true|\WP_Error
	 */
	protected function check_ownership( Channel $owner, bool $force, ?int $id = null, bool $is_delete = false ) {
		return $is_delete
			? Ownership::check_delete( $this->channel(), $owner, $force, $id )
			: Ownership::check_write( $this->channel(), $owner, $force, $id );
	}

	/**
	 * The writable fields the caller actually sent.
	 *
	 * Read from the raw body rather than `get_params()`, because the latter
	 * folds in schema defaults — which would turn every omitted field into a
	 * submitted one and break the "omitted is preserved" half of the upsert
	 * contract. A field present with a null value survives, and clears.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return array<string, mixed>
	 */
	protected function submitted_fields( \WP_REST_Request $request ): array {
		$body = $request->get_json_params();

		if ( ! is_array( $body ) ) {
			$body = $request->get_body_params();
		}

		return $this->writable( is_array( $body ) ? $body : array() );
	}

	/**
	 * Narrow an item to the fields a caller is allowed to write.
	 *
	 * @param array<string, mixed> $fields Submitted fields.
	 * @return array<string, mixed>
	 */
	protected function writable( array $fields ): array {
		return array_intersect_key( $fields, array_flip( $this->writable_fields() ) );
	}

	/**
	 * Merge submitted fields over a stored row (§6.6.6 upsert semantics).
	 *
	 * @param array<string, mixed> $existing  Stored row.
	 * @param array<string, mixed> $submitted Fields the caller sent.
	 * @return array<string, mixed>
	 */
	protected function merge( array $existing, array $submitted ): array {
		return array_merge( $existing, $submitted );
	}

	/**
	 * The schema for this resource's writable fields, keyed by field name.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	abstract protected function field_args(): array;

	/**
	 * Validate submitted fields against this resource's own schema.
	 *
	 * A single write is validated by core against the `args` its route declares.
	 * A **batch** write is not: the batch routes take one `create`/`update`/
	 * `delete` array, so an item's fields are opaque values core never inspects
	 * — and a batch is how bulk pushes arrive. Running the same schema here
	 * closes that asymmetry once, instead of growing a hand-written guard per
	 * field as each hole is noticed (a null boolean stored as its opposite, a
	 * non-numeric line number collapsing to the key `0`).
	 *
	 * `rest_validate_value_from_schema()` is core's own validator, so the two
	 * channels cannot drift: whatever a single write accepts, a batch accepts.
	 *
	 * @param array<string, mixed> $fields Fields the caller sent.
	 * @return true|\WP_Error
	 */
	protected function validate_fields( array $fields ) {
		$schema = $this->field_args();

		foreach ( $fields as $field => $value ) {
			if ( ! isset( $schema[ $field ] ) ) {
				continue;
			}

			$valid = rest_validate_value_from_schema( $value, $schema[ $field ], $field );

			if ( is_wp_error( $valid ) ) {
				return ErrorCodes::invalid_field( $field, $valid->get_error_message() );
			}
		}

		return true;
	}

	/**
	 * Refuse an admin-channel write against an active price list (PRC-R-020).
	 *
	 * Every route that changes anything belonging to a list runs this, which is
	 * the point of it living on the base: a controller cannot add a write path
	 * and forget the gate. Machine-credentialed writes are exempt on purpose —
	 * unattended sync must not depend on a UI toggle.
	 *
	 * @param PriceList            $price_list Owning list.
	 * @param Channel              $channel    Channel performing the write.
	 * @param array<string, mixed> $fields     Fields being changed on an existing row; empty when the write is not a field edit (a create, a delete).
	 * @return true|\WP_Error
	 */
	protected function check_edit_gate( PriceList $price_list, Channel $channel, array $fields = array() ) {
		if ( Status::ACTIVE !== $price_list->status || Channel::ADMIN !== $channel ) {
			return true;
		}

		if ( Settings::allow_editing_active_lists() ) {
			return true;
		}

		// A status-only change is always allowed: switching the list to draft is
		// exactly how the gated round-trip begins. Creates and deletes pass no
		// fields, so they are never exempt.
		if ( array() !== $fields && array() === array_diff_key( $fields, array( 'status' => true ) ) ) {
			return true;
		}

		return ErrorCodes::error(
			ErrorCodes::ACTIVE_LIST_LOCKED,
			__( 'Switch this price list to draft before editing it.', 'businesscentralconnector' ),
			409
		);
	}

	/**
	 * Report that a push overwrote an edit made in wp-admin (PRC-AC-045).
	 *
	 * Reads `updated_via`, not `owner`: what is being reported is that the row
	 * was last touched in the store, which is exactly the fact `updated_via`
	 * carries and `owner` does not.
	 *
	 * @param array<string, mixed> $item     Response item.
	 * @param Channel              $previous Channel the row was last written by.
	 * @param Channel              $channel  Channel of this write.
	 * @return array<string, mixed>
	 */
	protected function note_overwrite( array $item, Channel $previous, Channel $channel ): array {
		if ( Channel::REST_API === $channel && Channel::ADMIN === $previous ) {
			$item['overwrote_admin_edit'] = true;
			$item['previous_updated_via'] = $previous->value;
		}

		return $item;
	}

	/**
	 * The error returned when a write was rejected by the database.
	 *
	 * Reached when the database refuses the row. Surfacing it matters: a silent
	 * 200 would tell an integrator its push applied and let the two sides drift
	 * apart.
	 *
	 * @param string $message Human-readable, translated message.
	 * @param int    $status  HTTP status; 409 for something the caller can fix, 500 when the database simply refused.
	 * @return \WP_Error
	 */
	protected function write_failed( string $message, int $status = 409 ): \WP_Error {
		return ErrorCodes::error( ErrorCodes::WRITE_FAILED, $message, $status );
	}

	/**
	 * Normalize a submitted date, treating an empty string as an open bound.
	 *
	 * @param mixed $value Submitted value.
	 * @return string|null
	 */
	protected function date_or_null( $value ): ?string {
		$date = null === $value ? '' : trim( (string) $value );

		return '' === $date ? null : $date;
	}

	/**
	 * The `force` delete argument.
	 *
	 * @return array<string, mixed>
	 */
	protected function force_arg(): array {
		return array(
			'description' => __( 'Write or delete a store-owned row from the REST API channel.', 'businesscentralconnector' ),
			'type'        => 'boolean',
			'default'     => false,
		);
	}

	/**
	 * An integer path argument.
	 *
	 * @param string $description Human-readable, translated description.
	 * @return array<string, mixed>
	 */
	protected function id_arg( string $description ): array {
		return array(
			'description'       => $description,
			'type'              => 'integer',
			'sanitize_callback' => 'absint',
		);
	}

	/**
	 * Paging and sorting arguments taken from a collection request.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return array<string, mixed>
	 */
	protected function query_args( \WP_REST_Request $request ): array {
		$per_page = (int) $request->get_param( 'per_page' );
		$page     = max( 1, (int) $request->get_param( 'page' ) );

		return array(
			'limit'          => $per_page,
			'offset'         => ( $page - 1 ) * $per_page,
			'orderby'        => (string) $request->get_param( 'orderby' ),
			'order'          => (string) $request->get_param( 'order' ),
			'modified_after' => $this->modified_after( $request ),
		);
	}

	/**
	 * The delta-read bound as a MySQL GMT datetime.
	 *
	 * The parameter is documented — and stored — as GMT, but the `date-time`
	 * schema also accepts RFC3339 with a zone suffix, which MySQL would compare
	 * as a string and mis-window. `rest_parse_date()` is what core's own format
	 * check uses, so anything that passed validation resolves here.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return string Empty when no usable bound was sent.
	 */
	private function modified_after( \WP_REST_Request $request ): string {
		$submitted = $request->get_param( 'modified_after' );

		if ( null === $submitted || '' === $submitted ) {
			return '';
		}

		$timestamp = rest_parse_date( (string) $submitted );

		return false === $timestamp ? '' : gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * Build a collection response carrying the standard total headers.
	 *
	 * @param array<int, mixed> $items    Response items.
	 * @param int               $total    Total matching rows.
	 * @param \WP_REST_Request  $request  Incoming request.
	 * @return \WP_REST_Response
	 */
	protected function collection_response( array $items, int $total, \WP_REST_Request $request ): \WP_REST_Response {
		$per_page = max( 1, (int) $request->get_param( 'per_page' ) );
		$response = new \WP_REST_Response( $items );

		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( $total / $per_page ) );

		return $response;
	}

	/**
	 * The arguments every collection read accepts.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function collection_args(): array {
		return array(
			'page'           => array(
				'description'       => __( 'Current page of the collection.', 'businesscentralconnector' ),
				'type'              => 'integer',
				'default'           => 1,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
			),
			'per_page'       => array(
				'description'       => __( 'Maximum number of items returned per page.', 'businesscentralconnector' ),
				'type'              => 'integer',
				'default'           => 20,
				'minimum'           => 1,
				'maximum'           => 100,
				'sanitize_callback' => 'absint',
			),
			'order'          => array(
				'description' => __( 'Sort direction.', 'businesscentralconnector' ),
				'type'        => 'string',
				'default'     => 'asc',
				'enum'        => array( 'asc', 'desc' ),
			),
			'modified_after' => array(
				'description' => __( 'Return only rows changed at or after this GMT timestamp.', 'businesscentralconnector' ),
				'type'        => 'string',
				'format'      => 'date-time',
			),
		);
	}

	/**
	 * The "this row does not exist" error.
	 *
	 * @param string $message Human-readable, translated message.
	 * @return \WP_Error
	 */
	protected function not_found( string $message ): \WP_Error {
		return ErrorCodes::error( ErrorCodes::NOT_FOUND, $message, 404 );
	}
}
