<?php
/**
 * Canonical codes in product and user meta.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Support;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Classes\ClassAssignment;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Code;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\GroupRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Stores every code-holding meta value in its canonical form (PRC-R-040).
 *
 * A product's class and a customer's two memberships are plain meta, so they
 * are written past the module as well as through it — a CSV import, a
 * WooCommerce REST write, another plugin's `update_post_meta()`. The candidate
 * query and the admin filters match those values byte for byte against the
 * binary-collated code columns, so a value stored as `chairs` would silently
 * miss the `CHAIRS` class. Normalizing in WordPress's own `sanitize_meta()`
 * step catches every writer that goes through the metadata API, which is all
 * of them but a raw SQL write.
 *
 * Registered whatever the master switch says: meta written while the module
 * is off must still match once it is switched back on.
 */
final class CodeMeta {

	/**
	 * Hook the sanitizer onto each code-holding meta key.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'sanitize_post_meta_' . ClassAssignment::META_KEY, array( self::class, 'sanitize' ) );

		foreach ( GroupRegistry::cases() as $registry ) {
			add_filter( 'sanitize_user_meta_' . $registry->meta_key(), array( self::class, 'sanitize' ) );
		}
	}

	/**
	 * A meta value in canonical form; anything but a string passes through.
	 *
	 * @param mixed $value Meta value about to be stored, already unslashed.
	 * @return mixed
	 */
	public static function sanitize( $value ) {
		return is_string( $value ) ? Code::normalize( $value ) : $value;
	}
}
