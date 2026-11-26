<?php
/**
 * Registry code rules.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Data;

defined( 'ABSPATH' ) || exit;

/**
 * The one definition of a registry code: discount classes, pricing groups and
 * line discount groups all follow it (spec §5.1, PRC-R-040).
 *
 * It mirrors a Business Central Code field, because that is where the codes an
 * integrator pushes come from: up to 20 characters, surrounding spaces removed,
 * any printable character allowed, and stored in capitals so that two spellings
 * differing only in case are one code. Accents are *not* folded — `CACAK` and
 * `ČAČAK` are two codes — which is why the code columns are binary-collated: the
 * site's default collation would treat them as equal.
 *
 * Every write and every lookup normalizes through here, so stored codes are
 * already canonical and comparing two of them is plain string equality.
 */
final class Code {

	/**
	 * Longest code a registry holds, in characters.
	 *
	 * @var int
	 */
	public const MAX_LENGTH = 20;

	/**
	 * A code's canonical form: trimmed and upper-cased.
	 *
	 * Simple case mapping, not full: full mapping turns `ß` into `SS` and would
	 * let a 20-character code grow past the column. Business Central upper-cases
	 * one character to one character too, so the two stay in step.
	 *
	 * Invalid UTF-8 is returned trimmed but otherwise untouched: case conversion
	 * would replace the bad bytes with `?` and turn a malformed code into a
	 * different, valid-looking one, where {@see self::is_valid()} must see the
	 * original to refuse it.
	 *
	 * @param string $code Code as entered.
	 * @return string
	 */
	public static function normalize( string $code ): string {
		$code = trim( $code );

		return mb_check_encoding( $code, 'UTF-8' ) ? mb_convert_case( $code, MB_CASE_UPPER_SIMPLE, 'UTF-8' ) : $code;
	}

	/**
	 * A code taken from a form or a URL, already unslashed, in canonical form.
	 *
	 * The request-side counterpart of {@see self::normalize()}, and deliberately
	 * not `sanitize_text_field()`: that strips anything tag-like, percent-encoded
	 * octets and repeated spaces, so `A<B`, `10%AB` or `GROUP  A` would arrive as a
	 * different code — or as another class's code. A code is only ever bound as a
	 * query value, matched against a registry and escaped on output, so dropping
	 * invalid UTF-8 is the one cleaning it needs.
	 *
	 * @param mixed $raw Unslashed request value.
	 * @return string Normalized code, or empty when the value is not a string or not UTF-8.
	 */
	public static function from_request( $raw ): string {
		if ( ! is_string( $raw ) || ! mb_check_encoding( $raw, 'UTF-8' ) ) {
			return '';
		}

		return self::normalize( $raw );
	}

	/**
	 * Whether a normalized code is one a registry may hold.
	 *
	 * Non-empty, at most {@see self::MAX_LENGTH} characters, valid UTF-8, and free
	 * of control characters — tabs and line breaks included, which a Business
	 * Central Code field cannot hold either.
	 *
	 * @param string $code Normalized code.
	 * @return bool
	 */
	public static function is_valid( string $code ): bool {
		if ( '' === $code || ! mb_check_encoding( $code, 'UTF-8' ) ) {
			return false;
		}

		return mb_strlen( $code, 'UTF-8' ) <= self::MAX_LENGTH && 1 !== preg_match( '/\p{Cc}/u', $code );
	}
}
