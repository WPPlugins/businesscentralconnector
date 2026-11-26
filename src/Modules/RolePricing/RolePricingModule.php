<?php
/**
 * B2B Pricing module.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing;

use Synfynal\BusinessCentralConnector\Contracts\Module;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Admin\CustomerSearch;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Admin\GenerateRulesDialog;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Admin\Menu;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Admin\PluginActionLink;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Admin\ProductPricingPanel;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Admin\UsersListColumns;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Cache\CacheGeneration;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Classes\ClassAssignment;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Groups\ProfileSection;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Groups\RoleDefaults;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Install\Installer;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest\Bootstrap;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\SettingsPage;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Storefront\CartPricing;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Storefront\CatalogMode;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Storefront\OrderLinePricing;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Storefront\PriceFilters;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Storefront\QuantityTable;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Storefront\VariationPrices;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Support\Capabilities;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Support\CodeMeta;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Webhooks\Topics;

defined( 'ABSPATH' ) || exit;

/**
 * Customer- and group-based B2B pricing.
 *
 * The module owns its five tables and the repositories that read and write
 * them, the REST API every write goes through, the resolution engine and the
 * admin screens. The internal name is a v0.1 holdover kept deliberately: roles
 * are gone from the model, but renaming the module id would touch every path
 * and option key for no user-visible change (plan D-13).
 */
final class RolePricingModule implements Module {

	/**
	 * Module identifier.
	 *
	 * @var string
	 */
	public const ID = 'role_pricing';

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		// The rest of the plugin runs on WooCommerce 7.9 or later; on one below the price
		// lists' minimum this module only says why it is off.
		if ( ! self::supports_woocommerce( defined( 'WC_VERSION' ) ? WC_VERSION : null ) ) {
			add_action( 'admin_notices', array( self::class, 'woocommerce_too_old_notice' ) );
			return;
		}

		$installer = new Installer();

		add_action( 'bccentralconnector_activate', array( $installer, 'install' ) );

		// Every request, not only wp-admin: after an automatic update the first
		// request may well be Business Central's, and the tables must be there.
		add_action( 'init', array( $installer, 'maybe_install' ) );

		// The settings screen carries the master switch, so it is wired
		// unconditionally — every other surface below reads that switch when its
		// own hook fires (PRC-R-026). The switch is deliberately checked at hook
		// time, not here: registration happens once at `plugins_loaded`, and a
		// store that flips the switch must not need a second request to see it.
		//
		// Constructed inside the filter, never before it: `WC_Settings_Page` is not
		// loaded yet at `plugins_loaded`, so touching the class here would fatal.
		add_filter(
			'woocommerce_get_settings_pages',
			static function ( $pages ) {
				$pages[] = new SettingsPage();

				return $pages;
			}
		);

		( new Bootstrap() )->register();
		( new Menu() )->register();

		// Wired unconditionally, like the settings screen: with the module off the
		// link leads to the switch that turns it back on.
		( new PluginActionLink() )->register();
		( new ClassAssignment() )->register();

		// The one admin write that does not leave the browser as a REST call:
		// bulk authoring orchestrates server-side by decision (spec §5.4), and
		// its handler lives on admin-post.php, which the Menu's own hooks never
		// reach. It still composes the same validated write path.
		( new GenerateRulesDialog() )->register();

		// The customer fields' own search: WooCommerce's, relabelled by username
		// for these screens without touching the one the order editor uses.
		( new CustomerSearch() )->register();

		// The profile's group memberships. Defers building its repositories until
		// a hook fires, so register() stays free of $wpdb — the same deferral the
		// admin Menu and the class assignment use.
		( new ProfileSection() )->register();

		// The admin aids: read-only surfaces that answer "which rules price this
		// product?" and "who is in this group?" where those questions are asked,
		// plus the role mapping that hands a new customer their first groups.
		( new ProductPricingPanel() )->register();
		( new UsersListColumns() )->register();
		( new RoleDefaults() )->register();

		CacheGeneration::register();

		// Every writer of a class or membership meta stores the canonical code,
		// so the binary-collated matches never meet another casing (PRC-R-040).
		CodeMeta::register();

		// Webhook topics hang off the same write path the cache bump does, so an
		// integrator hears about store-side edits without polling (PRC-OQ-003).
		Topics::register();

		// The cart reuses the catalog filters' engine, cache and scope guard, so
		// both share one instance rather than composing two.
		$prices = new PriceFilters();
		$prices->register();
		( new VariationPrices() )->register();
		( new CartPricing( $prices ) )->register();
		( new OrderLinePricing() )->register();

		// The quantity table reads its tiers off the same instance, so a shopper's
		// ladder and their displayed price share one resolution memo.
		( new QuantityTable( $prices ) )->register();

		// Catalog mode needs no engine: it hides prices rather than resolving them.
		( new CatalogMode() )->register();
	}

	/**
	 * Whether a WooCommerce version can run the price lists.
	 *
	 * @param string|null $version WooCommerce version, or null when unknown.
	 * @return bool
	 */
	public static function supports_woocommerce( ?string $version ): bool {
		return null === $version || version_compare( $version, BCCENTRALCONNECTOR_MIN_WC, '>=' );
	}

	/**
	 * Tell a store manager that the price lists are off, and why.
	 *
	 * @return void
	 */
	public static function woocommerce_too_old_notice(): void {
		if ( ! current_user_can( Capabilities::MANAGE_PRICING ) ) {
			return;
		}

		$message = sprintf(
			/* translators: 1: minimum WooCommerce version for price lists, 2: installed WooCommerce version. */
			esc_html__( 'Synfynal Connector for Business Central: price lists need WooCommerce %1$s or later, and this store runs WooCommerce %2$s. Price lists stay off until WooCommerce is updated; everything else works as before.', 'businesscentralconnector' ),
			esc_html( BCCENTRALCONNECTOR_MIN_WC ),
			esc_html( defined( 'WC_VERSION' ) ? WC_VERSION : '' )
		);

		printf( '<div class="notice notice-warning"><p>%s</p></div>', wp_kses_post( $message ) );
	}
}
