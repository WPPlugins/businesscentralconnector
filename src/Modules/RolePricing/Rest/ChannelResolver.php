<?php
/**
 * Write-channel resolution.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Channel;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether a write came from the admin screens or from the REST API.
 *
 * The *channel* stamps `updated_via` and `owner`, never the payload (spec
 * §5.4). The channel is read from what actually authenticated the request:
 * WordPress records cookie authentication in `$wp_rest_auth_cookie` and requires
 * a `wp_rest` nonce in a location it controls before it will honour that
 * session. Anything else — a WooCommerce key pair, an application password — is
 * the machine channel.
 *
 * Deliberately no request parameter: reading a nonce out of the request would
 * let a JSON body claim the admin channel, which is precisely the masquerade
 * PRC-R-019's ownership guard depends on being impossible.
 */
final class ChannelResolver {

	/**
	 * Resolve the channel to stamp on a write.
	 *
	 * @return Channel
	 */
	public static function resolve(): Channel {
		return self::is_cookie_channel() ? Channel::ADMIN : Channel::REST_API;
	}

	/**
	 * Whether WordPress authenticated this request over the cookie session.
	 *
	 * @return bool
	 */
	private static function is_cookie_channel(): bool {
		global $wp_rest_auth_cookie;

		if ( true !== $wp_rest_auth_cookie ) {
			return false;
		}

		// The two places core reads the REST nonce from (see rest_cookie_check_errors);
		// notably not the request body, which a machine caller controls.
		return isset( $_REQUEST['_wpnonce'] ) || isset( $_SERVER['HTTP_X_WP_NONCE'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Detecting the auth channel, not verifying a nonce; core verified it already.
	}
}
