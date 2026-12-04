<?php
/**
 * GPC (ABO) statement parser.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking\Import;

use DonateCZ\Banking\BankTransaction;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the fixed-width GPC format as Fio banka documents it ("Struktura
 * GPC formátu (pro elektronické výpisy)", https://www.fio.cz/docs/cz/struktura-gpc.pdf,
 * read 4. 12. 2026). Records of 128 characters plus CR LF; only the
 * movement record "075" is used, positions (1-based):
 *
 *   4-19 our account, 20-35 counter-account (prefix + number), 36-48
 *   document number, 49-60 amount in haléře, 61 accounting code
 *   (1 debit, 2 credit, 4 debit reversal, 5 credit reversal), 62-71
 *   variable symbol, 72-81 "BBBBKSYM" (bank code of the counter-account
 *   and constant symbol, zero-padded), 82-91 specific symbol, 98-117
 *   payer name (20 characters), 119-122 currency ("0203" = CZK),
 *   123-128 due date DDMMRR.
 *
 * Only credits (code 2) are kept; reversals are left to the
 * administrator. The format has no unique movement ID (the document
 * number is not documented as unique), so duplicates are found by the
 * fingerprint. Positions are counted in bytes before the text is decoded
 * (the files are single-byte, TODO(donate-cz): confirm the encoding,
 * OPEN-QUESTIONS 96).
 */
final class GpcParser {

	public const PROVIDER = 'gpc';

	/**
	 * Numeric ISO 4217 codes of the supported currencies.
	 */
	private const CURRENCIES = array(
		'0203' => 'CZK',
		'0978' => 'EUR',
		'0840' => 'USD',
		'0826' => 'GBP',
	);

	/**
	 * Parses a GPC file.
	 *
	 * @param string $bytes File content.
	 * @return list<BankTransaction> Incoming movements.
	 * @throws ImportError When the file is not a GPC statement.
	 */
	public static function parse( string $bytes ): array {
		Statement::check_size( $bytes );
		$lines   = preg_split( '/\r\n|\n|\r/', $bytes );
		$items   = array();
		$records = 0;
		foreach ( false === $lines ? array() : $lines as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$type = substr( $line, 0, 3 );
			if ( '074' === $type ) {
				++$records;
				continue;
			}
			if ( '075' !== $type ) {
				continue;
			}
			++$records;
			if ( strlen( $line ) < 128 ) {
				throw new ImportError( ImportError::BAD_FORMAT, 'short 075 record' );
			}
			$items[] = array( self::movement( $line ), '' );
		}
		if ( 0 === $records ) {
			throw new ImportError( ImportError::BAD_FORMAT, 'no GPC records' );
		}
		return Statement::with_ids( $items );
	}

	/**
	 * One "075" record.
	 *
	 * @param string $line Record (bytes).
	 */
	private static function movement( string $line ): ?BankTransaction {
		$field = static fn( int $from, int $to ): string => substr( $line, $from - 1, $to - $from + 1 );
		if ( '2' !== $field( 61, 61 ) ) {
			return null;
		}
		$amount   = $field( 49, 60 );
		$currency = self::CURRENCIES[ $field( 119, 122 ) ] ?? null;
		$day      = self::day( $field( 123, 128 ) );
		if ( 1 !== preg_match( '/^\d{12}$/D', $amount ) || (int) $amount <= 0 || null === $currency || null === $day ) {
			return null;
		}
		$account = ltrim( $field( 4, 19 ), '0' );
		$counter = $field( 20, 35 );
		$number  = '';
		if ( 1 === preg_match( '/^\d{16}$/D', $counter ) && '' !== ltrim( $counter, '0' ) ) {
			$prefix = ltrim( substr( $counter, 0, 6 ), '0' );
			$number = ( '' === $prefix ? '' : $prefix . '-' ) . ltrim( substr( $counter, 6 ), '0' );
			$bank   = $field( 74, 77 );
			$number = 1 === preg_match( '/^\d{4}$/D', $bank ) && '0000' !== $bank ? $number . '/' . $bank : $number;
		}
		$constant = $field( 78, 81 );
		$specific = ltrim( $field( 82, 91 ), '0' );
		return new BankTransaction(
			self::PROVIDER,
			$account,
			'',
			$day . ' 00:00:00',
			(int) $amount,
			$currency,
			Statement::symbol( $field( 62, 71 ) ),
			1 === preg_match( '/^\d{4}$/D', $constant ) && '0000' !== $constant ? $constant : '',
			1 === preg_match( '/^\d{1,10}$/D', $specific ) ? $specific : '',
			'',
			Statement::clean( Statement::to_utf8( $field( 98, 117 ) ), 191 ),
			$number
		);
	}

	/**
	 * DDMMRR to Y-m-d.
	 *
	 * @param string $value Date.
	 */
	private static function day( string $value ): ?string {
		if ( 1 !== preg_match( '/^(\d{2})(\d{2})(\d{2})$/D', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[1], 2000 + (int) $m[3] ) ) {
			return null;
		}
		return sprintf( '%04d-%02d-%02d', 2000 + (int) $m[3], (int) $m[2], (int) $m[1] );
	}
}
