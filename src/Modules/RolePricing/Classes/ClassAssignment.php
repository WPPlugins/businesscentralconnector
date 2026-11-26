<?php
/**
 * Product → discount-class assignment.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Classes;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Cache\CacheGeneration;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Code;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\DiscountClassRepository;

defined( 'ABSPATH' ) || exit;

/**
 * A product's single-valued discount-class assignment (§6.3, PRC-R-023).
 *
 * Assignment is stored as the `_bccentralconnector_discount_class` product meta, set on the
 * product edit General panel, through Quick Edit and Bulk Edit, and filterable
 * on the Products list. Because it rides the standard product record, CSV
 * import/export and duplication carry it for free — there is no dedicated
 * endpoint.
 *
 * Every change bumps the module's cache generation (PRC-R-016), so the affected
 * product's storefront price is live on the next load. Only an actual change
 * bumps: an unrelated product edit must not invalidate every shopper's cached
 * prices.
 *
 * This is one of the two sanctioned non-REST write paths (D30): it is a field on
 * WooCommerce's own screen and must keep working with the pricing module's
 * master switch off, so it writes directly — but through the same registry
 * lookup and the same cache bump the REST path uses, which is what keeps it from
 * being the second write path §6.6.8 warns about. The other is the profile's
 * membership dropdowns ({@see \Synfynal\BusinessCentralConnector\Modules\RolePricing\Groups\ProfileSection}).
 * A third write bypasses the API without being a D30 field — the role defaults of
 * {@see \Synfynal\BusinessCentralConnector\Modules\RolePricing\Groups\RoleDefaults}, which go *off* with
 * the master switch rather than surviving it.
 */
final class ClassAssignment {

	/**
	 * Product meta key holding the discount-class code.
	 *
	 * @var string
	 */
	public const META_KEY = '_bccentralconnector_discount_class';

	/**
	 * The form control name used on every assignment surface.
	 *
	 * @var string
	 */
	private const FIELD = 'bccentralconnector_discount_class';

	/**
	 * The inline-edit sentinel for "leave the current class untouched".
	 *
	 * @var string
	 */
	private const NO_CHANGE = '__no_change__';

	/**
	 * The inline-edit sentinel for "clear the class".
	 *
	 * @var string
	 */
	private const CLEAR = '__none__';

	/**
	 * Wire the admin surfaces.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( $this, 'render_general_field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_general_field' ) );

		add_action( 'woocommerce_product_quick_edit_end', array( $this, 'render_inline_field' ) );
		add_action( 'woocommerce_product_bulk_edit_end', array( $this, 'render_inline_field' ) );
		add_action( 'woocommerce_product_quick_edit_save', array( $this, 'save_inline_edit' ) );
		add_action( 'woocommerce_product_bulk_edit_save', array( $this, 'save_inline_edit' ) );

		add_action( 'restrict_manage_posts', array( $this, 'render_filter' ) );
		add_action( 'parse_query', array( $this, 'filter_query' ) );
	}

	/**
	 * The discount-class code a product is currently assigned to.
	 *
	 * Normalized on read (PRC-R-040): the candidate query matches it exactly
	 * against a rule's stored code, and the meta can be written past this class —
	 * a CSV import, or a REST write — in any casing.
	 *
	 * @param \WC_Product $product Product to read.
	 * @return string Class code, or empty when unassigned.
	 */
	public static function code_for( \WC_Product $product ): string {
		return Code::normalize( (string) $product->get_meta( self::META_KEY ) );
	}

	/**
	 * How many products carry a given class (PRC-UI-005).
	 *
	 * Products stay ordinary posts under HPOS, so a `WP_Query` count is correct
	 * and needs no order-store awareness.
	 *
	 * @param string $code Discount-class code, as the registry stores it.
	 * @return int
	 */
	public static function count_products( string $code ): int {
		$query = new \WP_Query(
			array(
				'post_type'              => 'product',
				'post_status'            => 'any',
				'fields'                 => 'ids',
				'posts_per_page'         => 1,
				'no_found_rows'          => false,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin registry count; the assignment is a single-valued key.
				'meta_query'             => array(
					array(
						'key'   => self::META_KEY,
						'value' => $code,
						// Binary: the site collation folds accents, so `CACAK`
						// would otherwise count `ČAČAK`'s products too.
						'type'  => 'BINARY',
					),
				),
			)
		);

		return (int) $query->found_posts;
	}

