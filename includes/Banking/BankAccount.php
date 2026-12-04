<?php
/**
 * Czech bank account numbers and IBAN.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking;

defined( 'ABSPATH' ) || exit;

/**
 * A Czech account (prefix-number/bank code) and its IBAN (spec 7.10).
 *
 * The prefix (up to 6 digits) and the number (2 to 10 digits) each pass the
 * modulo 11 check of the ČNB decree 169/2011 (weights 1, 2, 4, 8, 5, 10, 9,
 * 7, 3, 6 from the right). The IBAN is CZ, two check digits (ISO 7064
 * modulo 97-10), the 4-digit bank code, the 6-digit prefix and the
 * 10-digit number.
 */
final class BankAccount {

	private const WEIGHTS = array( 6, 3, 7, 9, 10, 5, 8, 4, 2, 1 );

	/**
	 * Constructor.
	 *
	 * @param string $prefix Prefix without leading zeros ('' when none).
	 * @param string $number Account number without leading zeros.
	 * @param string $bank   Bank code (4 digits).
	 */
	private function __construct(
		public readonly string $prefix,
		public readonly string $number,
		public readonly string $bank,
	) {
	}

	/**
	 * Parses "prefix-number/bank" or "number/bank"; null when invalid.
	 *
	 * @param string $text Account as written in Czech.
	 */
	public static function parse( string $text ): ?self {
		$text = (string) preg_replace( '/\s+/', '', $text );
		if ( 1 !== preg_match( '#^(?:(\d{1,6})-)?(\d{2,10})/(\d{4})$#D', $text, $m ) ) {
			return null;
		}
		$prefix = ltrim( $m[1], '0' );
		$number = ltrim( $m[2], '0' );
		if ( '' === $number || ! self::mod11( $prefix ) || ! self::mod11( $number ) ) {
			return null;
		}
		return new self( $prefix, $number, $m[3] );
	}

	/**
	 * Account from a Czech IBAN; null when the IBAN is invalid or not Czech.
	 *
	 * @param string $iban IBAN (spaces allowed).
	 */
	public static function from_iban( string $iban ): ?self {
		$iban = self::compact_iban( $iban );
		if ( 1 !== preg_match( '/^CZ\d{22}$/D', $iban ) || ! self::iban_valid( $iban ) ) {
			return null;
		}
		$prefix = ltrim( substr( $iban, 8, 6 ), '0' );
		$number = ltrim( substr( $iban, 14, 10 ), '0' );
		return '' !== $number && self::mod11( $prefix ) && self::mod11( $number ) ? new self( $prefix, $number, substr( $iban, 4, 4 ) ) : null;
	}

	/**
	 * Modulo 11 check of a prefix or number (empty prefix passes).
	 *
	 * @param string $digits Digits.
	 */
	public static function mod11( string $digits ): bool {
		if ( '' === $digits ) {
			return true;
		}
		if ( 1 !== preg_match( '/^\d{1,10}$/D', $digits ) ) {
			return false;
		}
		$padded = str_pad( $digits, 10, '0', STR_PAD_LEFT );
		$sum    = 0;
		for ( $i = 0; $i < 10; $i++ ) {
			$sum += (int) $padded[ $i ] * self::WEIGHTS[ $i ];
		}
		return 0 === $sum % 11;
	}

	/**
	 * IBAN of the account.
	 */
	public function iban(): string {
		$bban = $this->bank . str_pad( $this->prefix, 6, '0', STR_PAD_LEFT ) . str_pad( $this->number, 10, '0', STR_PAD_LEFT );
		$rest = self::mod97( $bban . '123500' );
		return 'CZ' . str_pad( (string) ( 98 - $rest ), 2, '0', STR_PAD_LEFT ) . $bban;
	}

	/**
	 * Czech notation (prefix-number/bank).
	 */
	public function local(): string {
		return ( '' !== $this->prefix ? $this->prefix . '-' : '' ) . $this->number . '/' . $this->bank;
	}

	/**
	 * Shortened notation for lists: the last 4 digits of the number and
	 * the bank code (spec 23: personal data shown minimally).
	 */
	public function masked(): string {
		return '…' . substr( $this->number, -4 ) . '/' . $this->bank;
	}

	/**
	 * Checks an IBAN of any country (ISO 7064 modulo 97-10).
	 *
	 * @param string $iban IBAN (spaces allowed).
	 */
	public static function iban_valid( string $iban ): bool {
		$iban = self::compact_iban( $iban );
		if ( 1 !== preg_match( '/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/D', $iban ) ) {
			return false;
		}
		return 1 === self::mod97( substr( $iban, 4 ) . self::letters_to_digits( substr( $iban, 0, 4 ) ) );
	}

	/**
	 * IBAN in groups of four for display.
	 *
	 * @param string $iban IBAN.
	 */
	public static function format_iban( string $iban ): string {
		return trim( chunk_split( self::compact_iban( $iban ), 4, ' ' ) );
	}

	/**
	 * IBAN without spaces, in capitals.
	 *
	 * @param string $iban IBAN.
	 */
	public static function compact_iban( string $iban ): string {
		return strtoupper( (string) preg_replace( '/\s+/', '', $iban ) );
	}

	/**
	 * Letters as numbers (A = 10 … Z = 35).
	 *
	 * @param string $text Letters and digits.
	 */
	private static function letters_to_digits( string $text ): string {
		$out = '';
		foreach ( str_split( $text ) as $char ) {
			$out .= ctype_alpha( $char ) ? (string) ( ord( $char ) - 55 ) : $char;
		}
		return $out;
	}

	/**
	 * Remainder of a long number divided by 97 (piecewise, no bcmath).
	 *
	 * @param string $digits Digits or letters.
	 */
	private static function mod97( string $digits ): int {
		$rest = 0;
		foreach ( str_split( self::letters_to_digits( $digits ) ) as $digit ) {
			$rest = ( $rest * 10 + (int) $digit ) % 97;
		}
		return $rest;
	}
}
