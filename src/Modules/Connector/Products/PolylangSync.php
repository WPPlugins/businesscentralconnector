<?php
/**
 * Polylang translation sync for products written by the connector.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\Connector\Products;

use Synfynal\BusinessCentralConnector\Modules\Connector\ConnectorRequest;

defined( 'ABSPATH' ) || exit;

/**
 * Copies a product's data to its Polylang translations when the connector
 * sends `should_update` — plugin 1.2.0's behaviour.
 *
 * Two steps, as in 1.2.0. A post update in admin context lets Polylang's own
 * save handler copy price, stock and other meta to the translations. Polylang
 * skips its category sync whenever `REST_REQUEST` is defined, which no code can
 * undo inside a REST request, so categories are copied through its public API.
 */
final class PolylangSync {

	/**
	 * Product meta key that asks for the sync.
	 *
	 * @var string
	 */
	public const META_KEY = 'should_update';

	/**
	 * Wire the product write hook.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'woocommerce_rest_insert_product_object', array( $this, 'handle' ), 10, 3 );
	}

	/**
	 * Sync the product's translations when the connector asks for it.
	 *
	 * @param mixed            $product  The product that was written.
	 * @param \WP_REST_Request $request  The REST request.
	 * @param bool             $creating Whether the product was created.
	 * @return void
	 */
	public function handle( $product, $request, $creating ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WooCommerce passes it; 1.2.0 ignored it too.
		if ( ! $product instanceof \WC_Product || ! $request instanceof \WP_REST_Request || ! ConnectorRequest::is_from_connector( $request ) ) {
			return;
		}

		$meta_data = $request->get_param( 'meta_data' );

		if ( ! is_array( $meta_data ) ) {
			return;
		}

		foreach ( $meta_data as $meta ) {
			if ( ! isset( $meta['key'], $meta['value'] ) || self::META_KEY !== $meta['key'] ) {
				continue;
			}

			if ( filter_var( $meta['value'], FILTER_VALIDATE_BOOLEAN ) ) {
				$this->sync_meta( $product->get_id() );
				$this->sync_categories( $product->get_id() );
			}

			return;
		}
	}

	/**
	 * Let Polylang's save handler copy the product's meta to its translations.
	 *
	 * Polylang reads its nonce from the request and bails out of a REST
	 * request; both are set for the length of one post update and then undone.
	 *
	 * @param int $product_id Product id.
	 * @return void
	 */
	private function sync_meta( int $product_id ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Supplies Polylang's own nonce for the update below; nothing here reads it.
		$_POST['pll_nonce'] = wp_create_nonce( 'pll_language' );
		add_filter( 'wp_is_rest_endpoint', '__return_false' );

		wp_update_post( array( 'ID' => $product_id ) );

		remove_filter( 'wp_is_rest_endpoint', '__return_false' );
		unset( $_POST['pll_nonce'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Give every translation of the product the translated categories.
	 *
	 * A category with no translation in a language keeps its own id there, so
	 * the product always lands in some category; a product with no categories
	 * clears its translations' categories.
	 *
	 * @param int $product_id Source product id.
	 * @return void
	 */
	public function sync_categories( int $product_id ): void {
		if ( ! function_exists( 'pll_get_post_translations' ) || ! function_exists( 'pll_get_term' ) ) {
			return;
		}

		$translations = pll_get_post_translations( $product_id );

		if ( count( $translations ) <= 1 ) {
			return;
		}

		$category_ids = wp_get_object_terms( $product_id, 'product_cat', array( 'fields' => 'ids' ) );

		if ( is_wp_error( $category_ids ) || empty( $category_ids ) ) {
			$category_ids = array();
		}

		foreach ( $translations as $language => $translation_id ) {
			if ( (int) $translation_id === $product_id ) {
				continue;
			}

			$translated = array();

			foreach ( $category_ids as $category_id ) {
				$translated_id = pll_get_term( (int) $category_id, $language );
				$translated[]  = $translated_id ? (int) $translated_id : (int) $category_id;
			}

			wp_set_object_terms( (int) $translation_id, $translated, 'product_cat' );
		}
	}
}
