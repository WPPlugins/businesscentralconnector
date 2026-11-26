<?php
/**
 * B2B Pricing uninstall cleanup (§6.6.3).
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Install;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Cache\CacheGeneration;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Classes\ClassAssignment;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Removes the module's own data when the store asked for it.
 *
 * Opt-in, and off by default: contract prices are not reconstructible from a
 * products backup, and a plugin is often deleted only to be reinstalled. So the
 * default path here does nothing at all.
 *
 * Scope is "the module's own artifacts" — its five tables, its options, and its
 * product and user meta. The user meta, the customers' group memberships, is
 * shared by every site of a network, so there it is left to
 * {@see \Synfynal\BusinessCentralConnector\Uninstall::run_everywhere()}, which
 * deletes it only once every site opted in.
 *
 * Deliberately *not* in scope: the pricing meta on placed orders. That records
 * what a customer was actually charged, which outlives the plugin that computed
 * it (PRC-R-015).
 *
 * The module creates no WordPress roles any more, so there are none to remove:
 * customer groups are pricing data and grant no capability (PRC-R-029).
 *
 * Nothing under the `b2bwfw` prefix is touched: those names belong to the
 * B2B Wholesale for WooCommerce plugin, which can be installed next to this
 * one and removes its own data when it is deleted.
 */
final class Uninstaller {

	/**
	 * Delete the module's data if the store opted in.
	 *
	 * @return bool True when data was deleted, false when the setting kept it.
	 */
	public static function run(): bool {
		if ( ! Settings::delete_data_on_uninstall() ) {
			return false;
		}

		// First, and ahead of the tables it describes: this is the option
		// {@see Installer::maybe_install()} reads to decide the schema is already
		// there. A sweep cut short below — a meta delete that outruns the request,
		// a multisite loop that dies mid-network — would otherwise leave it
		// claiming "installed at v2" against tables that are gone, and a
		// reactivated plugin would then skip the install and fail every query
		// silently. It is deleted again in the sweep, which keeps that inventory
		// complete; a second delete_option() is a no-op.
		delete_option( Installer::VERSION_OPTION );

		self::drop_tables();
		self::delete_meta();
		self::delete_options();

		return true;
	}

	/**
	 * Drop the module's five tables.
	 *
	 * @return void
	 */
	private static function drop_tables(): void {
		global $wpdb;

		foreach ( Schema::TABLES as $suffix ) {
			$table = Schema::table( $suffix );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall drops this module's own tables, and only when the store asked to delete its data.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
	}

	/**
	 * Delete the module's product meta, and on a single site its user meta.
	 *
	 * @return void
	 */
	private static function delete_meta(): void {
		delete_post_meta_by_key( ClassAssignment::META_KEY );

		// On a network, Uninstall::run_everywhere() deletes them instead; keep the two checks complementary.
		if ( ! is_multisite() ) {
			self::delete_group_memberships();
		}
	}

	/**
	 * Delete every customer's group memberships, on every user.
	 *
	 * @return void
	 */
	public static function delete_group_memberships(): void {
		$user_meta = array_map(
			static fn( GroupRegistry $registry ): string => $registry->meta_key(),
			GroupRegistry::cases()
		);

		foreach ( $user_meta as $meta_key ) {
			delete_metadata( 'user', 0, $meta_key, '', true );
		}
	}

	/**
	 * Delete every option the module owns.
	 *
	 * Last, so the settings it reads its own behaviour from are still readable
	 * while the sweep above runs.
	 *
	 * @return void
	 */
	private static function delete_options(): void {
		$options = array_merge(
			Settings::OPTIONS,
			array( CacheGeneration::OPTION, Installer::VERSION_OPTION )
		);

		foreach ( $options as $option ) {
			delete_option( $option );
		}
	}
}
