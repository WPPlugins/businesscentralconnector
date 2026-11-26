<?php
/**
 * Webhook topics for store-side pricing edits (PRC-OQ-003).
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Webhooks;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Cache\CacheGeneration;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Channel;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest\Bootstrap;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest\ChannelResolver;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The module's WooCommerce webhook topics.
 *
 * Two parties write pricing data — a store author in wp-admin and an integrator
 * over the API — so an integrator that only ever pushes drifts out of step with
 * the store the first time someone edits a list by hand. A store-side write
 * delivers an event, and every payload carries the `updated_via` of the write so
 * an integrator can drop the echoes of its own pushes instead of reconciling
 * against itself in a loop.
 *
 * These topics are a **convenience, not the synchronisation contract** (spec
 * §6.5). Delivery is WooCommerce's background queue: it retries, and it gives
 * up. An integrator reconciles by delta-reading the collections with
 * `modified_after` — plus `owner` on `/price-lists`, the one collection that
 * filters on it — and treats an event as nothing more than a prompt to poll
 * early. Webhook-driven sync is a §9 roadmap item.
 *
 * The sweep does not reach everything a topic reports, which is why the guide
 * says so rather than leaving it to be discovered: a rule write does not move
 * its list's `date_modified` (the rules are their own table and their own
 * collection), and memberships are user meta with no collection at all, so
 * `MEMBERSHIP` is the only signal a profile-screen grant produces.
 *
 * A custom resource needs four WooCommerce filters wired, not one: the resource
 * has to be accepted by the topic validator, listed in the admin dropdown, bound
 * to the WordPress actions that fire it, and given a payload — the default
 * payload lookup knows only WooCommerce's own resources and would deliver an
 * empty body for ours.
 *
 * There is deliberately **no per-rule topic**: a rule write belongs to a list,
 * so it delivers the list-level event (the rule route lives under the list's
 * own path, which is what makes that fall out rather than be arranged).
 */
final class Topics {

	/**
	 * Price list changed — including any of its rules.
	 *
	 * @var string
	 */
	public const PRICE_LIST = 'bccentralconnector_price_list';

	/**
	 * Discount-class registry changed.
	 *
	 * @var string
	 */
	public const DISCOUNT_CLASS = 'bccentralconnector_discount_class';

	/**
	 * A customer-group registry changed.
	 *
	 * One topic for both registries, not two: an integrator answers either the
	 * same way — read the registries back — and the payload's ids carry the
	 * codes. Splitting it would double a subscription that is never handled
	 * differently.
	 *
	 * @var string
	 */
	public const CUSTOMER_GROUP = 'bccentralconnector_customer_group';

	/**
	 * A customer's group memberships changed.
	 *
	 * @var string
	 */
	public const MEMBERSHIP = 'bccentralconnector_customer_membership';

	/**
	 * The single event every topic publishes.
	 *
	 * One "changed" event per resource rather than the created/updated/deleted
	 * triple: the payload names the rows that moved, and an integrator answers
	 * all three the same way — read them back. Splitting the event would only
	 * multiply the subscriptions it has to keep in sync.
	 *
	 * @var string
	 */
	public const EVENT = 'updated';

	/**
	 * Resource slug => the WordPress action its topic delivers on.
	 *
	 * @var array<string, string>
	 */
	private const HOOKS = array(
		self::PRICE_LIST     => 'bccentralconnector_role_pricing_price_list_changed',
		self::DISCOUNT_CLASS => 'bccentralconnector_role_pricing_discount_class_changed',
		self::CUSTOMER_GROUP => 'bccentralconnector_role_pricing_customer_group_changed',
		self::MEMBERSHIP     => 'bccentralconnector_role_pricing_membership_changed',
	);

