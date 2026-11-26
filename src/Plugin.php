<?php
/**
 * Plugin container and module registry.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector;

use Synfynal\BusinessCentralConnector\Contracts\Licensing;
use Synfynal\BusinessCentralConnector\Contracts\Module;
use Synfynal\BusinessCentralConnector\Licensing\NullLicensing;
use Synfynal\BusinessCentralConnector\Modules\Connector\ConnectorModule;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\RolePricingModule;

defined( 'ABSPATH' ) || exit;

/**
 * Tiny service container + module registry.
 *
 * Responsibilities:
 *   - Hold the active {@see Licensing} gateway (swappable via `bccentralconnector_licensing`).
 *   - Discover modules (filterable via `bccentralconnector_modules`) and call register() on each.
 *   - Expose the registry so other code/add-ons can introspect loaded modules.
 *
 * Adding a feature is a one-liner: implement {@see Module} and add the
 * instance to the `bccentralconnector_modules` list.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Where the plugin row's Documentation link leads: the plugin's page in the
	 * Synfynal help center, the same as the header's Plugin URI.
	 *
	 * @var string
	 */
	public const DOCUMENTATION_URL = 'https://www.synfynal.com/resources/help/webstore-plugin';

	/**
	 * Registered modules keyed by their id().
	 *
	 * @var array<string, Module>
	 */
	private array $modules = array();

	/**
	 * Active licensing gateway.
	 *
	 * @var Licensing|null
	 */
	private ?Licensing $licensing = null;

	/**
	 * Whether boot() has already run.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Private constructor — use {@see Plugin::instance()}.
	 */
	private function __construct() {}

	/**
	 * Retrieve the shared instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Boot the plugin: resolve licensing, register modules.
	 *
	 * Safe to call multiple times; only the first call has an effect.
	 *
	 * @return void
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;

		add_filter( 'plugin_row_meta', array( $this, 'add_row_meta' ), 10, 2 );

		$this->resolve_licensing();
		$this->register_modules();

		/**
		 * Fires once the plugin container has finished booting.
		 *
		 * @since 0.1.0
		 *
		 * @param Plugin $plugin The plugin container.
		 */
		do_action( 'bccentralconnector_booted', $this );
	}

	/**
	 * Add a Documentation link to this plugin's row on the Plugins screen.
	 *
	 * @param mixed  $links The row's meta links.
	 * @param string $file  The plugin file the row belongs to.
	 * @return mixed
	 */
	public function add_row_meta( $links, $file ) {
		if ( ! is_array( $links ) || BCCENTRALCONNECTOR_PLUGIN_BASENAME !== $file ) {
			return $links;
		}

		$links['docs'] = sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( self::DOCUMENTATION_URL ),
			esc_html__( 'Documentation', 'businesscentralconnector' )
		);

		return $links;
	}

	/**
	 * Resolve the active licensing gateway via the `bccentralconnector_licensing` filter.
	 *
	 * @return void
	 */
	private function resolve_licensing(): void {
		/**
		 * Filters the licensing gateway used by the plugin.
		 *
		 * A Pro/Freemius add-on returns its own {@see Licensing} implementation
		 * here to enable entitlements without modifying the free plugin.
		 *
		 * @since 0.1.0
		 *
		 * @param Licensing $licensing The default (free) gateway.
		 */
		$licensing = apply_filters( 'bccentralconnector_licensing', new NullLicensing() );

		$this->licensing = $licensing instanceof Licensing ? $licensing : new NullLicensing();
	}

	/**
	 * Discover and register all modules.
	 *
	 * @return void
	 */
	private function register_modules(): void {
		foreach ( $this->discover_modules() as $module ) {
			if ( ! $module instanceof Module ) {
				continue;
			}

			$this->modules[ $module->id() ] = $module;
			$module->register();
		}

		/**
		 * Fires after all modules have been registered.
		 *
		 * @since 0.1.0
		 *
		 * @param Plugin $plugin The plugin container.
		 */
		do_action( 'bccentralconnector_modules_registered', $this );
	}

	/**
	 * Build the list of module instances to register.
	 *
	 * @return array<int, Module>
	 */
	private function discover_modules(): array {
		$modules = array(
			new ConnectorModule(),
			new RolePricingModule(),
		);

		/**
		 * Filters the list of modules registered by the plugin.
		 *
		 * Add-ons push their own {@see Module} instances onto this array.
		 *
		 * @since 0.1.0
		 *
		 * @param array<int, Module> $modules Default module instances.
		 */
		return (array) apply_filters( 'bccentralconnector_modules', $modules );
	}

	/**
	 * Get all registered modules.
	 *
	 * @return array<string, Module>
	 */
	public function modules(): array {
		return $this->modules;
	}

	/**
	 * Get a registered module by id, or null if not registered.
	 *
	 * @param string $id Module identifier.
	 * @return Module|null
	 */
	public function module( string $id ): ?Module {
		return $this->modules[ $id ] ?? null;
	}

	/**
	 * Get the active licensing gateway.
	 *
	 * @return Licensing
	 */
	public function licensing(): Licensing {
		return $this->licensing ?? new NullLicensing();
	}

	/**
	 * Activation hook: store the version and flush rewrite rules.
	 *
	 * @return void
	 */
	public static function activate(): void {
		update_option( 'bccentralconnector_version', BCCENTRALCONNECTOR_VERSION );

		/**
		 * Fires on plugin activation, after housekeeping options are set.
		 *
		 * @since 0.1.0
		 */
		do_action( 'bccentralconnector_activate' );

		flush_rewrite_rules();
	}

	/**
	 * Deactivation hook: flush rewrite rules.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		/**
		 * Fires on plugin deactivation.
		 *
		 * @since 0.1.0
		 */
		do_action( 'bccentralconnector_deactivate' );

		flush_rewrite_rules();
	}
}
