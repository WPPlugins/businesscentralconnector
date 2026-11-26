<?php
/**
 * Price preview screen.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Admin;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\CustomerGroupRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The Price preview tab (PRC-UI-004) — the diagnostic that verifies the engine.
 *
 * The form renders server-side; the answer comes from `GET /resolve`, the same
 * read every other client of the engine uses, so the screen cannot show a result
 * the API would not (spec §5.4). Nothing here writes: preview is a read.
 */
final class PricePreviewScreen {

	/**
	 * Render the preview form and the (JS-filled) result area.
	 *
	 * @return void
	 */
	public function render(): void {
		echo '<div class="bccentralconnector-preview" data-bccentralconnector-preview>';
		echo '<div class="postbox"><div class="postbox-header"><h2>';
		esc_html_e( 'Preview a resolved price', 'businesscentralconnector' );
		echo '</h2></div><div class="inside bccentralconnector-fields">';

		$this->preview_as_fields();

		// The parent is searched on its own, so a variation cannot be picked where
		// GET /resolve requires the product it belongs to. The variation field
		// finds both, and the endpoint rejects one that is not this product's.
		SearchField::render( 'product_id', __( 'Product', 'businesscentralconnector' ), SearchField::PRODUCTS, self::prefilled( 'product_id' ) );
		SearchField::render( 'variation_id', __( 'Variation (optional)', 'businesscentralconnector' ), SearchField::PRODUCTS_AND_VARIATIONS, self::prefilled( 'variation_id' ) );
		$this->number_field( 'quantity', __( 'Quantity', 'businesscentralconnector' ), '1' );

		printf(
			'<p class="form-field date"><label for="bccentralconnector-date">%s</label><input type="date" id="bccentralconnector-date" name="date" value="%s" /></p>',
			esc_html__( 'Date', 'businesscentralconnector' ),
			esc_attr( wp_date( 'Y-m-d' ) )
		);

		printf(
			'<p class="form-field"><label><input type="checkbox" name="candidate_status" value="all" /> %s</label><span class="description"> %s</span></p>',
			esc_html__( 'Include drafts', 'businesscentralconnector' ),
			esc_html__( 'Include rules from draft and inactive lists', 'businesscentralconnector' )
		);

		echo '<p class="submit"><button type="button" class="button button-primary" data-bccentralconnector-preview-run>';
		esc_html_e( 'Preview', 'businesscentralconnector' );
		echo '</button> <span class="bccentralconnector-feedback" data-bccentralconnector-preview-feedback></span></p>';

		echo '</div></div>';
		echo '<div data-bccentralconnector-preview-result></div>';
		echo '</div>';
	}

	/**
	 * The "Preview as" controls: guest, a named customer, or a bare group.
	 *
	 * "Group" opens both registry selects at once, because a real shopper holds
	 * one membership in each and the two resolve independently — previewing only
	 * one of them would answer a question no customer ever asks (PRC-AC-018).
	 *
	 * @return void
	 */
	private function preview_as_fields(): void {
		printf(
			'<p class="form-field bccentralconnector-preview-as"><label for="bccentralconnector-preview-as">%s</label><select id="bccentralconnector-preview-as" name="preview_as"><option value="guest">%s</option><option value="customer">%s</option><option value="group">%s</option></select></p>',
			esc_html__( 'Preview as', 'businesscentralconnector' ),
			esc_html__( 'Guest', 'businesscentralconnector' ),
			esc_html__( 'Customer', 'businesscentralconnector' ),
			esc_html__( 'Group', 'businesscentralconnector' )
		);

		printf(
			'<p class="form-field bccentralconnector-preview-customer" style="display:none"><label for="bccentralconnector-customer_id">%s</label>',
			esc_html__( 'Customer', 'businesscentralconnector' )
		);

		SearchField::render_select( 'customer_id', SearchField::CUSTOMERS );

		echo '</p>';

		foreach ( GroupRegistry::cases() as $registry ) {
			$this->group_field( $registry );
		}
	}

	/**
	 * One registry's "preview as group" select.
	 *
	 * @param GroupRegistry $registry Registry to offer.
	 * @return void
	 */
	private function group_field( GroupRegistry $registry ): void {
		$field = GroupRegistry::PRICING === $registry ? 'pricing_group' : 'line_discount_group';
		$label = GroupRegistry::PRICING === $registry
			? __( 'Pricing group', 'businesscentralconnector' )
			: __( 'Line discount group', 'businesscentralconnector' );

		printf(
			'<p class="form-field bccentralconnector-preview-group" style="display:none"><label for="bccentralconnector-%1$s">%2$s</label><select id="bccentralconnector-%1$s" name="%1$s">',
			esc_attr( $field ),
			esc_html( $label )
		);

		printf( '<option value="">%s</option>', esc_html__( '— None —', 'businesscentralconnector' ) );

		foreach ( ( new CustomerGroupRepository( $registry ) )->find_all() as $group ) {
			printf(
				'<option value="%s">%s</option>',
				esc_attr( $group->code ),
				esc_html( '' === $group->name ? $group->code : $group->code . ' — ' . $group->name )
			);
		}

		echo '</select></p>';
	}

	/**
	 * An id carried in from elsewhere, for a form that opens ready to run.
	 *
	 * The product editor's B2B Pricing panel links here with the product it is
	 * showing (PRC-R-037), which is the only reason this exists — the tab is
	 * otherwise reached empty. Zero and anything unparseable read as 0, so a
	 * hand-edited query string leaves an empty search box rather than a bad one.
	 *
	 * @param string $name Query argument to read.
	 * @return int Product id, or 0 when none was carried in.
	 */
	private static function prefilled( string $name ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only form prefill, no state change.
		return isset( $_GET[ $name ] ) ? absint( wp_unslash( $_GET[ $name ] ) ) : 0;
	}

	/**
	 * Render a labelled number input.
	 *
	 * @param string $name  Field name.
	 * @param string $label Visible label.
	 * @param string $value Current value.
	 * @return void
	 */
	private function number_field( string $name, string $label, string $value ): void {
		printf(
			'<p class="form-field %1$s"><label for="bccentralconnector-%1$s">%2$s</label><input type="number" min="0" id="bccentralconnector-%1$s" name="%1$s" value="%3$s" /></p>',
			esc_attr( $name ),
			esc_html( $label ),
			esc_attr( $value )
		);
	}
}
