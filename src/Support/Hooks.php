<?php
/**
 * Hook-name helper.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Small helper for building consistently-prefixed hook names.
 *
 * Centralising the prefix keeps every action/filter discoverable and avoids
 * typos across modules. Extension authors can rely on the documented
 * `bccentralconnector_*` namespace.
 */
final class Hooks {

	/**
	 * Shared hook/function prefix for the plugin.
	 *
	 * @var string
	 */
	public const PREFIX = 'bccentralconnector_';

	/**
	 * Build a fully-prefixed hook name from a suffix.
	 *
	 * @param string $suffix Unprefixed hook suffix, e.g. "role_pricing_price".
	 * @return string Prefixed hook name, e.g. "bccentralconnector_role_pricing_price".
	 */
	public static function name( string $suffix ): string {
		return self::PREFIX . ltrim( $suffix, '_' );
	}
}
