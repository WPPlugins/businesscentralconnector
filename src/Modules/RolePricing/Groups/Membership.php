<?php
/**
 * Customer group membership.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Groups;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Cache\CacheGeneration;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Code;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\CustomerGroupRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\ErrorCodes;

defined( 'ABSPATH' ) || exit;

/**
 * A customer's one group per registry, read and written (PRC-R-029).
 *
 * Two single-valued user meta keys, one per registry (spec §5.1). Membership is
 * pricing data, not a WordPress role: it grants no capability, and because it
 * lives in its own meta rather than in `wp_capabilities`, a profile save or a
 * primary-role change cannot disturb it (PRC-AC-033).
 *
 * The write contract is **per-registry replace**, and it is the part that is
 * easy to get wrong: a write names the registries it sets, an explicit empty
 * value clears that membership, and a registry absent from the payload is left
 * alone. Treating a missing key as `''` would silently clear the other
 * registry — the failure PRC-AC-058 exists to catch.
 *
 * Every write channel comes through here: the REST membership endpoint, the
 * group meta on WooCommerce's customers endpoint
 * ({@see \Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest\WcCustomersMeta}), the
 * profile's Pricing section — a sanctioned non-REST write path (D30) precisely
 * because it composes this class and its cache bump rather than touching meta
 * itself — and the role defaults of {@see RoleDefaults}.
 *
 * What this class deliberately does *not* do is fire the membership webhook. The
 * REST API announces its writes at one choke point covering every route of its
 * own namespace, so a fire here would double every API write; the three paths
 * that skip that choke point — WooCommerce's customers endpoint among them —
 * announce themselves instead.
 */
final class Membership {

	/**
	 * Group registries, keyed by their value.
	 *
	 * @var array<string, CustomerGroupRepository>
	 */
	private array $registries = array();

	/**
	 * Constructor.
	 *
	 * @param CustomerGroupRepository|null $pricing       Pricing-group registry; built on demand when null.
	 * @param CustomerGroupRepository|null $line_discount Line-discount-group registry; built on demand when null.
	 */
	public function __construct( ?CustomerGroupRepository $pricing = null, ?CustomerGroupRepository $line_discount = null ) {
		if ( null !== $pricing ) {
			$this->registries[ GroupRegistry::PRICING->value ] = $pricing;
		}

		if ( null !== $line_discount ) {
			$this->registries[ GroupRegistry::LINE_DISCOUNT->value ] = $line_discount;
		}
	}

	/**
	 * The customer's code in one registry, or an empty string when they have none.
	 *
	 * Normalized on read (PRC-R-040), so meta written past this class still
	 * matches the stored codes exactly.
	 *
	 * @param int           $user_id  Customer.
	 * @param GroupRegistry $registry Registry to read.
	 * @return string
	 */
	public function get( int $user_id, GroupRegistry $registry ): string {
		if ( $user_id <= 0 ) {
			return '';
		}

		return Code::normalize( (string) get_user_meta( $user_id, $registry->meta_key(), true ) );
	}

	/**
	 * The customer's code in every registry.
	 *
	 * Every registry is present in the result, holding an empty string where the
	 * customer has no membership — callers read a fixed shape rather than
	 * guessing at absent keys.
	 *
	 * @param int $user_id Customer.
	 * @return array<string, string> Registry value => group code.
	 */
	public function all( int $user_id ): array {
		$codes = array();

		foreach ( GroupRegistry::cases() as $registry ) {
			$codes[ $registry->value ] = $this->get( $user_id, $registry );
		}

		return $codes;
	}

	/**
	 * Set the memberships a payload names, leaving the rest untouched.
	 *
	 * Every named code is validated against *its own* registry first, so a
	 * partially valid payload writes nothing: a caller that sent one good code
	 * and one wrong-registry code must not end up with half the change applied.
	 *
	 * Reports whether anything actually moved, so a caller that announces the
	 * write — the profile screen's webhook — can stay silent on a re-save that
	 * stored the codes already held. A refusal is a `WP_Error`, never `false`.
	 *
	 * @param int                   $user_id     Customer.
	 * @param array<string, string> $memberships Registry value => code; an empty string clears.
	 * @return bool|\WP_Error Whether any membership changed, or the refusal.
	 */
	public function set( int $user_id, array $memberships ) {
		$resolved = $this->resolve( $memberships );

		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		return $this->store( $user_id, $resolved );
	}

