<?php
/**
 * Storefront price resolution (§6.2 wiring).
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Storefront;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Cache\CacheGeneration;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Cache\ResolvedPriceCache;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\CandidateRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution\Resolution;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Classes\ClassAssignment;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Groups\Membership;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution\ResolutionContext;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution\Resolver;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest\Bootstrap;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Feeds resolved prices into the price a shopper actually sees.
 *
 * WooCommerce reads a product's price, regular price, sale price and sale flag
 * through getter filters; hooking them is what makes the shop loop, the product
 * page and — because the Store API reads the same getters — block carts show the
 * resolved price with no separate code path. The engine, the cache and the
 * styling live in their own classes; this is the seam that connects them to
 * WooCommerce.
 *
 * Two things keep it honest. Resolution runs only in scope (PRC-R-018), so a
 * catalog API read or a CSV export sees the stored price. And a reentrancy guard
 * stops the getters recursing: building the context reads the product's own
 * regular and sale prices, which flow back through these same filters, so while
 * a context is being built the filters return the stored value untouched.
 *
 * Variable *parents* are skipped: their displayed range is the minimum of their
 * variations' prices, and each variation resolves on its own through these
 * filters (cached per shopper by {@see VariationPrices}). Resolving the parent
 * as a single line would clobber that range.
 */
final class PriceFilters {

	/**
	 * The resolution engine, built on first use.
	 *
	 * @var Resolver|null
	 */
	private ?Resolver $resolver;

	/**
	 * Candidate lookup, for the "are there any rules at all" short-circuit.
	 *
	 * @var CandidateRepository|null
	 */
	private ?CandidateRepository $candidates = null;

	/**
	 * Per-request resolved-price memo.
	 *
	 * @var ResolvedPriceCache
	 */
	private ResolvedPriceCache $cache;

	/**
	 * Whether a context is currently being built.
	 *
	 * While true the getter filters pass the stored value straight through, so
	 * reading the product's own prices to build a context cannot recurse.
	 *
	 * @var bool
	 */
	private bool $resolving = false;

	/**
	 * Cart lines priced this request, keyed by product object id.
	 *
	 * While a line is in this set the getter filters pass its stored value
	 * through: {@see CartPricing} has already resolved it at the cart quantity
	 * and called `set_price()`, so re-resolving it here — always at quantity one —
	 * would silently drop the quantity tier. Reset at the start of every totals
	 * run so a quantity change within the same request re-prices cleanly.
	 *
	 * @var array<int, true>
	 */
	private array $cart_priced = array();

	/**
	 * Constructor.
	 *
	 * @param ResolvedPriceCache|null $cache    Shared per-request memo; a fresh one by default.
	 * @param Resolver|null           $resolver The engine; built lazily from the module's composition root when omitted.
	 */
	public function __construct( ?ResolvedPriceCache $cache = null, ?Resolver $resolver = null ) {
		$this->cache    = $cache ?? new ResolvedPriceCache();
		$this->resolver = $resolver;
	}

	/**
	 * Wire the storefront price filters.
	 *
	 * @return void
	 */
	public function register(): void {
		foreach ( array( 'product', 'product_variation' ) as $type ) {
			add_filter( "woocommerce_{$type}_get_price", array( $this, 'filter_price' ), 10, 2 );
			add_filter( "woocommerce_{$type}_get_regular_price", array( $this, 'filter_regular_price' ), 10, 2 );
			add_filter( "woocommerce_{$type}_get_sale_price", array( $this, 'filter_sale_price' ), 10, 2 );
		}

		add_filter( 'woocommerce_product_is_on_sale', array( $this, 'filter_on_sale' ), 10, 2 );

		// "Regular price with savings" draws a strikethrough WooCommerce would not:
		// it renders one only for a product it considers on sale, and this mode
		// keeps that flag false (D28).
		add_filter( 'woocommerce_get_price_html', array( $this, 'filter_price_html' ), 10, 2 );

		// A variable product's price *range* is read in the 'edit' context, which
		// bypasses the getters above by design; WooCommerce exposes these dedicated
		// filters for altering it, so the range reflects resolved prices too.
		add_filter( 'woocommerce_variation_prices_price', array( $this, 'filter_variation_price' ), 10, 2 );
		add_filter( 'woocommerce_variation_prices_regular_price', array( $this, 'filter_variation_regular_price' ), 10, 2 );
		add_filter( 'woocommerce_variation_prices_sale_price', array( $this, 'filter_variation_sale_price' ), 10, 2 );
	}

