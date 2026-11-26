<?php
/**
 * Customer group registry admin screen.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Admin;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\CustomerGroup;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\CustomerGroupRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceListRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The Pricing groups and Line discount groups tabs (PRC-UI-007).
 *
 * Two identical two-column add-and-list registries, one per table (spec §6.4.6)
 * — one class rendering both, because the tabs differ only in which registry
 * they read and which audience targets it. Copying the screen would be the
 * copy-paste that lets the two drift apart in wording or in what gates a delete.
 *
 * The used-by-lists count is what gates deletion (PRC-R-029): a group a price
 * list targets cannot be deleted, while a group held only as customer
 * memberships can — those customers simply stop matching its rules, and the
 * dangling meta is harmless (PRC-AC-053). Memberships are deliberately not
 * counted here: counting them would suggest they block, and they do not.
 *
 * Reads come straight from the repositories (plan D-9); every write it offers
 * runs against the module's REST API in JS.
 */
final class CustomerGroupsScreen {

	/**
	 * Group storage, already bound to one registry.
	 *
	 * @var CustomerGroupRepository
	 */
	private CustomerGroupRepository $groups;

	/**
	 * Price list storage, for the used-by-lists count.
	 *
	 * @var PriceListRepository
	 */
	private PriceListRepository $lists;

	/**
	 * The registry this screen renders.
	 *
	 * @var GroupRegistry
	 */
	private GroupRegistry $registry;

	/**
	 * Constructor.
	 *
	 * @param CustomerGroupRepository $groups Group storage, bound to one registry.
	 * @param PriceListRepository     $lists  Price list storage.
	 */
	public function __construct( CustomerGroupRepository $groups, PriceListRepository $lists ) {
		$this->groups   = $groups;
		$this->lists    = $lists;
		$this->registry = $groups->registry();
	}

	/**
	 * Render the registry.
	 *
	 * @return void
	 */
	public function render(): void {
		$groups = $this->groups->find_all( array(), array( 'orderby' => 'code' ) );

		printf( '<div class="bccentralconnector-col-container" data-bccentralconnector-groups data-registry="%s">', esc_attr( $this->registry->value ) );
		$this->render_form();
		$this->render_list( $groups );
		echo '</div>';
	}

	/**
	 * Render the add / edit form.
	 *
	 * @return void
	 */
	private function render_form(): void {
		echo '<div class="bccentralconnector-col-left"><div class="form-wrap">';
		echo '<h2>' . esc_html( $this->add_heading() ) . '</h2>';
		echo '<div class="bccentralconnector-feedback" data-bccentralconnector-group-feedback></div>';

		echo '<div class="form-field">';
		echo '<label for="bccentralconnector-group-code">' . esc_html__( 'Code', 'businesscentralconnector' ) . ' <span class="description">(' . esc_html__( 'required', 'businesscentralconnector' ) . ')</span></label>';
		echo '<input type="text" id="bccentralconnector-group-code" name="code" maxlength="20" />';
		echo '<p class="description">' . esc_html( $this->code_help() ) . '</p>';
		echo '</div>';

		echo '<div class="form-field">';
		echo '<label for="bccentralconnector-group-name">' . esc_html__( 'Name', 'businesscentralconnector' ) . '</label>';
		echo '<input type="text" id="bccentralconnector-group-name" name="name" maxlength="255" />';
		echo '</div>';

		echo '<p class="submit"><button type="button" class="button button-primary" data-bccentralconnector-group-save>' . esc_html( $this->add_heading() ) . '</button> ';
		echo '<button type="button" class="button" data-bccentralconnector-group-cancel style="display:none;">' . esc_html__( 'Cancel', 'businesscentralconnector' ) . '</button></p>';

		echo '</div></div>';
	}

	/**
	 * Render the registry table.
	 *
	 * @param CustomerGroup[] $groups Registry rows.
	 * @return void
	 */
	private function render_list( array $groups ): void {
		echo '<div class="bccentralconnector-col-right"><table class="wp-list-table widefat fixed striped">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Code', 'businesscentralconnector' ) . '</th>';
		echo '<th>' . esc_html__( 'Name', 'businesscentralconnector' ) . '</th>';
		echo '<th class="num">' . esc_html__( 'Used by lists', 'businesscentralconnector' ) . '</th>';
		echo '<th>' . esc_html__( 'Updated via', 'businesscentralconnector' ) . '</th>';
		echo '<th>' . esc_html__( 'Last updated', 'businesscentralconnector' ) . '</th>';
		echo '</tr></thead><tbody>';

