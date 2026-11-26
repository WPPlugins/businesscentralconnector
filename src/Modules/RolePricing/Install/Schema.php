<?php
/**
 * B2B Pricing table definitions.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Install;

defined( 'ABSPATH' ) || exit;

/**
 * The module's five custom tables.
 *
 * Custom tables rather than post meta because resolution must be one indexed
 * query per asset and audience set, and because integrators delta-read on
 * `owner` + `date_modified` — the sanctioned sweep filter pair of §6.5, which
 * `owner_modified` exists to serve (spec §5.1, §5.3).
 *
 * A list and a rule each carry both channel stamps of PRC-R-019 — `owner`,
 * written once at creation, and `updated_via`, rewritten on every write. The
 * registries carry only `updated_via`: nothing guards a write against a
 * registry row, so there is no immutable fact for an `owner` column to hold.
 *
 * Every index here is driven by a query the engine actually runs: the
 * `(status, discount_class)` index keeps class rules off a table scan,
 * `(status, target_type)` does the same for the all-products branch of
 * PRC-R-003, which filters on the type alone, and `(list_id, target_type,
 * target_id)` serves the natural-key upsert, which addresses one rule inside
 * one list.
 *
 * The three registries — discount classes, pricing groups and line-discount
 * groups — are addressed by a numeric `id` and carry their code as a unique
 * natural key. Every column holding a code — the registries' own, a list's
 * audience value and a rule's class — is binary-collated (PRC-R-040). Codes
 * are stored normalized, so case is already folded before they reach the
 * table; what the binary collation adds is that accents are *not*: the site's
 * default collation would make `CACAK` and `ČAČAK` one key, collide them on
 * the unique index and match one's prices for the other.
 */
final class Schema {

	/**
	 * Table name suffixes, appended to the site's table prefix.
	 *
	 * @var string[]
	 */
	public const TABLES = array(
		'bccentralconnector_price_lists',
		'bccentralconnector_price_rules',
		'bccentralconnector_discount_classes',
		'bccentralconnector_pricing_groups',
		'bccentralconnector_line_discount_groups',
	);

	/**
	 * Fully-qualified name of one of the module's tables.
	 *
	 * @param string $suffix Table suffix, e.g. "bccentralconnector_price_lists".
	 * @return string
	 */
	public static function table( string $suffix ): string {
		global $wpdb;

		return $wpdb->prefix . $suffix;
	}

	/**
	 * Create or update every table via dbDelta.
	 *
	 * Idempotent: dbDelta only issues the statements needed to reach the
	 * declared shape, so running this on every upgrade is safe.
	 *
	 * Failure is reported rather than swallowed, and the check is a *second pass*
	 * of dbDelta rather than `$wpdb->last_error`. dbDelta runs its statements in
	 * one loop and `wpdb::query()` clears `last_error` at the top of every query,
	 * so reading it once at the end only ever sees the last statement — an ALTER
	 * that the server rejected mid-batch would be invisible behind a trailing
	 * index that applied. A second pass reports what is *still* pending instead,
	 * and comes back empty only once the declared shape is actually live.
	 * Probing for the tables ourselves is not an option — the WordPress test
	 * suite's TEMPORARY tables are invisible to `SHOW TABLES` and
	 * `information_schema`, so the probe would fail on tables that plainly exist.
	 *
	 * @return bool True when every statement applied cleanly.
	 */
	public static function create_tables(): bool {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		foreach ( self::statements() as $statement ) {
			dbDelta( $statement );

			// Kept for the log only: on a rejected CREATE it carries the server's
			// reason, which the pending list does not.
			$error   = (string) $wpdb->last_error;
			$pending = dbDelta( $statement );

			if ( array() !== $pending ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A half-created schema makes every later query fail silently; it must be diagnosable.
				error_log(
					sprintf(
						'Business Central Connector: creating or upgrading a B2B Pricing table failed (%s). Still outstanding: %s. The schema version is left unrecorded and the install will be retried.',
						'' === $error ? 'no server error reported' : $error,
						implode( '; ', $pending )
					)
				);

				return false;
			}
		}

		return true;
	}

