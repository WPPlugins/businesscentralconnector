<?php
/**
 * Field checks shared by the list header and the rule form.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Validation;

use Synfynal\BusinessCentralConnector\Modules\RolePricing\Data\AudienceType;

defined( 'ABSPATH' ) || exit;

/**
 * The two checks a price list and a price rule must fail identically.
 *
 * PRC-R-021 states the audience and date-window rules once, "on the header and
 * on a rule alike" (PRC-AC-006, PRC-AC-013). They live here rather than in each
 * validator so the two channels and the two entities cannot drift apart in what
 * they accept or in the error they return.
 */
final class FieldRules {

	/**
	 * Check that the audience is internally consistent (PRC-AC-006).
	 *
	 * A customer audience needs a user, a group audience needs a code, and an
	 * all-customers audience must carry no value at all — a stale value there
	 * would read as a narrower audience than the row actually has.
	 *
	 * Whether a named group *exists in its own registry* is the referential half
	 * (PRC-R-027) and belongs to {@see ListValidator}, which has the registries;
	 * this stays a shape check so it runs without a database.
	 *
	 * @param AudienceType $audience_type  Declared audience kind.
	 * @param string       $audience_value User id or group code, empty for all customers.
	 * @return true|\WP_Error
	 */
	public static function check_audience( AudienceType $audience_type, string $audience_value ) {
		if ( AudienceType::ALL_CUSTOMERS === $audience_type ) {
			if ( '' !== $audience_value ) {
				return ErrorCodes::invalid_field(
					'audience_value',
					__( 'An all-customers audience cannot name a customer or a group.', 'businesscentralconnector' )
				);
			}

			return true;
		}

		if ( '' === $audience_value ) {
			return AudienceType::CUSTOMER === $audience_type
				? ErrorCodes::invalid_field( 'audience_value', __( 'Select the customer this applies to.', 'businesscentralconnector' ) )
				: ErrorCodes::invalid_field( 'audience_value', __( 'Select the customer group this applies to.', 'businesscentralconnector' ) );
		}

		if ( AudienceType::CUSTOMER === $audience_type && ! get_userdata( (int) $audience_value ) ) {
			return ErrorCodes::invalid_field(
				'audience_value',
				__( 'That customer no longer exists.', 'businesscentralconnector' )
			);
		}

		return true;
	}

	/**
	 * Check that a date window is real and does not end before it starts.
	 *
	 * Each bound is validated before the two are compared, for two reasons.
	 * These land in `DATE` columns, so a value MySQL cannot read is either
	 * refused outright or coerced depending on the server's SQL mode —
	 * `2026-02-30` becomes `2026-03-02`, `2026-13-01` becomes `2027-01-01`, and
	 * the stored window silently stops being the one that was authored.
	 *
	 * And the comparison below is lexicographic, which is only equivalent to a
	 * date comparison for zero-padded `Y-m-d`. Given `01/08/2026` to `31/07/2026`
	 * — a window that genuinely ends before it starts — a bare string compare
	 * says `"3" > "0"` and waves it through, so PRC-AC-013's guard would be
	 * silently inert for exactly the callers most likely to send a local format.
	 *
	 * An open bound is unbounded, so a missing date is never an error.
	 *
	 * @param string|null $date_start Inclusive start bound (Y-m-d).
	 * @param string|null $date_end   Inclusive end bound (Y-m-d).
	 * @return true|\WP_Error
	 */
	public static function check_date_window( ?string $date_start, ?string $date_end ) {
		$start = self::check_date( 'date_start', $date_start );

		if ( is_wp_error( $start ) ) {
			return $start;
		}

		$end = self::check_date( 'date_end', $date_end );

		if ( is_wp_error( $end ) ) {
			return $end;
		}

		if ( ! self::is_bounded( $date_start ) || ! self::is_bounded( $date_end ) ) {
			return true;
		}

		// Safe as a string compare only because both bounds are now known to be
		// zero-padded Y-m-d.
		if ( $date_end < $date_start ) {
			return ErrorCodes::invalid_field(
				'date_end',
				__( 'The end date cannot be earlier than the start date.', 'businesscentralconnector' )
			);
		}

		return true;
	}

	/**
	 * Check that one bound is either open or a real calendar date.
	 *
	 * The round trip is what makes this a validity check and not just a format
	 * check: `createFromFormat()` happily rolls `2026-02-30` forward into March,
	 * and only re-formatting catches that it did.
	 *
	 * @param string      $field Field name, for the error.
	 * @param string|null $value Submitted bound.
	 * @return true|\WP_Error
	 */
	private static function check_date( string $field, ?string $value ) {
		if ( ! self::is_bounded( $value ) ) {
			return true;
		}

		// The leading "!" resets the unparsed time fields, so two dates parsed
		// on either side of midnight cannot compare differently.
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $value );

		if ( false === $date || $date->format( 'Y-m-d' ) !== $value ) {
			return ErrorCodes::invalid_field(
				$field,
				__( 'Enter the date as YYYY-MM-DD.', 'businesscentralconnector' )
			);
		}

		return true;
	}

	/**
	 * Whether a bound was supplied at all.
	 *
	 * @param string|null $value Submitted bound.
	 * @return bool
	 */
	private static function is_bounded( ?string $value ): bool {
		return null !== $value && '' !== $value;
	}
}