		if ( array() === $groups ) {
			echo '<tr class="no-items"><td class="colspanchange" colspan="5">' . esc_html( $this->empty_state() ) . '</td></tr>';
		}

		foreach ( $groups as $group ) {
			$this->render_row( $group );
		}

		echo '</tbody></table></div>';
	}

	/**
	 * Render one registry row.
	 *
	 * @param CustomerGroup $group Registry row.
	 * @return void
	 */
	private function render_row( CustomerGroup $group ): void {
		$lists = $this->lists->count(
			array(
				'audience_type'  => $this->registry->audience_type()->value,
				'audience_value' => $group->code,
			)
		);

		echo '<tr>';

		echo '<td class="column-primary"><strong>' . esc_html( $group->code ) . '</strong>';
		echo '<div class="row-actions">';
		printf(
			'<span class="edit"><a href="#" class="bccentralconnector-group-edit" data-code="%s" data-name="%s">%s</a> | </span>',
			esc_attr( $group->code ),
			esc_attr( $group->name ),
			esc_html__( 'Edit', 'businesscentralconnector' )
		);
		printf(
			'<span class="delete"><a href="#" class="bccentralconnector-group-delete" data-id="%d">%s</a></span>',
			(int) $group->id,
			esc_html__( 'Delete', 'businesscentralconnector' )
		);
		echo '</div></td>';

		echo '<td>' . esc_html( $group->name ) . '</td>';
		echo '<td class="num">' . (int) $lists . '</td>';

		printf(
			'<td><span class="bccentralconnector-pill bccentralconnector-pill--neutral">%s</span></td>',
			esc_html( $group->updated_via->label() )
		);

		echo '<td>' . esc_html( $this->modified_label( $group->date_modified ) ) . '</td>';

		echo '</tr>';
	}

	/**
	 * The add-form heading and button label for this registry.
	 *
	 * @return string
	 */
	private function add_heading(): string {
		return GroupRegistry::PRICING === $this->registry
			? __( 'Add pricing group', 'businesscentralconnector' )
			: __( 'Add line discount group', 'businesscentralconnector' );
	}

	/**
	 * The code field's help text, which is where the registries differ.
	 *
	 * @return string
	 */
	private function code_help(): string {
		return GroupRegistry::PRICING === $this->registry
			? __( 'Up to 20 characters; any character except tabs and line breaks. Stored in capitals, so two codes that differ only in case are the same group, but accented letters count as different. Cannot be changed once added. A price list sourced to a pricing group sets prices. A line discount group of the same name is a different group.', 'businesscentralconnector' )
			: __( 'Up to 20 characters; any character except tabs and line breaks. Stored in capitals, so two codes that differ only in case are the same group, but accented letters count as different. Cannot be changed once added. A price list sourced to a line discount group sets discounts. A pricing group of the same name is a different group.', 'businesscentralconnector' );
	}

	/**
	 * First-run guidance, explaining the registry in one sentence (§6.4.7).
	 *
	 * @return string
	 */
	private function empty_state(): string {
		return GroupRegistry::PRICING === $this->registry
			? __( 'No pricing groups yet. A pricing group is a customer segment you set prices for — assign customers to it on their profile, then source a price list at it.', 'businesscentralconnector' )
			: __( 'No line discount groups yet. A line discount group is a customer segment you set discount percentages for — assign customers to it on their profile, then source a price list at it.', 'businesscentralconnector' );
	}

	/**
	 * The last-updated date, formatted, or an em dash.
	 *
	 * @param string|null $date_modified Stored GMT timestamp.
	 * @return string
	 */
	private function modified_label( ?string $date_modified ): string {
		if ( null === $date_modified ) {
			return '—';
		}

		$timestamp = strtotime( $date_modified );

		return false === $timestamp ? '—' : wp_date( (string) get_option( 'date_format' ), $timestamp );
	}
}
