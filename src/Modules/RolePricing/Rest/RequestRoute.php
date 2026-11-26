<?php
/**
 * The REST route the current request addresses.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the requested REST route from the raw request, before dispatch.
 *
 * Two callers need this early — {@see AuthShim}, deciding whether to engage
 * WooCommerce key auth, and {@see \Synfynal\BusinessCentralConnector\Modules\RolePricing\Storefront\ResolutionScope},
 * deciding whether a REST request is a Store API request in resolution scope.
 * Both must read the *route*, anchored under the REST prefix: scanning the raw
 * URI instead would let a query-string parameter carrying a namespace decide.
 */
final class RequestRoute {

	/**
	 * The REST route this request addresses, or an empty string when it is not a
	 * REST request at all.
	 *
	 * Covers both forms WordPress dispatches on: the pretty path under the REST
	 * prefix, and the `rest_route` query var used when permalinks are plain.
	 *
	 * @return string
	 */
	public static function current(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading the route WordPress itself dispatches on, not acting on input.
		$rest_route = isset( $_GET['rest_route'] ) ? sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ) : '';

		if ( '' !== $rest_route ) {
			return '/' . ltrim( $rest_route, '/' );
		}

		if ( empty( $_SERVER['REQUEST_URI'] ) ) {
			return '';
		}

		$path = wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );

		if ( ! is_string( $path ) || '' === $path ) {
			return '';
		}

		$prefix   = '/' . trailingslashit( rest_get_url_prefix() );
		$position = strpos( $path, $prefix );

		if ( false === $position ) {
			return '';
		}

		return '/' . ltrim( substr( $path, $position + strlen( $prefix ) ), '/' );
	}
}
