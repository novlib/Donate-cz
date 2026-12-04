<?php
/**
 * CSV statement parser with column mapping.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking\Import;

use DonateCZ\Banking\BankTransaction;

defined( 'ABSPATH' ) || exit;

/**
 * Every bank exports CSV differently, so the administrator maps the
 * columns (owner decision 4. 12. 2026, point 2). The mapping is sanitized
 * by mapping() and kept for the next import. Only positive amounts are
 * kept (incoming payments); rows that cannot be read are skipped and
 * counted. Without an ID column duplicates are found by the fingerprint.
 */
final class CsvParser {

	public const PROVIDER = 'csv';

	public const MAPPING_OPTION = 'dcz_bank_csv_mapping';

	/**
	 * Mapped columns (1-based numbers, 0 = not in the file).
	 */
	public const COLUMNS = array( 'date', 'amount', 'currency', 'variable_symbol', 'constant_symbol', 'specific_symbol', 'message', 'counterparty_name', 'counterparty_account', 'counterparty_bank', 'id' );

	/**
	 * A safe mapping from untrusted input; defaults for what is missing.
	 *
	 * @param array<mixed> $input Input (form or stored option).
	 * @return array{delimiter: string, encoding: string, header_rows: int, columns: array<string, int>}
	 */
	public static function mapping( array $input ): array {
		$delimiter = is_string( $input['delimiter'] ?? null ) ? $input['delimiter'] : ';';
		$encoding  = is_string( $input['encoding'] ?? null ) ? $input['encoding'] : 'auto';
		$columns   = is_array( $input['columns'] ?? null ) ? $input['columns'] : array();
		$out       = array();
		foreach ( self::COLUMNS as $key ) {
			$value       = $columns[ $key ] ?? 0;
			$number      = is_numeric( $value ) ? (int) $value : 0;
			$out[ $key ] = $number >= 1 && $number <= 100 ? $number : 0;
		}
		$header = is_numeric( $input['header_rows'] ?? null ) ? (int) $input['header_rows'] : 1;
		return array(
			'delimiter'   => in_array( $delimiter, array( ';', ',', 'tab' ), true ) ? $delimiter : ';',
			'encoding'    => in_array( $encoding, array( 'auto', 'utf-8', 'windows-1250' ), true ) ? $encoding : 'auto',
			'header_rows' => max( 0, min( 20, $header ) ),
			'columns'     => $out,
		);
	}

