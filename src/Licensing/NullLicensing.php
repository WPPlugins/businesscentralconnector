<?php
/**
 * No-op licensing implementation.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Licensing;

use Synfynal\BusinessCentralConnector\Contracts\Licensing;

defined( 'ABSPATH' ) || exit;

/**
 * Default, free, no-op licensing gateway.
 *
 * Always reports the "free" plan and never grants Pro entitlements. This keeps
 * the free plugin fully functional with no paid gating. A Pro add-on replaces
 * this object through the `bccentralconnector_licensing` filter.
 */
final class NullLicensing implements Licensing {

	/**
	 * The free plan identifier.
	 *
	 * @var string
	 */
	public const PLAN_FREE = 'free';

	/**
	 * {@inheritDoc}
	 */
	public function is_pro(): bool {
		return false;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $feature Feature flag identifier.
	 * @return bool
	 */
	public function can( string $feature ): bool {
		unset( $feature ); // No entitlements are granted by the free gateway.
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function plan(): string {
		return self::PLAN_FREE;
	}
}
