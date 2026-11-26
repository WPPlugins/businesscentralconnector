<?php
/**
 * The Generate rules dialog and its submit handler.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Admin;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Authoring\RuleCopier;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Authoring\RuleGenerator;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Authoring\RuleWriter;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Authoring\Rounding;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Code;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceList;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\TargetType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\DiscountClassRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceListRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceRuleRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\Settings;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Support\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Bulk authoring on the price-list editor (PRC-R-032, PRC-R-034).
 *
 * The one place in this module where an admin write does not leave the browser
 * as a REST call, and a stated carve-out rather than an oversight: spec §5.4
 * makes generation an admin-only orchestration whose selection and expansion run
 * server-side. It is still not a second write path — the run composes the same
 * validated REST write ({@see RuleWriter}), so validation, channel stamping,
 * cache invalidation and webhooks are the ones every other write gets. Anything
 * else that writes outside REST is still the regression §6.6.8 names.
 *
 * The dialog offers only the modes the list's amount space permits (AC-063), and
 * {@see self::mode_for()} enforces the same constraint on the submitted value —
 * a hidden control is a courtesy, not a check.
 */
final class GenerateRulesDialog {

	/**
	 * The `admin_post` action the dialog submits to.
	 *
	 * @var string
	 */
	public const ACTION = 'bccentralconnector_generate_rules';

	/**
	 * Transient prefix carrying a run's summary across the redirect.
	 *
	 * Per user, and short-lived: it is read once by the editor it redirects
	 * back to, and a stale one would report a run the reader did not make.
	 *
	 * @var string
	 */
	private const SUMMARY_TRANSIENT = 'bccentralconnector_generate_summary_';

	/**
	 * Wire the submit handler.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Handle a submitted run and return to the editor with its summary.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! Settings::module_enabled() ) {
			wp_die( esc_html__( 'B2B pricing is switched off.', 'businesscentralconnector' ) );
		}

		check_admin_referer( self::ACTION );

		if ( ! Capabilities::can_manage_pricing() ) {
			wp_die( esc_html__( 'You are not allowed to manage pricing.', 'businesscentralconnector' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by check_admin_referer() above.
		$input      = wp_unslash( $_POST );
		$list_id    = absint( $input['list_id'] ?? 0 );
		$price_list = ( new PriceListRepository() )->find( $list_id );

		if ( null === $price_list ) {
			wp_die( esc_html__( 'That price list does not exist.', 'businesscentralconnector' ) );
		}

		set_transient( self::SUMMARY_TRANSIENT . get_current_user_id(), $this->run( $price_list, (array) $input ), MINUTE_IN_SECONDS );

		wp_safe_redirect(
			Menu::url(
				array(
					'action' => 'edit',
					'list'   => (string) $list_id,
				)
			)
		);
		exit;
	}

	/**
	 * Run one generation or copy against a list.
	 *
	 * Separate from {@see self::handle()} so the run can be exercised without a
	 * redirect: everything above this point is request handling, everything
	 * below it is the feature.
	 *
	 * @param PriceList            $price_list Destination list.
	 * @param array<string, mixed> $input      Submitted, unslashed form values.
	 * @return array<string, mixed> The result summary.
	 */
	public function run( PriceList $price_list, array $input ): array {
		$factor = Rounding::factor( self::field( $input, 'factor', '1' ) );

		if ( null === $factor ) {
			return $this->refuse( __( 'Enter a price factor of zero or more.', 'businesscentralconnector' ) );
		}

		$rounding = self::field( $input, 'rounding', '' );

		$options = array(
			'mode'         => $this->mode_for( $price_list, self::field( $input, 'mode', '' ) ),
			'factor'       => $factor,
			'rounding'     => isset( Rounding::modes()[ $rounding ] ) ? $rounding : Rounding::STORE_DECIMALS,
			'discount'     => self::field( $input, 'discount_pct', '' ),
			'min_quantity' => self::field( $input, 'min_quantity', '0' ),
		);

		if ( '' === $options['min_quantity'] || ! is_numeric( $options['min_quantity'] ) ) {
			$options['min_quantity'] = '0';
		}

		$rules = new PriceRuleRepository();

		$candidates = 'list' === self::field( $input, 'source', 'products' )
			? $this->copy_candidates( $price_list, $rules, $input, $options )
			: $this->product_candidates( $input, $options );

		if ( is_string( $candidates ) ) {
			return $this->refuse( $candidates );
		}

		// The copy path knows its whole set up front, so an empty one means the
		// narrowing matched no rule. The product path reports its own empty
		// selection above, and never lands here as an array.
		if ( array() === $candidates ) {
			return $this->refuse( __( 'Nothing was selected, so no rules were generated.', 'businesscentralconnector' ) );
		}

		return ( new RuleWriter( $rules ) )->write( $price_list, $candidates );
	}