	/**
	 * The column collation clause that compares codes byte for byte.
	 *
	 * Built from the connection's character set so a site still on `utf8` gets
	 * `utf8_bin` rather than a collation its tables cannot use. The character
	 * set is named too: an upgrade's MODIFY otherwise inherits the table's own,
	 * which an older table may not share. Empty when the site declares no
	 * character set, where MySQL's default applies.
	 *
	 * @return string
	 */
	public static function binary_collation(): string {
		global $wpdb;

		$charset = (string) $wpdb->charset;

		return '' === $charset ? '' : 'CHARACTER SET ' . $charset . ' COLLATE ' . $charset . '_bin';
	}

	/**
	 * The CREATE TABLE statements, in dbDelta's expected formatting.
	 *
	 * The binary collation below only shapes a fresh table: dbDelta compares a
	 * column's type but not its collation, so an existing table is converted by
	 * {@see Upgrades} instead.
	 *
	 * @return string[]
	 */
	public static function statements(): array {
		global $wpdb;

		$collate = $wpdb->get_charset_collate();
		$binary  = self::binary_collation();

		$statements   = array();
		$statements[] = 'CREATE TABLE ' . self::table( 'bccentralconnector_price_lists' ) . " (
			id bigint(20) unsigned NOT NULL auto_increment,
			updated_via varchar(20) NOT NULL default 'admin',
			owner varchar(20) NOT NULL default 'admin',
			name varchar(255) NOT NULL default '',
			audience_type varchar(20) NOT NULL default 'all_customers',
			audience_value varchar(100) $binary NOT NULL default '',
			amount_type varchar(20) NOT NULL default 'price',
			date_start date default NULL,
			date_end date default NULL,
			allow_line_discount tinyint(1) NOT NULL default 1,
			status varchar(20) NOT NULL default 'draft',
			date_created datetime default NULL,
			date_modified datetime default NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY date_modified (date_modified),
			KEY owner_modified (owner,date_modified)
		) $collate;";

		// Audience (audience_type/audience_value) lives on the price list, not the
		// rule (spec §5.1): every rule applies to whoever its list targets, so it
		// is absent here.
		//
		// Three status indexes rather than one because PRC-R-003 branches on the
		// target: product and variation rules key on (type, id), class rules on
		// the class code, and the all-products branch on the type alone. §5.3
		// requires each to be "one more constant branch on the same index", not a
		// scan.
		//
		// `list_target` addresses one rule inside one list, which is the upsert's
		// own lookup (PRC-R-026): replace mode runs it once per payload line, so
		// on the list_id index alone a sweep would rescan every rule of the list
		// for every line it pushes. The list_id-only index it replaces is its
		// leftmost prefix, so the by-list reads still use it.
		$statements[] = 'CREATE TABLE ' . self::table( 'bccentralconnector_price_rules' ) . " (
			id bigint(20) unsigned NOT NULL auto_increment,
			list_id bigint(20) unsigned NOT NULL default 0,
			updated_via varchar(20) NOT NULL default 'admin',
			owner varchar(20) NOT NULL default 'admin',
			target_type varchar(20) NOT NULL default 'product',
			target_id bigint(20) unsigned NOT NULL default 0,
			discount_class varchar(20) $binary NOT NULL default '',
			min_quantity decimal(19,4) NOT NULL default 0,
			date_start date default NULL,
			date_end date default NULL,
			amount_type varchar(20) NOT NULL default 'price',
			unit_price decimal(19,4) default NULL,
			line_discount_pct decimal(7,4) default NULL,
			allow_line_discount tinyint(1) NOT NULL default 1,
			status varchar(20) NOT NULL default 'draft',
			date_created datetime default NULL,
			date_modified datetime default NULL,
			PRIMARY KEY  (id),
			KEY status_target (status,target_type,target_id),
			KEY status_class (status,discount_class),
			KEY status_target_type (status,target_type),
			KEY list_target (list_id,target_type,target_id),
			KEY owner_modified (owner,date_modified)
		) $collate;";

		foreach ( array( 'bccentralconnector_discount_classes', 'bccentralconnector_pricing_groups', 'bccentralconnector_line_discount_groups' ) as $registry ) {
			$statements[] = 'CREATE TABLE ' . self::table( $registry ) . " (
			id bigint(20) unsigned NOT NULL auto_increment,
			code varchar(20) $binary NOT NULL,
			name varchar(255) NOT NULL default '',
			updated_via varchar(20) NOT NULL default 'admin',
			date_created datetime default NULL,
			date_modified datetime default NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY code (code)
		) $collate;";
		}

		return $statements;
	}
}