	/**
	 * First REST route segment => the resource a write to it changed.
	 *
	 * Rules are absent on purpose: they live under `price-lists/{id}/rules`, so
	 * they map to the price list by the same first segment as the list itself.
	 *
	 * @var array<string, string>
	 */
	private const ROUTES = array(
		'price-lists'          => self::PRICE_LIST,
		'discount-classes'     => self::DISCOUNT_CLASS,
		'pricing-groups'       => self::CUSTOMER_GROUP,
		'line-discount-groups' => self::CUSTOMER_GROUP,
		'customers'            => self::MEMBERSHIP,
	);

	/**
	 * Resource slug => the field naming a row of it, in a response or a route.
	 *
	 * @var array<string, string>
	 */
	private const ID_KEYS = array(
		self::PRICE_LIST     => 'id',
		self::DISCOUNT_CLASS => 'id',
		self::CUSTOMER_GROUP => 'id',
		self::MEMBERSHIP     => 'customer_id',
	);

	/**
	 * Wire the topics and the write that fires them.
	 *
	 * The topics stay registered while the master switch is off, unlike the REST
	 * namespace and the admin screens, which disappear with it. Withdrawing a
	 * resource makes every topic built on it invalid, and `WC_Webhook::set_topic()`
	 * silently blanks a topic it cannot validate — so a store that switched the
	 * module off for an afternoon would lose its subscriptions the next time
	 * anyone saved that webhook. {@see self::changed()} answers the switch
	 * instead: the topics remain offered, and nothing fires on them.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'woocommerce_valid_webhook_resources', array( self::class, 'add_resources' ) );
		add_filter( 'woocommerce_webhook_topics', array( self::class, 'add_topic_labels' ) );
		add_filter( 'woocommerce_webhook_topic_hooks', array( self::class, 'add_topic_hooks' ) );
		add_filter( 'woocommerce_webhook_payload', array( self::class, 'build_payload' ), 10, 3 );

		add_filter( 'rest_request_after_callbacks', array( self::class, 'deliver_after_write' ), 10, 3 );
	}

	/**
	 * Accept this module's resources in a webhook topic.
	 *
	 * Without this `wc_is_webhook_valid_topic()` refuses the topic, and a
	 * webhook saved against it never delivers.
	 *
	 * @param mixed $resources Valid webhook resources.
	 * @return mixed
	 */
	public static function add_resources( $resources ) {
		if ( ! is_array( $resources ) ) {
			return $resources;
		}

		return array_merge( $resources, array_keys( self::HOOKS ) );
	}

	/**
	 * Label this module's topics in the webhook admin dropdown.
	 *
	 * @param mixed $topics Topic => label.
	 * @return mixed
	 */
	public static function add_topic_labels( $topics ) {
		if ( ! is_array( $topics ) ) {
			return $topics;
		}

		return array_merge(
			$topics,
			array(
				self::topic( self::PRICE_LIST )     => __( 'B2B price list changed', 'businesscentralconnector' ),
				self::topic( self::DISCOUNT_CLASS ) => __( 'B2B discount class changed', 'businesscentralconnector' ),
				self::topic( self::CUSTOMER_GROUP ) => __( 'B2B customer group changed', 'businesscentralconnector' ),
				self::topic( self::MEMBERSHIP )     => __( 'B2B customer group membership changed', 'businesscentralconnector' ),
			)
		);
	}

	/**
	 * Bind each topic to the WordPress action that fires it.
	 *
	 * @param mixed $topic_hooks Topic => hook names.
	 * @return mixed
	 */
	public static function add_topic_hooks( $topic_hooks ) {
		if ( ! is_array( $topic_hooks ) ) {
			return $topic_hooks;
		}

		foreach ( self::HOOKS as $resource_slug => $hook ) {
			$topic_hooks[ self::topic( $resource_slug ) ] = array( $hook );
		}

		return $topic_hooks;
	}

