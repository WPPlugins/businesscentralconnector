<?php
/**
 * Diagnostic price-resolution endpoint.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Classes\ClassAssignment;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Groups\Membership;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution\Resolution;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution\ResolutionContext;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution\Resolver;

defined( 'ABSPATH' ) || exit;

/**
 * `GET /resolve` — what the engine decides, and why (spec §6.2.6).
 *
 * Read-only by construction: it registers no writable method, and resolution
 * itself stores nothing. It backs the Price preview screen, so it reports every
 * candidate with its reason rather than only the winning price — which is what
 * makes PRC-R-008 through PRC-R-014 checkable from the outside.
 */
final class ResolveController extends Controller {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'resolve';

	/**
	 * The resolution engine.
	 *
	 * @var Resolver
	 */
	private Resolver $resolver;

	/**
	 * Group memberships, for resolving as a named customer.
	 *
	 * @var Membership
	 */
	private Membership $memberships;

	/**
	 * Constructor.
	 *
	 * @param Resolver   $resolver    The resolution engine.
	 * @param Membership $memberships Group memberships.
	 */
	public function __construct( Resolver $resolver, Membership $memberships ) {
		$this->resolver    = $resolver;
		$this->memberships = $memberships;
	}

	/**
	 * Register the route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
			)
		);
	}

	/**
	 * Resolve one line and report the whole decision.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_items( $request ) {
		$product = wc_get_product( (int) $request->get_param( 'product_id' ) );

		if ( ! $product instanceof \WC_Product ) {
			return $this->not_found( __( 'That product does not exist.', 'businesscentralconnector' ) );
		}

		$variation = null;

		if ( 0 !== (int) $request->get_param( 'variation_id' ) ) {
			$variation = wc_get_product( (int) $request->get_param( 'variation_id' ) );

			if ( ! $variation instanceof \WC_Product_Variation || $variation->get_parent_id() !== $product->get_id() ) {
				return $this->not_found( __( 'That variation does not belong to this product.', 'businesscentralconnector' ) );
			}
		}

		$context = $this->context( $request, $product, $variation );

		// Drafts are reported, never applied: the winner always comes from active
		// rules on active lists, whatever `candidate_status` asks to see.
		$resolution = $this->resolver->resolve( $context, 'all' === $request->get_param( 'candidate_status' ) );

		return new \WP_REST_Response( $this->prepare_item( $resolution, $context ) );
	}

	/**
	 * Build the resolution context from the request and the product.
	 *
	 * @param \WP_REST_Request $request   Incoming request.
	 * @param \WC_Product      $product   Parent (or simple) product.
	 * @param \WC_Product|null $variation Variation being priced, when one was named.
	 * @return ResolutionContext
	 */
	private function context( \WP_REST_Request $request, \WC_Product $product, ?\WC_Product $variation ): ResolutionContext {
		$target        = $variation ?? $product;
		$customer_id   = (int) $request->get_param( 'customer_id' );
		$sale_price    = $target->is_on_sale( 'edit' ) ? (string) $target->get_sale_price( 'edit' ) : null;
		$regular_price = (string) $target->get_regular_price( 'edit' );
		$groups        = $this->groups( $request, $customer_id );

		return new ResolutionContext(
			product_id: $product->get_id(),
			variation_id: null === $variation ? 0 : $variation->get_id(),
			// Assignment travels on the product record (spec §6.3), always on the
			// parent: a variation inherits its parent's class.
			discount_class: (string) get_post_meta( $product->get_id(), ClassAssignment::META_KEY, true ),
			customer_id: $customer_id,
			pricing_group: $groups[ GroupRegistry::PRICING->value ],
			line_discount_group: $groups[ GroupRegistry::LINE_DISCOUNT->value ],
			quantity: (string) $request->get_param( 'quantity' ),
			date: $this->date( $request ),
			regular_price: '' === $regular_price ? null : $regular_price,
			sale_price: '' === $sale_price ? null : $sale_price
		);
	}

	/**
	 * The group memberships the shopper competes with, one code per registry.
	 *
	 * A named customer brings their own memberships. Without one, the two group
	 * parameters are the preview's "preview as group", which has no user behind
	 * it — and each is read into its own registry, never merged, so previewing as
	 * pricing group GOLD can no more reach a GOLD line-discount list than a real
	 * shopper could (PRC-AC-018).
	 *
	 * @param \WP_REST_Request $request     Incoming request.
	 * @param int              $customer_id Customer being previewed, 0 for none.
	 * @return array<string, string> Registry value => group code.
	 */
	private function groups( \WP_REST_Request $request, int $customer_id ): array {
		if ( 0 !== $customer_id ) {
			return $this->memberships->all( $customer_id );
		}

		return array(
			GroupRegistry::PRICING->value       => trim( (string) $request->get_param( 'pricing_group' ) ),
			GroupRegistry::LINE_DISCOUNT->value => trim( (string) $request->get_param( 'line_discount_group' ) ),
		);
	}