	/**
	 * Candidates for a run from products.
	 *
	 * @param array<string, mixed> $input   Submitted form values.
	 * @param array<string, mixed> $options Generation inputs.
	 * @return \Generator<int, array<string, mixed>>|string Candidates, or the reason the run cannot proceed.
	 */
	private function product_candidates( array $input, array $options ) {
		if ( RuleGenerator::MODE_DISCOUNT === $options['mode'] && ! is_numeric( $options['discount'] ) ) {
			return __( 'Enter the line discount percentage to generate.', 'businesscentralconnector' );
		}

		$selection = array(
			'products'   => array_filter( array_map( 'absint', (array) ( $input['gen_products'] ?? array() ) ) ),
			'categories' => array_filter( array_map( 'sanitize_title', (array) ( $input['gen_categories'] ?? array() ) ) ),
			'classes'    => array_filter( array_map( array( Code::class, 'from_request' ), (array) ( $input['gen_classes'] ?? array() ) ) ),
		);

		// Asked of the selection, not of the expansion: the generator is lazy,
		// so an empty run is only visible here without pulling from it.
		if ( array() === array_filter( $selection ) ) {
			return __( 'Nothing was selected, so no rules were generated.', 'businesscentralconnector' );
		}

		return ( new RuleGenerator() )->candidates( $selection, $options );
	}

	/**
	 * Candidates for a run copied from another list.
	 *
	 * @param PriceList            $price_list Destination list.
	 * @param PriceRuleRepository  $rules      Price rule storage.
	 * @param array<string, mixed> $input      Submitted form values.
	 * @param array<string, mixed> $options    Copy inputs.
	 * @return array<int, array<string, mixed>>|string Candidates, or the reason the run cannot proceed.
	 */
	private function copy_candidates( PriceList $price_list, PriceRuleRepository $rules, array $input, array $options ) {
		$source_id = absint( $input['source_list'] ?? 0 );

		if ( 0 === $source_id || $source_id === (int) $price_list->id ) {
			return __( 'Choose another price list to copy from.', 'businesscentralconnector' );
		}

		return ( new RuleCopier( $rules ) )->candidates(
			$price_list,
			$source_id,
			$options + array(
				'target_types' => array_map( 'sanitize_key', (array) ( $input['copy_target_types'] ?? array() ) ),
				'products'     => array_map( 'absint', (array) ( $input['copy_products'] ?? array() ) ),
				'classes'      => array_map( array( Code::class, 'from_request' ), (array) ( $input['copy_classes'] ?? array() ) ),
			)
		);
	}

	/**
	 * A run that never reached the write path.
	 *
	 * @param string $message Why.
	 * @return array<string, mixed>
	 */
	private function refuse( string $message ): array {
		return array(
			'created' => 0,
			'skipped' => array(),
			'more'    => false,
			'error'   => $message,
		);
	}