	/**
	 * Replace the price with the resolved one.
	 *
	 * @param mixed $price   Stored price.
	 * @param mixed $product The product being priced.
	 * @return mixed
	 */
	public function filter_price( $price, $product ) {
		$facets = $this->facets( $product );

		return null === $facets ? $price : $facets['price'];
	}

	/**
	 * Present the regular price so a plain rule price shows no strikethrough.
	 *
	 * @param mixed $price   Stored regular price.
	 * @param mixed $product The product being priced.
	 * @return mixed
	 */
	public function filter_regular_price( $price, $product ) {
		$facets = $this->facets( $product );

		return null === $facets ? $price : $facets['regular'];
	}

	/**
	 * Present the sale price — empty for a plain rule price, set on a native sale.
	 *
	 * @param mixed $price   Stored sale price.
	 * @param mixed $product The product being priced.
	 * @return mixed
	 */
	public function filter_sale_price( $price, $product ) {
		$facets = $this->facets( $product );

		return null === $facets ? $price : $facets['sale'];
	}

	/**
	 * Flag on sale only on a native-sale fallback (or when the store opts in).
	 *
	 * @param mixed $on_sale Whether WooCommerce considers the product on sale.
	 * @param mixed $product The product being priced.
	 * @return mixed
	 */
	public function filter_on_sale( $on_sale, $product ) {
		$facets = $this->facets( $product );

		return null === $facets ? $on_sale : $facets['on_sale'];
	}

	/**
	 * Replace one variation's price in the range computation.
	 *
	 * @param mixed $price     The variation's stored price.
	 * @param mixed $variation The variation being priced.
	 * @return mixed
	 */
	public function filter_variation_price( $price, $variation ) {
		$facets = $this->facets( $variation );

		return null === $facets ? $price : $facets['price'];
	}

	/**
	 * Present one variation's regular price in the range computation.
	 *
	 * @param mixed $price     The variation's stored regular price.
	 * @param mixed $variation The variation being priced.
	 * @return mixed
	 */
	public function filter_variation_regular_price( $price, $variation ) {
		$facets = $this->facets( $variation );

		return null === $facets ? $price : $facets['regular'];
	}

	/**
	 * Present one variation's sale price in the range computation.
	 *
	 * @param mixed $price     The variation's stored sale price.
	 * @param mixed $variation The variation being priced.
	 * @return mixed
	 */
	public function filter_variation_sale_price( $price, $variation ) {
		$facets = $this->facets( $variation );

		return null === $facets ? $price : $facets['sale'];
	}

	/**
	 * The rounded price facets to present this product as, or null to pass through.
	 *
	 * @param mixed  $product  The product being priced.
	 * @param string $quantity Quantity to resolve at; one for catalog display, the line quantity in the cart.
	 * @return array{price: string, regular: string, sale: string, on_sale: bool}|null
	 */
	private function facets( $product, string $quantity = '1' ): ?array {
		if ( $this->resolving || ! $product instanceof \WC_Product || $product->is_type( 'variable' ) ) {
			return null;
		}

		// The cart already resolved this exact line at its quantity and set the
		// price; the stored value stands rather than being re-resolved at one.
		if ( isset( $this->cart_priced[ spl_object_id( $product ) ] ) ) {
			return null;
		}

		// A rule-free store pays no penalty: no rules means nothing to resolve, so
		// its prices are stock WooCommerce, byte for byte (PRC-R-016).
		if ( ! ResolutionScope::in_scope() || ! $this->repository()->has_active_rules() ) {
			return null;
		}

		$this->resolving = true;

		try {
			$context    = $this->context( $product, $quantity );
			$resolution = $this->resolve( $context );
		} finally {
			$this->resolving = false;
		}

		// Nothing a rule did changed this line's price — or there was no price to
		// resolve at all — so WooCommerce's own price (and formatting) stands
		// untouched (PRC-R-009). A native sale with no rule is stock behaviour too.
		if ( $resolution->is_pass_through() ) {
			return null;
		}

		$present = PriceDisplay::present( $resolution, $context->regular_price, Settings::rule_price_display(), $context->sale_price );

		return array(
			'price'   => $this->round( $present['price'] ),
			'regular' => '' === $present['regular'] ? '' : $this->round( $present['regular'] ),
			'sale'    => '' === $present['sale'] ? '' : $this->round( $present['sale'] ),
			'on_sale' => $present['on_sale'],
		);
	}

