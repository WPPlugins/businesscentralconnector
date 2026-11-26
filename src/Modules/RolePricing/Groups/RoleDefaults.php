<?php
/**
 * Role-based default group memberships.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Groups;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Channel;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Code;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\Settings;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Webhooks\Topics;

defined( 'ABSPATH' ) || exit;

/**
 * A WordPress role can hand a new customer their starting groups (PRC-R-036).
 *
 * Stores that already classify customers by role at registration get their
 * pricing defaults for free — without roles becoming a pricing mechanism again
 * (D11). The whole rule is one word: **blank-only**.
 *
 * - Applied once, when a user holding a mapped role is created and when a mapped
 *   role is later assigned. Each of the two memberships fills only if it is
 *   empty.
 * - No live link: editing the mapping never touches an existing user.
 * - No overwrite variant, of either the fill or the backfill. That is what makes
 *   the defaults unable to fight an integration that has already priced a
 *   customer — a mapping edit can never re-price anyone.
 * - A role change never revokes a membership. Roles here are a defaulting
 *   *input*, nothing more.
 *
 * Writes go through {@see Membership}, so the registry check and the cache bump
 * are the ones every other membership write gets. The webhook is not one of
 * those: {@see Membership} deliberately keeps quiet so the REST choke point
 * cannot double-fire, which makes announcing a fill this class's job — see
 * {@see self::announce()}.
 */
final class RoleDefaults {

	/**
	 * How many users one backfill pass reads at a time.
	 *
	 * @var int
	 */
	private const BATCH = 200;

	/**
	 * Membership reads and writes.
	 *
	 * @var Membership|null
	 */
	private ?Membership $memberships;

	/**
	 * Users this request assigned a role to, as a set keyed by user id.
	 *
	 * Consumed by the profile-save pass rather than left standing, so the re-fill
	 * is spent on the save that raced the role change and not on every later save
	 * in the same request — which would take the admin's deliberate clear back off
	 * them.
	 *
	 * @var array<int, true>
	 */
	private array $roles_assigned = array();

	/**
	 * Constructor.
	 *
	 * @param Membership|null $memberships Membership reads and writes; built on demand when null.
	 */
	public function __construct( ?Membership $memberships = null ) {
		$this->memberships = $memberships;
	}

	/**
	 * Wire the moments a default is applied.
	 *
	 * `user_register` covers creation; `set_user_role` and `add_user_role` cover
	 * a role assigned later. Creation fires several of these — core sets the role
	 * inside `wp_insert_user()` — which is harmless precisely because the fill is
	 * blank-only and therefore idempotent.
	 *
	 * The last hook is the one that is easy to leave out, and the bug it fixes is
	 * invisible until someone changes a role on the **user-edit screen**. There,
	 * one request does both things: `wp_insert_user()` calls `set_role()` (which
	 * fires the role hooks) and only *then* fires `profile_update`, where
	 * {@see ProfileSection} saves the Pricing selects. Those selects were rendered
	 * before the role changed, so the one this fill just populated posts empty —
	 * and an explicit empty is a clear (PRC-AC-058). The default would be written
	 * and wiped inside one save, leaving the admin looking at a blank membership.
	 * So the fill runs again after that save, for the users whose role this
	 * request assigned. Every other way of changing a role — the Users list bulk
	 * action, WP-CLI, the REST user routes — never reaches `profile_update` with a
	 * Pricing form attached and is already correct on the hooks above.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'user_register', array( $this, 'fill_on_create' ) );
		add_action( 'set_user_role', array( $this, 'fill_on_role' ), 10, 2 );
		add_action( 'add_user_role', array( $this, 'fill_on_role' ), 10, 2 );

		// After ProfileSection's own save, which runs on the same hook at 10.
		add_action( 'profile_update', array( $this, 'fill_after_profile_save' ), 20 );
	}

	/**
	 * The stored role → default groups mapping.
	 *
	 * Shape: role slug => `array( 'pricing' => code, 'line_discount' => code )`,
	 * keyed by {@see GroupRegistry} values so a caller never has to translate.
	 * A stored row that is not an array of that shape is dropped rather than
	 * repaired — the settings screen is the only writer, and a hand-edited
	 * option must not fatal a user registration.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function mapping(): array {
		$stored  = get_option( Settings::ROLE_DEFAULTS, array() );
		$mapping = array();

		if ( ! is_array( $stored ) ) {
			return $mapping;
		}

		foreach ( $stored as $role => $defaults ) {
			if ( ! is_array( $defaults ) ) {
				continue;
			}

			$row = array();

			foreach ( GroupRegistry::cases() as $registry ) {
				// Normalized: a mapping saved before PRC-R-040 holds codes in the
				// casing they were typed in.
				$code = Code::normalize( (string) ( $defaults[ $registry->value ] ?? '' ) );

				if ( '' !== $code ) {
					$row[ $registry->value ] = $code;
				}
			}

			if ( array() !== $row ) {
				$mapping[ (string) $role ] = $row;
			}
		}

		return $mapping;
	}

	/**
	 * Fill a newly created user's blank memberships from their roles.
	 *
	 * @param int $user_id Created user.
	 * @return void
	 */
	public function fill_on_create( $user_id ): void {
		$user = get_userdata( (int) $user_id );

		if ( false === $user ) {
			return;
		}

		$this->fill( (int) $user_id, (array) $user->roles );
	}