	/**
	 * Render the discount-class selector on the product General panel.
	 *
	 * @return void
	 */
	public function render_general_field(): void {
		$options = array( '' => __( '— None —', 'businesscentralconnector' ) ) + $this->class_options();

		echo '<div class="options_group show_if_simple show_if_variable show_if_grouped show_if_external">';

		woocommerce_wp_select(
			array(
				'id'          => self::FIELD,
				'name'        => self::FIELD,
				'value'       => $this->current_general_value(),
				'label'       => __( 'Discount class', 'businesscentralconnector' ),
				'description' => __( 'Assign this product to a B2B discount class so class discount rules apply to it.', 'businesscentralconnector' ),
				'desc_tip'    => true,
				'options'     => $options,
			)
		);

		echo '</div>';
	}

	/**
	 * Save the General-panel selection onto the product object.
	 *
	 * WooCommerce verifies the product-save nonce before this fires and saves
	 * the object afterwards, so the class is set on the object only. The empty
	 * option means "no class", not "no change" — the panel is submitted with
	 * every product save.
	 *
	 * @param \WC_Product $product Product being saved.
	 * @return void
	 */
	public function save_general_field( $product ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by WooCommerce's product-save handler before this hook.
		if ( ! isset( $_POST[ self::FIELD ] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- See above; Code::from_request() is the sanitizer, as codes allow any printable character.
		$this->assign( $product, Code::from_request( wp_unslash( $_POST[ self::FIELD ] ) ) );
	}

	/**
	 * Render the discount-class selector for Quick Edit and Bulk Edit.
	 *
	 * The first option is "— No change —" so the field is opt-in, matching the
	 * Bulk Edit convention (PRC-UI-006). Quick Edit shares that default rather
	 * than pre-selecting the row's current class: a single, coherent "leave it
	 * alone unless you pick something" rule across both inline surfaces.
	 * ponytail: no per-row prefill; add it only if editors ask to see the
	 * current class inline.
	 *
	 * @return void
	 */
	public function render_inline_field(): void {
		$options = array(
			self::NO_CHANGE => __( '— No change —', 'businesscentralconnector' ),
			self::CLEAR     => __( 'No discount class', 'businesscentralconnector' ),
		) + $this->class_options();

		echo '<label class="alignleft"><span class="title">' . esc_html__( 'Discount class', 'businesscentralconnector' ) . '</span>';
		echo '<span class="input-text-wrap"><select name="' . esc_attr( self::FIELD ) . '">';

		foreach ( $options as $value => $label ) {
			printf( '<option value="%s">%s</option>', esc_attr( (string) $value ), esc_html( $label ) );
		}

		echo '</select></span></label>';
	}

	/**
	 * Save a Quick Edit or Bulk Edit selection.
	 *
	 * WooCommerce verifies the inline-edit nonce and saves the product before
	 * this fires, so a change here is persisted with a second save — but only
	 * when the value actually differs, so an untouched bulk selection writes
	 * nothing.
	 *
	 * @param \WC_Product $product Product being saved.
	 * @return void
	 */
	public function save_inline_edit( $product ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified by WooCommerce's inline-edit handler before this hook.
		if ( ! isset( $_REQUEST[ self::FIELD ] ) ) {
			return;
		}

		// The sentinels are compared before the value is read as a code, which
		// would upper-case them out of recognition.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- See above; compared to fixed sentinels, then sanitized by Code::from_request(), as codes allow any printable character.
		$value = wp_unslash( $_REQUEST[ self::FIELD ] );

		if ( self::NO_CHANGE === $value ) {
			return;
		}

		$code = self::CLEAR === $value ? '' : Code::from_request( $value );

		if ( self::CLEAR !== $value && '' === $code ) {
			return;
		}

		if ( $this->assign( $product, $code ) ) {
			$product->save();
		}
	}

	/**
	 * Render the Products-list "Discount class" filter dropdown.
	 *
	 * @param string $post_type Post type of the current list screen.
	 * @return void
	 */
	public function render_filter( $post_type ): void {
		if ( 'product' !== $post_type ) {
			return;
		}

		$options = $this->class_options();

		if ( array() === $options ) {
			return;
		}

		echo '<label class="screen-reader-text" for="bccentralconnector-discount-class-filter">' . esc_html__( 'Discount class', 'businesscentralconnector' ) . '</label>';
		echo '<select id="bccentralconnector-discount-class-filter" name="' . esc_attr( self::FIELD ) . '">';
		printf( '<option value="">%s</option>', esc_html__( 'All discount classes', 'businesscentralconnector' ) );

		foreach ( $options as $code => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( (string) $code ),
				selected( $this->current_filter(), (string) $code, false ),
				esc_html( $label )
			);
		}

		echo '</select>';
	}

	/**
	 * Narrow the Products list to one discount class when the filter is set.
	 *
	 * @param \WP_Query $query The query being run.
	 * @return void
	 */
	public function filter_query( $query ): void {
		global $pagenow;

		if ( ! is_admin() || ! $query instanceof \WP_Query || 'edit.php' !== $pagenow ) {
			return;
		}

		if ( 'product' !== $query->get( 'post_type' ) ) {
			return;
		}

		$code = $this->current_filter();

		if ( '' === $code ) {
			return;
		}

		// Resolved through the registry, not used as typed: the meta holds the
		// registry's own spelling, so a URL carrying another casing — a bookmark,
		// or a hand-edited query string — would otherwise match no product at all.
		$class = $this->repository()->find( $code );

		if ( null === $class ) {
			return;
		}

		// An unset meta_query reads back as '', not an array, so start clean rather
		// than casting — `(array) ''` is `array( '' )`, a stray clause WP_Meta_Query
		// then chokes on.
		$meta   = $query->get( 'meta_query' );
		$meta   = is_array( $meta ) ? $meta : array();
		$meta[] = array(
			'key'   => self::META_KEY,
			'value' => $class->code,
			'type'  => 'BINARY',
		);

		$query->set( 'meta_query', $meta );
	}

	/**
	 * Set (or clear) a product's discount class, bumping the cache only on change.
	 *
	 * An unregistered code is ignored — the select never offers one, and a pushed
	 * CSV row naming a stale class leaves the harmless meta alone rather than
	 * storing a dangling reference. A registered one is stored in the registry's
	 * own spelling, so `chairs` and `Chairs` cannot become two classes.
	 *
	 * @param \WC_Product $product Product to change.
	 * @param string      $code    Class code in any casing, or empty to clear.
	 * @return bool Whether the assignment changed.
	 */
	private function assign( \WC_Product $product, string $code ): bool {
		$code = trim( $code );

		if ( '' !== $code ) {
			$class = $this->repository()->find( $code );

			if ( null === $class ) {
				return false;
			}

			$code = $class->code;
		}

		if ( self::code_for( $product ) === $code ) {
			return false;
		}

		if ( '' === $code ) {
			$product->delete_meta_data( self::META_KEY );
		} else {
			$product->update_meta_data( self::META_KEY, $code );
		}

		CacheGeneration::bump();

		return true;
	}

	/**
	 * The current product's stored class, for the General panel.
	 *
	 * @return string
	 */
	private function current_general_value(): string {
		$product = wc_get_product( get_the_ID() );

		return $product instanceof \WC_Product ? self::code_for( $product ) : '';
	}

	/**
	 * The discount-class filter value from the current request.
	 *
	 * @return string
	 */
	private function current_filter(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only list filter, no state change; Code::from_request() is the sanitizer.
		return isset( $_GET[ self::FIELD ] ) ? Code::from_request( wp_unslash( $_GET[ self::FIELD ] ) ) : '';
	}

	/**
	 * The registry as `code => "CODE — name"` options.
	 *
	 * @return array<string, string>
	 */
	private function class_options(): array {
		$options = array();

		foreach ( $this->repository()->find_all() as $class ) {
			$options[ $class->code ] = '' === $class->name
				? $class->code
				: $class->code . ' — ' . $class->name;
		}

		return $options;
	}

	/**
	 * Build the registry repository at call time.
	 *
	 * Not held as a field: {@see self::register()} runs on every admin request,
	 * and instantiating a repository touches `$wpdb` — this defers that to the
	 * few requests that actually reach a product screen.
	 *
	 * @return DiscountClassRepository
	 */
	private function repository(): DiscountClassRepository {
		return new DiscountClassRepository();
	}
}
