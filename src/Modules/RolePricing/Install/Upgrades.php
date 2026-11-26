<?php
/**
 * B2B Pricing schema upgrades.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Install;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Cache\CacheGeneration;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Classes\ClassAssignment;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\AudienceType;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * The explicit steps dbDelta cannot take on its own (spec §5.3).
 *
 * Each step runs before dbDelta, only on a site whose stored schema version is
 * older than the step, and is safe to re-run: a step that failed halfway leaves
 * the version unrecorded, and the next admin request starts it again.
 */
final class Upgrades {

	/**
	 * Run every step the stored schema version still needs.
	 *
	 * @param string $from Stored schema version.
	 * @return bool True when every step applied.
	 */
	public static function run( string $from ): bool {
		if ( version_compare( $from, '6', '<' ) ) {
			return self::to_6();
		}

		return true;
	}

	/**
	 * Version 6: registry ids and Business Central codes (PRC-R-040, PRC-R-041).
	 *
	 * Every stored code is upper-cased first — registry rows, list audiences,
	 * rule classes and the membership and product meta that name them — so the
	 * binary-collated columns that follow still match what they matched before.
	 * Version 5 only ever accepted `[A-Za-z0-9_-]` and held codes unique
	 * regardless of case, so upper-casing can neither collide two codes nor
	 * disagree with {@see \Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Code::normalize()}.
	 *
	 * Then each registry swaps its code primary key for an auto-increment `id`,
	 * drops the lower-cased `code_key` that normalized storage makes redundant,
	 * and binary-collates `code`, and the two reference columns are
	 * binary-collated too. Every ALTER is skipped where the table already has
	 * the shape it would produce: that is what makes a retry after a failed ALTER
	 * safe, and it keeps a re-run from issuing DDL at all — MySQL commits the
	 * open transaction on any ALTER, temporary tables included.
	 *
	 * @return bool
	 */
	private static function to_6(): bool {
		global $wpdb;

		$binary = Schema::binary_collation();
		$lists  = Schema::table( 'bccentralconnector_price_lists' );
		$rules  = Schema::table( 'bccentralconnector_price_rules' );

		$statements = array();

		foreach ( array( 'bccentralconnector_discount_classes', 'bccentralconnector_pricing_groups', 'bccentralconnector_line_discount_groups' ) as $registry ) {
			$table = Schema::table( $registry );

			if ( ! self::has_column( $table, 'code_key' ) ) {
				continue;
			}

			$statements[] = "UPDATE `{$table}` SET code = UPPER(TRIM(code))";
			$statements[] = "ALTER TABLE `{$table}`
				DROP PRIMARY KEY,
				DROP COLUMN code_key,
				ADD COLUMN id bigint(20) unsigned NOT NULL auto_increment FIRST,
				ADD PRIMARY KEY (id),
				MODIFY code varchar(20) {$binary} NOT NULL,
				ADD UNIQUE KEY code (code)";
		}

		$statements[] = $wpdb->prepare(
			"UPDATE `{$lists}` SET audience_value = UPPER(TRIM(audience_value)) WHERE audience_type IN (%s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is internal.
			AudienceType::PRICING_GROUP->value,
			AudienceType::LINE_DISCOUNT_GROUP->value
		);
		$statements[] = "UPDATE `{$rules}` SET discount_class = UPPER(TRIM(discount_class)) WHERE discount_class <> ''";

		if ( ! self::is_binary( $lists, 'audience_value' ) ) {
			$statements[] = "ALTER TABLE `{$lists}` MODIFY audience_value varchar(100) {$binary} NOT NULL default ''";
		}

		if ( ! self::is_binary( $rules, 'discount_class' ) ) {
			$statements[] = "ALTER TABLE `{$rules}` MODIFY discount_class varchar(20) {$binary} NOT NULL default ''";
		}

		$statements[] = $wpdb->prepare(
			"UPDATE {$wpdb->usermeta} SET meta_value = UPPER(TRIM(meta_value)) WHERE meta_key IN (%s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table name.
			GroupRegistry::PRICING->meta_key(),
			GroupRegistry::LINE_DISCOUNT->meta_key()
		);
		$statements[] = $wpdb->prepare(
			"UPDATE {$wpdb->postmeta} SET meta_value = UPPER(TRIM(meta_value)) WHERE meta_key = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table name.
			ClassAssignment::META_KEY
		);

		foreach ( $statements as $statement ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- One-off schema upgrade; identifiers are internal and values are bound above.
			if ( false === $wpdb->query( $statement ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A half-applied upgrade makes every later query fail silently; it must be diagnosable.
				error_log( sprintf( 'Business Central Connector: upgrading the B2B Pricing schema to version 6 failed (%s). The upgrade will be retried.', (string) $wpdb->last_error ) );

				return false;
			}
		}

		// The meta was rewritten past the object cache, which still holds the
		// old casing for any user or product it has loaded.
		wp_cache_flush();
		CacheGeneration::bump();

		return true;
	}

	/**
	 * Whether a table has a column.
	 *
	 * @param string $table  Fully-qualified table name.
	 * @param string $column Column name.
	 * @return bool
	 */
	private static function has_column( string $table, string $column ): bool {
		return null !== self::column( $table, $column );
	}

	/**
	 * Whether a column already compares byte for byte.
	 *
	 * @param string $table  Fully-qualified table name.
	 * @param string $column Column name.
	 * @return bool
	 */
	private static function is_binary( string $table, string $column ): bool {
		$definition = self::column( $table, $column );

		return null !== $definition && str_ends_with( (string) ( $definition->Collation ?? '' ), '_bin' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL's own column name.
	}

	/**
	 * One column's definition, or null when the table lacks it.
	 *
	 * `SHOW FULL COLUMNS` rather than `information_schema`: the WordPress test
	 * suite's temporary tables are invisible to the latter.
	 *
	 * @param string $table  Fully-qualified table name.
	 * @param string $column Column name.
	 * @return object|null
	 */
	private static function column( string $table, string $column ): ?object {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema probe of this module's own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SHOW FULL COLUMNS FROM %i LIKE %s', $table, $column ) );

		return is_object( $row ) ? $row : null;
	}
}
