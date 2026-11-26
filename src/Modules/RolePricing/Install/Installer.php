<?php
/**
 * B2B Pricing installer.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the module's tables and drives schema upgrades.
 *
 * A stored version key is the upgrade driver (spec §5.3). The `init` check is
 * what actually installs, on a fresh activation and after an update alike:
 * the plugin's own modules are not registered during the activation request
 * itself, and an automatic update runs no activation at all. It runs on every
 * request, so the tables exist before the first REST call, not only once
 * someone opens wp-admin. After a failed install it waits a few minutes before
 * trying again, so a schema that cannot land does not log on every request.
 */
final class Installer {

	/**
	 * Option holding the installed schema version.
	 *
	 * @var string
	 */
	public const VERSION_OPTION = 'bccentralconnector_role_pricing_db_version';

	/**
	 * Transient set while a failed install waits for its next attempt.
	 *
	 * @var string
	 */
	public const RETRY_TRANSIENT = 'bccentralconnector_role_pricing_install_retry';

	/**
	 * Current schema version. Bump when a table definition changes.
	 *
	 * Version 5 is the released baseline: the pre-release reset that dropped and
	 * recreated everything below it is gone (plan D-10, settled in Segment 25),
	 * so from here every schema change needs a real upgrade path — dbDelta for
	 * an additive column or index, an explicit ALTER for anything it cannot do.
	 * dbDelta never drops, so a removed column has to be dropped by hand.
	 *
	 * Version 6 gives the registries a numeric id and binary-collates every code
	 * column ({@see Upgrades}).
	 *
	 * @var string
	 */
	public const DB_VERSION = '6';

	/**
	 * Install if the stored schema version is missing or stale.
	 *
	 * @return void
	 */
	public function maybe_install(): void {
		if ( self::DB_VERSION === get_option( self::VERSION_OPTION ) || get_transient( self::RETRY_TRANSIENT ) ) {
			return;
		}

		$this->install();
	}

	/**
	 * Create/upgrade the tables and record the schema version.
	 *
	 * @return void
	 */
	public function install(): void {
		// The version is only stamped once the schema actually landed: a partial
		// dbDelta or a failed ALTER left unrecorded is retried on the next
		// request, where stamping it anyway would leave the module believing it is
		// installed against tables that are missing or stuck at an older shape —
		// after which every query fails silently.
		//
		// The explicit upgrades run first, and only on a site that has a stored
		// version to upgrade from: a fresh install has no tables for them to
		// convert, and dbDelta creates the current shape directly.
		$stored = get_option( self::VERSION_OPTION );

		if ( ( is_string( $stored ) && '' !== $stored && ! Upgrades::run( $stored ) ) || ! Schema::create_tables() ) {
			set_transient( self::RETRY_TRANSIENT, 1, 5 * MINUTE_IN_SECONDS );
			return;
		}

		update_option( self::VERSION_OPTION, self::DB_VERSION );
	}
}