	/**
	 * Check the memberships a payload names, writing nothing.
	 *
	 * The same check {@see self::set()} runs, for a write path that must refuse
	 * a bad code before anything else is stored — the WooCommerce customers
	 * endpoint validates before WooCommerce creates or updates the customer.
	 *
	 * @param array<string, string> $memberships Registry value => code; an empty string clears.
	 * @return true|\WP_Error
	 */
	public function validate( array $memberships ) {
		$resolved = $this->resolve( $memberships );

		return is_wp_error( $resolved ) ? $resolved : true;
	}

	/**
	 * Resolve each named code against its own registry.
	 *
	 * @param array<string, string> $memberships Registry value => code; an empty string clears.
	 * @return array<string, string>|\WP_Error Registry value => canonical code or '', or the refusal.
	 */
	private function resolve( array $memberships ) {
		$resolved = array();

		foreach ( GroupRegistry::cases() as $registry ) {
			if ( ! array_key_exists( $registry->value, $memberships ) ) {
				// Absent is not a clear (PRC-AC-058).
				continue;
			}

			$code = trim( (string) $memberships[ $registry->value ] );

			if ( '' === $code ) {
				$resolved[ $registry->value ] = '';
				continue;
			}

			$group = $this->registry( $registry )->find( $code );

			if ( null === $group ) {
				return $this->unknown_group( $registry, $code );
			}

			// Stored in the registry's own casing, so every later comparison —
			// the candidate query's audience match above all — is exact.
			$resolved[ $registry->value ] = $group->code;
		}

		return $resolved;
	}

	/**
	 * Write the resolved memberships, bumping the cache generation on a change.
	 *
	 * @param int                   $user_id  Customer.
	 * @param array<string, string> $resolved Registry value => canonical code or ''.
	 * @return bool Whether any membership changed.
	 */
	private function store( int $user_id, array $resolved ): bool {
		$changed = false;

		foreach ( $resolved as $registry_value => $code ) {
			$registry = GroupRegistry::from( $registry_value );

			if ( $this->get( $user_id, $registry ) === $code ) {
				continue;
			}

			if ( '' === $code ) {
				delete_user_meta( $user_id, $registry->meta_key() );
			} else {
				update_user_meta( $user_id, $registry->meta_key(), $code );
			}

			$changed = true;
		}

		if ( $changed ) {
			// Every membership change is live on the next storefront load, with no
			// manual flush (PRC-R-016).
			CacheGeneration::bump();
		}

		return $changed;
	}

	/**
	 * The refusal for a code the registry does not hold.
	 *
	 * A code that exists in the *other* registry is the likelier mistake and is
	 * named as such, because "SILVER does not exist" would be misleading when it
	 * plainly does — just not here (PRC-AC-034).
	 *
	 * @param GroupRegistry $registry Registry the code was written into.
	 * @param string        $code     Code as submitted.
	 * @return \WP_Error
	 */
	private function unknown_group( GroupRegistry $registry, string $code ): \WP_Error {
		$other = GroupRegistry::PRICING === $registry ? GroupRegistry::LINE_DISCOUNT : GroupRegistry::PRICING;

		if ( $this->registry( $other )->exists( $code ) ) {
			return ErrorCodes::error(
				ErrorCodes::WRONG_REGISTRY,
				sprintf(
					/* translators: 1: group code, 2: registry the code was written into, 3: registry that actually holds it. */
					__( 'Group "%1$s" is not in the %2$s registry — it belongs to %3$s. The two registries are independent.', 'businesscentralconnector' ),
					$code,
					$registry->value,
					$other->value
				),
				400,
				array(
					'code'     => $code,
					'registry' => $registry->value,
					'found_in' => $other->value,
				)
			);
		}

		return ErrorCodes::error(
			ErrorCodes::UNKNOWN_GROUP,
			sprintf(
				/* translators: 1: group code, 2: registry name. */
				__( 'Group "%1$s" does not exist in the %2$s registry.', 'businesscentralconnector' ),
				$code,
				$registry->value
			),
			400,
			array(
				'code'     => $code,
				'registry' => $registry->value,
			)
		);
	}

	/**
	 * The repository for one registry, built on first use.
	 *
	 * Deferred so constructing this class costs no `$wpdb` work on a request that
	 * only reads memberships.
	 *
	 * @param GroupRegistry $registry Registry.
	 * @return CustomerGroupRepository
	 */
	private function registry( GroupRegistry $registry ): CustomerGroupRepository {
		if ( ! isset( $this->registries[ $registry->value ] ) ) {
			$this->registries[ $registry->value ] = new CustomerGroupRepository( $registry );
		}

		return $this->registries[ $registry->value ];
	}
}
