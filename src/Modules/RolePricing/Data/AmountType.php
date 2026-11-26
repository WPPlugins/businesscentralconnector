<?php
/**
 * Amount kinds a price list or rule can define.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Data;

defined( 'ABSPATH' ) || exit;

/**
 * What a price list or rule defines (spec §5.1).
 *
 * `both` is a price plus an optional discount; it is what v0.1 called `any`.
 */
enum AmountType: string {

	case PRICE    = 'price';
	case DISCOUNT = 'discount';
	case BOTH     = 'both';
}
