<?php
/**
 * WooCommerce key authentication for the module's REST namespace.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * Extends WooCommerce key authentication to `bccentralconnector/v1`.
 *
 * WooCommerce only authenticates consumer key/secret pairs for requests it
 * recognises as its own; the `woocommerce_rest_is_request_to_rest_api` filter is
 * how a third party opts its namespace in. Without this an integrator's write
 * key would be ignored and every machine call would arrive as a guest.
 *
 * Registration is idempotent (§6.6.8): if the module is ever split out beside
 * another plugin shipping the same core, both may call `register()`.
 */
final class AuthShim {

	/**
	 * Register the shim, once.
	 *
	 * @return void
	 */
	public static function register(): void {
		// A repeat call is a no-op: add_filter() keys an identical callback at the
		// same priority to the same slot, so the shim cannot be attached twice.
		add_filter( 'woocommerce_rest_is_request_to_rest_api', array( self::class, 'filter_is_request_to_rest_api' ) );
	}

	/**
	 * Claim requests to this module's namespace for WooCommerce key auth.
	 *
	 * @param mixed $is_wc_request Whether WooCommerce already claimed the request.
	 * @return bool
	 */
	public static function filter_is_request_to_rest_api( $is_wc_request ): bool {
		return (bool) $is_wc_request || self::is_module_request();
	}

	/**
	 * Whether the current request targets the module's namespace.
	 *
	 * Matched on the requested *route*, anchored at a path separator. Scanning
	 * the raw request URI instead would let a query string decide: a link
	 * parameter carrying this namespace would engage key authentication on an
	 * unrelated core route.
	 *
	 * @return bool
	 */
	public static function is_module_request(): bool {
		$route     = RequestRoute::current();
		$namespace = '/' . Bootstrap::REST_NAMESPACE;

		return $route === $namespace || str_starts_with( $route, $namespace . '/' );
	}
}
