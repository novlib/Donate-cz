<?php
/**
 * QR payment string (SPAYD).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking;

defined( 'ABSPATH' ) || exit;

/**
 * Short Payment Descriptor for the Czech "QR Platba" (spec 7.10).
 *
 * Verified against the format specification on qr-platba.cz on
 * 2026-12-04: header "SPD*1.0*", KEY:VALUE pairs each ended by "*", ACC is
 * the only required key (IBAN, at most 46 characters), AM at most 10
 * characters with a dot and 2 decimals, CC three capitals, MSG at most 60
 * characters, X-VS at most 10 digits, RN at most 35 characters; "*" inside
 * a value is written %2A. Values are kept to ASCII without diacritics (all
 * banks read them) and in capitals, which also lets the QR code stay small.
 */
final class Spayd {

	public const MSG_MAX = 60;
	public const RN_MAX  = 35;

	/**
	 * Largest amount AM can carry (9 999 999.99 CZK) in haléře.
	 */
	public const AMOUNT_MAX = 999999999;

	/**
	 * Builds the string; null when the IBAN or the amount is invalid.
	 *
	 * @param string $iban           Recipient IBAN.
	 * @param int    $amount_halere  Amount in haléře (0 = not filled in).
	 * @param string $variable       Variable symbol ('' = none).
	 * @param string $message        Message for the recipient.
	 * @param string $recipient_name Recipient name ('' = none).
	 */
	public static function build( string $iban, int $amount_halere, string $variable = '', string $message = '', string $recipient_name = '' ): ?string {
		$iban = BankAccount::compact_iban( $iban );
		if ( ! BankAccount::iban_valid( $iban ) || strlen( $iban ) > 46 || $amount_halere < 0 || $amount_halere > self::AMOUNT_MAX ) {
			return null;
		}
		if ( '' !== $variable && 1 !== preg_match( '/^\d{1,10}$/D', $variable ) ) {
			return null;
		}
		$parts = array( 'ACC:' . $iban );
		if ( $amount_halere > 0 ) {
			$parts[] = 'AM:' . intdiv( $amount_halere, 100 ) . '.' . str_pad( (string) ( $amount_halere % 100 ), 2, '0', STR_PAD_LEFT );
		}
		$parts[] = 'CC:CZK';
		$message = self::text( $message, self::MSG_MAX );
		if ( '' !== $message ) {
			$parts[] = 'MSG:' . $message;
		}
		$name = self::text( $recipient_name, self::RN_MAX );
		if ( '' !== $name ) {
			$parts[] = 'RN:' . $name;
		}
		if ( '' !== $variable ) {
			$parts[] = 'X-VS:' . ltrim( $variable, '0' );
		}
		return 'SPD*1.0*' . implode( '*', $parts ) . '*';
	}

	/**
	 * A value: capitals without diacritics, no control characters, "*" and
	 * "%" percent-encoded, at most $max characters, no edge spaces.
	 *
	 * @param string $text Text.
	 * @param int    $max  Largest length.
	 */
	public static function text( string $text, int $max ): string {
		$text = strtoupper( self::transliterate( (string) preg_replace( '/\s+/u', ' ', $text ) ) );
		$text = trim( (string) preg_replace( '/[^\x20-\x7E]/', '', $text ) );
		$out  = '';
		foreach ( str_split( $text ) as $char ) {
			$piece = match ( $char ) {
				'*'     => '%2A',
				'%'     => '%25',
				default => $char,
			};
			if ( strlen( $out . $piece ) > $max ) {
				break;
			}
			$out .= $piece;
		}
		return rtrim( $out );
	}

	/**
	 * Czech and Slovak letters without diacritics.
	 *
	 * @param string $text Text.
	 */
	public static function transliterate( string $text ): string {
		return strtr(
			$text,
			array(
				'á' => 'a',
				'ä' => 'a',
				'č' => 'c',
				'ď' => 'd',
				'é' => 'e',
				'ě' => 'e',
				'í' => 'i',
				'ĺ' => 'l',
				'ľ' => 'l',
				'ň' => 'n',
				'ó' => 'o',
				'ô' => 'o',
				'ö' => 'o',
				'ř' => 'r',
				'ŕ' => 'r',
				'š' => 's',
				'ť' => 't',
				'ú' => 'u',
				'ů' => 'u',
				'ü' => 'u',
				'ý' => 'y',
				'ž' => 'z',
				'Á' => 'A',
				'Ä' => 'A',
				'Č' => 'C',
				'Ď' => 'D',
				'É' => 'E',
				'Ě' => 'E',
				'Í' => 'I',
				'Ĺ' => 'L',
				'Ľ' => 'L',
				'Ň' => 'N',
				'Ó' => 'O',
				'Ô' => 'O',
				'Ö' => 'O',
				'Ř' => 'R',
				'Ŕ' => 'R',
				'Š' => 'S',
				'Ť' => 'T',
				'Ú' => 'U',
				'Ů' => 'U',
				'Ü' => 'U',
				'Ý' => 'Y',
				'Ž' => 'Z',
			)
		);
	}
}
