<?php
/**
 * Group memberships on WooCommerce's customers endpoint.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Groups\Membership;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\Settings;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Support\Capabilities;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\ErrorCodes;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Webhooks\Topics;

defined( 'ABSPATH' ) || exit;

/**
 * Lets WooCommerce's customers endpoint carry a customer's groups as meta (PRC-R-042).
 *
 * The two membership keys, `_bccentralconnector_pricing_group` and
 * `_bccentralconnector_line_discount_group`, are protected meta — they start with an
 * underscore. What WooCommerce does with protected customer meta depends on
 * its version: recent releases drop it from writes and hide it from reads,
 * older ones (8.x) write and return it like any other meta. This class makes
 * the outcome the same on every version by taking the keys over entirely, on
 * four hooks:
 *
 * - **Before WooCommerce runs**, the codes are checked exactly as the
 *   `/customers/{id}/groups` endpoint checks them ({@see Membership}), and the
 *   two keys are taken out of `meta_data` so WooCommerce never writes them
 *   itself. The checked memberships ride on in a private request parameter that
 *   this hook always overwrites, so a caller cannot supply it. A single create
 *   or update with a bad code is refused whole, so nothing is saved. A batch is
 *   answered per item, the way every WooCommerce batch is: a refused item is
 *   taken out of the request before WooCommerce sees it, and its error is put
 *   back in its own position afterwards, so `create[i]` and `update[i]` still
 *   line up with what was sent.
 * - **After WooCommerce saves the customer**, the checked memberships are
 *   written through {@see Membership::set()} — the same per-registry replace
 *   as the separate endpoint, with its cache bump, so prices change straight
 *   away — and a real move fires the membership webhook.
 * - **On every customer response** that carries `meta_data`, the two keys are
 *   reported once, from what is stored.
 *
 * Every version of the route is covered (`/wc/v1`, `/wc/v2`, `/wc/v3`): they
 * share the controller whose save and response hooks this class uses. The
 * separate endpoint stays the module's own, and both require the pricing
 * capability. While the master switch is off the keys are left to WooCommerce,
 * as they were before this class existed.
 */
final class WcCustomersMeta {

	/**
	 * The single-customer routes of every version: the collection (create) and one customer (update).
	 *
	 * @var string
	 */
	private const SINGLE_ROUTE = '#^/wc/v[123]/customers(?:/\d+)?$#';

	/**
	 * The customers batch route of every version.
	 *
	 * @var string
	 */
	private const BATCH_ROUTE = '#^/wc/v[123]/customers/batch$#';

	/**
	 * The private request parameter carrying checked memberships to the save hook.
	 *
	 * @var string
	 */
	private const CHECKED = '_bccentralconnector_checked_memberships';

	/**
	 * WooCommerce's default batch size limit, before its own filter.
	 *
	 * @var int
	 */
	private const DEFAULT_BATCH_LIMIT = 100;

	/**
	 * The batch operations that write memberships; a delete carries no meta.
	 *
	 * @var string[]
	 */
	private const WRITE_OPERATIONS = array( 'create', 'update' );

	/**
	 * Membership reads and writes.
	 *
	 * @var Membership
	 */
	private Membership $memberships;

	/**
	 * Batch items refused before WooCommerce ran, per request.
	 *
	 * Keyed by the request object, so the refusals of one request can never be
	 * spliced into another's response.
	 *
	 * @var \WeakMap<\WP_REST_Request, array<string, array<int, array<string, mixed>>>>
	 */
	private \WeakMap $refused;

	/**
	 * Constructor.
	 *
	 * @param Membership $memberships Membership reads and writes.
	 */
	public function __construct( Membership $memberships ) {
		$this->memberships = $memberships;
		$this->refused     = new \WeakMap();
	}

	/**
	 * Hook into WooCommerce's customers endpoint.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'rest_request_before_callbacks', array( $this, 'check_request' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'restore_refused_items' ), 10, 3 );
		add_action( 'woocommerce_rest_insert_customer', array( $this, 'save_memberships' ), 10, 2 );
		add_filter( 'woocommerce_rest_prepare_customer', array( $this, 'add_memberships_to_response' ), 10, 2 );
	}

	/**
	 * Check a customer write's memberships and take them out of WooCommerce's hands.
	 *
	 * Runs before the route's own permission check, so it asks that check first
	 * and steps aside when it fails: a caller WooCommerce would refuse must hear
	 * WooCommerce's refusal, not learn which group codes exist.
	 *
	 * @param mixed            $response Response so far; a WP_Error stops the request.
	 * @param array<mixed>     $handler  The matched route handler.
	 * @param \WP_REST_Request $request  The request.
	 * @return mixed
	 */
	public function check_request( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || ! $this->applies_to( $request ) || ! $this->route_permits( $handler, $request ) ) {
			return $response;
		}

