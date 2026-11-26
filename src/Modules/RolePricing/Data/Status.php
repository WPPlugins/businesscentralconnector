<?php
/**
 * Status enum.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Lifecycle state of a price list or price rule (spec §5.1).
 */
enum Status: string {

	case DRAFT    = 'draft';
	case ACTIVE   = 'active';
	case INACTIVE = 'inactive';
}
