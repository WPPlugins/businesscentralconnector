<?php
/**
 * Customer-group registries.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Data;

defined( 'ABSPATH' ) || exit;

/**
 * The two independent customer-group registries (spec §5.1, PRC-R-029).
 *
 * Independent is the whole point: the same code may exist in both as two
 * unrelated groups, so every lookup, list audience and membership carries its
 * registry. A lookup that forgets it silently merges the two namespaces, which
 * is the defect PRC-AC-018 guards against.
 */
enum GroupRegistry: string {

	case PRICING       = 'pricing';
	case LINE_DISCOUNT = 'line_discount';

	/**
	 * The table suffix holding this registry.
	 *
	 * @return string
	 */
	public function table(): string {
		return match ( $this ) {
			self::PRICING       => 'bccentralconnector_pricing_groups',
			self::LINE_DISCOUNT => 'bccentralconnector_line_discount_groups',
		};
	}

	/**
	 * The user meta key holding a customer's membership of this registry.
	 *
	 * @return string
	 */
	public function meta_key(): string {
		return match ( $this ) {
			self::PRICING       => '_bccentralconnector_pricing_group',
			self::LINE_DISCOUNT => '_bccentralconnector_line_discount_group',
		};
	}

	/**
	 * The list audience that targets this registry.
	 *
	 * @return AudienceType
	 */
	public function audience_type(): AudienceType {
		return match ( $this ) {
			self::PRICING       => AudienceType::PRICING_GROUP,
			self::LINE_DISCOUNT => AudienceType::LINE_DISCOUNT_GROUP,
		};
	}
}