		if ( 1 === preg_match( self::BATCH_ROUTE, $request->get_route() ) ) {
			return $this->check_batch( $request, $response );
		}

		$item = $this->checked_item( $request->get_params() );

		if ( is_wp_error( $item ) ) {
			return $item;
		}

		if ( array_key_exists( 'meta_data', $item ) ) {
			$request->set_param( 'meta_data', $item['meta_data'] );
		}

		// Unset from every parameter source, not just overwritten in one: a value
		// sent in both the query string and the body would otherwise survive.
		$request->offsetUnset( self::CHECKED );

		if ( isset( $item[ self::CHECKED ] ) ) {
			$request->set_param( self::CHECKED, $item[ self::CHECKED ] );
		}

		return $response;
	}

	/**
	 * Put each refused batch item's error back in the position it was sent in.
	 *
	 * WooCommerce's batch callback returns a plain array, which only becomes a
	 * response after this filter, so both shapes are handled.
	 *
	 * @param mixed            $response The callback's result: an array, a WP_REST_Response or a WP_Error.
	 * @param array<mixed>     $handler  The matched route handler (unused).
	 * @param \WP_REST_Request $request  The request.
	 * @return mixed
	 */
	public function restore_refused_items( $response, $handler, $request ) {
		if ( ! $request instanceof \WP_REST_Request || ! isset( $this->refused[ $request ] ) ) {
			return $response;
		}

		$refused = $this->refused[ $request ];
		unset( $this->refused[ $request ] );

		if ( is_array( $response ) ) {
			return self::with_refused( $response, $refused );
		}

		if ( $response instanceof \WP_REST_Response ) {
			$response->set_data( self::with_refused( (array) $response->get_data(), $refused ) );
		}

		return $response;
	}

	/**
	 * Write the memberships a customer create or update carried.
	 *
	 * Fires once per customer, batch items included, and writes only what
	 * {@see self::check_request()} checked and handed over. A refusal here means
	 * a group was deleted in between — logged, because the customer itself is
	 * already saved.
	 *
	 * @param \WP_User         $user    The customer just saved.
	 * @param \WP_REST_Request $request The request (or batch item) that saved it.
	 * @return void
	 */
	public function save_memberships( $user, $request ): void {
		if ( ! $user instanceof \WP_User || ! $request instanceof \WP_REST_Request || ! Settings::module_enabled() || ! Capabilities::can_manage_pricing() ) {
			return;
		}

		$memberships = $request->get_param( self::CHECKED );

		if ( ! is_array( $memberships ) ) {
			return;
		}

		$written = $this->memberships->set( $user->ID, array_map( 'strval', $memberships ) );

		if ( is_wp_error( $written ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The customer is saved but their groups are not; the integrator must be able to find out why.
			error_log( sprintf( 'Business Central Connector: the groups sent for customer %d were not saved (%s).', $user->ID, $written->get_error_message() ) );

			return;
		}

		// The customers route is WooCommerce's, so the module's own webhook choke
		// point never sees it; a real move is announced here instead.
		if ( $written ) {
			Topics::changed( Topics::MEMBERSHIP, array( $user->ID ), ChannelResolver::resolve() );
		}
	}

	/**
	 * Add the customer's two memberships to a response that carries meta.
	 *
	 * WooCommerce only includes `meta_data` for administrators; the memberships
	 * follow the same rule, so they appear exactly where the rest of the
	 * customer's meta does. Whatever WooCommerce itself listed under the two keys
	 * — older versions list protected meta — is replaced, so each key appears
	 * once.
	 *
	 * @param mixed    $response The customer response.
	 * @param \WP_User $user     The customer.
	 * @return mixed
	 */
	public function add_memberships_to_response( $response, $user ) {
		if ( ! $response instanceof \WP_REST_Response || ! $user instanceof \WP_User || ! Settings::module_enabled() ) {
			return $response;
		}

		$data = $response->get_data();

		if ( ! is_array( $data ) || ! isset( $data['meta_data'] ) || ! is_array( $data['meta_data'] ) ) {
			return $response;
		}

		$keys = self::membership_keys();

		$data['meta_data'] = array_values(
			array_filter(
				$data['meta_data'],
				static fn( $meta ): bool => ! in_array( self::meta_key_of( $meta ), $keys, true )
			)
		);

		foreach ( ( new \WC_Customer( $user->ID ) )->get_meta_data() as $meta ) {
			if ( in_array( $meta->key, $keys, true ) ) {
				$data['meta_data'][] = array(
					'id'    => $meta->id,
					'key'   => $meta->key,
					'value' => $meta->value,
				);
			}
		}

		$response->set_data( $data );

		return $response;
	}

	/**
	 * Check every create and update item of a customers batch.
	 *
	 * A batch over WooCommerce's size limit is not checked at all — WooCommerce
	 * refuses it whole with a 413, and refusing items here first could shrink it
	 * under the limit, or run registry lookups for a request that never runs.
	 * Its membership keys are still taken out, so nothing could write them raw.
	 *
	 * @param \WP_REST_Request $request  The batch request.
	 * @param mixed            $response Response so far.
	 * @return mixed
	 */
	private function check_batch( \WP_REST_Request $request, $response ) {
		$over_limit = self::batch_size( $request ) > self::batch_limit();
		$refused    = array();

		foreach ( self::WRITE_OPERATIONS as $operation ) {
			$items = $request->get_param( $operation );

			if ( ! is_array( $items ) ) {
				continue;
			}

			$kept = array();

			foreach ( array_values( $items ) as $position => $item ) {
				if ( ! is_array( $item ) ) {
					$kept[] = $item;
					continue;
				}

				$checked = $over_limit ? self::without_membership_keys( $item ) : $this->checked_item( $item );

				if ( ! is_wp_error( $checked ) ) {
					$kept[] = $checked;
					continue;
				}

				// WooCommerce reports a refused create with id 0; an update keeps
				// the id it was sent with.
				$id = 'update' === $operation ? (int) ( $item['id'] ?? 0 ) : 0;

				$refused[ $operation ][ $position ] = BatchHandler::error_item( $id, $checked );
			}

			$request->set_param( $operation, $kept );
		}

		if ( array() !== $refused ) {
			$this->refused[ $request ] = $refused;
		}

		return $response;
	}

	/**
	 * A customer write with its memberships checked and moved out of `meta_data`.
	 *
	 * The private parameter is always cleared first, so only this method can
	 * have set it.
	 *
	 * @param array<string, mixed> $item A single request's parameters, or one batch item.
	 * @return array<string, mixed>|\WP_Error The item ready for WooCommerce, or why it is refused.
	 */
	private function checked_item( array $item ) {
		$memberships = self::memberships_in( $item['meta_data'] ?? null );
		$item        = self::without_membership_keys( $item );

		if ( null === $memberships ) {
			return $item;
		}

		if ( ! Capabilities::can_manage_pricing() ) {
			return ErrorCodes::forbidden();
		}

		$valid = is_wp_error( $memberships ) ? $memberships : $this->memberships->validate( $memberships );

		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$item[ self::CHECKED ] = $memberships;

		return $item;
	}

	/**
	 * Whether a request is a customer write this class takes part in.
	 *
	 * @param mixed $request The request.
	 * @return bool
	 */
	private function applies_to( $request ): bool {
		if ( ! $request instanceof \WP_REST_Request || ! Settings::module_enabled() ) {
			return false;
		}

		if ( ! in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH' ), true ) ) {
			return false;
		}

		$route = $request->get_route();

		return 1 === preg_match( self::BATCH_ROUTE, $route ) || 1 === preg_match( self::SINGLE_ROUTE, $route );
	}

	/**
	 * Whether the route's own permission check lets this request through.
	 *
	 * @param mixed            $handler The matched route handler.
	 * @param \WP_REST_Request $request The request.
	 * @return bool
	 */
	private function route_permits( $handler, \WP_REST_Request $request ): bool {
		$check = is_array( $handler ) ? ( $handler['permission_callback'] ?? null ) : null;

		return ! is_callable( $check ) || true === call_user_func( $check, $request );
	}

	/**
	 * The memberships a `meta_data` array names, keyed by registry.
	 *
	 * Read the way WooCommerce reads `meta_data` — entries with a `key`, the last
	 * one winning — and absent stays distinct from empty: a registry whose key
	 * is not sent is left alone, and an empty value clears it (PRC-AC-058).
	 *
	 * @param mixed $meta_data The submitted `meta_data`.
	 * @return array<string, string>|\WP_Error|null Registry value => code; null when neither key is sent.
	 */
	private static function memberships_in( $meta_data ) {
		if ( ! is_array( $meta_data ) ) {
			return null;
		}

		$memberships = array();

		foreach ( $meta_data as $meta ) {
			if ( ! is_array( $meta ) || ! isset( $meta['key'] ) ) {
				continue;
			}

			foreach ( GroupRegistry::cases() as $registry ) {
				if ( $registry->meta_key() !== $meta['key'] ) {
					continue;
				}

				$value = $meta['value'] ?? '';

				if ( ! is_scalar( $value ) ) {
					return ErrorCodes::invalid_field(
						'meta_data',
						sprintf(
							/* translators: %s: meta key. */
							__( 'The value of %s must be a group code.', 'businesscentralconnector' ),
							$registry->meta_key()
						)
					);
				}

				$memberships[ $registry->value ] = (string) $value;
			}
		}

		return array() === $memberships ? null : $memberships;
	}

	/**
	 * An item without the two membership keys in its `meta_data`, and without the private parameter.
	 *
	 * @param array<string, mixed> $item A single request's parameters, or one batch item.
	 * @return array<string, mixed>
	 */
	private static function without_membership_keys( array $item ): array {
		unset( $item[ self::CHECKED ] );

		if ( isset( $item['meta_data'] ) && is_array( $item['meta_data'] ) ) {
			$keys = self::membership_keys();

			$item['meta_data'] = array_values(
				array_filter(
					$item['meta_data'],
					static fn( $meta ): bool => ! in_array( self::meta_key_of( $meta ), $keys, true )
				)
			);
		}

		return $item;
	}

	/**
	 * The two membership meta keys.
	 *
	 * @return string[]
	 */
	private static function membership_keys(): array {
		return array_map( static fn( GroupRegistry $registry ): string => $registry->meta_key(), GroupRegistry::cases() );
	}

	/**
	 * The key of a `meta_data` entry, whichever shape it takes.
	 *
	 * @param mixed $meta A submitted entry (array) or a response entry (array or WC_Meta_Data).
	 * @return string|null
	 */
	private static function meta_key_of( $meta ): ?string {
		if ( $meta instanceof \WC_Meta_Data ) {
			return (string) $meta->key;
		}

		return is_array( $meta ) && isset( $meta['key'] ) ? (string) $meta['key'] : null;
	}

	/**
	 * How many items a batch carries across its three operations, as WooCommerce counts them.
	 *
	 * @param \WP_REST_Request $request The batch request.
	 * @return int
	 */
	private static function batch_size( \WP_REST_Request $request ): int {
		$size = 0;

		foreach ( array( 'create', 'update', 'delete' ) as $operation ) {
			$items = $request->get_param( $operation );
			$size += is_array( $items ) ? count( $items ) : 0;
		}

		return $size;
	}

	/**
	 * WooCommerce's batch size limit for the customers endpoint.
	 *
	 * @return int
	 */
	private static function batch_limit(): int {
		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, read with the arguments WooCommerce passes it for this endpoint.
		return (int) apply_filters( 'woocommerce_rest_batch_items_limit', self::DEFAULT_BATCH_LIMIT, 'customers' );
	}

	/**
	 * A batch result with each operation's refused items put back in place.
	 *
	 * @param array<string, mixed>                            $data    Batch result keyed by operation.
	 * @param array<string, array<int, array<string, mixed>>> $refused Refused items by operation and position.
	 * @return array<string, mixed>
	 */
	private static function with_refused( array $data, array $refused ): array {
		foreach ( $refused as $operation => $errors ) {
			$data[ $operation ] = self::splice( (array) ( $data[ $operation ] ?? array() ), $errors );
		}

		return $data;
	}

	/**
	 * Interleave refused items back into the results WooCommerce produced.
	 *
	 * @param array<int, mixed>                $results Results for the items WooCommerce ran, in order.
	 * @param array<int, array<string, mixed>> $errors  Refused items, keyed by their original position.
	 * @return array<int, mixed>
	 */
	private static function splice( array $results, array $errors ): array {
		$merged = array();
		$total  = count( $results ) + count( $errors );

		for ( $position = 0; $position < $total; $position++ ) {
			$merged[] = $errors[ $position ] ?? array_shift( $results );
		}

		return $merged;
	}
}
