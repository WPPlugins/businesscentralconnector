<?php
/**
 * B2B Pricing settings accessors.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Storefront\PriceDisplay;

defined( 'ABSPATH' ) || exit;

/**
 * Typed reads of the module's stored settings.
 *
 * Every setting is read through here rather than with a bare `get_option()`, so
 * one place owns each default. {@see SettingsPage} is the screen that writes
 * them (§6.6.3, PRC-UI-011).
 */
final class Settings {

	/**
	 * The master switch: off means stock WooCommerce pricing (PRC-R-026).
	 *
	 * @var string
	 */
	public const MODULE_ENABLED = 'bccentralconnector_role_pricing_enabled';

	/**
	 * Whether storefront price resolution runs at all.
	 *
	 * @var string
	 */
	public const CUSTOMER_PRICING_ENABLED = 'bccentralconnector_role_pricing_customer_pricing';

	/**
	 * Whether an active price list may be edited in place (PRC-R-020).
	 *
	 * @var string
	 */
	public const ALLOW_EDIT_ACTIVE_LISTS = 'bccentralconnector_role_pricing_allow_edit_active_lists';

	/**
	 * How a rule price that undercuts the regular price is styled (PRC-OQ-001).
	 *
	 * @var string
	 */
	public const RULE_PRICE_DISPLAY = 'bccentralconnector_role_pricing_rule_price_display';

	/**
	 * Whether logged-out visitors are shown prices at all (PRC-R-035).
	 *
	 * @var string
	 */
	public const HIDE_PRICES_FROM_VISITORS = 'bccentralconnector_role_pricing_hide_prices';

	/**
	 * Whether the quantity-pricing table renders on product pages (PRC-R-038).
	 *
	 * @var string
	 */
	public const SHOW_QUANTITY_PRICING = 'bccentralconnector_role_pricing_show_quantity_pricing';

	/**
	 * Whether deleting the plugin also deletes the module's pricing data.
	 *
	 * @var string
	 */
	public const DELETE_DATA_ON_UNINSTALL = 'bccentralconnector_role_pricing_delete_data';

	/**
	 * Role → default group memberships for new customers (PRC-R-036).
	 *
	 * The one setting whose value is a structure rather than a scalar, so its
	 * typed read lives with the feature that owns the shape,
	 * {@see \Synfynal\BusinessCentralConnector\Modules\RolePricing\Groups\RoleDefaults::mapping()},
	 * rather than here. This constant still owns the option name.
	 *
	 * @var string
	 */
	public const ROLE_DEFAULTS = 'bccentralconnector_role_pricing_role_defaults';

	/**
	 * Every option the settings screen owns, for the uninstall sweep.
	 *
	 * @var string[]
	 */
	public const OPTIONS = array(
		self::MODULE_ENABLED,
		self::CUSTOMER_PRICING_ENABLED,
		self::ALLOW_EDIT_ACTIVE_LISTS,
		self::RULE_PRICE_DISPLAY,
		self::HIDE_PRICES_FROM_VISITORS,
		self::SHOW_QUANTITY_PRICING,
		self::DELETE_DATA_ON_UNINSTALL,
		self::ROLE_DEFAULTS,
	);

	/**
	 * Whether the Pricing module is switched on at all (PRC-R-026).
	 *
	 * Off means stock WooCommerce prices everywhere, no pricing REST routes, and
	 * no WooCommerce → Pricing screens — those write through the routes, so they
	 * would be a dead end. What stays is the module's data-entry on WooCommerce's
	 * own screens: the pricing group on the product editor and the B2B section on
	 * a user profile, which write directly and let a store keep curating while the
	 * switch is off. Nothing is deleted — the switch is reversible, which is why
	 * it is a setting and not an uninstall.
	 *
	 * @return bool
	 */
	public static function module_enabled(): bool {
		return 'no' !== get_option( self::MODULE_ENABLED, 'yes' );
	}

	/**
	 * Whether storefront price resolution runs.
	 *
	 * The narrower switch: off leaves the API and the admin screens working, so a
	 * store can load and audit its pricing before exposing it to shoppers. The
	 * master switch subsumes it — off there means off here too.
	 *
	 * @return bool
	 */
	public static function customer_pricing_enabled(): bool {
		return self::module_enabled() && 'no' !== get_option( self::CUSTOMER_PRICING_ENABLED, 'yes' );
	}

	/**
	 * Whether deleting the plugin should delete the module's pricing data.
	 *
	 * Off by default, deliberately: contract prices are not recoverable from a
	 * WooCommerce backup of products, and a plugin is often deleted to be
	 * reinstalled.
	 *
	 * @return bool
	 */
	public static function delete_data_on_uninstall(): bool {
		return 'yes' === get_option( self::DELETE_DATA_ON_UNINSTALL, 'no' );
	}

	/**
	 * Whether the admin channel may edit an active price list in place.
	 *
	 * Off by default, and deliberately so: an active list holds live contract
	 * prices, so the safe path is the draft round-trip. This gate governs the
	 * admin channel only — a machine-credentialed write into an active list is
	 * always accepted, because unattended sync must not depend on a UI toggle.
	 *
	 * @return bool
	 */
	public static function allow_editing_active_lists(): bool {
		return 'yes' === get_option( self::ALLOW_EDIT_ACTIVE_LISTS, 'no' );
	}

	/**
	 * The store's rule-price display mode (PRC-OQ-001, D28).
	 *
	 * Plain by default: a rule price replaces the displayed price with no
	 * strikethrough, so it reads differently from a public sale. A store may
	 * instead choose 'sale' styling, which presents an undercutting rule price as
	 * a saving off the regular price, or 'savings', which strikes the regular
	 * price through beside it with a "You save" note while leaving every on-sale
	 * state — stored and runtime — false.
	 *
	 * @return string One of 'plain', 'sale' or 'savings'.
	 */
	public static function rule_price_display(): string {
		$mode = (string) get_option( self::RULE_PRICE_DISPLAY, 'plain' );

		return in_array( $mode, array( PriceDisplay::MODE_SALE, PriceDisplay::MODE_SAVINGS ), true ) ? $mode : 'plain';
	}

	/**
	 * Whether logged-out visitors are shown prices and buying at all (PRC-R-035).
	 *
	 * Off by default. Obeys the master switch and nothing else — a store that has
	 * switched the module off gets stock WooCommerce, prices visible, and the
	 * narrower customer-pricing switch governs *which* price a shopper sees, not
	 * whether a visitor may see one.
	 *
	 * @return bool
	 */
	public static function hide_prices_from_visitors(): bool {
		return self::module_enabled() && 'yes' === get_option( self::HIDE_PRICES_FROM_VISITORS, 'no' );
	}

	/**
	 * Whether the quantity-pricing table renders on product pages (PRC-R-038).
	 *
	 * On by default: a store that sets up quantity tiers wants shoppers to see
	 * them before the cart. A store that saved the setting keeps its choice.
	 * Gated on storefront resolution rather than the master switch alone: the
	 * table is one view of the resolved price, so it must not outlive the
	 * prices it describes.
	 *
	 * @return bool
	 */
	public static function show_quantity_pricing(): bool {
		return self::customer_pricing_enabled() && 'yes' === get_option( self::SHOW_QUANTITY_PRICING, 'yes' );
	}
}
