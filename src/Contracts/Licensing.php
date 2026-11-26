<?php
/**
 * Licensing contract (Freemius-ready seam).
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Licensing / entitlement gateway.
 *
 * This free plugin ships a no-op implementation ({@see \Synfynal\BusinessCentralConnector\Licensing\NullLicensing})
 * that reports the "free" plan and grants nothing. A separate Pro add-on can
 * provide its own implementation (e.g. backed by the Freemius SDK) and swap it
 * in via the `bccentralconnector_licensing` filter — without modifying this plugin.
 *
 * IMPORTANT: This repository is free, GPL and WordPress.org-ready. The Freemius
 * SDK is intentionally NOT bundled here. See src/Licensing/README for the
 * documented wiring point.
 */
interface Licensing {

	/**
	 * Whether a paid/Pro plan is currently active.
	 *
	 * @return bool
	 */
	public function is_pro(): bool;

	/**
	 * Whether the current license entitles the user to a given feature flag.
	 *
	 * @param string $feature Feature flag identifier.
	 * @return bool
	 */
	public function can( string $feature ): bool;

	/**
	 * Machine name of the active plan (e.g. "free", "pro").
	 *
	 * @return string
	 */
	public function plan(): string;
}
