<?php
/**
 * The `user_role` customer meta Business Central reads and writes.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\Connector\Customers;

use Synfynal\BusinessCentralConnector\Modules\Connector\ConnectorRequest;

defined( 'ABSPATH' ) || exit;

/**
 * Mirrors a customer's WordPress role into `user_role` meta, and lets Business
 * Central change the role through that meta — plugin 1.2.0's behaviour.
 *
 * Only the first `user_role` entry in a request counts, and a request that is
 * not the connector's only refreshes the mirror. Neither side of a change may
 * carry a privileged capability: a role that grants one is never set, and a
 * user who holds one is never changed. WooCommerce lets a shop manager assign
 * only `customer`; without this, a shop manager's key could hand out any role.
 */
final class UserRole {

	/**
	 * Customer meta key.
	 *
	 * @var string
	 */
	public const META_KEY = 'user_role';

	/**
	 * Capabilities that make a role or a user off limits.
	 *
	 * @var string[]
	 */
	private const PRIVILEGED_CAPABILITIES = array(
		'manage_options',
		'manage_woocommerce',
		'promote_users',
		'edit_users',
		'create_users',
		'delete_users',
		'list_users',
		'edit_others_posts',
		'unfiltered_html',
		'activate_plugins',
	);

	/**
	 * Wire the customer write hook.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'woocommerce_rest_insert_customer', array( $this, 'sync' ), 10, 3 );
	}

	/**
	 * Apply the requested role, then record the customer's role in the meta.
	 *
	 * @param mixed            $user     The customer that was written.
	 * @param \WP_REST_Request $request  The REST request.
	 * @param bool             $creating Whether the customer was created.
	 * @return void
	 */
	public function sync( $user, $request, $creating ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WooCommerce passes it; 1.2.0 ignored it too.
		if ( ! $user instanceof \WP_User || ! $request instanceof \WP_REST_Request ) {
			return;
		}

		if ( ! ConnectorRequest::is_from_connector( $request ) ) {
			update_user_meta( $user->ID, self::META_KEY, $user->roles[0] ?? 'customer' );
			return;
		}

		$requested = self::requested_role( $request->get_param( 'meta_data' ) );

		if ( null !== $requested && ! self::is_privileged( $user->allcaps ) && self::is_assignable( $requested ) ) {
			$user->set_role( $requested );
			update_user_meta( $user->ID, self::META_KEY, $requested );
			return;
		}

		update_user_meta( $user->ID, self::META_KEY, $user->roles[0] ?? 'customer' );
	}

	/**
	 * Give every user a `user_role` meta that lacks one.
	 *
	 * Runs on activation, as 1.2.0's did; existing values are left alone.
	 *
	 * @return void
	 */
	public static function backfill(): void {
		$ids = get_users(
			array(
				'fields'     => 'ID',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Activation only; it replaces loading every user to check the meta one by one.
				'meta_query' => array(
					'relation' => 'OR',
					array(
						'key'     => self::META_KEY,
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'   => self::META_KEY,
						'value' => '',
					),
				),
			)
		);

		foreach ( $ids as $id ) {
			$user = get_userdata( (int) $id );

			if ( $user ) {
				update_user_meta( (int) $id, self::META_KEY, $user->roles[0] ?? 'customer' );
			}
		}
	}

	/**
	 * Whether a role exists and grants none of the privileged capabilities.
	 *
	 * @param string $role Role slug.
	 * @return bool
	 */
	private static function is_assignable( string $role ): bool {
		$object = get_role( $role );

		return null !== $object && ! self::is_privileged( $object->capabilities );
	}

	/**
	 * Whether a capability map grants any of the privileged capabilities.
	 *
	 * @param array<string, bool> $capabilities Capability => granted.
	 * @return bool
	 */
	private static function is_privileged( array $capabilities ): bool {
		foreach ( self::PRIVILEGED_CAPABILITIES as $capability ) {
			if ( ! empty( $capabilities[ $capability ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The value of the first `user_role` entry in a `meta_data` list.
	 *
	 * @param mixed $meta_data The request's `meta_data` parameter.
	 * @return string|null Null when the list has no `user_role` entry.
	 */
	private static function requested_role( $meta_data ): ?string {
		if ( ! is_array( $meta_data ) ) {
			return null;
		}

		foreach ( $meta_data as $meta ) {
			if ( isset( $meta['key'], $meta['value'] ) && self::META_KEY === $meta['key'] ) {
				return sanitize_text_field( $meta['value'] );
			}
		}

		return null;
	}
}
