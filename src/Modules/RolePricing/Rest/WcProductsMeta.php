<?php
/**
 * Discount class on WooCommerce's products endpoint.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Cache\CacheGeneration;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Classes\ClassAssignment;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Code;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\DiscountClassRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\Settings;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\ErrorCodes;

defined( 'ABSPATH' ) || exit;

/**
 * Refuses a product write naming a discount class the registry does not hold (PRC-R-042).
 *
 * A product's class travels on the standard product record as
 * `_bccentralconnector_discount_class` meta, so `/wc/v3/products` writes it like any other
 * meta — and used to store an unknown code without a word. The code is now
 * checked against the registry first: an unknown one refuses that product,
 * per item in a batch, and nothing of it is saved. An empty value clears the
 * class, deleting the key as the product editor does. A known one is stored as the registry holds it, and a change bumps the
 * cache so prices move straight away (PRC-R-016).
 *
 * WooCommerce's own `woocommerce_rest_pre_insert_product_object` filter is the
 * seam: it runs once per product, batch items included, after the request has
 * been applied to the product object and before anything is saved, and a
 * `WP_Error` from it is the product's response. While the master switch is off
 * the meta is left to WooCommerce, as the product editor leaves it.
 */
final class WcProductsMeta {

	/**
	 * Discount-class storage; built on first use.
	 *
	 * @var DiscountClassRepository|null
	 */
	private ?DiscountClassRepository $classes;

	/**
	 * Constructor.
	 *
	 * @param DiscountClassRepository|null $classes Discount-class storage; built on first use when null,
	 *                                              so registering the hook costs no `$wpdb` work.
	 */
	public function __construct( ?DiscountClassRepository $classes = null ) {
		$this->classes = $classes;
	}

	/**
	 * Hook into WooCommerce's products endpoint.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'woocommerce_rest_pre_insert_product_object', array( $this, 'check_class' ), 10, 3 );
	}

	/**
	 * Check the class a product write names, storing it as the registry holds it.
	 *
	 * @param mixed            $product  The product about to be saved, or an earlier refusal.
	 * @param \WP_REST_Request $request  The request (or batch item).
	 * @param bool             $creating Whether the product is being created.
	 * @return mixed The product, or the refusal.
	 */
	public function check_class( $product, $request, $creating ) {
		if ( ! $product instanceof \WC_Product || ! $request instanceof \WP_REST_Request || ! Settings::module_enabled() ) {
			return $product;
		}

		$submitted = self::class_in( $request->get_param( 'meta_data' ) );

		if ( null === $submitted ) {
			return $product;
		}

		if ( ! is_scalar( $submitted ) ) {
			return ErrorCodes::invalid_field(
				'meta_data',
				sprintf(
					/* translators: %s: meta key. */
					__( 'The value of %s must be a discount class code.', 'businesscentralconnector' ),
					ClassAssignment::META_KEY
				)
			);
		}

		$code = Code::normalize( (string) $submitted );

		if ( '' !== $code ) {
			$this->classes ??= new DiscountClassRepository();

			$class = $this->classes->find( $code );

			if ( null === $class ) {
				return ErrorCodes::error(
					ErrorCodes::UNKNOWN_TARGET,
					sprintf(
						/* translators: %s: discount class code. */
						__( 'Discount class "%s" does not exist.', 'businesscentralconnector' ),
						$code
					),
					400,
					array(
						'field' => 'meta_data',
						'key'   => ClassAssignment::META_KEY,
						'code'  => $code,
					)
				);
			}

			$code = $class->code;
		}

		// A clear deletes the key, as the product editor does, so "no class" has
		// one stored form whichever path wrote it.
		if ( '' === $code ) {
			$product->delete_meta_data( ClassAssignment::META_KEY );
		} else {
			$product->update_meta_data( ClassAssignment::META_KEY, $code );
		}

		$stored = $creating ? '' : Code::normalize( (string) get_post_meta( $product->get_id(), ClassAssignment::META_KEY, true ) );

		if ( $stored !== $code ) {
			CacheGeneration::bump();
		}

		return $product;
	}

	/**
	 * The class a `meta_data` array names: the last entry for the key wins, as in WooCommerce.
	 *
	 * @param mixed $meta_data The submitted `meta_data`.
	 * @return mixed The submitted value; null when the key is not sent.
	 */
	private static function class_in( $meta_data ) {
		if ( ! is_array( $meta_data ) ) {
			return null;
		}

		$found = null;

		foreach ( $meta_data as $meta ) {
			if ( is_array( $meta ) && ClassAssignment::META_KEY === ( $meta['key'] ?? null ) ) {
				$found = $meta['value'] ?? '';
			}
		}

		return $found;
	}
}
