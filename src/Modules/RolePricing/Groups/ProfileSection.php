<?php
/**
 * User profile Pricing section.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Groups;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Code;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Channel;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\CustomerGroupRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Support\Capabilities;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Webhooks\Topics;

defined( 'ABSPATH' ) || exit;

/**
 * The Pricing section on the user profile (PRC-UI-008).
 *
 * One dropdown per customer-group registry, each offering only its own
 * registry's codes — `WHOLESALE` never appears in the line-discount dropdown
 * unless a line-discount group of that name exists, because the two registries
 * are independent namespaces (PRC-AC-032). The section follows the one
 * capability of PRC-R-017: a viewer without it sees no section at all, never a
 * disabled one.
 *
 * Writes route through {@see Membership}, the same class the REST endpoint uses,
 * so the registry check and the cache bump happen in one place whichever channel
 * writes. That is what makes this a *sanctioned* non-REST write path (D30)
 * rather than the second write path §6.6.8 warns about: it composes the same
 * services, and it keeps working with the pricing module's master switch off.
 *
 * Memberships live in their own user meta, not in `wp_capabilities`, so unlike
 * v0.1's role grants they cannot be cleared by core's `set_role()` — a
 * primary-role change leaves them untouched by construction (PRC-AC-033). The
 * save still runs on `profile_update` rather than `edit_user_profile_update`,
 * which is where core has finished writing the user.
 */
final class ProfileSection {

	/**
	 * Nonce action for the section.
	 *
	 * @var string
	 */
	private const NONCE_ACTION = 'bccentralconnector_pricing_profile';

	/**
	 * Nonce field name.
	 *
	 * @var string
	 */
	private const NONCE_FIELD = 'bccentralconnector_pricing_profile_nonce';

	/**
	 * Transient prefix holding a save's refusals until the next render.
	 *
	 * The save runs during the POST and WordPress then redirects, so a refusal has
	 * to survive one request to be shown at all. Keyed by the editing user, since
	 * that is who must read it.
	 *
	 * @var string
	 */
	private const ERRORS_TRANSIENT = 'bccentralconnector_pricing_membership_errors_';

	/**
	 * Membership reads and writes.
	 *
	 * @var Membership|null
	 */
	private ?Membership $memberships;

	/**
	 * Group registries, keyed by their value; built on first use.
	 *
	 * @var array<string, CustomerGroupRepository>
	 */
	private array $registries = array();

	/**
	 * Constructor.
	 *
	 * @param Membership|null $memberships Membership reads and writes; built on demand when null.
	 */
	public function __construct( ?Membership $memberships = null ) {
		$this->memberships = $memberships;
	}

	/**
	 * Wire the profile hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'show_user_profile', array( $this, 'render' ) );
		add_action( 'edit_user_profile', array( $this, 'render' ) );

		// `profile_update` fires from wp_insert_user() after core has finished
		// writing the user, on both the own-profile and edit-user screens. It also
		// fires for programmatic updates, which nonce_ok() makes a no-op.
		add_action( 'profile_update', array( $this, 'save' ) );
	}

	/**
	 * Render the Pricing section.
	 *
	 * @param \WP_User $user User being edited.
	 * @return void
	 */
	public function render( $user ): void {
		if ( ! $user instanceof \WP_User || ! Capabilities::can_manage_pricing() ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Pricing', 'businesscentralconnector' ) . '</h2>';
		$this->render_errors();
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		echo '<table class="form-table" role="presentation"><tbody>';

		foreach ( GroupRegistry::cases() as $registry ) {
			$this->render_registry_row( $user, $registry );
		}

		echo '</tbody></table>';
	}

	/**
	 * Render one registry's dropdown.
	 *
	 * @param \WP_User      $user     User being edited.
	 * @param GroupRegistry $registry Registry to render.
	 * @return void
	 */
	private function render_registry_row( \WP_User $user, GroupRegistry $registry ): void {
		$field   = self::field_for( $registry );
		$current = $this->memberships()->get( $user->ID, $registry );
		$groups  = $this->registry( $registry )->find_all();

		printf(
			'<tr><th><label for="%s">%s</label></th><td>',
			esc_attr( $field ),
			esc_html( self::label_for( $registry ) )
		);

		printf( '<select id="%s" name="%s">', esc_attr( $field ), esc_attr( $field ) );
		printf( '<option value="">%s</option>', esc_html__( '— None —', 'businesscentralconnector' ) );

		foreach ( $groups as $group ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $group->code ),
				selected( $current, $group->code, false ),
				esc_html( '' === $group->name ? $group->code : $group->code . ' — ' . $group->name )
			);
		}

		echo '</select>';

