<?php
/**
 * Asset enqueue helper.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves and enqueues plugin assets.
 *
 * Prefers a built file under assets/dist/ (produced by `npm run build`) and
 * gracefully falls back to the un-built source under assets/src/, so the plugin
 * works in a checkout without a build step. Versions are derived from the file
 * mtime for cache-busting, falling back to the plugin version.
 */
final class Assets {

	/**
	 * Enqueue a stylesheet shipped with the plugin.
	 *
	 * @param string        $handle Unique handle.
	 * @param string        $file   File name relative to the asset roots, e.g. "role-pricing.css".
	 * @param array<string> $deps   Dependency handles.
	 * @return void
	 */
	public static function enqueue_style( string $handle, string $file, array $deps = array() ): void {
		wp_enqueue_style( $handle, self::uri( $file ), $deps, self::version( $file ) );
	}

	/**
	 * Enqueue a script shipped with the plugin.
	 *
	 * @param string        $handle    Unique handle.
	 * @param string        $file      File name relative to the asset roots, e.g. "role-pricing.js".
	 * @param array<string> $deps      Dependency handles.
	 * @param bool          $in_footer Whether to enqueue in the footer.
	 * @return void
	 */
	public static function enqueue_script( string $handle, string $file, array $deps = array(), bool $in_footer = true ): void {
		wp_enqueue_script( $handle, self::uri( $file ), $deps, self::version( $file ), $in_footer );
	}

	/**
	 * Resolve the public URL for an asset, preferring the built copy.
	 *
	 * @param string $file File name relative to the asset roots.
	 * @return string
	 */
	public static function uri( string $file ): string {
		$base_url = defined( 'BCCENTRALCONNECTOR_PLUGIN_URL' ) ? BCCENTRALCONNECTOR_PLUGIN_URL : '';

		return self::is_built( $file )
			? $base_url . 'assets/dist/' . $file
			: $base_url . 'assets/src/' . $file;
	}

	/**
	 * Resolve a cache-busting version string for an asset.
	 *
	 * @param string $file File name relative to the asset roots.
	 * @return string
	 */
	public static function version( string $file ): string {
		$path = self::path( $file );

		if ( '' !== $path && file_exists( $path ) ) {
			$mtime = filemtime( $path );
			if ( false !== $mtime ) {
				return (string) $mtime;
			}
		}

		return defined( 'BCCENTRALCONNECTOR_VERSION' ) ? BCCENTRALCONNECTOR_VERSION : '0';
	}

	/**
	 * Whether a built version of the asset exists under assets/dist/.
	 *
	 * @param string $file File name relative to the asset roots.
	 * @return bool
	 */
	private static function is_built( string $file ): bool {
		$base_dir = defined( 'BCCENTRALCONNECTOR_PLUGIN_DIR' ) ? BCCENTRALCONNECTOR_PLUGIN_DIR : '';

		return '' !== $base_dir && file_exists( $base_dir . 'assets/dist/' . $file );
	}

	/**
	 * Absolute filesystem path to the resolved asset (dist preferred).
	 *
	 * @param string $file File name relative to the asset roots.
	 * @return string Empty string when the plugin directory is unknown.
	 */
	private static function path( string $file ): string {
		$base_dir = defined( 'BCCENTRALCONNECTOR_PLUGIN_DIR' ) ? BCCENTRALCONNECTOR_PLUGIN_DIR : '';

		if ( '' === $base_dir ) {
			return '';
		}

		return self::is_built( $file )
			? $base_dir . 'assets/dist/' . $file
			: $base_dir . 'assets/src/' . $file;
	}
}
