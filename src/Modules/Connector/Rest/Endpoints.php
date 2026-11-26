<?php
/**
 * The connector's own routes under the WooCommerce namespace.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\Connector\Rest;

use Synfynal\BusinessCentralConnector\Modules\Connector\ConnectorRequest;
use Synfynal\BusinessCentralConnector\Modules\Connector\Customers\ElexEligibility;
use Synfynal\BusinessCentralConnector\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * `wc/v3/bccentralconnector/*`: the three routes plugin 1.2.0 served, unchanged,
 * and the version route Business Central reads before it uses a feature.
 *
 * They sit under `wc/v3` so WooCommerce's own key authentication covers them,
 * and they belong to no pricing switch: Business Central reaches them whatever
 * the WooCommerce version and whether price lists are on or off.
 */
final class Endpoints {

	/**
	 * Route namespace.
	 *
	 * @var string
	 */
	public const NAMESPACE = 'wc/v3';

	/**
	 * Route prefix below the namespace.
	 *
	 * @var string
	 */
	public const BASE = '/bccentralconnector';

	/**
	 * The price list route whose presence means price lists are switched on.
	 *
	 * @var string
	 */
	private const PRICE_LISTS_ROUTE = '/bccentralconnector/v1/price-lists';

	/**
	 * WooCommerce's capability for managing the store, which a write also needs.
	 *
	 * @var string
	 */
	private const MANAGE_STORE = 'manage_woocommerce';

	/**
	 * Wire route registration.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the four routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			self::BASE . '/user-roles',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'user_roles' ),
				'permission_callback' => array( $this, 'permission_check' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			self::BASE . '/ping',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'ping' ),
				'permission_callback' => array( $this, 'permission_check' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			self::BASE . '/eligible-roles',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'eligible_roles' ),
				'permission_callback' => array( $this, 'write_permission_check' ),
				'args'                => array(
					'roles' => array(
						'required'          => true,
						'type'              => 'array',
						'items'             => array( 'type' => 'string' ),
						'sanitize_callback' => static function ( $value ) {
							return array_map( 'sanitize_text_field', (array) $value );
						},
						'description'       => __( 'Array of role slugs to add to the ELEX discount-eligible list.', 'businesscentralconnector' ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			self::BASE . '/version',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'version' ),
				'permission_callback' => array( $this, 'permission_check' ),
			)
		);
	}

	/**
	 * Allow the connector's authenticated user only.
	 *
	 * The User-Agent check runs first and the codes and statuses are 1.2.0's,
	 * which Business Central already reads.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 * @return true|\WP_Error
	 */
	public function permission_check( \WP_REST_Request $request ) {
		if ( ! ConnectorRequest::is_from_connector( $request ) ) {
			return new \WP_Error(
				'rest_forbidden_user_agent',
				__( 'Invalid User-Agent.', 'businesscentralconnector' ),
				array( 'status' => 403 )
			);
		}

		// WooCommerce key authentication has already set the current user, so an
		// unauthenticated request fails here.
		if ( ! current_user_can( 'list_users' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to access this resource.', 'businesscentralconnector' ),
				array( 'status' => 401 )
			);
		}

		return true;
	}

	/**
	 * Allow a write only to a connector user who also manages WooCommerce.
	 *
	 * ELEX's eligible-role list is a store setting, so `list_users` alone is not
	 * enough to change it. The refusal is the same as {@see permission_check()}'s.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 * @return true|\WP_Error
	 */
	public function write_permission_check( \WP_REST_Request $request ) {
		$allowed = $this->permission_check( $request );

		if ( true === $allowed && ! current_user_can( self::MANAGE_STORE ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You do not have permission to access this resource.', 'businesscentralconnector' ),
				array( 'status' => 401 )
			);
		}

		return $allowed;
	}

	/**
	 * `GET ping`: an empty answer that tells Business Central the plugin is there.
	 *
	 * @return array<never>
	 */
	public function ping(): array {
		return array();
	}

	/**
	 * `GET user-roles`: every registered role with its translated name.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function user_roles() {
		$roles = array();

		foreach ( wp_roles()->roles as $slug => $role ) {
			$roles[] = array(
				'slug' => $slug,
				'name' => translate_user_role( $role['name'] ),
			);
		}

		return rest_ensure_response( $roles );
	}

	/**
	 * `POST eligible-roles`: add roles to ELEX's discount-eligible list.
	 *
	 * Slugs that are not registered roles are dropped, and roles already on the
	 * list stay on it.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function eligible_roles( \WP_REST_Request $request ) {
		$registered = array_keys( wp_roles()->roles );

		$valid = array_filter(
			(array) $request->get_param( 'roles' ),
			static fn( $slug ): bool => in_array( $slug, $registered, true )
		);

		return rest_ensure_response(
			array(
				'eligible_roles' => ElexEligibility::add_eligible_roles( $valid ),
			)
		);
	}

	/**
	 * `GET version`: what this plugin is and what it can do on this store.
	 *
	 * `price_lists` is listed when this build can serve price lists here, which
	 * needs WooCommerce {@see BCCENTRALCONNECTOR_MIN_WC}; `pricing` says whether
	 * the store has them switched on, read off the price list route itself.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function version() {
		$capabilities = array( 'user_roles', 'elex_discount_eligibility', 'polylang_sync' );

		if ( self::price_lists_supported() ) {
			$capabilities[] = 'price_lists';
		}

		return rest_ensure_response(
			array(
				'version'      => BCCENTRALCONNECTOR_VERSION,
				'capabilities' => $capabilities,
				'pricing'      => array_key_exists( self::PRICE_LISTS_ROUTE, rest_get_server()->get_routes() ),
			)
		);
	}

	/**
	 * Whether this build can serve price lists on this store.
	 *
	 * @return bool
	 */
	private static function price_lists_supported(): bool {
		if ( null === Plugin::instance()->module( 'role_pricing' ) ) {
			return false;
		}

		return ! defined( 'WC_VERSION' ) || version_compare( WC_VERSION, BCCENTRALCONNECTOR_MIN_WC, '>=' );
	}
}
