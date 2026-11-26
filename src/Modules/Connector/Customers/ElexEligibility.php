<?php
/**
 * ELEX Role Based Pricing discount eligibility on the customer API.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\Connector\Customers;

use Synfynal\BusinessCentralConnector\Modules\Connector\ConnectorRequest;

defined( 'ABSPATH' ) || exit;

/**
 * Exposes and writes a customer's place on ELEX's discount-eligible list as
 * the `elex_discount_eligible` customer meta — plugin 1.2.0's behaviour.
 *
 * ELEX keeps both lists in its own options; this class reads and writes those
 * options directly, so the value is always ELEX's own.
 */
final class ElexEligibility {

	/**
	 * Customer meta key the value travels under.
	 *
	 * @var string
	 */
	public const META_KEY = 'elex_discount_eligible';

	/**
	 * ELEX option holding the eligible users, as `array( 'users' => int[] )`.
	 *
	 * @var string
	 */
	public const USERS_OPTION = 'eh_pricing_discount_product_on_users';

	/**
	 * ELEX option holding the eligible role slugs.
	 *
	 * @var string
	 */
	public const ROLES_OPTION = 'eh_pricing_discount_product_price_user_role';

	/**
	 * Wire the customer read and write hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'woocommerce_rest_prepare_customer', array( $this, 'add_to_response' ), 10, 3 );
		add_action( 'woocommerce_rest_insert_customer', array( $this, 'sync' ), 20, 3 );
	}

	/**
	 * Put the customer's eligibility into every customer response.
	 *
	 * A stored meta of the same key is removed first: WooCommerce saves any
	 * `meta_data` it receives as real user meta, which would otherwise show
	 * next to this value as "1" or "".
	 *
	 * @param mixed $response The customer response.
	 * @param mixed $customer The customer.
	 * @param mixed $request  The REST request.
	 * @return mixed
	 */
	public function add_to_response( $response, $customer, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WooCommerce passes them; the response carries the id.
		if ( ! $response instanceof \WP_REST_Response ) {
			return $response;
		}

		$data = $response->get_data();

		if ( ! is_array( $data ) || ! isset( $data['id'] ) ) {
			return $response;
		}

		$meta_data = array_values(
			array_filter(
				isset( $data['meta_data'] ) ? (array) $data['meta_data'] : array(),
				static fn( $meta ): bool => self::META_KEY !== self::key_of( $meta )
			)
		);

		$meta_data[] = array(
			'id'    => null,
			'key'   => self::META_KEY,
			'value' => self::is_eligible( (int) $data['id'] ),
		);

		$data['meta_data'] = $meta_data;
		$response->set_data( $data );

		return $response;
	}

	/**
	 * Apply the eligibility the connector sent with a customer write.
	 *
	 * @param mixed            $user     The customer that was written.
	 * @param \WP_REST_Request $request  The REST request.
	 * @param bool             $creating Whether the customer was created.
	 * @return void
	 */
	public function sync( $user, $request, $creating ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WooCommerce passes it; 1.2.0 ignored it too.
		if ( ! $user instanceof \WP_User || ! $request instanceof \WP_REST_Request || ! ConnectorRequest::is_from_connector( $request ) ) {
			return;
		}

		$meta_data = $request->get_param( 'meta_data' );

		if ( ! is_array( $meta_data ) ) {
			return;
		}

		foreach ( $meta_data as $meta ) {
			if ( isset( $meta['key'], $meta['value'] ) && self::META_KEY === $meta['key'] ) {
				self::set_eligible( $user->ID, filter_var( $meta['value'], FILTER_VALIDATE_BOOLEAN ) );
				return;
			}
		}
	}

	/**
	 * Whether the user is on ELEX's eligible users list.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	public static function is_eligible( int $user_id ): bool {
		return in_array( $user_id, self::eligible_users(), true );
	}

	/**
	 * Add the user to ELEX's eligible users list, or take them off it.
	 *
	 * The option is only written when the list actually changes.
	 *
	 * @param int  $user_id  User id.
	 * @param bool $eligible Whether the user should be on the list.
	 * @return void
	 */
	public static function set_eligible( int $user_id, bool $eligible ): void {
		$settings = get_option( self::USERS_OPTION, array() );
		$settings = is_array( $settings ) ? $settings : array();
		$stored   = self::eligible_users();
		$listed   = in_array( $user_id, $stored, true );

		if ( $eligible && ! $listed ) {
			$stored[]          = $user_id;
			$settings['users'] = $stored;
			update_option( self::USERS_OPTION, $settings );
		} elseif ( ! $eligible && $listed ) {
			$settings['users'] = array_values( array_filter( $stored, static fn( int $id ): bool => $id !== $user_id ) );
			update_option( self::USERS_OPTION, $settings );
		}
	}

	/**
	 * Merge role slugs into ELEX's eligible roles list.
	 *
	 * Roles already on the list are never removed and none is listed twice.
	 *
	 * @param string[] $roles Role slugs to add.
	 * @return string[] The list as stored.
	 */
	public static function add_eligible_roles( array $roles ): array {
		$existing = get_option( self::ROLES_OPTION, array() );
		$merged   = array_values( array_unique( array_merge( is_array( $existing ) ? $existing : array(), $roles ) ) );

		update_option( self::ROLES_OPTION, $merged );

		return $merged;
	}

	/**
	 * The user ids on ELEX's eligible users list.
	 *
	 * @return int[]
	 */
	private static function eligible_users(): array {
		$settings = get_option( self::USERS_OPTION, array() );

		if ( ! is_array( $settings ) || ! isset( $settings['users'] ) ) {
			return array();
		}

		return array_map( 'intval', (array) $settings['users'] );
	}

	/**
	 * The key of a `meta_data` entry, whether an array or a meta object.
	 *
	 * @param mixed $meta One entry.
	 * @return mixed
	 */
	private static function key_of( $meta ) {
		if ( is_array( $meta ) ) {
			return $meta['key'] ?? null;
		}

		if ( is_object( $meta ) && method_exists( $meta, 'get_data' ) ) {
			$data = $meta->get_data();

			return is_array( $data ) ? ( $data['key'] ?? null ) : null;
		}

		return null;
	}
}
