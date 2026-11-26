<?php
/**
 * Price list editor screen.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Admin;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\AmountType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\AudienceType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceList;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceRule;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\TargetType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Status;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceListRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceRuleRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\CustomerGroupRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\DiscountClassRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The price list header form and its rules grid (PRC-UI-002).
 *
 * Server-rendered per plan D-9: the form shows the stored row, but every save,
 * status change, and rule edit is dispatched from JS against the module's REST
 * API — the one validated write path. The type-driven rule form and the
 * PRC-R-020 edit gate are set up here in markup and driven by role-pricing.js.
 */
final class PriceListEditScreen {

	/**
	 * Price list storage.
	 *
	 * @var PriceListRepository
	 */
	private PriceListRepository $lists;

	/**
	 * Price rule storage.
	 *
	 * @var PriceRuleRepository
	 */
	private PriceRuleRepository $rules;

	/**
	 * Constructor.
	 *
	 * @param PriceListRepository $lists Price list storage.
	 * @param PriceRuleRepository $rules Price rule storage.
	 */
	public function __construct( PriceListRepository $lists, PriceRuleRepository $rules ) {
		$this->lists = $lists;
		$this->rules = $rules;
	}

	/**
	 * Render the editor for a list, or the "new list" form when id is 0.
	 *
	 * @param int $id List id, or 0 to add a new one.
	 * @return void
	 */
	public function render( int $id ): void {
		$price_list = 0 === $id ? null : $this->lists->find( $id );

		if ( 0 !== $id && null === $price_list ) {
			$this->render_missing();
			return;
		}

		$read_only = null !== $price_list
			&& Status::ACTIVE === $price_list->status
			&& ! Settings::allow_editing_active_lists();

		echo '<div class="bccentralconnector-edit" data-bccentralconnector-list-form data-list-id="' . esc_attr( (string) $id ) . '">';

		$this->render_back_link();

		if ( null !== $price_list ) {
			$this->render_status_bar( $price_list, $read_only );
		}

		$this->render_header_form( $price_list, $read_only );

		if ( null !== $price_list ) {
			$this->render_rules_section( $price_list, $read_only );
		} else {
			echo '<p class="description">' . esc_html__( 'Save the list to start adding rules.', 'businesscentralconnector' ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * The "list not found" notice.
	 *
	 * @return void
	 */
	private function render_missing(): void {
		echo '<div class="notice notice-error inline"><p>';
		esc_html_e( 'That price list does not exist.', 'businesscentralconnector' );
		echo ' <a href="' . esc_url( Menu::url() ) . '">' . esc_html__( 'Back to price lists', 'businesscentralconnector' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * A link back to the list table.
	 *
	 * @return void
	 */
	private function render_back_link(): void {
		echo '<p><a href="' . esc_url( Menu::url() ) . '">&larr; ' . esc_html__( 'Back to price lists', 'businesscentralconnector' ) . '</a></p>';
	}

	/**
	 * Render the status controls and the PRC-R-020 banners.
	 *
	 * @param PriceList $price_list The list being edited.
	 * @param bool      $read_only  Whether editing is gated off.
	 * @return void
	 */
	private function render_status_bar( PriceList $price_list, bool $read_only ): void {
		$status = $price_list->status;

		echo '<div class="bccentralconnector-statusbar">';
		echo '<span class="bccentralconnector-statusbar__label">' . esc_html__( 'Status:', 'businesscentralconnector' ) . ' ';
		echo esc_html( PriceListsScreen::status_label( $status ) ) . '</span> ';

		if ( Status::ACTIVE === $status ) {
			$this->status_button( 'deactivate', __( 'Deactivate', 'businesscentralconnector' ), 'button' );
			if ( $read_only ) {
				$this->status_button( 'to-draft', __( 'Switch to draft to edit', 'businesscentralconnector' ), 'button-primary' );
			}
		} else {
			$this->status_button( 'activate', __( 'Activate', 'businesscentralconnector' ), 'button-primary' );
		}

		echo '</div>';

		if ( $read_only ) {
			echo '<div class="notice notice-warning inline"><p>';
			esc_html_e( 'This price list is active and read-only. Switch it to draft to edit — its rules stop applying to shoppers while it is in draft.', 'businesscentralconnector' );
			echo '</p></div>';
		}

		// The sticky "Verify & activate rules" bar (PRC-R-020, AC-009): shown
		// whenever an active list carries draft rules, so it survives navigation by
		// being re-derived from stored state rather than remembered client-side.
		if ( Status::ACTIVE === $status && $this->has_draft_rules( (int) $price_list->id ) ) {
			echo '<div class="notice notice-warning inline bccentralconnector-verify" data-bccentralconnector-verify><p>';
			esc_html_e( 'Some rules are in draft and are not applying to shoppers yet.', 'businesscentralconnector' );

			// The button activates those rules, which is a rule write — and the
			// edit gate refuses one on a read-only list, so offering it here would
			// be offering a button that can only fail. Reachable state: the draft
			// rules were made with in-place editing on, and the setting was turned
			// off afterwards. The read-only banner above carries the way back in.
			if ( ! $read_only ) {
				echo ' <button type="button" class="button button-primary" data-bccentralconnector-verify-run>';
				esc_html_e( 'Verify & activate rules', 'businesscentralconnector' );
				echo '</button>';
			}

			echo '</p></div>';
		}
	}

	/**
	 * A status-transition button (JS-dispatched).
	 *
	 * @param string $action Action slug.
	 * @param string $label  Visible label.
	 * @param string $css_class  Button class.
	 * @return void
	 */
	private function status_button( string $action, string $label, string $css_class ): void {
		printf(
			'<button type="button" class="%s" data-bccentralconnector-status="%s">%s</button> ',
			esc_attr( $css_class ),
			esc_attr( $action ),
			esc_html( $label )
		);
	}

	/**
	 * Whether the list's audience is frozen because it already holds rules.
	 *
	 * The screen half of PRC-R-028 (AC-054). The binding half is in
	 * {@see \Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\ListValidator::check_audience_freeze()},
	 * which both channels run — a disabled control is a courtesy, not a rule.
	 *
	 * @param PriceList|null $price_list The list, or null when adding.
	 * @return bool
	 */
	private function audience_frozen( ?PriceList $price_list ): bool {
		return null !== $price_list && null !== $price_list->id
			&& $this->rules->count_by_list( (int) $price_list->id ) > 0;
	}

	/**
	 * Render the list header form.
	 *
	 * @param PriceList|null $price_list The list, or null when adding.
	 * @param bool           $read_only  Whether editing is gated off.
	 * @return void
	 */
	private function render_header_form( ?PriceList $price_list, bool $read_only ): void {
		$disabled = $read_only ? ' disabled' : '';

		echo '<div class="postbox"><div class="postbox-header"><h2>';
		esc_html_e( 'List details', 'businesscentralconnector' );
		echo '</h2></div><div class="inside bccentralconnector-fields">';

		$this->text_field( 'name', __( 'Name', 'businesscentralconnector' ), null === $price_list ? '' : $price_list->name, $disabled );

		$this->audience_fields( $price_list, $this->audience_frozen( $price_list ) ? ' disabled' : $disabled );

		$this->select_field(
			'amount_type',
			__( 'Default amount type', 'businesscentralconnector' ),
			$this->amount_type_options(),
			null === $price_list ? AmountType::PRICE->value : $price_list->amount_type->value,
			$disabled
		);

		$this->date_field( 'date_start', __( 'Start date', 'businesscentralconnector' ), null === $price_list ? null : $price_list->date_start, $disabled );
		$this->date_field( 'date_end', __( 'End date', 'businesscentralconnector' ), null === $price_list ? null : $price_list->date_end, $disabled );

		// Titled "Default:" because the flag seeds new rules and nothing more —
		// the bare label reads as a master switch over the list's existing rules,
		// which it is not ({@see PriceRule::defaults_from()}).
		$this->checkbox_field( 'allow_line_discount', __( 'Default: allow line discounts', 'businesscentralconnector' ), null === $price_list ? true : $price_list->allow_line_discount, $disabled );

		echo '<p class="description">' . esc_html__( 'Default for rules added to this list from now on. Rules that already exist keep their own, editable on each rule.', 'businesscentralconnector' ) . '</p>';

		if ( ! $read_only ) {
			echo '<p class="submit"><button type="button" class="button button-primary" data-bccentralconnector-save-list>';
			echo null === $price_list ? esc_html__( 'Create list', 'businesscentralconnector' ) : esc_html__( 'Save list', 'businesscentralconnector' );
			echo '</button> <span class="bccentralconnector-feedback" data-bccentralconnector-list-feedback></span></p>';
		}

		echo '</div></div>';
	}

	/**
	 * Render the audience controls.
	 *
	 * One select per group registry rather than one shared "group code" box: the
	 * registries are independent namespaces, so the field has to say which one a
	 * code is read from (PRC-R-029, PRC-AC-018).
	 *
	 * @param PriceList|null $price_list The list, or null when adding.
	 * @param string         $disabled   Disabled attribute, if gated.
	 * @return void
	 */
	private function audience_fields( ?PriceList $price_list, string $disabled ): void {
		if ( '' !== $disabled && $this->audience_frozen( $price_list ) ) {
			echo '<p class="description">';
			esc_html_e( 'This list already has rules, so who it applies to is fixed. To price for a different audience, duplicate the list and retire this one.', 'businesscentralconnector' );
			echo '</p>';
		}

		$audience_type  = null === $price_list ? AudienceType::ALL_CUSTOMERS->value : $price_list->audience_type->value;
		$audience_value = null === $price_list ? '' : $price_list->audience_value;

		$this->select_field(
			'audience_type',
			__( 'Applies to', 'businesscentralconnector' ),
			array(
				AudienceType::ALL_CUSTOMERS->value       => __( 'Everyone', 'businesscentralconnector' ),
				AudienceType::PRICING_GROUP->value       => __( 'Pricing group', 'businesscentralconnector' ),
				AudienceType::LINE_DISCOUNT_GROUP->value => __( 'Line discount group', 'businesscentralconnector' ),
				AudienceType::CUSTOMER->value            => __( 'Customer', 'businesscentralconnector' ),
			),
			$audience_type,
			$disabled,
			'bccentralconnector-audience-type'
		);

		foreach ( GroupRegistry::cases() as $registry ) {
			$this->group_audience_field( $registry, $audience_type, $audience_value, $disabled );
		}

		echo '<p class="form-field bccentralconnector-audience-customer"' . ( AudienceType::CUSTOMER->value === $audience_type ? '' : ' style="display:none"' ) . '>';
		echo '<label for="bccentralconnector-audience_value_customer">' . esc_html__( 'Customer', 'businesscentralconnector' ) . '</label>';
		SearchField::render_select(
			'audience_value_customer',
			SearchField::CUSTOMERS,
			AudienceType::CUSTOMER->value === $audience_type ? (int) $audience_value : 0,
			$disabled
		);
		echo '</p>';
	}

	/**
	 * Render one registry's audience select.
	 *
	 * @param GroupRegistry $registry       Registry to offer.
	 * @param string        $audience_type  The list's stored audience type.
	 * @param string        $audience_value The list's stored audience value.
	 * @param string        $disabled       Disabled attribute, if gated.
	 * @return void
	 */
	private function group_audience_field( GroupRegistry $registry, string $audience_type, string $audience_value, string $disabled ): void {
		$own      = $registry->audience_type()->value;
		$selected = $own === $audience_type ? $audience_value : '';

		printf(
			'<p class="form-field bccentralconnector-audience-%s"%s>',
			esc_attr( str_replace( '_', '-', $own ) ),
			$own === $audience_type ? '' : ' style="display:none"'
		);

		echo '<label>' . esc_html(
			GroupRegistry::PRICING === $registry
				? __( 'Pricing group', 'businesscentralconnector' )
				: __( 'Line discount group', 'businesscentralconnector' )
		) . '</label>';

		printf( '<select name="audience_value_%s"%s>', esc_attr( $own ), esc_attr( $disabled ) );
		printf( '<option value="">%s</option>', esc_html__( '— Select a group —', 'businesscentralconnector' ) );

		foreach ( ( new CustomerGroupRepository( $registry ) )->find_all() as $group ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $group->code ),
				selected( $selected, $group->code, false ),
				esc_html( '' === $group->name ? $group->code : $group->code . ' — ' . $group->name )
			);
		}

		echo '</select></p>';
	}

	/**
	 * Render the rules grid and the add/edit rule form.
	 *
	 * @param PriceList $price_list The list being edited.
	 * @param bool      $read_only  Whether editing is gated off.
	 * @return void
	 */
	private function render_rules_section( PriceList $price_list, bool $read_only ): void {
		echo '<div class="postbox"><div class="postbox-header"><h2>';
		esc_html_e( 'Rules', 'businesscentralconnector' );
		echo '</h2></div><div class="inside">';

		GenerateRulesDialog::render_summary();

		$this->render_rules_table( $price_list, $read_only );

		if ( ! $read_only ) {
			$this->render_rule_form( $price_list );
			( new GenerateRulesDialog() )->render( $price_list );
		}

		echo '</div></div>';
	}

	/**
	 * Render the table of a list's existing rules.
	 *
	 * @param PriceList $price_list The list being edited.
	 * @param bool      $read_only  Whether editing is gated off.
	 * @return void
	 */
	private function render_rules_table( PriceList $price_list, bool $read_only ): void {
		$rules = $this->rules->find_all_by_list(
			(int) $price_list->id,
			array(),
			array(
				'orderby' => 'id',
				'order'   => 'asc',
			)
		);

		$this->prime_target_products( $rules );

		if ( ! $read_only ) {
			$this->render_bulk_actions( Status::ACTIVE === $price_list->status );
		}

		$columns = 7;

		echo '<table class="wp-list-table widefat striped bccentralconnector-rules" data-bccentralconnector-rules>';
		echo '<thead><tr>';

		if ( ! $read_only ) {
			++$columns;
			echo '<td class="manage-column check-column"><input type="checkbox" data-bccentralconnector-rules-all /></td>';
		}

		foreach ( array(
			__( 'Asset', 'businesscentralconnector' ),
			__( 'Type', 'businesscentralconnector' ),
			__( 'Price', 'businesscentralconnector' ),
			__( 'Discount %', 'businesscentralconnector' ),
			__( 'Min qty', 'businesscentralconnector' ),
			__( 'Line disc', 'businesscentralconnector' ),
			__( 'Status', 'businesscentralconnector' ),
		) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		if ( array() === $rules ) {
			echo '<tr class="bccentralconnector-rules__empty"><td colspan="' . esc_attr( (string) $columns ) . '">' . esc_html__( 'No rules yet.', 'businesscentralconnector' ) . '</td></tr>';
		}

		foreach ( $rules as $rule ) {
			$this->render_rule_row( $rule, $read_only );
		}

		if ( ! $read_only ) {
			$this->render_quick_edit_row( $columns );
		}

		echo '</tbody></table>';
	}

	/**
	 * Render the bulk-action control above the rules grid (PRC-R-033).
	 *
	 * Absent, never disabled, on a list the edit gate has closed — the caller
	 * skips it, which is what AC-064's second half asks for. The selection is
	 * applied by JS against the rules batch endpoint, so it degrades per rule
	 * and "Activate" runs the verify bar's duplicate check over the whole list
	 * while bringing only the selected rules out of draft.
	 *
	 * "Activate" is offered on an active list only, for the same reason the
	 * verify bar is: a rule is active only while its list is (PRC-R-001), so on
	 * a draft or inactive list the endpoint refuses it and the option would be
	 * one that can only fail. The list's own Activate button is the way in, and
	 * it cascades to every rule.
	 *
	 * @param bool $can_activate Whether the list is active, so its rules may be.
	 * @return void
	 */
	private function render_bulk_actions( bool $can_activate ): void {
		$actions = array( '' => __( 'Bulk actions', 'businesscentralconnector' ) );

		if ( $can_activate ) {
			$actions['activate'] = __( 'Activate', 'businesscentralconnector' );
		}

		$actions['draft']  = __( 'Set to draft', 'businesscentralconnector' );
		$actions['delete'] = __( 'Delete', 'businesscentralconnector' );

		echo '<div class="tablenav top bccentralconnector-rules-bulk"><div class="alignleft actions bulkactions">';
		echo '<label class="screen-reader-text" for="bccentralconnector-rules-bulk">' . esc_html__( 'Bulk actions', 'businesscentralconnector' ) . '</label>';
		echo '<select id="bccentralconnector-rules-bulk" data-bccentralconnector-rules-bulk>';

		foreach ( $actions as $value => $label ) {
			printf( '<option value="%s">%s</option>', esc_attr( $value ), esc_html( $label ) );
		}

		echo '</select> <button type="button" class="button" data-bccentralconnector-rules-apply>' . esc_html__( 'Apply', 'businesscentralconnector' ) . '</button>';
		echo '</div></div>';
	}

	/**
	 * Render the Quick Edit form, once, as a hidden row (PRC-R-033).
	 *
	 * One row rather than one per rule: it carries no rule of its own, JS moves
	 * it under whichever row is being edited and fills it from that row's stored
	 * payload. Scalar amounts only — type, target, dates, status and the allow
	 * flag drive form shape, identity or lifecycle, so they stay full-form edits.
	 *
	 * @param int $columns Number of columns the grid renders.
	 * @return void
	 */
	private function render_quick_edit_row( int $columns ): void {
		echo '<tr class="bccentralconnector-quick-edit" data-bccentralconnector-quick-edit hidden><td colspan="' . esc_attr( (string) $columns ) . '">';
		echo '<div class="bccentralconnector-fields">';

		$this->text_field( 'quick_unit_price', __( 'Unit price', 'businesscentralconnector' ), '', '', 'bccentralconnector-quick-unit-price' );
		$this->text_field( 'quick_line_discount_pct', __( 'Line discount (%)', 'businesscentralconnector' ), '', '', 'bccentralconnector-quick-discount' );
		$this->text_field( 'quick_min_quantity', __( 'Minimum quantity', 'businesscentralconnector' ), '0', '', 'bccentralconnector-quick-min-quantity', 'number' );

		echo '</div>';
		echo '<p class="submit"><button type="button" class="button button-primary" data-bccentralconnector-quick-save>' . esc_html__( 'Update', 'businesscentralconnector' ) . '</button> ';
		echo '<button type="button" class="button" data-bccentralconnector-quick-cancel>' . esc_html__( 'Cancel', 'businesscentralconnector' ) . '</button> ';
		echo '<span class="bccentralconnector-feedback" data-bccentralconnector-quick-feedback></span></p>';
		echo '</td></tr>';
	}

	/**
	 * Render one rule row.
	 *
	 * The rule's stored payload rides on the row, read by both the full editor
	 * and Quick Edit, so the two links that open the editor — the asset name and
	 * the Edit action — need no copy of their own.
	 *
	 * @param PriceRule $rule      Stored rule.
	 * @param bool      $read_only Whether editing is gated off.
	 * @return void
	 */
	private function render_rule_row( PriceRule $rule, bool $read_only ): void {
		printf(
			'<tr data-rule-id="%s" data-rule-status="%s"%s>',
			esc_attr( (string) $rule->id ),
			esc_attr( $rule->status->value ),
			$read_only ? '' : " data-rule='" . esc_attr( (string) wp_json_encode( $this->rule_payload( $rule ) ) ) . "'" // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped with esc_attr() on this line.
		);

		if ( ! $read_only ) {
			printf(
				'<th scope="row" class="check-column"><input type="checkbox" class="bccentralconnector-rule-select" value="%d" /></th>',
				(int) $rule->id
			);
		}

		$this->render_asset_cell( $rule, $read_only );
		echo '<td>' . esc_html( $this->amount_type_options()[ $rule->amount_type->value ] ) . '</td>';
		echo '<td>' . ( null === $rule->unit_price ? '&mdash;' : esc_html( self::amount( $rule->unit_price ) ) ) . '</td>';
		echo '<td>' . ( null === $rule->line_discount_pct ? '&mdash;' : esc_html( self::amount( $rule->line_discount_pct ) ) ) . '</td>';
		echo '<td>' . esc_html( (string) (int) $rule->min_quantity ) . '</td>';
		$this->render_flag_cell( $rule, $rule->allow_line_discount );
		echo '<td>' . esc_html( PriceListsScreen::status_label( $rule->status ) ) . '</td>';
		echo '</tr>';
	}

	/**
	 * Render a rule's asset cell: its name, and the actions that act on it.
	 *
	 * The name opens the edit form, and Edit, Quick Edit and Delete sit under it
	 * as hover links — the shape of the Price lists tab and of every WordPress
	 * list table, so an editor finds a rule's actions where they expect them.
	 * On a list the edit gate has closed the name is plain text and the actions
	 * are absent.
	 *
	 * The cell is deliberately not `column-primary`: this grid is not a
	 * WP_List_Table, and core's narrow-screen rule hides every cell after a
	 * primary column, expecting a toggle button and column labels this grid
	 * does not render.
	 *
	 * @param PriceRule $rule      Stored rule.
	 * @param bool      $read_only Whether editing is gated off.
	 * @return void
	 */
	private function render_asset_cell( PriceRule $rule, bool $read_only ): void {
		$label = $this->target_label( $rule );

		if ( $read_only ) {
			echo '<td><strong>' . esc_html( $label ) . '</strong></td>';

			return;
		}

		echo '<td>';
		printf(
			'<strong><a href="#" class="row-title bccentralconnector-rule-edit">%s</a></strong>',
			esc_html( $label )
		);
		echo '<div class="row-actions">';
		printf(
			'<span class="edit"><a href="#" class="bccentralconnector-rule-edit">%s</a> | </span>',
			esc_html__( 'Edit', 'businesscentralconnector' )
		);
		printf(
			'<span class="inline"><a href="#" class="bccentralconnector-rule-quick-edit">%s</a> | </span>',
			esc_html__( 'Quick Edit', 'businesscentralconnector' )
		);
		printf(
			'<span class="delete"><a href="#" class="bccentralconnector-rule-delete delete" data-rule-id="%d">%s</a></span>',
			(int) $rule->id,
			esc_html__( 'Delete', 'businesscentralconnector' )
		);
		echo '</div></td>';
	}

	/**
	 * Render the allow-discount cell of a rule row.
	 *
	 * The flag gates what may still apply on top of a price this rule sets, so a
	 * pure discount rule reports nothing — it sets no price for it to gate, and
	 * the API rejects the field on one ({@see RuleValidator}). Showing "Yes"
	 * there would advertise a permission the rule does not carry.
	 *
	 * @param PriceRule $rule    Stored rule.
	 * @param bool      $allowed The flag's stored value.
	 * @return void
	 */
	private function render_flag_cell( PriceRule $rule, bool $allowed ): void {
		if ( AmountType::DISCOUNT === $rule->amount_type ) {
			echo '<td>&mdash;</td>';

			return;
		}

		echo '<td>' . ( $allowed ? esc_html__( 'Yes', 'businesscentralconnector' ) : '&mdash;' ) . '</td>';
	}

	/**
	 * Render the type-driven add/edit rule form (PRC-UI-002).
	 *
	 * The list's own allow-line-discount flag travels as a data attribute: it is
	 * the default a *new* rule inherits ({@see PriceRule::defaults_from()}), and
	 * the form posts the flag on every write, so it has to open showing what the
	 * list would have given it. Without that the checkbox would silently override
	 * the inheritance it is meant to display.
	 *
	 * @param PriceList $price_list The list being edited.
	 * @return void
	 */
	private function render_rule_form( PriceList $price_list ): void {
		printf(
			'<div class="bccentralconnector-rule-form" data-bccentralconnector-rule-form data-default-line-disc="%s" hidden>',
			esc_attr( $price_list->allow_line_discount ? '1' : '0' )
		);
		echo '<h3 data-bccentralconnector-rule-form-title>' . esc_html__( 'Add rule', 'businesscentralconnector' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'This rule applies to whoever the list targets (set under List details).', 'businesscentralconnector' ) . '</p>';
		echo '<input type="hidden" name="rule_id" value="" />';

		$this->select_field(
			'target_type',
			__( 'Set price for', 'businesscentralconnector' ),
			$this->target_type_options(),
			TargetType::PRODUCT->value,
			'',
			'bccentralconnector-rule-target-type'
		);

		SearchField::render(
			'target_id',
			__( 'Product / variation', 'businesscentralconnector' ),
			SearchField::PRODUCTS_AND_VARIATIONS
		);
		$this->select_field( 'discount_class', __( 'Discount class', 'businesscentralconnector' ), $this->discount_class_options(), '', '', 'bccentralconnector-rule-discount-class' );

		$this->select_field(
			'amount_type',
			__( 'Type', 'businesscentralconnector' ),
			$this->amount_type_options(),
			AmountType::PRICE->value,
			'',
			'bccentralconnector-rule-amount-type'
		);

		$this->text_field( 'unit_price', __( 'Unit price', 'businesscentralconnector' ), '', '', 'bccentralconnector-rule-unit-price' );
		$this->text_field( 'line_discount_pct', __( 'Line discount (%)', 'businesscentralconnector' ), '', '', 'bccentralconnector-rule-discount' );
		$this->text_field( 'min_quantity', __( 'Minimum quantity', 'businesscentralconnector' ), '0', '', '', 'number' );

		// What may still apply on top of the price this rule sets (PRC-R-010).
		// Seeded from the list, overridable here, and hidden on a discount rule —
		// which sets no price for it to gate, and which the API rejects it on
		// ({@see RuleValidator}). The name is prefixed because the list header
		// carries the same field on the same page.
		$this->checkbox_field( 'rule_allow_line_discount', __( 'Allow line discounts', 'businesscentralconnector' ), $price_list->allow_line_discount, '' );

		echo '<p class="submit"><button type="button" class="button button-primary" data-bccentralconnector-save-rule>' . esc_html__( 'Save rule', 'businesscentralconnector' ) . '</button> ';
		echo '<button type="button" class="button" data-bccentralconnector-cancel-rule>' . esc_html__( 'Cancel', 'businesscentralconnector' ) . '</button> ';
		echo '<span class="bccentralconnector-feedback" data-bccentralconnector-rule-feedback></span></p>';
		echo '</div>';

		echo '<p><button type="button" class="button" data-bccentralconnector-add-rule>' . esc_html__( 'Add rule', 'businesscentralconnector' ) . '</button></p>';
	}

	/**
	 * Whether the list has any draft rules (drives the verify bar).
	 *
	 * @param int $list_id The list id.
	 * @return bool
	 */
	private function has_draft_rules( int $list_id ): bool {
		return $this->rules->count_by_list( $list_id, array( 'status' => Status::DRAFT->value ) ) > 0;
	}

	/**
	 * Warm the post cache for every product the grid is about to name.
	 *
	 * The grid is not paged, so both the target label and the edit payload would
	 * otherwise run one `wc_get_product()` query per row. One priming query up
	 * front leaves every later lookup a cache hit.
	 *
	 * @param PriceRule[] $rules Rules about to be rendered.
	 * @return void
	 */
	private function prime_target_products( array $rules ): void {
		$ids = array();

		foreach ( $rules as $rule ) {
			if ( ! $rule->target_type->is_discount_only() && $rule->target_id > 0 ) {
				$ids[] = (int) $rule->target_id;
			}
		}

		if ( array() !== $ids ) {
			_prime_post_caches( array_unique( $ids ) );
		}
	}

	/**
	 * A short label for a rule's target.
	 *
	 * @param PriceRule $rule Stored rule.
	 * @return string
	 */
	private function target_label( PriceRule $rule ): string {
		if ( TargetType::DISCOUNT_CLASS === $rule->target_type ) {
			/* translators: %s: discount-class code. */
			return sprintf( __( 'Class: %s', 'businesscentralconnector' ), $rule->discount_class );
		}

		if ( TargetType::ALL_PRODUCTS === $rule->target_type ) {
			return __( 'All products', 'businesscentralconnector' );
		}

		$kind    = $this->target_type_options()[ $rule->target_type->value ];
		$product = wc_get_product( (int) $rule->target_id );

		if ( ! $product instanceof \WC_Product ) {
			/* translators: 1: target kind (product/variation), 2: target id. */
			return sprintf( __( '%1$s #%2$d', 'businesscentralconnector' ), $kind, $rule->target_id );
		}

		/* translators: 1: target kind (product/variation), 2: target id, 3: product name. */
		return sprintf( __( '%1$s #%2$d — %3$s', 'businesscentralconnector' ), $kind, $rule->target_id, $product->get_name() );
	}

	/**
	 * The editable field values of a rule, for the JS edit form.
	 *
	 * @param PriceRule $rule Stored rule.
	 * @return array<string, mixed>
	 */
	private function rule_payload( PriceRule $rule ): array {
		return array(
			'id'                  => $rule->id,
			'target_type'         => $rule->target_type->value,
			'target_id'           => $rule->target_id,
			// The search field renders only the options its markup carries, so
			// an edit has to hand JS the label for the id it is re-selecting.
			'target_label'        => SearchField::product_label( (int) $rule->target_id ),
			'discount_class'      => $rule->discount_class,
			'amount_type'         => $rule->amount_type->value,
			'unit_price'          => null === $rule->unit_price ? null : self::amount( $rule->unit_price ),
			'line_discount_pct'   => null === $rule->line_discount_pct ? null : self::amount( $rule->line_discount_pct ),
			'min_quantity'        => (int) $rule->min_quantity,
			'allow_line_discount' => $rule->allow_line_discount,
		);
	}

	/**
	 * Format a stored DECIMAL(19,4) amount for display and editing.
	 *
	 * Storage keeps four decimals; the admin only ever needs two.
	 *
	 * @param string $value Stored amount.
	 * @return string
	 */
	private static function amount( string $value ): string {
		return number_format( (float) $value, 2, '.', '' );
	}

	/**
	 * The target-type option set, and the labels the rules table reads back.
	 *
	 * @return array<string, string>
	 */
	private function target_type_options(): array {
		return array(
			TargetType::PRODUCT->value        => __( 'Product', 'businesscentralconnector' ),
			TargetType::VARIATION->value      => __( 'Variation', 'businesscentralconnector' ),
			TargetType::DISCOUNT_CLASS->value => __( 'Discount class', 'businesscentralconnector' ),
			TargetType::ALL_PRODUCTS->value   => __( 'All products', 'businesscentralconnector' ),
		);
	}

	/**
	 * The amount-type option set.
	 *
	 * @return array<string, string>
	 */
	private function amount_type_options(): array {
		return array(
			AmountType::PRICE->value    => __( 'Price', 'businesscentralconnector' ),
			AmountType::DISCOUNT->value => __( 'Discount', 'businesscentralconnector' ),
			AmountType::BOTH->value     => __( 'Price and discount', 'businesscentralconnector' ),
		);
	}

	/**
	 * The discount classes a class rule may target, as `code => "CODE — name"`.
	 *
	 * Built at render time (not injected) to match how this screen defers every
	 * repository until a request actually reaches it. The list is empty until the
	 * store adds a class on the Discount classes tab, in which case only the
	 * placeholder shows and RuleValidator refuses a class rule with no code.
	 *
	 * @return array<string, string>
	 */
	private function discount_class_options(): array {
		$options = array( '' => __( '— Select a class —', 'businesscentralconnector' ) );

		foreach ( ( new DiscountClassRepository() )->find_all() as $class ) {
			$options[ $class->code ] = '' === $class->name
				? $class->code
				: $class->code . ' — ' . $class->name;
		}

		return $options;
	}

	/**
	 * Render a labelled text/number input.
	 *
	 * @param string $name     Field name.
	 * @param string $label    Visible label.
	 * @param string $value    Current value.
	 * @param string $disabled Disabled attribute, if gated.
	 * @param string $css_class    Extra CSS class on the wrapper.
	 * @param string $type     Input type.
	 * @return void
	 */
	private function text_field( string $name, string $label, string $value, string $disabled = '', string $css_class = '', string $type = 'text' ): void {
		printf(
			'<p class="form-field %1$s"><label for="bccentralconnector-%2$s">%3$s</label><input type="%4$s" id="bccentralconnector-%2$s" name="%2$s" value="%5$s"%6$s /></p>',
			esc_attr( trim( $css_class . ' ' . $name ) ),
			esc_attr( $name ),
			esc_html( $label ),
			esc_attr( $type ),
			esc_attr( $value ),
			esc_attr( $disabled )
		);
	}

	/**
	 * Render a labelled date input.
	 *
	 * @param string      $name     Field name.
	 * @param string      $label    Visible label.
	 * @param string|null $value    Current value (Y-m-d) or null.
	 * @param string      $disabled Disabled attribute, if gated.
	 * @return void
	 */
	private function date_field( string $name, string $label, ?string $value, string $disabled ): void {
		$this->text_field( $name, $label, null === $value ? '' : substr( $value, 0, 10 ), $disabled, '', 'date' );
	}

	/**
	 * Render a labelled select.
	 *
	 * @param string                $name     Field name.
	 * @param string                $label    Visible label.
	 * @param array<string, string> $options  Value → label options.
	 * @param string                $selected Selected value.
	 * @param string                $disabled Disabled attribute, if gated.
	 * @param string                $css_class    Extra CSS class on the wrapper.
	 * @return void
	 */
	private function select_field( string $name, string $label, array $options, string $selected, string $disabled = '', string $css_class = '' ): void {
		printf(
			'<p class="form-field %1$s"><label for="bccentralconnector-%2$s">%3$s</label><select id="bccentralconnector-%2$s" name="%2$s"%4$s>',
			esc_attr( trim( $css_class . ' ' . $name ) ),
			esc_attr( $name ),
			esc_html( $label ),
			esc_attr( $disabled )
		);

		foreach ( $options as $value => $option_label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $value ),
				selected( $selected, $value, false ),
				esc_html( $option_label )
			);
		}

		echo '</select></p>';
	}

	/**
	 * Render a labelled checkbox.
	 *
	 * @param string $name     Field name.
	 * @param string $label    Visible label.
	 * @param bool   $checked  Whether it is on.
	 * @param string $disabled Disabled attribute, if gated.
	 * @return void
	 */
	private function checkbox_field( string $name, string $label, bool $checked, string $disabled ): void {
		printf(
			'<p class="form-field %s"><label><input type="checkbox" name="%1$s" value="1"%s%s /> %s</label></p>',
			esc_attr( $name ),
			checked( $checked, true, false ),
			esc_attr( $disabled ),
			esc_html( $label )
		);
	}
}
