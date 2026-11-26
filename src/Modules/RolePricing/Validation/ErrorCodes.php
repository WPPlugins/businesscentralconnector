<?php
/**
 * B2B Pricing error vocabulary.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation;

defined( 'ABSPATH' ) || exit;

/**
 * The module's machine-readable error codes.
 *
 * Both channels — the admin screens and an external integrator — get the same
 * codes out of the same validation path (spec §5.4). Codes are prefixed so they
 * stay unique inside the shared `WP_Error` envelope (§6.6.6), and an integrator
 * can branch on them without parsing a translated message.
 */
final class ErrorCodes {

	/**
	 * The caller lacks the capability for this operation.
	 *
	 * @var string
	 */
	public const FORBIDDEN = 'bccentralconnector_pricing_forbidden';

	/**
	 * The request body is malformed or fails a field rule.
	 *
	 * @var string
	 */
	public const INVALID_PAYLOAD = 'bccentralconnector_pricing_invalid_payload';

	/**
	 * A batch request carries more items than one request may.
	 *
	 * @var string
	 */
	public const TOO_MANY_ITEMS = 'bccentralconnector_pricing_too_many_items';

	/**
	 * The addressed list or rule does not exist.
	 *
	 * @var string
	 */
	public const NOT_FOUND = 'bccentralconnector_pricing_not_found';

	/**
	 * The rule points at a product, variation or discount class that does not exist.
	 *
	 * @var string
	 */
	public const UNKNOWN_TARGET = 'bccentralconnector_pricing_unknown_target';

	/**
	 * A list audience or a membership names a group its registry does not hold (PRC-R-027).
	 *
	 * @var string
	 */
	public const UNKNOWN_GROUP = 'bccentralconnector_pricing_unknown_group';

	/**
	 * A membership write named a code from the other registry (PRC-R-029, AC-034).
	 *
	 * @var string
	 */
	public const WRONG_REGISTRY = 'bccentralconnector_pricing_wrong_registry';

	/**
	 * The list's audience registry does not permit this amount kind (PRC-R-029, AC-031).
	 *
	 * A pricing-group list defines prices only, a line-discount-group list
	 * discounts only.
	 *
	 * @var string
	 */
	public const AUDIENCE_REGISTRY = 'bccentralconnector_pricing_audience_registry';

	/**
	 * Activation is blocked by colliding rules (PRC-R-001).
	 *
	 * @var string
	 */
	public const DUPLICATE_RULES = 'bccentralconnector_pricing_duplicate_rules';

	/**
	 * An admin-channel edit of an active list is refused (PRC-R-020).
	 *
	 * @var string
	 */
	public const ACTIVE_LIST_LOCKED = 'bccentralconnector_pricing_active_list_locked';

	/**
	 * Deleting an active list is refused until it is deactivated (PRC-R-020).
	 *
	 * @var string
	 */
	public const ACTIVE_LIST_DELETE = 'bccentralconnector_pricing_active_list_delete';

	/**
	 * Deleting a store-authored row over the API needs the force flag (PRC-R-019).
	 *
	 * @var string
	 */
	public const DELETE_REQUIRES_FORCE = 'bccentralconnector_pricing_delete_requires_force';

	/**
	 * Overwriting a store-authored row over the API needs the force flag (PRC-R-019).
	 *
	 * @var string
	 */
	public const WRITE_REQUIRES_FORCE = 'bccentralconnector_pricing_write_requires_force';

	/**
	 * A rule upsert matched two rows and cannot choose between them (PRC-R-026, D32).
	 *
	 * A both-amounts payload landing on a tuple that already holds a price rule
	 * and a discount rule is refused naming both: updating either would create a
	 * pair activation must block, and choosing one would invent a winner.
	 *
	 * @var string
	 */
	public const AMBIGUOUS_UPSERT = 'bccentralconnector_pricing_ambiguous_upsert';

	/**
	 * A list's audience is read-only once it holds any rule (PRC-R-028).
	 *
	 * @var string
	 */
	public const AUDIENCE_FROZEN = 'bccentralconnector_pricing_audience_frozen';

	/**
	 * An idempotency key was replayed with a different payload (PRC-R-026, D34).
	 *
	 * Spelled without the module's own `pricing` infix because the spec fixes
	 * this code verbatim (§6.5.5): it is the one error an integrator's HTTP
	 * layer, not its pricing layer, branches on.
	 *
	 * @var string
	 */
	public const IDEMPOTENCY_KEY_MISMATCH = 'bccentralconnector_rest_idempotency_key_mismatch';

	/**
	 * The database refused the write, typically on a unique key.
	 *
	 * @var string
	 */
	public const WRITE_FAILED = 'bccentralconnector_pricing_write_failed';

	/**
	 * A discount class cannot be deleted while rules still reference it (PRC-R-023).
	 *
	 * @var string
	 */
	public const CLASS_IN_USE = 'bccentralconnector_pricing_class_in_use';

	/**
	 * A customer group cannot be deleted while a list still targets it (PRC-R-029).
	 *
	 * A group referenced only by memberships deletes cleanly: the dangling
	 * membership meta is harmless (PRC-AC-053).
	 *
	 * @var string
	 */
	public const GROUP_IN_USE = 'bccentralconnector_pricing_group_in_use';

	/**
	 * A registry code cannot change once created (PRC-R-041).
	 *
	 * The code is the key a sync upserts on and the value every list audience,
	 * rule and membership stores, so a rename is a new code: create it, move
	 * what used the old one across, then delete the old one.
	 *
	 * @var string
	 */
	public const CODE_IMMUTABLE = 'bccentralconnector_pricing_code_immutable';

	/**
	 * Build a field-level validation error.
	 *
	 * Both channels render the same thing from it: an inline error on the named
	 * field in the admin, a machine-readable envelope over the API (PRC-AC-051).
	 *
	 * @param string $field   Offending field name.
	 * @param string $message Human-readable, translated message.
	 * @return \WP_Error
	 */
	public static function invalid_field( string $field, string $message ): \WP_Error {
		return self::error( self::INVALID_PAYLOAD, $message, 400, array( 'field' => $field ) );
	}

	/**
	 * Build an error in the standard WordPress envelope.
	 *
	 * @param string               $code    One of this class's constants.
	 * @param string               $message Human-readable, translated message.
	 * @param int                  $status  HTTP status to return.
	 * @param array<string, mixed> $data    Extra machine-readable context.
	 * @return \WP_Error
	 */
	public static function error( string $code, string $message, int $status = 400, array $data = array() ): \WP_Error {
		$data['status'] = $status;

		return new \WP_Error( $code, $message, $data );
	}

	/**
	 * Build the refusal returned by every permission callback.
	 *
	 * The status is core's own choice — 401 for an unidentified caller, 403 for
	 * one whose user is known but lacks the capability (PRC-AC-051 accepts
	 * either).
	 *
	 * @return \WP_Error
	 */
	public static function forbidden(): \WP_Error {
		return self::error(
			self::FORBIDDEN,
			__( 'You are not allowed to perform this action.', 'businesscentralconnector' ),
			rest_authorization_required_code()
		);
	}
}