	/**
	 * Resolve one context through the shared per-request memo.
	 *
	 * @param ResolutionContext $context What is being priced, for whom.
	 * @return Resolution
	 */
	private function resolve( ResolutionContext $context ): Resolution {
		return $this->cache->remember(
			$context,
			CacheGeneration::current(),
			fn(): Resolution => $this->resolver()->resolve( $context )
		);
	}

	/**
	 * Build the resolution context for the current shopper and product.
	 *
	 * Called with the reentrancy guard held, so the product's own price reads
	 * return the stored values rather than recursing through these filters.
	 *
	 * @param \WC_Product $product  The product being priced (simple or a variation).
	 * @param string      $quantity Quantity to price at.
	 * @return ResolutionContext
	 */
	private function context( \WC_Product $product, string $quantity = '1' ): ResolutionContext {
		$customer_id = (int) wp_get_current_user()->ID;
		$groups      = self::memberships( $customer_id );

		$is_variation = $product->is_type( 'variation' );
		$product_id   = $is_variation ? $product->get_parent_id() : $product->get_id();
		$variation_id = $is_variation ? $product->get_id() : 0;

		$regular = (string) $product->get_regular_price();
		$sale    = $product->is_on_sale() ? (string) $product->get_sale_price() : '';

		return new ResolutionContext(
			product_id: $product_id,
			variation_id: $variation_id,
			// The class lives on the parent: a variation inherits its parent's.
			discount_class: (string) get_post_meta( $product_id, ClassAssignment::META_KEY, true ),
			customer_id: $customer_id,
			pricing_group: $groups[ GroupRegistry::PRICING->value ],
			line_discount_group: $groups[ GroupRegistry::LINE_DISCOUNT->value ],
			quantity: '' === $quantity ? '1' : $quantity,
			date: wp_date( 'Y-m-d' ),
			regular_price: '' === $regular ? null : $regular,
			sale_price: '' === $sale ? null : $sale
		);
	}

	/**
	 * The shopper's group codes, one per registry (PRC-R-029).
	 *
	 * Static and shared: {@see VariationPrices} folds the same two codes into its
	 * cache salt, and the two must read them the same way or a shopper could
	 * share a cached variation range with someone in another group.
	 *
	 * @param int $customer_id Shopper's user id, 0 for a guest.
	 * @return array<string, string> Registry value => group code, empty where none.
	 */
	public static function memberships( int $customer_id ): array {
		return ( new Membership() )->all( $customer_id );
	}

