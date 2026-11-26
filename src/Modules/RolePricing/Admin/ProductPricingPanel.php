<?php
/**
 * The read-only B2B Pricing panel on the product editor.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Admin;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Classes\ClassAssignment;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceRule;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\TargetType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceListRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceRuleRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\Settings;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Support\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * "Which rules price this product?", answered where the question is asked
 * (PRC-R-037).
 *
 * A filtered read and nothing more: the panel changes no data, adds no column,
 * and offers no control except the link into Price preview. Everything it shows
 * is authored on the Pricing screens, so every row links to the list that owns
 * it rather than repeating that screen's editing here.
 *
 * Only **active** rules appear (AC-073). A draft rule prices nobody, so showing
 * one would answer "why does this sell at that price?" with a rule that has no
 * bearing on the answer. The four kinds that do bear on it — the product's own
 * rules, its variations', its discount class's, and the all-products rules —
 * come back in one repository call, since the duplicate checker already asks
 * the table exactly that question.
 */
final class ProductPricingPanel {

	/**
	 * The product-data tab key.
	 *
	 * @var string
	 */
	private const TAB = 'bccentralconnector_pricing';

	/**
	 * Price-rule reads.
	 *
	 * @var PriceRuleRepository|null
	 */
	private ?PriceRuleRepository $rules;

	/**
	 * Price-list reads, for naming and linking a rule's owning list.
	 *
	 * @var PriceListRepository|null
	 */
	private ?PriceListRepository $lists;

	/**
	 * Owning lists already read, keyed by id.
	 *
	 * Several rules on one product routinely share a list, and the panel names
	 * the list on every row; memoizing keeps that a read per list rather than a
	 * read per row.
	 *
	 * @var array<int, \Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceList|null>
	 */
	private array $list_memo = array();

	/**
	 * Constructor.
	 *
	 * @param PriceRuleRepository|null $rules Rule reads; built on demand when null.
	 * @param PriceListRepository|null $lists List reads; built on demand when null.
	 */
	public function __construct( ?PriceRuleRepository $rules = null, ?PriceListRepository $lists = null ) {
		$this->rules = $rules;
		$this->lists = $lists;
	}

	/**
	 * Wire the product-data box.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'add_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render' ) );
	}

	/**
	 * Add the B2B Pricing tab to the product data box.
	 *
	 * @param array<string, array<string, mixed>> $tabs Product-data tabs.
	 * @return array<string, array<string, mixed>>
	 */
	public function add_tab( $tabs ) {
		if ( ! is_array( $tabs ) || ! self::available() ) {
			return $tabs;
		}

		$tabs[ self::TAB ] = array(
			'label'    => __( 'B2B Pricing', 'businesscentralconnector' ),
			'target'   => 'bccentralconnector_pricing_product_data',
			'class'    => array(),
			'priority' => 90,
		);

		return $tabs;
	}

	/**
	 * Render the panel for the product being edited.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! self::available() ) {
			return;
		}

		$product = wc_get_product( get_the_ID() );

		echo '<div id="bccentralconnector_pricing_product_data" class="panel woocommerce_options_panel hidden">';

		if ( ! $product instanceof \WC_Product ) {
			echo '</div>';

			return;
		}

		$this->render_rules( $this->rules_for( $product ) );
		$this->render_preview_link( $product );

		echo '</div>';
	}

	/**
	 * Whether the panel belongs on this request at all.
	 *
	 * Checked at hook time, not at registration: the master switch must take
	 * effect on the next load, not the next restart. It goes off with the
	 * Pricing screens rather than staying behind with the discount-class field —
	 * every row links into a list editor those screens own, so a panel that
	 * outlived them would be a page of dead links (PRC-R-026). The class field
	 * itself is data entry and keeps working; this is a report about it.
	 *
	 * @return bool
	 */
	private static function available(): bool {
		return Settings::module_enabled() && Capabilities::can_manage_pricing();
	}

