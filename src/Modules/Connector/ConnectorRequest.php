<?php
/**
 * Recognises a request sent by the Business Central connector.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\Connector;

defined( 'ABSPATH' ) || exit;

/**
 * The User-Agent test plugin 1.2.0 applied to every connector request.
 *
 * The connector sends `Synfynal - WooCommerce Connector/<version>`; only the
 * publisher name is checked, case-insensitively, exactly as 1.2.0 did.
 */
final class ConnectorRequest {

	/**
	 * Text the User-Agent header must contain.
	 *
	 * @var string
	 */
	public const USER_AGENT_MARKER = 'Synfynal';

	/**
	 * Whether the request comes from the Business Central connector.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 * @return bool
	 */
	public static function is_from_connector( \WP_REST_Request $request ): bool {
		$user_agent = $request->get_header( 'user_agent' );

		return ! empty( $user_agent ) && false !== stripos( $user_agent, self::USER_AGENT_MARKER );
	}
}
