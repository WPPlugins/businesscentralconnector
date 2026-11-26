<?php
/**
 * Uninstall routine for Business Central Connector.
 *
 * Runs only when the plugin is deleted from the WordPress admin. Cleans up the
 * plugin's own options and fires an action so modules/add-ons can remove their
 * data too. Guarded by WP_UNINSTALL_PLUGIN so it can never run out of context.
 *
 * @package BusinessCentralConnector
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/*
 * WordPress loads this file on its own, without booting the plugin. The steps
 * live in {@see \Synfynal\BusinessCentralConnector\Uninstall}, so the
 * autoloader is pulled in first.
 */
$bccentralconnector_uninstall_autoloader = plugin_dir_path( __FILE__ ) . 'vendor/autoload.php';

if ( is_readable( $bccentralconnector_uninstall_autoloader ) ) {
	require_once $bccentralconnector_uninstall_autoloader;
}

/**
 * Without the autoloader no module can clean up: for the current site, the
 * plugin's own option still goes and add-ons still hear about the uninstall.
 *
 * @return void
 */
function bccentralconnector_uninstall_cleanup() {
	delete_option( 'bccentralconnector_version' );

	/** This action is documented in src/Uninstall.php */
	do_action( 'bccentralconnector_uninstall' );
}

if ( class_exists( '\\Synfynal\\BusinessCentralConnector\\Uninstall' ) ) {
	\Synfynal\BusinessCentralConnector\Uninstall::run_everywhere();
} elseif ( is_multisite() ) {
	$bccentralconnector_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $bccentralconnector_site_ids as $bccentralconnector_site_id ) {
		switch_to_blog( (int) $bccentralconnector_site_id );
		bccentralconnector_uninstall_cleanup();
		restore_current_blog();
	}
} else {
	bccentralconnector_uninstall_cleanup();
}