	/**
	 * The active rules pricing a product, its own first and its variations' last.
	 *
	 * Grouping is the ordering: a variation rule belongs to this product, but it
	 * prices one child of it, so it reads below the rules that price the whole
	 * product rather than interleaved with them.
	 *
	 * @param \WC_Product $product Product being edited.
	 * @return PriceRule[]
	 */
	public function rules_for( \WC_Product $product ): array {
		$code    = ClassAssignment::code_for( $product );
		$targets = array_merge( array( $product->get_id() ), array_map( 'intval', $product->get_children() ) );

		$rules = $this->rules()->find_active_for(
			$targets,
			'' === $code ? array() : array( $code ),
			true
		);

		usort(
			$rules,
			static function ( PriceRule $a, PriceRule $b ): int {
				$rank = static fn( PriceRule $rule ): int => TargetType::VARIATION === $rule->target_type ? 1 : 0;

				return array( $rank( $a ), (int) $a->id ) <=> array( $rank( $b ), (int) $b->id );
			}
		);

		return $rules;
	}

	/**
	 * Render the rules table, or the empty state.
	 *
	 * @param PriceRule[] $rules Active rules pricing the product.
	 * @return void
	 */
	private function render_rules( array $rules ): void {
		if ( array() === $rules ) {
			echo '<p class="bccentralconnector-product-panel__empty">' . esc_html__( 'No active price rules apply to this product.', 'businesscentralconnector' ) . '</p>';

			return;
		}

		echo '<table class="wp-list-table widefat striped bccentralconnector-product-panel">';
		echo '<thead><tr>';

		foreach ( array(
			__( 'Price list', 'businesscentralconnector' ),
			__( 'Applies to', 'businesscentralconnector' ),
			__( 'Prices', 'businesscentralconnector' ),
			__( 'Amounts', 'businesscentralconnector' ),
			__( 'Conditions', 'businesscentralconnector' ),
		) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}

		echo '</tr></thead><tbody>';

		foreach ( $rules as $rule ) {
			$this->render_row( $rule );
		}

		echo '</tbody></table>';
	}

	/**
	 * Render one rule as a row.
	 *
	 * @param PriceRule $rule Active rule.
	 * @return void
	 */
	private function render_row( PriceRule $rule ): void {
		$price_list = $this->owning_list( $rule->list_id );

		echo '<tr>';

		printf(
			'<td><a href="%s">%s</a></td>',
			esc_url(
				Menu::url(
					array(
						'action' => 'edit',
						'list'   => (string) $rule->list_id,
					)
				)
			),
			esc_html(
				null === $price_list
					/* translators: %d: price list id. */
					? sprintf( __( 'List #%d', 'businesscentralconnector' ), $rule->list_id )
					: $price_list->name
			)
		);

		printf(
			'<td>%s</td>',
			esc_html(
				null === $price_list
					? __( 'Unknown', 'businesscentralconnector' )
					: PriceListsScreen::audience_label( $price_list->audience_type, $price_list->audience_value )
			)
		);

		printf( '<td>%s</td>', esc_html( self::target_label( $rule ) ) );
		printf( '<td>%s</td>', wp_kses_post( self::amounts_label( $rule ) ) );
		printf( '<td>%s</td>', esc_html( self::conditions_label( $rule ) ) );

		echo '</tr>';
	}

	/**
	 * Render the link that opens Price preview on this product.
	 *
	 * @param \WC_Product $product Product being edited.
	 * @return void
	 */
	private function render_preview_link( \WC_Product $product ): void {
		printf(
			'<p class="bccentralconnector-product-panel__preview"><a href="%s">%s</a></p>',
			esc_url(
				Menu::url(
					array(
						'tab'        => Menu::TAB_PRICE_PREVIEW,
						'product_id' => (string) $product->get_id(),
					)
				)
			),
			esc_html__( "Preview this product's price", 'businesscentralconnector' )
		);
	}

