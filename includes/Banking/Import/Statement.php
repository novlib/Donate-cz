<?php
/**
 * Shared helpers of the statement parsers.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking\Import;

use DonateCZ\Banking\BankTransaction;

defined( 'ABSPATH' ) || exit;

/**
 * Limits, text decoding and the duplicate fingerprint (owner decision
 * 4. 12. 2026, point 2): a format without a unique movement ID gets the
 * ID "fp:" + hash of booking day, amount, variable symbol, payer account
 * and message. Two identical payments in one file (same day, amount,
 * symbol, account and message) are told apart by their order in the file
 * ("#2", "#3"), so importing an overlapping statement again still finds
 * them as duplicates while two real payments are both kept.
 */
final class Statement {

	public const MAX_BYTES     = 5_242_880;
	public const MAX_MOVEMENTS = 20_000;

	/**
	 * Checks the size of a file.
	 *
	 * @param string $bytes File content.
	 * @throws ImportError When the file is empty or too large.
	 */
	public static function check_size( string $bytes ): void {
		if ( '' === trim( $bytes ) ) {
			throw new ImportError( ImportError::EMPTY_FILE );
		}
		if ( strlen( $bytes ) > self::MAX_BYTES ) {
			throw new ImportError( ImportError::TOO_LARGE );
		}
	}

	/**
	 * UTF-8 text from a file that may be in Windows-1250 (Czech banks).
	 *
	 * @param string $bytes    Raw bytes.
	 * @param string $encoding 'auto', 'utf-8' or 'windows-1250'.
	 */
	public static function to_utf8( string $bytes, string $encoding = 'auto' ): string {
		if ( str_starts_with( $bytes, "\xEF\xBB\xBF" ) ) {
			$bytes = substr( $bytes, 3 );
		}
		if ( 'windows-1250' !== $encoding && 1 === preg_match( '//u', $bytes ) ) {
			return $bytes;
		}
		return self::from_cp1250( $bytes );
	}

	/**
	 * Converts Windows-1250 without relying on iconv or the mbstring tables.
	 *
	 * @param string $bytes Windows-1250 bytes.
	 */
	public static function from_cp1250( string $bytes ): string {
		static $map = null;
		if ( null === $map ) {
			$high = array(
				0x8A => 'Š',
				0x8C => 'Ś',
				0x8D => 'Ť',
				0x8E => 'Ž',
				0x8F => 'Ź',
				0x9A => 'š',
				0x9C => 'ś',
				0x9D => 'ť',
				0x9E => 'ž',
				0x9F => 'ź',
				0xA0 => "\u{00A0}",
				0xA3 => 'Ł',
				0xA5 => 'Ą',
				0xAA => 'Ş',
				0xAF => 'Ż',
				0xB3 => 'ł',
				0xB9 => 'ą',
				0xBA => 'ş',
				0xBC => 'Ľ',
				0xBE => 'ľ',
				0xBF => 'ż',
				0xC0 => 'Ŕ',
				0xC1 => 'Á',
				0xC2 => 'Â',
				0xC3 => 'Ă',
				0xC4 => 'Ä',
				0xC5 => 'Ĺ',
				0xC6 => 'Ć',
				0xC7 => 'Ç',
				0xC8 => 'Č',
				0xC9 => 'É',
				0xCA => 'Ę',
				0xCB => 'Ë',
				0xCC => 'Ě',
				0xCD => 'Í',
				0xCE => 'Î',
				0xCF => 'Ď',
				0xD0 => 'Đ',
				0xD1 => 'Ń',
				0xD2 => 'Ň',
				0xD3 => 'Ó',
				0xD4 => 'Ô',
				0xD5 => 'Ő',
				0xD6 => 'Ö',
				0xD8 => 'Ř',
				0xD9 => 'Ů',
				0xDA => 'Ú',
				0xDB => 'Ű',
				0xDC => 'Ü',
				0xDD => 'Ý',
				0xDE => 'Ţ',
				0xDF => 'ß',
				0xE0 => 'ŕ',
				0xE1 => 'á',
				0xE2 => 'â',
				0xE3 => 'ă',
				0xE4 => 'ä',
				0xE5 => 'ĺ',
				0xE6 => 'ć',
				0xE7 => 'ç',
				0xE8 => 'č',
				0xE9 => 'é',
				0xEA => 'ę',
				0xEB => 'ë',
				0xEC => 'ě',
				0xED => 'í',
				0xEE => 'î',
				0xEF => 'ď',
				0xF0 => 'đ',
				0xF1 => 'ń',
				0xF2 => 'ň',
				0xF3 => 'ó',
				0xF4 => 'ô',
				0xF5 => 'ő',
				0xF6 => 'ö',
				0xF8 => 'ř',
				0xF9 => 'ů',
				0xFA => 'ú',
				0xFB => 'ű',
				0xFC => 'ü',
				0xFD => 'ý',
				0xFE => 'ţ',
			);
			$map  = array();
			foreach ( $high as $byte => $char ) {
				$map[ chr( $byte ) ] = $char;
			}
		}
		$out    = '';
		$length = strlen( $bytes );
		for ( $i = 0; $i < $length; $i++ ) {
			$byte = $bytes[ $i ];
			if ( ord( $byte ) < 0x80 ) {
				$out .= $byte;
				continue;
			}
			$out .= $map[ $byte ] ?? '?';
		}
		return $out;
	}

	/**
	 * Gives each movement without a bank ID its fingerprint ID.
	 *
	 * @param list<array{0: BankTransaction|null, 1: string}> $items Movement and its bank ID ('' = none).
	 * @return list<BankTransaction>
	 * @throws ImportError When the file has too many movements.
	 */
	public static function with_ids( array $items ): array {
		$seen = array();
		$out  = array();
		foreach ( $items as [ $tx, $id ] ) {
			if ( null === $tx ) {
				continue;
			}
			if ( '' === $id ) {
				$base          = 'fp:' . substr( hash( 'sha256', implode( '|', array( substr( $tx->booked_at, 0, 10 ), $tx->amount, $tx->currency, $tx->variable_symbol, $tx->counterparty_account, $tx->message ) ) ), 0, 40 );
				$seen[ $base ] = ( $seen[ $base ] ?? 0 ) + 1;
				$id            = 1 === $seen[ $base ] ? $base : $base . '#' . $seen[ $base ];
			}
			$out[] = new BankTransaction( $tx->provider, $tx->account, $id, $tx->booked_at, $tx->amount, $tx->currency, $tx->variable_symbol, $tx->constant_symbol, $tx->specific_symbol, $tx->message, $tx->counterparty_name, $tx->counterparty_account );
			if ( count( $out ) > self::MAX_MOVEMENTS ) {
				throw new ImportError( ImportError::TOO_MANY );
			}
		}
		return $out;
	}

	/**
	 * Single-line text: control characters become spaces.
	 *
	 * @param string $text Text.
	 * @param int    $max  Maximum characters.
	 */
	public static function clean( string $text, int $max ): string {
		$text = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $text );
		$text = trim( (string) preg_replace( '/\s{2,}/u', ' ', $text ) );
		return mb_substr( $text, 0, $max );
	}

	/**
	 * Symbol of up to 10 digits ('' when not one).
	 *
	 * @param string $value Value.
	 */
	public static function symbol( string $value ): string {
		$value = trim( $value );
		if ( 1 !== preg_match( '/^\d{1,10}$/D', $value ) ) {
			return '';
		}
		$value = ltrim( $value, '0' );
		return $value;
	}
}
