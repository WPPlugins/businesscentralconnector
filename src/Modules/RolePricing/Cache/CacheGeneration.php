<?php
/**
 * The module's cache-generation key (PRC-R-016).
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Cache;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest\Bootstrap;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One monotonic counter that invalidates every cached price at once.
 *
 * Every successful write through the module's REST API — the single write path
 * both the admin screens and integrators use (spec §5.4) — bumps this counter,
 * and it is folded into every price-cache key and every variation-price hash.
 * Because the generation is part of the key, a bump makes the old entries
 * unreachable rather than stale: the change is live on the next storefront load
 * with no manual flush (PRC-R-016), and no per-product transient sweep is
 * needed for correctness.
 *
 * The bump fires once from `rest_request_after_callbacks`, not from each
 * controller: a single choke point cannot be forgotten when the sixth
 * controller is added, and it is where Segment 11's webhooks will hang too.
 */
final class CacheGeneration {

	/**
	 * The option the counter lives in.
	 *
	 * @var string
	 */
	public const OPTION = 'bccentralconnector_role_pricing_cache_gen';

	/**
	 * Wire the automatic bump and the manual troubleshooting tool.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'rest_request_after_callbacks', array( self::class, 'bump_after_write' ), 10, 3 );
		add_action( 'updated_option', array( self::class, 'bump_after_setting_change' ) );
		add_action( 'added_option', array( self::class, 'bump_after_setting_change' ) );
		add_filter( 'woocommerce_debug_tools', array( self::class, 'register_tool' ) );
	}

	/**
	 * Add a "Clear pricing cache" button to WooCommerce → Status → Tools.
	 *
	 * Invalidation is automatic on every write (PRC-R-016); this is the
	 * troubleshooting escape hatch §5.3 calls for, for the rare case where an
	 * external cache layer holds a stale price the generation bump did not reach.
	 *
	 * @param mixed $tools Registered WooCommerce system tools.
	 * @return mixed
	 */
	public static function register_tool( $tools ) {
		if ( ! is_array( $tools ) ) {
			return $tools;
		}

		$tools['bccentralconnector_clear_pricing_cache'] = array(
			'name'     => __( 'Clear pricing cache', 'businesscentralconnector' ),
			'button'   => __( 'Clear', 'businesscentralconnector' ),
			'desc'     => __( 'Invalidate every cached B2B price. Pricing changes clear the cache automatically; use this only if a stale price persists.', 'businesscentralconnector' ),
			'callback' => array( self::class, 'clear_via_tool' ),
		);

		return $tools;
	}

	/**
	 * Clear the pricing cache from the system tool, returning its status message.
	 *
	 * @return string
	 */
	public static function clear_via_tool(): string {
		self::bump();

		return __( 'Pricing cache cleared.', 'businesscentralconnector' );
	}

	/**
	 * The current generation, never below one.
	 *
	 * @return int
	 */
	public static function current(): int {
		return max( 1, (int) get_option( self::OPTION, 1 ) );
	}

	/**
	 * Advance the generation, invalidating every cached price.
	 *
	 * Written autoloaded: {@see self::current()} is read on every storefront
	 * request that resolves a price — and on every rule-free one too, since the
	 * has-rules memo expires against it — so left unautoloaded the counter costs
	 * its own database query per request. §5.3 budgets an object-cache read for
	 * this, not a query. The counter is one small integer, and it changes only on
	 * a pricing write (an admin edit or an integration push), so the alloptions
	 * invalidation that autoloading trades for is rare.
	 *
	 * @return void
	 */
	public static function bump(): void {
		update_option( self::OPTION, self::current() + 1, true );
	}

	/**
	 * Bump when one of the module's settings changes.
	 *
	 * A display setting is an input to the price a shopper sees without being a
	 * write to any rule, so nothing else on this class would notice it — and the
	 * variation-price caches, which are keyed on the generation, would keep
	 * serving prices presented under the old setting until the next pricing edit
	 * (PRC-AC-071). `updated_option` fires only when a value actually changed;
	 * `added_option` covers the first save of all, when the option has no row yet
	 * and `update_option()` falls through to `add_option()` — without it the very
	 * first tick of a display box would be the one save that did not invalidate.
	 *
	 * @param mixed $option The option that was updated.
	 * @return void
	 */
	public static function bump_after_setting_change( $option ): void {
		if ( in_array( (string) $option, Settings::OPTIONS, true ) ) {
			self::bump();
		}
	}

	/**
	 * Bump after a successful mutating write to the module's namespace.
	 *
	 * Hooked on `rest_request_after_callbacks`, which fires after every REST
	 * callback: this is the one place both channels' writes pass through. The
	 * response is returned untouched — this is a side effect, not a filter of
	 * the payload.
	 *
	 * @param mixed            $response The response, a WP_REST_Response or WP_Error.
	 * @param array<mixed>     $handler  The matched route handler (unused).
	 * @param \WP_REST_Request $request  The request being answered.
	 * @return mixed
	 */
	public static function bump_after_write( $response, $handler, $request ) {
		$status = $response instanceof \WP_REST_Response ? $response->get_status() : 0;

		if ( self::should_bump( (string) $request->get_method(), (string) $request->get_route(), $status ) ) {
			self::bump();
		}

		return $response;
	}

	/**
	 * Whether this answered request was a successful write worth invalidating for.
	 *
	 * A read never changes prices; a failed or errored write changed nothing to
	 * invalidate; and only this module's own namespace is ours to bump for.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  Dispatched REST route.
	 * @param int    $status Response status code.
	 * @return bool
	 */
	public static function should_bump( string $method, string $route, int $status ): bool {
		if ( in_array( strtoupper( $method ), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return false;
		}

		if ( $status < 200 || $status >= 300 ) {
			return false;
		}

		$namespace = '/' . Bootstrap::REST_NAMESPACE . '/';

		return str_starts_with( $route, $namespace );
	}
}
