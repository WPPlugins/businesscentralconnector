<?php
/**
 * Price lists admin list table.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Admin;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Channel;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\PriceList;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\AudienceType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Status;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceListRepository;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository\PriceRuleRepository;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * The Price lists screen (PRC-UI-001).
 *
 * A standard WordPress list table: status views, the two channel badge columns
 * (Integration / This store / Edited in store), and the lifecycle row actions.
 * It reads straight from the repository — a read has no validation or cache
 * side effects, so routing it through HTTP would buy nothing (plan D-9). The
 * lifecycle actions it renders are handled in JS against the REST API, which is
 * where every write is validated and stamped with its write channel.
 */
final class PriceListsScreen extends \WP_List_Table {

	/**
	 * Price list storage.
	 *
	 * @var PriceListRepository
	 */
	private PriceListRepository $lists;

	/**
	 * Price rule storage, for the per-list rule count.
	 *
	 * @var PriceRuleRepository
	 */
	private PriceRuleRepository $rules;

	/**
	 * Constructor.
	 *
	 * @param PriceListRepository $lists Price list storage.
	 * @param PriceRuleRepository $rules Price rule storage.
	 */
	public function __construct( PriceListRepository $lists, PriceRuleRepository $rules ) {
		$this->lists = $lists;
		$this->rules = $rules;

		parent::__construct(
			array(
				'singular' => 'price-list',
				'plural'   => 'price-lists',
				'ajax'     => false,
			)
		);
	}

	/**
	 * The columns, in order.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'cb'            => '<input type="checkbox" />',
			'name'          => __( 'Name', 'businesscentralconnector' ),
			'applies_to'    => __( 'Applies to', 'businesscentralconnector' ),
			'rules'         => __( 'Rules', 'businesscentralconnector' ),
			'status'        => __( 'Status', 'businesscentralconnector' ),
			'owner'         => __( 'Owner', 'businesscentralconnector' ),
			'updated_via'   => __( 'Updated via', 'businesscentralconnector' ),
			'date_modified' => __( 'Last updated', 'businesscentralconnector' ),
		);
	}

	/**
	 * The row-selection checkbox (PRC-R-033).
	 *
	 * @param PriceList $item Current row.
	 * @return string
	 */
	public function column_cb( $item ): string {
		return sprintf( '<input type="checkbox" name="price-list[]" value="%d" />', (int) $item->id );
	}

	/**
	 * The bulk actions the table offers (PRC-R-033).
	 *
	 * Core renders the dropdown, its nonce and the select-all behaviour; the
	 * selection itself is applied by JS against the price-lists batch endpoint,
	 * in table order, so each activation participates in the cross-list
	 * duplicate check of the ones after it (AC-065) and every write stays on the
	 * one validated path (plan D-9).
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions(): array {
		return array(
			'activate'   => __( 'Activate', 'businesscentralconnector' ),
			'deactivate' => __( 'Deactivate', 'businesscentralconnector' ),
			'delete'     => __( 'Delete', 'businesscentralconnector' ),
		);
	}

	/**
	 * The status filter links above the table.
	 *
	 * @return array<string, string>
	 */
	protected function get_views(): array {
		$current = $this->current_status();
		$counts  = array(
			''                      => $this->lists->count(),
			Status::DRAFT->value    => $this->lists->count( array( 'status' => Status::DRAFT->value ) ),
			Status::ACTIVE->value   => $this->lists->count( array( 'status' => Status::ACTIVE->value ) ),
			Status::INACTIVE->value => $this->lists->count( array( 'status' => Status::INACTIVE->value ) ),
		);

		$labels = array(
			''                      => __( 'All', 'businesscentralconnector' ),
			Status::DRAFT->value    => __( 'Draft', 'businesscentralconnector' ),
			Status::ACTIVE->value   => __( 'Active', 'businesscentralconnector' ),
			Status::INACTIVE->value => __( 'Inactive', 'businesscentralconnector' ),
		);

		$views = array();

		foreach ( $labels as $status => $label ) {
			$args = '' === $status ? array( 'status' => false ) : array( 'status' => $status );

			$views[ '' === $status ? 'all' : $status ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( Menu::url( $args ) ),
				$status === $current ? ' class="current"' : '',
				esc_html( $label ),
				(int) $counts[ $status ]
			);
		}

		return $views;
	}