	/**
	 * Parses a CSV file.
	 *
	 * @param string                                                                                    $bytes   File content.
	 * @param array{delimiter: string, encoding: string, header_rows: int, columns: array<string, int>} $mapping Mapping from mapping().
	 * @param string                                                                                    $account Our account (CSV files do not say it).
	 * @param int                                                                                       $skipped Set to the number of rows that could not be read.
	 * @return list<BankTransaction> Incoming movements.
	 * @throws ImportError When the mapping does not fit the file.
	 */
	public static function parse( string $bytes, array $mapping, string $account, int &$skipped = 0 ): array {
		Statement::check_size( $bytes );
		$skipped = 0;
		$columns = $mapping['columns'];
		if ( 0 === $columns['date'] || 0 === $columns['amount'] ) {
			throw new ImportError( ImportError::BAD_MAPPING, 'date and amount are required' );
		}
		$text   = Statement::to_utf8( $bytes, $mapping['encoding'] );
		$stream = fopen( 'php://memory', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory stream, nothing touches the disk.
		if ( false === $stream ) {
			throw new ImportError( ImportError::BAD_FORMAT, 'no memory stream' );
		}
		fwrite( $stream, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- In-memory stream, the file is never stored.
		rewind( $stream );

		$delimiter = 'tab' === $mapping['delimiter'] ? "\t" : $mapping['delimiter'];
		$items     = array();
		$row       = 0;
		$data      = 0;
		while ( true ) {
			$cells = fgetcsv( $stream, null, $delimiter, '"', '' );
			if ( false === $cells ) {
				break;
			}
			++$row;
			if ( $row <= $mapping['header_rows'] || array( null ) === $cells ) {
				continue;
			}
			++$data;
			[ $tx, $id, $unreadable ] = self::row( $cells, $columns, $account );
			if ( $unreadable ) {
				++$skipped;
			} elseif ( null !== $tx ) {
				$items[] = array( $tx, $id );
			}
			if ( $data > Statement::MAX_MOVEMENTS ) {
				fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory stream.
				throw new ImportError( ImportError::TOO_MANY );
			}
		}
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory stream.
		if ( $data > 0 && $skipped === $data ) {
			throw new ImportError( ImportError::BAD_MAPPING, 'no row could be read' );
		}
		return Statement::with_ids( $items );
	}

	/**
	 * One row.
	 *
	 * @param array<int, string|null> $cells   Cells.
	 * @param array<string, int>      $columns Mapping.
	 * @param string                  $account Our account.
	 * @return array{0: BankTransaction|null, 1: string, 2: bool} Movement (null = outgoing), its ID, whether the row was unreadable.
	 */
	private static function row( array $cells, array $columns, string $account ): array {
		$cell   = static fn( string $key ): string => 0 === $columns[ $key ] ? '' : trim( (string) ( $cells[ $columns[ $key ] - 1 ] ?? '' ) );
		$day    = self::day( $cell( 'date' ) );
		$amount = self::amount( $cell( 'amount' ) );
		if ( null === $day || null === $amount ) {
			return array( null, '', true );
		}
		if ( $amount <= 0 ) {
			// Outgoing payment: not an error.
			return array( null, '', false );
		}
		$currency = strtoupper( $cell( 'currency' ) );
		$currency = 'KČ' === mb_strtoupper( $currency ) ? 'CZK' : $currency;
		$currency = 1 === preg_match( '/^[A-Z]{3}$/D', $currency ) ? $currency : 'CZK';
		$payer    = Statement::clean( $cell( 'counterparty_account' ), 50 );
		$bank     = $cell( 'counterparty_bank' );
		if ( '' !== $payer && ! str_contains( $payer, '/' ) && 1 === preg_match( '/^\d{4}$/D', $bank ) ) {
			$payer .= '/' . $bank;
		}
		$digits = static fn( string $value ): string => 1 === preg_match( '/^\d{1,10}$/D', $value ) ? $value : '';
		return array(
			new BankTransaction(
				self::PROVIDER,
				$account,
				'',
				$day . ' 00:00:00',
				$amount,
				$currency,
				Statement::symbol( $cell( 'variable_symbol' ) ),
				$digits( $cell( 'constant_symbol' ) ),
				$digits( $cell( 'specific_symbol' ) ),
				Statement::clean( $cell( 'message' ), 255 ),
				Statement::clean( $cell( 'counterparty_name' ), 191 ),
				$payer
			),
			Statement::clean( $cell( 'id' ), 100 ),
			false,
		);
	}

	/**
	 * Amount in haléře from "1 234,50", "1234.50", "1.234,50" or "-100".
	 *
	 * @param string $value Amount.
	 */
	public static function amount( string $value ): ?int {
		$value = (string) preg_replace( '/[\s\x{00A0}\x{202F}]+|CZK|EUR|Kč/iu', '', $value );
		$value = str_replace( "'", '', $value );
		if ( 1 !== preg_match( '/^([+-]?)([\d.,]+)$/D', $value, $m ) ) {
			return null;
		}
		$number = $m[2];
		$comma  = strrpos( $number, ',' );
		$dot    = strrpos( $number, '.' );
		if ( false !== $comma && false !== $dot ) {
			$decimal = $comma > $dot ? ',' : '.';
			$number  = str_replace( ',' === $decimal ? '.' : ',', '', $number );
			$number  = str_replace( ',', '.', $number );
		} elseif ( false !== $comma ) {
			$number = 1 === substr_count( $number, ',' ) ? str_replace( ',', '.', $number ) : str_replace( ',', '', $number );
		} elseif ( false !== $dot && 1 !== preg_match( '/\.\d{1,2}$/D', $number ) ) {
			// "1.234" or "1.234.567": thousands separators.
			$number = str_replace( '.', '', $number );
		}
		if ( 1 !== preg_match( '/^(\d{1,12})(?:\.(\d{1,2}))?$/D', $number, $n ) ) {
			return null;
		}
		$halere = (int) $n[1] * 100 + (int) str_pad( $n[2] ?? '0', 2, '0' );
		return '-' === $m[1] ? -$halere : $halere;
	}

	/**
	 * Y-m-d from "24.12.2026", "24. 12. 2026", "24.12.26", "2026-12-24" or
	 * "24/12/2026", optionally followed by a time.
	 *
	 * @param string $value Date.
	 */
	public static function day( string $value ): ?string {
		$value = trim( $value );
		if ( 1 === preg_match( '/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T].*)?$/D', $value, $m ) ) {
			[ $year, $month, $day ] = array( (int) $m[1], (int) $m[2], (int) $m[3] );
		} elseif ( 1 === preg_match( '/^(\d{1,2})\s*[.\/]\s*(\d{1,2})\s*[.\/]\s*(\d{2}|\d{4})(?:\s+.*)?$/D', $value, $m ) ) {
			$year            = 2 === strlen( $m[3] ) ? 2000 + (int) $m[3] : (int) $m[3];
			[ $month, $day ] = array( (int) $m[2], (int) $m[1] );
		} else {
			return null;
		}
		return checkdate( $month, $day, $year ) ? sprintf( '%04d-%02d-%02d', $year, $month, $day ) : null;
	}
}
