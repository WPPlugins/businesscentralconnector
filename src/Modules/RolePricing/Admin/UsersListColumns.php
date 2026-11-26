<?php
/**
 * Group columns and filters on the Users list.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Admin;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Code;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Groups\Membership;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\CustomerGroupRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\Settings;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Support\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * "Show me this group's customers", answered on the Users list (PRC-R-039).
 *
 * Two columns and two filter dropdowns, one per registry, read-only over the
 * membership meta. Assignment stays where it is written — the profile's Pricing
 * section and the membership API — so nothing here changes data.
 *
 * The columns are deliberately **not sortable**. Sorting the Users list by a
 * membership means a meta join, which drops every user without a membership
 * from the result and pays for an unindexed sort; filtering answers the question
 * people actually ask, so that is what ships.
 */
final class UsersListColumns {

	/**
	 * Membership reads.
	 *
	 * @var Membership|null
	 */
	private ?Membership $memberships;

	/**
	 * Constructor.
	 *
	 * @param Membership|null $memberships Membership reads; built on demand when null.
	 */
	public function __construct( ?Membership $memberships = null ) {
		$this->memberships = $memberships;
	}

	/**
	 * Wire the Users list.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'manage_users_columns', array( $this, 'add_columns' ) );
		add_filter( 'manage_users_custom_column', array( $this, 'column_value' ), 10, 3 );
		add_action( 'restrict_manage_users', array( $this, 'render_filters' ) );
		add_action( 'pre_get_users', array( $this, 'filter_query' ) );
	}

	/**
	 * Add the two membership columns.
	 *
	 * @param array<string, string> $columns Users-list columns.
	 * @return array<string, string>
	 */
	public function add_columns( $columns ) {
		if ( ! is_array( $columns ) || ! self::available() ) {
			return $columns;
		}

		foreach ( GroupRegistry::cases() as $registry ) {
			$columns[ self::column_for( $registry ) ] = self::label_for( $registry );
		}

		return $columns;
	}

	/**
	 * Fill one membership column for one user.
	 *
	 * @param string $value       Column content so far.
	 * @param string $column_name Column being rendered.
	 * @param int    $user_id     User of the row.
	 * @return string
	 */
	public function column_value( $value, $column_name, $user_id ) {
		foreach ( GroupRegistry::cases() as $registry ) {
			if ( self::column_for( $registry ) === $column_name ) {
				return esc_html( $this->memberships()->get( (int) $user_id, $registry ) );
			}
		}

		return $value;
	}

	/**
	 * Render the two filter dropdowns above the list.
	 *
	 * @param string $which Which tablenav is rendering ("top" or "bottom").
	 * @return void
	 */
	public function render_filters( $which ): void {
		if ( 'top' !== $which || ! self::available() ) {
			return;
		}

		foreach ( GroupRegistry::cases() as $registry ) {
			$this->render_filter( $registry );
		}

		submit_button( __( 'Filter', 'businesscentralconnector' ), '', 'bccentralconnector-filter-users', false );
	}

	/**
	 * Narrow the list to the selected memberships.
	 *
	 * Both filters combine, because "GOLD customers who are also on BASE terms"
	 * is a question the two dropdowns plainly offer and would be a lie to ignore.
	 *
	 * @param \WP_User_Query $query User query being run.
	 * @return void
	 */
	public function filter_query( $query ): void {
		if ( ! $this->is_users_list() || ! $query instanceof \WP_User_Query ) {
			return;
		}

		$meta = array();

		foreach ( GroupRegistry::cases() as $registry ) {
			$code = $this->selected( $registry );

			if ( '' === $code ) {
				continue;
			}

			// Binary: the site collation folds accents, so `CACAK` would
			// otherwise list `ČAČAK`'s members too (PRC-R-040).
			$meta[] = array(
				'key'   => $registry->meta_key(),
				'value' => $code,
				'type'  => 'BINARY',
			);
		}

		if ( array() === $meta ) {
			return;
		}

		$existing = $query->get( 'meta_query' );
		$existing = is_array( $existing ) ? $existing : array();

		// Nested rather than merged: a meta query already on the request carries
		// its own `relation`, and flattening ours into an `OR` one would turn a
		// filter that narrows the list into one that widens it.
		$clauses = array( 'relation' => 'AND' );

		if ( array() !== $existing ) {
			$clauses[] = $existing;
		}

		$query->set( 'meta_query', array_merge( $clauses, $meta ) );
	}

	/**
	 * Render one registry's filter dropdown.
	 *
	 * @param GroupRegistry $registry Registry to offer.
	 * @return void
	 */
	private function render_filter( GroupRegistry $registry ): void {
		$field    = self::column_for( $registry );
		$selected = $this->selected( $registry );

		printf(
			'<label class="screen-reader-text" for="%1$s">%2$s</label><select id="%1$s" name="%1$s">',
			esc_attr( $field ),
			esc_html( self::label_for( $registry ) )
		);

		printf( '<option value="">%s</option>', esc_html( self::any_label( $registry ) ) );

		foreach ( ( new CustomerGroupRepository( $registry ) )->find_all() as $group ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $group->code ),
				selected( $selected, $group->code, false ),
				esc_html( '' === $group->name ? $group->code : $group->code . ' — ' . $group->name )
			);
		}

		echo '</select>';
	}

	/**
	 * The code selected in one registry's filter, if any.
	 *
	 * @param GroupRegistry $registry Registry to read.
	 * @return string
	 */
	private function selected( GroupRegistry $registry ): string {
		$field = self::column_for( $registry );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only list filter, no state change; Code::from_request() is the sanitizer, as codes allow any printable character.
		return isset( $_GET[ $field ] ) ? Code::from_request( wp_unslash( $_GET[ $field ] ) ) : '';
	}

	/**
	 * Whether the current request is the Users list screen.
	 *
	 * Checked against `$pagenow` rather than the query alone: `pre_get_users`
	 * fires for every user query in wp-admin, and narrowing an unrelated one —
	 * an author dropdown, a REST read — to a group's members would be a bug
	 * nobody would look for here.
	 *
	 * @return bool
	 */
	private function is_users_list(): bool {
		global $pagenow;

		return is_admin() && 'users.php' === $pagenow && self::available();
	}

	/**
	 * Whether the columns and filters belong on this request.
	 *
	 * Checked at hook time, not at registration, so the master switch takes
	 * effect on the next load. Off means stock WordPress: memberships are kept
	 * but nothing in this module reports on them (PRC-R-026).
	 *
	 * @return bool
	 */
	private static function available(): bool {
		return Settings::module_enabled() && Capabilities::can_manage_pricing();
	}

	/**
	 * One registry's column key, which is also its filter's control name.
	 *
	 * @param GroupRegistry $registry Registry.
	 * @return string
	 */
	private static function column_for( GroupRegistry $registry ): string {
		return GroupRegistry::PRICING === $registry ? 'bccentralconnector_pricing_group' : 'bccentralconnector_line_discount_group';
	}

	/**
	 * One registry's column heading.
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
	 * One registry's "no filter" option.
	 *
	 * @param GroupRegistry $registry Registry.
	 * @return string
	 */
	private static function any_label( GroupRegistry $registry ): string {
		return GroupRegistry::PRICING === $registry
			? __( 'All pricing groups', 'businesscentralconnector' )
			: __( 'All line discount groups', 'businesscentralconnector' );
	}

	/**
	 * Membership reads, built on first use.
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