	/**
	 * Draw the "You save" strikethrough the savings display mode asks for (D28).
	 *
	 * Only this mode needs it: plain shows one price, and sale styling flips the
	 * runtime on-sale flag, which makes WooCommerce draw the strikethrough itself.
	 *
	 * A variable product keeps WooCommerce's own range and gains the note alone,
	 * quantified "up to" — its variations save different amounts, and a single
	 * struck-through range would have to invent a regular price the product does
	 * not have.
	 *
	 * @param mixed $html    The price HTML WooCommerce built.
	 * @param mixed $product The product being rendered.
	 * @return mixed
	 */
	public function filter_price_html( $html, $product ) {
		if ( PriceDisplay::MODE_SAVINGS !== Settings::rule_price_display() || ! $product instanceof \WC_Product ) {
			return $html;
		}

		// The same short-circuit {@see self::facets()} applies, hoisted here so the
		// variable branch below is gated by it too: out of scope, or with no rule
		// to resolve, a savings note would be claiming a saving this module did not
		// make — WooCommerce's own price stands, byte for byte (PRC-R-016/R-018).
		if ( ! ResolutionScope::in_scope() || ! $this->repository()->has_active_rules() ) {
			return $html;
		}

		if ( $product instanceof \WC_Product_Variable ) {
			$percent = $this->best_variation_saving( $product );

			return 0.0 === $percent ? $html : $html . ' ' . self::savings_note( $percent, true );
		}

		$facets = $this->facets( $product );

		if ( null === $facets ) {
			return $html;
		}

		$percent = PriceDisplay::savings_percent( $facets['price'], $facets['regular'] );

		if ( 0.0 === $percent ) {
			return $html;
		}

		return wc_format_sale_price(
			(string) wc_get_price_to_display( $product, array( 'price' => $facets['regular'] ) ),
			(string) wc_get_price_to_display( $product, array( 'price' => $facets['price'] ) )
		) . $product->get_price_suffix() . ' ' . self::savings_note( $percent, false );
	}

	/**
	 * The quantity tiers this shopper can reach on this product (PRC-R-038).
	 *
	 * One entry per distinct minimum quantity in the shopper's own candidate set,
	 * each carrying the price the engine resolves at that quantity — so the table
	 * can never disagree with the cart. Resolution runs through the same context,
	 * engine and per-request memo as the displayed price, which is why the table
	 * adds no cache surface of its own.
	 *
	 * Returns nothing unless at least two tiers survive: a ladder with one rung is
	 * the price the shopper is already looking at. A tier that resolves to the
	 * price of the tier below it is dropped — a rule can contribute a minimum
	 * quantity and still lose at it (an expired window, a better rule at the same
	 * quantity), and a row repeating the one above it reads as a bug.
	 *
	 * @param \WC_Product $product The product being viewed (simple or a variation).
	 * @return array<int, array{min_quantity: string, price: string}> Ascending by quantity.
	 */
	public function quantity_tiers( \WC_Product $product ): array {
		if ( $this->resolving || $product->is_type( 'variable' ) ) {
			return array();
		}

		if ( ! ResolutionScope::in_scope() || ! $this->repository()->has_active_rules() ) {
			return array();
		}

		$this->resolving = true;
		$tiers           = array();

		try {
			$quantities = $this->tier_quantities( $this->context( $product ) );

			if ( count( $quantities ) < 2 ) {
				return array();
			}

			$previous = null;

			foreach ( $quantities as $quantity ) {
				$resolution = $this->resolve( $this->context( $product, $quantity ) );

				if ( ! $resolution->is_priced ) {
					continue;
				}

				$price = $this->round( $resolution->displayed_price );

				if ( $price === $previous ) {
					continue;
				}

				$tiers[]  = array(
					'min_quantity' => $quantity,
					'price'        => $price,
				);
				$previous = $price;
			}
		} finally {
			$this->resolving = false;
		}

		return count( $tiers ) < 2 ? array() : $tiers;
	}

	/**
	 * The distinct minimum quantities the shopper's candidates define, ascending.
	 *
	 * Read off the diagnostic report of one resolution rather than queried again:
	 * that report already lists every candidate the query found for this shopper
	 * and this product, which is the "shopper's own candidate set" PRC-R-038 names.
	 * A minimum below one is a tier of one — nobody buys a fraction of a rung.
	 *
	 * @param ResolutionContext $context Context at quantity one.
	 * @return string[] Quantities as decimal strings.
	 */
	private function tier_quantities( ResolutionContext $context ): array {
		$quantities = array();

		foreach ( $this->resolve( $context )->candidates as $candidate ) {
			$quantity = max( 1.0, (float) ( $candidate['min_quantity'] ?? 1 ) );

			$quantities[ (string) $quantity ] = $quantity;
		}

		sort( $quantities );

		return array_map( static fn( float $quantity ): string => (string) $quantity, $quantities );
	}

