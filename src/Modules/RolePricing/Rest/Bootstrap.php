<?php
/**
 * B2B Pricing REST entry point.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Groups\Membership;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Lifecycle\ListLifecycle;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\CandidateRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\CustomerGroupRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\DiscountClassRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceListRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceRuleRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution\CandidateFilter;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution\DiscountSelector;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution\PriceSelector;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Resolution\Resolver;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\Settings;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\DuplicateChecker;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\ListValidator;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\RuleValidator;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the module's REST namespace and engages its authentication.
 *
 * There is exactly one write path for pricing data: this API. The admin screens
 * are clients of it, authenticated by the admin session; integrators call it
 * with WooCommerce keys (spec §5.4). This class is also the module's
 * composition root for that path — controllers are handed their collaborators
 * here and never construct their own.
 */
final class Bootstrap {

	/**
	 * REST namespace every pricing route lives under.
	 *
	 * @var string
	 */
	public const REST_NAMESPACE = 'bccentralconnector/v1';

	/**
	 * Wire the REST layer.
	 *
	 * @return void
	 */
	public function register(): void {
		AuthShim::register();

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );

		// WooCommerce's own customers and products endpoints carry a customer's
		// groups and a product's class as meta (PRC-R-042). Their hooks check the
		// master switch when they fire, like the routes above.
		( new WcCustomersMeta( new Membership() ) )->register();
		( new WcProductsMeta() )->register();
	}

	/**
	 * Build and register every controller.
	 *
	 * Construction is deferred to `rest_api_init` so a request that never
	 * touches the API pays for none of it.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		// Master switch off: the namespace does not exist, so an integrator's push
		// 404s loudly instead of writing rows nothing will ever read (PRC-R-026).
		if ( ! Settings::module_enabled() ) {
			return;
		}

		foreach ( $this->controllers() as $controller ) {
			$controller->register_routes();
		}
	}

	/**
	 * The module's controllers, with their dependencies resolved.
	 *
	 * @return Controller[]
	 */
	private function controllers(): array {
		$lists     = new PriceListRepository();
		$rules     = new PriceRuleRepository();
		$lifecycle = new ListLifecycle( $lists, $rules, new DuplicateChecker() );

		$classes = new DiscountClassRepository();

		// The two customer-group registries. Same class, different table: they
		// are identical in shape by spec (§5.1), so the registry is an argument
		// rather than a second repository and a second controller.
		$pricing_groups  = new CustomerGroupRepository( GroupRegistry::PRICING );
		$discount_groups = new CustomerGroupRepository( GroupRegistry::LINE_DISCOUNT );

		return array(
			new PriceListsController( $lists, $rules, new ListValidator( $pricing_groups, $discount_groups, $rules ), $lifecycle ),
			new PriceRulesController( $lists, $rules, new RuleValidator( $classes ), $lifecycle, $classes ),
			new DiscountClassesController( $classes, $rules, $lists ),
			new CustomerGroupsController( $pricing_groups, $lists ),
			new CustomerGroupsController( $discount_groups, $lists ),
			new MembershipController( new Membership( $pricing_groups, $discount_groups ) ),
			new ResolveController( self::resolver(), new Membership( $pricing_groups, $discount_groups ) ),
		);
	}

	/**
	 * Build the resolution engine with its collaborators.
	 *
	 * Public because the storefront wiring of Segment 5 resolves prices outside
	 * a REST request and must use the same engine, not a second one.
	 *
	 * @return Resolver
	 */
	public static function resolver(): Resolver {
		return new Resolver(
			new CandidateRepository(),
			new CandidateFilter(),
			new PriceSelector(),
			new DiscountSelector()
		);
	}
}
