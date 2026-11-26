<?php
/**
 * WooCommerce search fields.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The select2 fields these screens use to name a product or a customer.
 *
 * Rules, audiences and previews all address their subject by id, and nobody
 * knows an id by heart. WooCommerce already solves this with the fields its own
 * Linked Products box and order editor use: they load nothing until the author
 * types, then search server-side through `wc-enhanced-select`'s admin-ajax
 * actions, capped at a page of results. Reusing them keeps the search behaving
 * exactly as it does everywhere else in wp-admin, and costs no query on page
 * load.
 *
 * The screens that render these must enqueue `wc-enhanced-select` and
 * `woocommerce_admin_styles` ({@see Menu::enqueue_assets()}).
 */
final class SearchField {

	/**
	 * Search action that finds products only, never variations.
	 */
	public const PRODUCTS = 'woocommerce_json_search_products';

	/**
	 * Search action that finds products and their variations.
	 */
	public const PRODUCTS_AND_VARIATIONS = 'woocommerce_json_search_products_and_variations';

	/**
	 * Search action that finds customers by username, name or email.
	 *
	 * Ours, not WooCommerce's, so results are labelled by username
	 * ({@see CustomerSearch}).
	 */
	public const CUSTOMERS = CustomerSearch::ACTION;

	/**
	 * Render a labelled single-choice search field.
	 *
	 * @param string $name     Field name.
	 * @param string $label    Visible label.
	 * @param string $action   One of this class's search-action constants.
	 * @param int    $selected Id already chosen, or 0.
	 * @return void
	 */
	public static function render( string $name, string $label, string $action, int $selected = 0 ): void {
		printf(
			'<p class="form-field %1$s"><label for="bccentralconnector-%1$s">%2$s</label>',
			esc_attr( $name ),
			esc_html( $label )
		);

		self::render_select( $name, $action, $selected );

		echo '</p>';
	}

	/**
	 * Render the bare select, for a caller that draws its own wrapper and label.
	 *
	 * A select2 field renders whatever options the markup already carries, so an
	 * id that is already chosen has to arrive as a selected option — otherwise
	 * editing a stored row would open the form showing an empty search box.
	 *
	 * @param string $name     Field name.
	 * @param string $action   One of this class's search-action constants.
	 * @param int    $selected Id already chosen, or 0.
	 * @param string $disabled Disabled attribute, if gated.
	 * @return void
	 */
	public static function render_select( string $name, string $action, int $selected = 0, string $disabled = '' ): void {
		printf(
			'<select class="%1$s" id="bccentralconnector-%2$s" name="%2$s" style="width:100%%"'
			. ' data-placeholder="%3$s" data-allow_clear="true" data-action="%4$s"%5$s>',
			esc_attr( self::widget_class( $action ) ),
			esc_attr( $name ),
			esc_attr( self::placeholder( $action ) ),
			esc_attr( $action ),
			esc_attr( $disabled )
		);

		if ( $selected > 0 ) {
			printf(
				'<option value="%s" selected="selected">%s</option>',
				esc_attr( (string) $selected ),
				esc_html( self::label_for( $action, $selected ) )
			);
		}

		echo '</select>';
	}

	/**
	 * Render a labelled multiple-choice product search field.
	 *
	 * @param string $name  Field name, posted as an array.
	 * @param string $label Visible label.
	 * @return void
	 */
	public static function render_multiple( string $name, string $label ): void {
		printf(
			'<p class="form-field %1$s"><label for="bccentralconnector-%1$s">%2$s</label>'
			. '<select class="wc-product-search" multiple="multiple" id="bccentralconnector-%1$s" name="%1$s[]" style="width:100%%"'
			. ' data-placeholder="%3$s" data-action="%4$s"></select></p>',
			esc_attr( $name ),
			esc_html( $label ),
			esc_attr( self::placeholder( self::PRODUCTS_AND_VARIATIONS ) ),
			esc_attr( self::PRODUCTS_AND_VARIATIONS )
		);
	}

	/**
	 * How WooCommerce's own search would label a product.
	 *
	 * Matched to `WC_AJAX::json_search_products()` so a pre-selected option and a
	 * freshly searched one read identically. Returns the bare id when the product
	 * is gone — a rule outlives the product it names, and the id is still the
	 * only honest thing left to show.
	 *
	 * @param int $product_id Product or variation id.
	 * @return string
	 */
	public static function product_label( int $product_id ): string {
		$product = $product_id > 0 ? wc_get_product( $product_id ) : null;

		if ( ! $product instanceof \WC_Product ) {
			return '#' . $product_id;
		}

		return wp_strip_all_tags( $product->get_formatted_name() );
	}

	/**
	 * How {@see CustomerSearch} labels a customer.
	 *
	 * The username, not the display name WooCommerce's own search shows: it is
	 * what identifies the account across wp-admin, and two customers may share a
	 * first and last name. Falls back to the bare id for the same reason
	 * {@see self::product_label()} does.
	 *
	 * @param int $customer_id User id.
	 * @return string
	 */
	public static function customer_label( int $customer_id ): string {
		$user = $customer_id > 0 ? get_userdata( $customer_id ) : false;

		if ( false === $user ) {
			return '#' . $customer_id;
		}

		/* translators: 1: customer username, 2: user id, 3: email address. */
		return sprintf( __( '%1$s (#%2$d – %3$s)', 'businesscentralconnector' ), $user->user_login, $customer_id, $user->user_email );
	}

	/**
	 * The label for an already-chosen id, in the terms its search speaks.
	 *
	 * @param string $action One of this class's search-action constants.
	 * @param int    $id     Chosen id.
	 * @return string
	 */
	private static function label_for( string $action, int $id ): string {
		return self::CUSTOMERS === $action ? self::customer_label( $id ) : self::product_label( $id );
	}

	/**
	 * The class the field is initialised by.
	 *
	 * A product search is WooCommerce's own: `.wc-product-search` reads the
	 * action off the markup, so pointing it at a different one is all it takes.
	 * `.wc-customer-search` hard-codes its action instead, so a customer search
	 * carries our class and role-pricing.js starts it — same widget, same nonce,
	 * our endpoint.
	 *
	 * @param string $action One of this class's search-action constants.
	 * @return string
	 */
	private static function widget_class( string $action ): string {
		return self::CUSTOMERS === $action ? 'bccentralconnector-customer-search' : 'wc-product-search';
	}

	/**
	 * What the empty field invites the author to do.
	 *
	 * @param string $action One of this class's search-action constants.
	 * @return string
	 */
	private static function placeholder( string $action ): string {
		return self::CUSTOMERS === $action
			? __( 'Search for a customer…', 'businesscentralconnector' )
			: __( 'Search for a product…', 'businesscentralconnector' );
	}
}
