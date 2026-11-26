<?php
/**
 * Rule generation from a product selection.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Authoring;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Classes\ClassAssignment;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\AmountType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\TargetType;

defined( 'ABSPATH' ) || exit;

/**
 * Expands a product selection into candidate rules (PRC-R-032).
 *
 * Selection happens four ways — products, variations, categories, discount
 * classes — but only the first two are ever rule *targets*: a category and a
 * class select products and then step out of the way, because a rule addressing
 * a category has no place in the resolution engine's level ladder.
 *
 * This class only decides *what* to write. Writing it, skipping duplicates and
 * obeying the per-run cap is {@see RuleWriter}'s job, so both authoring sources
 * share one write path.
 */
final class RuleGenerator {

	/**
	 * Generate a unit price per selected product.
	 *
	 * @var string
	 */
	public const MODE_PRICE = 'price';

	/**
	 * Generate a line-discount percentage per selected product.
	 *
	 * @var string
	 */
	public const MODE_DISCOUNT = 'discount';

	/**
	 * Expand a selection into candidates, in selection order.
	 *
	 * Yielded one at a time, not collected: {@see RuleWriter} stops at the
	 * per-run cap, and a selection is a whole category — expanding all of it
	 * would load thousands of products to write at most a hundred rules.
	 *
	 * @param array<string, mixed> $selection Selected `products` (product or variation ids), `categories` and `classes`.
	 * @param array<string, mixed> $options   Generation inputs: `mode`, `factor`, `rounding`, `discount`, `min_quantity`.
	 * @return \Generator<int, array<string, mixed>> Candidates in {@see RuleWriter} shape.
	 */
	public function candidates( array $selection, array $options ): \Generator {
		foreach ( $this->selected( $selection ) as $product ) {
			foreach ( $this->expand( $product, (string) $options['mode'] ) as $target ) {
				yield $this->candidate( $target['product'], $target['type'], $options );
			}
		}
	}

	/**
	 * The products a selection names, deduplicated, in selection order.
	 *
	 * A variation the admin named is in here as itself. Nothing marks it as
	 * hand-picked because nothing has to: a variation is never a variable
	 * product, so {@see self::expand()} leaves it alone in both modes, and D35's
	 * "an explicitly picked variation still gets a variation-targeted rule"
	 * falls out rather than being arranged.
	 *
	 * @param array<string, mixed> $selection Selected ids, category slugs and class codes.
	 * @return \Generator<int, \WC_Product>
	 */
	private function selected( array $selection ): \Generator {
		$ids = array_merge(
			array_map( 'intval', (array) ( $selection['products'] ?? array() ) ),
			$this->products_in_categories( (array) ( $selection['categories'] ?? array() ) ),
			$this->products_in_classes( (array) ( $selection['classes'] ?? array() ) )
		);

		foreach ( array_unique( $ids ) as $id ) {
			$product = wc_get_product( $id );

			if ( $product instanceof \WC_Product ) {
				yield $product;
			}
		}
	}

	/**
	 * One selected product's rule targets.
	 *
	 * In price mode a variable product becomes one target per variation, priced
	 * from each variation's own regular price — the parent stores no regular
	 * price of its own, so expansion replaces it and the parent is never
	 * reported as a skip (D21). In discount mode it stays one product-level
	 * target: a percentage needs no per-variation base, and fanning it out would
	 * manufacture variation-specific candidates that displace other lists'
	 * product-level discounts under PRC-R-010 (D35).
	 *
	 * @param \WC_Product $product Selected product.
	 * @param string      $mode    One of the MODE_ constants.
	 * @return array<int, array<string, mixed>>
	 */
	private function expand( \WC_Product $product, string $mode ): array {
		if ( self::MODE_DISCOUNT === $mode || ! $product->is_type( 'variable' ) ) {
			return array(
				array(
					'product' => $product,
					'type'    => $product->is_type( 'variation' ) ? TargetType::VARIATION : TargetType::PRODUCT,
				),
			);
		}

		$targets = array();

		foreach ( $product->get_children() as $variation_id ) {
			$variation = wc_get_product( $variation_id );

			if ( $variation instanceof \WC_Product ) {
				$targets[] = array(
					'product' => $variation,
					'type'    => TargetType::VARIATION,
				);
			}
		}

		return $targets;
	}

