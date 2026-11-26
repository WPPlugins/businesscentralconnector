<?php
/**
 * Resolution context scoping (PRC-R-018).
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Storefront;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest\RequestRoute;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether the current request is one prices should be resolved for.
 *
 * Resolution runs where a shopper needs it — the storefront, the Store API and
 * cart/checkout — and is bypassed everywhere a stored price must be returned as
 * itself: the general product/analytics REST API, wp-admin (the Price preview
 * and order add-line paths call the engine directly, not through these
 * filters), WP-CLI and exporters (PRC-R-018). So a catalog API read returns the
 * regular price (PRC-AC-048), and an export never ships role-specific prices.
 *
 * The Store API is the trap: it is a REST request, so the naive "bypass REST"
 * reading would silently leave block carts on stock prices. It is matched
 * explicitly and tested as such.
 */
final class ResolutionScope {

	/**
	 * Whether prices should be resolved for the current request.
	 *
	 * @return bool
	 */
	public static function in_scope(): bool {
		// The store's own switches come first: this is the single gate every
		// storefront price filter and the cart already pass through, so honouring
		// them here turns resolution off everywhere at once
		// (PRC-R-026) without a guard per filter.
		if ( ! Settings::customer_pricing_enabled() ) {
			return false;
		}

		$is_cli   = defined( 'WP_CLI' ) && WP_CLI;
		$is_rest  = wp_is_rest_endpoint();
		$route    = $is_rest ? RequestRoute::current() : '';
		$is_admin = is_admin();

		return self::decide( (bool) $is_cli, $is_rest, $route, $is_admin );
	}

	/**
	 * The scoping decision, isolated from how the signals are gathered.
	 *
	 * @param bool   $is_cli   Whether this is a WP-CLI invocation.
	 * @param bool   $is_rest  Whether this is a REST request.
	 * @param string $rest_route The dispatched REST route, when this is a REST request.
	 * @param bool   $is_admin Whether this is a wp-admin request.
	 * @return bool
	 */
	public static function decide( bool $is_cli, bool $is_rest, string $rest_route, bool $is_admin ): bool {
		if ( $is_cli ) {
			return false;
		}

		// A REST request resolves only when it is the Store API; every other
		// namespace — the catalog API, analytics — reads stored prices.
		if ( $is_rest ) {
			return str_starts_with( $rest_route, '/wc/store' );
		}

		// wp-admin (product edit, CSV export) is out of scope; the two admin
		// paths that do resolve call the engine directly, never these filters.
		if ( $is_admin ) {
			return false;
		}

		return true;
	}
}