	/**
	 * The date windows are evaluated against, in the store's timezone.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return string
	 */
	private function date( \WP_REST_Request $request ): string {
		$date = (string) $request->get_param( 'date' );

		return '' === $date ? wp_date( 'Y-m-d' ) : $date;
	}

	/**
	 * Shape the resolution for the response, rounded to the store's decimals.
	 *
	 * This is the edge implementation plan D-7 names: the engine compared at full
	 * precision, and money becomes display-precision exactly once, here.
	 *
	 * @param Resolution        $resolution Engine result.
	 * @param ResolutionContext $context    Context it resolved.
	 * @return array<string, mixed>
	 */
	private function prepare_item( Resolution $resolution, ResolutionContext $context ): array {
		$item = $resolution->to_array();

		foreach ( array( 'unit_price', 'net_price', 'displayed_price' ) as $field ) {
			$item[ $field ] = $this->money( $item[ $field ] );
		}

		$item['candidates'] = array_map(
			function ( array $candidate ): array {
				$candidate['net'] = null === $candidate['net'] ? null : $this->money( (string) $candidate['net'] );

				return $candidate;
			},
			$item['candidates']
		);

		$item['context'] = array(
			'product_id'          => $context->product_id,
			'variation_id'        => $context->variation_id,
			'quantity'            => $context->quantity,
			'date'                => $context->date,
			'pricing_group'       => $context->pricing_group,
			'line_discount_group' => $context->line_discount_group,
			'discount_class'      => $context->discount_class,
			'regular_price'       => null === $context->regular_price ? null : $this->money( $context->regular_price ),
			'sale_price'          => null === $context->sale_price ? null : $this->money( $context->sale_price ),
		);

		return $item;
	}

	/**
	 * Round a stored amount to the store's price decimals.
	 *
	 * @param string $value Amount at storage precision.
	 * @return string
	 */
	private function money( string $value ): string {
		return (string) wc_format_decimal( $value, wc_get_price_decimals() );
	}

	/**
	 * The arguments the endpoint accepts.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_collection_params() {
		return array(
			'product_id'          => array(
				'description'       => __( 'Product to price.', 'businesscentralconnector' ),
				'type'              => 'integer',
				'required'          => true,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'variation_id'        => array(
				'description'       => __( 'Variation to price, when the product is variable.', 'businesscentralconnector' ),
				'type'              => 'integer',
				'default'           => 0,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'customer_id'         => array(
				'description'       => __( 'Customer to resolve for; omit to resolve as a guest.', 'businesscentralconnector' ),
				'type'              => 'integer',
				'default'           => 0,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'pricing_group'       => array(
				'description'       => __( 'Resolve as an unnamed member of this pricing group; ignored when a customer is named.', 'businesscentralconnector' ),
				'type'              => 'string',
				'default'           => '',
				'maxLength'         => 20,
				'validate_callback' => 'rest_validate_request_arg',
			),
			'line_discount_group' => array(
				'description'       => __( 'Resolve as an unnamed member of this line discount group; ignored when a customer is named.', 'businesscentralconnector' ),
				'type'              => 'string',
				'default'           => '',
				'maxLength'         => 20,
				'validate_callback' => 'rest_validate_request_arg',
			),
			// Quantity and date are compared, never stored, and a malformed one
			// fails quietly rather than loudly: "12,5" casts to 12 and "01/02/2026"
			// compares lexically against the Y-m-d window columns, so either would
			// hand the caller a plausible wrong answer. Shape enforced here.
			'quantity'            => array(
				'description'       => __( 'Quantity being priced.', 'businesscentralconnector' ),
				'type'              => 'string',
				'default'           => '1',
				'pattern'           => '^\\d+(\\.\\d+)?$',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'date'                => array(
				'description'       => __( 'Date to evaluate rule windows against (Y-m-d), in the store timezone.', 'businesscentralconnector' ),
				'type'              => 'string',
				'default'           => '',
				'pattern'           => '^(\\d{4}-\\d{2}-\\d{2})?$',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'candidate_status'    => array(
				'description'       => __( 'Report draft and inactive rules too, annotated as "would apply if activated".', 'businesscentralconnector' ),
				'type'              => 'string',
				'default'           => 'active',
				'enum'              => array( 'active', 'all' ),
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/**
	 * This endpoint writes nothing, so it declares no writable fields.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function field_args(): array {
		return array();
	}
}
