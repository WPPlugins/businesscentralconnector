<?php
/**
 * B2B Pricing admin menu and tab router.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Admin;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\CustomerGroupRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\DiscountClassRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceListRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceRuleRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest\Bootstrap;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\Settings;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Support\Capabilities;
use Synfynal\BusinessCentralConnector\Support\Assets;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce → Pricing: the module's admin home.
 *
 * Reads render server-side here (a {@see \WP_List_Table} for lists, PHP forms
 * for the editor); every *write* the screens make goes back through the module's
 * own REST API, so there is one validation path (plan D-9, spec §5.4). This
 * class registers the page, routes its tabs, and hands each screen its
 * repositories — it never writes anything itself.
 */
final class Menu {

	/**
	 * Admin page slug (`?page=`).
	 *
	 * @var string
	 */
	public const PAGE = 'bccentralconnector-pricing';

	/**
	 * The price-list authoring tab, and the default (PRC-UI-001).
	 *
	 * @var string
	 */
	public const TAB_PRICE_LISTS = 'price-lists';

	/**
	 * The discount-class registry tab (PRC-UI-005).
	 *
	 * @var string
	 */
	public const TAB_DISCOUNT_CLASSES = 'discount-classes';

	/**
	 * The pricing-group registry tab (PRC-UI-007).
	 *
	 * @var string
	 */
	public const TAB_PRICING_GROUPS = 'pricing-groups';

	/**
	 * The line-discount-group registry tab (PRC-UI-007).
	 *
	 * Its own tab rather than a second column on the pricing-group one: the two
	 * registries are independent namespaces, and one screen showing both would
	 * invite exactly the cross-registry confusion PRC-AC-018 guards against.
	 *
	 * @var string
	 */
	public const TAB_LINE_DISCOUNT_GROUPS = 'line-discount-groups';

	/**
	 * The diagnostic Price preview tab (PRC-UI-004).
	 *
	 * @var string
	 */
	public const TAB_PRICE_PREVIEW = 'price-preview';

	/**
	 * The hook suffix WordPress assigns our page, for the asset gate.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Wire the admin surface.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ), 20 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Register the Pricing page under the WooCommerce menu.
	 *
	 * @return void
	 */
	public function add_page(): void {
		// Every screen here writes through the module's REST API, which the master
		// switch unregisters — so the page would be read-only and misleading rather
		// than merely idle. It goes with the routes (PRC-R-026).
		if ( ! Settings::module_enabled() ) {
			return;
		}

		$suffix = add_submenu_page(
			'woocommerce',
			__( 'Pricing', 'businesscentralconnector' ),
			__( 'Pricing', 'businesscentralconnector' ),
			Capabilities::MANAGE_PRICING,
			self::PAGE,
			array( $this, 'render' )
		);

		$this->hook_suffix = is_string( $suffix ) ? $suffix : '';
	}

	/**
	 * Render the current tab.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! Capabilities::can_manage_pricing() ) {
			wp_die( esc_html__( 'You are not allowed to manage pricing.', 'businesscentralconnector' ) );
		}

		echo '<div class="wrap woocommerce bccentralconnector-pricing">';

		$this->render_tabs();

		// Every tab is live, so there is no "coming soon" branch
		// left; `current_tab()` only ever returns a key of `tabs()`, and falls back
		// to Price lists, which is what the default arm renders.
		switch ( $this->current_tab() ) {
			case self::TAB_DISCOUNT_CLASSES:
				$this->render_discount_classes();
				break;
			case self::TAB_PRICING_GROUPS:
				$this->render_customer_groups( GroupRegistry::PRICING );
				break;
			case self::TAB_LINE_DISCOUNT_GROUPS:
				$this->render_customer_groups( GroupRegistry::LINE_DISCOUNT );
				break;
			case self::TAB_PRICE_PREVIEW:
				( new PricePreviewScreen() )->render();
				break;
			default:
				$this->render_price_lists();
		}

		echo '</div>';
	}

	/**
	 * Enqueue the module's admin assets on its own page only.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		Assets::enqueue_style( 'bccentralconnector-role-pricing', 'role-pricing.css' );

		// WooCommerce's own search fields power every product and customer picker
		// on these screens. Reusing them means the search behaves exactly as it
		// does everywhere else in wp-admin, and they bring their own styles, which
		// our stylesheet does not carry.
		wp_enqueue_style( 'woocommerce_admin_styles' );

		Assets::enqueue_script(
			'bccentralconnector-role-pricing',
			'role-pricing.js',
			// wp-api-fetch prints the REST root + nonce middleware inline, so the
			// admin channel authenticates as the logged-in author with no extra
			// wiring; wp-i18n gives the screens their translated strings.
			// wc-enhanced-select is a dependency rather than a separate enqueue:
			// the customer field starts its widget by hand, so selectWoo and
			// `wc_enhanced_select_params` have to be there first.
			array( 'wp-api-fetch', 'wp-i18n', 'wp-dom-ready', 'jquery', 'wc-enhanced-select' )
		);

		wp_set_script_translations( 'bccentralconnector-role-pricing', 'businesscentralconnector' );

		wp_localize_script(
			'bccentralconnector-role-pricing',
			'bccentralconnectorRolePricing',
			array(
				'namespace' => Bootstrap::REST_NAMESPACE,
				'page'      => self::PAGE,
				'tab'       => self::TAB_PRICE_LISTS,
			)
		);
	}

	/**
	 * Render the tab navigation.
	 *
	 * @return void
	 */
	private function render_tabs(): void {
		$tabs    = self::tabs();
		$current = $this->current_tab();

		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Pricing', 'businesscentralconnector' ) . '</h1>';

		if ( self::TAB_PRICE_LISTS === $current && ! $this->is_editing() ) {
			printf(
				' <a href="%s" class="page-title-action">%s</a>',
				esc_url( self::url( array( 'action' => 'add' ) ) ),
				esc_html__( 'Add price list', 'businesscentralconnector' )
			);
		}

		echo '<hr class="wp-header-end">';
		echo '<nav class="nav-tab-wrapper">';

		foreach ( $tabs as $slug => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( self::url( array( 'tab' => $slug ) ) ),
				$slug === $current ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}

		echo '</nav>';
	}

