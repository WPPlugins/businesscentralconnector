<?php
/**
 * B2B Pricing settings screen (PRC-UI-011).
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Code;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Groups\RoleDefaults;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\CustomerGroupRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Storefront\PriceDisplay;
use WC_Admin_Settings;
use WC_Settings_Page;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce → Settings → Pricing (§6.6.3).
 *
 * A `WC_Settings_Page` rather than a hand-rolled screen: WooCommerce already
 * owns the tab, the `manage_woocommerce` gate, the nonce and the save round-trip
 * for every field type used here, so this class only declares the fields.
 *
 * It is registered even when the master switch is off — otherwise the switch
 * would be a one-way door.
 */
final class SettingsPage extends WC_Settings_Page {

	/**
	 * Settings tab slug (`?tab=`).
	 *
	 * @var string
	 */
	public const TAB = 'pricing';

	/**
	 * The field type of the role → default groups mapping (PRC-R-036).
	 *
	 * WooCommerce has no matrix field, so the mapping declares a type of its own
	 * and WooCommerce hands the *rendering* back to this class. Saving stays on
	 * WooCommerce's own path: the selects post under the option name, so
	 * `save_fields()` picks the value up like any other field and this class only
	 * sanitizes it through `woocommerce_admin_settings_sanitize_option_{option}`.
	 * The older `woocommerce_update_option_{type}` action would have done both at
	 * once, but WooCommerce deprecated it in 2.4.0 and warns on every save.
	 *
	 * The mapping stays inside the settings form rather than becoming a screen of
	 * its own, which is why neither it nor the backfill button needs a nonce or a
	 * capability check: `WC_Admin_Settings::save()` has verified both before
	 * either hook fires.
	 *
	 * @var string
	 */
	private const ROLE_DEFAULTS_FIELD = 'bccentralconnector_role_defaults';

	/**
	 * The submit control that runs the one-time backfill.
	 *
	 * @var string
	 */
	private const BACKFILL_FIELD = 'bccentralconnector_apply_role_defaults';

