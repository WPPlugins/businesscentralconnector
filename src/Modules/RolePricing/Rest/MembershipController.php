<?php
/**
 * Customer group membership REST controller.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Groups\Membership;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\ErrorCodes;

defined( 'ABSPATH' ) || exit;

/**
 * The `/customers/{id}/groups` endpoints (§6.4, §6.6.6).
 *
 * A customer holds at most one group per registry, and a PUT sets exactly the
 * registries the payload names: an explicit empty value clears a membership, an
 * absent registry is left untouched (PRC-R-029, PRC-AC-058). That asymmetry is
 * the contract — an integrator syncing only pricing groups must be able to do
 * so without wiping the store's line-discount assignments — so the payload is
 * read with `array_key_exists()`, never with a `?? ''` that would turn every
 * absent registry into a clear.
 *
 * Wrong-registry codes are refused rather than coerced: `SILVER` in the
 * line-discount registry is not the same group as `SILVER` in the pricing
 * registry, and quietly accepting one for the other would reprice a customer
 * (PRC-AC-034). {@see Membership} owns that check, so the profile screen and
 * this endpoint refuse identically.
 */
final class MembershipController extends Controller {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'customers';

	/**
	 * Membership reads and writes.
	 *
	 * @var Membership
	 */
	private Membership $memberships;

	/**
	 * Constructor.
	 *
	 * @param Membership $memberships Membership reads and writes.
	 */
	public function __construct( Membership $memberships ) {
		$this->memberships = $memberships;
	}

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/groups',
			array(
				'args'   => array( 'id' => $this->id_arg( __( 'Customer user id.', 'businesscentralconnector' ) ) ),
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
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Read a customer's memberships.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ) {
		$user_id = (int) $request['id'];

		if ( ! get_userdata( $user_id ) ) {
			return $this->not_found( __( 'That customer does not exist.', 'businesscentralconnector' ) );
		}

		return new \WP_REST_Response( $this->prepare_item( $user_id ) );
	}

	/**
	 * Set the memberships the payload names, leaving the rest untouched.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$user_id = (int) $request['id'];

		if ( ! get_userdata( $user_id ) ) {
			return $this->not_found( __( 'That customer does not exist.', 'businesscentralconnector' ) );
		}

		$submitted = $this->submitted_fields( $request );

		if ( array() === $submitted ) {
			return ErrorCodes::invalid_field(
				'pricing_group',
				__( 'Name at least one registry to set. Send an empty value to clear a membership.', 'businesscentralconnector' )
			);
		}

		$written = $this->memberships->set( $user_id, $this->to_registries( $submitted ) );

		if ( is_wp_error( $written ) ) {
			return $written;
		}

		return new \WP_REST_Response( $this->prepare_item( $user_id ) );
	}

	/**
	 * Map the payload's field names onto registry keys.
	 *
	 * Only the fields the request actually carried are copied across, which is
	 * what keeps "absent" distinct from "empty" all the way to {@see
	 * Membership::set()}.
	 *
	 * @param array<string, mixed> $submitted Fields the request carried.
	 * @return array<string, string> Registry value => submitted code.
	 */
	private function to_registries( array $submitted ): array {
		$memberships = array();

		foreach ( GroupRegistry::cases() as $registry ) {
			$field = self::field_for( $registry );

			if ( array_key_exists( $field, $submitted ) ) {
				$memberships[ $registry->value ] = (string) $submitted[ $field ];
			}
		}

		return $memberships;
	}

	/**
	 * Shape a customer's memberships for the response.
	 *
	 * Both registries are always present, holding an empty string where the
	 * customer has no membership — a reader gets one fixed shape rather than
	 * having to tell "no membership" from "field omitted".
	 *
	 * @param int $user_id Customer.
	 * @return array<string, mixed>
	 */
	private function prepare_item( int $user_id ): array {
		$codes = $this->memberships->all( $user_id );
		$item  = array( 'customer_id' => $user_id );

		foreach ( GroupRegistry::cases() as $registry ) {
			$item[ self::field_for( $registry ) ] = $codes[ $registry->value ];
		}

		return $item;
	}

	/**
	 * The payload field name carrying one registry's membership.
	 *
	 * @param GroupRegistry $registry Registry.
	 * @return string
	 */
	private static function field_for( GroupRegistry $registry ): string {
		return GroupRegistry::PRICING === $registry ? 'pricing_group' : 'line_discount_group';
	}

	/**
	 * The writable fields of a membership.
	 *
	 * Both are bounded to the varchar(20) the registry tables hold their codes
	 * in, and both accept the empty string, which is the clear.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function field_args(): array {
		return array(
			'pricing_group'       => array(
				'description' => __( "The customer's pricing group code; an empty value clears it, an absent field leaves it untouched.", 'businesscentralconnector' ),
				'type'        => 'string',
				'maxLength'   => 20,
			),
			'line_discount_group' => array(
				'description' => __( "The customer's line discount group code; an empty value clears it, an absent field leaves it untouched.", 'businesscentralconnector' ),
				'type'        => 'string',
				'maxLength'   => 20,
			),
		);
	}
}