	/**
	 * Deliver this module's own payload for its own resources.
	 *
	 * The event is queued and delivered after the request that caused it, so the
	 * payload is what {@see self::changed()} passed the action — decided at the
	 * moment of the write — rather than a row re-read later, which for a delete
	 * would no longer exist.
	 *
	 * ponytail: a pointer, not the row. The payload names what changed and who
	 * changed it, and the integrator reads the rows back over the API it already
	 * uses (the collections take `modified_after` for exactly this). Embedding
	 * the rows would mean a second copy of six controllers' serializers to keep
	 * in step; add it when an integrator asks to skip the read-back.
	 *
	 * @param mixed $payload       Payload built by WooCommerce.
	 * @param mixed $resource_slug Topic resource.
	 * @param mixed $resource_id   First argument the topic's action was fired with.
	 * @return mixed
	 */
	public static function build_payload( $payload, $resource_slug, $resource_id ) {
		if ( ! is_string( $resource_slug ) || ! isset( self::HOOKS[ $resource_slug ] ) ) {
			return $payload;
		}

		return is_array( $resource_id ) ? $resource_id : $payload;
	}

	/**
	 * Fire the topic for a write that just succeeded.
	 *
	 * Hooked on `rest_request_after_callbacks` beside the cache bump, and for the
	 * same reason: the API is the one write path both channels use (spec §5.4),
	 * so a single choke point here cannot be forgotten the way a `do_action()`
	 * per controller can — and an admin-channel write would be exactly the one
	 * forgotten, since it is the store-side edits these topics exist to report.
	 *
	 * @param mixed            $response The response, a WP_REST_Response or WP_Error.
	 * @param array<mixed>     $handler  The matched route handler (unused).
	 * @param \WP_REST_Request $request  The request being answered.
	 * @return mixed
	 */
	public static function deliver_after_write( $response, $handler, $request ) {
		$status = $response instanceof \WP_REST_Response ? $response->get_status() : 0;
		$route  = (string) $request->get_route();

		// The same predicate the cache bump answers to — a successful, mutating
		// write to this module's namespace. Asked of CacheGeneration rather than
		// restated here, so the two side effects of a write cannot come to
		// disagree about what a write is.
		if ( ! CacheGeneration::should_bump( (string) $request->get_method(), $route, $status ) ) {
			return $response;
		}

		$resource_slug = self::resource_for( $route );

		if ( null !== $resource_slug ) {
			self::changed( $resource_slug, self::changed_ids( $route, $resource_slug, $response ), ChannelResolver::resolve() );
		}

		return $response;
	}

	/**
	 * Announce that rows of one resource changed.
	 *
	 * Public because two writes never reach the choke point above: a customer's
	 * group memberships on the user profile (the D30 field that moves rows of a
	 * resource a topic names), and the role defaults that fill a new customer's
	 * blank memberships on registration
	 * ({@see \Synfynal\BusinessCentralConnector\Modules\RolePricing\Groups\RoleDefaults}). Each fires
	 * this itself; a third write path means a third call.
	 *
	 * The other D30 field — a product's discount class on the product editor —
	 * deliberately fires nothing: it writes product meta, not the registry the
	 * discount-class topic reports, and an event naming a code that did not move
	 * would send an integrator to read back an unchanged row.
	 *
	 * @param string                 $resource_slug One of this class's resource constants.
	 * @param array<int, int|string> $ids           Rows that changed, as far as the write knows them.
	 * @param Channel                $updated_via   Channel the write came from.
	 * @return void
	 */
	public static function changed( string $resource_slug, array $ids, Channel $updated_via ): void {
		// No rows means nothing moved, so there is nothing to announce: an event
		// naming no row sends an integrator to read back nothing. The write that
		// produces one is a batch answering 200 with every item refused — the
		// per-item failures are reported in its own response, not here.
		if ( array() === $ids || ! isset( self::HOOKS[ $resource_slug ] ) || ! Settings::module_enabled() ) {
			return;
		}

		/**
		 * Fires when B2B pricing data changed in this store.
		 *
		 * Delivery is WooCommerce's: the action backs a webhook topic, and the
		 * argument is the topic's payload. Subscribers read the rows back over
		 * the module's REST API; `updated_via` says which channel wrote them, so an
		 * integrator can ignore the echo of its own push.
		 *
		 * @since 0.2.0
		 *
		 * @param array{resource: string, updated_via: string, ids: array<int, int|string>} $payload What changed, and who changed it.
		 */
		do_action(
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Every value in HOOKS is a literal bccentralconnector_role_pricing_* hook name; the array is private and closed.
			self::HOOKS[ $resource_slug ],
			array(
				'resource'    => $resource_slug,
				'updated_via' => $updated_via->value,
				'ids'         => array_values( $ids ),
			)
		);
	}