	/**
	 * Declare the tab and let WooCommerce wire its hooks.
	 */
	public function __construct() {
		$this->id    = self::TAB;
		$this->label = __( 'Pricing', 'businesscentralconnector' );

		add_action( 'woocommerce_admin_field_' . self::ROLE_DEFAULTS_FIELD, array( $this, 'render_role_defaults' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . Settings::ROLE_DEFAULTS, array( $this, 'sanitize_role_defaults' ), 10, 3 );

		// The backfill button is a submit control of its own, and WooCommerce
		// saves only when its own “Save changes” button posted — without this
		// the page would reload having saved nothing and run nothing.
		add_filter( 'woocommerce_save_settings_' . self::TAB, array( $this, 'save_on_backfill' ) );

		// After `save_fields()`, so the backfill reads the switch this very
		// submit set rather than the value it is replacing.
		add_action( 'woocommerce_update_options_' . self::TAB, array( $this, 'run_backfill' ) );

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_styles' ) );

		parent::__construct();
	}

	/**
	 * The settings of §6.6.3.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	protected function get_settings_for_default_section(): array {
		return array(
			array(
				'title' => __( 'Pricing', 'businesscentralconnector' ),
				// Readiness guidance, inline where the amounts are configured
				// (PRC-R-031): the module stores amounts on one basis and never
				// converts between bases, so a store that later changes its tax
				// setup keeps the amounts it entered — the same thing WooCommerce
				// does with a product's own price. Said here because the settings
				// section is the only screen every store owner opens.
				'desc'  => __( 'Prices and discounts you enter are stored on your store\'s catalog price basis — the same basis as a product\'s own price. Changing your store\'s tax setup does not convert them, exactly as it does not convert native product prices.', 'businesscentralconnector' ),
				'type'  => 'title',
				'id'    => 'bccentralconnector_role_pricing_options',
			),
			array(
				'title'   => __( 'Enable Pricing module', 'businesscentralconnector' ),
				'desc'    => __( 'When off, stock WooCommerce pricing applies everywhere and the pricing REST routes are unregistered. No data is deleted.', 'businesscentralconnector' ),
				'id'      => Settings::MODULE_ENABLED,
				'type'    => 'checkbox',
				'default' => 'yes',
			),
			array(
				'title'   => __( 'Enable customer pricing', 'businesscentralconnector' ),
				'desc'    => __( 'Turns off storefront price resolution only; the API and admin keep working.', 'businesscentralconnector' ),
				'id'      => Settings::CUSTOMER_PRICING_ENABLED,
				'type'    => 'checkbox',
				'default' => 'yes',
			),
			array(
				'title'    => __( 'Rule price display', 'businesscentralconnector' ),
				'desc_tip' => __( 'A plain price replaces the displayed price; sale styling shows it as a saving off the regular price; regular price with savings strikes the regular price through beside it and never marks the product on sale.', 'businesscentralconnector' ),
				'id'       => Settings::RULE_PRICE_DISPLAY,
				'type'     => 'select',
				'default'  => 'plain',
				'options'  => array(
					'plain'                    => __( 'Plain price', 'businesscentralconnector' ),
					PriceDisplay::MODE_SALE    => __( 'Sale styling', 'businesscentralconnector' ),
					PriceDisplay::MODE_SAVINGS => __( 'Regular price with savings', 'businesscentralconnector' ),
				),
			),
			array(
				'title'   => __( 'Hide prices from visitors', 'businesscentralconnector' ),
				'desc'    => __( 'Visitors must log in to see prices or buy: prices and add-to-cart buttons are replaced with a log-in prompt across the shop, product pages, search and the storefront API. Search engines crawl as visitors, so price rich-snippets are removed while this is on.', 'businesscentralconnector' ),
				'id'      => Settings::HIDE_PRICES_FROM_VISITORS,
				'type'    => 'checkbox',
				'default' => 'no',
			),
			array(
				'title'   => __( 'Show quantity pricing', 'businesscentralconnector' ),
				'desc'    => __( 'Show a quantity-pricing table on the product page when more than one tier applies to the shopper.', 'businesscentralconnector' ),
				'id'      => Settings::SHOW_QUANTITY_PRICING,
				'type'    => 'checkbox',
				'default' => 'yes',
			),
			array(
				'title' => __( 'Default groups for new customers', 'businesscentralconnector' ),
				'desc'  => __( 'A customer created with a mapped role, or later given one, receives these groups — but only where their membership is empty. Editing this mapping never changes an existing customer.', 'businesscentralconnector' ),
				'id'    => Settings::ROLE_DEFAULTS,
				'type'  => self::ROLE_DEFAULTS_FIELD,
			),
			array(
				'title'   => __( 'Allow editing active price lists', 'businesscentralconnector' ),
				'desc'    => __( 'When off, edit an active list via the draft round-trip. While a rule is in draft its price is not applied to shoppers.', 'businesscentralconnector' ),
				'id'      => Settings::ALLOW_EDIT_ACTIVE_LISTS,
				'type'    => 'checkbox',
				'default' => 'no',
			),
			array(
				'title'   => __( 'Delete data on uninstall', 'businesscentralconnector' ),
				'desc'    => __( 'When off, everything this plugin stores is kept if the plugin is removed.', 'businesscentralconnector' ),
				'id'      => Settings::DELETE_DATA_ON_UNINSTALL,
				'type'    => 'checkbox',
				'default' => 'no',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'bccentralconnector_role_pricing_options',
			),
		);
	}

	/**
	 * Render the role mapping table and its backfill button.
	 *
	 * @param array<string, mixed> $field The field declaration.
	 * @return void
	 */
	public function render_role_defaults( $field ): void {
		$mapping = RoleDefaults::mapping();
		$options = $this->group_options();

		echo '<tr valign="top"><th scope="row" class="titledesc">';
		echo '<label>' . esc_html( (string) ( $field['title'] ?? '' ) ) . '</label>';
		echo '</th><td class="forminp"><fieldset>';

		echo '<table class="widefat striped bccentralconnector-role-defaults"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Role', 'businesscentralconnector' ) . '</th>';

		foreach ( GroupRegistry::cases() as $registry ) {
			echo '<th scope="col">' . esc_html( self::registry_label( $registry ) ) . '</th>';
		}

		echo '</tr></thead><tbody>';

		foreach ( self::roles() as $role => $role_name ) {
			printf( '<tr><td>%s</td>', esc_html( $role_name ) );

			foreach ( GroupRegistry::cases() as $registry ) {
				$this->render_role_select( $role, $registry, $options[ $registry->value ], $mapping[ $role ][ $registry->value ] ?? '' );
			}

			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '<p class="description">' . esc_html( (string) ( $field['desc'] ?? '' ) ) . '</p>';

		// The mapping itself stays editable with the master switch off — it is
		// data entry, and switching back on must resume from what was authored.
		// The backfill is not: it writes membership meta, which a switched-off
		// module must not do (PRC-R-026), and offering a button that can only
		// report “0 customers” would read as “everybody already has a group”.
		if ( Settings::module_enabled() ) {
			printf(
				'<p><button type="submit" class="button" name="%s" value="1">%s</button> <span class="description"> %s</span></p>',
				esc_attr( self::BACKFILL_FIELD ),
				esc_html__( 'Apply defaults to customers without groups', 'businesscentralconnector' ),
				esc_html__( 'Saves this page, then fills only the memberships that are empty. It never changes a group a customer already holds.', 'businesscentralconnector' )
			);
		}

		echo '</fieldset></td></tr>';
	}

	/**
	 * Undo the settings form's own table CSS on the mapping's nested table.
	 *
	 * The matrix renders inside WooCommerce's `<table class="form-table">`, and
	 * core's rules for that table are *descendant* selectors, so they reach the
	 * nested table's cells too. `.form-table th` (forms.css) beats
	 * `.widefat th` (common.css) on load order at equal specificity and lands a
	 * `padding-left` of 0 on the headings against the 10px the body cells keep
	 * from `.form-table td` — so every heading sits left of the column it labels.
	 * It also forces a 200px width on the first one.
	 *
	 * Carried inline rather than added to `role-pricing.css`, which the module
	 * loads on its own screens only and not on this one. It rides core's `common`
	 * handle, which every wp-admin page registers, rather than
	 * `woocommerce_admin_styles`, whose registration depends on hook order this
	 * cannot see — and `wp_add_inline_style()` on an unregistered handle drops the
	 * CSS without saying so. Load order does not matter either way: the selector
	 * outranks `.form-table th` on specificity.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public function enqueue_styles( $hook_suffix ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reads which settings tab is on screen; changes nothing.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		if ( 'woocommerce_page_wc-settings' !== $hook_suffix || self::TAB !== $tab ) {
			return;
		}

		wp_add_inline_style(
			'common',
			'.form-table .bccentralconnector-role-defaults th,.form-table .bccentralconnector-role-defaults td{width:auto;padding:8px 10px}'
		);
	}

	/**
	 * Let the backfill button save the page the way “Save changes” does.
	 *
	 * WooCommerce saves a settings tab only when its own submit button posted
	 * (`WC_Admin_Menus::save_settings()`), so a second submit control has to say
	 * so or the page reloads having discarded the edits and run nothing. Saving
	 * is still `WC_Admin_Settings::save()`, which verifies the settings nonce and
	 * `manage_woocommerce` before writing anything.
	 *
	 * @param bool $save Whether WooCommerce would already save this request.
	 * @return bool
	 */
	public function save_on_backfill( $save ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Chooses whether to enter the save path; that path verifies the nonce and the capability itself.
		return (bool) $save || isset( $_POST[ self::BACKFILL_FIELD ] );
	}

	/**
	 * Validate the submitted mapping before WooCommerce stores it.
	 *
	 * A submitted code is resolved through its registry and stored in the
	 * registry's own spelling; one the registry does not hold is dropped, so the
	 * mapping can never name a group that would be refused at fill time. The same
	 * goes for a role the site does not have, and for a value of the wrong shape:
	 * the matrix is two levels of `role => registry => code` and anything else is
	 * a hand-built request, not something the screen can post.
	 *
	 * The unslashed raw value is read in preference to the cleaned one, because
	 * `wc_clean()` would mangle a code holding a tag-like or percent sequence
	 * (PRC-R-040); every code is still resolved through its registry below.
	 *
	 * @param mixed $value     Submitted value, already run through `wc_clean()`.
	 * @param mixed $option    The field definition (unused).
	 * @param mixed $raw_value Submitted value, unslashed but not cleaned.
	 * @return array<string, array<string, string>>
	 */
	public function sanitize_role_defaults( $value, $option = array(), $raw_value = null ): array {
		$roles      = self::roles();
		$registries = $this->registries();
		$mapping    = array();
		$submitted  = is_array( $raw_value ) ? $raw_value : $value;

		foreach ( is_array( $submitted ) ? $submitted : array() as $role => $defaults ) {
			$role = sanitize_key( (string) $role );

			if ( ! isset( $roles[ $role ] ) || ! is_array( $defaults ) ) {
				continue;
			}

			foreach ( GroupRegistry::cases() as $registry ) {
				$code = Code::from_request( $defaults[ $registry->value ] ?? '' );

				if ( '' === $code ) {
					continue;
				}

				$group = $registries[ $registry->value ]->find( $code );

				if ( null !== $group ) {
					$mapping[ $role ][ $registry->value ] = $group->code;
				}
			}
		}

		return $mapping;
	}

	/**
	 * Run the one-time backfill when its button was the submit.
	 *
	 * Hooked after `save_fields()` has committed every option on the tab, so the
	 * master switch and the mapping it reads are this submit's, not the previous
	 * request's. WooCommerce has already verified the nonce and the capability by
	 * the time this fires.
	 *
	 * @return void
	 */
	public function run_backfill(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by WC_Admin_Settings::save() before this hook.
		if ( ! isset( $_POST[ self::BACKFILL_FIELD ] ) || ! Settings::module_enabled() ) {
			return;
		}

		$touched = ( new RoleDefaults() )->backfill();

		WC_Admin_Settings::add_message(
			sprintf(
				/* translators: %d: number of customers whose blank memberships were filled. */
				_n(
					'Applied the default groups to %d customer who had none.',
					'Applied the default groups to %d customers who had none.',
					$touched,
					'businesscentralconnector'
				),
				$touched
			)
		);
	}

	/**
	 * Render one role's select for one registry.
	 *
	 * @param string                $role     Role slug.
	 * @param GroupRegistry         $registry Registry the select offers.
	 * @param array<string, string> $options  Group code => label.
	 * @param string                $current  Currently mapped code.
	 * @return void
	 */
	private function render_role_select( string $role, GroupRegistry $registry, array $options, string $current ): void {
		printf(
			'<td><select name="%s[%s][%s]"><option value="">%s</option>',
			esc_attr( Settings::ROLE_DEFAULTS ),
			esc_attr( $role ),
			esc_attr( $registry->value ),
			esc_html__( '— None —', 'businesscentralconnector' )
		);

		foreach ( $options as $code => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( (string) $code ),
				selected( $current, (string) $code, false ),
				esc_html( $label )
			);
		}

		echo '</select></td>';
	}