	/**
	 * One submitted scalar field, trimmed.
	 *
	 * Shape-checked before the cast: `(string) array` warns, and a warning
	 * printed here lands before {@see self::handle()}'s redirect, costing the
	 * admin the summary that redirect was carrying. An array-valued field is
	 * not a value this form can mean, so it reads as empty and the run refuses
	 * it on the same path a blank field takes.
	 *
	 * @param array<string, mixed> $input   Submitted form values.
	 * @param string               $name    Field name.
	 * @param string               $fallback Value to use when the field is absent.
	 * @return string
	 */
	private static function field( array $input, string $name, string $fallback ): string {
		$value = $input[ $name ] ?? $fallback;

		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * The mode a list may actually be generated in (PRC-R-029, AC-063).
	 *
	 * A pricing-group list carries prices only and a line-discount-group list
	 * discounts only, so on those there is nothing to choose and the submitted
	 * value is ignored rather than trusted. Everywhere else the admin picks.
	 *
	 * @param PriceList $price_list Destination list.
	 * @param string    $requested  Submitted mode.
	 * @return string
	 */
	public static function mode_for( PriceList $price_list, string $requested ): string {
		$registry = $price_list->audience_registry();

		if ( GroupRegistry::PRICING === $registry ) {
			return RuleGenerator::MODE_PRICE;
		}

		if ( GroupRegistry::LINE_DISCOUNT === $registry ) {
			return RuleGenerator::MODE_DISCOUNT;
		}

		return RuleGenerator::MODE_DISCOUNT === $requested ? RuleGenerator::MODE_DISCOUNT : RuleGenerator::MODE_PRICE;
	}

	/**
	 * Print the summary of the run that redirected here, if there was one.
	 *
	 * @return void
	 */
	public static function render_summary(): void {
		$key     = self::SUMMARY_TRANSIENT . get_current_user_id();
		$summary = get_transient( $key );

		if ( ! is_array( $summary ) ) {
			return;
		}

		delete_transient( $key );

		if ( isset( $summary['error'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( (string) $summary['error'] ) . '</p></div>';

			return;
		}

		$created = (int) $summary['created'];
		$skipped = (array) $summary['skipped'];

		/* translators: 1: number of rules created, 2: number of candidates skipped. */
		$counts = _n( '%1$d rule created, %2$d skipped', '%1$d rules created, %2$d skipped', $created, 'businesscentralconnector' );

		echo '<div class="notice notice-info inline bccentralconnector-generate-summary">';
		echo '<p>' . esc_html( sprintf( $counts, $created, count( $skipped ) ) ) . '</p>';

		if ( array() !== $skipped ) {
			echo '<ul>';

			foreach ( $skipped as $skip ) {
				echo '<li>' . esc_html( $skip['label'] . ' — ' . $skip['reason'] ) . '</li>';
			}

			echo '</ul>';
		}

		// No leftover count: the run stops pulling candidates at the cap rather
		// than expanding the rest of the selection to count them, so what is
		// known here is that there is more, not how much.
		if ( ! empty( $summary['more'] ) ) {
			/* translators: %d: number of rules one run may create. */
			$more = __( 'The limit of %d rules per run was reached. Run it again to create the rest.', 'businesscentralconnector' );

			echo '<p>' . esc_html( sprintf( $more, RuleWriter::MAX_PER_RUN ) ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * Render the dialog for an editable list.
	 *
	 * @param PriceList $price_list The list being edited.
	 * @return void
	 */
	public function render( PriceList $price_list ): void {
		$registry = $price_list->audience_registry();

		printf(
			'<form method="post" action="%s" class="bccentralconnector-generate" data-bccentralconnector-generate hidden>',
			esc_url( admin_url( 'admin-post.php' ) )
		);
		wp_nonce_field( self::ACTION );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( self::ACTION ) );
		printf( '<input type="hidden" name="list_id" value="%d" />', (int) $price_list->id );

		echo '<h3>' . esc_html__( 'Generate rules', 'businesscentralconnector' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Every rule lands as a draft, inherits this list\'s defaults, and is skipped if it would duplicate one that is already here.', 'businesscentralconnector' ) . '</p>';

		$this->select(
			'source',
			__( 'Take rules', 'businesscentralconnector' ),
			array(
				'products' => __( 'From products', 'businesscentralconnector' ),
				'list'     => __( 'From another price list', 'businesscentralconnector' ),
			),
			'bccentralconnector-generate-source'
		);

		$this->render_product_source();
		$this->render_list_source( $price_list );
		$this->render_amounts( $registry );

		echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__( 'Generate rules', 'businesscentralconnector' ) . '</button> ';
		echo '<button type="button" class="button" data-bccentralconnector-generate-cancel>' . esc_html__( 'Cancel', 'businesscentralconnector' ) . '</button></p>';
		echo '</form>';

		echo '<p><button type="button" class="button" data-bccentralconnector-generate-open>' . esc_html__( 'Generate rules', 'businesscentralconnector' ) . '</button></p>';
	}

	/**
	 * The "from products" half of the dialog.
	 *
	 * Categories and discount classes select products here and go no further:
	 * every generated rule addresses a single product or variation.
	 *
	 * @return void
	 */
	private function render_product_source(): void {
		echo '<div class="bccentralconnector-generate-products">';

		SearchField::render_multiple( 'gen_products', __( 'Products and variations', 'businesscentralconnector' ) );
		$this->multi_select( 'gen_categories', __( 'Product categories', 'businesscentralconnector' ), $this->category_options() );
		$this->multi_select( 'gen_classes', __( 'Discount classes', 'businesscentralconnector' ), $this->class_options() );

		echo '</div>';
	}

	/**
	 * The "from another price list" half of the dialog.
	 *
	 * @param PriceList $price_list The list being edited, which is not offered as its own source.
	 * @return void
	 */
	private function render_list_source( PriceList $price_list ): void {
		echo '<div class="bccentralconnector-generate-copy">';

		$this->select( 'source_list', __( 'Copy from', 'businesscentralconnector' ), $this->list_options( $price_list ), '' );

		echo '<p class="description">' . esc_html__( 'Leave the narrowing fields empty to copy every rule.', 'businesscentralconnector' ) . '</p>';

		$this->multi_select( 'copy_target_types', __( 'Only these kinds', 'businesscentralconnector' ), $this->target_type_options() );
		SearchField::render_multiple( 'copy_products', __( 'Only these products', 'businesscentralconnector' ) );
		$this->multi_select( 'copy_classes', __( 'Only these discount classes', 'businesscentralconnector' ), $this->class_options() );

		echo '</div>';
	}

	/**
	 * The amount fields, offering only what the list's audience can carry.
	 *
	 * @param GroupRegistry|null $registry The list's audience registry, or null when it targets customers directly.
	 * @return void
	 */
	private function render_amounts( ?GroupRegistry $registry ): void {
		if ( null === $registry ) {
			$this->select(
				'mode',
				__( 'Generate', 'businesscentralconnector' ),
				array(
					RuleGenerator::MODE_PRICE    => __( 'A price per product', 'businesscentralconnector' ),
					RuleGenerator::MODE_DISCOUNT => __( 'A line discount per product', 'businesscentralconnector' ),
				),
				'bccentralconnector-generate-mode'
			);
		} else {
			printf(
				'<input type="hidden" name="mode" value="%s" />',
				esc_attr( GroupRegistry::PRICING === $registry ? RuleGenerator::MODE_PRICE : RuleGenerator::MODE_DISCOUNT )
			);
		}

		$this->text( 'factor', __( 'Price factor', 'businesscentralconnector' ), '1', 'bccentralconnector-generate-factor' );
		$this->select( 'rounding', __( 'Rounding', 'businesscentralconnector' ), Rounding::modes(), 'bccentralconnector-generate-rounding' );
		$this->text( 'discount_pct', __( 'Line discount (%)', 'businesscentralconnector' ), '', 'bccentralconnector-generate-discount' );
		$this->text( 'min_quantity', __( 'Minimum quantity', 'businesscentralconnector' ), '0', 'bccentralconnector-generate-minqty' );
	}

	/**
	 * A plain multiple-choice select.
	 *
	 * @param string                $name    Field name.
	 * @param string                $label   Visible label.
	 * @param array<string, string> $options Value => label.
	 * @return void
	 */
	private function multi_select( string $name, string $label, array $options ): void {
		printf(
			'<p class="form-field %1$s"><label for="bccentralconnector-%1$s">%2$s</label><select id="bccentralconnector-%1$s" name="%1$s[]" multiple="multiple" size="4">',
			esc_attr( $name ),
			esc_html( $label )
		);

		foreach ( $options as $value => $option_label ) {
			printf( '<option value="%s">%s</option>', esc_attr( (string) $value ), esc_html( $option_label ) );
		}

		echo '</select></p>';
	}

	/**
	 * A single-choice select.
	 *
	 * @param string                $name      Field name.
	 * @param string                $label     Visible label.
	 * @param array<string, string> $options   Value => label.
	 * @param string                $css_class Extra class on the wrapper.
	 * @return void
	 */
	private function select( string $name, string $label, array $options, string $css_class ): void {
		printf(
			'<p class="form-field %1$s"><label for="bccentralconnector-%2$s">%3$s</label><select id="bccentralconnector-%2$s" name="%2$s">',
			esc_attr( trim( $css_class . ' ' . $name ) ),
			esc_attr( $name ),
			esc_html( $label )
		);

		foreach ( $options as $value => $option_label ) {
			printf( '<option value="%s">%s</option>', esc_attr( (string) $value ), esc_html( $option_label ) );
		}

		echo '</select></p>';
	}

	/**
	 * A labelled text input.
	 *
	 * @param string $name      Field name.
	 * @param string $label     Visible label.
	 * @param string $value     Default value.
	 * @param string $css_class Extra class on the wrapper.
	 * @return void
	 */
	private function text( string $name, string $label, string $value, string $css_class ): void {
		printf(
			'<p class="form-field %1$s"><label for="bccentralconnector-%2$s">%3$s</label><input type="text" id="bccentralconnector-%2$s" name="%2$s" value="%4$s" /></p>',
			esc_attr( trim( $css_class . ' ' . $name ) ),
			esc_attr( $name ),
			esc_html( $label ),
			esc_attr( $value )
		);
	}

	/**
	 * Product categories, as slug => name.
	 *
	 * @return array<string, string>
	 */
	private function category_options(): array {
		$options = array();
		$terms   = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
			)
		);

		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof \WP_Term ) {
				$options[ $term->slug ] = $term->name;
			}
		}

		return $options;
	}

	/**
	 * Discount classes, as code => code.
	 *
	 * @return array<string, string>
	 */
	private function class_options(): array {
		$options = array();

		foreach ( ( new DiscountClassRepository() )->find_all() as $class ) {
			$options[ $class->code ] = '' === $class->name ? $class->code : $class->code . ' — ' . $class->name;
		}

		return $options;
	}

	/**
	 * The rule kinds a copy may be narrowed to.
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
	 * Every other price list, in any status, as id => name.
	 *
	 * @param PriceList $price_list The list being edited.
	 * @return array<string, string>
	 */
	private function list_options( PriceList $price_list ): array {
		$options = array( '' => __( '— Select a price list —', 'businesscentralconnector' ) );

		foreach ( ( new PriceListRepository() )->find_all() as $candidate ) {
			if ( (int) $candidate->id === (int) $price_list->id ) {
				continue;
			}

			$options[ (string) $candidate->id ] = $candidate->name;
		}

		return $options;
	}
}