	/**
	 * The largest saving any of a variable product's variations offers, as a percent.
	 *
	 * Counts only the savings this module made. WooCommerce's own range already
	 * strikes a natively discounted variation through, and it marks one by giving
	 * it a sale price equal to its price — a variation that is *not* on sale has
	 * its sale price rewritten to its regular price by
	 * `WC_Product_Variable_Data_Store_CPT::read_price_data()`, which is also what
	 * a rule-priced variation ends up with, because savings mode exposes no sale
	 * price. So "sale equals price" is exactly the native sales, and skipping them
	 * is what stops the note reading "You save up to 20%" over a seasonal sale.
	 *
	 * @param \WC_Product_Variable $product The variable parent.
	 * @return float
	 */
	private function best_variation_saving( \WC_Product_Variable $product ): float {
		$prices = $product->get_variation_prices( true );
		$best   = 0.0;

		foreach ( (array) ( $prices['price'] ?? array() ) as $variation_id => $price ) {
			if ( (string) ( $prices['sale_price'][ $variation_id ] ?? '' ) === (string) $price ) {
				continue;
			}

			$regular = (string) ( $prices['regular_price'][ $variation_id ] ?? '' );
			$best    = max( $best, PriceDisplay::savings_percent( (string) $price, $regular ) );
		}

		return $best;
	}

	/**
	 * The "You save 20%" note beside a savings-mode price.
	 *
	 * @param float $percent  Saving as a percentage.
	 * @param bool  $is_range Whether the note describes a range, which saves "up to".
	 * @return string
	 */
	private static function savings_note( float $percent, bool $is_range ): string {
		$formatted = wc_format_decimal( $percent, 2, true ) . '%';

		$note = $is_range
			/* translators: %s: the largest percentage any variation saves, e.g. "20%". */
			? sprintf( __( 'You save up to %s', 'businesscentralconnector' ), $formatted )
			/* translators: %s: percentage saved off the regular price, e.g. "20%". */
			: sprintf( __( 'You save %s', 'businesscentralconnector' ), $formatted );

		return '<small class="bccentralconnector-savings">' . esc_html( $note ) . '</small>';
	}

	/**
	 * Price one cart line at its quantity, so quantity tiers take effect (PRC-R-015).
	 *
	 * Resolves through the same engine, cache and scope guard as catalog display,
	 * then writes the result onto the line's product with `set_price()` and records
	 * the line so {@see facets()} leaves it alone for the rest of the totals run.
	 * A pass-through resolution (rule-free, or a price no rule touched) leaves the
	 * stored line untouched, exactly as on the catalog.
	 *
	 * @param \WC_Product $product  The cart line's product.
	 * @param string      $quantity The cart line quantity.
	 * @return void
	 */
	public function price_cart_line( \WC_Product $product, string $quantity ): void {
		$facets = $this->facets( $product, '' === $quantity ? '1' : $quantity );

		if ( null === $facets ) {
			return;
		}

		$product->set_price( $facets['price'] );
		$this->cart_priced[ spl_object_id( $product ) ] = true;
	}

	/**
	 * Forget the lines priced on the previous totals run.
	 *
	 * Called at the start of each run so a quantity change within the same request
	 * re-resolves at the new quantity rather than reusing the last run's price.
	 *
	 * @return void
	 */
	public function reset_cart_pricing(): void {
		$this->cart_priced = array();
	}

	/**
	 * Round a resolved amount to the store's display decimals (plan D-7's edge).
	 *
	 * @param string $value Amount at storage precision.
	 * @return string
	 */
	private function round( string $value ): string {
		return (string) wc_format_decimal( $value, wc_get_price_decimals() );
	}

	/**
	 * The resolution engine, built once from the module's composition root.
	 *
	 * @return Resolver
	 */
	private function resolver(): Resolver {
		if ( null === $this->resolver ) {
			$this->resolver = Bootstrap::resolver();
		}

		return $this->resolver;
	}

	/**
	 * The candidate repository, built once, for the has-any-rules short-circuit.
	 *
	 * @return CandidateRepository
	 */
	private function repository(): CandidateRepository {
		if ( null === $this->candidates ) {
			$this->candidates = new CandidateRepository();
		}

		return $this->candidates;
	}
}