	/**
	 * Fill a user's blank memberships when a role is assigned to them.
	 *
	 * @param int    $user_id User the role was assigned to.
	 * @param string $role    Role assigned.
	 * @return void
	 */
	public function fill_on_role( $user_id, $role ): void {
		$user_id = (int) $user_id;

		// Remembered before the fill, not after it: the fill can legitimately do
		// nothing (both memberships already held) and a profile save later in the
		// same request could still clear one. What this records is that a role was
		// assigned, which is the condition {@see self::fill_after_profile_save()}
		// tests — not that anything was written.
		$this->roles_assigned[ $user_id ] = true;

		$this->fill( $user_id, array( (string) $role ) );
	}

	/**
	 * Re-apply the default after the profile form has had its say.
	 *
	 * Only for a user whose role this request assigned: a plain profile save must
	 * never re-fill a membership the admin has just deliberately cleared. Still
	 * blank-only, so when the earlier fill survived the save this does nothing.
	 *
	 * @param int $user_id User whose profile was saved.
	 * @return void
	 */
	public function fill_after_profile_save( $user_id ): void {
		$user_id = (int) $user_id;

		if ( ! isset( $this->roles_assigned[ $user_id ] ) ) {
			return;
		}

		unset( $this->roles_assigned[ $user_id ] );

		$user = get_userdata( $user_id );

		if ( false !== $user ) {
			$this->fill( $user_id, (array) $user->roles );
		}
	}

	/**
	 * Fill whichever of a user's memberships are empty, and only those.
	 *
	 * Roles are consulted in the order given, so with two mapped roles the first
	 * one fills and the second only reaches a registry the first left blank.
	 * Nothing here ever writes over a code that is already stored.
	 *
	 * @param int      $user_id User to fill.
	 * @param string[] $roles   Roles to consult.
	 * @return bool Whether any membership was filled.
	 */
	public function fill( int $user_id, array $roles ): bool {
		if ( ! $this->fill_blank( $user_id, $roles ) ) {
			return false;
		}

		self::announce( array( $user_id ) );

		return true;
	}