	/**
	 * What a rule prices, from this product's point of view.
	 *
	 * A variation names its own id because the panel lists the parent's and its
	 * children's rules together, and "which variation?" is then the only thing
	 * separating two otherwise identical rows.
	 *
	 * @param PriceRule $rule Active rule.
	 * @return string
	 */
	private static function target_label( PriceRule $rule ): string {
		switch ( $rule->target_type ) {
			case TargetType::VARIATION:
				$variation = wc_get_product( $rule->target_id );

				return $variation instanceof \WC_Product
					? sprintf(
						/* translators: 1: variation name, 2: variation id. */
						__( 'Variation: %1$s (#%2$d)', 'businesscentralconnector' ),
						$variation->get_name(),
						$rule->target_id
					)
					/* translators: %d: variation id. */
					: sprintf( __( 'Variation #%d', 'businesscentralconnector' ), $rule->target_id );
			case TargetType::DISCOUNT_CLASS:
				/* translators: %s: discount-class code. */
				return sprintf( __( 'Discount class: %s', 'businesscentralconnector' ), $rule->discount_class );
			case TargetType::ALL_PRODUCTS:
				return __( 'All products', 'businesscentralconnector' );
			default:
				return __( 'This product', 'businesscentralconnector' );
		}
	}

	/**
	 * A rule's amounts, as the store would read them.
	 *
	 * Both amounts show when the rule carries both: a `both` rule sets a price
	 * *and* permits a discount off it, and dropping either half would misreport
	 * what the shopper pays.
	 *
	 * @param PriceRule $rule Active rule.
	 * @return string Escaped HTML.
	 */
	private static function amounts_label( PriceRule $rule ): string {
		$parts = array();

		if ( null !== $rule->unit_price && '' !== $rule->unit_price ) {
			$parts[] = wc_price( (float) $rule->unit_price );
		}

		if ( null !== $rule->line_discount_pct && '' !== $rule->line_discount_pct ) {
			$parts[] = esc_html(
				sprintf(
					/* translators: %s: discount percentage. */
					__( '%s%% off', 'businesscentralconnector' ),
					rtrim( rtrim( number_format( (float) $rule->line_discount_pct, 2, '.', '' ), '0' ), '.' )
				)
			);
		}

		return array() === $parts ? esc_html( '—' ) : implode( ', ', $parts );
	}

	/**
	 * A rule's conditions: the minimum quantity and the date window.
	 *
	 * @param PriceRule $rule Active rule.
	 * @return string
	 */
	private static function conditions_label( PriceRule $rule ): string {
		$parts = array();

		if ( (float) $rule->min_quantity > 1 ) {
			$parts[] = sprintf(
				/* translators: %s: minimum quantity. */
				__( 'From %s units', 'businesscentralconnector' ),
				(string) (int) $rule->min_quantity
			);
		}

		if ( null !== $rule->date_start || null !== $rule->date_end ) {
			$parts[] = sprintf(
				/* translators: 1: start date or an em dash, 2: end date or an em dash. */
				__( '%1$s to %2$s', 'businesscentralconnector' ),
				$rule->date_start ?? '—',
				$rule->date_end ?? '—'
			);
		}

		if ( ! $rule->allow_line_discount ) {
			$parts[] = __( 'No line discount', 'businesscentralconnector' );
		}

		return array() === $parts ? '—' : implode( ' · ', $parts );
	}

	/**
	 * The list owning a rule, read once per list.
	 *
	 * @param int $list_id Owning list id.
	 * @return \Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceList|null
	 */
	private function owning_list( int $list_id ): ?\Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceList {
		if ( ! array_key_exists( $list_id, $this->list_memo ) ) {
			$this->list_memo[ $list_id ] = $this->lists()->find( $list_id );
		}

		return $this->list_memo[ $list_id ];
	}

	/**
	 * Rule reads, built on first use.
	 *
	 * Deferred so {@see self::register()}, which runs on every admin request,
	 * touches no `$wpdb`.
	 *
	 * @return PriceRuleRepository
	 */
	private function rules(): PriceRuleRepository {
		if ( null === $this->rules ) {
			$this->rules = new PriceRuleRepository();
		}

		return $this->rules;
	}

	/**
	 * List reads, built on first use.
	 *
	 * @return PriceListRepository
	 */
	private function lists(): PriceListRepository {
		if ( null === $this->lists ) {
			$this->lists = new PriceListRepository();
		}

		return $this->lists;
	}
}