		// A code the registry no longer holds still shows, so an admin can see
		// what a deleted group left behind and clear it (PRC-AC-053). It is not
		// re-offered as a choice: selecting it again would be refused anyway.
		if ( '' !== $current && ! $this->registry( $registry )->exists( $current ) ) {
			printf(
				'<p class="description">%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: group code that no longer exists. */
						__( 'Currently "%s", which is no longer in this registry. Saving replaces it.', 'businesscentralconnector' ),
						$current
					)
				)
			);
		} else {
			printf( '<p class="description">%s</p>', esc_html( self::help_for( $registry ) ) );
		}

		echo '</td></tr>';
	}

	/**
	 * Save the submitted memberships.
	 *
	 * Both registries are always named here — the form renders both selects, so
	 * an absent one means the section was not rendered at all, not "leave it
	 * alone". The per-registry replace semantics that distinguish absent from
	 * empty matter on the API (PRC-AC-058); on this screen every save is a
	 * complete statement of both memberships.
	 *
	 * That completeness has one consequence worth knowing before touching this:
	 * the selects post the state they were *rendered* in, so on a save that also
	 * changes the user's role they can clear a membership the role default filled
	 * moments earlier in the same request. {@see RoleDefaults} re-applies itself
	 * on this hook at priority 20 for exactly that case. Anything added here that
	 * writes memberships needs to stay behind that.
	 *
	 * @param int $user_id User being saved.
	 * @return void
	 */
	public function save( $user_id ): void {
		$user_id = (int) $user_id;

		if ( ! $this->nonce_ok() || ! Capabilities::can_manage_pricing() ) {
			return;
		}

		$submitted = array();

		foreach ( GroupRegistry::cases() as $registry ) {
			$field = self::field_for( $registry );

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by nonce_ok() above.
			if ( ! isset( $_POST[ $field ] ) ) {
				continue;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- See above; Code::from_request() is the sanitizer, as codes allow any printable character.
			$submitted[ $registry->value ] = Code::from_request( wp_unslash( $_POST[ $field ] ) );
		}

		if ( array() === $submitted ) {
			return;
		}

		$written = $this->memberships()->set( $user_id, $submitted );

		if ( is_wp_error( $written ) ) {
			$this->store_errors( array( $written->get_error_message() ) );

			return;
		}

		// Every save of this screen names both registries, so most of them store
		// what was already there — a name change, a password reset, any profile
		// edit at all. Only a real move is announced: a "changed" event naming a
		// customer who did not move sends the integrator to re-read nothing,
		// which is the same silence Topics::changed() keeps for an empty id list.
		if ( ! $written ) {
			return;
		}

		// This screen writes outside the REST API (D30), so the webhook choke
		// point on the API never sees it. Fired here rather than inside
		// Membership, which the API also routes through and would double-fire
		// from. Always the admin channel: it is a wp-admin form.
		Topics::changed( Topics::MEMBERSHIP, array( $user_id ), Channel::ADMIN );
	}

	/**
	 * Hold a save's refusals for the render that follows the redirect.
	 *
	 * @param string[] $messages Refusal messages, possibly none.
	 * @return void
	 */
	private function store_errors( array $messages ): void {
		if ( array() === $messages ) {
			return;
		}

		set_transient( self::ERRORS_TRANSIENT . get_current_user_id(), array_values( array_unique( $messages ) ), MINUTE_IN_SECONDS );
	}

	/**
	 * Show and clear the refusals from the previous save.
	 *
	 * @return void
	 */
	private function render_errors(): void {
		$key      = self::ERRORS_TRANSIENT . get_current_user_id();
		$messages = get_transient( $key );

		if ( ! is_array( $messages ) || array() === $messages ) {
			return;
		}

		delete_transient( $key );

		echo '<div class="notice notice-error inline"><p>';
		echo esc_html__( 'Some group memberships could not be changed:', 'businesscentralconnector' );
		echo '</p><ul class="ul-disc">';

		foreach ( $messages as $message ) {
			echo '<li>' . esc_html( (string) $message ) . '</li>';
		}

		echo '</ul></div>';
	}

	/**
	 * The form control name carrying one registry's membership.
	 *
	 * @param GroupRegistry $registry Registry.
	 * @return string
	 */
	private static function field_for( GroupRegistry $registry ): string {
		return GroupRegistry::PRICING === $registry ? 'bccentralconnector_pricing_group' : 'bccentralconnector_line_discount_group';
	}

	/**
	 * One registry's field label.
	 *
	 * @param GroupRegistry $registry Registry.
	 * @return string
	 */
	private static function label_for( GroupRegistry $registry ): string {
		return GroupRegistry::PRICING === $registry
			? __( 'Pricing group', 'businesscentralconnector' )
			: __( 'Line discount group', 'businesscentralconnector' );
	}

	/**
	 * One registry's help text.
	 *
	 * @param GroupRegistry $registry Registry.
	 * @return string
	 */
	private static function help_for( GroupRegistry $registry ): string {
		return GroupRegistry::PRICING === $registry
			? __( 'Price lists sourced to this group set this customer\'s prices.', 'businesscentralconnector' )
			: __( 'Price lists sourced to this group set this customer\'s line discounts.', 'businesscentralconnector' );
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

	/**
	 * The repository for one registry, built on first use.
	 *
	 * Deferred so {@see self::register()}, which runs on every admin request,
	 * touches no `$wpdb`.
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

	/**
	 * Whether the section's nonce is present and valid.
	 *
	 * @return bool
	 */
	private function nonce_ok(): bool {
		return isset( $_POST[ self::NONCE_FIELD ] )
			&& (bool) wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), self::NONCE_ACTION );
	}
}
