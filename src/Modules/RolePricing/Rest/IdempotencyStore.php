<?php
/**
 * Idempotency keys for price-list creates.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Rest;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation\ErrorCodes;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers what a keyed price-list create returned (PRC-R-026, D34).
 *
 * A caller that loses the response to a create replays it with the same key and
 * gets the original response back instead of a second list. The stored response
 * is returned **even after the created list has been deleted** — a replay must
 * never resurrect pricing the store deliberately removed, and the caller
 * discovers the deletion on its next read (PRC-AC-059).
 *
 * A transient is the whole implementation: retention is 24 hours, expiry is the
 * cleanup, and "after the window the key behaves as fresh" is what a transient
 * already does. A table would need its own schema, its own garbage collection
 * and its own tests to say the same thing.
 *
 * Keys are scoped to the key owner, so two integrators sharing a generated key
 * cannot read each other's responses.
 */
final class IdempotencyStore {

	/**
	 * Request header carrying the key.
	 *
	 * @var string
	 */
	public const HEADER = 'idempotency-key';

	/**
	 * Retention window, in seconds (D34).
	 *
	 * @var int
	 */
	public const RETENTION = DAY_IN_SECONDS;

	/**
	 * Longest key this accepts.
	 *
	 * Hashing means any length would store, but a key is a caller-supplied
	 * value and an unbounded one is an unbounded write.
	 *
	 * @var int
	 */
	private const MAX_KEY_LENGTH = 255;

	/**
	 * The key this request carries, or an empty string when it carries none.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return string
	 */
	public static function key( \WP_REST_Request $request ): string {
		return substr( trim( (string) $request->get_header( self::HEADER ) ), 0, self::MAX_KEY_LENGTH );
	}

	/**
	 * The stored response for a key, or an error when the payload differs.
	 *
	 * @param string               $key     Idempotency key.
	 * @param array<string, mixed> $payload Fields the caller sent.
	 * @return array<string, mixed>|\WP_Error|null Stored response, a mismatch error, or null when the key is fresh.
	 */
	public static function replay( string $key, array $payload ) {
		$stored = get_transient( self::transient( $key ) );

		if ( ! is_array( $stored ) || ! isset( $stored['hash'], $stored['response'] ) ) {
			return null;
		}

		if ( self::hash( $payload ) !== $stored['hash'] ) {
			return ErrorCodes::error(
				ErrorCodes::IDEMPOTENCY_KEY_MISMATCH,
				__( 'That idempotency key was already used with a different payload.', 'businesscentralconnector' ),
				409
			);
		}

		return (array) $stored['response'];
	}

	/**
	 * Remember what a keyed create returned.
	 *
	 * @param string               $key      Idempotency key.
	 * @param array<string, mixed> $payload  Fields the caller sent.
	 * @param array<string, mixed> $response Response to replay.
	 * @return void
	 */
	public static function remember( string $key, array $payload, array $response ): void {
		set_transient(
			self::transient( $key ),
			array(
				'hash'     => self::hash( $payload ),
				'response' => $response,
			),
			self::RETENTION
		);
	}

	/**
	 * The transient name for a key, scoped to its owner.
	 *
	 * The key is hashed rather than embedded: it is caller-supplied text, and a
	 * transient name has a length limit an arbitrary key would blow past.
	 *
	 * @param string $key Idempotency key.
	 * @return string
	 */
	private static function transient( string $key ): string {
		return 'bccentralconnector_idem_' . get_current_user_id() . '_' . md5( $key );
	}

	/**
	 * A stable hash of the payload a key was first used with.
	 *
	 * Sorted by key so that two spellings of the same request — the same fields
	 * in a different order — replay rather than being reported as a mismatch.
	 *
	 * @param array<string, mixed> $payload Fields the caller sent.
	 * @return string
	 */
	private static function hash( array $payload ): string {
		ksort( $payload );

		return md5( (string) wp_json_encode( $payload ) );
	}
}
