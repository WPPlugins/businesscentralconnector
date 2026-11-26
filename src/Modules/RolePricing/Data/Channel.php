<?php
/**
 * Write-channel enum.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Data;

defined( 'ABSPATH' ) || exit;

/**
 * The two channels that write pricing rows (spec PRC-R-019).
 *
 * A row carries this twice: `updated_via`, the channel that last wrote it, and
 * `owner`, the channel that created it. Both hold the same two values, which is
 * exactly why only one of them may ever guard a write — see {@see \Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest\Ownership}.
 *
 * System-set from the write channel, never from the payload (spec §5.4).
 */
enum Channel: string {

	case ADMIN    = 'admin';
	case REST_API = 'rest-api';

	/**
	 * The badge label the admin screens show for this channel.
	 *
	 * Lives on the enum because every screen that renders a channel stamp needs
	 * the same two words: three private copies of this is how the registries
	 * ended up saying "Integration" while the price lists table said "API".
	 *
	 * @return string
	 */
	public function label(): string {
		return match ( $this ) {
			self::REST_API => __( 'API', 'businesscentralconnector' ),
			self::ADMIN    => __( 'Admin', 'businesscentralconnector' ),
		};
	}
}
