<?php
/**
 * Row ownership guard.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\Channel;
use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\ErrorCodes;

defined( 'ABSPATH' ) || exit;

/**
 * Whether a channel may write or delete a row it does not own (PRC-R-019).
 *
 * One rule, asked twice: a REST-API write or delete against a row whose
 * **owner** is the admin channel is refused unless the request carries `force`,
 * and the refusal names the row and its owner so a sweep can report what it
 * left alone rather than failing whole (PRC-AC-044, AC-046).
 *
 * The guard is on `owner`, never on `updated_via`. Both columns hold the same
 * two values, so the mistake type-checks, reads correctly, and passes a
 * happy-path test — and protects nothing: `updated_via` flips on every
 * legitimate edit, so guarding on it would refuse the next lawful write from
 * the channel that just made one. §6.5.8 names this inversion explicitly.
 *
 * The store may edit machine-owned rows freely; nothing here refuses the admin
 * channel.
 */
final class Ownership {

	/**
	 * Whether this channel may write the row without `force`.
	 *
	 * @param Channel $channel Channel performing the write.
	 * @param Channel $owner   Channel that created the row.
	 * @param bool    $force   Whether the request carried the force flag.
	 * @return bool
	 */
	public static function may_write( Channel $channel, Channel $owner, bool $force ): bool {
		return $force || Channel::ADMIN === $channel || Channel::ADMIN !== $owner;
	}

	/**
	 * Refuse a write against an admin-owned row, naming it.
	 *
	 * @param Channel  $channel Channel performing the write.
	 * @param Channel  $owner   Channel that created the row.
	 * @param bool     $force   Whether the request carried the force flag.
	 * @param int|null $id      Row id, for the machine-readable refusal.
	 * @return true|\WP_Error
	 */
	public static function check_write( Channel $channel, Channel $owner, bool $force, ?int $id = null ) {
		if ( self::may_write( $channel, $owner, $force ) ) {
			return true;
		}

		return self::refusal(
			ErrorCodes::WRITE_REQUIRES_FORCE,
			__( 'This row was authored in the store. Pass force to overwrite it.', 'businesscentralconnector' ),
			$owner,
			$id
		);
	}

	/**
	 * Refuse a delete against an admin-owned row, naming it.
	 *
	 * Same rule as the write half, kept as its own call because the delete path
	 * is the one a per-controller gate historically got missed on.
	 *
	 * @param Channel  $channel Channel performing the delete.
	 * @param Channel  $owner   Channel that created the row.
	 * @param bool     $force   Whether the request carried the force flag.
	 * @param int|null $id      Row id, for the machine-readable refusal.
	 * @return true|\WP_Error
	 */
	public static function check_delete( Channel $channel, Channel $owner, bool $force, ?int $id = null ) {
		if ( self::may_write( $channel, $owner, $force ) ) {
			return true;
		}

		return self::refusal(
			ErrorCodes::DELETE_REQUIRES_FORCE,
			__( 'This row was authored in the store. Pass force to delete it anyway.', 'businesscentralconnector' ),
			$owner,
			$id
		);
	}

	/**
	 * The refusal envelope, carrying what the sweep needs to report.
	 *
	 * @param string   $code    Error code.
	 * @param string   $message Human-readable, translated message.
	 * @param Channel  $owner   Channel that created the row.
	 * @param int|null $id      Row id.
	 * @return \WP_Error
	 */
	private static function refusal( string $code, string $message, Channel $owner, ?int $id ) {
		return ErrorCodes::error(
			$code,
			$message,
			409,
			array(
				'owner' => $owner->value,
				'id'    => $id,
			)
		);
	}
}
