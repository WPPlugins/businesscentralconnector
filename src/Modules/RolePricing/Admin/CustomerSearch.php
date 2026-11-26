<?php
/**
 * Customer search endpoint for the admin screens.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Admin;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Support\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * The search behind the customer fields ({@see SearchField::CUSTOMERS}).
 *
 * WooCommerce's own `woocommerce_json_search_customers` labels a result by the
 * customer's first and last name. These screens want the username: it is what
 * identifies the account across wp-admin, two customers may well share a name,
 * and a customer who has never checked out has no name to show at all. The only
 * filter over that label is global, so changing it there would relabel the order
 * editor's search too — a store-wide change nobody asked this plugin for.
 *
 * So the field is pointed here instead. WooCommerce's `.wc-customer-search`
 * hard-codes its own action, which is why the field carries our class and
 * role-pricing.js starts the widget ({@see SearchField::widget_class()}). The
 * search itself is still WooCommerce's, through the customer data store, so the
 * same term finds the same people; only the label differs. The nonce is the one
 * `wc-enhanced-select` already prints for customer searches.
 */
final class CustomerSearch {

	/**
	 * The admin-ajax action these fields call.
	 *
	 * @var string
	 */
	public const ACTION = 'bccentralconnector_json_search_customers';

	/**
	 * Results per request: the default, and the ceiling a caller cannot raise.
	 * Matches WooCommerce's own page size.
	 *
	 * @var int
	 */
	private const LIMIT = 30;

	/**
	 * Hook the endpoint.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Answer a search with `id => "username (#id – email)"`.
	 *
	 * @return void
	 */
	public function handle(): void {
		check_ajax_referer( 'search-customers', 'security' );

		if ( ! Capabilities::can_manage_pricing() ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to search customers.', 'businesscentralconnector' ) ), 403 );
		}

		$term = isset( $_GET['term'] ) ? sanitize_text_field( wp_unslash( $_GET['term'] ) ) : '';

		// Capped, not merely defaulted: the widget asks for a page of results, and
		// a hand-written `limit` of 0 is "no limit" by the time it reaches
		// WP_User_Query, which would serialise every user on the store.
		$limit = isset( $_GET['limit'] ) ? absint( wp_unslash( $_GET['limit'] ) ) : self::LIMIT;
		$limit = $limit > 0 ? min( $limit, self::LIMIT ) : self::LIMIT;

		if ( '' === $term ) {
			wp_die();
		}

		$found = array();

		foreach ( $this->search( $term, $limit ) as $customer_id ) {
			$found[ $customer_id ] = SearchField::customer_label( $customer_id );
		}

		wp_send_json( $found );
	}

	/**
	 * The user ids a term finds, by WooCommerce's own customer search.
	 *
	 * A numeric term is taken as a user id first, exactly as
	 * `WC_AJAX::json_search_customers()` does, so an id pasted from elsewhere
	 * still resolves. The data store is named rather than loaded through
	 * `WC_Data_Store`, whose proxy hides `search_customers()` from static
	 * analysis; a store swapped in by filter would be a customer *persistence*
	 * choice, and this only reads.
	 *
	 * @param string $term  Search term.
	 * @param int    $limit Maximum results.
	 * @return int[]
	 */
	private function search( string $term, int $limit ): array {
		if ( is_numeric( $term ) ) {
			$user = get_userdata( absint( $term ) );

			if ( false !== $user ) {
				return array( (int) $user->ID );
			}
		}

		return array_map( 'intval', ( new \WC_Customer_Data_Store() )->search_customers( $term, $limit ) );
	}
}
