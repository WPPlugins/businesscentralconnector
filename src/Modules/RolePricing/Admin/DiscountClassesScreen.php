<?php
/**
 * Discount classes registry admin screen.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Admin;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Classes\ClassAssignment;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\DiscountClass;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\DiscountClassRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceRuleRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The Discount classes tab (PRC-UI-005).
 *
 * A two-column add-and-list registry in the Attributes-screen shape: the add
 * form on the left, the registry on the right with a products count and a
 * used-by-rules count that gates deletion (PRC-R-023). It reads straight from
 * the repositories — a read has no validation or cache side effects, so routing
 * it through HTTP buys nothing (plan D-9). Every write it offers runs against
 * the module's REST API in JS, where channel stamping and validation live in one place.
 */
final class DiscountClassesScreen {

	/**
	 * Discount-class storage.
	 *
	 * @var DiscountClassRepository
	 */
	private DiscountClassRepository $classes;

	/**
	 * Price rule storage, for the used-by-rules count.
	 *
	 * @var PriceRuleRepository
	 */
	private PriceRuleRepository $rules;

	/**
	 * Constructor.
	 *
	 * @param DiscountClassRepository $classes Discount-class storage.
	 * @param PriceRuleRepository     $rules   Price rule storage.
	 */
	public function __construct( DiscountClassRepository $classes, PriceRuleRepository $rules ) {
		$this->classes = $classes;
		$this->rules   = $rules;
	}

	/**
	 * Render the registry.
	 *
	 * @return void
	 */
	public function render(): void {
		$classes = $this->classes->find_all( array(), array( 'orderby' => 'code' ) );

		echo '<div class="bccentralconnector-col-container" data-bccentralconnector-classes>';
		$this->render_form();
		$this->render_list( $classes );
		echo '</div>';
	}

	/**
	 * Render the add / edit form.
	 *
	 * @return void
	 */
	private function render_form(): void {
		echo '<div class="bccentralconnector-col-left"><div class="form-wrap">';
		echo '<h2>' . esc_html__( 'Add discount class', 'businesscentralconnector' ) . '</h2>';
		echo '<div class="bccentralconnector-feedback" data-bccentralconnector-class-feedback></div>';

		echo '<div class="form-field">';
		echo '<label for="bccentralconnector-class-code">' . esc_html__( 'Code', 'businesscentralconnector' ) . ' <span class="description">(' . esc_html__( 'required', 'businesscentralconnector' ) . ')</span></label>';
		echo '<input type="text" id="bccentralconnector-class-code" name="code" maxlength="20" />';
		echo '<p class="description">' . esc_html__( 'Up to 20 characters; any character except tabs and line breaks. Stored in capitals, so two codes that differ only in case are the same class, but accented letters count as different. Cannot be changed once added. Classes carry discounts only.', 'businesscentralconnector' ) . '</p>';
		echo '</div>';

		echo '<div class="form-field">';
		echo '<label for="bccentralconnector-class-name">' . esc_html__( 'Name', 'businesscentralconnector' ) . '</label>';
		echo '<input type="text" id="bccentralconnector-class-name" name="name" maxlength="255" />';
		echo '</div>';

		echo '<p class="submit"><button type="button" class="button button-primary" data-bccentralconnector-class-save>' . esc_html__( 'Add discount class', 'businesscentralconnector' ) . '</button> ';
		echo '<button type="button" class="button" data-bccentralconnector-class-cancel style="display:none;">' . esc_html__( 'Cancel', 'businesscentralconnector' ) . '</button></p>';

		echo '</div></div>';
	}

	/**
	 * Render the registry table.
	 *
	 * @param DiscountClass[] $classes Registry rows.
	 * @return void
	 */
	private function render_list( array $classes ): void {
		echo '<div class="bccentralconnector-col-right"><table class="wp-list-table widefat fixed striped">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Code', 'businesscentralconnector' ) . '</th>';
		echo '<th>' . esc_html__( 'Name', 'businesscentralconnector' ) . '</th>';
		echo '<th class="num">' . esc_html__( 'Products', 'businesscentralconnector' ) . '</th>';
		echo '<th class="num">' . esc_html__( 'Used by rules', 'businesscentralconnector' ) . '</th>';
		echo '<th>' . esc_html__( 'Updated via', 'businesscentralconnector' ) . '</th>';
		echo '<th>' . esc_html__( 'Last updated', 'businesscentralconnector' ) . '</th>';
		echo '</tr></thead><tbody>';

		if ( array() === $classes ) {
			echo '<tr class="no-items"><td class="colspanchange" colspan="6">' . esc_html__( 'No discount classes yet. A class groups products so one rule can discount all of them — like a tax class, but for B2B pricing.', 'businesscentralconnector' ) . '</td></tr>';
		}

		foreach ( $classes as $discount_class ) {
			$this->render_row( $discount_class );
		}

		echo '</tbody></table></div>';
	}

	/**
	 * Render one registry row.
	 *
	 * @param DiscountClass $discount_class Registry row.
	 * @return void
	 */
	private function render_row( DiscountClass $discount_class ): void {
		// Note: two count queries per row. The registry is small (a store keeps a
		// handful of codes), so this stays well inside a page load; batch into
		// grouped counts if a store ever grows hundreds of classes.
		$products = ClassAssignment::count_products( $discount_class->code );
		$rules    = $this->rules->count_by_discount_class( $discount_class->code );

		echo '<tr>';

		echo '<td class="column-primary"><strong>' . esc_html( $discount_class->code ) . '</strong>';
		echo '<div class="row-actions">';
		printf(
			'<span class="edit"><a href="#" class="bccentralconnector-class-edit" data-code="%s" data-name="%s">%s</a> | </span>',
			esc_attr( $discount_class->code ),
			esc_attr( $discount_class->name ),
			esc_html__( 'Edit', 'businesscentralconnector' )
		);
		printf(
			'<span class="delete"><a href="#" class="bccentralconnector-class-delete" data-id="%d">%s</a></span>',
			(int) $discount_class->id,
			esc_html__( 'Delete', 'businesscentralconnector' )
		);
		echo '</div></td>';

		echo '<td>' . esc_html( $discount_class->name ) . '</td>';

		echo '<td class="num">';
		if ( $products > 0 ) {
			printf(
				'<a href="%s">%d</a>',
				// Encoded by hand: add_query_arg() leaves values raw, and a code may
				// hold `&`, `#` or spaces (PRC-R-040).
				esc_url( add_query_arg( array( 'bccentralconnector_discount_class' => rawurlencode( $discount_class->code ) ), admin_url( 'edit.php?post_type=product' ) ) ),
				(int) $products
			);
		} else {
			echo '0';
		}
		echo '</td>';

		echo '<td class="num">' . (int) $rules . '</td>';

		printf(
			'<td><span class="bccentralconnector-pill bccentralconnector-pill--neutral">%s</span></td>',
			esc_html( $discount_class->updated_via->label() )
		);

		echo '<td>' . esc_html( $this->modified_label( $discount_class->date_modified ) ) . '</td>';

		echo '</tr>';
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
