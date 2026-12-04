<?php
/**
 * CSV for Excel.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * UTF-8 with a BOM, ";" as the separator and CRLF line ends, so Czech
 * Excel opens the file correctly (spec 5). Cells that a spreadsheet would
 * run as a formula (starting with =, +, -, @, tab or carriage return) get
 * a leading apostrophe (CSV injection, spec 23.5); plain negative numbers
 * are left alone.
 */
final class CsvWriter {

	public const BOM = "\xEF\xBB\xBF";

	/**
	 * One CSV line.
	 *
	 * @param list<string|int|null> $cells Cells.
	 */
	public static function line( array $cells ): string {
		$out = array();
		foreach ( $cells as $cell ) {
			$value = self::neutralize( (string) $cell );
			$out[] = '"' . str_replace( '"', '""', $value ) . '"';
		}
		return implode( ';', $out ) . "\r\n";
	}

	/**
	 * Defuses a value a spreadsheet would treat as a formula.
	 *
	 * @param string $value Cell.
	 */
	public static function neutralize( string $value ): string {
		$value = str_replace( "\0", '', $value );
		if ( '' === $value || 1 === preg_match( '/^-?\d+(?:[.,]\d+)?$/D', $value ) ) {
			return $value;
		}
		return in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ? "'" . $value : $value;
	}

	/**
	 * Amount in haléře as a Czech decimal number for Excel ("1234,50").
	 *
	 * @param int $halere Amount.
	 */
	public static function amount( int $halere ): string {
		$sign = $halere < 0 ? '-' : '';
		$abs  = abs( $halere );
		return $sign . intdiv( $abs, 100 ) . ',' . str_pad( (string) ( $abs % 100 ), 2, '0', STR_PAD_LEFT );
	}

	/**
	 * Safe file name for a download.
	 *
	 * @param string $base Base name.
	 * @param string $date Date (Y-m-d).
	 */
	public static function file_name( string $base, string $date ): string {
		return (string) preg_replace( '/[^a-z0-9-]+/', '-', strtolower( $base ) ) . '-' . $date . '.csv';
	}
}