	/**
	 * One candidate rule, or the reason it cannot be generated.
	 *
	 * @param \WC_Product          $product Target product or variation.
	 * @param TargetType           $type    What the rule addresses.
	 * @param array<string, mixed> $options Generation inputs.
	 * @return array<string, mixed>
	 */
	private function candidate( \WC_Product $product, TargetType $type, array $options ): array {
		$label  = $this->label( $product );
		$fields = array(
			'target_type'  => $type->value,
			'target_id'    => $product->get_id(),
			'min_quantity' => (string) $options['min_quantity'],
		);

		if ( self::MODE_DISCOUNT === $options['mode'] ) {
			$fields['amount_type']       = AmountType::DISCOUNT->value;
			$fields['line_discount_pct'] = (string) $options['discount'];

			return array(
				'label'  => $label,
				'fields' => $fields,
			);
		}

		$regular = trim( (string) $product->get_regular_price() );

		// An empty regular price is an absence, not a zero: coercing it to 0.00
		// would give the product away. 0.00 itself is a price and generates.
		if ( '' === $regular ) {
			return array(
				'label' => $label,
				'skip'  => __( 'no regular price', 'businesscentralconnector' ),
			);
		}

		$fields['amount_type'] = AmountType::PRICE->value;
		$fields['unit_price']  = Rounding::apply( $regular, (string) $options['factor'], (string) $options['rounding'] );

		return array(
			'label'  => $label,
			'fields' => $fields,
		);
	}

	/**
	 * How a product is named in the result summary.
	 *
	 * @param \WC_Product $product Target product or variation.
	 * @return string
	 */
	private function label( \WC_Product $product ): string {
		/* translators: 1: product name, 2: product or variation id. */
		return sprintf( __( '%1$s (#%2$d)', 'businesscentralconnector' ), $product->get_name(), $product->get_id() );
	}

	/**
	 * Product ids in the selected categories.
	 *
	 * Published only. `wc_get_products()` would otherwise hand back drafts,
	 * pending and private products as well, and a rule on a product no shopper
	 * can reach prices nothing while spending a slot of the run's cap. The class
	 * selection below reads `publish` for the same reason.
	 *
	 * @param array<int, mixed> $slugs Product category slugs.
	 * @return int[]
	 */
	private function products_in_categories( array $slugs ): array {
		$slugs = array_filter( array_map( 'sanitize_title', array_map( 'strval', $slugs ) ) );

		if ( array() === $slugs ) {
			return array();
		}

		return array_map(
			'intval',
			(array) wc_get_products(
				array(
					'category' => array_values( $slugs ),
					'status'   => 'publish',
					'limit'    => -1,
					'return'   => 'ids',
					'orderby'  => 'ID',
					'order'    => 'ASC',
				)
			)
		);
	}

	/**
	 * Product ids assigned to the selected discount classes.
	 *
	 * Read through `WP_Query` rather than `wc_get_products()` because the
	 * assignment is single-valued post meta, which the product query has no
	 * argument for. Products stay ordinary posts under HPOS, so this needs no
	 * order-store awareness — the same reasoning {@see ClassAssignment} records.
	 *
	 * @param array<int, mixed> $codes Discount-class codes.
	 * @return int[]
	 */
	private function products_in_classes( array $codes ): array {
		$codes = array_filter( array_map( 'strval', $codes ) );

		if ( array() === $codes ) {
			return array();
		}

		$query = new \WP_Query(
			array(
				'post_type'              => 'product',
				'post_status'            => 'publish',
				'fields'                 => 'ids',
				'posts_per_page'         => -1,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin authoring aid; the assignment is a single-valued key.
				'meta_query'             => array(
					array(
						'key'     => ClassAssignment::META_KEY,
						'value'   => array_values( $codes ),
						'compare' => 'IN',
						// Binary: the site collation folds accents (PRC-R-040).
						'type'    => 'BINARY',
					),
				),
			)
		);

		return array_map( 'intval', $query->posts );
	}
}