	/**
	 * Each registry's groups as `code => label` options.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function group_options(): array {
		$options = array();

		foreach ( $this->registries() as $value => $repository ) {
			$options[ $value ] = array();

			foreach ( $repository->find_all() as $group ) {
				$options[ $value ][ $group->code ] = '' === $group->name ? $group->code : $group->code . ' — ' . $group->name;
			}
		}

		return $options;
	}

	/**
	 * A repository per registry, built at request-handling time.
	 *
	 * @return array<string, CustomerGroupRepository>
	 */
	private function registries(): array {
		$repositories = array();

		foreach ( GroupRegistry::cases() as $registry ) {
			$repositories[ $registry->value ] = new CustomerGroupRepository( $registry );
		}

		return $repositories;
	}

	/**
	 * The site's roles as slug => display name.
	 *
	 * @return array<string, string>
	 */
	private static function roles(): array {
		$roles = wp_roles()->get_names();

		return is_array( $roles ) ? $roles : array();
	}

	/**
	 * One registry's column heading.
	 *
	 * @param GroupRegistry $registry Registry.
	 * @return string
	 */
	private static function registry_label( GroupRegistry $registry ): string {
		return GroupRegistry::PRICING === $registry
			? __( 'Pricing group', 'businesscentralconnector' )
			: __( 'Line discount group', 'businesscentralconnector' );
	}
}
