<?php
/**
 * Template renderer with theme-override support.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Loads overridable view templates.
 *
 * Templates resolve in this order:
 *   1. {theme}/businesscentralconnector/{template}.php  (override)
 *   2. {plugin}/templates/{template}.php                     (default)
 *
 * Data is exposed to the template as a single `$data` array to keep the
 * template scope explicit and predictable.
 */
final class View {

	/**
	 * Locate a template file, honouring theme overrides.
	 *
	 * @param string $template Template path without extension, e.g. "{module-slug}/{view}".
	 * @return string Absolute path to the template (may not exist).
	 */
	public static function locate( string $template ): string {
		$relative = ltrim( $template, '/' ) . '.php';

		if ( function_exists( 'locate_template' ) ) {
			$override = locate_template( array( 'businesscentralconnector/' . $relative ) );
			if ( is_string( $override ) && '' !== $override ) {
				return $override;
			}
		}

		$base_dir = defined( 'BCCENTRALCONNECTOR_PLUGIN_DIR' ) ? BCCENTRALCONNECTOR_PLUGIN_DIR : '';

		return $base_dir . 'templates/' . $relative;
	}

	/**
	 * Render a template to output.
	 *
	 * @param string               $template Template path without extension.
	 * @param array<string, mixed> $data     Data made available to the template as $data.
	 * @return void
	 */
	public static function render( string $template, array $data = array() ): void {
		$file = self::locate( $template );

		if ( ! is_readable( $file ) ) {
			return;
		}

		( static function ( string $bccentralconnector_template_path, array $data ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $data is consumed by the included template.
			include $bccentralconnector_template_path;
		} )( $file, $data );
	}

	/**
	 * Capture a rendered template as a string.
	 *
	 * @param string               $template Template path without extension.
	 * @param array<string, mixed> $data     Data made available to the template as $data.
	 * @return string
	 */
	public static function capture( string $template, array $data = array() ): string {
		ob_start();
		self::render( $template, $data );

		return (string) ob_get_clean();
	}
}