	/**
	 * The topic name a resource publishes under.
	 *
	 * @param string $resource_slug Resource slug.
	 * @return string
	 */
	public static function topic( string $resource_slug ): string {
		return $resource_slug . '.' . self::EVENT;
	}

	/**
	 * The resource a route belongs to, or null when it is not one of ours.
	 *
	 * @param string $route Dispatched REST route.
	 * @return string|null
	 */
	public static function resource_for( string $route ): ?string {
		return self::ROUTES[ self::route_segments( $route )[0] ?? '' ] ?? null;
	}

	/**
	 * The rows a write touched, read back out of what it answered.
	 *
	 * The response is the only place that knows them, for every route: a create
	 * or a batch names no row in its URL, and a delete answers with `previous` —
	 * the row as it stood — precisely so the event can still name it. Scanning
	 * the body therefore covers every write with no case per route, and finding
	 * nothing means nothing changed, which {@see self::changed()} answers by
	 * staying silent.
	 *
	 * @param string $route         Dispatched REST route.
	 * @param string $resource_slug Resource the route belongs to.
	 * @param mixed  $response      The response.
	 * @return array<int, int|string>
	 */
	private static function changed_ids( string $route, string $resource_slug, $response ): array {
		$segments = self::route_segments( $route );

		// A rule write reports its list, not the rule: there is no per-rule topic,
		// and the list is what the event is about.
		$key = ( $segments[2] ?? '' ) === 'rules' ? 'list_id' : self::ID_KEYS[ $resource_slug ];

		if ( ! $response instanceof \WP_REST_Response ) {
			return array();
		}

		// Deduplicated once, here, rather than by the recursion at every level it
		// returns through: a batch names one list per item, so the duplicates are
		// real, but collapsing them per node repeats the work for the same answer.
		return array_values( array_unique( self::collect( $response->get_data(), $key ) ) );
	}

	/**
	 * Every value stored under one key anywhere in a response body.
	 *
	 * A body is a single item, a batch keyed by operation, or a purge's
	 * deleted/skipped pair; scanning for the key covers all three, and covers
	 * the next shape too.
	 *
	 * A failed batch item is skipped whole: it changed nothing, and its error
	 * envelope carries the `id` it was sent with — exactly the key a row is
	 * named by, so scanning into it would report a refused row as changed.
	 *
	 * Values repeat — the caller deduplicates the finished list.
	 *
	 * @param mixed  $data Response body, or part of one.
	 * @param string $key  Field naming a row.
	 * @return array<int, int|string>
	 */
	private static function collect( $data, string $key ): array {
		if ( ! is_array( $data ) || isset( $data['error'] ) ) {
			return array();
		}

		$found = array();

		if ( isset( $data[ $key ] ) && ( is_int( $data[ $key ] ) || is_string( $data[ $key ] ) ) ) {
			$found[] = $data[ $key ];
		}

		foreach ( $data as $value ) {
			$found = array_merge( $found, self::collect( $value, $key ) );
		}

		return $found;
	}

	/**
	 * A route's path segments below the module's namespace.
	 *
	 * @param string $route Dispatched REST route.
	 * @return string[] Empty when the route is not this module's.
	 */
	private static function route_segments( string $route ): array {
		$prefix = '/' . Bootstrap::REST_NAMESPACE . '/';

		if ( ! str_starts_with( $route, $prefix ) ) {
			return array();
		}

		return explode( '/', substr( $route, strlen( $prefix ) ) );
	}
}