	/**
	 * Render the Price lists tab: the list table, or the editor.
	 *
	 * @return void
	 */
	private function render_price_lists(): void {
		// Repositories are built here, at request-handling time, not in a
		// constructor: instantiating them touches $wpdb, and register() runs on
		// every admin request — including ones that never reach this page.
		$lists = new PriceListRepository();
		$rules = new PriceRuleRepository();

		if ( $this->is_editing() ) {
			( new PriceListEditScreen( $lists, $rules ) )->render( $this->edited_id() );
			return;
		}

		$screen = new PriceListsScreen( $lists, $rules );
		$screen->prepare_items();
		$screen->views();

		echo '<form method="get">';
		printf( '<input type="hidden" name="page" value="%s" />', esc_attr( self::PAGE ) );
		printf( '<input type="hidden" name="tab" value="%s" />', esc_attr( self::TAB_PRICE_LISTS ) );
		$screen->display();
		echo '</form>';
	}

	/**
	 * Render the Discount classes tab: the two-column registry.
	 *
	 * @return void
	 */
	private function render_discount_classes(): void {
		// Repositories are built at request-handling time, not in a constructor,
		// for the same reason the price-lists tab does it: register() runs on
		// every admin request and instantiating a repository touches $wpdb.
		( new DiscountClassesScreen( new DiscountClassRepository(), new PriceRuleRepository() ) )->render();
	}

	/**
	 * Render one customer-group registry tab (PRC-UI-007).
	 *
	 * One method for both tabs: the registries are identical in shape, so the
	 * screen takes the registry rather than existing twice.
	 *
	 * @param GroupRegistry $registry Registry to render.
	 * @return void
	 */
	private function render_customer_groups( GroupRegistry $registry ): void {
		( new CustomerGroupsScreen( new CustomerGroupRepository( $registry ), new PriceListRepository() ) )->render();
	}

	/**
	 * The requested tab, defaulting to Price lists.
	 *
	 * @return string
	 */
	private function current_tab(): string {
		$tabs = self::tabs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab routing, no state change.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : self::TAB_PRICE_LISTS;

		return isset( $tabs[ $tab ] ) ? $tab : self::TAB_PRICE_LISTS;
	}

	/**
	 * Whether the editor was requested (add or edit).
	 *
	 * @return bool
	 */
	private function is_editing(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen routing, no state change.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';

		return 'add' === $action || 'edit' === $action;
	}

	/**
	 * The list id being edited, or 0 when adding a new one.
	 *
	 * @return int
	 */
	private function edited_id(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen routing, no state change.
		return isset( $_GET['list'] ) ? absint( wp_unslash( $_GET['list'] ) ) : 0;
	}

	/**
	 * The tab slug → label map.
	 *
	 * @return array<string, string>
	 */
	public static function tabs(): array {
		return array(
			self::TAB_PRICE_LISTS          => __( 'Price lists', 'businesscentralconnector' ),
			self::TAB_DISCOUNT_CLASSES     => __( 'Discount classes', 'businesscentralconnector' ),
			self::TAB_PRICING_GROUPS       => __( 'Pricing groups', 'businesscentralconnector' ),
			self::TAB_LINE_DISCOUNT_GROUPS => __( 'Line discount groups', 'businesscentralconnector' ),
			self::TAB_PRICE_PREVIEW        => __( 'Price preview', 'businesscentralconnector' ),
		);
	}

	/**
	 * Build a URL to this admin page, merging in the given query args.
	 *
	 * A `false` value drops that arg from the URL (`add_query_arg` semantics).
	 *
	 * @param array<string, string|false> $args Extra query args.
	 * @return string
	 */
	public static function url( array $args = array() ): string {
		$defaults = array(
			'page' => self::PAGE,
			'tab'  => self::TAB_PRICE_LISTS,
		);

		return add_query_arg( array_merge( $defaults, $args ), admin_url( 'admin.php' ) );
	}
}