	/**
	 * Load the current page of price lists.
	 *
	 * @return void
	 */
	public function prepare_items(): void {
		$per_page = 20;
		$page     = max( 1, (int) $this->get_pagenum() );
		$status   = $this->current_status();

		$filters = '' === $status ? array() : array( 'status' => $status );
		$args    = array(
			'limit'   => $per_page,
			'offset'  => ( $page - 1 ) * $per_page,
			'orderby' => 'date_modified',
			'order'   => 'desc',
		);

		$this->items           = $this->lists->find_all( $filters, $args );
		$this->_column_headers = array( $this->get_columns(), array(), array() );

		$total = $this->lists->count( $filters );

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);
	}

	/**
	 * The primary column: description, with the lifecycle row actions.
	 *
	 * @param PriceList $item Current row.
	 * @return string
	 */
	public function column_name( $item ): string {
		$edit_url = Menu::url(
			array(
				'action' => 'edit',
				'list'   => (string) $item->id,
			)
		);

		$title = sprintf(
			'<a class="row-title" href="%s">%s</a>',
			esc_url( $edit_url ),
			esc_html( '' === $item->name ? __( '(no name)', 'businesscentralconnector' ) : $item->name )
		);

		return $title . $this->row_actions( $this->build_row_actions( $item ) );
	}

	/**
	 * The audience the list's rules inherit.
	 *
	 * @param PriceList $item Current row.
	 * @return string
	 */
	public function column_applies_to( $item ): string {
		return esc_html( self::audience_label( $item->audience_type, $item->audience_value ) );
	}

	/**
	 * The number of rules in the list.
	 *
	 * @param PriceList $item Current row.
	 * @return string
	 */
	public function column_rules( $item ): string {
		// Note: one count query per row (<= 20 rows/page in wp-admin); batch
		// into a single grouped count if the page size ever grows.
		return (string) $this->rules->count_by_list( (int) $item->id );
	}

	/**
	 * The lifecycle status pill.
	 *
	 * @param PriceList $item Current row.
	 * @return string
	 */
	public function column_status( $item ): string {
		$variants = array(
			Status::DRAFT->value    => 'pending',
			Status::ACTIVE->value   => 'success',
			Status::INACTIVE->value => 'neutral',
		);

		return sprintf(
			'<span class="bccentralconnector-pill bccentralconnector-pill--%s">%s</span>',
			esc_attr( $variants[ $item->status->value ] ),
			esc_html( self::status_label( $item->status ) )
		);
	}

	/**
	 * The owner badge — who created the list (PRC-R-019).
	 *
	 * Immutable, and the only one of the two that protects anything: a machine
	 * write against an admin-owned row needs the force flag.
	 *
	 * @param PriceList $item Current row.
	 * @return string
	 */
	public function column_owner( $item ): string {
		return self::channel_badge( $item->owner );
	}

	/**
	 * The updated-via badge — who last wrote the list (PRC-R-019).
	 *
	 * Flips on every write, including the store's own edit of a machine-owned
	 * list, which is exactly why it guards nothing.
	 *
	 * @param PriceList $item Current row.
	 * @return string
	 */
	public function column_updated_via( $item ): string {
		return self::channel_badge( $item->updated_via );
	}

	/**
	 * One channel stamp as a badge.
	 *
	 * @param Channel $channel Channel stamp.
	 * @return string
	 */
	private static function channel_badge( Channel $channel ): string {
		return sprintf( '<span class="bccentralconnector-pill bccentralconnector-pill--neutral">%s</span>', esc_html( $channel->label() ) );
	}

	/**
	 * The last-updated date.
	 *
	 * @param PriceList $item Current row.
	 * @return string
	 */
	public function column_date_modified( $item ): string {
		if ( null === $item->date_modified ) {
			return '&mdash;';
		}

		$timestamp = strtotime( $item->date_modified );

		return false === $timestamp ? '&mdash;' : esc_html( wp_date( get_option( 'date_format' ), $timestamp ) );
	}

	/**
	 * Fallback for any column without a dedicated method.
	 *
	 * @param PriceList $item        Current row.
	 * @param string    $column_name Column key.
	 * @return string
	 */
	public function column_default( $item, $column_name ): string {
		return '';
	}

	/**
	 * The message shown when no lists exist (§6.1.7, D26).
	 *
	 * First-run guidance is screen-local and stays that way: it explains the
	 * screen it is on and points at the two registries a list is aimed at. An
	 * admin-wide notice would follow a store owner around wp-admin for a
	 * feature they may never have opened.
	 *
	 * @return void
	 */
	public function no_items(): void {
		esc_html_e( 'No price lists yet. A price list holds the rules that price one audience — everyone, one customer, or a customer group — and its rules apply only once the list is activated.', 'businesscentralconnector' );

		printf(
			' <a href="%s">%s</a> · <a href="%s">%s</a>',
			esc_url( Menu::url( array( 'tab' => Menu::TAB_PRICING_GROUPS ) ) ),
			esc_html__( 'Pricing groups', 'businesscentralconnector' ),
			esc_url( Menu::url( array( 'tab' => Menu::TAB_DISCOUNT_CLASSES ) ) ),
			esc_html__( 'Discount classes', 'businesscentralconnector' )
		);
	}

	/**
	 * Build the row actions for a list, honouring its lifecycle state.
	 *
	 * The write actions carry only data attributes: JS runs them against the REST
	 * API, so the channel stamps and PRC-R-020 gate live in one place. An active
	 * list offers Deactivate but never Delete (PRC-R-020 / AC-007, AC-010).
	 *
	 * @param PriceList $item Current row.
	 * @return array<string, string>
	 */
	private function build_row_actions( PriceList $item ): array {
		$id      = (int) $item->id;
		$actions = array(
			'edit' => sprintf(
				'<a href="%s">%s</a>',
				esc_url(
					Menu::url(
						array(
							'action' => 'edit',
							'list'   => (string) $id,
						)
					)
				),
				esc_html__( 'Edit', 'businesscentralconnector' )
			),
		);

		if ( Status::ACTIVE === $item->status ) {
			$actions['deactivate'] = $this->action_button( 'deactivate', $id, __( 'Deactivate', 'businesscentralconnector' ) );
		} else {
			$actions['activate'] = $this->action_button( 'activate', $id, __( 'Activate', 'businesscentralconnector' ) );
		}

		$actions['duplicate'] = $this->action_button( 'duplicate', $id, __( 'Duplicate', 'businesscentralconnector' ) );

		if ( Status::ACTIVE !== $item->status ) {
			$actions['delete'] = $this->action_button( 'delete', $id, __( 'Delete', 'businesscentralconnector' ), 'delete' );
		}

		return $actions;
	}

	/**
	 * A JS-driven row-action link.
	 *
	 * @param string $action Action slug the JS dispatches on.
	 * @param int    $id     List id.
	 * @param string $label  Visible label.
	 * @param string $css_class  Extra CSS class (e.g. "delete").
	 * @return string
	 */
	private function action_button( string $action, int $id, string $label, string $css_class = '' ): string {
		return sprintf(
			'<a href="#" class="bccentralconnector-list-action%s" data-action="%s" data-id="%d">%s</a>',
			'' === $css_class ? '' : ' ' . esc_attr( $css_class ),
			esc_attr( $action ),
			$id,
			esc_html( $label )
		);
	}

	/**
	 * The status filter currently selected.
	 *
	 * @return string
	 */
	private function current_status(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status filter, no state change.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';

		return null === Status::tryFrom( $status ) ? '' : $status;
	}

	/**
	 * The translated label for a lifecycle status.
	 *
	 * Lives here, with the other label helpers, so the list table and the editor
	 * name a status identically — and so no screen falls back to printing the
	 * raw enum value, which no locale would translate.
	 *
	 * @param Status $status Lifecycle state.
	 * @return string
	 */
	public static function status_label( Status $status ): string {
		$labels = array(
			Status::DRAFT->value    => __( 'Draft', 'businesscentralconnector' ),
			Status::ACTIVE->value   => __( 'Active', 'businesscentralconnector' ),
			Status::INACTIVE->value => __( 'Inactive', 'businesscentralconnector' ),
		);

		return $labels[ $status->value ];
	}

	/**
	 * A human-readable "applies to" label for an audience.
	 *
	 * A customer is named, not numbered: a bare id tells a store owner nothing
	 * about whose terms they are reading. The name is the username, the same one
	 * {@see SearchField::customer_label()} shows in the audience field this row
	 * links to — a display name is not unique and a customer who never checked
	 * out has none, so the two screens would otherwise name one customer twice.
	 * The id stays alongside it because the price-list audience field is
	 * addressed *by* id, so the row has to hand over the value it asks for. A
	 * customer who no longer exists has no name to show and falls back to the id
	 * alone, which is also how it reads as gone.
	 *
	 * A group audience names its registry, because the same code in the other
	 * registry is a different group (PRC-R-029) and "Group: GOLD" alone would not
	 * say which one this list prices for.
	 *
	 * @param AudienceType $audience_type  Audience kind.
	 * @param string       $audience_value Customer id or group code.
	 * @return string
	 */
	public static function audience_label( AudienceType $audience_type, string $audience_value ): string {
		if ( AudienceType::PRICING_GROUP === $audience_type ) {
			/* translators: %s: pricing group code. */
			return sprintf( __( 'Pricing group: %s', 'businesscentralconnector' ), $audience_value );
		}

		if ( AudienceType::LINE_DISCOUNT_GROUP === $audience_type ) {
			/* translators: %s: line discount group code. */
			return sprintf( __( 'Line discount group: %s', 'businesscentralconnector' ), $audience_value );
		}

		if ( AudienceType::CUSTOMER !== $audience_type ) {
			return __( 'Everyone', 'businesscentralconnector' );
		}

		$customer = get_userdata( (int) $audience_value );

		if ( false === $customer ) {
			/* translators: %s: customer user id. */
			return sprintf( __( 'Customer #%s', 'businesscentralconnector' ), $audience_value );
		}

		return sprintf(
			/* translators: 1: customer username, 2: customer user id. */
			__( 'Customer: %1$s (#%2$s)', 'businesscentralconnector' ),
			$customer->user_login,
			$audience_value
		);
	}
}