	/**
	 * The fill itself, without announcing it.
	 *
	 * Separate from {@see self::fill()} only so the backfill can announce a whole
	 * page at once instead of one event per customer.
	 *
	 * @param int      $user_id User to fill.
	 * @param string[] $roles   Roles to consult.
	 * @return bool Whether any membership was filled.
	 */
	private function fill_blank( int $user_id, array $roles ): bool {
		// The switch is read here, at fill time, so it takes effect on the next
		// registration rather than the next restart. Off means stock WordPress:
		// a module that is not pricing anything must not be writing pricing meta
		// behind the store's back (PRC-R-026). The mapping itself is kept, and
		// the settings field stays on screen, so switching back on resumes.
		if ( $user_id <= 0 || ! Settings::module_enabled() ) {
			return false;
		}

		$mapping = self::mapping();

		if ( array() === $mapping ) {
			return false;
		}

		$blank = array_keys( array_filter( $this->memberships()->all( $user_id ), static fn( string $code ): bool => '' === $code ) );

		if ( array() === $blank ) {
			return false;
		}

		$fill = array();

		foreach ( $roles as $role ) {
			foreach ( $mapping[ (string) $role ] ?? array() as $registry_value => $code ) {
				if ( in_array( $registry_value, $blank, true ) && ! isset( $fill[ $registry_value ] ) ) {
					$fill[ $registry_value ] = $code;
				}
			}
		}

		if ( array() === $fill ) {
			return false;
		}

		// A refusal here means the mapping names a group the registry no longer
		// holds. The user keeps their blank membership, which is the same state a
		// store with no mapping is in — nothing to repair, and nothing to report
		// on a hook that fires during user registration.
		return true === $this->memberships()->set( $user_id, $fill );
	}

	/**
	 * Fill every mapped user's blank memberships, once ("Apply defaults…").
	 *
	 * Scoped to the mapped roles: only a user holding one can gain a default, so
	 * sweeping the whole user table would read rows that cannot change. Paged,
	 * because a store's user table is unbounded.
	 *
	 * @return int How many users gained at least one membership.
	 */
	public function backfill(): int {
		$mapping = self::mapping();

		if ( array() === $mapping ) {
			return 0;
		}

		$touched = 0;
		$offset  = 0;

		do {
			$users = get_users(
				array(
					'role__in' => array_keys( $mapping ),
					'fields'   => array( 'ID' ),
					'number'   => self::BATCH,
					'offset'   => $offset,
					'orderby'  => 'ID',
					'order'    => 'ASC',
				)
			);

			$read   = count( $users );
			$filled = array();

			foreach ( $users as $user ) {
				$data = get_userdata( (int) $user->ID );

				if ( false !== $data && $this->fill_blank( (int) $user->ID, (array) $data->roles ) ) {
					$filled[] = (int) $user->ID;
				}
			}

			// One event per page, not one per customer: a store running this over
			// ten thousand users would otherwise queue ten thousand deliveries,
			// and the payload is a pointer the subscriber reads back in one paged
			// request either way.
			self::announce( $filled );

			$touched += count( $filled );
			$offset  += self::BATCH;
		} while ( self::BATCH === $read );

		return $touched;
	}

	/**
	 * Announce the customers whose memberships this feature just filled.
	 *
	 * Role defaults are the third membership write that never reaches the REST
	 * choke point (D30), after the profile screen and the discount-class field, so
	 * like the profile screen it fires the topic itself. Not fired inside
	 * {@see Membership}: the REST API routes through that too and would deliver
	 * the event twice.
	 *
	 * Always the admin channel. There are only two (spec PRC-R-019), and a
	 * default applied on registration is the store's own write, not this module's
	 * API echoing an integration's push back at it — which is the distinction an
	 * integrator uses the field for. `rest-api` would be wrong even when the
	 * registration itself arrived over `wp/v2/users`.
	 *
	 * An empty list is silence: {@see Topics::changed()} drops it, because an
	 * event naming no customer sends the subscriber to re-read nothing.
	 *
	 * @param int[] $user_ids Customers whose memberships changed.
	 * @return void
	 */
	private static function announce( array $user_ids ): void {
		Topics::changed( Topics::MEMBERSHIP, $user_ids, Channel::ADMIN );
	}

	/**
	 * Membership reads and writes, built on first use.
	 *
	 * @return Membership
	 */
	private function memberships(): Membership {
		if ( null === $this->memberships ) {
			$this->memberships = new Membership();
		}

		return $this->memberships;
	}
}
