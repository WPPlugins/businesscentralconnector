<?php
/**
 * Module contract.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A unit of functionality that plugs into the plugin.
 *
 * The {@see \Synfynal\BusinessCentralConnector\Plugin} registry discovers modules and calls
 * {@see Module::register()} on boot, where the module wires its own WordPress
 * hooks. Organising functionality as a module is optional — the registry makes
 * registering one a single entry on the `bccentralconnector_modules` filter.
 */
interface Module {

	/**
	 * Stable, unique machine identifier for the module (e.g. "role_pricing").
	 *
	 * Used as the registry key and as a prefix for module-specific hooks.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Wire the module's WordPress hooks.
	 *
	 * Called once, during plugin boot, after WooCommerce is confirmed active.
	 * Implementations should only register hooks here — no heavy work.
	 *
	 * @return void
	 */
	public function register(): void;
}
